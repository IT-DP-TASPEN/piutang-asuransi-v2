<?php

namespace App\Services\Ckpn;

use App\Models\ClaimStatus;
use Illuminate\Validation\ValidationException;

/**
 * Manual Book 7.3: the claim status weight is flat per status.
 */
class ResolveClaimStatusCkpnTreatment
{
    public function weight(string $claimStatusCode): string
    {
        return match ($claimStatusCode) {
            ClaimStatus::ON_PROCESS_CODE, ClaimStatus::APPROVED_CODE => '0.0000',
            ClaimStatus::REJECTED_CODE => '100.0000',
            default => throw ValidationException::withMessages([
                'claim_status_code' => "Unknown claim status code: {$claimStatusCode}.",
            ]),
        };
    }
}
