<?php

namespace App\Actions\ClaimStatusChangeRequest;

use App\Models\ApprovalRequest;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateAndSubmitClaimStatusChangeFromReceivableAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly InsuranceReceivableStageLogger $stageLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(InsuranceReceivable $receivable, User $user, array $data): ClaimStatusChangeRequest
    {
        $receivable->assertClaimStatusChangeable($data['to_claim_status_id'] ?? null);

        ClaimStatusChangeRequest::assertValidDecision($data['to_claim_status_id'] ?? null, $data['decision_date'] ?? null, $data['reason'] ?? null);

        return DB::transaction(function () use ($receivable, $user, $data): ClaimStatusChangeRequest {
            // Lock the receivable so two makers cannot both pass the single-open-request check.
            $receivable = InsuranceReceivable::query()->whereKey($receivable->getKey())->lockForUpdate()->firstOrFail();
            $receivable->assertClaimStatusChangeable($data['to_claim_status_id'] ?? null);

            if ($receivable->claimStatusChangeRequests()
                ->whereIn('status', [
                    ClaimStatusChangeRequest::STATUS_DRAFT,
                    ClaimStatusChangeRequest::STATUS_SUBMITTED,
                    ClaimStatusChangeRequest::STATUS_RETURNED,
                ])
                ->exists()) {
                throw ValidationException::withMessages([
                    'claim_status' => 'A pending claim status update already exists for this receivable.',
                ]);
            }

            $request = $receivable->claimStatusChangeRequests()->create([
                'from_claim_status_id' => $receivable->claim_status_id,
                'to_claim_status_id' => $data['to_claim_status_id'] ?? null,
                'reason' => $data['reason'] ?? null,
                'decision_date' => $data['decision_date'] ?? null,
                'supporting_document_path' => $data['supporting_document_path'] ?? null,
                'requested_by' => $user->id,
                'status' => ClaimStatusChangeRequest::STATUS_SUBMITTED,
            ]);

            $approvalRequest = $this->approvalService->submit(
                approvable: $request,
                workflowCode: ApprovalRequest::WORKFLOW_CLAIM_STATUS_UPDATE,
                actor: $user,
                notes: $data['reason'] ?? null,
            );

            $this->stageLogger->log(
                receivable: $receivable,
                event: 'claim_status_update_requested',
                fromStatus: $receivable->claimStatus?->code,
                toStatus: $request->toClaimStatus?->code,
                description: $request->reason ?: 'Claim status update requested.',
                actor: $user,
                approvalRequest: $approvalRequest,
            );

            return $request->refresh();
        });
    }
}
