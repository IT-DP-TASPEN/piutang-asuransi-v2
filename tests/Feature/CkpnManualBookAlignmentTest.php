<?php

namespace Tests\Feature;

use App\Actions\Ckpn\CreateAllBranchCkpnWorkpapersAction;
use App\Actions\Ckpn\GenerateMonthlyCkpnWorkpaperAction;
use App\Filament\Resources\CkpnParameterChanges\Pages\ListCkpnParameterChanges;
use App\Jobs\GenerateCkpnWorkpaperJob;
use App\Models\BranchOffice;
use App\Models\CkpnAgeBucket;
use App\Models\CkpnCalculationRule;
use App\Models\CkpnParameterChange;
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
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CkpnManualBookAlignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Parameters are created before any valuation date the tests use.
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

    public function test_claim_status_is_taken_as_of_the_valuation_date_from_approved_history(): void
    {
        $branch = $this->branch('001');
        $receivable = $this->receivable($branch, ['claim_status_id' => $this->claimStatus(ClaimStatus::REJECTED_CODE)->id]);
        $this->statusChange($receivable, ClaimStatus::ON_PROCESS_CODE, ClaimStatus::APPROVED_CODE, '2026-05-10 14:00:00');
        $this->statusChange($receivable, ClaimStatus::APPROVED_CODE, ClaimStatus::REJECTED_CODE, '2026-07-05 09:00:00');
        $this->statusChange($receivable, ClaimStatus::APPROVED_CODE, ClaimStatus::ON_PROCESS_CODE, '2026-06-01 09:00:00', ClaimStatusChangeRequest::STATUS_REJECTED);

        $april = $this->generate($branch, '2026-04-30')->items()->sole();
        $mayTenth = $this->generate($branch, '2026-05-10')->items()->sole();
        $june = $this->generate($branch, '2026-06-30')->items()->sole();
        $july = $this->generate($branch, '2026-07-31')->items()->sole();

        // Before any approved change: the "from" status of the first later change.
        $this->assertSame([ClaimStatus::ON_PROCESS_CODE, '0.0000'], [$april->claim_status_code, $april->claim_status_weight]);
        // Approved on the valuation date itself counts (end of day).
        $this->assertSame(ClaimStatus::APPROVED_CODE, $mayTenth->claim_status_code);
        // Rejected after the cutoff does not reach the June workpaper.
        $this->assertSame([ClaimStatus::APPROVED_CODE, ClaimStatus::LABELS[ClaimStatus::APPROVED_CODE], '0.0000'], [$june->claim_status_code, $june->claim_status_name, $june->claim_status_weight]);
        $this->assertSame([ClaimStatus::REJECTED_CODE, '100.0000', '100.0000'], [$july->claim_status_code, $july->claim_status_weight, $july->calculated_ckpn_rate]);
    }

    public function test_claim_status_without_history_is_the_current_status(): void
    {
        $branch = $this->branch('001');
        $this->receivable($branch, ['claim_status_id' => $this->claimStatus(ClaimStatus::REJECTED_CODE)->id]);

        $this->assertSame(ClaimStatus::REJECTED_CODE, $this->generate($branch, '2026-06-30')->items()->sole()->claim_status_code);
    }

    public function test_insurer_weight_change_applies_only_to_workpapers_dated_after_the_change(): void
    {
        $branch = $this->branch('001');
        $heksa = InsuranceCompany::query()->where('name', 'HEKSA SOLUTION INSURANCE')->sole();
        $this->receivable($branch, ['insurance_company_id' => $heksa->id]);

        Carbon::setTestNow('2026-07-10 11:00:00');
        $heksa->update(['ckpn_weight' => '20']);
        Carbon::setTestNow();

        $june = $this->generate($branch, '2026-06-30')->items()->sole();
        $july = $this->generate($branch, '2026-07-31')->items()->sole();

        $this->assertSame(['10.0000', '10.1000'], [$june->insurance_company_weight, $june->calculated_ckpn_rate]);
        $this->assertSame(['20.0000', '20.1000'], [$july->insurance_company_weight, $july->calculated_ckpn_rate]);
    }

    public function test_parameter_changes_are_audited_with_old_and_new_values_and_the_user(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $heksa = InsuranceCompany::query()->where('name', 'HEKSA SOLUTION INSURANCE')->sole();

        $heksa->update(['ckpn_weight' => '15', 'legal_name' => 'Not audited']);
        $bucket = CkpnAgeBucket::create(['name' => 'Test bucket', 'min_months' => 40, 'max_months' => 50, 'ckpn_weight' => '1', 'is_active' => false]);
        $bucket->update(['max_months' => 60]);
        $bucket->delete();
        CkpnCalculationRule::query()->sole()->update(['is_active' => false]);

        $this->assertDatabaseHas('ckpn_parameter_changes', ['subject_type' => InsuranceCompany::class, 'subject_id' => $heksa->id, 'field' => 'ckpn_weight', 'old_value' => '10.0000', 'new_value' => '15.0000', 'changed_by' => $user->id]);
        $this->assertSame(0, CkpnParameterChange::query()->where('field', 'legal_name')->count());
        $bucketChanges = CkpnParameterChange::query()->where('subject_type', CkpnAgeBucket::class)->where('subject_id', $bucket->id);
        $this->assertSame(5 + 1 + 5, $bucketChanges->count());
        $this->assertDatabaseHas('ckpn_parameter_changes', ['subject_id' => $bucket->id, 'field' => 'max_months', 'old_value' => '50', 'new_value' => '60']);
        $this->assertDatabaseHas('ckpn_parameter_changes', ['subject_id' => $bucket->id, 'field' => 'ckpn_weight', 'old_value' => '1.0000', 'new_value' => null]);
        $this->assertDatabaseHas('ckpn_parameter_changes', ['subject_type' => CkpnCalculationRule::class, 'field' => 'is_active', 'old_value' => '1', 'new_value' => '0']);
    }

    public function test_seeders_remove_buckets_and_rules_outside_the_manual(): void
    {
        $oldBucket = CkpnAgeBucket::create(['name' => '> 12 bulan', 'min_months' => 13, 'max_months' => null, 'ckpn_weight' => '100', 'is_active' => true]);
        $oldRule = CkpnCalculationRule::create(['code' => 'average_three_factors', 'name' => 'Old', 'strategy_class' => 'Old', 'is_active' => true]);

        $this->seed([CkpnAgeBucketSeeder::class, CkpnCalculationRuleSeeder::class]);

        $this->assertModelMissing($oldBucket);
        $this->assertModelMissing($oldRule);
        $this->assertSame(['sum_capped_three_factors'], CkpnCalculationRule::query()->pluck('code')->all());
    }

    public function test_create_workpapers_for_selected_branches_checks_only_those_branches(): void
    {
        Queue::fake();
        $maker = $this->userWithRole('accounting_maker');
        [$one, $two, $three] = [$this->branch('001'), $this->branch('002'), $this->branch('003')];
        InsuranceReceivable::factory()->create([
            'branch_office_id' => $three->id,
            'branch_code' => $three->branch_code,
            'date_of_death' => '2026-06-10',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_DRAFT,
        ]);

        $workpapers = app(CreateAllBranchCkpnWorkpapersAction::class)->handle([
            'period' => '2026-06-15',
            'branch_office_ids' => [$one->id, $two->id],
        ], $maker);

        $this->assertEqualsCanonicalizing([$one->id, $two->id], $workpapers->pluck('branch_office_id')->all());
        Queue::assertPushed(GenerateCkpnWorkpaperJob::class, 2);
    }

    public function test_parameter_change_log_is_read_only_for_accounting_and_auditor(): void
    {
        foreach (['accounting_maker', 'accounting_approver', 'auditor'] as $role) {
            $user = $this->userWithRole($role);
            $this->assertTrue($user->can('viewAny', CkpnParameterChange::class), $role);
            $this->assertFalse($user->can('create', CkpnParameterChange::class), $role);
        }

        $this->assertFalse($this->userWithRole('branch_maker', '001')->can('viewAny', CkpnParameterChange::class));

        InsuranceCompany::query()->where('name', 'HEKSA SOLUTION INSURANCE')->sole()->update(['ckpn_weight' => '12']);

        Livewire::actingAs($this->userWithRole('auditor'))
            ->test(ListCkpnParameterChanges::class)
            ->assertCanSeeTableRecords(CkpnParameterChange::query()->latest('id')->limit(1)->get())
            ->assertTableActionDoesNotExist('edit')
            ->assertTableActionDoesNotExist('delete');
    }

    private function generate(BranchOffice $branch, string $period): CkpnWorkpaper
    {
        return app(GenerateMonthlyCkpnWorkpaperAction::class)->handle(
            CkpnWorkpaper::query()->create(['period' => $period, 'branch_office_id' => $branch->id]),
        );
    }

    private function statusChange(InsuranceReceivable $receivable, string $from, string $to, string $approvedAt, string $status = ClaimStatusChangeRequest::STATUS_APPROVED): void
    {
        ClaimStatusChangeRequest::create([
            'insurance_receivable_id' => $receivable->id,
            'from_claim_status_id' => $this->claimStatus($from)->id,
            'to_claim_status_id' => $this->claimStatus($to)->id,
            'reason' => 'Test',
            'approved_at' => $approvedAt,
            'status' => $status,
        ]);
    }

    private function claimStatus(string $code): ClaimStatus
    {
        return ClaimStatus::query()->where('code', $code)->sole();
    }

    private function branch(string $code): BranchOffice
    {
        return BranchOffice::query()->where('branch_code', $code)->sole();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function receivable(BranchOffice $branch, array $attributes = []): InsuranceReceivable
    {
        return InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '10000.00',
            'remaining_receivable_amount' => '10000.00',
            ...$attributes,
        ]);
    }

    private function userWithRole(string $role, string $branchCode = '000'): User
    {
        $user = User::factory()->create(['branch_office_id' => $this->branch($branchCode)->id]);
        $user->assignRole($role);

        return $user;
    }
}
