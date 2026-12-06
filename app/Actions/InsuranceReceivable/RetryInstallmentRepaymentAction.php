<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\ApprovalRequest;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use Illuminate\Validation\ValidationException;

class RetryInstallmentRepaymentAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly ProcessAccountingValidationInstallmentRepaymentAction $repaymentAction,
        private readonly PrepareAccountingValidationContractOutstandingAction $contractOutstandingAction,
        private readonly ProcessPostDeathAutodebitRefundAction $postDeathRefundAction,
    ) {}

    public function handle(InsuranceReceivable $insuranceReceivable, User $user, ?string $notes = null): InsuranceReceivable
    {
        return ApproveAccountingValidationAction::whileLocked($insuranceReceivable, function () use ($insuranceReceivable, $user, $notes): InsuranceReceivable {
            $request = $this->activeAccountingRequest($insuranceReceivable);

            // Maker-checker before any Core call (D4).
            if (! $this->approvalService->canActOnCurrentStep($request, $user)) {
                throw ValidationException::withMessages([
                    'approval' => 'You cannot act on this Accounting Validation step.',
                ]);
            }

            $businessDate = now('Asia/Jakarta')->toDateString();
            $receivable = $this->repaymentAction->handle($insuranceReceivable, $user, retry: true);
            $this->postDeathRefundAction->handle(
                $this->contractOutstandingAction->handle($receivable, $user, $businessDate),
                $user,
            );
            $this->approvalService->approveCurrentStep($request->refresh(), $user, $notes);

            return $insuranceReceivable->refresh();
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
}
