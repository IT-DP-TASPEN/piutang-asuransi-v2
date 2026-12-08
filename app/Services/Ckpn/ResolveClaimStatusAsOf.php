<?php

namespace App\Services\Ckpn;

use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceReceivable;
use Carbon\CarbonInterface;

/**
 * The claim status a receivable had on the valuation date, read from the approved status change history.
 * Phase 4 swaps approved_at for the insurer decision date; that switch belongs here only.
 */
class ResolveClaimStatusAsOf
{
    public function handle(InsuranceReceivable $receivable, CarbonInterface $valuationDate): ClaimStatus
    {
        $cutoff = $valuationDate->copy()->endOfDay();
        $approved = $receivable->claimStatusChangeRequests
            ->where('status', ClaimStatusChangeRequest::STATUS_APPROVED)
            ->filter(fn (ClaimStatusChangeRequest $request): bool => $request->approved_at !== null)
            ->sortBy([['approved_at', 'asc'], ['id', 'asc']]);

        $lastBefore = $approved->last(fn (ClaimStatusChangeRequest $request): bool => $request->approved_at->lte($cutoff));

        if ($lastBefore instanceof ClaimStatusChangeRequest) {
            return $lastBefore->toClaimStatus;
        }

        $firstAfter = $approved->first(fn (ClaimStatusChangeRequest $request): bool => $request->approved_at->gt($cutoff));

        return $firstAfter instanceof ClaimStatusChangeRequest ? $firstAfter->fromClaimStatus : $receivable->claimStatus;
    }
}
