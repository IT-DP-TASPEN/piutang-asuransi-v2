<?php

namespace Tests\Feature;

use App\Actions\ReceivablePayment\ExecuteReceivablePaymentRequestAction;
use App\Actions\ReceivablePayment\RejectReceivablePaymentRequestAction;
use App\Actions\ReceivablePayment\ResolveReceivablePaymentRequestAction;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Codex review of Phase 1 (2026-12-06): these assert the safe behaviour and are expected to fail until fixed.
 */
class ReceivablePaymentPhaseOneReviewRiskTest extends TestCase
{
    use RefreshDatabase;

    private const GL_URL = 'http://core.test/trx/transfer/gl-to-gl';

    private const CAPTURE = 'receivable-payment-resolutions/core.png';

    /** @var list<string> */
    private array $glReferences = [];

    private User $maker;

    private User $approver;

    private User $otherApprover;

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
        Storage::fake('local');
        Storage::disk('local')->put(self::CAPTURE, 'png');
        $this->seed([BranchOfficeSeeder::class, InsuranceCompanySeeder::class, ClaimStatusSeeder::class, ClaimDocumentSeeder::class, RolePermissionSeeder::class]);

        $this->maker = $this->userWithRoles(['accounting_maker']);
        $this->approver = $this->userWithRoles(['accounting_approver']);
        $this->otherApprover = $this->userWithRoles(['accounting_approver']);
    }

    // R1a: a reject started from a page loaded before execution must not land while Core is posting.
    public function test_stale_reject_cannot_land_while_core_is_processing(): void
    {
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable);
        $stale = $request->fresh();
        $this->fakeGl(function () use ($stale) {
            $this->swallow(fn () => app(RejectReceivablePaymentRequestAction::class)->handle($stale, $this->otherApprover, 'stale reject'));

            return Http::response(['responseCode' => '00']);
        });

        $this->swallow(fn () => app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve'));

        $this->assertSame(ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED, $request->refresh()->status, 'Core posted but the request ended '.$request->status.'.');
        $this->assertSame('7766.00', (string) $receivable->refresh()->remaining_receivable_amount);
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $request->approvalRequest->status);
    }

    // R1b: a reject that commits after execution's precheck must stop the GL from being sent.
    public function test_reject_between_precheck_and_dispatch_blocks_the_gl(): void
    {
        $receivable = $this->formedReceivable(['saving_account_for_loan_repayment' => '1000010000000691']);
        $request = null;
        Http::fake([
            'http://core.test/saving/account/balanceByAccNoOrAltNo*' => function () use (&$request) {
                if ($request instanceof ReceivablePaymentRequest) {
                    $this->swallow(fn () => app(RejectReceivablePaymentRequestAction::class)->handle($request->fresh(), $this->otherApprover, 'reject before dispatch'));
                }

                return Http::response(['responseCode' => '00', 'description' => 'SUCCESS', 'data' => [
                    'accountNumber' => '1000010000000691', 'customerName' => 'Jane Customer', 'productName' => 'Saving Product',
                    'documentStatus' => 'Active', 'availableBalance' => '7500.00', 'ledgerBalance' => '8000.00',
                ]]);
            },
            self::GL_URL => function (Request $http) {
                $this->glReferences[] = $http->data()['referenceNumber'];

                return Http::response(['responseCode' => '00']);
            },
        ]);
        $request = app(SubmitReceivablePaymentRequestAction::class)->handle($receivable, [
            'amount' => '1234.00',
            'payment_source' => ReceivablePaymentRequest::PAYMENT_SOURCE_DEBTOR_SAVING,
        ], $this->maker);

        $this->swallow(fn () => app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve'));

        $request->refresh();
        $rejectWon = $request->status === ReceivablePaymentRequest::STATUS_REJECTED
            && $this->glReferences === [];
        $executionWon = $request->status === ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED
            && count($this->glReferences) === 1
            && $request->approvalRequest->status === ApprovalRequest::STATUS_APPROVED;
        $this->assertTrue($rejectWon || $executionWon, "Inconsistent: request {$request->status}, GL sent ".count($this->glReferences).'x.');
    }

    // R2: a request still in flight must not be resolvable just because the cache lease is gone.
    public function test_resolution_while_the_original_call_is_in_flight_cannot_cause_a_second_posting(): void
    {
        $request = $this->submit($this->formedReceivable());
        $first = true;
        $this->fakeGl(function () use ($request, &$first) {
            if ($first) {
                $first = false;
                Cache::lock("receivable-payment-request:{$request->id}:approve")->forceRelease();
                $this->swallow(fn () => app(ResolveReceivablePaymentRequestAction::class)->handle($request->fresh(), $this->otherApprover, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'not in Core yet', self::CAPTURE));
                $this->swallow(fn () => app(ExecuteReceivablePaymentRequestAction::class)->handle($request->fresh(), $this->otherApprover, 'retry'));
            }

            return Http::response(['responseCode' => '00']);
        });

        $this->swallow(fn () => app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve'));

        $this->assertCount(1, $this->glReferences, 'A second GL-to-GL was posted while the first was still in flight.');
    }

    // R3: Core answers HTTP 200; codes that do not prove a refusal, a blank code, and a coded 5xx must not be retried.
    public function test_ambiguous_core_answers_require_reconciliation_instead_of_retry(): void
    {
        $cases = [[200, '07'], [200, '87'], [200, ''], [200, '  '], [502, '78']];
        $current = 0;
        $this->fakeGl(function () use (&$current, $cases) {
            [$status, $code] = $cases[$current];

            return Http::response(['responseCode' => $code, 'description' => 'ambiguous'], $status);
        });

        foreach ($cases as $index => [$status, $code]) {
            $current = $index;
            $request = $this->submit($this->formedReceivable());

            $result = app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve');

            $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $result->status, "HTTP {$status} / code '{$code}' was treated as a definite failure.");
        }

        $this->assertCount(count($cases), $this->glReferences);
    }

    // R3b: a definite refusal stays retryable (guards against the classifier over-reaching).
    public function test_definite_core_refusal_stays_retryable(): void
    {
        $request = $this->submit($this->formedReceivable());
        $this->fakeGl(fn () => Http::response(['responseCode' => '14', 'description' => 'Insufficient Balance']));

        $result = app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve');

        $this->assertSame(ReceivablePaymentRequest::STATUS_GL_FAILED, $result->status);
    }

    // R4: a Core confirmation from the resolver must be kept even if recording the payment fails.
    public function test_posted_resolution_is_kept_when_recording_fails(): void
    {
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable);
        $this->fakeGl(fn () => Http::response('', 504));
        $request = app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve');
        $receivable->forceFill(['remaining_receivable_amount' => '0.00'])->saveQuietly();

        $this->swallow(fn () => app(ResolveReceivablePaymentRequestAction::class)->handle($request, $this->otherApprover, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, 'Seen in Core', self::CAPTURE));

        $gl = $this->latestGl($request);
        $this->assertSame(GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, $gl->resolution_outcome, 'The resolver confirmation and evidence were rolled back.');
        $this->assertSame(GlToGlTransaction::STATUS_SUCCESS, $gl->status);
    }

    // R5: after Core confirms a mismatched attempt never posted, the request must have an exit.
    public function test_payload_mismatch_has_an_exit_after_not_posted(): void
    {
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable);
        $this->fakeGl(fn () => Http::response(['responseCode' => '51', 'description' => 'REJECTED']));
        $request = app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve');
        $this->assertSame(ReceivablePaymentRequest::STATUS_GL_FAILED, $request->status);

        $receivable->forceFill(['customer_name' => 'Renamed Customer'])->saveQuietly();
        $this->swallow(fn () => app(ExecuteReceivablePaymentRequestAction::class)->handle($request->refresh(), $this->approver, 'retry'));
        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $request->refresh()->status);

        $this->travel(ReceivablePaymentRequest::STALE_PROCESSING_MINUTES + 1)->minutes();
        app(ResolveReceivablePaymentRequestAction::class)->handle($request, $this->otherApprover, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'Not in Core', self::CAPTURE);
        $retryError = $this->swallow(fn () => app(ExecuteReceivablePaymentRequestAction::class)->handle($request->refresh(), $this->approver, 'retry'));
        $rejectError = $request->refresh()->status === ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED
            ? null
            : $this->swallow(fn () => app(RejectReceivablePaymentRequestAction::class)->handle($request->refresh(), $this->approver, 'close'));

        $this->assertContains(
            $request->refresh()->status,
            [ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED, ReceivablePaymentRequest::STATUS_REJECTED],
            "No exit after NOT_POSTED: status {$request->status}; retry: ".($retryError ?? 'ok').'; reject: '.($rejectError ?? 'n/a'),
        );
    }

    // R7: the action itself must require a capture that was actually stored.
    public function test_resolution_requires_a_stored_capture(): void
    {
        $request = $this->submit($this->formedReceivable());
        $this->fakeGl(fn () => Http::response('', 504));
        $request = app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve');

        foreach (['receivable-payment-resolutions/never-uploaded.png', 'insurance-receivable-documents/other.pdf', 'receivable-payment-resolutions/../'.self::CAPTURE] as $path) {
            $error = $this->swallow(fn () => app(ResolveReceivablePaymentRequestAction::class)->handle($request->refresh(), $this->otherApprover, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'notes', $path));
            $this->assertNotNull($error, "Resolution accepted capture path {$path}.");
        }

        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $request->refresh()->status);
    }

    // R2b: a processing request with no Core answer for the stale window can be resolved.
    public function test_stale_processing_request_can_be_resolved(): void
    {
        $request = $this->submit($this->formedReceivable());
        $this->fakeGl(fn () => Http::response('', 504));
        $request = app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve');
        // Simulate a worker that died after claiming the dispatch and before storing Core's answer.
        $this->latestGl($request)->forceFill(['status' => GlToGlTransaction::STATUS_PENDING, 'resolution_status' => null, 'resolution_outcome' => null])->save();
        $request->forceFill(['status' => ReceivablePaymentRequest::STATUS_PROCESSING])->save();

        $fresh = $this->swallow(fn () => app(ResolveReceivablePaymentRequestAction::class)->handle($request->refresh(), $this->otherApprover, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'too early', self::CAPTURE));
        $this->assertNotNull($fresh);

        $this->travel(ReceivablePaymentRequest::STALE_PROCESSING_MINUTES + 1)->minutes();
        $resolved = app(ResolveReceivablePaymentRequestAction::class)->handle($request->refresh(), $this->otherApprover, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'not in Core', self::CAPTURE);

        $this->assertSame(ReceivablePaymentRequest::STATUS_GL_FAILED, $resolved->status);
    }

    private function fakeGl(callable $respond): void
    {
        Http::fake([self::GL_URL => function (Request $http) use ($respond) {
            $this->glReferences[] = $http->data()['referenceNumber'];

            return $respond($http);
        }]);
    }

    private function submit(InsuranceReceivable $receivable): ReceivablePaymentRequest
    {
        return app(SubmitReceivablePaymentRequestAction::class)->handle($receivable, [
            'amount' => '1234.00',
            'payment_source' => ReceivablePaymentRequest::PAYMENT_SOURCE_CURRENT_ACCOUNT_MANDIRI_02,
        ], $this->maker);
    }

    private function formedReceivable(array $attributes = []): InsuranceReceivable
    {
        return InsuranceReceivable::factory()->create([
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_PENDING,
            'receivable_formation_date' => '2026-01-01',
            'receivable_amount' => '9000.00',
            'remaining_receivable_amount' => '9000.00',
            ...$attributes,
        ]);
    }

    private function latestGl(ReceivablePaymentRequest $request): GlToGlTransaction
    {
        return GlToGlTransaction::query()->where('receivable_payment_request_id', $request->id)->latest('id')->firstOrFail();
    }

    private function swallow(callable $callback): ?string
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first();
        }

        return null;
    }

    /**
     * @param  list<string>  $roles
     */
    private function userWithRoles(array $roles): User
    {
        $user = User::factory()->create(['branch_office_id' => BranchOffice::query()->where('branch_code', '000')->firstOrFail()->id]);
        $user->assignRole($roles);

        return $user;
    }
}
