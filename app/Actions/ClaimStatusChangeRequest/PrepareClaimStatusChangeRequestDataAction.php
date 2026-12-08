<?php

namespace App\Actions\ClaimStatusChangeRequest;

use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class PrepareClaimStatusChangeRequestDataAction
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function handle(array $data, User $user): array
    {
        $receivable = InsuranceReceivable::query()->find($data['insurance_receivable_id'] ?? null);

        if (! $receivable instanceof InsuranceReceivable) {
            throw ValidationException::withMessages([
                'insurance_receivable_id' => 'Insurance receivable is required.',
            ]);
        }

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

        ClaimStatusChangeRequest::assertValidDecision($data['to_claim_status_id'] ?? null, $data['decision_date'] ?? null, $data['reason'] ?? null);

        return [
            ...$data,
            'from_claim_status_id' => $receivable->claim_status_id,
            'requested_by' => $data['requested_by'] ?? $user->id,
            'status' => $data['status'] ?? ClaimStatusChangeRequest::STATUS_DRAFT,
        ];
    }
}
