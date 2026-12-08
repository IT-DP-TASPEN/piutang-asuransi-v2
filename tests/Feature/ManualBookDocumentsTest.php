<?php

namespace Tests\Feature;

use App\Actions\InsuranceCoverLetter\GenerateInsuranceCoverLetterAction;
use App\Actions\InsuranceReceivable\CancelInsuranceReceivableAction;
use App\Actions\InsuranceReceivable\DocumentCompletenessAction;
use App\Actions\InsuranceReceivable\RejectInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\StoreClaimDocumentAction;
use App\Actions\InsuranceReceivable\VerifyClaimDocumentAction;
use App\Data\ClaimDocuments\ClaimDocumentChecklistItem;
use App\Filament\Resources\InsuranceReceivables\Pages\ViewInsuranceReceivable;
use App\Filament\Resources\InsuranceReceivables\RelationManagers\DocumentsRelationManager;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\ClaimDocumentRequirement;
use App\Models\ClaimDocumentType;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableDocument;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\ResolveClaimDocumentChecklist;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimDocumentSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\InsuranceCoverLetterSettingSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Manual Book v1 Bab 4.3 and 5: document verification, Dokumen Lengkap, reminders, expiry and KC notifications.
 */
class ManualBookDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $kc;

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
        ]);
        $this->kc = $this->user('branch_maker', '002', '628111111111');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_seeder_fills_document_config_only_when_empty(): void
    {
        $reliance = InsuranceCompany::query()->where('name', 'PT ASURANSI JIWA RELIANCE')->firstOrFail();
        $this->assertSame([5, 60, 150, 'calendar', 30, 'working', 14], [
            $reliance->reminder_interval_days, $reliance->reminder_last_day, $reliance->document_expiry_value,
            $reliance->document_expiry_unit, $reliance->payment_tat_value, $reliance->payment_tat_unit, $reliance->payment_tat_warning_value,
        ]);
        $victoria = InsuranceCompany::query()->where('name', 'PT VICTORIA ALIFE INDONESIA')->firstOrFail();
        $this->assertSame([30, 'working'], [$victoria->document_expiry_value, $victoria->document_expiry_unit]);
        $taspen = InsuranceCompany::query()->where('name', 'TASPEN LIFE')->firstOrFail();
        $this->assertFalse($taspen->hasReminderConfig());
        $this->assertNull($taspen->document_expiry_value);

        $reliance->update(['reminder_last_day' => 45, 'document_expiry_value' => null]);
        $this->seed(InsuranceCompanySeeder::class);

        $reliance->refresh();
        $this->assertSame(45, $reliance->reminder_last_day);
        // Null again, so the seeder fills it back in.
        $this->assertSame(150, $reliance->document_expiry_value);
    }

    public function test_working_days_skip_the_weekend(): void
    {
        $friday = Carbon::parse('2026-06-05');

        $this->assertSame('2026-06-08', InsuranceCompany::addDays($friday, 1, InsuranceCompany::DAY_UNIT_WORKING)->toDateString());
        $this->assertSame('2026-06-12', InsuranceCompany::addDays($friday, 5, InsuranceCompany::DAY_UNIT_WORKING)->toDateString());
        $this->assertSame('2026-06-06', InsuranceCompany::addDays($friday, 1, InsuranceCompany::DAY_UNIT_CALENDAR)->toDateString());
    }

    public function test_reminders_follow_the_schedule_once_each_and_catch_up_with_the_latest(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');

        $this->runRemindersOn('2026-06-05');
        $this->assertSame([], $this->reminderDays($receivable));
        $this->assertNotNull($receivable->refresh()->nextDocumentReminderDate());
        $this->assertSame('2026-06-06', $receivable->nextDocumentReminderDate()->toDateString());

        $this->runRemindersOn('2026-06-06');
        $this->runRemindersOn('2026-06-06');
        $this->assertSame([5], $this->reminderDays($receivable));

        $this->runRemindersOn('2026-06-11');
        $this->runRemindersOn('2026-06-16');
        $this->assertSame([5, 10, 15], $this->reminderDays($receivable));

        // Missed days 20 and 25: one catch-up for the latest due day only.
        $this->runRemindersOn('2026-06-28');
        $this->assertSame([5, 10, 15, 25], $this->reminderDays($receivable));
        $this->assertSame(['database', 'whatsapp'], $receivable->documentReminders()->where('reminder_day', 25)->value('channels'));
        Queue::assertPushed(SendWhatsAppMessageJob::class, 4);
        Queue::assertPushed(SendWhatsAppMessageJob::class, fn (SendWhatsAppMessageJob $job): bool => str_contains($job->message, 'hari ke-25')
            && str_contains($job->message, 'Formulir Pengajuan Klaim Asuransi')
            && str_contains($job->message, 'Batas waktu: 01 Juli 2026')
            && str_contains($job->message, '/admin/insurance-receivables/'.$receivable->id));
    }

    public function test_reminders_stop_at_the_last_day(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $receivable->insuranceCompany->update(['reminder_last_day' => 10, 'document_expiry_value' => null, 'document_expiry_unit' => null]);

        $this->runRemindersOn('2026-06-13');
        $this->runRemindersOn('2026-06-16');
        $this->runRemindersOn('2026-07-30');

        $this->assertSame([10], $this->reminderDays($receivable));
        $this->assertNull($receivable->refresh()->nextDocumentReminderDate());
        $this->assertNull($receivable->documents_expired_at);
    }

    public function test_no_reminders_once_complete_or_without_insurer_config(): void
    {
        $complete = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $complete->forceFill(['documents_completed_at' => now()])->save();
        $unconfigured = $this->submittedReceivable('TASPEN LIFE');
        $legacy = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $legacy->forceFill(['origin_type' => InsuranceReceivable::ORIGIN_TYPE_LEGACY])->save();

        $this->runRemindersOn('2026-06-06');
        $this->runRemindersOn('2026-09-30');

        foreach ([$complete, $unconfigured, $legacy] as $receivable) {
            $this->assertSame([], $this->reminderDays($receivable));
            $this->assertNull($receivable->refresh()->documents_expired_at);
        }
        Queue::assertNothingPushed();
        $this->assertSame(0, $this->kc->notifications()->count());
    }

    public function test_expiry_in_calendar_days_stops_reminders_and_notifies_once(): void
    {
        $receivable = $this->submittedReceivable('MNC ASURANSI');
        $this->assertSame('2026-07-01', $receivable->documentExpiryDate()->toDateString());

        $this->runRemindersOn('2026-07-01');
        $this->assertNull($receivable->refresh()->documents_expired_at);
        $this->assertSame([30], $this->reminderDays($receivable));

        $this->runRemindersOn('2026-07-02');
        $this->runRemindersOn('2026-07-03');

        $this->assertNotNull($receivable->refresh()->documents_expired_at);
        $this->assertSame('Kedaluwarsa', $receivable->documentStatusLabel());
        $this->assertSame([30], $this->reminderDays($receivable));
        $this->assertSame(1, $this->kc->notifications()->where('data->title', 'Dokumen klaim kedaluwarsa')->count());
        $this->assertTrue($receivable->stageLogs()->where('event', 'claim_documents_expired')->exists());

        // Uploads stay allowed after expiry.
        $this->upload($receivable, 'insurance_certificate_copy');
        $this->assertSame(1, $receivable->documents()->count());
    }

    public function test_expiry_in_working_days(): void
    {
        $receivable = $this->submittedReceivable('PT VICTORIA ALIFE INDONESIA');
        $this->assertSame('2026-07-13', $receivable->documentExpiryDate()->toDateString());

        $this->runRemindersOn('2026-07-13');
        $this->assertNull($receivable->refresh()->documents_expired_at);

        $this->runRemindersOn('2026-07-14');
        $this->assertNotNull($receivable->refresh()->documents_expired_at);
    }

    public function test_documents_are_accepted_rejected_and_reuploaded(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $staff = $this->user('insurance_maker', '000');
        $certificate = $this->upload($receivable, 'insurance_certificate_copy', editable: true);
        $idCard = $this->upload($receivable, 'debtor_id_card', editable: true);
        $this->assertSame(InsuranceReceivableDocument::VERIFICATION_PENDING, $certificate->verification_status);

        foreach (['branch_maker', 'insurance_approver', 'business_maker'] as $role) {
            $this->assertBlocked(fn () => app(VerifyClaimDocumentAction::class)->handle($certificate, $this->user($role, '000'), true));
        }
        $this->assertBlocked(fn () => app(VerifyClaimDocumentAction::class)->handle($certificate, $staff, false, ' '));

        app(VerifyClaimDocumentAction::class)->handle($certificate, $staff, true);
        app(VerifyClaimDocumentAction::class)->handle($idCard, $staff, false, 'KTP buram');

        $this->assertSame(ClaimDocumentChecklistItem::STATUS_ACCEPTED, $this->itemStatus($receivable, 'insurance_certificate_copy'));
        $this->assertSame(ClaimDocumentChecklistItem::STATUS_REJECTED, $this->itemStatus($receivable, 'debtor_id_card'));
        $this->assertDatabaseHas('insurance_receivable_documents', ['id' => $idCard->id, 'rejection_reason' => 'KTP buram', 'verified_by' => $staff->id]);
        $this->assertSame(2, $receivable->stageLogs()->whereIn('event', ['claim_document_accepted', 'claim_document_rejected'])->count());
        $this->assertSame(1, app(ResolveClaimDocumentChecklist::class)->handle($receivable->refresh())->acceptedCount);

        // Accepted is locked, also against a second verification.
        $this->assertBlocked(fn () => $this->upload($receivable, 'insurance_certificate_copy'));
        $this->assertBlocked(fn () => app(VerifyClaimDocumentAction::class)->handle($certificate, $staff, false, 'late'));

        // Rejected: KC re-uploads and it waits for verification again.
        $reuploaded = $this->upload($receivable, 'debtor_id_card');
        $this->assertSame(InsuranceReceivableDocument::VERIFICATION_PENDING, $reuploaded->verification_status);
        $this->assertNull($reuploaded->rejection_reason);
        $this->assertSame(ClaimDocumentChecklistItem::STATUS_UPLOADED, $this->itemStatus($receivable, 'debtor_id_card'));
    }

    public function test_rejection_notifies_kc_by_whatsapp_and_database_skipping_users_without_phone(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $pinca = $this->user('branch_approver', '002', '628222222222');
        $noPhone = $this->user('branch_maker', '002');
        $otherBranch = $this->user('branch_maker', '001', '628333333333');
        $centralStaff = $this->user('insurance_maker', '002', '628444444444');
        $document = $this->upload($receivable, 'debtor_id_card', editable: true);

        app(VerifyClaimDocumentAction::class)->handle($document, $this->user('insurance_maker', '000'), false, 'KTP buram');

        Queue::assertPushed(SendWhatsAppMessageJob::class, 2);
        foreach (['628111111111', '628222222222'] as $phone) {
            Queue::assertPushed(SendWhatsAppMessageJob::class, fn (SendWhatsAppMessageJob $job): bool => $job->to === $phone
                && str_contains($job->message, 'KTP buram')
                && $job->meta === ['type' => 'claim_document_rejected']);
        }
        foreach ([$this->kc, $pinca, $noPhone] as $user) {
            $this->assertSame(1, $user->notifications()->count());
            $this->assertSame('Dokumen klaim ditolak', $user->notifications()->first()->data['title']);
        }
        $this->assertSame(0, $otherBranch->notifications()->count());
        $this->assertSame(0, $centralStaff->notifications()->count());
        Http::assertNothingSent();
    }

    public function test_document_completeness_needs_every_required_document_accepted_then_sets_completed_at(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $staff = $this->user('insurance_maker', '000');
        $manager = $this->user('insurance_approver', '000');
        $action = app(DocumentCompletenessAction::class);
        $required = $this->requiredCodes($receivable);

        foreach ($required as $code) {
            $this->upload($receivable, $code, editable: true);
        }
        $last = array_pop($required);
        foreach ($required as $code) {
            app(VerifyClaimDocumentAction::class)->handle($this->document($receivable, $code), $staff, true);
        }

        $this->assertFalse($action->canSubmit($receivable->refresh(), $staff));
        $this->assertBlocked(fn () => $action->submit($receivable, $staff));

        app(VerifyClaimDocumentAction::class)->handle($this->document($receivable, $last), $staff, true);
        $this->assertFalse($action->canSubmit($receivable->refresh(), $manager));
        $request = $action->submit($receivable, $staff);

        $this->assertSame('Menunggu Approval Lengkap', $receivable->refresh()->documentStatusLabel());
        // Parallel to the formation flow: the claim chain lookup still finds its own request.
        $this->assertSame(
            ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH,
            app(ApprovalService::class)->latestActiveRequest($receivable)?->workflow_code,
        );

        $this->assertBlocked(fn () => $action->approve($receivable, $staff));
        $action->approve($receivable, $manager);

        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $request->refresh()->status);
        $this->assertNotNull($receivable->refresh()->documents_completed_at);
        $this->assertSame('Lengkap', $receivable->documentStatusLabel());
        $this->assertTrue($receivable->stageLogs()->where('event', 'document_completeness_approved')->exists());
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED, $receivable->workflow_status);

        $this->runRemindersOn('2026-06-06');
        $this->assertSame([], $this->reminderDays($receivable));
    }

    public function test_document_completeness_can_be_returned_or_rejected_and_resubmitted(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $staff = $this->user('insurance_maker', '000');
        $action = app(DocumentCompletenessAction::class);
        $this->acceptAll($receivable, $staff);

        $first = $action->submit($receivable, $staff);
        $action->return($receivable, $this->user('insurance_approver', '000'), 'Cek ulang');
        $this->assertSame(ApprovalRequest::STATUS_RETURNED, $first->refresh()->status);

        $second = $action->submit($receivable->refresh(), $staff);
        $action->reject($receivable, $this->user('insurance_approver', '000'), 'Tidak sesuai');
        $this->assertSame(ApprovalRequest::STATUS_REJECTED, $second->refresh()->status);
        $this->assertNull($receivable->refresh()->documents_completed_at);
        $this->assertSame('Belum Lengkap', $receivable->documentStatusLabel());
        $this->assertTrue($action->canSubmit($receivable, $staff));
    }

    public function test_follow_up_upload_is_allowed_after_the_cover_letter_and_the_letter_lists_outstanding_documents(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE', ['contract_outstanding_amount' => '1000.00', 'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $this->upload($receivable, 'insurance_certificate_copy', editable: true);

        $letter = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable->refresh(), $this->user('insurance_maker', '000'));

        $this->assertStringContainsString('Dokumen yang menyusul:', $letter->rendered_html);
        $this->assertStringContainsString('Formulir Pengajuan Klaim Asuransi', str($letter->rendered_html)->after('Dokumen yang menyusul:')->toString());

        $this->upload($receivable, 'claim_submission_form');
        $this->assertSame(2, $receivable->documents()->count());
    }

    public function test_receivable_page_shows_document_status_and_verification_actions(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $staff = $this->user('insurance_maker', '000');
        $document = $this->upload($receivable, 'insurance_certificate_copy', editable: true);
        $relation = ['ownerRecord' => $receivable->refresh(), 'pageClass' => ViewInsuranceReceivable::class];

        Livewire::actingAs($staff)->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertSee('Status dokumen')
            ->assertSee('Belum Lengkap')
            ->assertSee('Batas dokumen')
            ->assertActionHidden('submitDocumentCompleteness');

        Livewire::actingAs($staff)->test(DocumentsRelationManager::class, $relation)
            ->assertSee('Menunggu verifikasi')
            ->assertTableActionVisible('acceptDocument', "document:{$document->claim_document_type_id}")
            ->callTableAction('rejectDocument', "document:{$document->claim_document_type_id}", ['rejection_reason' => 'Buram'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(InsuranceReceivableDocument::VERIFICATION_REJECTED, $document->refresh()->verification_status);

        Livewire::actingAs($this->kc)->test(DocumentsRelationManager::class, $relation)
            ->assertSee('Alasan: Buram')
            ->assertTableActionHidden('acceptDocument', "document:{$document->claim_document_type_id}")
            ->assertTableActionVisible('upload', "document:{$document->claim_document_type_id}");

        $this->acceptAll($receivable->refresh(), $staff);
        Livewire::actingAs($staff)->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->callAction('submitDocumentCompleteness', ['notes' => null]);
        $this->assertSame('Menunggu Approval Lengkap', $receivable->refresh()->documentStatusLabel());
    }

    public function test_review_d2_completeness_reopens_when_the_required_set_changes(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $staff = $this->user('insurance_maker', '000');
        $action = app(DocumentCompletenessAction::class);
        $this->acceptAll($receivable, $staff);
        $action->submit($receivable->refresh(), $staff);
        $action->approve($receivable, $this->user('insurance_approver', '000'));
        $this->assertNotNull($receivable->refresh()->documents_completed_at);

        // Formation returned to KC, who switches hospital -> accident: the police certificate is now required.
        $receivable->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER])->saveQuietly();
        Livewire::actingAs($this->kc)
            ->test(DocumentsRelationManager::class, ['ownerRecord' => $receivable->refresh(), 'pageClass' => ViewInsuranceReceivable::class])
            ->callTableAction('setDeathDocumentCondition', data: ['death_document_condition' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_ACCIDENT])
            ->assertHasNoTableActionErrors();

        $receivable->refresh();
        $this->assertNull($receivable->documents_completed_at, 'The declaration no longer covers the required set.');
        $this->assertSame('Belum Lengkap', $receivable->documentStatusLabel());
        $this->assertTrue($receivable->stageLogs()->where('event', 'document_completeness_reopened')->exists());

        $police = $this->upload($receivable, 'death_certificate_police');
        app(VerifyClaimDocumentAction::class)->handle($police, $staff, true);
        $this->assertTrue($action->canSubmit($receivable->refresh(), $staff));
    }

    public function test_review_d3_optional_documents_never_block_or_appear_as_outstanding(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE', ['contract_outstanding_amount' => '1000.00', 'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $staff = $this->user('insurance_maker', '000');
        $optional = ClaimDocumentType::create(['code' => 'optional_extra', 'name' => 'Dokumen Opsional Tambahan', 'sort_order' => 999, 'active' => true]);
        ClaimDocumentRequirement::create(['claim_type' => InsuranceCompany::CLAIM_TYPE_AJK, 'claim_document_type_id' => $optional->id, 'is_required' => false, 'is_conditional' => false, 'sort_order' => 999]);
        $this->acceptAll($receivable, $staff);
        $action = app(DocumentCompletenessAction::class);

        $assertNotBlocking = function (string $stage) use ($receivable, $staff, $action): void {
            $checklist = app(ResolveClaimDocumentChecklist::class)->handle($receivable->refresh());
            $this->assertTrue($checklist->complete, "Optional document {$stage} blocks completeness.");
            $this->assertNotContains('Dokumen Opsional Tambahan', $checklist->missingDocuments, $stage);
            $this->assertSame([], $checklist->outstandingDocumentLines(), $stage);
            $this->assertTrue($action->canSubmit($receivable, $staff), $stage);
        };

        $assertNotBlocking('missing');
        $letter = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable->refresh(), $this->user('insurance_maker', '000'));
        $this->assertStringNotContainsString('Dokumen Opsional Tambahan', $letter->rendered_html);

        $document = $this->upload($receivable, 'optional_extra');
        $assertNotBlocking('pending');

        app(VerifyClaimDocumentAction::class)->handle($document, $staff, false, 'Tidak terbaca');
        $assertNotBlocking('rejected');
    }

    public function test_review_d3_every_applicable_conditional_requirement_counts(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $extra = ClaimDocumentType::create(['code' => 'hospital_resume', 'name' => 'Resume Medis', 'sort_order' => 998, 'active' => true]);
        ClaimDocumentRequirement::create(['claim_type' => InsuranceCompany::CLAIM_TYPE_AJK, 'claim_document_type_id' => $extra->id, 'is_required' => true, 'is_conditional' => true, 'condition_key' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_HOSPITAL, 'sort_order' => 998]);

        $checklist = app(ResolveClaimDocumentChecklist::class)->handle($receivable->refresh());

        // 9 unconditional AJK documents + both hospital documents.
        $this->assertSame(11, $checklist->requiredUploadCount);
    }

    public function test_review_d4_terminal_receivable_closes_a_pending_completeness_request(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $staff = $this->user('insurance_maker', '000');
        $this->acceptAll($receivable, $staff);
        $request = app(DocumentCompletenessAction::class)->submit($receivable->refresh(), $staff);

        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $this->user('branch_approver', '002'), 'Klaim tidak memenuhi syarat');

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_REJECTED, $receivable->refresh()->workflow_status);
        $this->assertNotSame(ApprovalRequest::STATUS_SUBMITTED, $request->refresh()->status, 'A terminal receivable leaves no pending Dokumen Lengkap request.');
        $this->assertNull(app(DocumentCompletenessAction::class)->activeRequest($receivable));
        $this->assertSame(ApprovalRequest::STATUS_CANCELLED, $request->status);
        $this->assertTrue($receivable->stageLogs()->where('event', 'document_completeness_cancelled')->exists());
    }

    public function test_r5_f05_no_reminders_or_expiry_once_the_claim_is_selesai_or_dibatalkan(): void
    {
        $selesai = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $dibatalkan = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $open = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $selesai->forceFill(['claim_lifecycle_status' => InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI])->saveQuietly();
        $dibatalkan->forceFill(['claim_lifecycle_status' => InsuranceReceivable::CLAIM_LIFECYCLE_DIBATALKAN])->saveQuietly();

        $this->runRemindersOn('2026-06-06');
        $this->assertNull($selesai->refresh()->nextDocumentReminderDate());
        $this->runRemindersOn('2026-09-30');

        foreach ([$selesai, $dibatalkan] as $receivable) {
            $this->assertSame([], $this->reminderDays($receivable));
            $this->assertNull($receivable->refresh()->documents_expired_at);
        }
        $this->assertSame([5], $this->reminderDays($open));
        $this->assertNotNull($open->refresh()->documents_expired_at);
    }

    public function test_review_d4_cancelling_the_receivable_closes_a_pending_completeness_request(): void
    {
        $receivable = $this->submittedReceivable('HEKSA SOLUTION INSURANCE');
        $staff = $this->user('insurance_maker', '000');
        $this->acceptAll($receivable, $staff);
        $request = app(DocumentCompletenessAction::class)->submit($receivable->refresh(), $staff);

        // Returned to KC, re-inquiry failed: KC cancels the receivable.
        $receivable->forceFill([
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_FAILED,
        ])->saveQuietly();
        app(CancelInsuranceReceivableAction::class)->handle($receivable->refresh(), $this->kc, 'Batal');

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_CANCELLED, $receivable->refresh()->workflow_status);
        $this->assertSame(ApprovalRequest::STATUS_CANCELLED, $request->refresh()->status);
    }

    private function runRemindersOn(string $date): void
    {
        Carbon::setTestNow("{$date} 08:00:00");
        $this->artisan('claims:send-document-reminders')->assertSuccessful();
    }

    /** @return list<int> */
    private function reminderDays(InsuranceReceivable $receivable): array
    {
        return $receivable->documentReminders()->orderBy('reminder_day')->pluck('reminder_day')->all();
    }

    /** @param array<string, mixed> $attributes */
    private function submittedReceivable(string $company, array $attributes = []): InsuranceReceivable
    {
        $branch = BranchOffice::query()->where('branch_code', '002')->firstOrFail();
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            'insurance_company_id' => InsuranceCompany::query()->where('name', $company)->firstOrFail()->id,
            'date_of_death' => '2026-05-20',
            'death_document_condition' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_HOSPITAL,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
            'submitted_at' => now(),
            'created_by' => $this->kc->id,
            ...$attributes,
        ]);
        app(ApprovalService::class)->submit($receivable, ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH, $this->kc);

        return $receivable;
    }

    /**
     * $editable uploads as during the draft, when an uploaded slot is still replaceable.
     */
    private function upload(InsuranceReceivable $receivable, string $code, bool $editable = false): InsuranceReceivableDocument
    {
        $status = $receivable->refresh()->workflow_status;

        if ($editable) {
            $receivable->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_DRAFT])->saveQuietly();
        }

        try {
            return app(StoreClaimDocumentAction::class)->handle(
                $receivable->refresh(),
                $this->typeId($receivable, $code),
                'insurance-receivable-documents/'.uniqid($code).'.pdf',
                "{$code}.pdf",
                $this->kc,
            );
        } finally {
            $receivable->forceFill(['workflow_status' => $status])->saveQuietly();
        }
    }

    private function acceptAll(InsuranceReceivable $receivable, User $staff): void
    {
        foreach ($this->requiredCodes($receivable) as $code) {
            app(VerifyClaimDocumentAction::class)->handle($this->upload($receivable, $code, editable: true), $staff, true);
        }
    }

    /** @return list<string> */
    private function requiredCodes(InsuranceReceivable $receivable): array
    {
        return collect(app(ResolveClaimDocumentChecklist::class)->handle($receivable->refresh())->items)
            ->filter(fn (ClaimDocumentChecklistItem $item): bool => $item->uploadable && $item->required && $item->status !== ClaimDocumentChecklistItem::STATUS_NOT_APPLICABLE)
            ->pluck('code')
            ->values()
            ->all();
    }

    private function typeId(InsuranceReceivable $receivable, string $code): int
    {
        return collect(app(ResolveClaimDocumentChecklist::class)->handle($receivable)->items)->firstWhere('code', $code)->documentTypeId;
    }

    private function document(InsuranceReceivable $receivable, string $code): InsuranceReceivableDocument
    {
        return $receivable->documents()->where('claim_document_type_id', $this->typeId($receivable, $code))->firstOrFail();
    }

    private function itemStatus(InsuranceReceivable $receivable, string $code): string
    {
        return collect(app(ResolveClaimDocumentChecklist::class)->handle($receivable->refresh())->items)->firstWhere('code', $code)->status;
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
