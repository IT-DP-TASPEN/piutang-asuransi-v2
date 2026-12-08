<?php

namespace Tests\Feature;

use App\Data\CkpnCalculationInput;
use App\Data\CkpnReceivableCandidate;
use App\Models\CkpnAgeBucket;
use App\Models\CkpnCalculationRule;
use App\Models\ClaimStatus;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use App\Services\Ckpn\CkpnCalculationService;
use Carbon\CarbonImmutable;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\CkpnAgeBucketSeeder;
use Database\Seeders\CkpnCalculationRuleSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CkpnCalculationTest extends TestCase
{
    use RefreshDatabase;

    public function test_age_is_whole_months_and_bucket_edges_follow_the_manual(): void
    {
        $this->seedDependencies();
        $receivable = $this->receivable([
            'receivable_formation_date' => '2026-01-15',
            'receivable_amount' => '10000.00',
        ]);

        $cases = [
            '2026-01-15' => [0, '1 - 6 bulan', '0.1000'],
            '2026-02-14' => [0, '1 - 6 bulan', '0.1000'],
            '2026-07-14' => [5, '1 - 6 bulan', '0.1000'],
            '2026-07-15' => [6, '1 - 6 bulan', '0.1000'],
            '2026-08-15' => [7, '7 - 12 bulan', '0.5000'],
            '2027-01-15' => [12, '7 - 12 bulan', '0.5000'],
            '2027-02-15' => [13, '13 - 18 bulan', '100.0000'],
            '2027-08-15' => [19, '19 - 24 bulan', '100.0000'],
            '2028-01-15' => [24, '19 - 24 bulan', '100.0000'],
            '2028-02-15' => [25, '> 24 bulan', '100.0000'],
        ];

        foreach ($cases as $asOf => [$months, $bucket, $weight]) {
            $result = app(CkpnCalculationService::class)->calculate($this->input($receivable, $asOf));

            $this->assertSame($months, $result->ageMonths, $asOf);
            $this->assertSame($bucket, $result->ageBucketName, $asOf);
            $this->assertSame($weight, $result->ageWeight, $asOf);
        }
    }

    public function test_manual_example_heksa_on_proses_three_months_is_ten_point_one_percent(): void
    {
        $this->seedDependencies();
        $receivable = $this->receivable([
            'insurance_company_id' => InsuranceCompany::query()->where('name', 'HEKSA SOLUTION INSURANCE')->value('id'),
            'receivable_formation_date' => '2026-01-10',
            'receivable_amount' => '10000.00',
            'remaining_receivable_amount' => '8000.00',
        ]);

        $result = app(CkpnCalculationService::class)->calculate($this->input($receivable, '2026-04-10'));

        $this->assertSame(3, $result->ageMonths);
        $this->assertSame('10.0000', $result->insuranceCompanyWeight);
        $this->assertSame('0.0000', $result->claimStatusFactor);
        $this->assertSame('0.1000', $result->ageWeight);
        $this->assertSame('10.1000', $result->finalCkpnRate);
        $this->assertSame('808.00', $result->ckpnAmount);
        $this->assertSame('sum_capped_three_factors', $result->appliedRuleCode);
    }

    public function test_manual_example_victoria_disetujui_eight_months_is_half_percent(): void
    {
        $this->seedDependencies();
        $receivable = $this->receivable([
            'insurance_company_id' => InsuranceCompany::query()->where('name', 'PT VICTORIA ALIFE INDONESIA')->value('id'),
            'claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::APPROVED_CODE)->value('id'),
            'receivable_formation_date' => '2026-01-10',
            'receivable_amount' => '10000.00',
        ]);

        $result = app(CkpnCalculationService::class)->calculate($this->input($receivable, '2026-09-10'));

        $this->assertSame(8, $result->ageMonths);
        $this->assertSame('0.5000', $result->finalCkpnRate);
        $this->assertSame('50.00', $result->ckpnAmount);
    }

    public function test_ditolak_is_capped_at_one_hundred_percent_of_the_remaining_balance(): void
    {
        $this->seedDependencies();
        $receivable = $this->receivable([
            'insurance_company_id' => InsuranceCompany::query()->where('name', 'HEKSA SOLUTION INSURANCE')->value('id'),
            'claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::REJECTED_CODE)->value('id'),
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '10000.00',
            'remaining_receivable_amount' => '6000.00',
        ]);

        $fresh = app(CkpnCalculationService::class)->calculate($this->input($receivable, '2026-02-01'));
        $old = app(CkpnCalculationService::class)->calculate($this->input($receivable, '2028-06-30'));

        $this->assertSame('100.0000', $fresh->claimStatusFactor);
        $this->assertSame('100.0000', $fresh->finalCkpnRate);
        $this->assertSame('6000.00', $fresh->ckpnAmount);
        $this->assertSame('100.0000', $old->finalCkpnRate);
        $this->assertSame('6000.00', $old->ckpnAmount);
    }

    public function test_receivables_formed_before_2025_have_no_flat_full_rate(): void
    {
        $this->seedDependencies();
        $receivable = $this->receivable([
            'insurance_company_id' => InsuranceCompany::query()->where('name', 'HEKSA SOLUTION INSURANCE')->value('id'),
            'receivable_formation_date' => '2024-12-31',
            'receivable_amount' => '10000.00',
        ]);

        $result = app(CkpnCalculationService::class)->calculate($this->input($receivable, '2025-03-31'));

        $this->assertSame('10.1000', $result->finalCkpnRate);
    }

    public function test_age_bucket_weight_change_applies_only_to_valuation_dates_after_the_change(): void
    {
        Carbon::setTestNow('2025-12-01 08:00:00');
        $this->seedDependencies();
        Carbon::setTestNow();
        $receivable = $this->receivable([
            'insurance_company_id' => InsuranceCompany::query()->where('name', 'PT VICTORIA ALIFE INDONESIA')->value('id'),
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '10000.00',
        ]);
        Carbon::setTestNow('2026-03-15 10:00:00');
        CkpnAgeBucket::query()->where('name', '1 - 6 bulan')->sole()->update(['ckpn_weight' => '2']);
        Carbon::setTestNow();

        $before = app(CkpnCalculationService::class)->calculate($this->input($receivable, '2026-03-14'));
        $onChangeDay = app(CkpnCalculationService::class)->calculate($this->input($receivable, '2026-03-15'));
        $after = app(CkpnCalculationService::class)->calculate($this->input($receivable, '2026-03-16'));

        // Manual Book 7.3: a change made on day C applies from C + 1.
        $this->assertSame('0.1000', $before->ageWeight);
        $this->assertSame('0.1000', $onChangeDay->ageWeight);
        $this->assertSame('2.0000', $after->ageWeight);
    }

    public function test_service_requires_active_valid_strategy_rule(): void
    {
        $this->seedDependencies();
        CkpnCalculationRule::query()->update(['is_active' => false]);
        $receivable = $this->receivable([
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '10000.00',
        ]);

        $this->expectException(ValidationException::class);

        app(CkpnCalculationService::class)->calculate($this->input($receivable, '2026-06-30'));
    }

    public function test_service_rejects_invalid_strategy_class(): void
    {
        $this->seedDependencies();
        CkpnCalculationRule::query()->where('is_active', true)->update([
            'strategy_class' => \stdClass::class,
        ]);
        $receivable = $this->receivable([
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '10000.00',
        ]);

        $this->expectException(ValidationException::class);

        app(CkpnCalculationService::class)->calculate($this->input($receivable, '2026-06-30'));
    }

    private function seedDependencies(): void
    {
        $this->seed([
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            CkpnAgeBucketSeeder::class,
            CkpnCalculationRuleSeeder::class,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function receivable(array $attributes = []): InsuranceReceivable
    {
        return InsuranceReceivable::factory()->create([
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            ...$attributes,
        ]);
    }

    private function input(InsuranceReceivable $receivable, string $asOfDate): CkpnCalculationInput
    {
        $receivable = $receivable->refresh();
        $receivable->loadMissing(['branchOffice', 'insuranceCompany', 'claimStatus']);

        return new CkpnCalculationInput(
            candidate: new CkpnReceivableCandidate(
                receivableId: $receivable->id,
                originType: $receivable->origin_type ?? InsuranceReceivable::ORIGIN_TYPE_WORKFLOW,
                branchOfficeId: $receivable->branch_office_id,
                branchCode: $receivable->branch_code,
                branchName: $receivable->branchOffice->branch_name,
                cif: $receivable->cif_no,
                loanAccountNumber: $receivable->loan_account_number,
                customerName: $receivable->customer_name,
                insuranceCompanyId: $receivable->insurance_company_id,
                insuranceCompanyName: $receivable->insuranceCompany->name,
                insuranceCompanyWeight: $receivable->insuranceCompany->ckpn_weight,
                claimStatusId: $receivable->claim_status_id,
                claimStatusCode: $receivable->claimStatus->code,
                claimStatusName: $receivable->claimStatus->name,
                receivableFormationDate: $receivable->receivable_formation_date->toDateString(),
                receivableAmount: $receivable->receivable_amount,
                remainingReceivableAmount: $receivable->remaining_receivable_amount,
            ),
            asOfDate: CarbonImmutable::parse($asOfDate),
        );
    }
}
