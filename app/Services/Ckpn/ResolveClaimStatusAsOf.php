<?php

namespace App\Services\Ckpn;

use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceReceivable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The claim status a receivable had on the valuation date, read from the approved status change history and dated
 * by the insurer decision date (Manual Book 4.6); approved_at only covers requests without one.
 */
class ResolveClaimStatusAsOf
{
    public function handle(InsuranceReceivable $receivable, CarbonInterface $valuationDate): ClaimStatus
    {
        $cutoff = $valuationDate->copy()->endOfDay();
        $approved = $receivable->claimStatusChangeRequests
            ->where('status', ClaimStatusChangeRequest::STATUS_APPROVED)
            ->filter(fn (ClaimStatusChangeRequest $request): bool => $this->effectiveAt($request) !== null)
            ->sortBy([
                fn (ClaimStatusChangeRequest $a, ClaimStatusChangeRequest $b): int => $this->effectiveAt($a) <=> $this->effectiveAt($b),
                ['id', 'asc'],
            ]);

        $lastBefore = $approved->last(fn (ClaimStatusChangeRequest $request): bool => $this->effectiveAt($request)->lte($cutoff));

        if ($lastBefore instanceof ClaimStatusChangeRequest) {
            return $lastBefore->toClaimStatus;
        }

        $firstAfter = $approved->first(fn (ClaimStatusChangeRequest $request): bool => $this->effectiveAt($request)->gt($cutoff));

        return $firstAfter instanceof ClaimStatusChangeRequest ? $firstAfter->fromClaimStatus : $receivable->claimStatus;
    }

    private function effectiveAt(ClaimStatusChangeRequest $request): ?Carbon
    {
        return $request->decision_date ?? $request->approved_at;
    }
}
