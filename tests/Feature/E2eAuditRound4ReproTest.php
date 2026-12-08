<?php

namespace Tests\Feature;

use App\Actions\Ckpn\GenerateMonthlyCkpnWorkpaperAction;
use App\Actions\CkpnAdjustment\PrepareCkpnAdjustmentDataAction;
use App\Actions\CkpnAdjustment\SubmitCkpnAdjustmentAction;
use App\Actions\CkpnWorkpaper\ApproveCkpnWorkpaperAction;
use App\Actions\CkpnWorkpaper\SubmitCkpnWorkpaperAction;
use App\Actions\ClaimStatusChangeRequest\CreateAndSubmitClaimStatusChangeFromReceivableAction;
use App\Actions\InsuranceReceivable\PerformLoanInquiryAction;
use App\Actions\InsuranceReceivable\PrepareInsuranceReceivableDraftAction;
use App\Models\BranchOffice;
use App\Models\CkpnAdjustment;
use App\Models\CkpnWorkpaper;
use App\Models\ClaimStatus;
use App\Models\GlToGlTransaction;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Reproductions for the E2E audit findings (2026-12-07, round 4, full E2E). Each test asserts the EXPECTED behaviour,
 * so it is red until the finding is fixed. Uncommitted on purpose: audit = report first.
 */
class E2eAuditRound4ReproTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            RolePermissionSeeder::class,
            CkpnAgeBucketSeeder::class,
            CkpnCalculationRuleSeeder::class,
        ]);
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
    }

    /** Finding: a loan Core reports as Closed with outstanding 0 passes inquiry and enters approval + OPER RPA. */
    public function test_closed_loan_with_zero_outstanding_is_rejected_at_inquiry(): void
    {
        $this->fakeLoanInquiry(['status' => 'Closed', 'loanOutStanding' => '0.00']);
        $user = $this->user('branch_maker', '002');

        $this->expectException(ValidationException::class);

        app(PerformLoanInquiryAction::class)->handle($this->draft($user, '2026-11-20'), $user);
    }

    /** Finding: a date of death years before the loan start (disbursement) is accepted. */
    public function test_date_of_death_before_loan_start_is_rejected(): void
    {
        $this->fakeLoanInquiry(['startPeriod' => '2024-12-17']);
        $user = $this->user('branch_maker', '002');

        $this->expectException(ValidationException::class);

        app(PerformLoanInquiryAction::class)->handle($this->draft($user, '2020-01-01'), $user);
    }

    /** Finding: a CKPN adjustment can be requested (and approved) on an item of an already approved workpaper. */
    public function test_adjustment_cannot_be_requested_on_an_approved_workpaper(): void
    {
        $workpaper = $this->workpaperWithItem();
        app(SubmitCkpnWorkpaperAction::class)->handle($workpaper, $this->user('accounting_maker', '000'));
        $workpaper = app(ApproveCkpnWorkpaperAction::class)->handle($workpaper->refresh(), $this->user('accounting_approver', '000'));
        $this->assertSame(CkpnWorkpaper::STATUS_APPROVED, $workpaper->status);

        $this->expectException(ValidationException::class);

        $this->requestAdjustment($workpaper, '1000.00');
    }

    /** Finding: a workpaper is approved while one of its adjustments is still pending; approving the adjustment later changes the approved totals. */
    public function test_workpaper_cannot_be_submitted_while_an_adjustment_is_pending(): void
    {
        // Adjusting after submit is refused outright, so a pending adjustment can only come from the draft stage.
        $workpaper = $this->workpaperWithItem();
        $this->requestAdjustment($workpaper, '1000.00');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('pending CKPN adjustments');

        app(SubmitCkpnWorkpaperAction::class)->handle($workpaper->refresh(), $this->user('accounting_maker', '000'));
    }

    public function test_adjustment_cannot_be_requested_on_a_submitted_workpaper(): void
    {
        $workpaper = $this->workpaperWithItem();
        app(SubmitCkpnWorkpaperAction::class)->handle($workpaper, $this->user('accounting_maker', '000'));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('before the workpaper is submitted');

        $this->requestAdjustment($workpaper->refresh(), '1000.00');
    }

    /** Finding: requested CKPN above the remaining receivable is accepted (144% in UI); far above it crashes with a DB 500. */
    public function test_adjustment_cannot_exceed_the_remaining_receivable(): void
    {
        $workpaper = $this->workpaperWithItem();

        $this->expectException(ValidationException::class);

        $this->requestAdjustment($workpaper, '15000.00');
    }

    /** Finding: claim status can be set (e.g. DISETUJUI ASURANSI) while the receivable is still awaiting initial approval. */
    public function test_claim_status_cannot_change_before_the_receivable_is_formed(): void
    {
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => BranchOffice::query()->where('branch_code', '002')->value('id'),
            'branch_code' => '002',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
            'claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::ON_PROCESS_CODE)->value('id'),
        ]);

        $this->expectException(ValidationException::class);

        app(CreateAndSubmitClaimStatusChangeFromReceivableAction::class)->handle($receivable, $this->user('business_maker', '000'), [
            'to_claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::APPROVED_CODE)->value('id'),
            'reason' => 'Asuransi setuju',
        ]);
    }

    /** Finding: a claim status request to the status the receivable already has is accepted and approved. */
    public function test_claim_status_change_to_the_current_status_is_rejected(): void
    {
        $rejectedId = ClaimStatus::query()->where('code', ClaimStatus::REJECTED_CODE)->value('id');
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => BranchOffice::query()->where('branch_code', '002')->value('id'),
            'branch_code' => '002',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_EXECUTED,
            'claim_status_id' => $rejectedId,
        ]);

        $this->expectException(ValidationException::class);

        app(CreateAndSubmitClaimStatusChangeFromReceivableAction::class)->handle($receivable, $this->user('business_maker', '000'), [
            'to_claim_status_id' => $rejectedId,
            'reason' => 'No-op',
        ]);
    }

    /** Finding: Accounting cannot see the post-death refund GL it posted (GL-to-GL list is 403, receivable page has no refund tab). */
    public function test_accounting_can_view_post_death_refund_gl_transactions(): void
    {
        $this->assertTrue($this->user('accounting_approver', '000')->can('viewAny', GlToGlTransaction::class));
        $this->assertTrue($this->user('accounting_maker', '000')->can('viewAny', GlToGlTransaction::class));
    }

    /** Codex M-review #1: a returned receivable edited onto a used loan number must not block the real one's approval re-inquiry. */
    public function test_duplicate_returned_receivable_does_not_block_the_original_reinquiry(): void
    {
        $this->fakeLoanInquiry([]);
        $original = $this->existing(InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED);
        $this->existing(InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER);

        $receivable = app(PerformLoanInquiryAction::class)->handle($original, $this->user('branch_approver', '002'));

        $this->assertSame('25477768.00', (string) $receivable->loan_outstanding);
    }

    /** Codex M-review #4: a returned receivable whose loan number was changed to a closed loan still needs the closed check. */
    public function test_returned_receivable_moved_to_a_closed_loan_is_rejected(): void
    {
        $this->fakeLoanInquiry(['status' => 'Closed', 'loanOutStanding' => '0.00']);
        $returned = $this->existing(InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER);

        $this->expectException(ValidationException::class);

        app(PerformLoanInquiryAction::class)->handle($returned, $this->user('branch_maker', '002'));
    }

    /** Codex M-review #2: a draft adjustment edited above the remaining receivable must not pass submit. */
    public function test_edited_adjustment_above_the_remaining_receivable_cannot_be_submitted(): void
    {
        $workpaper = $this->workpaperWithItem();
        $maker = $this->user('accounting_maker', '000');
        $adjustment = $workpaper->items()->sole()->adjustments()->create(app(PrepareCkpnAdjustmentDataAction::class)->handle([
            'ckpn_workpaper_item_id' => $workpaper->items()->sole()->id,
            'requested_adjusted_ckpn_amount' => '1000.00',
            'reason' => 'Uji',
        ], $maker));
        $adjustment->forceFill(['requested_adjusted_ckpn_amount' => '15000.00', 'requested_adjusted_ckpn_rate' => '150.0000'])->save();

        $this->expectException(ValidationException::class);

        app(SubmitCkpnAdjustmentAction::class)->handle($adjustment->refresh(), $maker);
    }

    private function existing(string $workflowStatus): InsuranceReceivable
    {
        return InsuranceReceivable::factory()->create([
            'branch_office_id' => BranchOffice::query()->where('branch_code', '002')->value('id'),
            'branch_code' => '002',
            'loan_account_number' => '3010020000000025',
            'date_of_death' => '2026-11-20',
            'workflow_status' => $workflowStatus,
        ]);
    }

    private function fakeLoanInquiry(array $overrides): void
    {
        Http::fake(['http://core.test/inquiry/detail/loan' => Http::response([
            'responseCode' => '00',
            'description' => 'SUCCESS',
            'data' => [
                'branchCode' => '002',
                'accountNumber' => '3010020000000025',
                'customerName' => 'Debitur Uji',
                'status' => 'Active',
                'loanOutStanding' => '25477768.00',
                'collectability' => '1',
                'dpd' => 0,
                'productID' => '302',
                'saForLoanRepayment' => '1020010000001995',
                'startPeriod' => '2024-12-17',
                'endPeriod' => '2037-12-17',
                ...$overrides,
            ],
        ])]);
    }

    private function draft(User $user, string $dateOfDeath): InsuranceReceivable
    {
        return InsuranceReceivable::query()->create(app(PrepareInsuranceReceivableDraftAction::class)->handle([
            'loan_account_number' => '3010020000000025',
            'date_of_death' => $dateOfDeath,
            'death_document_condition' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_HOME,
            'insurance_company_id' => InsuranceCompany::query()->where('name', 'TASPEN LIFE')->value('id'),
        ], $user));
    }

    private function workpaperWithItem(): CkpnWorkpaper
    {
        $branch = BranchOffice::query()->where('branch_code', '002')->firstOrFail();
        InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => '002',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_EXECUTED,
            'receivable_formation_date' => '2026-12-07',
            'receivable_amount' => '10000.00',
            'remaining_receivable_amount' => '10000.00',
        ]);

        return app(GenerateMonthlyCkpnWorkpaperAction::class)->handle(
            CkpnWorkpaper::query()->create(['period' => '2026-12-31', 'branch_office_id' => $branch->id]),
        );
    }

    private function requestAdjustment(CkpnWorkpaper $workpaper, string $amount): CkpnAdjustment
    {
        $maker = $this->user('accounting_maker', '000');
        $payload = app(PrepareCkpnAdjustmentDataAction::class)->handle([
            'ckpn_workpaper_item_id' => $workpaper->items()->sole()->id,
            'requested_adjusted_ckpn_amount' => $amount,
            'reason' => 'Uji',
        ], $maker);

        return app(SubmitCkpnAdjustmentAction::class)->handle($workpaper->items()->sole()->adjustments()->create($payload), $maker);
    }

    private function user(string $role, string $branchCode): User
    {
        $user = User::factory()->create(['branch_office_id' => BranchOffice::query()->where('branch_code', $branchCode)->value('id')]);
        $user->assignRole($role);

        return $user;
    }
}
