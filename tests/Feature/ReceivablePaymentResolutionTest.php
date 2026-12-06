<?php

namespace Tests\Feature;

use App\Actions\ReceivablePayment\ExecuteReceivablePaymentRequestAction;
use App\Actions\ReceivablePayment\ResolveReceivablePaymentRequestAction;
use App\Actions\ReceivablePayment\SubmitReceivablePaymentRequestAction;
use App\Filament\Resources\InsuranceReceivables\Pages\ViewInsuranceReceivable;
use App\Filament\Resources\InsuranceReceivables\RelationManagers\ReceivablePaymentRequestsRelationManager;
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
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ReceivablePaymentResolutionTest extends TestCase
{
    use RefreshDatabase;

    private const CAPTURE = 'receivable-payment-resolutions/capture.png';

    /** @var list<string> */
    private array $coreReferences = [];

    private User $maker;

    private User $approver;

    private User $resolver;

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
        Storage::fake('local');
        Storage::disk('local')->put(self::CAPTURE, 'png');

        $this->maker = $this->userWithRoles(['accounting_maker']);
        $this->approver = $this->userWithRoles(['accounting_approver']);
        $this->resolver = $this->userWithRoles(['accounting_approver']);
    }

    public function test_resolving_as_posted_records_the_payment_without_another_core_call(): void
    {
        [$receivable, $request] = $this->requestAwaitingReconciliation();

        $resolved = app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request, $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, 'Seen in Core journal J-1', self::CAPTURE);

        $gl = $this->latestGl($request);
        $this->assertSame(ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED, $resolved->status);
        $this->assertSame('7766.00', (string) $receivable->refresh()->remaining_receivable_amount);
        $this->assertSame(GlToGlTransaction::STATUS_SUCCESS, $gl->status);
        $this->assertSame(GlToGlTransaction::RESOLUTION_STATUS_RESOLVED_MANUALLY, $gl->resolution_status);
        $this->assertSame(self::CAPTURE, $gl->resolution_payload['capture_path']);
        $this->assertSame($this->resolver->id, $gl->resolved_by);
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $resolved->approvalRequest->status);
        $this->assertCount(1, $this->coreReferences);
    }

    public function test_resolving_as_not_posted_allows_a_retry_with_a_new_reference(): void
    {
        [$receivable, $request] = $this->requestAwaitingReconciliation(retryResponse: Http::response(['responseCode' => '00']));

        $this->travel(ReceivablePaymentRequest::STALE_PROCESSING_MINUTES + 1)->minutes();
        $resolved = app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request, $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'Not found in Core', self::CAPTURE);

        $this->assertSame(ReceivablePaymentRequest::STATUS_GL_FAILED, $resolved->status);
        $this->assertTrue($this->latestGl($request)->canRetry());

        $retried = app(ExecuteReceivablePaymentRequestAction::class)->handle($resolved, $this->approver, 'retry');

        $this->assertSame(ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED, $retried->status);
        $this->assertSame('7766.00', (string) $receivable->refresh()->remaining_receivable_amount);
        $this->assertCount(2, $this->coreReferences);
        $this->assertNotSame($this->coreReferences[0], $this->coreReferences[1]);
    }

    public function test_not_posted_waits_for_core_to_settle_but_posted_does_not(): void
    {
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable, $this->maker);
        $this->fakeCore(fn () => Http::response(['responseCode' => '07', 'description' => 'Timeout / Transaction is being processed']));
        $request = app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve');
        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $request->status);

        $this->travel(ReceivablePaymentRequest::STALE_PROCESSING_MINUTES - 1)->minutes();
        $this->assertBlocked(fn () => app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request->refresh(), $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'Not in Core yet', self::CAPTURE));
        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $request->refresh()->status);
        $this->assertNotSame(GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, $this->latestGl($request)->resolution_outcome);

        $this->travel(2)->minutes();
        $resolved = app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request->refresh(), $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'Still not in Core', self::CAPTURE);
        $this->assertSame(ReceivablePaymentRequest::STATUS_GL_FAILED, $resolved->status);

        $other = $this->submit($this->formedReceivable(), $this->maker);
        $other = app(ExecuteReceivablePaymentRequestAction::class)->handle($other, $this->approver, 'approve');
        $posted = app(ResolveReceivablePaymentRequestAction::class)
            ->handle($other, $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, 'Posted in Core', self::CAPTURE);
        $this->assertSame(ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED, $posted->status);
    }

    public function test_only_an_eligible_accounting_approver_can_resolve(): void
    {
        [, $request] = $this->requestAwaitingReconciliation();
        $makerApprover = $this->userWithRoles(['accounting_maker', 'accounting_approver']);
        $ownRequest = $this->submit($this->formedReceivable(), $makerApprover);
        $ownRequest->forceFill(['status' => ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED])->save();

        $this->assertBlocked(fn () => app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request, $this->maker, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, 'x', self::CAPTURE));
        $this->assertBlocked(fn () => app(ResolveReceivablePaymentRequestAction::class)
            ->handle($ownRequest, $makerApprover, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'x', self::CAPTURE));
        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $request->refresh()->status);
    }

    public function test_capture_notes_and_outcome_are_required(): void
    {
        [, $request] = $this->requestAwaitingReconciliation();

        $this->assertBlocked(fn () => app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request, $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, 'notes', ' '));
        $this->assertBlocked(fn () => app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request, $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, ' ', self::CAPTURE));
        $this->assertBlocked(fn () => app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request, $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_STILL_UNKNOWN, 'notes', self::CAPTURE));
        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $request->refresh()->status);
    }

    public function test_a_gl_already_confirmed_posted_cannot_be_resolved_as_not_posted(): void
    {
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable, $this->maker);
        $this->fakeCore(function () use ($receivable) {
            $receivable->fresh()->delete();

            return Http::response(['responseCode' => '00']);
        });
        $this->assertBlocked(fn () => app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'approve'));
        $receivable->restore();

        $this->assertBlocked(fn () => app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request->refresh(), $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED, 'notes', self::CAPTURE));

        $resolved = app(ResolveReceivablePaymentRequestAction::class)
            ->handle($request->refresh(), $this->resolver, GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, 'Recorded after restore', self::CAPTURE);
        $this->assertSame(ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED, $resolved->status);
        $this->assertCount(1, $this->coreReferences);
    }

    public function test_resolve_action_in_the_payment_requests_tab_stores_the_capture(): void
    {
        [$receivable, $request] = $this->requestAwaitingReconciliation();

        Livewire::actingAs($this->resolver)
            ->test(ReceivablePaymentRequestsRelationManager::class, ['ownerRecord' => $receivable, 'pageClass' => ViewInsuranceReceivable::class])
            ->assertActionVisible(TestAction::make('resolve')->table($request))
            ->callAction(TestAction::make('resolve')->table($request), [
                'outcome' => GlToGlTransaction::RESOLUTION_OUTCOME_POSTED,
                'capture_path' => UploadedFile::fake()->image('core.png'),
                'notes' => 'Seen in Core',
            ])
            ->assertHasNoFormErrors();

        $path = $this->latestGl($request)->resolution_payload['capture_path'] ?? null;
        $this->assertSame(ReceivablePaymentRequest::STATUS_PAYMENT_RECORDED, $request->refresh()->status);
        $this->assertNotNull($path);
        Storage::disk('local')->assertExists($path);

        Livewire::actingAs($this->maker)
            ->test(ReceivablePaymentRequestsRelationManager::class, ['ownerRecord' => $receivable, 'pageClass' => ViewInsuranceReceivable::class])
            ->assertActionHidden(TestAction::make('resolve')->table($request));
    }

    /**
     * @return array{InsuranceReceivable, ReceivablePaymentRequest}
     */
    private function requestAwaitingReconciliation(mixed $retryResponse = null): array
    {
        $receivable = $this->formedReceivable();
        $request = $this->submit($receivable, $this->maker);
        $responses = [Http::response('', 504), $retryResponse ?? Http::response(['responseCode' => '00'])];
        $call = 0;
        $this->fakeCore(function () use (&$call, $responses) {
            return $responses[min($call++, count($responses) - 1)];
        });

        $request = app(ExecuteReceivablePaymentRequestAction::class)->handle($request, $this->approver, 'first');
        $this->assertSame(ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, $request->status);

        return [$receivable, $request];
    }

    private function fakeCore(callable $respond): void
    {
        Http::fake(['http://core.test/*' => function (Request $request) use ($respond) {
            $this->coreReferences[] = $request->data()['referenceNumber'];

            return $respond($request);
        }]);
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

    private function latestGl(ReceivablePaymentRequest $request): GlToGlTransaction
    {
        return GlToGlTransaction::query()->where('receivable_payment_request_id', $request->id)->latest('id')->firstOrFail();
    }

    private function assertBlocked(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected a validation error.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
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
