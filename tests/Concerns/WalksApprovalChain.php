<?php

namespace Tests\Concerns;

use App\Actions\InsuranceReceivable\ApproveInsuranceReceivableApprovalAction;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;

/**
 * Walks the Manual Book approval chains with a fresh user per role, so tests reach the step they exercise.
 */
trait WalksApprovalChain
{
    /**
     * Claim chain from Pinca up to (not including) $stopAtRole, or to the end when null.
     */
    protected function walkClaimChain(InsuranceReceivable $receivable, ?string $stopAtRole = null): InsuranceReceivable
    {
        foreach (['branch_approver', 'business_maker', 'business_approver', 'insurance_maker', 'insurance_approver'] as $role) {
            if ($role === $stopAtRole) {
                break;
            }

            $receivable = app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $this->chainUser($role, $receivable));
        }

        return $receivable->refresh();
    }

    /**
     * Opens the IT (KOL) request as the end of the claim chain does, waiting on Staf IT.
     */
    protected function submitItFormation(InsuranceReceivable $receivable): ApprovalRequest
    {
        return app(ApprovalService::class)->submit(
            $receivable,
            ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION,
            $this->chainUser('insurance_approver', $receivable),
        );
    }

    /**
     * Opens Accounting Validation and, unless $verify is false, passes the Staf Keuangan step so it waits on the approver.
     */
    protected function submitAccountingValidation(InsuranceReceivable $receivable, ?User $submitter = null, bool $verify = true): ApprovalRequest
    {
        $service = app(ApprovalService::class);
        $request = $service->submit(
            $receivable,
            ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION,
            $submitter ?? $this->chainUser('it_approver', $receivable),
        );

        return $verify ? $service->approveCurrentStep($request, $this->chainUser('accounting_maker', $receivable)) : $request;
    }

    protected function chainUser(string $role, InsuranceReceivable $receivable): User
    {
        $branchId = $role === 'branch_approver'
            ? $receivable->branch_office_id
            : BranchOffice::query()->where('branch_code', '000')->value('id');
        $user = User::factory()->create(['branch_office_id' => $branchId]);
        $user->assignRole($role);

        return $user;
    }
}
