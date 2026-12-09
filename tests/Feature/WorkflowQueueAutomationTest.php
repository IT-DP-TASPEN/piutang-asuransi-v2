<?php

namespace Tests\Feature;

use App\Actions\ClaimStatusChangeRequest\ApproveClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\CreateAndSubmitClaimStatusChangeFromReceivableAction;
use App\Actions\InsuranceReceivable\ApproveInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\AutoSubmitInsuranceReceivableForInitialApprovalAction;
use App\Actions\InsuranceReceivable\CancelInsuranceReceivableAction;
use App\Actions\InsuranceReceivable\ConfirmCollectabilityChangeCompletedAction;
use App\Actions\InsuranceReceivable\CreateInsuranceReceivableAction;
use App\Actions\InsuranceReceivable\ExecuteEarlyTerminationWithRepaymentTopUpAction;
use App\Actions\InsuranceReceivable\PerformLoanInquiryAction;
use App\Actions\InsuranceReceivable\ResolveEarlyTerminationManuallyAction;
use App\Actions\InsuranceReceivable\ReturnInsuranceReceivableApprovalAction;
use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Filament\Resources\InsuranceReceivables\Pages\EditInsuranceReceivable;
use App\Filament\Resources\InsuranceReceivables\Pages\ViewInsuranceReceivable;
use App\Filament\Resources\InsuranceReceivables\RelationManagers\StageLogsRelationManager;
use App\Jobs\ExecuteEarlyTerminationJob;
use App\Jobs\RunLoanInquiryJob;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\EarlyTerminationTransaction;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\WalksApprovalChain;
use Tests\TestCase;

class WorkflowQueueAutomationTest extends TestCase
{
    use RefreshDatabase;
    use WalksApprovalChain;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_creating_receivable_queues_inquiry_and_writes_stage_logs(): void
    {
        $this->seedDependencies();
        Queue::fake();
        $maker = $this->userWithRole('branch_maker', '001');

        $receivable = app(CreateInsuranceReceivableAction::class)->handle([
            'loan_account_number' => '3010001000054745',
            'date_of_death' => '2026-05-01',
            'insurance_company_id' => InsuranceCompany::query()->firstOrFail()->id,
            'policy_number' => 'POL-001',
        ], $maker);

        Queue::assertPushed(RunLoanInquiryJob::class, fn (RunLoanInquiryJob $job): bool => $job->insuranceReceivableId === $receivable->id);
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_INQUIRY_QUEUED, $receivable->refresh()->system_status);
        $this->assertCount(0, $receivable->documents);
        $this->assertSame(['record_created', 'inquiry_queued'], $receivable->stageLogs()->pluck('event')->reverse()->values()->all());
    }

    public function test_creating_receivable_allows_documents_to_be_uploaded_later(): void
    {
        $this->seedDependencies();
        Queue::fake();
        $maker = $this->userWithRole('branch_maker', '001');

        $receivable = app(CreateInsuranceReceivableAction::class)->handle([
            'loan_account_number' => '3010001000054745',
            'date_of_death' => '2026-05-01',
            'insurance_company_id' => InsuranceCompany::query()->firstOrFail()->id,
            'policy_number' => 'POL-001',
        ], $maker);

        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_INQUIRY_QUEUED, $receivable->system_status);
        $this->assertCount(0, $receivable->documents);
    }

    public function test_inquiry_job_success_maps_response_and_writes_status_log(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $receivable = $this->receivableFor($maker);

        Http::fake([
            'http://core.test/inquiry/detail/loan' => Http::response([
                'responseCode' => '00',
                'description' => 'Success',
                'data' => [
                    'branchCode' => '001',
                    'loanOutStanding' => '230929055.00',
                    'accountNumber' => $receivable->loan_account_number,
                    'altNumber' => 'ALT-1',
                    'cifNo' => 'CIF-1',
                    'customerName' => 'Jane Customer',
                    'saForLoanRepayment' => '001000OPER',
                ],
            ]),
        ]);

        $this->runInquiryJob($receivable);

        $receivable = $receivable->refresh();
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED, $receivable->system_status);
        $this->assertSame('Jane Customer', $receivable->customer_name);
        $this->assertSame('230929055.00', $receivable->loan_outstanding);
        $this->assertNotNull($receivable->inquiry_completed_at);
        $this->assertTrue($receivable->stageLogs()->where('event', 'inquiry_completed')->exists());
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED, $receivable->workflow_status);
        $this->assertTrue($receivable->approvalRequests()
            ->where('workflow_code', ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH)
            ->exists());
    }

    public function test_inquiry_branch_mismatch_blocks_submission(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $receivable = $this->receivableFor($maker);

        Http::fake([
            'http://core.test/inquiry/detail/loan' => Http::response([
                'responseCode' => '00',
                'description' => 'Success',
                'data' => [
                    'branchCode' => '002',
                    'loanOutStanding' => '230929055.00',
                    'accountNumber' => $receivable->loan_account_number,
                ],
            ]),
        ]);

        $this->runInquiryJob($receivable);

        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_BRANCH_VALIDATION_FAILED, $receivable->refresh()->system_status);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_CANCELLED, $receivable->workflow_status);
        $this->assertTrue($receivable->stageLogs()->where('event', 'branch_validation_failed')->exists());

        Livewire::actingAs($maker)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertActionHidden('retryInquiry')
            ->assertActionHidden('cancelReceivable');
    }

    public function test_initial_inquiry_submits_agf_and_empty_repayment_accounts(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        Http::fake([
            'http://core.test/inquiry/detail/loan' => Http::sequence()
                ->push(['responseCode' => '00', 'description' => 'Success', 'data' => [
                    'branchCode' => '001', 'loanOutStanding' => '1000.00', 'saForLoanRepayment' => '0011234567',
                ]])
                ->push(['responseCode' => '00', 'description' => 'Success', 'data' => [
                    'branchCode' => '001', 'loanOutStanding' => '1000.00', 'saForLoanRepayment' => '',
                ]]),
        ]);

        foreach ([['0011234567', '3010001000054745'], [null, '3010001000054746']] as [$account, $loan]) {
            $receivable = $this->receivableFor($maker, ['loan_account_number' => $loan]);
            $this->runInquiryJob($receivable);

            $receivable->refresh();
            $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED, $receivable->workflow_status);
            $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED, $receivable->system_status);
            $this->assertSame($account, $receivable->saving_account_for_loan_repayment);
            $this->assertTrue($receivable->approvalRequests()->exists());
        }
    }

    public function test_branch_returned_receivable_save_queues_reinquiry(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $approver = $this->userWithRole('branch_approver', '001');
        $receivable = $this->receivableReadyForSubmit($maker);

        app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class)->handle($receivable, $maker);
        $returned = app(ReturnInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $approver, 'revise');

        Queue::fake();

        Livewire::actingAs($maker)
            ->test(EditInsuranceReceivable::class, ['record' => $returned->id])
            ->set('data.date_of_death', '2026-01-15')
            ->call('save')
            ->assertHasNoFormErrors();

        Queue::assertPushed(RunLoanInquiryJob::class, fn (RunLoanInquiryJob $job): bool => $job->insuranceReceivableId === $returned->id);
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_INQUIRY_QUEUED, $returned->refresh()->system_status);
        $this->assertTrue($returned->stageLogs()->where('event', 'branch_return_reinquiry_queued')->exists());
    }

    public function test_branch_returned_receivable_resubmits_after_successful_reinquiry(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $approver = $this->userWithRole('branch_approver', '001');
        $receivable = $this->receivableReadyForSubmit($maker);

        $submitted = app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class)->handle($receivable, $maker);
        $originalRequest = $submitted->approvalRequests()
            ->where('workflow_code', ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH)
            ->sole();
        $returned = app(ReturnInsuranceReceivableApprovalAction::class)->handle($submitted->refresh(), $approver, 'revise');

        Queue::fake();

        Livewire::actingAs($maker)
            ->test(EditInsuranceReceivable::class, ['record' => $returned->id])
            ->set('data.date_of_death', '2026-01-15')
            ->call('save')
            ->assertHasNoFormErrors();

        Http::fake([
            'http://core.test/inquiry/detail/loan' => Http::response([
                'responseCode' => '00',
                'description' => 'Success',
                'data' => [
                    'branchCode' => '001',
                    'loanOutStanding' => '230929055.00',
                    'accountNumber' => $returned->loan_account_number,
                    'altNumber' => 'ALT-1',
                    'cifNo' => 'CIF-REVISED',
                    'customerName' => 'Jane Customer',
                    'saForLoanRepayment' => '001000OPER',
                ],
            ]),
        ]);

        $this->runInquiryJob($returned->refresh());

        $this->assertSame(ApprovalRequest::STATUS_RETURNED, $originalRequest->refresh()->status);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED, $returned->refresh()->workflow_status);
        $this->assertSame(2, $returned->approvalRequests()
            ->where('workflow_code', ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH)
            ->count());
        $this->assertSame(1, $returned->approvalRequests()
            ->where('workflow_code', ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH)
            ->where('status', ApprovalRequest::STATUS_SUBMITTED)
            ->count());
    }

    public function test_technical_inquiry_failure_can_be_cancelled_then_operational_actions_hide(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $receivable = $this->receivableFor($maker, [
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_FAILED,
        ]);

        Livewire::actingAs($maker)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertActionVisible('retryInquiry')
            ->assertActionVisible('cancelReceivable');

        $cancelled = app(CancelInsuranceReceivableAction::class)->handle($receivable, $maker, 'Cannot complete inquiry.');

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_CANCELLED, $cancelled->workflow_status);
        $this->assertTrue($cancelled->stageLogs()->where('event', 'technical_inquiry_failure_cancelled')->exists());

        Livewire::actingAs($maker)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertActionHidden('retryInquiry')
            ->assertActionHidden('cancelReceivable')
            ->assertActionHidden('approveApproval')
            ->assertActionHidden('rejectApproval')
            ->assertActionHidden('returnApproval');
    }

    // R5B-01: a claim returned to the branch maker is not an inquiry failure; the timeline must not say so.
    public function test_cancel_description_reflects_why_the_claim_was_cancelled(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $failed = $this->receivableFor($maker, ['system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_FAILED]);
        $returned = $this->receivableFor($maker, [
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_REINQUIRY_REQUIRED,
        ]);

        $failedLog = app(CancelInsuranceReceivableAction::class)->handle($failed, $maker, 'No core data.')
            ->stageLogs()->where('event', 'technical_inquiry_failure_cancelled')->sole();
        $returnedLog = app(CancelInsuranceReceivableAction::class)->handle($returned, $maker, 'Heirs withdrew.')
            ->stageLogs()->where('event', 'technical_inquiry_failure_cancelled')->sole();

        $this->assertSame('Insurance Receivable cancelled by user: No core data.', $failedLog->description);
        $this->assertSame('Insurance Receivable cancelled by user: Heirs withdrew.', $returnedLog->description);
    }

    // D6: a draft whose inquiry completed but whose auto-submit failed can rerun the inquiry, which submits again.
    public function test_completed_inquiry_without_submission_can_retry_inquiry(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $stuck = $this->receivableFor($maker, ['system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED]);
        $submitted = $this->receivableFor($maker, ['system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED]);
        app(ApprovalService::class)->submit($submitted, ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH, $maker);

        Livewire::actingAs($maker)
            ->test(ViewInsuranceReceivable::class, ['record' => $stuck->id])
            ->assertActionVisible('retryInquiry');
        $this->assertFalse($submitted->refresh()->canRetryInquiry(), 'A draft already waiting for approval must not rerun the inquiry.');
    }

    public function test_accounting_approval_automatically_queues_early_termination(): void
    {
        Carbon::setTestNow('2026-05-31 10:20:30');
        config([
            'core_banking.base_url' => 'http://core.test',
            'core_banking.signature_secret' => 'secret-key',
            'services.contract_outstanding.base_url' => 'http://contract.test',
            'services.contract_outstanding.token' => 'test-token',
            'services.contract_outstanding.retry_times' => 0,
        ]);
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $it = $this->userWithRole('it_maker', '000');
        $accountingApprover = $this->userWithRole('accounting_approver', '000');
        $receivable = $this->receivableReadyForSubmit($maker, [
            'date_of_death' => '2026-05-01',
            'loan_outstanding' => '230929055.00',
        ]);

        Queue::fake();
        Http::fake([
            'http://core.test/inquiry/detail/loan' => Http::response([
                'responseCode' => '00',
                'description' => 'Success',
                'data' => [
                    'accountNumber' => $receivable->loan_account_number,
                    'altNumber' => 'ALT-1',
                    'branchCode' => '001',
                    'collectability' => '5',
                    'dpd' => 0,
                    'productID' => '301',
                    'productName' => 'Kredit Pegawai Aktif',
                    'saForLoanRepayment' => '001000oper',
                    'loanOutStanding' => '230929055.00',
                    'installmentAmount' => '1000.00',
                    'nextDueDate' => '20260501',
                ],
            ]),
            'http://contract.test/api/v1/loans/*/contractual*' => Http::response($this->contractResponse('230929055', $receivable->loan_account_number)),
        ]);

        app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class)->handle($receivable, $maker);
        $receivable = $this->walkClaimChain($receivable);
        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $it);
        $receivable = app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $this->chainUser('it_approver', $receivable));
        $receivable = app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable, $this->chainUser('accounting_maker', $receivable));
        $receivable = app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $accountingApprover);

        Queue::assertPushed(ExecuteEarlyTerminationJob::class);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->workflow_status);
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_QUEUED, $receivable->system_status);
        $this->assertSame('001000oper', $receivable->saving_account_for_loan_repayment);
        $this->assertTrue($receivable->stageLogs()->where('event', 'early_termination_queued')->exists());
    }

    public function test_early_termination_job_failure_then_retry_uses_new_reference(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        Carbon::setTestNow('2026-05-31 10:20:30');
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $receivable = $this->receivableReadyForSubmit($maker, [
            'loan_outstanding' => '230929055.00',
            'contract_outstanding_amount' => '230929055.00',
            'contract_outstanding_requested_as_of' => '2026-05-31',
            'contract_outstanding_as_of' => '2026-05-31',
            'contract_outstanding_product_code' => '301',
            'contract_outstanding_trx_type' => 'LSA01',
            'alt_number' => 'ALT-1',
            'saving_account_for_loan_repayment' => '001000OPER',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_QUEUED,
        ]);

        Http::fake([
            'http://core.test/inquiry/detail/loan' => Http::response([
                'responseCode' => '00',
                'description' => 'Success',
                'data' => [
                    'accountNumber' => $receivable->loan_account_number,
                    'altNumber' => 'ALT-1',
                    'branchCode' => '001',
                    'saForLoanRepayment' => '001000OPER',
                    'loanOutStanding' => '230929055.00',
                ],
            ]),
            'http://core.test/saving/account/balanceByAccNoOrAltNo*' => Http::response([
                'responseCode' => '00',
                'description' => 'Success',
                'data' => ['availableBalance' => '230929055.00', 'documentStatus' => 'Active'],
            ]),
            'http://core.test/trx/transfer/gl-to-gl' => Http::response([
                'responseCode' => '00',
                'description' => 'Success',
                'data' => [],
            ]),
            'http://core.test/loan/earlytermination/' => Http::sequence()
                ->push(['responseCode' => '99', 'description' => 'Temporary failure', 'data' => []])
                ->push(['responseCode' => '00', 'description' => 'Success', 'data' => ['transactionId' => 'TRX-1']]),
        ]);

        (new ExecuteEarlyTerminationJob($receivable->id, $maker->id))->handle(
            app(ExecuteEarlyTerminationWithRepaymentTopUpAction::class),
            app(InsuranceReceivableStageLogger::class),
        );

        $first = EarlyTerminationTransaction::query()->sole();
        $this->assertSame(EarlyTerminationTransaction::STATUS_FAILED, $first->status);
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_FAILED, $receivable->refresh()->system_status);

        (new ExecuteEarlyTerminationJob($receivable->id, $maker->id))->handle(
            app(ExecuteEarlyTerminationWithRepaymentTopUpAction::class),
            app(InsuranceReceivableStageLogger::class),
        );

        $second = EarlyTerminationTransaction::query()->latest('id')->firstOrFail();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('ETERM'.$receivable->id.'001', $first->trx_reference);
        $this->assertSame('ETERM'.$receivable->id.'002', $second->trx_reference);
        $this->assertSame(EarlyTerminationTransaction::STATUS_FAILED, $first->refresh()->status);
        $this->assertSame(EarlyTerminationTransaction::STATUS_SUCCESS, $second->status);
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_EXECUTED, $receivable->refresh()->system_status);
    }

    public function test_early_termination_failure_can_be_resolved_manually_and_remains_non_terminal(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        $this->seedDependencies();
        $accountingApprover = $this->userWithRole('accounting_approver', '000');
        $insuranceMaker = $this->userWithRole('insurance_maker', '000');
        $receivable = $this->receivableReadyForSubmit($this->userWithRole('branch_maker', '001'), [
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_FAILED,
            'receivable_formation_date' => '2026-05-31',
            'receivable_amount' => '1000.00',
        ]);
        Http::fake([
            'http://core.test/inquiry/detail/loan' => Http::response([
                'responseCode' => '77',
                'description' => 'Data Not Found',
                'data' => [],
            ]),
        ]);

        $resolved = app(ResolveEarlyTerminationManuallyAction::class)->handle($receivable, $accountingApprover);

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_RESOLVED, $resolved->workflow_status);
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_RESOLVED, $resolved->system_status);
        $this->assertFalse($resolved->isTerminal());
        $this->assertTrue($resolved->stageLogs()->where('event', 'early_termination_resolved_after_manual_core_execution')->exists());

        Livewire::actingAs($insuranceMaker)
            ->test(ViewInsuranceReceivable::class, ['record' => $resolved->id])
            ->assertActionVisible('updateClaimStatus');
    }

    public function test_view_page_exposes_workflow_actions_and_edit_page_hides_them(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('branch_maker', '001');
        $receivable = $this->receivableReadyForSubmit($maker);

        Livewire::actingAs($maker)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertActionDoesNotExist('submitForApproval');

        Livewire::actingAs($maker)
            ->test(EditInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertActionDoesNotExist('submitForApproval')
            ->assertActionDoesNotExist('approveApproval')
            ->assertActionDoesNotExist('rejectApproval')
            ->assertActionDoesNotExist('returnApproval')
            ->assertActionDoesNotExist('retryInquiry')
            ->assertActionDoesNotExist('retryEarlyTermination');
    }

    public function test_stage_logs_relation_manager_is_registered(): void
    {
        $this->assertContains(StageLogsRelationManager::class, InsuranceReceivableResource::getRelations());
    }

    public function test_view_page_renders_labeled_action_group_buttons(): void
    {
        $this->seedDependencies();
        $superAdmin = $this->userWithRole('super_admin', '000');
        $maker = $this->userWithRole('branch_maker', '001');
        $receivable = app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class)
            ->handle($this->receivableReadyForSubmit($maker), $maker);

        Livewire::actingAs($superAdmin)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertSee('Approval')
            ->assertSee('System')
            // Claim status only applies once the receivable is formed; this one is still in branch approval.
            ->assertDontSee('Claim Status');
    }

    public function test_claim_status_update_can_be_submitted_and_approved_from_receivable_view(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $approver = $this->userWithRole('insurance_approver', '000');
        $receivable = $this->receivableReadyForSubmit($this->userWithRole('branch_maker', '001'));
        $receivable->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED])->save();
        $originalStatusId = $receivable->claim_status_id;
        $targetStatus = ClaimStatus::query()->where('code', 'approved')->firstOrFail();

        Livewire::actingAs($maker)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertActionVisible('updateClaimStatus');

        app(CreateAndSubmitClaimStatusChangeFromReceivableAction::class)->handle($receivable, $maker, [
            'to_claim_status_id' => $targetStatus->id,
            'reason' => 'Insurance approved claim.',
            'decision_date' => today()->toDateString(),
        ]);

        $request = $receivable->claimStatusChangeRequests()->sole();
        $this->assertSame(ClaimStatusChangeRequest::STATUS_SUBMITTED, $request->status);
        $this->assertSame($originalStatusId, $receivable->refresh()->claim_status_id);
        $this->assertTrue($receivable->stageLogs()->where('event', 'claim_status_update_requested')->exists());

        Livewire::actingAs($approver)
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertActionVisible('approveClaimStatusUpdate');

        app(ApproveClaimStatusChangeRequestAction::class)->handle($request, $approver);

        $this->assertSame($targetStatus->id, $receivable->refresh()->claim_status_id);
        $this->assertSame(ClaimStatusChangeRequest::STATUS_APPROVED, $request->refresh()->status);
        $this->assertTrue($receivable->stageLogs()->where('event', 'claim_status_update_approved')->exists());
    }

    private function runInquiryJob(InsuranceReceivable $receivable): void
    {
        (new RunLoanInquiryJob($receivable->id))->handle(
            app(PerformLoanInquiryAction::class),
            app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class),
            app(InsuranceReceivableStageLogger::class),
        );
    }

    private function seedDependencies(): void
    {
        $this->seed([
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            RolePermissionSeeder::class,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function receivableFor(User $user, array $attributes = []): InsuranceReceivable
    {
        return InsuranceReceivable::factory()->create([
            'branch_office_id' => $user->branch_office_id,
            'branch_code' => $user->branchOffice->branch_code,
            'loan_account_number' => '3010001000054745',
            'death_document_condition' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_HOSPITAL,
            'saving_account_for_loan_repayment' => '001000OPER',
            'created_by' => $user->id,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function receivableReadyForSubmit(User $user, array $attributes = []): InsuranceReceivable
    {
        $receivable = $this->receivableFor($user, $attributes);
        $receivable->forceFill([
            'system_status' => $attributes['system_status'] ?? InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED,
            'inquiry_completed_at' => now(),
        ])->saveQuietly();

        return $receivable->refresh();
    }

    private function contractResponse(string $amount, string $accountNumber): string
    {
        return '{"requested_account":"'.$accountNumber.'","primary_account":"'.$accountNumber.'","as_of":"2026-05-31","contract_rate":12.50,"contractual_outstanding":'.$amount.',"position_source":"DWH","repayment_history":[]}';
    }

    private function userWithRole(string $role, string $branchCode): User
    {
        $branchOffice = BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail();
        $user = User::factory()->create(['branch_office_id' => $branchOffice->id]);
        $user->assignRole($role);

        return $user;
    }
}
