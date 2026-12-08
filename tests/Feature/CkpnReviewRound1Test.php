<?php

namespace Tests\Feature;

use App\Actions\Ckpn\ExportCkpnNominativeAction;
use App\Actions\Ckpn\GenerateMonthlyCkpnWorkpaperAction;
use App\Models\BranchOffice;
use App\Models\CkpnAgeBucket;
use App\Models\CkpnWorkpaper;
use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\CkpnAgeBucketSeeder;
use Database\Seeders\CkpnCalculationRuleSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Review round 1 findings (F2–F7). Red until fixed.
 */
class CkpnReviewRound1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2025-12-01 08:00:00');
        $this->seed([
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            CkpnAgeBucketSeeder::class,
            CkpnCalculationRuleSeeder::class,
            RolePermissionSeeder::class,
        ]);
        Carbon::setTestNow();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_f2_export_for_all_branches_fails_when_an_active_branch_has_no_workpaper(): void
    {
        $user = $this->userWithRole('accounting_maker');
        $this->approvedWorkpaper('001');

        $this->assertExportFails(fn () => app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $user), '002');
    }

    public function test_f2_export_fails_when_a_selected_branch_has_no_workpaper_or_only_a_cancelled_one(): void
    {
        $user = $this->userWithRole('accounting_maker');
        $one = $this->approvedWorkpaper('001');
        $two = $this->branch('002');
        $three = $this->branch('003');
        CkpnWorkpaper::query()->create(['period' => '2026-06-15', 'branch_office_id' => $three->id, 'status' => CkpnWorkpaper::STATUS_CANCELLED]);

        $this->assertExportFails(fn () => app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $user, [$one->branch_office_id, $two->id]), '002');
        $this->assertExportFails(fn () => app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $user, [$one->branch_office_id, $three->id]), '003');
    }

    public function test_f3_reseeding_does_not_overwrite_an_admin_changed_insurer_weight(): void
    {
        $heksa = InsuranceCompany::query()->where('name', 'HEKSA SOLUTION INSURANCE')->sole();
        $heksa->update(['ckpn_weight' => '25']);

        $this->seed(InsuranceCompanySeeder::class);

        $this->assertSame('25.0000', $heksa->refresh()->ckpn_weight);
    }

    public function test_f3_reseeding_does_not_overwrite_an_admin_changed_bucket_weight(): void
    {
        $bucket = CkpnAgeBucket::query()->where('name', '7 - 12 bulan')->sole();
        $bucket->update(['ckpn_weight' => '3']);

        $this->seed(CkpnAgeBucketSeeder::class);

        $this->assertSame('3.0000', $bucket->refresh()->ckpn_weight);
    }

    public function test_f4_age_months_migration_backfills_existing_items(): void
    {
        $migration = require database_path('migrations/2026_12_08_100001_switch_ckpn_age_to_months.php');
        $migration->down();
        $workpaper = CkpnWorkpaper::query()->create(['period' => '2026-06-30', 'branch_office_id' => $this->branch('001')->id]);
        DB::table('ckpn_workpaper_items')->insert([
            'ckpn_workpaper_id' => $workpaper->id,
            'insurance_receivable_id' => InsuranceReceivable::factory()->create()->id,
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '1000.00',
            'remaining_receivable_amount' => '1000.00',
            'age_days' => 180,
            'insurance_company_weight' => '0',
            'age_weight' => '0',
            'claim_status_weight' => '0',
            'calculated_ckpn_rate' => '0',
            'calculated_ckpn_amount' => '0',
            'effective_ckpn_rate' => '0',
            'effective_ckpn_amount' => '0',
            'calculation_rule_code' => 'test',
        ]);

        $migration->up();

        $this->assertSame(5, (int) DB::table('ckpn_workpaper_items')->value('age_months'));
    }

    public function test_f5_pending_claim_status_change_on_a_receivable_paid_off_before_the_cutoff_does_not_block(): void
    {
        $branch = $this->branch('001');
        $paidOff = InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '1000.00',
        ]);
        // The factory refills a zero remaining amount, so pay it off afterwards.
        $paidOff->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        ClaimStatusChangeRequest::create([
            'insurance_receivable_id' => $paidOff->id,
            'from_claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::ON_PROCESS_CODE)->value('id'),
            'to_claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::APPROVED_CODE)->value('id'),
            'reason' => 'Pending on a paid-off receivable',
            'status' => ClaimStatusChangeRequest::STATUS_SUBMITTED,
        ]);

        $workpaper = app(GenerateMonthlyCkpnWorkpaperAction::class)->handle(
            CkpnWorkpaper::query()->create(['period' => '2026-06-30', 'branch_office_id' => $branch->id]),
        );

        $this->assertSame(CkpnWorkpaper::STATUS_GENERATED, $workpaper->status);
        $this->assertSame(0, $workpaper->items()->count());
    }

    public function test_f7_insurer_weight_change_made_on_the_valuation_date_applies_from_the_next_day(): void
    {
        $branch = $this->branch('001');
        $heksa = InsuranceCompany::query()->where('name', 'HEKSA SOLUTION INSURANCE')->sole();
        InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            'insurance_company_id' => $heksa->id,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '10000.00',
            'remaining_receivable_amount' => '10000.00',
        ]);
        Carbon::setTestNow('2026-06-30 10:00:00');
        $heksa->update(['ckpn_weight' => '20']);
        Carbon::setTestNow();

        $onChangeDay = $this->generate($branch, '2026-06-30')->items()->sole();
        $nextDay = $this->generate($branch, '2026-07-01')->items()->sole();

        $this->assertSame('10.0000', $onChangeDay->insurance_company_weight);
        $this->assertSame('20.0000', $nextDay->insurance_company_weight);
    }

    public function test_f7_bucket_weight_change_made_on_the_valuation_date_applies_from_the_next_day(): void
    {
        $branch = $this->branch('001');
        InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '10000.00',
            'remaining_receivable_amount' => '10000.00',
        ]);
        Carbon::setTestNow('2026-03-15 10:00:00');
        CkpnAgeBucket::query()->where('name', '1 - 6 bulan')->sole()->update(['ckpn_weight' => '2']);
        Carbon::setTestNow();

        $this->assertSame('0.1000', $this->generate($branch, '2026-03-15')->items()->sole()->age_weight);
        $this->assertSame('2.0000', $this->generate($branch, '2026-03-16')->items()->sole()->age_weight);
    }

    private function generate(BranchOffice $branch, string $period): CkpnWorkpaper
    {
        return app(GenerateMonthlyCkpnWorkpaperAction::class)->handle(
            CkpnWorkpaper::query()->create(['period' => $period, 'branch_office_id' => $branch->id]),
        );
    }

    private function approvedWorkpaper(string $branchCode): CkpnWorkpaper
    {
        return CkpnWorkpaper::query()->create([
            'period' => '2026-06-15',
            'branch_office_id' => $this->branch($branchCode)->id,
            'status' => CkpnWorkpaper::STATUS_APPROVED,
        ]);
    }

    private function assertExportFails(callable $export, string $missingBranchCode): void
    {
        try {
            $export();
            $this->fail("Export should fail naming branch {$missingBranchCode}.");
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($missingBranchCode, collect($exception->errors())->flatten()->first());
        }
    }

    private function branch(string $code): BranchOffice
    {
        return BranchOffice::query()->where('branch_code', $code)->sole();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['branch_office_id' => $this->branch('000')->id]);
        $user->assignRole($role);

        return $user;
    }
}
