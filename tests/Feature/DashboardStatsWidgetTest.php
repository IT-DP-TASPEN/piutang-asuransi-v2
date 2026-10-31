<?php

namespace Tests\Feature;

use App\Actions\InsuranceReceivable\AutoSubmitInsuranceReceivableForInitialApprovalAction;
use App\Filament\Widgets\AccountingStatsWidget;
use App\Filament\Widgets\InsuranceReceivableStatsWidget;
use App\Filament\Widgets\ItStatsWidget;
use App\Filament\Widgets\MyApprovalsWidget;
use App\Models\BranchOffice;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Support\Format\CompactRupiah;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardStatsWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([BranchOfficeSeeder::class, InsuranceCompanySeeder::class, ClaimStatusSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_dashboard_widgets_follow_role(): void
    {
        $expected = [
            'branch_maker' => [MyApprovalsWidget::class, InsuranceReceivableStatsWidget::class],
            'accounting_approver' => [MyApprovalsWidget::class, AccountingStatsWidget::class, InsuranceReceivableStatsWidget::class],
            'it_user' => [MyApprovalsWidget::class, ItStatsWidget::class, InsuranceReceivableStatsWidget::class],
        ];
        $all = [MyApprovalsWidget::class, AccountingStatsWidget::class, ItStatsWidget::class, InsuranceReceivableStatsWidget::class];

        foreach ($expected as $role => $widgets) {
            $this->actingAs($this->userWithRole($role, '001'));

            foreach ($all as $widget) {
                $this->assertSame(in_array($widget, $widgets, true), $widget::canView(), "{$role} / {$widget}");
            }
        }
    }

    public function test_every_widget_renders_for_super_admin(): void
    {
        $this->actingAs($this->userWithRole('super_admin', '000'));

        foreach ([MyApprovalsWidget::class, AccountingStatsWidget::class, ItStatsWidget::class, InsuranceReceivableStatsWidget::class] as $widget) {
            Livewire::test($widget)->assertOk();
        }
    }

    public function test_approver_sees_requests_waiting_for_them(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        Http::fake(['http://core.test/inquiry/detail/loan' => Http::response([
            'responseCode' => '00',
            'data' => ['accountNumber' => '0010000001', 'branchCode' => '001', 'collectability' => '4', 'loanOutStanding' => '1000.00', 'saForLoanRepayment' => '001000OPER'],
        ])]);
        Queue::fake();
        $maker = $this->userWithRole('branch_maker', '001');
        app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class)->handle(InsuranceReceivable::factory()->create([
            'branch_office_id' => $maker->branch_office_id,
            'branch_code' => '001',
            'created_by' => $maker->id,
            'saving_account_for_loan_repayment' => '001000OPER',
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED,
            'inquiry_completed_at' => now(),
        ]), $maker);

        $this->actingAs($this->userWithRole('branch_approver', '001'));
        Livewire::test(MyApprovalsWidget::class)->assertSee('Insurance Receivable Initial Approval: 1');

        $this->actingAs($maker);
        Livewire::test(MyApprovalsWidget::class)->assertSee('Nothing to act on');
    }

    public function test_branch_user_only_sees_own_branch_totals(): void
    {
        $own = BranchOffice::query()->where('branch_code', '001')->firstOrFail();
        $other = BranchOffice::query()->where('branch_code', '!=', '001')->where('branch_code', '!=', '000')->firstOrFail();
        $formed = [
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'receivable_formation_date' => '2026-01-01',
        ];
        InsuranceReceivable::factory()->create([...$formed, 'branch_office_id' => $own->id, 'branch_code' => $own->branch_code, 'receivable_amount' => '1500000.00', 'remaining_receivable_amount' => '1500000.00']);
        InsuranceReceivable::factory()->create([...$formed, 'branch_office_id' => $other->id, 'branch_code' => $other->branch_code, 'receivable_amount' => '9000000.00', 'remaining_receivable_amount' => '9000000.00', 'last_error_message' => 'RPA failed']);
        $this->actingAs($this->userWithRole('branch_maker', '001'));

        Livewire::test(InsuranceReceivableStatsWidget::class)
            ->assertSee('Rp 1,5 Jt')
            ->assertSee('Rp 1.500.000')
            ->assertDontSee('9.000.000')
            ->assertSee('1 debtors');
    }

    public function test_compact_rupiah(): void
    {
        $this->assertSame('Rp 950', CompactRupiah::format(950));
        $this->assertSame('Rp 12,5 Rb', CompactRupiah::format(12500));
        $this->assertSame('Rp 1 Jt', CompactRupiah::format(999999));
        $this->assertSame('Rp 1,5 Jt', CompactRupiah::format('1500000.00'));
        $this->assertSame('Rp 2,35 M', CompactRupiah::format(2345678901));
        $this->assertSame('Rp 1,2 T', CompactRupiah::format(1.2e12));
        $this->assertSame('-Rp 3 Jt', CompactRupiah::format(-3000000));
    }

    private function userWithRole(string $role, string $branchCode): User
    {
        $user = User::factory()->create(['branch_office_id' => BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail()->id]);
        $user->assignRole($role);

        return $user;
    }
}
