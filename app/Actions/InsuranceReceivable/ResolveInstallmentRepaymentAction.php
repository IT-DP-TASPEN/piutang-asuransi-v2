<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\ApiIntegrationLog;
use App\Models\ApprovalRequest;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableInstallmentRepayment;
use App\Models\InsuranceReceivableInstallmentRepaymentAttempt;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\CoreBanking\CoreBankingClient;
use App\Services\CoreBanking\CoreTransactionReferenceGenerator;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Support\CoreOutcomeResolution;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ResolveInstallmentRepaymentAction
{
    public const CAPTURE_DIRECTORY = 'installment-repayment-resolutions';

    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly CoreBankingClient $coreBankingClient,
        private readonly PrepareAccountingValidationContractOutstandingAction $contractOutstandingAction,
        private readonly ProcessPostDeathAutodebitRefundAction $postDeathRefundAction,
        private readonly InsuranceReceivableStageLogger $stageLogger,
        private readonly CoreTransactionReferenceGenerator $referenceGenerator,
    ) {}

    /**
     * Posted: the resolver confirms the repayment's Core journal from the capture; it is stored on the attempt before the
     * post-death refund runs, so the refund never pays the bank's own OPER repayment back to the debtor.
     * Not posted: only for an unknown Core outcome, after Core has settled (D11); the repayment becomes retryable.
     */
    public function handle(
        InsuranceReceivable $insuranceReceivable,
        User $user,
        ?string $notes = null,
        string $outcome = InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_POSTED,
        ?string $capturePath = null,
        ?string $journalId = null,
    ): InsuranceReceivable {
        if (! in_array($outcome, [
            InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_POSTED,
            InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_NOT_POSTED,
        ], true)) {
            throw ValidationException::withMessages(['outcome' => 'Choose whether Core posted the installment repayment.']);
        }

        if (trim((string) $notes) === '') {
            throw ValidationException::withMessages(['notes' => 'Resolution notes are required.']);
        }

        CoreOutcomeResolution::assertCapture($capturePath, self::CAPTURE_DIRECTORY);
        $journalId = trim((string) $journalId);
        $posted = $outcome === InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_POSTED;

        if ($posted && $journalId === '') {
            throw ValidationException::withMessages(['journal_id' => 'Enter the Core journal number of the repayment from the capture.']);
        }

        return ApproveAccountingValidationAction::whileLocked($insuranceReceivable, function () use ($insuranceReceivable, $user, $notes, $capturePath, $journalId, $posted): InsuranceReceivable {
            return $this->resolve($insuranceReceivable, $user, (string) $notes, (string) $capturePath, $journalId, $posted);
        });
    }

    private function resolve(InsuranceReceivable $insuranceReceivable, User $user, string $notes, string $capturePath, string $journalId, bool $posted): InsuranceReceivable
    {
        $lock = Cache::lock("insurance-receivable:{$insuranceReceivable->getKey()}:accounting-installment-repayment", 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'installment_repayment' => 'Installment repayment is already being processed.',
            ]);
        }

        try {
            $context = $this->prepare($insuranceReceivable, $user);
            /** @var InsuranceReceivableInstallmentRepayment $repayment */
            $repayment = $context['repayment'];
            /** @var ApprovalRequest $request */
            $request = $context['request'];

            if (! $posted) {
                $this->resolveNotPosted($repayment, $request, $user, $notes, $capturePath);

                return $insuranceReceivable->refresh();
            }

            $result = $this->coreBankingClient->inquireLoan(
                accountNumber: $repayment->account_number,
                related: $repayment,
                requestedBy: $user,
            );

            if ($result['response_code'] !== '00') {
                $this->recordFailedResolve($repayment, $result, $this->resultMessage($result, 'Manual repayment verification failed.'), $user);

                throw ValidationException::withMessages([
                    'installment_repayment' => $this->resultMessage($result, 'Manual repayment verification failed.'),
                ]);
            }

            $afterOutstanding = $this->moneyDecimal($result['data']['loanOutStanding'] ?? null, 'Loan outstanding');
            $beforeOutstanding = BigDecimal::of((string) $repayment->loan_outstanding_before);

            if (! $afterOutstanding->isLessThan($beforeOutstanding)) {
                $message = 'Loan outstanding has not decreased after manual repayment.';
                $this->recordFailedResolve(
                    repayment: $repayment,
                    result: $result,
                    message: $message,
                    user: $user,
                    loanOutstandingAfter: (string) $afterOutstanding->toScale(2, RoundingMode::HalfUp),
                );

                throw ValidationException::withMessages([
                    'installment_repayment' => $message,
                ]);
            }

            DB::transaction(function () use ($insuranceReceivable, $repayment, $request, $result, $afterOutstanding, $user, $notes, $capturePath, $journalId): void {
                $locked = InsuranceReceivableInstallmentRepayment::query()
                    ->whereKey($repayment->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $locked->canResolve()) {
                    throw ValidationException::withMessages([
                        'installment_repayment' => 'Installment repayment cannot be resolved in its current state.',
                    ]);
                }

                $receivable = InsuranceReceivable::query()
                    ->whereKey($insuranceReceivable->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $this->forceFillLoanSnapshot($receivable, $result['data']);
                $receivable->save();

                $locked->forceFill([
                    'post_repayment_inquiry_api_integration_log_id' => $result['log_id'],
                    'loan_outstanding_after' => (string) $afterOutstanding->toScale(2, RoundingMode::HalfUp),
                    'status' => InsuranceReceivableInstallmentRepayment::STATUS_RESOLVED_MANUALLY,
                    'response_code' => $result['response_code'],
                    'response_description' => $result['description'],
                    'response_payload' => $this->responsePayload($result),
                    'last_error_message' => null,
                    'resolution_outcome' => InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_POSTED,
                    'resolution_payload' => [
                        'verification' => 'loan_outstanding_decreased',
                        'api_integration_log_id' => $result['log_id'],
                        'loan_outstanding_before' => (string) $locked->loan_outstanding_before,
                        'loan_outstanding_after' => (string) $afterOutstanding->toScale(2, RoundingMode::HalfUp),
                        'journal_id' => $journalId,
                        ...CoreOutcomeResolution::capturePayload($capturePath),
                    ],
                    'resolution_notes' => $notes,
                    'resolved_by' => $user->id,
                    'resolved_at' => now(),
                ])->save();

                $this->stageLogger->log(
                    receivable: $receivable,
                    event: 'accounting_validation_installment_repayment_resolved',
                    fromStatus: null,
                    toStatus: InsuranceReceivableInstallmentRepayment::STATUS_RESOLVED_MANUALLY,
                    description: $notes ?: 'Manual installment repayment verified.',
                    metadata: ['installment_repayment_id' => $locked->id],
                    actor: $user,
                    approvalRequest: $request,
                    apiLog: $this->apiLog($result['log_id']),
                );

                $this->recordJournal($locked, $journalId, $user);
            });

            $businessDate = now('Asia/Jakarta')->toDateString();
            $this->postDeathRefundAction->handle(
                $this->contractOutstandingAction->handle($insuranceReceivable->refresh(), $user, $businessDate),
                $user,
            );
            $this->approvalService->approveCurrentStep($request->refresh(), $user, $notes);

            return $insuranceReceivable->refresh();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{repayment: InsuranceReceivableInstallmentRepayment, request: ApprovalRequest}
     */
    private function prepare(InsuranceReceivable $insuranceReceivable, User $user): array
    {
        return DB::transaction(function () use ($insuranceReceivable, $user): array {
            $locked = InsuranceReceivable::query()
                ->whereKey($insuranceReceivable->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $request = $this->activeAccountingRequest($locked);

            if (! $this->approvalService->canActOnCurrentStep($request, $user)) {
                throw ValidationException::withMessages([
                    'approval' => 'You cannot act on this Accounting Validation step.',
                ]);
            }

            $repayment = InsuranceReceivableInstallmentRepayment::query()
                ->where('insurance_receivable_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if (! $repayment instanceof InsuranceReceivableInstallmentRepayment || ! $repayment->canResolve()) {
                throw ValidationException::withMessages([
                    'installment_repayment' => 'Installment repayment cannot be resolved in its current state.',
                ]);
            }

            return [
                'repayment' => $repayment,
                'request' => $request,
            ];
        });
    }

    private function activeAccountingRequest(InsuranceReceivable $insuranceReceivable): ApprovalRequest
    {
        $request = $insuranceReceivable->approvalRequests()
            ->where('workflow_code', ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION)
            ->where('status', ApprovalRequest::STATUS_SUBMITTED)
            ->latest('id')
            ->first();

        if (! $request instanceof ApprovalRequest) {
            throw ValidationException::withMessages([
                'approval' => 'Active Accounting Validation approval request not found.',
            ]);
        }

        return $request;
    }

    /**
     * The journal belongs to the attempt that reached Core; a repayment done by hand in Core gets its own attempt row.
     */
    private function recordJournal(InsuranceReceivableInstallmentRepayment $repayment, string $journalId, User $user): void
    {
        $attempt = $repayment->attempts()->lockForUpdate()->latest('id')->first();

        if ($attempt instanceof InsuranceReceivableInstallmentRepaymentAttempt
            && $attempt->status !== InsuranceReceivableInstallmentRepaymentAttempt::STATUS_FAILED) {
            if ($attempt->journal_id !== null && $attempt->journal_id !== $journalId) {
                throw ValidationException::withMessages([
                    'journal_id' => "Core returned journal {$attempt->journal_id} for this repayment, not {$journalId}.",
                ]);
            }

            $attempt->forceFill([
                'status' => InsuranceReceivableInstallmentRepaymentAttempt::STATUS_SUCCESS,
                'journal_id' => $journalId,
            ])->save();

            return;
        }

        $attemptNo = ((int) $repayment->attempts()->max('attempt_no')) + 1;
        $repayment->attempts()->create([
            'attempt_no' => $attemptNo,
            'reference_number' => $this->referenceGenerator->installmentRepayment($repayment->insurance_receivable_id, $repayment->id, $attemptNo),
            'journal_id' => $journalId,
            'status' => InsuranceReceivableInstallmentRepaymentAttempt::STATUS_SUCCESS,
            'error_message' => 'Repayment posted manually in Core; recorded at resolve.',
            'executed_by' => $user->id,
            'executed_at' => now(),
        ]);
    }

    private function resolveNotPosted(
        InsuranceReceivableInstallmentRepayment $repayment,
        ApprovalRequest $request,
        User $user,
        string $notes,
        string $capturePath,
    ): void {
        DB::transaction(function () use ($repayment, $request, $user, $notes, $capturePath): void {
            $locked = InsuranceReceivableInstallmentRepayment::query()
                ->whereKey($repayment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($locked->status, [
                InsuranceReceivableInstallmentRepayment::STATUS_UNKNOWN_TIMEOUT,
                InsuranceReceivableInstallmentRepayment::STATUS_RECONCILIATION_REQUIRED,
            ], true)) {
                throw ValidationException::withMessages([
                    'outcome' => 'Only a repayment whose Core outcome is unknown can be resolved as not posted.',
                ]);
            }

            $attempt = $locked->attempts()->lockForUpdate()->latest('id')->first();

            if ($attempt?->status === InsuranceReceivableInstallmentRepaymentAttempt::STATUS_SUCCESS) {
                throw ValidationException::withMessages([
                    'outcome' => 'Core already confirmed this repayment as posted; resolve it as posted.',
                ]);
            }

            CoreOutcomeResolution::assertSettled($attempt?->created_at, 'installment repayment');

            $attempt->forceFill([
                'status' => InsuranceReceivableInstallmentRepaymentAttempt::STATUS_FAILED,
                'error_message' => "Resolved as not posted in Core: {$notes}",
            ])->save();

            $locked->forceFill([
                'status' => InsuranceReceivableInstallmentRepayment::STATUS_FAILED,
                'last_error_message' => "Resolved as not posted in Core: {$notes}",
                'resolution_outcome' => InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_NOT_POSTED,
                'resolution_payload' => ['attempt_id' => $attempt->id, ...CoreOutcomeResolution::capturePayload($capturePath)],
                'resolution_notes' => $notes,
                'resolved_by' => $user->id,
                'resolved_at' => now(),
            ])->save();

            $this->stageLogger->log(
                receivable: $locked->insuranceReceivable,
                event: 'accounting_validation_installment_repayment_resolved_not_posted',
                fromStatus: $repayment->status,
                toStatus: InsuranceReceivableInstallmentRepayment::STATUS_FAILED,
                description: $notes,
                metadata: ['installment_repayment_id' => $locked->id, 'attempt_id' => $attempt->id],
                actor: $user,
                approvalRequest: $request,
            );
        });
    }

    private function recordFailedResolve(
        InsuranceReceivableInstallmentRepayment $repayment,
        array $result,
        string $message,
        User $user,
        ?string $loanOutstandingAfter = null,
    ): void {
        DB::transaction(function () use ($repayment, $result, $message, $loanOutstandingAfter): void {
            InsuranceReceivableInstallmentRepayment::query()
                ->whereKey($repayment->getKey())
                ->lockForUpdate()
                ->firstOrFail()
                ->forceFill([
                    'post_repayment_inquiry_api_integration_log_id' => $result['log_id'],
                    'loan_outstanding_after' => $loanOutstandingAfter,
                    'response_code' => $result['response_code'],
                    'response_description' => $result['description'],
                    'response_payload' => $this->responsePayload($result),
                    'last_error_message' => $message,
                ])
                ->save();
        });

        $repayment->refresh();
        $this->stageLogger->log(
            receivable: $repayment->insuranceReceivable,
            event: 'accounting_validation_installment_repayment_resolve_failed',
            fromStatus: null,
            toStatus: $repayment->status,
            description: $message,
            metadata: ['installment_repayment_id' => $repayment->id],
            actor: $user,
            apiLog: $this->apiLog($result['log_id']),
        );
    }

    private function forceFillLoanSnapshot(InsuranceReceivable $receivable, array $data): void
    {
        $branchCode = $this->stringValue($data['branchCode'] ?? null);

        if ($branchCode !== null && $branchCode !== trim((string) $receivable->branch_code)) {
            throw ValidationException::withMessages([
                'loan_account_number' => "Loan branch {$branchCode} does not match receivable branch {$receivable->branch_code}.",
            ]);
        }

        $receivable->forceFill([
            'loan_account_number' => $this->stringValue($data['accountNumber'] ?? null) ?? $receivable->loan_account_number,
            'alt_number' => $this->stringValue($data['altNumber'] ?? null),
            'collectability' => $this->stringValue($data['collectability'] ?? null),
            'dpd' => $this->integerValue($data['dpd'] ?? null),
            'saving_account_for_loan_repayment' => $this->stringValue($data['saForLoanRepayment'] ?? null),
            'loan_outstanding' => (string) $this->moneyDecimal($data['loanOutStanding'] ?? null, 'Loan outstanding')->toScale(2, RoundingMode::HalfUp),
            'inquiry_completed_at' => now(),
        ]);
    }

    private function responsePayload(array $result): array
    {
        return [
            'status' => $result['status'],
            'response_code' => $result['response_code'],
            'description' => $result['description'],
            'data' => $result['data'],
            'raw_body' => $result['raw_body'],
            'log_id' => $result['log_id'],
            'error_message' => $result['error_message'],
        ];
    }

    private function resultMessage(array $result, string $fallback): string
    {
        return $result['description']
            ?: $result['error_message']
            ?: $fallback;
    }

    private function apiLog(mixed $id): ?ApiIntegrationLog
    {
        return $id === null ? null : ApiIntegrationLog::query()->find($id);
    }

    private function stringValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return trim((string) $value);
    }

    private function integerValue(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function moneyDecimal(mixed $value, string $label): BigDecimal
    {
        if ($value === null || $value === '') {
            throw ValidationException::withMessages(['amount' => "{$label} is required."]);
        }

        if (is_float($value)) {
            throw ValidationException::withMessages(['amount' => "{$label} must be a decimal string."]);
        }

        try {
            return BigDecimal::of(str_replace(',', '', trim((string) $value)))->toScale(2, RoundingMode::HalfUp);
        } catch (Throwable) {
            throw ValidationException::withMessages(['amount' => "{$label} must be numeric."]);
        }
    }
}
