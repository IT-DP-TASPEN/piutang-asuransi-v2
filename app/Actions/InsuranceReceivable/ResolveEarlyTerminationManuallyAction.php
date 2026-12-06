<?php

namespace App\Actions\InsuranceReceivable;

use App\Jobs\RunKolekRpaJob;
use App\Models\ApiIntegrationLog;
use App\Models\ApprovalRequest;
use App\Models\EarlyTerminationTransaction;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\CoreBanking\CoreBankingClient;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Support\CoreOutcomeResolution;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ResolveEarlyTerminationManuallyAction
{
    public function __construct(
        private readonly InsuranceReceivableStageLogger $stageLogger,
        private readonly CoreBankingClient $coreBankingClient,
        private readonly ApprovalService $approvalService,
    ) {}

    public function handle(InsuranceReceivable $insuranceReceivable, User $user, ?string $notes = null, ?string $capturePath = null): InsuranceReceivable
    {
        if ($insuranceReceivable->isLegacyOrigin()) {
            throw ValidationException::withMessages([
                'origin_type' => 'Legacy receivables cannot enter Early Termination.',
            ]);
        }

        $lock = Cache::lock("insurance-receivable:{$insuranceReceivable->getKey()}:resolve-early-termination", 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'system_status' => 'Early termination resolution verification is already in progress.',
            ]);
        }

        try {
            $eligibility = DB::transaction(function () use ($insuranceReceivable, $user): array {
                $locked = InsuranceReceivable::query()
                    ->whereKey($insuranceReceivable->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $context = $this->assertEligible($locked, $user);

                return [
                    'receivable' => $locked,
                    'manual_approval_request_id' => $context['manual_approval_request_id'],
                ];
            });
            /** @var InsuranceReceivable $eligible */
            $eligible = $eligibility['receivable'];
            $manualApprovalRequestId = $eligibility['manual_approval_request_id'];
            $latestAttempt = $eligible->earlyTerminationTransactions()->latest('id')->first();

            // Loan closure (77) does not prove which attempt posted: an ambiguous attempt needs the Core capture too (D2).
            $ambiguous = $latestAttempt instanceof EarlyTerminationTransaction && $latestAttempt->awaitsReconciliation();

            if ($ambiguous && trim((string) $notes) === '') {
                throw ValidationException::withMessages([
                    'notes' => 'Resolution notes are required for unknown Early Termination reconciliation.',
                ]);
            }

            if ($ambiguous) {
                CoreOutcomeResolution::assertCapture($capturePath, ResolveEarlyTerminationNotPostedAction::CAPTURE_DIRECTORY);
            }

            $loanAccountNumber = trim((string) $eligible->loan_account_number);
            $result = $this->coreBankingClient->inquireLoan(
                accountNumber: $loanAccountNumber,
                related: $eligible,
                requestedBy: $user,
            );
            $apiLog = $result['log_id'] === null
                ? null
                : ApiIntegrationLog::query()->find($result['log_id']);

            if ($result['response_code'] !== '77') {
                throw ValidationException::withMessages([
                    'loan_account_number' => $this->verificationFailureMessage($result),
                ]);
            }

            return DB::transaction(function () use (
                $insuranceReceivable,
                $user,
                $notes,
                $loanAccountNumber,
                $result,
                $apiLog,
                $manualApprovalRequestId,
                $ambiguous,
                $capturePath,
            ): InsuranceReceivable {
                $locked = InsuranceReceivable::query()
                    ->whereKey($insuranceReceivable->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $context = $this->assertEligible($locked, $user);

                if ($context['manual_approval_request_id'] !== $manualApprovalRequestId) {
                    throw ValidationException::withMessages([
                        'approval' => 'Manual Early Termination verification approval changed during verification.',
                    ]);
                }

                if (trim((string) $locked->loan_account_number) !== $loanAccountNumber) {
                    throw ValidationException::withMessages([
                        'loan_account_number' => 'Loan account number changed during manual Early Termination verification.',
                    ]);
                }

                $fromWorkflowStatus = $locked->workflow_status;
                $fromSystemStatus = $locked->system_status;
                $makerSubmittedNotes = $manualApprovalRequestId === null
                    ? null
                    : $this->makerSubmittedNotes($manualApprovalRequestId);

                if ($manualApprovalRequestId !== null) {
                    $this->approvalService->approveCurrentStep(ApprovalRequest::query()->findOrFail($manualApprovalRequestId), $user, $notes);
                }

                $locked->forceFill([
                    'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_RESOLVED,
                    'system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_RESOLVED,
                    'last_error_message' => null,
                    'early_termination_resolved_at' => now(),
                ])->save();

                RunKolekRpaJob::dispatch($locked->id, RunKolekRpaJob::OPERATION_RESTORE_REPAYMENT_ACCOUNT)->afterCommit();

                $attempt = $locked->earlyTerminationTransactions()->latest('id')->first();

                if ($attempt instanceof EarlyTerminationTransaction
                    && in_array($attempt->status, [
                        EarlyTerminationTransaction::STATUS_FAILED,
                        EarlyTerminationTransaction::STATUS_UNKNOWN_TIMEOUT,
                    ], true)) {
                    $attempt->forceFill([
                        'resolution_status' => EarlyTerminationTransaction::RESOLUTION_STATUS_RESOLVED,
                        'resolution_outcome' => EarlyTerminationTransaction::RESOLUTION_OUTCOME_POSTED,
                        'resolution_reason' => 'Loan closure verified by Core inquiry.',
                        'resolution_payload' => [
                            'verification_response_code' => $result['response_code'],
                            'verification_response_description' => $result['description'],
                            'api_integration_log_id' => $apiLog?->id,
                            'loan_account_number' => $loanAccountNumber,
                            ...($ambiguous ? CoreOutcomeResolution::capturePayload((string) $capturePath) : []),
                        ],
                        'resolution_notes' => $notes,
                        'resolved_by' => $user->id,
                        'resolved_at' => now(),
                    ])->save();
                }

                $this->stageLogger->log(
                    receivable: $locked,
                    event: 'early_termination_resolved_after_manual_core_execution',
                    fromStatus: $fromSystemStatus,
                    toStatus: InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_RESOLVED,
                    description: $notes ?: 'Early termination was executed manually in core and verified via loan inquiry response code 77.',
                    metadata: [
                        'from_workflow_status' => $fromWorkflowStatus,
                        'to_workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_RESOLVED,
                        'from_system_status' => $fromSystemStatus,
                        'to_system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_RESOLVED,
                        'verification_response_code' => $result['response_code'],
                        'verification_response_description' => $result['description'],
                        'api_integration_log_id' => $apiLog?->id,
                        'loan_account_number' => $loanAccountNumber,
                        'manual_approval_request_id' => $manualApprovalRequestId,
                        'maker_submitted_notes' => $makerSubmittedNotes,
                        'approver_notes' => $notes,
                    ],
                    actor: $user,
                    apiLog: $apiLog,
                );

                return $locked->refresh();
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{manual_approval_request_id: int|null}
     */
    private function assertEligible(InsuranceReceivable $insuranceReceivable, User $user): array
    {
        if (! $insuranceReceivable->canResolveEarlyTermination()) {
            throw ValidationException::withMessages([
                'system_status' => 'Only failed or manually executed Early Termination can be resolved.',
            ]);
        }

        if (! $user->can('resolveEarlyTermination', $insuranceReceivable)) {
            throw ValidationException::withMessages([
                'permission' => 'Only accounting approver can resolve Early Termination.',
            ]);
        }

        if (trim((string) $insuranceReceivable->loan_account_number) === '') {
            throw ValidationException::withMessages([
                'loan_account_number' => 'Loan account number is required to verify manual Early Termination.',
            ]);
        }

        $manualApprovalRequestId = null;

        if ($insuranceReceivable->manualEarlyTerminationSubmitted()) {
            $manualApprovalRequestId = $this->activeManualVerificationApprovalRequestId($insuranceReceivable);

            if ($manualApprovalRequestId === null) {
                throw ValidationException::withMessages([
                    'approval' => 'Active manual Early Termination verification approval request not found.',
                ]);
            }

            // Maker-checker before the Core check (D4): the maker who confirmed the manual ET cannot verify it.
            if (! $this->approvalService->canActOnCurrentStep(ApprovalRequest::query()->findOrFail($manualApprovalRequestId), $user)) {
                throw ValidationException::withMessages([
                    'approval' => 'You cannot act on this manual Early Termination verification step.',
                ]);
            }
        }

        return ['manual_approval_request_id' => $manualApprovalRequestId];
    }

    /**
     * @param  array{response_code: string|null, description: string|null, error_message: string|null}  $result
     */
    private function verificationFailureMessage(array $result): string
    {
        if ($result['response_code'] === '00') {
            return 'Loan is still found in core banking and has not been closed. Execute Early Termination manually in core before resolving.';
        }

        return $result['description']
            ?: $result['error_message']
            ?: 'Unable to verify that the loan was closed in core banking.';
    }

    private function activeManualVerificationApprovalRequestId(InsuranceReceivable $insuranceReceivable): ?int
    {
        $id = $insuranceReceivable->approvalRequests()
            ->where('workflow_code', ApprovalRequest::WORKFLOW_MANUAL_EARLY_TERMINATION_VERIFICATION)
            ->where('status', ApprovalRequest::STATUS_SUBMITTED)
            ->latest('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private function makerSubmittedNotes(int $approvalRequestId): ?string
    {
        $request = ApprovalRequest::query()->find($approvalRequestId);

        if (! $request instanceof ApprovalRequest) {
            return null;
        }

        return $request->logs()
            ->where('action', 'submitted')
            ->latest('id')
            ->value('notes');
    }
}
