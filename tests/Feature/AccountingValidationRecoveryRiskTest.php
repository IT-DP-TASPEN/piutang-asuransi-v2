<?php

namespace Tests\Feature;

use App\Actions\InsuranceReceivable\ApproveInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\RejectInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\ResolveEarlyTerminationTopUpReconciliationAction;
use App\Actions\InsuranceReceivable\ResolveInstallmentRepaymentAction;
use App\Actions\InsuranceReceivable\RetryInstallmentRepaymentAction;
use App\Actions\InsuranceReceivable\ReturnInsuranceReceivableApprovalAction;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableInstallmentRepayment;
use App\Models\InsuranceReceivableInstallmentRepaymentAttempt;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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

        $this->swallow(fn () => app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $approver));

        $this->assertNull($this->refund(), 'The bank OPER repayment of the earlier receivable was refunded to the debtor.');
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
