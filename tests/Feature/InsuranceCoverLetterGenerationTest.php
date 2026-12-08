<?php

namespace Tests\Feature;

use App\Actions\InsuranceCoverLetter\GenerateInsuranceCoverLetterAction;
use App\Contracts\InsuranceCoverLetterPdfRenderer;
use App\Filament\Resources\InsuranceReceivables\Pages\ViewInsuranceReceivable;
use App\Filament\Resources\InsuranceReceivables\RelationManagers\InsuranceCoverLettersRelationManager;
use App\Models\BranchOffice;
use App\Models\InsuranceCompany;
use App\Models\InsuranceCoverLetter;
use App\Models\InsuranceCoverLetterSetting;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimDocumentSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\InsuranceCoverLetterSettingSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class InsuranceCoverLetterGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_ajk_letter_is_dynamic_numbered_immutable_and_reused(): void
    {
        $this->seedDependencies();
        Storage::fake('local');
        InsuranceCoverLetterSetting::query()->findOrFail(1)->update(['sequence_base' => 500]);
        $user = User::factory()->create();
        $receivable = $this->receivableFor('TASPEN LIFE');

        $first = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable, $user, '2026-06-21');

        $this->assertSame('ajk', $first->claim_type);
        $this->assertSame(500 + $first->id, $first->sequence_number);
        $this->assertSame("SRT – {$first->sequence_number}/B.01.1/062026", $first->letter_number);
        $this->assertSame('cover-letters.ajk', $first->template_key);
        $this->assertSame('PT ASURANSI JIWA TASPEN', $first->recipient_name);
        $this->assertRenderedFromTemplate($first->rendered_html);
        $this->assertStringContainsString('Kepada :</p>', $first->rendered_html);
        $this->assertStringContainsString('Up : Bag Klaim Asuransi', $first->rendered_html);
        $this->assertStringContainsString('Dokumen ini diterbitkan secara otomatis oleh sistem.', $first->rendered_html);
        $this->assertStringContainsString('Dengan ini kami sampaikan bahwa nasabah kami yang bernama :', $first->rendered_html);
        $this->assertStringContainsString('Jane Customer', $first->rendered_html);
        $this->assertStringContainsString('Rp 250.000.000', $first->rendered_html);
        // Nominal Klaim is the Contract Outstanding, not the Fincloud loan outstanding.
        $this->assertStringContainsString('Rp 225.000.000', $first->rendered_html);
        $this->assertStringNotContainsString('Rp 230.929.055', $first->rendered_html);
        $this->assertStringContainsString('21 Juni 2026', $first->rendered_html);
        $this->assertStringContainsString('15 Januari 2026', $first->rendered_html);
        $this->assertStringContainsString('Telah meninggal dunia pada tanggal 15 Januari 2026. Oleh karena itu kami bermaksud mengajukan klaim asuransi jiwa kredit yang bersangkutan, dan sebagai dasar pengajuan klaim berikut kami lampirkan :', $first->rendered_html);
        $this->assertStringContainsString('Surat Pengajuan Klaim</li>', $first->rendered_html);
        $this->assertStringContainsString('Fotokopi Sertifikat Asuransi</li>', $first->rendered_html);
        $this->assertStringContainsString('Surat keterangan dari Rumah Sakit apabila meninggal di Rumah Sakit;', $first->rendered_html);
        $this->assertNotNull($first->generated_file_path);
        Storage::disk('local')->assertExists($first->generated_file_path);
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($first->generated_file_path));

        InsuranceCoverLetterSetting::query()->findOrFail(1)->update(['sequence_base' => 900]);
        $second = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable->refresh(), $user, '2026-07-01');

        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->letter_number, $second->letter_number);
        $this->assertSame($first->rendered_html, $second->rendered_html);
        $this->assertSame(1, InsuranceCoverLetter::query()->count());

        $this->expectException(\LogicException::class);
        $second->update(['letter_number' => 'changed']);
    }

    public function test_credit_claim_type_uses_credit_template_and_can_create_new_type_snapshot(): void
    {
        $this->seedDependencies();
        Storage::fake('local');
        $user = User::factory()->create();
        $receivable = $this->receivableFor('TASPEN LIFE');
        $ajk = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable, $user);

        $creditCompany = InsuranceCompany::query()->where('name', 'PT ASURANSI ASEI INDONESIA')->firstOrFail();
        $receivable->update(['insurance_company_id' => $creditCompany->id]);
        $credit = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable->refresh(), $user);

        $this->assertNotSame($ajk->id, $credit->id);
        $this->assertSame('credit', $credit->claim_type);
        $this->assertSame('cover-letters.credit', $credit->template_key);
        $this->assertRenderedFromTemplate($credit->rendered_html);
        $this->assertStringContainsString('Kami bermaksud mengajukan Klaim asuransi yang bersangkutan, sebagai dasar pengajuan klaim berikut kami lampirkan:', $credit->rendered_html);
        $this->assertStringContainsString('Surat Pengajuan Klaim dari Pemegang Polis</li>', $credit->rendered_html);
        $this->assertStringContainsString('Formulir STGR', $credit->rendered_html);
        $this->assertStringContainsString('Foto Copy perjanjian kredit yang bersangkutan</li>', $credit->rendered_html);
        $this->assertStringNotContainsString('surat-klaim-ajk', $credit->rendered_html);
        $this->assertStringNotContainsString('Telah meninggal dunia', $credit->rendered_html);
        // The outstanding-documents line names document types; the template text itself must not.
        $template = str($credit->rendered_html)->before('Dokumen yang menyusul')->toString();
        $this->assertStringNotContainsString('SLIK OJK', $template);
        $this->assertStringNotContainsString('Fotokopi Sertifikat Asuransi', $template);
    }

    public function test_missing_values_render_as_dash_without_extra_sections(): void
    {
        $this->seedDependencies();
        Storage::fake('local');
        $receivable = $this->receivableFor('ASKRINDO', [
            'customer_name' => null,
            'date_of_death' => null,
            'credit_limit' => null,
            'loan_outstanding' => null,
            'receivable_amount' => null,
            'start_period' => null,
            'end_period' => null,
        ]);

        $letter = app(GenerateInsuranceCoverLetterAction::class)->handle(
            $receivable,
            User::factory()->create(),
        );

        $this->assertRenderedFromTemplate($letter->rendered_html);
        $this->assertStringContainsString('<strong>ASKRINDO</strong><br>', $letter->rendered_html);
        $this->assertStringContainsString('<strong>-</strong></p>', $letter->rendered_html);
        $this->assertSame(4, preg_match_all('/<td>-<\/td>/', $letter->rendered_html));
        $this->assertStringContainsString('Telah meninggal dunia pada tanggal -.', $letter->rendered_html);
    }

    public function test_pdf_failure_keeps_html_as_primary_output(): void
    {
        $this->seedDependencies();
        Storage::fake('local');
        $this->app->instance(InsuranceCoverLetterPdfRenderer::class, new class implements InsuranceCoverLetterPdfRenderer
        {
            public function render(string $html): string
            {
                throw new RuntimeException('PDF renderer unavailable.');
            }
        });

        $letter = app(GenerateInsuranceCoverLetterAction::class)->handle(
            $this->receivableFor('TASPEN LIFE'),
            User::factory()->create(),
        );

        $this->assertNotEmpty($letter->rendered_html);
        $this->assertNull($letter->generated_file_path);
        $this->assertSame(InsuranceCoverLetter::STATUS_GENERATED, $letter->status);
    }

    public function test_letter_requires_contract_outstanding(): void
    {
        $this->seedDependencies();
        Storage::fake('local');

        $this->expectException(ValidationException::class);
        app(GenerateInsuranceCoverLetterAction::class)->handle(
            $this->receivableFor('TASPEN LIFE', ['contract_outstanding_amount' => null]),
            User::factory()->create(),
        );
    }

    public function test_rejected_receivable_cannot_generate_a_new_letter(): void
    {
        $this->seedDependencies();
        Storage::fake('local');

        $this->expectException(ValidationException::class);
        app(GenerateInsuranceCoverLetterAction::class)->handle(
            $this->receivableFor('TASPEN LIFE', ['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_REJECTED]),
            User::factory()->create(),
        );
    }

    public function test_rejected_receivable_keeps_pdf_recovery_for_its_existing_letter(): void
    {
        $this->seedDependencies(withRoles: true);
        Storage::fake('local');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $receivable = $this->receivableFor('TASPEN LIFE');
        app(GenerateInsuranceCoverLetterAction::class)->handle($receivable, $user);
        $receivable->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_REJECTED])->save();

        Livewire::actingAs($user)
            ->test(InsuranceCoverLettersRelationManager::class, ['ownerRecord' => $receivable, 'pageClass' => ViewInsuranceReceivable::class])
            ->assertActionVisible(TestAction::make('generate')->table());
    }

    public function test_missing_template_returns_clear_validation_error(): void
    {
        $this->seedDependencies();
        config(['insurance_cover_letters.templates.ajk.view' => 'cover-letters.missing']);

        $this->expectException(ValidationException::class);
        app(GenerateInsuranceCoverLetterAction::class)->handle(
            $this->receivableFor('TASPEN LIFE'),
            User::factory()->create(),
        );
    }

    public function test_authenticated_preview_and_pdf_download_are_private(): void
    {
        $this->seedDependencies(withRoles: true);
        Storage::fake('local');
        $branch = BranchOffice::query()->where('branch_code', '000')->firstOrFail();
        $user = User::factory()->create(['branch_office_id' => $branch->id]);
        $user->assignRole('insurance_maker');
        $letter = app(GenerateInsuranceCoverLetterAction::class)->handle($this->receivableFor('TASPEN LIFE'), $user);

        $this->get(route('insurance-cover-letters.preview', $letter))->assertRedirect('/login');

        $this->actingAs($user)
            ->get(route('insurance-cover-letters.preview', $letter))
            ->assertOk()
            ->assertSee($letter->letter_number);
        $this->actingAs($user)
            ->get(route('insurance-cover-letters.download', $letter))
            ->assertOk()
            ->assertDownload("insurance-cover-letter-{$letter->id}.pdf");
    }

    private function seedDependencies(bool $withRoles = false): void
    {
        $seeders = [
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            ClaimDocumentSeeder::class,
            InsuranceCoverLetterSettingSeeder::class,
        ];

        if ($withRoles) {
            $seeders[] = RolePermissionSeeder::class;
        }

        $this->seed($seeders);
    }

    private function receivableFor(string $companyName, array $attributes = []): InsuranceReceivable
    {
        return InsuranceReceivable::factory()->create([
            'insurance_company_id' => InsuranceCompany::query()->where('name', $companyName)->firstOrFail()->id,
            'customer_name' => 'Jane Customer',
            'cif_no' => 'CIF-001',
            'loan_account_number' => '3010010000000068',
            'date_of_death' => '2026-01-15',
            'death_document_condition' => 'hospital',
            'credit_limit' => '250000000.00',
            'loan_outstanding' => '230929055.00',
            'receivable_amount' => '230929055.00',
            'contract_outstanding_amount' => '225000000.00',
            'start_period' => '2025-01-01',
            'end_period' => '2030-01-01',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            ...$attributes,
        ]);
    }

    private function assertRenderedFromTemplate(string $html): void
    {
        $this->assertSame(2, preg_match_all('/<table\b/i', $html));
        $this->assertStringContainsString('<table class="info-table"', $html);
        $this->assertStringContainsString('<table class="claim-table"', $html);
        $this->assertStringContainsString('src="/logo.png"', $html);
        $this->assertStringNotContainsString('base64,', $html);
        $this->assertStringNotContainsString('class="highlight"', $html);
        $this->assertStringNotContainsString('&lt;&lt;', $html);
        $this->assertStringNotContainsString('<<', $html);
        $this->assertStringNotContainsString('detail-table', $html);
        $this->assertStringNotContainsString('Identitas rekening', $html);
        $this->assertStringNotContainsString('Nomor Rekening', $html);
        $this->assertStringNotContainsString('Baki Debet</td>', $html);
        $this->assertStringNotContainsString('uploaded', $html);
        $this->assertStringNotContainsString('missing', $html);
        $this->assertStringNotContainsString('fulfilled', $html);
        $this->assertStringNotContainsString('required', $html);
    }
}
