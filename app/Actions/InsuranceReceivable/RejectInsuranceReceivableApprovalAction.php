<?php

namespace App\Actions\InsuranceReceivable;

use App\Jobs\RunKolekRpaJob;
use App\Models\ApprovalRequest;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableInstallmentRepayment;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Services\InsuranceReceivable\PostDeathRefundAssessment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RejectInsuranceReceivableApprovalAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly InsuranceReceivableStageLogger $stageLogger,
        private readonly PostDeathRefundAssessment $refundAssessment,
    ) {}

    public function handle(InsuranceReceivable $insuranceReceivable, User $user, ?string $notes = null): InsuranceReceivable
    {
        if ($insuranceReceivable->isLegacyOrigin()) {
            throw ValidationException::withMessages([
                'origin_type' => 'Legacy receivables cannot enter formation workflow.',
            ]);
        }

        if ($insuranceReceivable->isTerminal()) {
            throw ValidationException::withMessages([
                'workflow_status' => 'Terminal receivables cannot be rejected.',
            ]);
        }

        return ApproveAccountingValidationAction::whileLocked($insuranceReceivable, fn (): InsuranceReceivable => DB::transaction(function () use ($insuranceReceivable, $user, $notes): InsuranceReceivable {
            $request = $this->activeRequestFor($insuranceReceivable);
            $repayment = $this->assertCanReject($insuranceReceivable, $request, $user, $notes);

            $request = $this->approvalService->rejectCurrentStep($request, $user, $notes);
            $fromWorkflowStatus = $insuranceReceivable->workflow_status;

            $insuranceReceivable->forceFill([
                'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_REJECTED,
            ])->save();

            $this->stageLogger->log(
                receivable: $insuranceReceivable,
                event: $request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
                    ? 'accounting_validation_rejected'
                    : 'approval_rejected',
                fromStatus: $fromWorkflowStatus,
                toStatus: InsuranceReceivable::WORKFLOW_STATUS_REJECTED,
                description: $notes ?: 'Approval rejected.',
                actor: $user,
                approvalRequest: $request,
            );

            if ($request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION) {
                $this->openFollowUpIfNeeded($insuranceReceivable, $repayment, $user, $request);
            }

            // Hand the loan back: undo the OPER repayment account and the kolek 5 this receivable asked Fincloud for.
            foreach ([RunKolekRpaJob::OPERATION_RESTORE_REPAYMENT_ACCOUNT, RunKolekRpaJob::OPERATION_RESTORE_COLLECTABILITY] as $operation) {
                if (RunKolekRpaJob::isApplicable($insuranceReceivable, $operation)) {
                    RunKolekRpaJob::dispatch($insuranceReceivable->id, $operation, $user->id)->afterCommit();
                }
            }

            return $insuranceReceivable->refresh();
        }));
    }

    private function activeRequestFor(InsuranceReceivable $insuranceReceivable): ApprovalRequest
    {
        $request = $this->approvalService->latestActiveRequest($insuranceReceivable);

        if (! $request instanceof ApprovalRequest) {
            throw ValidationException::withMessages([
                'approval' => 'Active approval request not found.',
            ]);
        }

        return $request;
    }

    private function assertCanReject(InsuranceReceivable $insuranceReceivable, ApprovalRequest $request, User $user, ?string $notes): ?InsuranceReceivableInstallmentRepayment
    {
        if (! $user->can('rejectApproval', $insuranceReceivable)) {
            throw ValidationException::withMessages([
                'permission' => 'Only authorized approvers can reject this receivable.',
            ]);
        }

        $expectedStatus = match ($request->workflow_code) {
            ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
            ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION => InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
            default => null,
        };

        if ($expectedStatus === null || $insuranceReceivable->workflow_status !== $expectedStatus) {
            throw ValidationException::withMessages([
                'approval' => 'This approval request is no longer pending.',
            ]);
        }

        $repayment = $request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
            ? $insuranceReceivable->installmentRepayment()->lockForUpdate()->first()
            : null;

        // A repayment whose Core outcome is still open must be resolved first. A settled posting may be rejected when
        // the receivable cannot be formed: the rejection records the journal so the posting is followed up, not lost.
        if ($repayment?->mayHavePosted() && ! $this->repaymentSettledInCore($repayment)) {
            throw ValidationException::withMessages([
                'installment_repayment' => 'The installment repayment outcome in Core is not settled yet. Resolve the repayment before rejecting.',
            ]);
        }

        if ($repayment !== null && $this->repaymentSettledInCore($repayment) && blank($notes)) {
            throw ValidationException::withMessages([
                'notes' => 'A reason is required to reject after the installment repayment was posted to Core.',
            ]);
        }

        // Refunds Core may still be posting must be resolved first. Declined or never-attempted refunds go to the follow-up.
        if ($request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
            && $insuranceReceivable->glToGlTransactions()
                ->where('purpose', GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND)
                ->lockForUpdate()
                ->get()
                ->contains(fn (GlToGlTransaction $refund): bool => ! $refund->isSatisfied() && ! $refund->canRetry())) {
            throw ValidationException::withMessages([
                'post_death_refund' => 'A post-death refund outcome in Core is not settled yet. Resolve the refund before rejecting.',
            ]);
        }

        // Its follow-up would list journals that the other receivable's open Core outcome may already cover.
        if ($request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
            && InsuranceReceivable::loanHasUnsettledCoreOutcome((string) $insuranceReceivable->loan_account_number, $insuranceReceivable->id)) {
            throw ValidationException::withMessages([
                'post_death_refund' => 'Another receivable of this loan has a Core posting (refund or installment repayment) that is not settled. Resolve it there before rejecting.',
            ]);
        }

        return $repayment;
    }

    /**
     * Rejecting ends Accounting Validation, the only place refunds are posted. Whatever is still owed to the debtor, or a
     * bank installment already posted, is handed to Accounting as an open follow-up (read-only assessment, no Core call).
     */
    private function openFollowUpIfNeeded(InsuranceReceivable $receivable, ?InsuranceReceivableInstallmentRepayment $repayment, User $user, ApprovalRequest $request): void
    {
        $assessment = $this->refundAssessment->assess($receivable);
        $installment = $repayment !== null && $this->repaymentSettledInCore($repayment) ? [
            'id' => $repayment->id,
            'status' => $repayment->status,
            'amount' => (string) $repayment->installment_amount,
            'saving_account_number' => $repayment->saving_account_number,
            'journal_id' => $repayment->attempts()->latest('id')->first()?->journal_id,
        ] : null;

        if ($installment === null && $assessment['assessed'] && $assessment['owed'] === [] && $assessment['reconcile'] === []) {
            return;
        }

        $this->stageLogger->log(
            receivable: $receivable,
            event: InsuranceReceivable::EVENT_ACCOUNTING_FOLLOW_UP_OPENED,
            description: collect([
                $installment === null ? null : "Installment repayment of {$installment['amount']} was posted to Core (journal ".($installment['journal_id'] ?? 'unknown').').',
                $assessment['assessed'] ? null : 'Post-death refunds were not assessed: no TRS repayment history for this loan is on file.',
                $assessment['owed'] === [] ? null : 'Post-death refunds owed: '.collect($assessment['owed'])->map(fn (array $owed): string => "{$owed['journal_number']} ({$owed['payment_date']}, {$owed['amount']})")->join(', ').'.',
                $assessment['reconcile'] === [] ? null : count($assessment['reconcile']).' item(s) need reconciliation.',
            ])->filter()->join(' '),
            metadata: [...$assessment, 'installment_repayment' => $installment],
            actor: $user,
            approvalRequest: $request,
        );
    }

    private function repaymentSettledInCore(InsuranceReceivableInstallmentRepayment $repayment): bool
    {
        return in_array($repayment->status, [
            InsuranceReceivableInstallmentRepayment::STATUS_EXECUTED,
            InsuranceReceivableInstallmentRepayment::STATUS_RESOLVED_MANUALLY,
        ], true);
    }
}
