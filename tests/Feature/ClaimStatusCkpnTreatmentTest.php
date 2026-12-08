<?php

namespace Tests\Feature;

use App\Models\ClaimStatus;
use App\Services\Ckpn\ResolveClaimStatusCkpnTreatment;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ClaimStatusCkpnTreatmentTest extends TestCase
{
    public function test_claim_status_weight_is_flat_per_status(): void
    {
        $resolver = app(ResolveClaimStatusCkpnTreatment::class);

        $this->assertSame('0.0000', $resolver->weight(ClaimStatus::ON_PROCESS_CODE));
        $this->assertSame('0.0000', $resolver->weight(ClaimStatus::APPROVED_CODE));
        $this->assertSame('100.0000', $resolver->weight(ClaimStatus::REJECTED_CODE));
    }

    public function test_unknown_claim_status_code_fails_loudly(): void
    {
        $this->expectException(ValidationException::class);

        app(ResolveClaimStatusCkpnTreatment::class)->weight('unknown_status');
    }
}
