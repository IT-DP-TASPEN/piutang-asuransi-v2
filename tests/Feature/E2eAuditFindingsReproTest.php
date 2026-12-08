<?php

namespace Tests\Feature;

use App\Actions\Ckpn\GenerateMonthlyCkpnWorkpaperAction;
use App\Actions\InsuranceReceivable\CreateInsuranceReceivableAction;
use App\Actions\InsuranceReceivable\RejectInsuranceReceivableApprovalAction;
use App\Jobs\RunKolekRpaJob;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\CkpnWorkpaper;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use App\Models\ReceivablePayment;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\CkpnAgeBucketSeeder;
use Database\Seeders\CkpnCalculationRuleSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Reproductions for the E2E audit findings (2026-12-07, round 3). Each test asserts the EXPECTED behaviour,
 * so it is red until the finding is fixed. Uncommitted on purpose: audit = report first.
 */
class E2eAuditFindingsReproTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->seed([
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            RolePermissionSeeder::class,
            CkpnAgeBucketSeeder::class,
            CkpnCalculationRuleSeeder::class,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** Finding: a date of death in the future is accepted at input. */
    public function test_future_date_of_death_is_rejected_at_input(): void
    {
        Queue::fake();

        $this->expectException(ValidationException::class);

        app(CreateInsuranceReceivableAction::class)->handle($this->draft(['date_of_death' => '2027-12-07']), $this->user('branch_maker', '002'));
    }

    /** Finding: a second active receivable for the same loan is accepted (no duplicate guard). */
    public function test_second_active_receivable_for_the_same_loan_is_rejected(): void
    {
        Queue::fake();
        $maker = $this->user('branch_maker', '002');
        app(CreateInsuranceReceivableAction::class)->handle($this->draft(), $maker);

        $this->expectException(ValidationException::class);

        app(CreateInsuranceReceivableAction::class)->handle($this->draft(), $maker);
    }

    /** Finding: rejecting after the OPER switch never queues the restore of the debtor's autodebit account. */
    public function test_reject_after_oper_switch_restores_the_debtor_repayment_account(): void
    {
        Queue::fake();
        $receivable = $this->submittedAfterOperSwitch();
        $branchApprover = $this->user('branch_approver', '002');
        app(ApprovalService::class)->approveCurrentStep(app(ApprovalService::class)->latestActiveRequest($receivable), $branchApprover);
        app(ApprovalService::class)->approveCurrentStep(app(ApprovalService::class)->latestActiveRequest($receivable), $this->user('business_maker', '000'));

        app(RejectInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $this->user('business_approver', '000'), 'Data salah, input ulang.');

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_REJECTED, $receivable->refresh()->workflow_status);
        Queue::assertPushed(RunKolekRpaJob::class, fn (RunKolekRpaJob $job): bool => $job->operation === RunKolekRpaJob::OPERATION_RESTORE_REPAYMENT_ACCOUNT);
    }

    /**
     * Finding (chain): after a rejected receivable left the loan on branch OPER, a re-input of the same loan skips the
     * OPER RPA, so the debtor's real account is never remembered: "Debit from Debtor's Saving" then targets OPER.
     */
    public function test_reinput_after_rejection_still_knows_the_debtor_saving_account(): void
    {
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => BranchOffice::query()->where('branch_code', '002')->value('id'),
            'branch_code' => '002',
            'loan_account_number' => '3010020000000999',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED,
            // Fresh inquiry of a loan whose earlier receivable was rejected after the OPER switch.
            'saving_account_for_loan_repayment' => '002000OPER',
            'original_saving_account_for_loan_repayment' => null,
        ]);

        app()->call([new RunKolekRpaJob($receivable->id, RunKolekRpaJob::OPERATION_OPER_ACCOUNT), 'handle']);

        $this->assertNotSame('002000OPER', $receivable->refresh()->debtorSavingAccount());
    }

    /** Finding: a CKPN workpaper for a past cutoff uses today's remaining balance, not the balance at the cutoff. */
    public function test_backdated_cutoff_uses_the_remaining_balance_at_the_cutoff(): void
    {
        $branch = BranchOffice::query()->where('branch_code', '002')->firstOrFail();
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => '002',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_EXECUTED,
            'receivable_formation_date' => '2026-11-03',
            'receivable_amount' => '10000000.00',
            'remaining_receivable_amount' => '10000000.00',
        ]);
        // Paid on 3 Dec, after the 30 Nov cutoff; Accounting prepares the November CKPN on 7 Dec.
        ReceivablePayment::query()->create(['insurance_receivable_id' => $receivable->id, 'amount' => '4000000.00', 'paid_at' => '2026-12-03', 'created_by' => $this->user('accounting_maker', '000')->id]);
        $receivable->forceFill(['remaining_receivable_amount' => '6000000.00'])->save();

        $workpaper = app(GenerateMonthlyCkpnWorkpaperAction::class)->handle(CkpnWorkpaper::query()->create(['period' => '2026-11-30', 'branch_office_id' => $branch->id]));

        $this->assertEquals('10000000.00', $workpaper->items()->sole()->remaining_receivable_amount);
    }

    private function submittedAfterOperSwitch(): InsuranceReceivable
    {
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => BranchOffice::query()->where('branch_code', '002')->value('id'),
            'branch_code' => '002',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED,
            'saving_account_for_loan_repayment' => '002000OPER',
            'original_saving_account_for_loan_repayment' => '1020010000001995',
        ]);
        app(ApprovalService::class)->submit($receivable, ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH, $this->user('branch_maker', '002'));

        return $receivable;
    }

    /** @return array<string, mixed> */
    private function draft(array $overrides = []): array
    {
        return [
            'loan_account_number' => '3010020000000006',
            'date_of_death' => '2026-11-25',
            'death_document_condition' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_HOME,
            'insurance_company_id' => InsuranceCompany::query()->where('name', 'TASPEN LIFE')->value('id'),
            'policy_number' => 'POL-001',
            ...$overrides,
        ];
    }

    private function user(string $role, string $branchCode): User
    {
        $user = User::factory()->create(['branch_office_id' => BranchOffice::query()->where('branch_code', $branchCode)->value('id')]);
        $user->assignRole($role);

        return $user;
    }
}
