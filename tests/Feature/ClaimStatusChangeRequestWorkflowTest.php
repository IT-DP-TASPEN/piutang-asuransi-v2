<?php

namespace Tests\Feature;

use App\Actions\ClaimStatusChangeRequest\ApproveClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\CancelClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\CreateAndSubmitClaimStatusChangeFromReceivableAction;
use App\Actions\ClaimStatusChangeRequest\PrepareClaimStatusChangeRequestDataAction;
use App\Actions\ClaimStatusChangeRequest\RejectClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\SubmitClaimStatusChangeRequestAction;
use App\Actions\InsuranceCoverLetter\GenerateInsuranceCoverLetterAction;
use App\Filament\Resources\InsuranceReceivables\Pages\ViewInsuranceReceivable;
use App\Filament\Resources\InsuranceReceivables\RelationManagers\ClaimStatusChangeRequestsRelationManager;
use App\Models\ApprovalLog;
use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Models\BranchOffice;
use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceCoverLetter;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimDocumentSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\InsuranceCoverLetterSettingSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ClaimStatusChangeRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_submitting_claim_status_request_creates_approval_and_does_not_update_receivable_status(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $receivable = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $originalStatusId = $receivable->claim_status_id;
        $targetStatus = ClaimStatus::query()->where('code', 'approved')->firstOrFail();
        $request = $this->createDraftRequest($receivable, $targetStatus, $maker);

        $request = app(SubmitClaimStatusChangeRequestAction::class)->handle($request, $maker, 'submit status update');

        $this->assertSame(ClaimStatusChangeRequest::STATUS_SUBMITTED, $request->status);
        $this->assertSame($originalStatusId, $receivable->refresh()->claim_status_id);

        $approvalRequest = ApprovalRequest::query()->sole();
        $this->assertSame(ApprovalRequest::WORKFLOW_CLAIM_STATUS_UPDATE, $approvalRequest->workflow_code);
        $this->assertSame(ApprovalRequest::STATUS_SUBMITTED, $approvalRequest->status);
        $this->assertSame($maker->id, $approvalRequest->submitted_by);

        $step = ApprovalStep::query()->sole();
        $this->assertSame('insurance_approver', $step->role_name);
        $this->assertSame(ApprovalStep::STATUS_PENDING, $step->status);
        $this->assertSame('submitted', ApprovalLog::query()->sole()->action);
    }

    public function test_approving_claim_status_request_updates_receivable_status(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $approver = $this->userWithRole('insurance_approver', '000');
        $receivable = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $targetStatus = ClaimStatus::query()->where('code', ClaimStatus::REJECTED_CODE)->firstOrFail();
        $request = $this->createDraftRequest($receivable, $targetStatus, $maker);

        $request = app(SubmitClaimStatusChangeRequestAction::class)->handle($request, $maker);
        $request = app(ApproveClaimStatusChangeRequestAction::class)->handle($request, $approver, 'approved');

        $this->assertSame(ClaimStatusChangeRequest::STATUS_APPROVED, $request->status);
        $this->assertSame($approver->id, $request->approved_by);
        $this->assertNotNull($request->approved_at);
        $this->assertSame($targetStatus->id, $receivable->refresh()->claim_status_id);
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, ApprovalRequest::query()->sole()->status);
    }

    public function test_rejected_claim_status_request_does_not_update_receivable_status(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $approver = $this->userWithRole('insurance_approver', '000');
        $receivable = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $originalStatusId = $receivable->claim_status_id;
        $targetStatus = ClaimStatus::query()->where('code', ClaimStatus::REJECTED_CODE)->firstOrFail();
        $request = $this->createDraftRequest($receivable, $targetStatus, $maker);

        $request = app(SubmitClaimStatusChangeRequestAction::class)->handle($request, $maker);
        $request = app(RejectClaimStatusChangeRequestAction::class)->handle($request, $approver, 'not valid');

        $this->assertSame(ClaimStatusChangeRequest::STATUS_REJECTED, $request->status);
        $this->assertSame($originalStatusId, $receivable->refresh()->claim_status_id);
        $this->assertSame(ApprovalRequest::STATUS_REJECTED, ApprovalRequest::query()->sole()->status);
    }

    public function test_draft_claim_status_request_can_be_cancelled(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $receivable = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $targetStatus = ClaimStatus::query()->where('code', ClaimStatus::REJECTED_CODE)->firstOrFail();
        $request = $this->createDraftRequest($receivable, $targetStatus, $maker);

        $request = app(CancelClaimStatusChangeRequestAction::class)->handle($request, $maker, 'not needed');

        $this->assertSame(ClaimStatusChangeRequest::STATUS_CANCELLED, $request->status);
        $this->assertTrue($receivable->stageLogs()->where('event', 'claim_status_update_cancelled')->exists());
    }

    public function test_claim_status_request_rejects_non_decision_target_status(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $receivable = InsuranceReceivable::factory()->create();
        $customStatus = ClaimStatus::query()->create([
            'code' => 'custom_phase4_status',
            'name' => 'Custom Phase 4 Status',
            'is_default' => false,
            'is_terminal' => false,
            'is_active' => true,
        ]);

        $this->expectException(ValidationException::class);

        $this->createDraftRequest($receivable, $customStatus, $maker);
    }

    public function test_cover_letter_draft_can_be_generated_from_receivable(): void
    {
        $this->seedDependencies();
        Storage::fake('local');
        $user = $this->userWithRole('insurance_maker', '000');
        $receivable = InsuranceReceivable::factory()->create([
            'loan_account_number' => '3010010000000068',
            'customer_name' => 'Jane Customer',
            'date_of_death' => '2026-01-15',
            'loan_outstanding' => '230929055.00',
            'contract_outstanding_amount' => '225000000.00',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
        ]);

        $letter = app(GenerateInsuranceCoverLetterAction::class)->handle($receivable, $user);

        $this->assertSame($receivable->id, $letter->insurance_receivable_id);
        $this->assertSame($receivable->insurance_company_id, $letter->insurance_company_id);
        $this->assertSame($user->id, $letter->created_by);
        $this->assertSame(InsuranceCoverLetter::STATUS_GENERATED, $letter->status);
        $this->assertSame('Pengajuan Klaim Asuransi 3010010000000068', $letter->subject);
        $this->assertStringContainsString('Jane Customer', $letter->rendered_html);
        $this->assertStringContainsString('Rp 225.000.000', $letter->rendered_html);
    }

    public function test_returned_claim_status_request_can_be_resubmitted_from_the_receivable_page(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $receivable = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $request = $receivable->claimStatusChangeRequests()->create([
            'from_claim_status_id' => $receivable->claim_status_id,
            'to_claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::APPROVED_CODE)->value('id'),
            'reason' => 'Revised',
            'decision_date' => today()->toDateString(),
            'requested_by' => $maker->id,
            'status' => ClaimStatusChangeRequest::STATUS_RETURNED,
        ]);

        Livewire::actingAs($maker)
            ->test(ClaimStatusChangeRequestsRelationManager::class, [
                'ownerRecord' => $receivable,
                'pageClass' => ViewInsuranceReceivable::class,
            ])
            ->callTableAction('submit', $request, ['reason' => 'Corrected after return']);

        $this->assertSame(ClaimStatusChangeRequest::STATUS_SUBMITTED, $request->refresh()->status);
        $this->assertSame('Corrected after return', $request->reason);
    }

    // R5: a finished claim (Selesai/Dibatalkan) keeps its claim status; no create, submit, approve or UI action.
    public function test_finished_claim_status_cannot_be_changed(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $approver = $this->userWithRole('insurance_approver', '000');
        $receivable = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $rejected = ClaimStatus::query()->where('code', ClaimStatus::REJECTED_CODE)->firstOrFail();
        $submitted = app(SubmitClaimStatusChangeRequestAction::class)->handle($this->createDraftRequest($receivable, $rejected, $maker), $maker);
        $draft = ClaimStatusChangeRequest::query()->create([
            'insurance_receivable_id' => $receivable->id,
            'from_claim_status_id' => $receivable->claim_status_id,
            'to_claim_status_id' => $rejected->id,
            'requested_by' => $maker->id,
            'status' => ClaimStatusChangeRequest::STATUS_DRAFT,
        ]);
        // No open request on this one, so only the finished claim can hide the action.
        $untouched = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        Livewire::actingAs($maker)->test(ViewInsuranceReceivable::class, ['record' => $untouched->id])
            ->assertActionVisible('updateClaimStatus');
        InsuranceReceivable::query()->whereKey([$receivable->id, $untouched->id])
            ->update(['claim_lifecycle_status' => InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI]);
        $receivable->refresh();

        Livewire::actingAs($maker)
            ->test(ViewInsuranceReceivable::class, ['record' => $untouched->id])
            ->assertActionHidden('updateClaimStatus');

        foreach ([
            fn () => $this->createDraftRequest($receivable, $rejected, $maker),
            fn () => app(SubmitClaimStatusChangeRequestAction::class)->handle($draft, $maker),
            fn () => app(ApproveClaimStatusChangeRequestAction::class)->handle($submitted->refresh(), $approver),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A finished claim status was changeable.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('insurance_receivable_id', $e->errors());
            }
        }

        $this->assertNotSame($rejected->id, $receivable->refresh()->claim_status_id);
    }

    // A page or request loaded before payoff holds a stale receivable; the lock must use the fresh row.
    public function test_stale_receivable_cannot_change_a_claim_finished_since_it_was_loaded(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $approver = $this->userWithRole('insurance_approver', '000');
        $rejected = ClaimStatus::query()->where('code', ClaimStatus::REJECTED_CODE)->firstOrFail();
        $formed = ['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED];

        $forCreate = InsuranceReceivable::factory()->create($formed);
        $forSubmit = InsuranceReceivable::factory()->create($formed);
        $draft = ClaimStatusChangeRequest::query()->create([
            'insurance_receivable_id' => $forSubmit->id,
            'from_claim_status_id' => $forSubmit->claim_status_id,
            'to_claim_status_id' => $rejected->id,
            'decision_date' => today()->toDateString(),
            'reason' => 'Stale draft',
            'requested_by' => $maker->id,
            'status' => ClaimStatusChangeRequest::STATUS_DRAFT,
        ]);
        $draft->load('insuranceReceivable');
        $forApprove = InsuranceReceivable::factory()->create($formed);
        $submitted = app(SubmitClaimStatusChangeRequestAction::class)->handle($this->createDraftRequest($forApprove, $rejected, $maker), $maker);
        $submitted->load('insuranceReceivable');
        $forFinalize = InsuranceReceivable::factory()->create($formed);
        $toFinalize = app(SubmitClaimStatusChangeRequestAction::class)->handle($this->createDraftRequest($forFinalize, $rejected, $maker), $maker);

        InsuranceReceivable::query()->whereKey([$forCreate->id, $forSubmit->id, $forApprove->id, $forFinalize->id])
            ->update(['claim_lifecycle_status' => InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI]);

        foreach ([
            'create' => fn () => app(CreateAndSubmitClaimStatusChangeFromReceivableAction::class)->handle($forCreate, $maker, [
                'to_claim_status_id' => $rejected->id,
                'decision_date' => today()->toDateString(),
                'reason' => 'Stale page',
            ]),
            'submit' => fn () => app(SubmitClaimStatusChangeRequestAction::class)->handle($draft, $maker),
            'approve' => fn () => app(ApproveClaimStatusChangeRequestAction::class)->handle($submitted, $approver),
            'finalize' => fn () => app(ApprovalService::class)->approveCurrentStep(
                app(ApprovalService::class)->latestActiveRequest($toFinalize, ApprovalRequest::WORKFLOW_CLAIM_STATUS_UPDATE),
                $approver,
            ),
        ] as $path => $attempt) {
            try {
                $attempt();
                $this->fail("Stale {$path} changed a finished claim.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('insurance_receivable_id', $e->errors(), $path);
            }
        }

        foreach ([$forCreate, $forSubmit, $forApprove, $forFinalize] as $receivable) {
            $this->assertNotSame($rejected->id, $receivable->refresh()->claim_status_id);
        }
    }

    public function test_finished_claim_hides_request_edit_and_submit_actions(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $receivable = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $request = $receivable->claimStatusChangeRequests()->create([
            'from_claim_status_id' => $receivable->claim_status_id,
            'to_claim_status_id' => ClaimStatus::query()->where('code', ClaimStatus::APPROVED_CODE)->value('id'),
            'decision_date' => today()->toDateString(),
            'requested_by' => $maker->id,
            'status' => ClaimStatusChangeRequest::STATUS_RETURNED,
        ]);
        $component = fn () => Livewire::actingAs($maker)->test(ClaimStatusChangeRequestsRelationManager::class, [
            'ownerRecord' => $receivable->refresh(),
            'pageClass' => ViewInsuranceReceivable::class,
        ]);

        $component()->assertTableActionVisible('submit', $request);

        $receivable->forceFill(['claim_lifecycle_status' => InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI])->saveQuietly();

        $component()->assertTableActionHidden('submit', $request);
    }

    public function test_finished_claim_hides_pending_request_approve_but_keeps_reject(): void
    {
        $this->seedDependencies();
        $maker = $this->userWithRole('insurance_maker', '000');
        $approver = $this->userWithRole('insurance_approver', '000');
        $receivable = InsuranceReceivable::factory()->create(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED]);
        $target = ClaimStatus::query()->where('code', ClaimStatus::REJECTED_CODE)->firstOrFail();
        app(SubmitClaimStatusChangeRequestAction::class)->handle($this->createDraftRequest($receivable, $target, $maker), $maker);

        $page = fn () => Livewire::actingAs($approver)->test(ViewInsuranceReceivable::class, ['record' => $receivable->id]);
        $page()->assertActionVisible('approveClaimStatusUpdate');

        $receivable->refresh()->forceFill(['claim_lifecycle_status' => InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI])->saveQuietly();

        $page()->assertActionHidden('approveClaimStatusUpdate')->assertActionVisible('rejectClaimStatusUpdate');
    }

    private function seedDependencies(): void
    {
        $this->seed([
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            ClaimDocumentSeeder::class,
            InsuranceCoverLetterSettingSeeder::class,
            RolePermissionSeeder::class,
        ]);
    }

    private function createDraftRequest(InsuranceReceivable $receivable, ClaimStatus $targetStatus, User $maker): ClaimStatusChangeRequest
    {
        $data = app(PrepareClaimStatusChangeRequestDataAction::class)->handle([
            'insurance_receivable_id' => $receivable->id,
            'to_claim_status_id' => $targetStatus->id,
            'reason' => 'Phase 4 test',
            'decision_date' => today()->toDateString(),
        ], $maker);

        return ClaimStatusChangeRequest::query()->create($data);
    }

    private function userWithRole(string $role, string $branchCode): User
    {
        $branchOffice = BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail();
        $user = User::factory()->create(['branch_office_id' => $branchOffice->id]);
        $user->assignRole($role);

        return $user;
    }
}
