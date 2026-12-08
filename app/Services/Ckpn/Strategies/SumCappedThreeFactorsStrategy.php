<?php

namespace App\Services\Ckpn\Strategies;

use App\Data\CkpnCalculationInput;
use App\Data\CkpnCalculationResult;
use App\Models\CkpnCalculationRule;
use App\Models\CkpnParameterChange;
use App\Services\Ckpn\CkpnCalculationService;
use App\Services\Ckpn\Contracts\CkpnCalculationStrategy;
use App\Services\Ckpn\ResolveClaimStatusCkpnTreatment;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Manual Book 7.3: rate = min(insurer SLA weight + claim status weight + age weight, 100%),
 * CKPN = rate × remaining balance at the valuation date.
 */
class SumCappedThreeFactorsStrategy implements CkpnCalculationStrategy
{
    public function __construct(
        private readonly ResolveClaimStatusCkpnTreatment $resolveClaimStatusCkpnTreatment,
    ) {}

    public function calculate(CkpnCalculationInput $input, CkpnCalculationRule $rule): CkpnCalculationResult
    {
        $candidate = $input->candidate;

        foreach ([
            'claim_status_id' => $candidate->claimStatusCode,
            'receivable_formation_date' => $candidate->receivableFormationDate,
            'remaining_receivable_amount' => $candidate->remainingReceivableAmount,
        ] as $field => $value) {
            if (blank($value)) {
                throw ValidationException::withMessages([$field => "{$field} is required for CKPN calculation."]);
            }
        }

        $formationDate = CarbonImmutable::parse($candidate->receivableFormationDate)->startOfDay();
        $asOfDate = CarbonImmutable::parse($input->asOfDate)->startOfDay();

        if ($asOfDate->lt($formationDate)) {
            throw ValidationException::withMessages([
                'period' => 'CKPN cutoff date cannot be before receivable formation date.',
            ]);
        }

        $ageMonths = (int) floor($formationDate->diffInMonths($asOfDate));
        $ageBucket = CkpnCalculationService::ageBucketFor($ageMonths);
        $insuranceCompanyWeight = CkpnCalculationService::scale4($candidate->insuranceCompanyWeight);
        $ageWeight = CkpnCalculationService::scale4(CkpnParameterChange::valueAsOf($ageBucket, 'ckpn_weight', $asOfDate));
        $claimStatusFactor = $this->resolveClaimStatusCkpnTreatment->weight($candidate->claimStatusCode);

        $finalRate = BigDecimal::min(
            BigDecimal::of($insuranceCompanyWeight)->plus($claimStatusFactor)->plus($ageWeight),
            BigDecimal::of('100'),
        );
        $ckpnAmount = BigDecimal::of($candidate->remainingReceivableAmount)
            ->multipliedBy($finalRate)
            ->dividedBy('100', 2, RoundingMode::HalfUp);

        return new CkpnCalculationResult(
            insuranceCompanyWeight: $insuranceCompanyWeight,
            ageWeight: $ageWeight,
            claimStatusFactor: $claimStatusFactor,
            finalCkpnRate: (string) $finalRate->toScale(4, RoundingMode::HalfUp),
            ckpnAmount: (string) $ckpnAmount->toScale(2, RoundingMode::HalfUp),
            calculationExplanation: 'Insurer SLA weight + claim status weight + age weight, capped at 100%.',
            appliedRuleCode: $rule->code,
            ageMonths: $ageMonths,
            ageBucketId: $ageBucket->id,
            ageBucketName: $ageBucket->name,
        );
    }
}
