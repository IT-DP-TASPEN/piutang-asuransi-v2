<?php

namespace Tests\Feature;

use App\Actions\Ckpn\ExportCkpnNominativeAction;
use App\Actions\Ckpn\GenerateMonthlyCkpnWorkpaperAction;
use App\Actions\ClaimFollowUp\ClaimFollowUpAction;
use App\Actions\ClaimStatusChangeRequest\ApproveClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\CreateAndSubmitClaimStatusChangeFromReceivableAction;
use App\Actions\InsuranceCoverLetter\GenerateInsuranceCoverLetterAction;
use App\Actions\InsuranceReceivable\AutoSubmitInsuranceReceivableForInitialApprovalAction;
use App\Actions\InsuranceReceivable\CreateInsuranceReceivableAction;
use App\Actions\InsuranceReceivable\MarkClaimSentToInsurerAction;
use App\Actions\ReceivablePayment\ExecuteReceivablePaymentRequestAction;
use App\Actions\ReceivablePayment\SubmitReceivablePaymentRequestAction;
use App\Filament\Resources\InsuranceReceivables\Pages\ViewInsuranceReceivable;
use App\Filament\Resources\InsuranceReceivables\RelationManagers\ClaimFollowUpsRelationManager;
use App\Jobs\RunLoanInquiryJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Models\BranchOffice;
use App\Models\CkpnWorkpaper;
use App\Models\ClaimFollowUp;
use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use App\Models\ReceivablePaymentRequest;
use App\Models\User;
use App\Policies\ClaimStatusChangeRequestPolicy;
use App\Services\Approval\ApprovalQueueWorkflowRegistry;
use App\Services\Approval\ApprovalService;
use App\Services\Ckpn\ResolveClaimStatusAsOf;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\CkpnAgeBucketSeeder;
use Database\Seeders\CkpnCalculationRuleSeeder;
use Database\Seeders\ClaimDocumentSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\InsuranceCoverLetterSettingSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Manual Book v1 Bab 4.5-4.8 and 6: registration, insurer decision, Ex-Gratia, Status Klaim, Status Piutang, TAT.
 */
class ManualBookClaimStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $kc;

    private User $staf;

    private User $manajer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-01 09:00:00'); // Monday
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->seed([
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            ClaimDocumentSeeder::class,
            RolePermissionSeeder::class,
            InsuranceCoverLetterSettingSeeder::class,
            CkpnAgeBucketSeeder::class,
            CkpnCalculationRuleSeeder::class,
        ]);
        $this->kc = $this->user('branch_maker', '002', '628111111111');
        $this->staf = $this->user('insurance_maker', '000');
        $this->manajer = $this->user('insurance_approver', '000');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_claim_number_runs_per_branch_per_year_and_is_unique(): void
    {
        $this->formed(['claim_number' => 'KLM/002/2026/0006']);
        $this->formed(['claim_number' => 'KLM/002/2025/0041']);
        $this->formed(['claim_number' => 'KLM/001/2026/0099']);

        $this->assertSame('KLM/002/2026/0007', InsuranceReceivable::nextClaimNumber('002', 2026));
        $this->assertSame('KLM/002/2027/0001', InsuranceReceivable::nextClaimNumber('002', 2027));
        $this->assertSame('KLM/003/2026/0001', InsuranceReceivable::nextClaimNumber('003', 2026));

        $this->expectException(QueryException::class);
        $this->formed(['claim_number' => 'KLM/002/2026/0006']);
    }

    public function test_cover_letter_waits_for_formation_and_registers_the_claim_once(): void
    {
        $receivable = $this->formed(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION]);
        $generate = fn () => app(GenerateInsuranceCoverLetterAction::class)->handle($receivable->refresh(), $this->staf);

        $this->assertBlocked($generate);
        $this->assertNull($receivable->refresh()->claim_number);
        $this->assertSame(0, $receivable->insuranceCoverLetters()->count());

        $receivable->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED])->save();
        $letter = $generate();
        $receivable->refresh();

        $this->assertSame('KLM/002/2026/0001', $receivable->claim_number);
        $this->assertSame('2026-06-01 09:00:00', $receivable->registered_at->toDateTimeString());
        $this->assertStringContainsString('KLM/002/2026/0001', $letter->rendered_html);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_TERDAFTAR, $receivable->claim_lifecycle_status);
        $this->assertTrue($receivable->stageLogs()->where('event', 'claim_registered')->exists());

        // Reuse, and a letter for a new claim type, keep the number.
        $generate();
        $receivable->insuranceCompany->forceFill(['claim_type' => InsuranceCompany::CLAIM_TYPE_CREDIT])->save();
        $generate();
        $this->assertSame(2, $receivable->insuranceCoverLetters()->count());
        $this->assertSame('KLM/002/2026/0001', $receivable->refresh()->claim_number);
        $this->assertSame(1, $receivable->stageLogs()->where('event', 'claim_registered')->count());
    }

    public function test_policy_number_is_required_for_workflow_claims_and_optional_for_legacy(): void
    {
        $data = [
            'loan_account_number' => '3010020000000006',
            'date_of_death' => '2026-05-20',
            'death_document_condition' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_HOME,
            'insurance_company_id' => InsuranceCompany::query()->where('name', 'TASPEN LIFE')->value('id'),
        ];
        $this->assertBlocked(fn () => app(CreateInsuranceReceivableAction::class)->handle($data, $this->kc));

        $draft = $this->formed([
            'policy_number' => null,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_DRAFT,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED,
        ]);
        $this->assertBlocked(fn () => app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class)->handle($draft, $this->kc));

        $created = app(CreateInsuranceReceivableAction::class)->handle([...$data, 'policy_number' => 'POL-77'], $this->kc);
        $this->assertSame('POL-77', $created->policy_number);

        $legacy = InsuranceReceivable::factory()->legacy()->create(['policy_number' => null]);
        $this->assertNull($legacy->policy_number);
    }

    public function test_insurer_decision_belongs_to_insurance_roles(): void
    {
        $businessMaker = $this->user('business_maker', '000');
        $businessApprover = $this->user('business_approver', '000');

        foreach (['Create', 'Update', 'Submit', 'Cancel'] as $ability) {
            $this->assertTrue($this->staf->can("{$ability}:ClaimStatusChangeRequest"), $ability);
            $this->assertFalse($businessMaker->can("{$ability}:ClaimStatusChangeRequest"), $ability);
        }

        foreach (['Approve', 'Reject', 'Return'] as $ability) {
            $this->assertTrue($this->manajer->can("{$ability}:ClaimStatusChangeRequest"), $ability);
            $this->assertFalse($businessApprover->can("{$ability}:ClaimStatusChangeRequest"), $ability);
        }

        $request = $this->submitDecision($this->formed(), ClaimStatus::APPROVED_CODE, '2026-05-30');
        $this->assertSame(['insurance_approver'], ApprovalStep::query()->pluck('role_name')->all());
        $this->assertBlocked(fn () => app(ApproveClaimStatusChangeRequestAction::class)->handle($request, $businessApprover));
    }

    public function test_permission_migration_moves_decisions_from_business_to_insurance_roles(): void
    {
        $old = ['Create:ClaimStatusChangeRequest', 'Submit:ClaimStatusChangeRequest'];
        Role::findByName('business_maker')->givePermissionTo($old);
        Role::findByName('insurance_maker')->revokePermissionTo($old);

        (require database_path('migrations/2026_12_08_400003_move_claim_decision_permissions_to_insurance_roles.php'))->up();

        $this->assertFalse(Role::findByName('business_maker')->hasAnyPermission($old));
        $this->assertTrue(Role::findByName('insurance_maker')->hasAllPermissions($old));
        $this->assertTrue(Role::findByName('insurance_approver')->hasPermissionTo('Approve:ClaimStatusChangeRequest'));
    }

    public function test_cover_letter_registration_belongs_to_staf_asuransi(): void
    {
        $letter = ['Create:InsuranceCoverLetter', 'Generate:InsuranceCoverLetter'];
        $this->assertTrue($this->staf->hasAllPermissions($letter));
        $this->assertFalse($this->user('business_maker', '000')->hasAnyPermission($letter));

        // Already-seeded databases: the migration moves them.
        Role::findByName('business_maker')->givePermissionTo($letter);
        Role::findByName('insurance_maker')->revokePermissionTo($letter);

        (require database_path('migrations/2026_12_08_400004_move_cover_letter_permissions_to_insurance_maker.php'))->up();

        $this->assertFalse(Role::findByName('business_maker')->hasAnyPermission($letter));
        $this->assertTrue(Role::findByName('insurance_maker')->hasAllPermissions($letter));
    }

    public function test_decision_date_is_required_and_not_in_the_future(): void
    {
        $receivable = $this->formed();

        $this->assertBlocked(fn () => $this->submitDecision($receivable, ClaimStatus::APPROVED_CODE, null));
        $this->assertBlocked(fn () => $this->submitDecision($receivable, ClaimStatus::APPROVED_CODE, '2026-06-02'));
        $this->assertBlocked(fn () => $this->submitDecision($receivable, ClaimStatus::REJECTED_CODE, '2026-05-30', reason: ''));

        $request = $this->submitDecision($receivable, ClaimStatus::APPROVED_CODE, '2026-06-01');
        $this->assertSame('2026-06-01', $request->decision_date->toDateString());
    }

    public function test_as_of_status_follows_the_insurer_decision_date(): void
    {
        $receivable = $this->formed();
        Carbon::setTestNow('2026-07-05 10:00:00');
        $this->decide($receivable, ClaimStatus::REJECTED_CODE, '2026-06-20');
        $receivable->refresh()->load('claimStatusChangeRequests.fromClaimStatus', 'claimStatusChangeRequests.toClaimStatus');
        $resolver = app(ResolveClaimStatusAsOf::class);

        // Approved in July, decided in June: the June valuation already sees Ditolak.
        $this->assertSame(ClaimStatus::REJECTED_CODE, $resolver->handle($receivable, Carbon::parse('2026-06-30'))->code);
        $this->assertSame(ClaimStatus::ON_PROCESS_CODE, $resolver->handle($receivable, Carbon::parse('2026-06-19'))->code);

        // A request without a decision date falls back to approved_at.
        $receivable->claimStatusChangeRequests()->update(['decision_date' => null]);
        $receivable->load('claimStatusChangeRequests.fromClaimStatus', 'claimStatusChangeRequests.toClaimStatus');
        $this->assertSame(ClaimStatus::ON_PROCESS_CODE, $resolver->handle($receivable, Carbon::parse('2026-06-30'))->code);
    }

    public function test_ditolak_notifies_kc_with_claim_number_debtor_and_reason(): void
    {
        $receivable = $this->formed(['claim_number' => 'KLM/002/2026/0003', 'customer_name' => 'Budi Santoso']);
        $other = $this->user('branch_maker', '001', '628999999999');

        $this->decide($receivable, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Penyakit bawaan');

        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        Queue::assertPushed(SendWhatsAppMessageJob::class, fn (SendWhatsAppMessageJob $job): bool => $job->to === '628111111111'
            && str_contains($job->message, 'KLM/002/2026/0003')
            && str_contains($job->message, 'Budi Santoso')
            && str_contains($job->message, 'Penyakit bawaan'));
        $this->assertSame(1, $this->kc->notifications()->count());
        $this->assertSame(0, $other->notifications()->count());

        $this->decide($this->formed(), ClaimStatus::APPROVED_CODE, '2026-05-29');
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
    }

    public function test_ex_gratia_goes_through_proses_to_selesai_and_keeps_ditolak(): void
    {
        $receivable = $this->formed();
        $action = app(ClaimFollowUpAction::class);
        $this->assertFalse($action->canCreate($receivable, $this->staf));
        $this->assertBlocked(fn () => $action->createAndSubmit($receivable, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA)));

        $this->decide($receivable, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');
        $this->assertFalse($action->canCreate($receivable->refresh(), $this->kc));
        $followUp = $action->createAndSubmit($receivable, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA));

        $this->assertSame(ClaimFollowUp::STATUS_SUBMITTED, $followUp->status);
        $this->assertBlocked(fn () => $action->createAndSubmit($receivable, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_NOT_CONTINUED)));
        $request = $action->activeRequest($followUp);
        $this->assertSame('insurance_approver', $request->steps()->sole()->role_name);
        $this->assertTrue(app(ApprovalQueueWorkflowRegistry::class)->adapterFor($request)->canApprove($request, $this->manajer));
        $this->assertFalse(app(ApprovalQueueWorkflowRegistry::class)->adapterFor($request)->canApprove($request, $this->staf));

        $followUp = $action->approve($followUp, $this->manajer, 'OK');
        $this->assertSame([ClaimFollowUp::STATUS_APPROVED, $this->manajer->id], [$followUp->status, $followUp->approved_by]);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_PROSES_EX_GRATIA, $receivable->refresh()->claim_lifecycle_status);
        $this->assertSame(ClaimStatus::REJECTED_CODE, $receivable->claimStatus->code);
        $this->assertBlocked(fn () => $action->createAndSubmit($receivable, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA)));

        $this->assertBlocked(fn () => $action->complete($followUp, $this->staf, ['outcome_notes' => '', 'completed_at' => '2026-06-01']));
        $action->complete($followUp, $this->staf, ['outcome_notes' => 'Dibayar 50%', 'completed_at' => '2026-06-01']);

        $this->assertSame(ClaimFollowUp::STATUS_COMPLETED, $followUp->refresh()->status);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI, $receivable->refresh()->claim_lifecycle_status);
        $this->assertSame(ClaimStatus::REJECTED_CODE, $receivable->claimStatus->code);
    }

    public function test_not_continued_closes_the_claim_and_a_rejected_follow_up_frees_the_slot(): void
    {
        $receivable = $this->formed();
        $this->decide($receivable, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');
        $action = app(ClaimFollowUpAction::class);

        $first = $action->createAndSubmit($receivable, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA));
        $action->return($first, $this->manajer, 'Lengkapi alasan');
        $this->assertSame(ClaimFollowUp::STATUS_RETURNED, $first->refresh()->status);
        $action->resubmit($first, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA));
        $action->reject($first->refresh(), $this->manajer, 'Tidak layak');
        $this->assertSame(ClaimFollowUp::STATUS_REJECTED, $first->refresh()->status);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DITOLAK, $receivable->refresh()->claim_lifecycle_status);

        $second = $action->createAndSubmit($receivable, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_NOT_CONTINUED));
        $action->approve($second, $this->manajer);

        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI, $receivable->refresh()->claim_lifecycle_status);
        $this->assertFalse($action->canComplete($second->refresh(), $this->staf));
    }

    public function test_view_page_and_follow_up_relation_manager_render_for_staf_asuransi(): void
    {
        $receivable = $this->formed(['claim_number' => 'KLM/002/2026/0009', 'policy_number' => 'POL-9']);
        $this->decide($receivable, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');

        Livewire::actingAs($this->staf)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertSee('KLM/002/2026/0009')
            ->assertSee('POL-9')
            ->assertSee('Ditolak');

        Livewire::actingAs($this->staf)
            ->test(ClaimFollowUpsRelationManager::class, ['ownerRecord' => $receivable->refresh(), 'pageClass' => ViewInsuranceReceivable::class])
            ->assertSuccessful()
            ->assertTableActionVisible('createFollowUp')
            ->callTableAction('createFollowUp', data: $this->followUpData(ClaimFollowUp::DECISION_NOT_CONTINUED));

        $this->assertSame(ClaimFollowUp::STATUS_SUBMITTED, $receivable->claimFollowUps()->sole()->status);
    }

    public function test_payment_request_still_works_under_ditolak_and_ex_gratia(): void
    {
        config([
            'core_banking.base_url' => 'http://core.test',
            'core_banking.signature_secret' => 'secret-key',
            'core_banking.mandiri_02_payment_enabled' => true,
        ]);
        Http::fake(['http://core.test/trx/transfer/gl-to-gl' => Http::response(['responseCode' => '00', 'description' => 'Accepted', 'data' => ['voucher' => 'V-1']])]);
        $receivable = $this->formed();
        $this->decide($receivable, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');
        $action = app(ClaimFollowUpAction::class);
        $action->approve($action->createAndSubmit($receivable, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA)), $this->manajer);

        $request = app(SubmitReceivablePaymentRequestAction::class)->handle($receivable->refresh(), [
            'amount' => '4000.00',
            'payment_source' => ReceivablePaymentRequest::PAYMENT_SOURCE_CURRENT_ACCOUNT_MANDIRI_02,
        ], $this->user('accounting_maker', '000'));
        app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->user('accounting_approver', '000'));

        $receivable->refresh();
        $this->assertSame('6000.00', $receivable->remaining_receivable_amount);
        $this->assertSame(InsuranceReceivable::RECEIVABLE_STATUS_DIBAYAR_SEBAGIAN, $receivable->receivableStatus());
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_PROSES_EX_GRATIA, $receivable->claim_lifecycle_status);
    }

    public function test_every_lifecycle_mapping_row(): void
    {
        $status = fn (InsuranceReceivable $receivable): string => $receivable->refresh()->claim_lifecycle_status;

        $draft = $this->formed(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_DRAFT, 'receivable_amount' => null, 'remaining_receivable_amount' => '0.00']);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DRAFT, $status($draft));
        $draft->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED])->save();
        $request = app(ApprovalService::class)->submit($draft, ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH, $this->kc);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_SUBMITTED, $status($draft));
        app(ApprovalService::class)->approveCurrentStep($request, $this->user('branch_approver', '002'));
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_VERIFIKASI_INTERNAL, $status($draft));
        $draft->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER])->save();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DRAFT, $status($draft));
        $draft->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_CANCELLED])->save();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DIBATALKAN, $status($draft));

        $claim = $this->formed(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING]);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DOKUMEN_BELUM_LENGKAP, $status($claim));
        $claim->forceFill(['documents_completed_at' => now()])->save();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DOKUMEN_LENGKAP, $status($claim));
        $claim->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, 'claim_number' => 'KLM/002/2026/0001', 'registered_at' => now()])->save();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_TERDAFTAR, $status($claim));
        app(MarkClaimSentToInsurerAction::class)->handle($claim, $this->staf, '2026-06-01');
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DALAM_PROSES_ASURANSI, $status($claim));
        $this->decide($claim, ClaimStatus::APPROVED_CODE, '2026-06-01');
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DISETUJUI, $status($claim));
        $claim->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI, $status($claim));

        $rejected = $this->formed();
        $this->decide($rejected, ClaimStatus::REJECTED_CODE, '2026-06-01', 'Tidak dijamin');
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DITOLAK, $status($rejected));
        // Paid off by the heirs: Lunas closes it even though the insurer said Ditolak.
        $rejected->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI, $status($rejected));
        // Dibatalkan still ranks above Lunas.
        $rejected->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_CANCELLED])->save();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DIBATALKAN, $status($rejected));

        $legacy = InsuranceReceivable::factory()->legacy()->create();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DALAM_PROSES_ASURANSI, $status($legacy));
        $this->decide($legacy, ClaimStatus::APPROVED_CODE, '2026-06-01');
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DISETUJUI, $status($legacy));
        $legacy->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI, $status($legacy));
    }

    public function test_sent_to_insurer_needs_registration_and_a_past_date(): void
    {
        $receivable = $this->formed();
        $this->assertFalse(MarkClaimSentToInsurerAction::canMark($receivable, $this->staf));

        $receivable->forceFill(['claim_number' => 'KLM/002/2026/0001', 'registered_at' => '2026-05-20 10:00:00'])->save();
        $this->assertFalse(MarkClaimSentToInsurerAction::canMark($receivable, $this->kc));
        $this->assertBlocked(fn () => app(MarkClaimSentToInsurerAction::class)->handle($receivable, $this->staf, '2026-06-02'));
        $this->assertBlocked(fn () => app(MarkClaimSentToInsurerAction::class)->handle($receivable, $this->staf, '2026-05-19'));

        app(MarkClaimSentToInsurerAction::class)->handle($receivable, $this->staf, '2026-05-25');
        $this->assertSame('2026-05-25', $receivable->refresh()->sent_to_insurer_at->toDateString());
        $this->assertTrue($receivable->stageLogs()->where('event', 'claim_sent_to_insurer')->exists());
    }

    public function test_migration_backfills_decision_date_claim_number_and_lifecycle(): void
    {
        $registered = $this->formed();
        app(GenerateInsuranceCoverLetterAction::class)->handle($registered, $this->staf);
        $decided = $this->formed();
        $this->decide($decided, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');
        $paidByHeirs = $this->formed();
        $this->decide($paidByHeirs, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');
        $paidByHeirs->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        $migration = require database_path('migrations/2026_12_08_400002_add_claim_registration_and_lifecycle_status.php');

        $migration->down();
        $migration->up();

        $this->assertSame(['2026-06-01', '2026-06-01'], ClaimStatusChangeRequest::query()->get()->map(fn (ClaimStatusChangeRequest $request): string => $request->decision_date->toDateString())->all());
        $this->assertSame('KLM/002/2026/0001', $registered->refresh()->claim_number);
        $this->assertNotNull($registered->registered_at);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_TERDAFTAR, $registered->claim_lifecycle_status);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DITOLAK, $decided->refresh()->claim_lifecycle_status);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI, $paidByHeirs->refresh()->claim_lifecycle_status);
    }

    public function test_status_piutang_values_and_filter(): void
    {
        $belum = $this->formed(['receivable_amount' => null, 'remaining_receivable_amount' => '0.00', 'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED]);
        $outstanding = $this->formed();
        $partial = $this->formed(['remaining_receivable_amount' => '2500.00']);
        $lunas = $this->formed();
        // The factory refills a zero balance, so settle it after creation.
        $lunas->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        $legacy = InsuranceReceivable::factory()->legacy()->create(['receivable_amount' => '500.00', 'remaining_receivable_amount' => '500.00']);

        $expected = [
            InsuranceReceivable::RECEIVABLE_STATUS_BELUM_TERBENTUK => [$belum->id],
            InsuranceReceivable::RECEIVABLE_STATUS_OUTSTANDING => [$outstanding->id, $legacy->id],
            InsuranceReceivable::RECEIVABLE_STATUS_DIBAYAR_SEBAGIAN => [$partial->id],
            InsuranceReceivable::RECEIVABLE_STATUS_LUNAS => [$lunas->id],
        ];

        foreach ($expected as $value => $ids) {
            $this->assertSame($ids, InsuranceReceivable::query()->receivableStatus($value)->orderBy('id')->pluck('id')->all(), $value);

            foreach ($ids as $id) {
                $this->assertSame($value, InsuranceReceivable::query()->find($id)->receivableStatus());
            }
        }
    }

    public function test_payment_tat_in_working_and_calendar_days(): void
    {
        // Reliance: 30 working days, warning at 14.
        $receivable = $this->formed(['insurance_company_id' => $this->company('PT ASURANSI JIWA RELIANCE')->id]);
        $this->assertNull($receivable->paymentTat());
        $this->decide($receivable, ClaimStatus::APPROVED_CODE, '2026-06-01');

        $tat = fn (string $today): array => $this->tatOn($receivable, $today);
        $this->assertSame([InsuranceReceivable::PAYMENT_TAT_WITHIN, '2026-07-13', '2026-06-19'], $tat('2026-06-18'));
        $this->assertSame(InsuranceReceivable::PAYMENT_TAT_WARNING, $tat('2026-06-19')[0]);
        $this->assertSame(InsuranceReceivable::PAYMENT_TAT_WARNING, $tat('2026-07-13')[0]);
        $this->assertSame(InsuranceReceivable::PAYMENT_TAT_OVERDUE, $tat('2026-07-14')[0]);
        $this->assertSame([$receivable->id], InsuranceReceivable::paymentTatOverdueIds());

        $receivable->insuranceCompany->forceFill(['payment_tat_value' => 14, 'payment_tat_unit' => InsuranceCompany::DAY_UNIT_CALENDAR, 'payment_tat_warning_value' => null])->save();
        $this->assertSame([InsuranceReceivable::PAYMENT_TAT_WITHIN, '2026-06-15', null], $tat('2026-06-15'));
        $this->assertSame(InsuranceReceivable::PAYMENT_TAT_OVERDUE, $tat('2026-06-16')[0]);

        $receivable->insuranceCompany->forceFill(['payment_tat_value' => null])->save();
        $this->assertSame(InsuranceReceivable::PAYMENT_TAT_NOT_CONFIGURED, $tat('2026-06-16')[0]);

        $receivable->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        $this->assertNull($receivable->refresh()->paymentTat());
    }

    public function test_nominatif_shows_claim_and_policy_numbers(): void
    {
        $branch = BranchOffice::query()->where('branch_code', '002')->sole();
        $receivable = $this->formed(['claim_number' => 'KLM/002/2026/0005', 'policy_number' => 'POL-123', 'receivable_formation_date' => '2026-01-01']);
        $workpaper = app(GenerateMonthlyCkpnWorkpaperAction::class)->handle(CkpnWorkpaper::query()->create(['period' => '2026-06-30', 'branch_office_id' => $branch->id]));
        $item = $workpaper->items()->sole();
        $this->assertSame(['KLM/002/2026/0005', 'POL-123'], [$item->snapshot['claim_number'], $item->snapshot['policy_number']]);
        $this->assertSame($receivable->id, $item->insurance_receivable_id);
        $workpaper->forceFill(['status' => CkpnWorkpaper::STATUS_APPROVED])->save();

        $row = collect($this->rows(app(ExportCkpnNominativeAction::class)->handle('2026-06-30', $this->user('accounting_maker', '000'), [$branch->id])))
            ->first(fn (array $row): bool => ($row[6] ?? null) === $receivable->loan_account_number);

        $this->assertSame(['KLM/002/2026/0005', 'POL-123'], [$row[3], $row[8]]);
    }

    /** Review E1: the inquiry sets receivable_amount before formation while the balance is still 0. */
    public function test_review_e1_unformed_claim_with_inquiry_amount_is_belum_terbentuk_not_lunas(): void
    {
        $claim = $this->formed([
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
            'receivable_formation_date' => null,
        ]);
        $claim->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        $request = app(ApprovalService::class)->submit($claim, ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH, $this->kc);

        $this->assertSame(InsuranceReceivable::RECEIVABLE_STATUS_BELUM_TERBENTUK, $claim->refresh()->receivableStatus());
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_SUBMITTED, $claim->claim_lifecycle_status);
        $this->assertSame([$claim->id], InsuranceReceivable::query()->receivableStatus(InsuranceReceivable::RECEIVABLE_STATUS_BELUM_TERBENTUK)->pluck('id')->all());
        $this->assertSame([], InsuranceReceivable::query()->receivableStatus(InsuranceReceivable::RECEIVABLE_STATUS_LUNAS)->pluck('id')->all());

        app(ApprovalService::class)->approveCurrentStep($request, $this->user('branch_approver', '002'));
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_VERIFIKASI_INTERNAL, $claim->refresh()->claim_lifecycle_status);
    }

    /** Review E2: a pre-Phase-4 request waits on business_approver, who lost the permission. */
    public function test_review_e2_migration_returns_pending_pre_phase4_decisions_to_the_maker(): void
    {
        $receivable = $this->formed();
        $change = $receivable->claimStatusChangeRequests()->create([
            'from_claim_status_id' => $receivable->claim_status_id,
            'to_claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::APPROVED_CODE)->value('id'),
            'reason' => 'Lama',
            'requested_by' => $this->user('business_maker', '000')->id,
            'status' => ClaimStatusChangeRequest::STATUS_SUBMITTED,
        ]);
        $approval = $change->approvalRequests()->create([
            'workflow_code' => ApprovalRequest::WORKFLOW_CLAIM_STATUS_UPDATE,
            'status' => ApprovalRequest::STATUS_SUBMITTED,
            'submitted_by' => $change->requested_by,
            'submitted_at' => now(),
        ]);
        $approval->steps()->create(['step_order' => 1, 'role_name' => 'business_approver', 'status' => ApprovalStep::STATUS_PENDING]);

        (require database_path('migrations/2026_12_08_400003_move_claim_decision_permissions_to_insurance_roles.php'))->up();

        $this->assertSame(ClaimStatusChangeRequest::STATUS_RETURNED, $change->refresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_RETURNED, $approval->refresh()->status);
        $this->assertTrue($approval->logs()->whereNull('actor_id')->whereNotNull('notes')->exists());
        $this->assertTrue(app(ClaimStatusChangeRequestPolicy::class)->submit($this->staf, $change));
    }

    public function test_review_e2_finalization_refuses_a_decision_without_date(): void
    {
        $receivable = $this->formed();
        $original = $receivable->claim_status_id;
        $change = $receivable->claimStatusChangeRequests()->create([
            'from_claim_status_id' => $original,
            'to_claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::APPROVED_CODE)->value('id'),
            'reason' => 'Lama',
            'requested_by' => $this->staf->id,
            'status' => ClaimStatusChangeRequest::STATUS_SUBMITTED,
        ]);
        app(ApprovalService::class)->submit($change, ApprovalRequest::WORKFLOW_CLAIM_STATUS_UPDATE, $this->staf);

        $this->assertBlocked(fn () => app(ApproveClaimStatusChangeRequestAction::class)->handle($change, $this->manajer));
        $this->assertSame($original, $receivable->refresh()->claim_status_id);
        $this->assertSame(ClaimStatusChangeRequest::STATUS_SUBMITTED, $change->refresh()->status);
    }

    /** Review E3: another decision replaced Ditolak while the follow-up was pending. */
    public function test_review_e3_follow_up_approval_and_completion_require_ditolak(): void
    {
        $action = app(ClaimFollowUpAction::class);
        $pending = $this->formed();
        $this->decide($pending, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');
        $followUp = $action->createAndSubmit($pending, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA));
        $this->decide($pending, ClaimStatus::APPROVED_CODE, '2026-05-31');

        $this->assertBlocked(fn () => $action->approve($followUp, $this->manajer));
        $this->assertSame(ClaimFollowUp::STATUS_SUBMITTED, $followUp->refresh()->status);

        $approved = $this->formed();
        $this->decide($approved, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');
        $exGratia = $action->approve($action->createAndSubmit($approved, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA)), $this->manajer);
        $this->decide($approved, ClaimStatus::APPROVED_CODE, '2026-05-31');

        $this->assertBlocked(fn () => $action->complete($exGratia, $this->staf, ['outcome_notes' => 'Dibayar', 'completed_at' => '2026-06-01']));
        $this->assertSame(ClaimFollowUp::STATUS_APPROVED, $exGratia->refresh()->status);
    }

    /** Review E4: old flow allowed letters before formation; those are not registrations. */
    public function test_review_e4_backfill_registers_only_formed_receivables(): void
    {
        $unformed = $this->formed();
        app(GenerateInsuranceCoverLetterAction::class)->handle($unformed, $this->staf);
        $unformed->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION])->save();
        $migration = require database_path('migrations/2026_12_08_400002_add_claim_registration_and_lifecycle_status.php');

        $migration->down();
        $migration->up();

        $this->assertNull($unformed->refresh()->claim_number);
        $this->assertNull($unformed->registered_at);
    }

    public function test_review_e4_reusing_an_unregistered_letter_registers_the_claim(): void
    {
        $receivable = $this->formed();
        $letter = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable, $this->staf);
        $receivable->refresh()->forceFill(['claim_number' => null, 'registered_at' => null])->save();

        $reused = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable->refresh(), $this->staf);

        $this->assertSame($letter->id, $reused->id);
        $this->assertSame(1, $receivable->insuranceCoverLetters()->count());
        $this->assertNotNull($receivable->refresh()->claim_number);
        $this->assertNotNull($receivable->registered_at);
    }

    /** Review E5: branch mismatch cancels through saveQuietly. */
    public function test_review_e5_branch_mismatch_cancel_refreshes_lifecycle(): void
    {
        $receivable = $this->formed(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_DRAFT, 'receivable_amount' => null, 'remaining_receivable_amount' => '0.00']);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DRAFT, $receivable->refresh()->claim_lifecycle_status);

        $markFailed = new \ReflectionMethod(RunLoanInquiryJob::class, 'markFailed');
        $markFailed->invoke(new RunLoanInquiryJob($receivable->id), $receivable, app(InsuranceReceivableStageLogger::class), 'Branch mismatch', true);

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_CANCELLED, $receivable->refresh()->workflow_status);
        $this->assertSame(InsuranceReceivable::CLAIM_LIFECYCLE_DIBATALKAN, $receivable->claim_lifecycle_status);
    }

    /** Review E6: no claim number yet (legacy, or decided before registration). */
    public function test_review_e6_ditolak_notification_falls_back_to_loan_account(): void
    {
        $receivable = $this->formed(['loan_account_number' => '3010020000000042']);

        $this->decide($receivable, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');

        Queue::assertPushed(SendWhatsAppMessageJob::class, fn (SendWhatsAppMessageJob $job): bool => str_contains($job->message, 'Klaim 3010020000000042')
            && ! str_contains($job->message, 'Klaim  '));
    }

    /** Review E7: Details / View Original in the approval queue. */
    public function test_review_e7_approver_can_view_a_follow_up_in_the_queue(): void
    {
        $receivable = $this->formed();
        $this->decide($receivable, ClaimStatus::REJECTED_CODE, '2026-05-29', 'Tidak dijamin');
        $followUp = app(ClaimFollowUpAction::class)->createAndSubmit($receivable, $this->staf, $this->followUpData(ClaimFollowUp::DECISION_EX_GRATIA));
        $request = app(ClaimFollowUpAction::class)->activeRequest($followUp);
        $adapter = app(ApprovalQueueWorkflowRegistry::class)->adapterFor($request);

        $this->assertTrue($this->manajer->can('view', $receivable));
        $this->assertTrue($adapter->canView($request, $this->manajer));
        $this->assertFalse($adapter->canView($request, $this->user('branch_maker', '001')));
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function tatOn(InsuranceReceivable $receivable, string $today): array
    {
        Carbon::setTestNow("{$today} 10:00:00");
        $tat = $receivable->refresh()->paymentTat();

        return [$tat['status'], $tat['due_date']?->toDateString(), $tat['warning_date']?->toDateString()];
    }

    /**
     * @return list<list<mixed>>
     */
    private function rows($response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'ckpn').'.xlsx';
        ob_start();
        $response->sendContent();
        file_put_contents($path, ob_get_clean());
        $reader = new Reader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_map(fn ($cell): mixed => $cell->getValue(), $row->getCells());
            }

            break;
        }

        $reader->close();
        unlink($path);

        return $rows;
    }

    /**
     * @return array{decision: string, reason: string, decision_date: string}
     */
    private function followUpData(string $decision): array
    {
        return ['decision' => $decision, 'reason' => 'Pertimbangan hubungan nasabah', 'decision_date' => '2026-06-01'];
    }

    private function submitDecision(InsuranceReceivable $receivable, string $code, ?string $decisionDate, string $reason = 'Keputusan asuransi'): ClaimStatusChangeRequest
    {
        return app(CreateAndSubmitClaimStatusChangeFromReceivableAction::class)->handle($receivable->refresh(), $this->staf, [
            'to_claim_status_id' => ClaimStatus::query()->where('code', $code)->value('id'),
            'decision_date' => $decisionDate,
            'reason' => $reason,
        ]);
    }

    private function decide(InsuranceReceivable $receivable, string $code, string $decisionDate, string $reason = 'Keputusan asuransi'): void
    {
        app(ApproveClaimStatusChangeRequestAction::class)->handle($this->submitDecision($receivable, $code, $decisionDate, $reason), $this->manajer);
    }

    /** @param array<string, mixed> $attributes */
    private function formed(array $attributes = []): InsuranceReceivable
    {
        $branch = BranchOffice::query()->where('branch_code', '002')->firstOrFail();

        return InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            'insurance_company_id' => $this->company('TASPEN LIFE')->id,
            'customer_name' => 'Debitur Uji',
            'date_of_death' => '2026-05-20',
            'death_document_condition' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_HOSPITAL,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'receivable_formation_date' => '2026-05-25',
            'receivable_amount' => '10000.00',
            'remaining_receivable_amount' => '10000.00',
            'contract_outstanding_amount' => '10000.00',
            'submitted_at' => '2026-05-21 09:00:00',
            'created_by' => $this->kc->id,
            ...$attributes,
        ]);
    }

    private function company(string $name): InsuranceCompany
    {
        return InsuranceCompany::query()->where('name', $name)->firstOrFail();
    }

    private function user(string $role, string $branchCode, ?string $phone = null): User
    {
        $user = User::factory()->create([
            'branch_office_id' => BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail()->id,
            'phone_number' => $phone,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function assertBlocked(callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected a validation error.');
    }
}
