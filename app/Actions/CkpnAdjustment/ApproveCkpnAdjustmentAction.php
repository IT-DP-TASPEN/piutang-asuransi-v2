<?php

namespace App\Actions\CkpnAdjustment;

use App\Models\ApprovalRequest;
use App\Models\CkpnAdjustment;
use App\Models\CkpnWorkpaper;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApproveCkpnAdjustmentAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
    ) {}

    public function handle(CkpnAdjustment $adjustment, User $user, ?string $notes = null): CkpnAdjustment
    {
        if ($adjustment->status !== CkpnAdjustment::STATUS_SUBMITTED) {
            throw ValidationException::withMessages([
                'approval' => 'This approval request is no longer pending.',
            ]);
        }

        if (! $user->can('approve', $adjustment)) {
            throw ValidationException::withMessages([
                'permission' => 'Only accounting approver can approve CKPN adjustments.',
            ]);
        }

        return DB::transaction(function () use ($adjustment, $user, $notes): CkpnAdjustment {
            $adjustment = CkpnAdjustment::query()->whereKey($adjustment->getKey())->lockForUpdate()->firstOrFail();

            if ($adjustment->status !== CkpnAdjustment::STATUS_SUBMITTED) {
                throw ValidationException::withMessages([
                    'approval' => 'This approval request is no longer pending.',
                ]);
            }

            CkpnWorkpaper::query()->whereKey($adjustment->ckpn_workpaper_id)->lockForUpdate()->firstOrFail()->assertOpenForAdjustment();

            $approvalRequest = $this->activeApprovalRequestFor($adjustment);
            $this->approvalService->approveCurrentStep($approvalRequest, $user, $notes);

            return $adjustment->refresh();
        });
    }

    private function activeApprovalRequestFor(CkpnAdjustment $adjustment): ApprovalRequest
    {
        $approvalRequest = $this->approvalService->latestActiveRequest($adjustment, ApprovalRequest::WORKFLOW_CKPN_ADJUSTMENT);

        if (! $approvalRequest instanceof ApprovalRequest) {
            throw ValidationException::withMessages([
                'approval' => 'Active CKPN adjustment approval request not found.',
            ]);
        }

        return $approvalRequest;
    }
}
