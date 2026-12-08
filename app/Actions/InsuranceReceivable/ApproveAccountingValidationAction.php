<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\ApprovalRequest;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class ApproveAccountingValidationAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly ProcessAccountingValidationInstallmentRepaymentAction $repaymentAction,
        private readonly PrepareAccountingValidationContractOutstandingAction $contractOutstandingAction,
        private readonly ProcessPostDeathAutodebitRefundAction $postDeathRefundAction,
    ) {}

    public function handle(InsuranceReceivable $insuranceReceivable, ApprovalRequest $request, User $user, ?string $notes = null): InsuranceReceivable
    {
        if (! $user->can('approveApproval', $insuranceReceivable)) {
            throw ValidationException::withMessages([
                'permission' => 'Only authorized approvers can approve Accounting Validation.',
            ]);
        }

        if ($insuranceReceivable->workflow_status !== InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION) {
            throw ValidationException::withMessages([
                'approval' => 'This approval request is no longer pending.',
            ]);
        }

        $this->assertAccountingRequest($request);
        $this->assertCanActOnApproval($request, $user);

        return self::whileLocked($insuranceReceivable, function () use ($insuranceReceivable, $request, $user, $notes): InsuranceReceivable {
            // Staf Keuangan verifies only; the money side effects run on the Accounting approver's step.
            if ($this->approvalService->currentPendingStep($request->refresh())->isVerification()) {
                $this->approvalService->approveCurrentStep($request, $user, $notes);

                return $insuranceReceivable->refresh();
            }

            $businessDate = now('Asia/Jakarta')->toDateString();

            $this->finishAfterRepayment(
                $this->repaymentAction->handle($insuranceReceivable, $user),
                $request, $user, $notes, $businessDate,
            );

            return $insuranceReceivable->refresh();
        });
    }

    /**
     * Once the installment repayment is settled: Contract Outstanding as of the business date, post-death refunds,
     * then the AV approval step. Shared by approve, Retry Repayment and Resolve Repayment.
     */
    public function finishAfterRepayment(InsuranceReceivable $receivable, ApprovalRequest $request, User $user, ?string $notes, string $businessDate): void
    {
        $this->postDeathRefundAction->handle(
            $this->contractOutstandingAction->handle($receivable, $user, $businessDate),
            $user,
        );
        $this->approvalService->approveCurrentStep($request->refresh(), $user, $notes);
    }

    /**
     * One Accounting Validation money run (repayment, refund, resolve) per receivable at a time. Reject and return take
     * the same lock, so they cannot land while a repayment or refund is on its way to Core.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function whileLocked(InsuranceReceivable $receivable, callable $callback): mixed
    {
        // ponytail: TTL outlives one run (Core calls time out at 30s each); a crashed run blocks reject/return until it expires.
        $lock = Cache::lock("insurance-receivable:{$receivable->getKey()}:accounting-validation", 300);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'approval' => 'Accounting Validation is being processed for this receivable. Try again when it finishes.',
            ]);
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function assertAccountingRequest(ApprovalRequest $request): void
    {
        if (
            $request->workflow_code !== ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION
            || $request->status !== ApprovalRequest::STATUS_SUBMITTED
        ) {
            throw ValidationException::withMessages([
                'approval' => 'Active Accounting Validation approval request not found.',
            ]);
        }
    }

    private function assertCanActOnApproval(ApprovalRequest $request, User $user): void
    {
        if (! $this->approvalService->canActOnCurrentStep($request, $user)) {
            throw ValidationException::withMessages([
                'approval' => 'You cannot act on this Accounting Validation step.',
            ]);
        }
    }
}
