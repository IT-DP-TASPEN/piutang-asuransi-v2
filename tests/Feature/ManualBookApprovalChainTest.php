<?php

namespace Tests\Feature;

use App\Actions\InsuranceReceivable\ApproveInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\AutoSubmitInsuranceReceivableForInitialApprovalAction;
use App\Actions\InsuranceReceivable\ConfirmCollectabilityChangeCompletedAction;
use App\Actions\InsuranceReceivable\ReturnInsuranceReceivableApprovalAction;
use App\Filament\Resources\ApprovalQueues\Pages\ListApprovalQueue;
use App\Filament\Resources\InsuranceReceivables\Pages\ViewInsuranceReceivable;
use App\Filament\Widgets\NeedsAttentionWidget;
use App\Jobs\RunKolekRpaJob;
use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Models\BranchOffice;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\WalksApprovalChain;
use Tests\TestCase;

class ManualBookApprovalChainTest extends TestCase
{
    use RefreshDatabase;
    use WalksApprovalChain;

    private const ROLES = [
        'branch_approver', 'business_maker', 'business_approver', 'insurance_maker', 'insurance_approver',
        'it_maker', 'it_approver', 'accounting_maker', 'accounting_approver',
    ];

    /** @var array<string, User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-30 10:20:30');
        config([
            'core_banking.base_url' => 'http://core.test',
            'core_banking.signature_secret' => 'secret-key',
            'services.contract_outstanding.base_url' => 'http://contract.test',
            'services.contract_outstanding.token' => 'test-token',
            'services.contract_outstanding.retry_times' => 0,
        ]);
        $this->seed([BranchOfficeSeeder::class, InsuranceCompanySeeder::class, ClaimStatusSeeder::class, RolePermissionSeeder::class]);
        Queue::fake();
        Http::fake([
            'http://core.test/inquiry/detail/loan' => Http::response($this->loanResponse()),
            'http://contract.test/api/v1/loans/*/contractual*' => Http::response($this->contractResponse()),
        ]);

        foreach (self::ROLES as $role) {
            $branch = BranchOffice::query()->where('branch_code', $role === 'branch_approver' ? '001' : '000')->firstOrFail();
            $this->users[$role] = User::factory()->create(['branch_office_id' => $branch->id]);
            $this->users[$role]->assignRole($role);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_full_chain_from_kc_submit_to_receivable_formed(): void
    {
        $receivable = $this->submitted();

        foreach (['branch_approver', 'business_maker', 'business_approver', 'insurance_maker', 'insurance_approver'] as $role) {
            $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED, $receivable->workflow_status);
            $receivable = $this->act($role, $receivable);
        }

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING, $receivable->workflow_status);
        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $this->users['it_maker']);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING, $receivable->workflow_status);
        $receivable = $this->act('it_approver', $receivable);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, $receivable->workflow_status);

        // Staf Keuangan only verifies: no TRS or Core money call is made on that step.
        $receivable = $this->act('accounting_maker', $receivable);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, $receivable->workflow_status);
        $this->assertNull($receivable->contract_outstanding_amount);
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'http://contract.test'));

        $receivable = $this->act('accounting_approver', $receivable);

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->workflow_status);
        $this->assertSame('9300.00', $receivable->receivable_amount);
        $this->assertSame(
            [ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH, ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION, ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION],
            $receivable->approvalRequests()->orderBy('id')->pluck('workflow_code')->all(),
        );
        $this->assertSame(0, $receivable->approvalRequests()->where('status', '!=', ApprovalRequest::STATUS_APPROVED)->count());
        $this->assertSame(9, ApprovalStep::query()->where('status', ApprovalStep::STATUS_APPROVED)->count());
    }

    public function test_it_and_accounting_steps_only_accept_their_own_role_in_order(): void
    {
        $receivable = $this->walkClaimChain($this->submitted());

        foreach (['it_approver', 'accounting_maker', 'accounting_approver'] as $role) {
            $this->assertBlocked(fn () => $this->act($role, $receivable));
        }
        $this->assertBlocked(fn () => app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable->refresh(), $this->users['it_approver']));

        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable->refresh(), $this->users['it_maker']);
        // The verifier cannot approve its own verification.
        $this->users['it_maker']->assignRole('it_approver');
        $this->assertBlocked(fn () => $this->act('it_maker', $receivable));
        $receivable = $this->act('it_approver', $receivable);

        foreach (['it_maker', 'it_approver', 'accounting_approver'] as $role) {
            $this->assertBlocked(fn () => $this->act($role, $receivable));
        }
        $receivable = $this->act('accounting_maker', $receivable);
        $this->assertBlocked(fn () => $this->act('accounting_maker', $receivable));
    }

    public function test_return_to_previous_step_reopens_the_earlier_step_and_keeps_the_request_submitted(): void
    {
        $receivable = $this->act('branch_approver', $this->submitted());
        $this->assertNoPreviousStepFor('business_maker', $receivable, expected: true);
        $receivable = $this->act('business_maker', $receivable);

        // Manajer Bisnis → Staf Bisnis.
        $receivable = $this->returnToPrevious('business_approver', $receivable);
        $request = $receivable->approvalRequests()->sole();
        $this->assertSame(ApprovalRequest::STATUS_SUBMITTED, $request->status);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED, $receivable->workflow_status);
        $reopened = $request->steps()->where('role_name', 'business_maker')->sole();
        $this->assertSame(ApprovalStep::STATUS_PENDING, $reopened->status);
        $this->assertNull($reopened->acted_by);
        $this->assertNull($reopened->acted_at);
        $this->assertSame(ApprovalStep::STATUS_PENDING, $request->steps()->where('role_name', 'business_approver')->value('status'));
        $log = $request->logs()->where('action', 'returned_to_previous_step')->sole();
        $this->assertSame('Cek ulang', $log->notes);
        $this->assertSame('business_maker', $log->metadata['to_role_name']);
        $this->assertSame($this->users['business_approver']->id, $log->actor_id);
        $this->assertBlocked(fn () => $this->act('business_approver', $receivable));

        // The same Staf Bisnis verifies again; then Staf Asuransi sends it back to Manajer Bisnis.
        $receivable = $this->act('business_maker', $receivable);
        $receivable = $this->act('business_approver', $receivable);
        $receivable = $this->returnToPrevious('insurance_maker', $receivable);
        $this->assertSame('business_approver', app(ApprovalService::class)->currentPendingStep($receivable->approvalRequests()->sole())->role_name);
        $receivable = $this->act('business_approver', $receivable);
        $receivable = $this->act('insurance_maker', $receivable);
        $receivable = $this->act('insurance_approver', $receivable);

        // IT: Asmen IT → Staf IT, who re-runs the fresh check.
        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $this->users['it_maker']);
        $receivable = $this->returnToPrevious('it_approver', $receivable);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING, $receivable->workflow_status);
        $this->assertNoPreviousStepFor('it_maker', $receivable);
        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $this->users['it_maker']);
        $receivable = $this->act('it_approver', $receivable);

        // Accounting: Manajer Keuangan → Staf Keuangan.
        $this->assertNoPreviousStepFor('accounting_maker', $receivable);
        $receivable = $this->act('accounting_maker', $receivable);
        $receivable = $this->returnToPrevious('accounting_approver', $receivable);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, $receivable->workflow_status);
        $this->assertSame('accounting_maker', app(ApprovalService::class)->currentPendingStep(
            app(ApprovalService::class)->latestActiveRequest($receivable),
        )->role_name);
        $this->assertSame(1, $receivable->stageLogs()->where('event', 'approval_returned_to_previous_step')
            ->where('approval_request_id', app(ApprovalService::class)->latestActiveRequest($receivable)->id)->count());

        $receivable = $this->act('accounting_maker', $receivable);
        $receivable = $this->act('accounting_approver', $receivable);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->workflow_status);
    }

    public function test_return_to_previous_needs_notes_and_is_not_available_on_the_first_step(): void
    {
        $receivable = $this->submitted();
        $this->assertNoPreviousStepFor('branch_approver', $receivable);

        $receivable = $this->act('branch_approver', $receivable);
        $this->assertBlocked(fn () => app(ReturnInsuranceReceivableApprovalAction::class)->returnToPreviousStep($receivable, $this->users['business_maker'], ' '));
        $this->assertBlocked(fn () => app(ReturnInsuranceReceivableApprovalAction::class)->returnToPreviousStep($receivable, $this->users['business_approver'], 'Not my step'));
    }

    public function test_return_to_kc_still_works_from_a_verifier_step(): void
    {
        $receivable = $this->act('branch_approver', $this->submitted());

        $returned = app(ReturnInsuranceReceivableApprovalAction::class)->handle($receivable, $this->users['business_maker'], 'Data kurang');

        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER, $returned->workflow_status);
        $this->assertSame(ApprovalRequest::STATUS_RETURNED, $returned->approvalRequests()->sole()->status);
    }

    public function test_queue_shows_each_role_only_its_own_it_and_accounting_steps(): void
    {
        $receivable = $this->walkClaimChain($this->submitted());
        $this->assertQueueOnlyFor('it_maker', $receivable);
        Livewire::actingAs($this->users['it_maker'])
            ->test(ListApprovalQueue::class)
            ->assertTableActionHasLabel('approve', 'Verifikasi', $this->activeRequest($receivable))
            ->assertTableActionHidden('returnToPreviousStep', $this->activeRequest($receivable))
            ->assertTableActionHidden('return', $this->activeRequest($receivable));

        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $this->users['it_maker']);
        $this->assertQueueOnlyFor('it_approver', $receivable);
        Livewire::actingAs($this->users['it_approver'])
            ->test(ListApprovalQueue::class)
            ->assertTableActionHasLabel('approve', 'Approve', $this->activeRequest($receivable))
            ->assertTableActionVisible('returnToPreviousStep', $this->activeRequest($receivable))
            ->callTableAction('returnToPreviousStep', $this->activeRequest($receivable), ['notes' => 'Kolek belum 5'])
            ->assertHasNoTableActionErrors();
        $this->assertQueueOnlyFor('it_maker', $receivable);

        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $this->users['it_maker']);
        $receivable = $this->act('it_approver', $receivable);
        $this->assertQueueOnlyFor('accounting_maker', $receivable);
        $receivable = $this->act('accounting_maker', $receivable);
        $this->assertQueueOnlyFor('accounting_approver', $receivable);
    }

    public function test_pre_phase_two_receivable_at_it_gets_its_it_request_backfilled_on_confirm(): void
    {
        $receivable = $this->submitted();
        $receivable->approvalRequests()->update(['status' => ApprovalRequest::STATUS_APPROVED]);
        $receivable->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING])->saveQuietly();

        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $this->users['it_maker']);

        $request = $receivable->approvalRequests()->where('workflow_code', ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION)->sole();
        $submitted = $request->logs()->where('action', 'submitted')->sole();
        $this->assertSame($this->users['it_maker']->id, $submitted->actor_id);
        $this->assertSame('backfilled for pre-Phase-2 receivable', $submitted->metadata['backfilled']);
        $this->assertSame('it_approver', app(ApprovalService::class)->currentPendingStep($request)->role_name);

        $receivable = $this->act('it_approver', $receivable);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, $receivable->workflow_status);
    }

    // Review round 1 — R1: the legacy backfill must be reachable from the receivable view.
    public function test_r1_legacy_receivable_at_it_offers_confirm_on_the_receivable_view(): void
    {
        $receivable = $this->legacyItReceivable();

        Livewire::actingAs($this->users['it_maker'])
            ->test(ViewInsuranceReceivable::class, ['record' => $receivable->id])
            ->assertActionVisible('confirmCollectabilityChange')
            ->callAction('confirmCollectabilityChange');

        $request = $receivable->approvalRequests()->where('workflow_code', ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION)->sole();
        $this->assertSame('it_approver', app(ApprovalService::class)->currentPendingStep($request)->role_name);
    }

    // Review round 1 — R2: once Staf IT verified, kolek RPA (and its retry) is no longer eligible.
    public function test_r2_kolek_rpa_and_its_retry_stop_once_it_verification_is_done(): void
    {
        $receivable = $this->walkClaimChain($this->submitted());
        app(InsuranceReceivableStageLogger::class)->log(receivable: $receivable, event: 'collectability_rpa_failed', description: 'Fincloud down');
        $this->assertTrue(RunKolekRpaJob::canRetry($receivable->refresh(), RunKolekRpaJob::OPERATION_COLLECTABILITY));

        $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $this->users['it_maker']);

        $this->assertFalse(RunKolekRpaJob::isApplicable($receivable, RunKolekRpaJob::OPERATION_COLLECTABILITY));
        $this->assertFalse(RunKolekRpaJob::canRetry($receivable, RunKolekRpaJob::OPERATION_COLLECTABILITY));
    }

    // Review round 1 — R2: the widget must not count an IT-verified receivable as waiting for IT confirmation.
    public function test_r2_needs_attention_stops_counting_it_verified_receivables_as_waiting_confirmation(): void
    {
        $receivable = $this->walkClaimChain($this->submitted());
        $this->actingAs($this->users['it_maker']);
        Livewire::test(NeedsAttentionWidget::class)->assertSee('pending collectability confirmation');

        app(ConfirmCollectabilityChangeCompletedAction::class)->handle($receivable, $this->users['it_maker']);

        Livewire::test(NeedsAttentionWidget::class)->assertDontSee('pending collectability confirmation');
    }

    // Review round 1 — R3: an unknown queue tab must not widen what a user without ViewAllPending sees.
    public function test_r3_unknown_queue_tab_behaves_like_my_pending(): void
    {
        $request = $this->activeRequest($this->submitted());
        $central = $this->users['business_approver'];
        $this->assertFalse($central->can('ViewAllPending:ApprovalRequest'));

        Livewire::actingAs($central)
            ->test(ListApprovalQueue::class)
            ->assertCanNotSeeTableRecords([$request])
            ->set('activeTab', 'not_a_tab')
            ->assertCanNotSeeTableRecords([$request]);
    }

    public function test_it_user_rename_migration_keeps_role_assignments_and_adds_new_roles(): void
    {
        Role::query()->whereIn('name', ['it_approver', 'insurance_maker'])->delete();
        Role::query()->where('name', 'it_maker')->update(['name' => 'it_user']);
        Role::findByName('business_maker')->revokePermissionTo(['ApproveApproval:InsuranceReceivable', 'ReturnApproval:InsuranceReceivable']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $itUser = $this->users['it_maker'];
        $this->assertTrue($itUser->fresh()->hasRole('it_user'));

        (require database_path('migrations/2026_12_08_200001_align_approval_roles_with_manual_book.php'))->up();

        $itUser = $itUser->fresh();
        $this->assertTrue($itUser->hasRole('it_maker'));
        $this->assertTrue($itUser->can('ConfirmCollectabilityChange:InsuranceReceivable'));
        $this->assertFalse(Role::query()->where('name', 'it_user')->exists());
        $this->assertTrue(Role::findByName('it_approver')->hasPermissionTo('ApproveApproval:InsuranceReceivable'));
        $this->assertTrue(Role::findByName('insurance_maker')->hasPermissionTo('View:InsuranceReceivable'));
        $this->assertTrue(Role::findByName('business_maker')->hasPermissionTo('ReturnApproval:InsuranceReceivable'));
        $this->assertFalse(Role::findByName('it_maker')->hasPermissionTo('ApproveApproval:InsuranceReceivable'));
    }

    private function submitted(): InsuranceReceivable
    {
        $maker = User::factory()->create(['branch_office_id' => BranchOffice::query()->where('branch_code', '001')->value('id')]);
        $maker->assignRole('branch_maker');
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => $maker->branch_office_id,
            'branch_code' => '001',
            'created_by' => $maker->id,
            'loan_account_number' => '3000010000000113',
            'saving_account_for_loan_repayment' => '001000OPER',
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED,
            'inquiry_completed_at' => now(),
            'loan_outstanding' => '10000.00',
            'date_of_death' => '2026-06-30',
        ]);

        return app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class)->handle($receivable, $maker);
    }

    private function legacyItReceivable(): InsuranceReceivable
    {
        $receivable = $this->submitted();
        $receivable->approvalRequests()->update(['status' => ApprovalRequest::STATUS_APPROVED]);
        $receivable->forceFill(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING])->saveQuietly();

        return $receivable->refresh();
    }

    private function act(string $role, InsuranceReceivable $receivable): InsuranceReceivable
    {
        return app(ApproveInsuranceReceivableApprovalAction::class)->handle($receivable->refresh(), $this->users[$role]);
    }

    private function returnToPrevious(string $role, InsuranceReceivable $receivable): InsuranceReceivable
    {
        return app(ReturnInsuranceReceivableApprovalAction::class)->returnToPreviousStep($receivable->refresh(), $this->users[$role], 'Cek ulang');
    }

    private function activeRequest(InsuranceReceivable $receivable): ApprovalRequest
    {
        return app(ApprovalService::class)->latestActiveRequest($receivable);
    }

    private function assertNoPreviousStepFor(string $role, InsuranceReceivable $receivable, bool $expected = false): void
    {
        $this->assertSame($expected, app(ApprovalService::class)->canReturnToPreviousStep($this->activeRequest($receivable), $this->users[$role]));

        if (! $expected) {
            $this->assertBlocked(fn () => $this->returnToPrevious($role, $receivable));
        }
    }

    private function assertQueueOnlyFor(string $role, InsuranceReceivable $receivable): void
    {
        foreach ($this->users as $userRole => $user) {
            $component = Livewire::actingAs($user)->test(ListApprovalQueue::class);
            $userRole === $role
                ? $component->assertCanSeeTableRecords([$this->activeRequest($receivable)])
                : $component->assertCanNotSeeTableRecords([$this->activeRequest($receivable)]);
        }
    }

    private function assertBlocked(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected the action to be blocked.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function loanResponse(): array
    {
        return [
            'responseCode' => '00',
            'description' => 'SUCCESS',
            'data' => [
                'accountNumber' => '3000010000000113',
                'altNumber' => 'ALT-1',
                'branchCode' => '001',
                'collectability' => '5',
                'productID' => '301',
                'productName' => 'Kredit Pegawai Aktif',
                'loanOutStanding' => '10000.00',
                'installmentAmount' => '1000.00',
                'nextDueDate' => '20260630',
                'saForLoanRepayment' => '001000OPER',
            ],
        ];
    }

    private function contractResponse(): string
    {
        return '{"requested_account":"3000010000000113","primary_account":"3000010000000113","as_of":"2026-06-30","contract_rate":12.50,"contractual_outstanding":9300,"position_source":"DWH","repayment_history":[]}';
    }
}
