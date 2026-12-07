<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\ApprovalRequest;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableInstallmentRepayment;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RejectInsuranceReceivableApprovalAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly InsuranceReceivableStageLogger $stageLogger,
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

            if ($repayment !== null && $this->repaymentSettledInCore($repayment)) {
                $journal = $repayment->attempts()->latest('id')->first()?->journal_id;

                $this->stageLogger->log(
                    receivable: $insuranceReceivable,
                    event: 'accounting_validation_rejected_after_repayment_posted',
                    description: "Rejected after the installment repayment of {$repayment->installment_amount} was posted to Core"
                        .($journal ? " (journal {$journal})" : '')
                        .'. Follow up the posting, collectability and repayment account in Core/Fincloud manually.',
                    metadata: [
                        'installment_repayment_id' => $repayment->id,
                        'installment_repayment_status' => $repayment->status,
                        'installment_amount' => $repayment->installment_amount,
                        'saving_account_number' => $repayment->saving_account_number,
                        'journal_id' => $journal,
                    ],
                    actor: $user,
                    approvalRequest: $request,
                );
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

        // Rejecting closes Accounting Validation, the only place a declined post-death refund is retried.
        if ($repayment !== null && $this->repaymentSettledInCore($repayment)
            && $insuranceReceivable->glToGlTransactions()
                ->where('purpose', GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND)
                ->get()
                ->contains(fn (GlToGlTransaction $refund): bool => $refund->canRetry())) {
            throw ValidationException::withMessages([
                'post_death_refund' => 'A post-death refund owed to the heirs has not been paid. Retry it through Accounting Validation before rejecting.',
            ]);
        }

        if ($request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
            && $insuranceReceivable->postDeathRefundMayHavePosted()) {
            throw ValidationException::withMessages([
                'post_death_refund' => 'A post-death refund already reached Core. Finish Accounting Validation or resolve the refund instead.',
            ]);
        }

        return $repayment;
    }

    private function repaymentSettledInCore(InsuranceReceivableInstallmentRepayment $repayment): bool
    {
        return in_array($repayment->status, [
            InsuranceReceivableInstallmentRepayment::STATUS_EXECUTED,
            InsuranceReceivableInstallmentRepayment::STATUS_RESOLVED_MANUALLY,
        ], true);
    }
}
