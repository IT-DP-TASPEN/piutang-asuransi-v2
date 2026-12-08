<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\ApprovalRequest;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReturnInsuranceReceivableApprovalAction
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
                'workflow_status' => 'Terminal receivables cannot be returned.',
            ]);
        }

        return ApproveAccountingValidationAction::whileLocked($insuranceReceivable, fn (): InsuranceReceivable => DB::transaction(function () use ($insuranceReceivable, $user, $notes): InsuranceReceivable {
            $request = $this->activeRequestFor($insuranceReceivable);
            $this->assertCanReturn($insuranceReceivable, $request, $user);

            $request = $this->approvalService->returnCurrentStep($request, $user, $notes);
            $fromWorkflowStatus = $insuranceReceivable->workflow_status;
            if (! in_array($request->workflow_code, [
                ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION,
                ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH,
            ], true)) {
                throw ValidationException::withMessages([
                    'approval' => 'Unsupported receivable approval workflow return.',
                ]);
            }

            $toWorkflowStatus = InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER;

            $insuranceReceivable->forceFill([
                'workflow_status' => $toWorkflowStatus,
                'system_status' => InsuranceReceivable::SYSTEM_STATUS_REINQUIRY_REQUIRED,
                'last_error_message' => $notes ?: 'Approval returned. Fresh loan inquiry is required.',
            ])->save();

            $this->stageLogger->log(
                receivable: $insuranceReceivable,
                event: $request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
                    ? 'accounting_validation_returned'
                    : 'approval_returned',
                fromStatus: $fromWorkflowStatus,
                toStatus: $toWorkflowStatus,
                description: $notes ?: 'Approval returned.',
                actor: $user,
                approvalRequest: $request,
            );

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

    private function assertCanReturn(InsuranceReceivable $insuranceReceivable, ApprovalRequest $request, User $user): void
    {
        if (! $user->can('returnApproval', $insuranceReceivable)) {
            throw ValidationException::withMessages([
                'permission' => 'Only authorized approvers can return this receivable.',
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

        if ($request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
            && $insuranceReceivable->installmentRepayment()->lockForUpdate()->first()?->mayHavePosted()) {
            throw ValidationException::withMessages([
                'installment_repayment' => 'The installment repayment already reached Core, so this receivable cannot go back to the branch. Finish Accounting Validation, or Reject it to open an Accounting follow-up (resolve any Core outcome that is still unknown first).',
            ]);
        }

        if ($request->workflow_code === ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
            && $insuranceReceivable->postDeathRefundMayHavePosted()) {
            throw ValidationException::withMessages([
                'post_death_refund' => 'A post-death refund already reached Core, so this receivable cannot go back to the branch. Finish Accounting Validation, or Reject it to open an Accounting follow-up (resolve any Core outcome that is still unknown first).',
            ]);
        }
    }
}
