<?php

namespace Tests\Feature;

use App\Actions\ReceivablePayment\ExecuteReceivablePaymentRequestAction;
use App\Actions\ReceivablePayment\RejectReceivablePaymentRequestAction;
use App\Actions\ReceivablePayment\SubmitReceivablePaymentRequestAction;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\ReceivablePaymentRequest;
use App\Models\User;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimDocumentSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Audit 2026-12-06 findings A1/A2: these assert the safe behaviour and are expected to fail until fixed.
 */
class ReceivablePaymentReconciliationRiskTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $coreReferences = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'core_banking.base_url' => 'http://core.test',
            'core_banking.signature_secret' => 'k',
            'core_banking.mandiri_02_payment_enabled' => true,
        ]);
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed([BranchOfficeSeeder::class, InsuranceCompanySeeder::class, ClaimStatusSeeder::class, ClaimDocumentSeeder::class, RolePermissionSeeder::class]);
    }

    // A1: an unknown GL outcome must not let a second request post the same payment again.
    public function test_unknown_gl_outcome_blocks_a_second_payment_for_the_same_receivable(): void
    {
        $this->fakeCore([Http::response('', 504), Http::response(['responseCode' => '00'])]);
        $maker = $this->userWithRoles(['accounting_maker']);
        $approver = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->formedReceivable();

        $first = app(ExecuteReceivablePaymentRequestAction::class)
            ->handle($this->submit($receivable, $maker), $approver, 'first');
        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $first->status);

        try {
            $second = $this->submit($receivable->refresh(), $maker);
            app(ExecuteReceivablePaymentRequestAction::class)->handle($second, $approver, 'second');
        } catch (ValidationException) {
        }

        $this->assertCount(1, $this->coreReferences, 'A second GL-to-GL was sent while the first outcome is still unknown.');
    }

    // A2: maker-checker must be enforced before Core is called, not after the money has moved.
    public function test_maker_with_approver_role_cannot_post_own_payment_to_core(): void
    {
        $this->fakeCore([Http::response(['responseCode' => '00'])]);
        $makerApprover = $this->userWithRoles(['accounting_maker', 'accounting_approver']);
        $request = $this->submit($this->formedReceivable(), $makerApprover);

        $error = null;

        try {
            app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $makerApprover, 'own');
        } catch (ValidationException $exception) {
            $error = collect($exception->errors())->flatten()->first();
        }

        $this->assertCount(0, $this->coreReferences, 'Core GL-to-GL was posted before maker-checker rejected the approver. Error after posting: '.($error ?? 'none'));
    }

    // A2 follow-on: when recording fails after Core accepted the GL, the posting must stay on record and the request must not be rejectable.
    public function test_payment_posted_in_core_cannot_be_rejected_afterwards(): void
    {
        $maker = $this->userWithRoles(['accounting_maker']);
        $approver = $this->userWithRoles(['accounting_approver']);
        $otherApprover = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable, $maker);

        Http::fake(['http://core.test/*' => function (Request $http) use ($receivable) {
            $this->coreReferences[] = $http->data()['referenceNumber'];
            $receivable->fresh()->delete();

            return Http::response(['responseCode' => '00']);
        }]);

        try {
            app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $approver, 'approve');
        } catch (ValidationException) {
        }

        try {
            app(RejectReceivablePaymentRequestAction::class)->handle($request->refresh(), $otherApprover, 'reject');
        } catch (ValidationException) {
        }

        $gl = GlToGlTransaction::query()->where('receivable_payment_request_id', $request->id)->latest('id')->first();
        $this->assertCount(1, $this->coreReferences);
        $this->assertSame(GlToGlTransaction::STATUS_SUCCESS, $gl?->status, 'Core posted the GL but the local GL is '.($gl?->status ?? 'missing').'.');
        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $request->refresh()->status);
    }

    // A4: a reject that lands while Core is posting must not leave a posted GL with a rejected request.
    public function test_reject_during_core_call_does_not_orphan_a_posted_payment(): void
    {
        $maker = $this->userWithRoles(['accounting_maker']);
        $approver = $this->userWithRoles(['accounting_approver']);
        $otherApprover = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable, $maker);
        $rejectError = null;

        Http::fake(['http://core.test/*' => function (Request $http) use ($request, $otherApprover, &$rejectError) {
            $this->coreReferences[] = $http->data()['referenceNumber'];

            try {
                app(RejectReceivablePaymentRequestAction::class)->handle($request->fresh(), $otherApprover, 'parallel reject');
            } catch (ValidationException $exception) {
                $rejectError = collect($exception->errors())->flatten()->first();
            }

            return Http::response(['responseCode' => '00']);
        }]);

        try {
            app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $approver, 'approve');
        } catch (ValidationException) {
        }

        $this->assertCount(1, $this->coreReferences);
        $gl = GlToGlTransaction::query()->where('receivable_payment_request_id', $request->id)->latest('id')->first();
        $this->assertSame('7766.00', (string) $receivable->refresh()->remaining_receivable_amount);
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $request->refresh()->approvalRequest->status);
        $this->assertSame(
            ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED,
            $request->refresh()->status,
            'Core posted (00) but the request ended rejected; local GL status: '.($gl?->status ?? 'none').', remaining: '.$receivable->refresh()->remaining_receivable_amount.', reject error: '.($rejectError ?? 'none'),
        );
    }

    // C5: a reject racing a Core failure must leave request and approval consistent, never a GL_FAILED request on a rejected approval.
    public function test_late_core_failure_does_not_overwrite_a_rejection(): void
    {
        $maker = $this->userWithRoles(['accounting_maker']);
        $approver = $this->userWithRoles(['accounting_approver']);
        $otherApprover = $this->userWithRoles(['accounting_approver']);
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable, $maker);

        Http::fake(['http://core.test/*' => function (Request $http) use ($request, $otherApprover) {
            $this->coreReferences[] = $http->data()['referenceNumber'];

            try {
                app(RejectReceivablePaymentRequestAction::class)->handle($request->fresh(), $otherApprover, 'parallel reject');
            } catch (ValidationException) {
            }

            return Http::response(['responseCode' => '51', 'description' => 'REJECTED']);
        }]);

        try {
            app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $approver, 'approve');
        } catch (ValidationException) {
        }

        $request->refresh();
        $approvalStatus = $request->approvalRequest->status;
        $this->assertTrue(
            ($request->status === ReceivablePaymentRequest::STATUS_REJECTED && $approvalStatus === ApprovalRequest::STATUS_REJECTED)
                || ($request->status === ReceivablePaymentRequest::STATUS_GL_FAILED && $approvalStatus === ApprovalRequest::STATUS_SUBMITTED),
            "Inconsistent: request {$request->status}, approval {$approvalStatus}.",
        );
    }

    private function submit(InsuranceReceivable $receivable, User $maker): ReceivablePaymentRequest
    {
        return app(SubmitReceivablePaymentRequestAction::class)->handle($receivable, [
            'amount' => '1234.00',
            'payment_source' => ReceivablePaymentRequest::PAYMENT_SOURCE_CURRENT_ACCOUNT_MANDIRI_02,
        ], $maker);
    }

    private function formedReceivable(): InsuranceReceivable
    {
        return InsuranceReceivable::factory()->create([
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_PENDING,
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '9000.00',
            'remaining_receivable_amount' => '9000.00',
        ]);
    }

    private function fakeCore(array $responses): void
    {
        $call = 0;
        Http::fake(['http://core.test/*' => function (Request $request) use (&$call, $responses) {
            $this->coreReferences[] = $request->data()['referenceNumber'];

            return $responses[min($call++, count($responses) - 1)];
        }]);
    }

    /**
     * @param  list<string>  $roles
     */
    private function userWithRoles(array $roles): User
    {
        $user = User::factory()->create([
            'branch_office_id' => BranchOffice::query()->where('branch_code', '000')->firstOrFail()->id,
        ]);
        $user->assignRole($roles);

        return $user;
    }
}
