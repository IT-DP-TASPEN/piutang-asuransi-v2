<?php

namespace Tests\Feature;

use App\Actions\InsuranceReceivable\AutoSubmitInsuranceReceivableForInitialApprovalAction;
use App\Actions\InsuranceReceivable\CancelInsuranceReceivableAction;
use App\Filament\Resources\InsuranceReceivables\Pages\ListInsuranceReceivables;
use App\Filament\Widgets\CkpnStatusWidget;
use App\Filament\Widgets\KeyNumbersWidget;
use App\Filament\Widgets\NeedsAttentionWidget;
use App\Filament\Widgets\ReceivablePositionWidget;
use App\Filament\Widgets\ReceivableWorkflowWidget;
use App\Filament\Widgets\RecentActivityWidget;
use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Models\BranchOffice;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Support\Dashboard\ReceivableDashboard;
use App\Support\Format\CompactRupiah;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\CkpnAgeBucketSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardWidgetsTest extends TestCase
{
    use RefreshDatabase;

    private const WIDGETS = [
        KeyNumbersWidget::class,
        ReceivableWorkflowWidget::class,
        NeedsAttentionWidget::class,
        ReceivablePositionWidget::class,
        CkpnStatusWidget::class,
        RecentActivityWidget::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([BranchOfficeSeeder::class, InsuranceCompanySeeder::class, ClaimStatusSeeder::class, RolePermissionSeeder::class, CkpnAgeBucketSeeder::class]);
    }

    public function test_dashboard_page_renders_for_every_role(): void
    {
        foreach (['super_admin' => '000', 'branch_maker' => '001', 'branch_approver' => '001', 'it_maker' => '000', 'accounting_approver' => '000', 'auditor' => '000'] as $role => $branch) {
            $this->actingAs($this->userWithRole($role, $branch));
            $this->get('/admin')->assertOk()->assertSee('Sign out')->assertSee(now()->translatedFormat('l, j F Y'))->assertDontSee('Welcome');

            foreach (self::WIDGETS as $widget) {
                if ($widget::canView()) {
                    Livewire::test($widget)->assertOk();
                }
            }
        }
    }

    public function test_empty_attention_shows_a_single_clear_state(): void
    {
        $this->actingAs($this->userWithRole('super_admin', '000'));

        Livewire::test(NeedsAttentionWidget::class)
            ->assertSee('No pending actions')
            ->assertDontSee('waiting for your approval');
    }

    public function test_pipeline_counts_follow_workflow_status_and_current_approval_step(): void
    {
        $this->actingAs($this->userWithRole('super_admin', '000'));
        InsuranceReceivable::factory()->count(2)->create();
        InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER]);
        InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING]);
        InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION]);
        $this->submittedAt(InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED]), 1);
        $this->submittedAt(InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED]), 2);
        $this->submittedAt(InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED]), 2);

        $counts = collect(ReceivableDashboard::pipeline())->pluck('count', 'label')->all();

        $this->assertSame([
            'Branch Maker' => 3,
            'BM / Branch Approver' => 1,
            'Staf Bisnis' => 2,
            'Manager Bisnis' => 0,
            'Staf Asuransi' => 0,
            'Manager Asuransi' => 0,
            'IT / RPA' => 1,
            'Accounting' => 1,
        ], $counts);
        Livewire::test(KeyNumbersWidget::class)->assertSeeInOrder(['Active cases', '8']);
        Livewire::test(ReceivableWorkflowWidget::class)->assertSee('1 returned');

        // The Branch Maker stage link opens the list filtered to draft + returned.
        parse_str((string) parse_url(collect(ReceivableDashboard::pipeline())->firstWhere('label', 'Branch Maker')['url'], PHP_URL_QUERY), $query);
        Livewire::withQueryParams($query)
            ->test(ListInsuranceReceivables::class)
            ->assertCanSeeTableRecords(InsuranceReceivable::query()->whereIn('workflow_status', ['draft', 'returned_to_branch_maker'])->get())
            ->assertCanNotSeeTableRecords(InsuranceReceivable::query()->whereNotIn('workflow_status', ['draft', 'returned_to_branch_maker'])->get());
    }

    public function test_aging_uses_ckpn_age_buckets(): void
    {
        $this->actingAs($this->userWithRole('super_admin', '000'));
        $formed = fn (string $date, string $amount) => InsuranceReceivable::factory()->legacy()->create(['receivable_formation_date' => $date, 'receivable_amount' => $amount]);
        $formed(today()->toDateString(), '1000000.00');
        $formed(today()->subMonthsNoOverflow(6)->toDateString(), '2000000.00');
        $formed(today()->subMonthsNoOverflow(7)->toDateString(), '4000000.00');
        $formed(today()->subMonthsNoOverflow(13)->toDateString(), '16000000.00');
        $formed(today()->subMonthsNoOverflow(25)->toDateString(), '8000000.00');

        $aging = collect(ReceivableDashboard::aging())->keyBy('label');

        $this->assertEquals(['label' => '1 - 6 bulan', 'amount' => 3000000.0, 'count' => 2], $aging['1 - 6 bulan']);
        $this->assertEquals(['label' => '7 - 12 bulan', 'amount' => 4000000.0, 'count' => 1], $aging['7 - 12 bulan']);
        $this->assertEquals(['label' => '13 - 18 bulan', 'amount' => 16000000.0, 'count' => 1], $aging['13 - 18 bulan']);
        $this->assertEquals(['label' => '19 - 24 bulan', 'amount' => 0.0, 'count' => 0], $aging['19 - 24 bulan']);
        $this->assertEquals(['label' => '> 24 bulan', 'amount' => 8000000.0, 'count' => 1], $aging['> 24 bulan']);
        $this->assertFalse($aging->has('No formation date'));
    }

    public function test_branch_user_only_sees_own_branch(): void
    {
        $own = BranchOffice::query()->where('branch_code', '001')->firstOrFail();
        $other = BranchOffice::query()->whereNotIn('branch_code', ['000', '001'])->firstOrFail();
        $formed = fn (BranchOffice $branch, array $extra) => InsuranceReceivable::factory()->legacy()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            ...$extra,
        ]);
        $formed($own, ['receivable_amount' => '1500000.00', 'customer_name' => 'Own Debtor']);
        $formed($other, ['receivable_amount' => '9000000.00', 'customer_name' => 'Other Debtor', 'last_error_message' => 'RPA failed']);
        $formed($other, ['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER]);
        InsuranceReceivable::query()->each(fn (InsuranceReceivable $r) => $r->stageLogs()->create(['event' => 'record_created', 'triggered_by_type' => 'system']));
        $this->actingAs($this->userWithRole('branch_maker', '001'));

        Livewire::test(KeyNumbersWidget::class)
            ->assertSee('Rp 1,5 Jt')
            ->assertSee('Rp 1.500.000')
            ->assertSee('1 debtors')
            ->assertDontSee('Paid this month');
        Livewire::test(ReceivablePositionWidget::class)->assertSee('Rp 1,5 Jt')->assertDontSee('9.000.000');
        Livewire::test(ReceivableWorkflowWidget::class)->assertDontSee('1 returned');
        Livewire::test(NeedsAttentionWidget::class)->assertSee('No pending actions')->assertDontSee('Other Debtor');
        Livewire::test(RecentActivityWidget::class)->assertSee('Own Debtor')->assertDontSee('Other Debtor');
    }

    public function test_attention_lists_failing_receivables(): void
    {
        $this->actingAs($this->userWithRole('it_maker', '000'));
        InsuranceReceivable::factory()->create(['customer_name' => 'Budi', 'last_error_message' => 'Core banking timeout']);

        Livewire::test(NeedsAttentionWidget::class)
            ->assertSee('1 receivable with a failed RPA / core call')
            ->assertSee('Budi — Core banking timeout')
            ->assertDontSee('No pending actions');
    }

    public function test_r5_f06_cancelled_receivable_no_longer_counts_as_failed_call(): void
    {
        Queue::fake();
        $user = $this->userWithRole('it_maker', '000');
        $this->actingAs($user);
        $receivable = InsuranceReceivable::factory()->create([
            'customer_name' => 'Budi',
            'last_error_message' => 'Core banking timeout',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_FAILED,
        ]);

        app(CancelInsuranceReceivableAction::class)->handle($receivable, $user, 'Batal');

        Livewire::test(NeedsAttentionWidget::class)->assertDontSee('failed RPA / core call')->assertDontSee('Budi');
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
        Livewire::test(NeedsAttentionWidget::class)
            ->assertSee('1 request waiting for your approval')
            ->assertSee('Insurance Receivable Initial Approval');
        $this->assertSame(1, collect(ReceivableDashboard::pipeline())->firstWhere('label', 'BM / Branch Approver')['count']);

        $this->actingAs($maker);
        Livewire::test(NeedsAttentionWidget::class)->assertSee('No pending actions');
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

    private function submittedAt(InsuranceReceivable $receivable, int $currentStep): void
    {
        $request = ApprovalRequest::query()->create([
            'approvable_type' => $receivable->getMorphClass(),
            'approvable_id' => $receivable->id,
            'workflow_code' => ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH,
            'status' => ApprovalRequest::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ]);

        foreach (['branch_approver', 'business_maker', 'business_approver', 'insurance_maker', 'insurance_approver'] as $i => $role) {
            $request->steps()->create([
                'step_order' => $i + 1,
                'role_name' => $role,
                'status' => $i + 1 < $currentStep ? ApprovalStep::STATUS_APPROVED : ApprovalStep::STATUS_PENDING,
            ]);
        }
    }

    private function userWithRole(string $role, string $branchCode): User
    {
        $user = User::factory()->create(['branch_office_id' => BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail()->id]);
        $user->assignRole($role);

        return $user;
    }
}
