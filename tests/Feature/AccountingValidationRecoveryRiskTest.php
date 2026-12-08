<?php

namespace Tests\Feature;

use App\Actions\InsuranceReceivable\ApproveInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\CloseAccountingFollowUpAction;
use App\Actions\InsuranceReceivable\CreateInsuranceReceivableAction;
use App\Actions\InsuranceReceivable\RejectInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\ResolveEarlyTerminationTopUpReconciliationAction;
use App\Actions\InsuranceReceivable\ResolveInstallmentRepaymentAction;
use App\Actions\InsuranceReceivable\RetryInstallmentRepaymentAction;
use App\Actions\InsuranceReceivable\ReturnInsuranceReceivableApprovalAction;
use App\Filament\Resources\InsuranceReceivables\Pages\ListInsuranceReceivables;
use App\Filament\Resources\InsuranceReceivables\Pages\ViewInsuranceReceivable;
use App\Models\ApiIntegrationLog;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableInstallmentRepayment;
use App\Models\InsuranceReceivableInstallmentRepaymentAttempt;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\Ckpn\CkpnWorkpaperReadinessValidator;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Audit 2026-12-06, Codex-reported findings C1–C4: these assert the safe behaviour and are expected to fail until fixed.
 */
class AccountingValidationRecoveryRiskTest extends TestCase
{
    use RefreshDatabase;

    private const LOAN_URL = 'http://core.test/inquiry/detail/loan';

    private const REPAY_URL = 'http://core.test/loan/repayment/';

    private const GL_URL = 'http://core.test/trx/transfer/gl-to-gl';

    private bool $repaymentPosted = false;

    private string $installmentAmount = '1500.00';

    /** @var list<string>|null */
    private ?array $historyOverride = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'core_banking.base_url' => 'http://core.test',
            'core_banking.signature_secret' => 'secret-key',
            'services.contract_outstanding.base_url' => 'http://contract.test',
            'services.contract_outstanding.token' => 'test-token',
            'services.contract_outstanding.retry_times' => 0,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-06-30 10:20:30', 'Asia/Jakarta'));

        $this->seed([BranchOfficeSeeder::class, InsuranceCompanySeeder::class, ClaimStatusSeeder::class, RolePermissionSeeder::class]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // C1: the AV submitter (IT) holding accounting_approver must not move money via Retry before maker-checker.
    public function test_av_submitter_with_approver_role_cannot_post_repayment_via_retry(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $itApprover = $this->userWithRoles(['it_user', 'accounting_approver']);
        $receivable = $this->accountingValidationReceivable($itApprover);
        $this->fakeCore(
            repayment: [['responseCode' => '51', 'description' => 'REJECTED', 'data' => []], $this->ok(['journalId' => 'J-OWN'])],
            gl: fn () => Http::response($this->ok()),
            history: [],
        );

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $this->assertSame(InsuranceReceivableInstallmentRepayment::STATUS_FAILED, InsuranceReceivableInstallmentRepayment::query()->sole()->status);

        $error = $this->swallow(fn () => app(RetryInstallmentRepaymentAction::class)->handle($receivable->refresh(), $itApprover));

        $this->assertSame(1, $this->sentCount(self::REPAY_URL), 'The AV submitter posted a repayment to Core via Retry. Error after posting: '.($error ?? 'none'));
    }

    // C2a: a refund whose Core outcome is unknown must not allow the AV approval to be rejected.
    public function test_unknown_refund_outcome_blocks_rejecting_accounting_validation(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $otherApprover = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [], gl: fn () => Http::response('', 504), history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')], nextDueDate: '20260614');

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $this->assertSame(GlToGlTransaction::STATUS_UNKNOWN_TIMEOUT, $this->refund()?->status);

        $this->swallow(fn () => app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $otherApprover, 'reject'));

        $this->assertNotSame(InsuranceReceivable::WORKFLOW_STATUS_REJECTED, $receivable->refresh()->workflow_status, 'AV was rejected while the post-death refund outcome in Core is unknown.');
    }

    // C2b: a reject landing while the refund is being posted must not orphan a posted refund.
    public function test_reject_during_refund_call_does_not_orphan_a_posted_refund(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $otherApprover = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $rejectError = null;
        $this->fakeCore(repayment: [], gl: function () use ($receivable, $otherApprover, &$rejectError) {
            $rejectError = $this->swallow(fn () => app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable->fresh(), $otherApprover, 'parallel reject'));

            return Http::response($this->ok());
        }, history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')], nextDueDate: '20260614');

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));

        $this->assertSame(GlToGlTransaction::STATUS_SUCCESS, $this->refund()?->status);
        $this->assertNotSame(InsuranceReceivable::WORKFLOW_STATUS_REJECTED, $receivable->refresh()->workflow_status, 'Refund posted in Core but AV ended rejected. Reject error: '.($rejectError ?? 'none'));
    }

    // C3: a posted repayment whose follow-up inquiry is malformed must remain retryable or resolvable.
    public function test_malformed_post_repayment_inquiry_leaves_a_recovery_path(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [$this->ok(['journalId' => 'J-OWN'])], gl: fn () => Http::response($this->ok()), history: [], malformedAfterPost: true);

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $repayment = InsuranceReceivableInstallmentRepayment::query()->sole();

        $this->assertSame(1, $this->sentCount(self::REPAY_URL));
        $this->assertTrue($repayment->canRetry() || $repayment->canResolve(), "Posted repayment is stuck in '{$repayment->status}' with no retry or resolve path.");
    }

    // C4: an AV that crossed midnight Jakarta after the repayment posted must still be completable or handed back.
    public function test_accounting_validation_survives_crossing_midnight_after_repayment_posted(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-30 23:50:00', 'Asia/Jakarta'));
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(
            repayment: [$this->ok(['journalId' => 'J-OWN'])],
            gl: fn () => Http::sequence()->push(['responseCode' => '51', 'description' => 'REJECTED', 'data' => []])->whenEmpty(Http::response($this->ok())),
            history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')],
        );

        $dayOneError = $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $this->assertStringContainsString('did not post', (string) $dayOneError);
        $this->assertSame(GlToGlTransaction::STATUS_FAILED, $this->refund()?->status);
        $this->assertSame(InsuranceReceivableInstallmentRepayment::STATUS_EXECUTED, InsuranceReceivableInstallmentRepayment::query()->sole()->status);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, $receivable->refresh()->workflow_status);

        Carbon::setTestNow(Carbon::parse('2026-07-01 00:10:00', 'Asia/Jakarta'));
        $errors = array_filter([
            'approve' => $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $approver)),
            'retry' => $this->swallow(fn () => app(RetryInstallmentRepaymentAction::class)->handle($receivable->refresh(), $approver)),
            'resolve' => $this->swallow(fn () => app(ResolveInstallmentRepaymentAction::class)->handle($receivable->refresh(), $approver, 'resolve')),
            'return' => $this->swallow(fn () => app(ReturnInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $approver, 'return')),
        ]);

        $this->assertNotSame(
            InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
            $receivable->refresh()->workflow_status,
            'AV is stuck after midnight: '.json_encode($errors),
        );
    }

    // Codex re-review #4: a resolved ambiguous repayment keeps its Core journal, so the refund skips the bank's own OPER payment.
    public function test_resolved_ambiguous_repayment_journal_is_not_refunded_to_the_debtor(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(
            repayment: [['responseCode' => '07', 'description' => 'IN PROGRESS', 'data' => []]],
            gl: fn () => Http::response($this->ok()),
            history: [$this->payment('2026-06-30', '1500.00', 'J-OWN')],
        );

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $this->assertSame(InsuranceReceivableInstallmentRepayment::STATUS_UNKNOWN_TIMEOUT, InsuranceReceivableInstallmentRepayment::query()->sole()->status);
        $this->repaymentPosted = true;

        $error = $this->swallow(fn () => app(ResolveInstallmentRepaymentAction::class)->handle(
            $receivable->refresh(), $approver, 'Posted per Core capture.', InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_POSTED, $this->capture(), 'J-OWN',
        ));

        $this->assertNull($this->refund(), 'The bank OPER repayment was refunded to the debtor.');
        $this->assertSame('J-OWN', InsuranceReceivableInstallmentRepaymentAttempt::query()->sole()->journal_id);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->refresh()->workflow_status, (string) $error);
    }

    public function test_repayment_journal_of_an_earlier_receivable_for_the_same_loan_is_not_refunded(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $earlier = InsuranceReceivable::factory()->create([
            'loan_account_number' => '3010000000000001',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_REJECTED,
        ]);
        $earlier->installmentRepayment()->create([
            'account_number' => '3010000000000001',
            'branch_code' => '001',
            'installment_amount' => '1500.00',
            'loan_outstanding_before' => '10000.00',
            'date_of_death' => '2026-06-14',
            'status' => InsuranceReceivableInstallmentRepayment::STATUS_EXECUTED,
        ])->attempts()->create(['attempt_no' => 1, 'reference_number' => 'IRREP9-9001', 'request_payload' => [], 'status' => 'success', 'journal_id' => 'J-EARLIER']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(
            repayment: [],
            gl: fn () => Http::response($this->ok()),
            history: [$this->payment('2026-06-30', '1500.00', 'J-EARLIER')],
            nextDueDate: '20260614',
        );

        app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver);

        $this->assertNull($this->refund(), 'The bank OPER repayment of the earlier receivable was refunded to the debtor.');
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->refresh()->workflow_status);
    }

    // Follow-up rule 1-3: a declined (retryable) refund no longer blocks Reject; the Reject opens an Accounting follow-up.
    public function test_reject_after_a_declined_refund_opens_a_follow_up_listing_the_owed_journal(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(
            repayment: [$this->ok(['journalId' => 'J-OWN'])],
            gl: fn () => Http::response(['responseCode' => '51', 'description' => 'REJECTED', 'data' => []]),
            history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT'), $this->payment('2026-06-30', '1500.00', 'J-OWN')],
        );
        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $this->assertSame(GlToGlTransaction::STATUS_FAILED, $this->refund()?->status);

        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $approver, 'Cannot be formed.');

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_REJECTED, $receivable->refresh()->workflow_status);
        $followUp = $this->followUp($receivable);
        $this->assertTrue($followUp['assessed']);
        $this->assertSame([['journal_number' => 'J-AUTODEBIT', 'payment_date' => '2026-06-20', 'amount' => '1500.00']], $followUp['owed']);
        $this->assertSame('0010000000777', $followUp['destination_saving_account']);
        $this->assertSame('J-OWN', $followUp['installment_repayment']['journal_id']);
        $this->assertNotNull($followUp['history_log_id']);
        app(CkpnWorkpaperReadinessValidator::class)->assertNoPendingInsuranceReceivables('2026-06-30', null);

        // Owner decision D3: the bank's OPER installment needs its own disposition before the follow-up closes.
        $capture = $this->capture(CloseAccountingFollowUpAction::CAPTURE_DIRECTORY);
        $refunded = [['journal_number' => 'J-AUTODEBIT', 'disposition' => CloseAccountingFollowUpAction::DISPOSITION_REFUNDED_MANUALLY, 'core_reference' => 'J-MANUAL-1']];
        $close = fn (?array $installment) => $this->swallowKey(fn () => app(CloseAccountingFollowUpAction::class)
            ->handle($receivable->refresh(), $approver, 'Settled.', $capture, $refunded, false, $installment));

        $this->assertSame('installment_disposition', $close(null));
        $this->assertSame('installment_disposition', $close(['disposition' => CloseAccountingFollowUpAction::INSTALLMENT_RECOVERED]));
        $this->assertNull($close(['disposition' => CloseAccountingFollowUpAction::INSTALLMENT_RECOVERED, 'core_reference' => 'J-REVERSAL-1']));
        $this->assertSame(
            ['disposition' => CloseAccountingFollowUpAction::INSTALLMENT_RECOVERED, 'core_reference' => 'J-REVERSAL-1'],
            $receivable->stageLogs()->where('event', InsuranceReceivable::EVENT_ACCOUNTING_FOLLOW_UP_CLOSED)->sole()->metadata['installment_disposition'],
        );
    }

    // A refund never attempted (e.g. LSA mapping missing) is still owed: the history on file decides, not the GL rows.
    public function test_reject_lists_an_owed_refund_that_was_never_attempted(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->postedRepayment($receivable, 'J-OWN');
        $log = $this->historyLog($receivable, [
            $this->payment('2026-06-10', '1500.00', 'J-BEFORE-DEATH'),
            $this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT'),
            $this->payment('2026-06-30', '1500.00', 'J-OWN'),
        ]);

        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Cannot be formed.');

        $followUp = $this->followUp($receivable);
        $this->assertSame($log->id, $followUp['history_log_id']);
        $this->assertSame(['J-AUTODEBIT'], array_column($followUp['owed'], 'journal_number'));
        $this->assertSame([], $followUp['reconcile']);
    }

    public function test_reject_without_installment_opens_a_follow_up_only_when_a_refund_is_owed(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $nothingOwed = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->historyLog($nothingOwed, [$this->payment('2026-06-10', '1500.00', 'J-BEFORE-DEATH')]);
        $owed = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->historyLog($owed, [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')]);

        app(RejectInsuranceReceivableApprovalAction::class)->handle($nothingOwed, $approver, 'Duplicate.');
        app(RejectInsuranceReceivableApprovalAction::class)->handle($owed, $approver, 'Duplicate.');

        $this->assertFalse($nothingOwed->stageLogs()->where('event', 'accounting_follow_up_opened')->exists());
        $this->assertSame(['J-AUTODEBIT'], array_column($this->followUp($owed)['owed'], 'journal_number'));
        $this->assertNull($this->followUp($owed)['installment_repayment']);
    }

    public function test_reject_without_history_for_this_loan_marks_refunds_not_assessed(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->historyLog($receivable, [$this->payment('2026-06-20', '1500.00', 'J-OTHER-LOAN')], primary: '3019999999999999');

        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Cannot be formed.');

        $followUp = $this->followUp($receivable);
        $this->assertFalse($followUp['assessed']);
        $this->assertNull($followUp['history_log_id']);
        $this->assertSame([], $followUp['owed']);
    }

    public function test_declined_refund_missing_from_the_refreshed_history_is_carried_into_the_follow_up(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->failedRefund($receivable, 'J-GONE');
        $this->historyLog($receivable, []);

        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Cannot be formed.');

        $this->assertSame(['J-GONE'], array_column($this->followUp($receivable)['reconcile'], 'journal_number'));
    }

    public function test_closing_a_follow_up_needs_notes_capture_and_a_disposition_per_journal(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->historyLog($receivable, [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')]);
        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Cannot be formed.');
        Livewire::actingAs($approver)->test(ListInsuranceReceivables::class)
            ->filterTable('accounting_follow_up_open', true)
            ->assertCanSeeTableRecords([$receivable]);
        $capture = $this->capture(CloseAccountingFollowUpAction::CAPTURE_DIRECTORY);
        $refunded = [['journal_number' => 'J-AUTODEBIT', 'disposition' => CloseAccountingFollowUpAction::DISPOSITION_REFUNDED_MANUALLY, 'core_reference' => 'J-MANUAL-1']];
        $close = fn (User $user, ?string $notes, array $dispositions, ?string $capturePath = null) => $this->swallowKey(
            fn () => app(CloseAccountingFollowUpAction::class)->handle($receivable->refresh(), $user, $notes, $capturePath ?? $capture, $dispositions),
        );

        $this->assertSame('authorization', $close($this->userWithRoles(['it_user']), 'Refunded.', $refunded));
        $this->assertSame('notes', $close($approver, ' ', $refunded));
        $this->assertSame('capture', $close($approver, 'Refunded.', $refunded, 'elsewhere/capture.png'));
        $this->assertSame('dispositions', $close($approver, 'Refunded.', []));
        $this->assertSame('dispositions', $close($approver, 'Refunded.', [['journal_number' => 'J-AUTODEBIT', 'disposition' => CloseAccountingFollowUpAction::DISPOSITION_REFUNDED_MANUALLY]]));
        $this->assertNull($close($approver, 'Refunded by hand in Core.', $refunded));

        $closed = $receivable->stageLogs()->where('event', 'accounting_follow_up_closed')->sole();
        $this->assertSame('J-MANUAL-1', $closed->metadata['dispositions'][0]['core_reference']);
        $this->assertSame(0, InsuranceReceivable::query()->accountingFollowUpOpen()->count());
        Livewire::actingAs($approver)->test(ListInsuranceReceivables::class)
            ->filterTable('accounting_follow_up_open', true)
            ->assertCanNotSeeTableRecords([$receivable]);
    }

    public function test_close_follow_up_action_on_the_receivable_page_prefills_listed_journals(): void
    {
        Storage::fake(InsuranceReceivable::DOCUMENT_DISK);
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->historyLog($receivable, [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')]);
        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Cannot be formed.');

        Livewire::actingAs($approver)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->getRouteKey()])
            ->mountAction('closeAccountingFollowUp')
            ->assertSchemaStateSet(fn (array $state): bool => array_column($state['dispositions'], 'journal_number') === ['J-AUTODEBIT'])
            ->setActionData([
                'dispositions' => [['journal_number' => 'J-AUTODEBIT', 'disposition' => CloseAccountingFollowUpAction::DISPOSITION_NOT_REQUIRED, 'core_reference' => null]],
                'capture_path' => UploadedFile::fake()->image('evidence.png'),
                'notes' => 'Heirs waived the refund.',
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertFalse($receivable->refresh()->hasOpenAccountingFollowUp());
    }

    public function test_open_follow_up_blocks_a_new_receivable_and_refunds_of_an_earlier_draft_for_the_loan(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $draftEarlier = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $rejected = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->historyLog($rejected, [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')]);
        app(RejectInsuranceReceivableApprovalAction::class)->handle($rejected, $approver, 'Cannot be formed.');
        $maker = User::factory()->create(['branch_office_id' => BranchOffice::query()->where('branch_code', '001')->value('id')]);
        $maker->assignRole('branch_maker');

        $this->assertSame('loan_account_number', $this->swallowKey(fn () => app(CreateInsuranceReceivableAction::class)->handle(['loan_account_number' => '3010000000000001'], $maker)));

        $this->fakeCore(repayment: [], gl: fn () => Http::response($this->ok()), history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')], nextDueDate: '20260614');
        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($draftEarlier, $approver));

        $this->assertSame(0, $this->sentCount(self::GL_URL), 'A refund was posted while another receivable of the loan has an open Accounting follow-up.');
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, $draftEarlier->refresh()->workflow_status);
    }

    public function test_replacement_receivable_does_not_refund_journals_already_settled_for_the_loan(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $earlier = InsuranceReceivable::factory()->create(['loan_account_number' => '3010000000000001', 'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_REJECTED]);
        GlToGlTransaction::query()->create([
            'insurance_receivable_id' => $earlier->id,
            'purpose' => GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND,
            'idempotency_key' => "ir:{$earlier->id}:post-death-refund:J-REFUNDED",
            'attempt_no' => 1,
            'status' => GlToGlTransaction::STATUS_SUCCESS,
        ]);
        $earlier->stageLogs()->create(['event' => 'accounting_follow_up_opened', 'metadata' => ['owed' => [['journal_number' => 'J-MANUAL']]]]);
        $earlier->stageLogs()->create(['event' => 'accounting_follow_up_closed', 'metadata' => ['dispositions' => [['journal_number' => 'J-MANUAL', 'disposition' => CloseAccountingFollowUpAction::DISPOSITION_REFUNDED_MANUALLY, 'core_reference' => 'J-HAND']]]]);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [], gl: fn () => Http::response($this->ok()), history: [
            $this->payment('2026-06-20', '1500.00', 'J-REFUNDED'),
            $this->payment('2026-06-25', '1500.00', 'J-MANUAL'),
            $this->payment('2026-06-28', '1500.00', 'J-NEW'),
        ], nextDueDate: '20260614');

        app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver);

        $this->assertSame(1, $this->sentCount(self::GL_URL));
        $this->assertStringEndsWith(':J-NEW', (string) $this->refund()?->idempotency_key);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->refresh()->workflow_status);
    }

    // Codex follow-up review #1: an unsettled refund of another receivable of the loan must stop a second refund of the journal.
    public function test_unsettled_refund_of_another_receivable_blocks_refunding_the_same_journal(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $other = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        GlToGlTransaction::query()->create([
            'insurance_receivable_id' => $other->id,
            'purpose' => GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND,
            'idempotency_key' => "ir:{$other->id}:post-death-refund:J-AUTODEBIT",
            'attempt_no' => 1,
            'status' => GlToGlTransaction::STATUS_UNKNOWN_TIMEOUT,
            'resolution_status' => GlToGlTransaction::RESOLUTION_STATUS_RECONCILIATION_REQUIRED,
        ]);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [], gl: fn () => Http::response($this->ok()), history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')], nextDueDate: '20260614');

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));

        $this->assertSame(0, $this->sentCount(self::GL_URL), 'Journal refunded again while the other receivable\'s refund of it may have posted.');
    }

    // Codex follow-up review #2: a journal one follow-up already settled must not be refunded by hand again via another.
    public function test_journal_settled_by_one_follow_up_cannot_be_refunded_again_through_another(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        [$first, $second] = [$this->accountingValidationReceivable($this->userWithRoles(['it_user'])), $this->accountingValidationReceivable($this->userWithRoles(['it_user']))];
        foreach ([$first, $second] as $receivable) {
            $this->historyLog($receivable, [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')]);
            app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Duplicate.');
        }
        $capture = $this->capture(CloseAccountingFollowUpAction::CAPTURE_DIRECTORY);
        $refunded = fn (string $reference): array => [['journal_number' => 'J-AUTODEBIT', 'disposition' => CloseAccountingFollowUpAction::DISPOSITION_REFUNDED_MANUALLY, 'core_reference' => $reference]];
        app(CloseAccountingFollowUpAction::class)->handle($first->refresh(), $approver, 'Refunded.', $capture, $refunded('J-MANUAL-1'));

        $this->assertSame('dispositions', $this->swallowKey(fn () => app(CloseAccountingFollowUpAction::class)->handle($second->refresh(), $approver, 'Refunded.', $capture, $refunded('J-MANUAL-2'))));
        $this->assertNull($this->swallowKey(fn () => app(CloseAccountingFollowUpAction::class)->handle($second->refresh(), $approver, 'Already refunded via the first receivable.', $capture, [])));
    }

    // Codex re-review #1: Reject must not hand a journal to manual refund while another receivable's refund of it may have posted.
    public function test_reject_is_blocked_while_another_receivable_of_the_loan_has_an_unsettled_refund(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $other = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        GlToGlTransaction::query()->create([
            'insurance_receivable_id' => $other->id,
            'purpose' => GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND,
            'idempotency_key' => "ir:{$other->id}:post-death-refund:J-AUTODEBIT",
            'attempt_no' => 1,
            'status' => GlToGlTransaction::STATUS_UNKNOWN_TIMEOUT,
            'resolution_status' => GlToGlTransaction::RESOLUTION_STATUS_RECONCILIATION_REQUIRED,
        ]);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->historyLog($receivable, [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')]);

        $this->assertSame('post_death_refund', $this->swallowKey(fn () => app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Duplicate.')));
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, $receivable->refresh()->workflow_status);
    }

    // Codex re-review #2: a bank OPER installment of another receivable, posted without a known journal, is not the debtor's money.
    public function test_unsettled_installment_of_another_receivable_blocks_refunds_and_reject(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $other = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $other->installmentRepayment()->create([
            'account_number' => '3010000000000001',
            'branch_code' => '001',
            'installment_amount' => '1500.00',
            'loan_outstanding_before' => '10000.00',
            'date_of_death' => '2026-06-14',
            'status' => InsuranceReceivableInstallmentRepayment::STATUS_VERIFICATION_FAILED_AFTER_EXECUTION,
        ])->attempts()->create(['attempt_no' => 1, 'reference_number' => 'IRREP9-9001', 'request_payload' => [], 'status' => 'success']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [], gl: fn () => Http::response($this->ok()), history: [$this->payment('2026-06-30', '1500.00', 'J-OTHER-OPER')], nextDueDate: '20260614');

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));

        $this->assertSame(0, $this->sentCount(self::GL_URL), 'The other receivable\'s OPER installment (journal unknown) was refunded to the debtor.');
        $this->historyLog($receivable, [$this->payment('2026-06-30', '1500.00', 'J-OTHER-OPER')]);
        $this->assertNotNull($this->swallowKey(fn () => app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $approver, 'Duplicate.')));
    }

    // Codex follow-up review #4: closing an unassessed follow-up with no journals needs an explicit "nothing was owed".
    public function test_unassessed_follow_up_cannot_close_with_no_journals_without_confirmation(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Cannot be formed.');

        $this->assertSame('dispositions', $this->swallowKey(fn () => app(CloseAccountingFollowUpAction::class)->handle(
            $receivable->refresh(), $approver, 'Checked Core.', $this->capture(CloseAccountingFollowUpAction::CAPTURE_DIRECTORY), [],
        )));
        $this->assertNull($this->swallowKey(fn () => app(CloseAccountingFollowUpAction::class)->handle(
            $receivable->refresh(), $approver, 'Checked Core.', $this->capture(CloseAccountingFollowUpAction::CAPTURE_DIRECTORY), [], nothingOwedConfirmed: true,
        )));
    }

    // Codex follow-up review #5: the AV submitter holding accounting_approver cannot decide the refund dispositions.
    public function test_av_submitter_with_approver_role_cannot_close_the_follow_up(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $itApprover = $this->userWithRoles(['it_user', 'accounting_approver']);
        $receivable = $this->accountingValidationReceivable($itApprover);
        $this->historyLog($receivable, [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')]);
        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable, $approver, 'Cannot be formed.');

        $this->assertSame('authorization', $this->swallowKey(fn () => app(CloseAccountingFollowUpAction::class)->handle(
            $receivable->refresh(), $itApprover, 'Not required.', $this->capture(CloseAccountingFollowUpAction::CAPTURE_DIRECTORY),
            [['journal_number' => 'J-AUTODEBIT', 'disposition' => CloseAccountingFollowUpAction::DISPOSITION_NOT_REQUIRED]],
        )));
    }

    // Rule 7: a refund attempt left pending (process died mid-call) gets the evidence-based exit once Core has settled.
    public function test_refund_stuck_pending_can_be_resolved_after_core_settles(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        GlToGlTransaction::query()->create([
            'insurance_receivable_id' => $receivable->id,
            'purpose' => GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND,
            'idempotency_key' => "ir:{$receivable->id}:post-death-refund:J-AUTODEBIT",
            'attempt_no' => 1,
            'status' => GlToGlTransaction::STATUS_PENDING,
            'request_payload' => ['amount' => '1500.00'],
        ]);
        $this->assertFalse($receivable->canReconcileEarlyTerminationTopUp());

        Carbon::setTestNow(now()->addMinutes(16));
        $this->assertTrue($receivable->canReconcileEarlyTerminationTopUp());
        app(ResolveEarlyTerminationTopUpReconciliationAction::class)->handle(
            $receivable, GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, $approver, 'Not in Core.', $this->capture('gl-to-gl-resolutions'),
        );

        $this->assertTrue($this->refund()?->canRetry());
    }

    public function test_installment_repayment_stuck_processing_can_be_resolved_after_core_settles(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $receivable->installmentRepayment()->create([
            'account_number' => '3010000000000001',
            'branch_code' => '001',
            'installment_amount' => '1500.00',
            'loan_outstanding_before' => '10000.00',
            'date_of_death' => '2026-06-14',
            'status' => InsuranceReceivableInstallmentRepayment::STATUS_PROCESSING,
        ])->attempts()->create(['attempt_no' => 1, 'reference_number' => 'IRREP1-1001', 'request_payload' => [], 'status' => InsuranceReceivableInstallmentRepaymentAttempt::STATUS_PROCESSING]);
        $this->assertFalse($receivable->refresh()->canResolveInstallmentRepayment());

        Carbon::setTestNow(now()->addMinutes(16));
        $this->assertTrue($receivable->refresh()->canResolveInstallmentRepayment());
        app(ResolveInstallmentRepaymentAction::class)->handle($receivable, $approver, 'Not in Core.', InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_NOT_POSTED, $this->capture());

        $this->assertSame(InsuranceReceivableInstallmentRepayment::STATUS_FAILED, $receivable->installmentRepayment()->sole()->status);
    }

    public function test_resolving_a_repayment_as_posted_requires_journal_and_capture(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [['responseCode' => '07', 'description' => 'IN PROGRESS', 'data' => []]], gl: fn () => Http::response($this->ok()), history: []);
        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $this->repaymentPosted = true;
        $posted = InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_POSTED;

        $this->assertStringContainsString('journal', (string) $this->swallow(fn () => app(ResolveInstallmentRepaymentAction::class)->handle($receivable->refresh(), $approver, 'notes', $posted, $this->capture(), ' ')));
        $this->assertStringContainsString('capture', (string) $this->swallow(fn () => app(ResolveInstallmentRepaymentAction::class)->handle($receivable->refresh(), $approver, 'notes', $posted, 'elsewhere/x.png', 'J-OWN')));
        $this->assertSame(InsuranceReceivableInstallmentRepayment::STATUS_UNKNOWN_TIMEOUT, InsuranceReceivableInstallmentRepayment::query()->sole()->status);
    }

    // Codex re-review #5: an ambiguous repayment that Core never posted can be resolved as not posted, then retried.
    public function test_ambiguous_repayment_resolved_not_posted_after_settling_can_be_retried(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [['responseCode' => '07', 'description' => 'IN PROGRESS', 'data' => []], $this->ok(['journalId' => 'J-OWN'])], gl: fn () => Http::response($this->ok()), history: []);
        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $notPosted = fn () => $this->swallow(fn () => app(ResolveInstallmentRepaymentAction::class)->handle(
            $receivable->refresh(), $approver, 'Not in Core.', InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_NOT_POSTED, $this->capture(),
        ));

        $this->assertStringContainsString('may still post', (string) $notPosted());

        Carbon::setTestNow(now()->addMinutes(16));
        $this->assertNull($notPosted());
        $this->assertTrue(InsuranceReceivableInstallmentRepayment::query()->sole()->canRetry());

        app(RetryInstallmentRepaymentAction::class)->handle($receivable->refresh(), $approver);
        $this->assertSame(2, $this->sentCount(self::REPAY_URL));
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->refresh()->workflow_status);
    }

    // A5: a post-death refund whose Core outcome is unknown can be resolved with a capture, then AV completes without a second post.
    public function test_unknown_refund_resolved_as_posted_lets_accounting_validation_finish(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [], gl: fn () => Http::sequence()->push('', 504)->whenEmpty(Http::response($this->ok())), history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')], nextDueDate: '20260614');
        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));

        app(ResolveEarlyTerminationTopUpReconciliationAction::class)->handle(
            $receivable->refresh(), GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, $approver, 'Posted per Core capture.', $this->capture('gl-to-gl-resolutions'),
        );
        app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $approver);

        $this->assertSame(1, $this->sentCount(self::GL_URL));
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->refresh()->workflow_status);
    }

    // Codex review R1: an unresolved refund from an earlier day must still block AV after the snapshot refresh drops its journal.
    public function test_unresolved_refund_blocks_accounting_validation_after_history_refresh(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-30 23:50:00', 'Asia/Jakarta'));
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [], gl: fn () => Http::response(['responseCode' => '07', 'description' => 'IN PROGRESS', 'data' => []]), history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')], nextDueDate: '20260614');
        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        $this->assertSame(GlToGlTransaction::STATUS_UNKNOWN_TIMEOUT, $this->refund()?->status);

        Carbon::setTestNow(Carbon::parse('2026-07-01 08:00:00', 'Asia/Jakarta'));
        $this->historyOverride = [];
        $error = $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $approver));

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, $receivable->refresh()->workflow_status, 'AV finished while the refund outcome in Core is still unknown. Error: '.($error ?? 'none'));
    }

    // Codex review R2: a repayment Core confirmed without a journal must not let its own OPER journal be refunded.
    public function test_repayment_posted_without_journal_is_not_refunded_to_the_debtor(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [$this->ok()], gl: fn () => Http::response($this->ok()), history: [$this->payment('2026-06-30', '1500.00', 'J-OWN')]);

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));

        $this->assertNull($this->refund(), 'The OPER repayment (journal unknown to the app) was refunded to the debtor.');
    }

    // Codex review R3: a repayment resolved not posted is retryable even when the installment amount changed meanwhile.
    public function test_not_posted_repayment_retries_after_installment_amount_changed(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->accountingValidationReceivable($this->userWithRoles(['it_user']));
        $this->fakeCore(repayment: [['responseCode' => '07', 'description' => 'IN PROGRESS', 'data' => []], $this->ok(['journalId' => 'J-OWN'])], gl: fn () => Http::response($this->ok()), history: []);
        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));
        Carbon::setTestNow(now()->addMinutes(16));
        app(ResolveInstallmentRepaymentAction::class)->handle($receivable->refresh(), $approver, 'Not in Core.', InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_NOT_POSTED, $this->capture());
        $this->installmentAmount = '1600.00';

        $error = $this->swallow(fn () => app(RetryInstallmentRepaymentAction::class)->handle($receivable->refresh(), $approver));

        $this->assertSame(2, $this->sentCount(self::REPAY_URL), 'Retry after a confirmed not-posted attempt was blocked: '.($error ?? 'none'));
    }

    // Codex review R5: the AV submitter holding accounting_approver cannot decide the outcome of the AV refund.
    public function test_av_submitter_with_approver_role_cannot_resolve_the_refund(): void
    {
        $approver = $this->userWithRoles(['accounting_approver']);
        $itApprover = $this->userWithRoles(['it_user', 'accounting_approver']);
        $receivable = $this->accountingValidationReceivable($itApprover);
        $this->fakeCore(repayment: [], gl: fn () => Http::response('', 504), history: [$this->payment('2026-06-20', '1500.00', 'J-AUTODEBIT')], nextDueDate: '20260614');
        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));

        $this->swallow(fn () => app(ResolveEarlyTerminationTopUpReconciliationAction::class)->handle(
            $receivable->refresh(), GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, $itApprover, 'Self resolve.', $this->capture('gl-to-gl-resolutions'),
        ));

        $this->assertSame(GlToGlTransaction::RESOLUTION_STATUS_RECONCILIATION_REQUIRED, $this->refund()?->resolution_status, 'The AV submitter resolved the refund.');
    }

    /**
     * @return array<string, mixed>
     */
    private function followUp(InsuranceReceivable $receivable): array
    {
        return $receivable->stageLogs()->where('event', 'accounting_follow_up_opened')->sole()->metadata;
    }

    private function postedRepayment(InsuranceReceivable $receivable, string $journal): void
    {
        $receivable->installmentRepayment()->create([
            'account_number' => '3010000000000001',
            'branch_code' => '001',
            'saving_account_number' => '001000OPER',
            'installment_amount' => '1500.00',
            'loan_outstanding_before' => '10000.00',
            'date_of_death' => '2026-06-14',
            'status' => InsuranceReceivableInstallmentRepayment::STATUS_EXECUTED,
        ])->attempts()->create(['attempt_no' => 1, 'reference_number' => "IRREP{$receivable->id}-1001", 'request_payload' => [], 'status' => 'success', 'journal_id' => $journal]);
    }

    private function failedRefund(InsuranceReceivable $receivable, string $journal): void
    {
        GlToGlTransaction::query()->create([
            'insurance_receivable_id' => $receivable->id,
            'purpose' => GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND,
            'idempotency_key' => "ir:{$receivable->id}:post-death-refund:{$journal}",
            'attempt_no' => 1,
            'status' => GlToGlTransaction::STATUS_FAILED,
            'request_payload' => ['amount' => '1500.00'],
        ]);
    }

    /**
     * @param  list<string>  $history
     */
    private function historyLog(InsuranceReceivable $receivable, array $history, string $primary = '3010000000000001'): ApiIntegrationLog
    {
        return ApiIntegrationLog::query()->create([
            'service_name' => 'contract_outstanding',
            'endpoint' => '/api/v1/loans/3010000000000001/contractual',
            'method' => 'GET',
            'response_status' => 200,
            'response_body' => ['raw' => '{"requested_account":"3010000000000001","primary_account":"'.$primary.'","as_of":"2026-06-30","contract_rate":12.50,"contractual_outstanding":0,"position_source":"DWH","repayment_history":['.implode(',', $history).']}'],
            'is_success' => true,
            'related_type' => $receivable->getMorphClass(),
            'related_id' => $receivable->id,
        ]);
    }

    private function swallowKey(callable $callback): ?string
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            return array_key_first($exception->errors());
        }

        return null;
    }

    private function capture(string $directory = 'installment-repayment-resolutions'): string
    {
        Storage::fake(InsuranceReceivable::DOCUMENT_DISK);
        Storage::disk(InsuranceReceivable::DOCUMENT_DISK)->put("{$directory}/capture.png", 'core capture');

        return "{$directory}/capture.png";
    }

    /**
     * @param  list<array<string, mixed>>  $repayment
     * @param  list<string>  $history
     */
    private function fakeCore(array $repayment, callable $gl, array $history, string $nextDueDate = '20260615', bool $malformedAfterPost = false): void
    {
        $repaymentQueue = $repayment;
        $glSequence = null;

        Http::fake([
            self::LOAN_URL => function () use ($nextDueDate, $malformedAfterPost) {
                $data = [
                    'accountNumber' => '3010000000000001',
                    'altNumber' => 'ALT-1',
                    'branchCode' => '001',
                    'collectability' => '5',
                    'dpd' => 0,
                    'productID' => '301',
                    'productName' => 'Kredit Pegawai Aktif',
                    'saForLoanRepayment' => '001000OPER',
                    'loanOutStanding' => $this->repaymentPosted ? '8500.00' : '10000.00',
                    'installmentAmount' => $this->installmentAmount,
                    'nextDueDate' => $nextDueDate,
                ];

                if ($this->repaymentPosted && $malformedAfterPost) {
                    unset($data['loanOutStanding']);
                }

                return Http::response(['responseCode' => '00', 'description' => 'SUCCESS', 'data' => $data]);
            },
            'http://core.test/saving/account/balanceByAccNoOrAltNo*' => Http::response([
                'responseCode' => '00',
                'data' => ['accountNumber' => '001000OPER', 'documentStatus' => 'Active', 'availableBalance' => '2000.00', 'ledgerBalance' => '2000.00'],
            ]),
            self::REPAY_URL => function () use (&$repaymentQueue) {
                $response = array_shift($repaymentQueue) ?? $this->ok();
                $this->repaymentPosted = $this->repaymentPosted || $response['responseCode'] === '00';

                return Http::response($response);
            },
            'http://contract.test/api/v1/loans/*/contractual*' => fn () => Http::response(
                '{"requested_account":"3010000000000001","primary_account":"3010000000000001","as_of":"'.now('Asia/Jakarta')->toDateString().'","contract_rate":12.50,"contractual_outstanding":8500,"position_source":"DWH","repayment_history":['.implode(',', $this->historyOverride ?? $history).']}',
            ),
            self::GL_URL => function (Request $request) use ($gl, &$glSequence) {
                $glSequence ??= $gl($request);

                return $glSequence instanceof ResponseSequence ? $glSequence($request) : $glSequence;
            },
        ]);
    }

    private function accountingValidationReceivable(User $submitter): InsuranceReceivable
    {
        $branch = BranchOffice::query()->where('branch_code', '001')->firstOrFail();
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED,
            'loan_account_number' => '3010000000000001',
            'saving_account_for_loan_repayment' => '001000OPER',
            'original_saving_account_for_loan_repayment' => '0010000000777',
            'collectability' => '5',
            'loan_outstanding' => '10000.00',
            'date_of_death' => '2026-06-14',
        ]);

        app(ApprovalService::class)->submit($receivable, ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION, $submitter);

        return $receivable;
    }

    private function refund(): ?GlToGlTransaction
    {
        return GlToGlTransaction::query()->where('purpose', GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND)->latest('id')->first();
    }

    private function sentCount(string $url): int
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === $url)->count();
    }

    private function swallow(callable $callback): ?string
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first();
        }

        return null;
    }

    private function ok(array $data = []): array
    {
        return ['responseCode' => '00', 'description' => 'SUCCESS', 'data' => $data];
    }

    private function payment(string $date, string $total, string $journal): string
    {
        return '{"payment_date":"'.$date.'","principal":'.$total.',"interest":0.00,"penalty":0.00,"early_termination_penalty":0.00,"dwp":0.00,"total_payment":'.$total.',"journal_number":"'.$journal.'"}';
    }

    /**
     * @param  list<string>  $roles
     */
    private function userWithRoles(array $roles): User
    {
        $user = User::factory()->create(['branch_office_id' => BranchOffice::query()->where('branch_code', '000')->value('id')]);
        $user->assignRole($roles);

        return $user;
    }
}
