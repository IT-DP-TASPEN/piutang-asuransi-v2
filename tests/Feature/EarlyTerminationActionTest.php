<?php

namespace Tests\Feature;

use App\Actions\InsuranceReceivable\ExecuteEarlyTerminationAction;
use App\Actions\InsuranceReceivable\ResolveEarlyTerminationNotPostedAction;
use App\Models\ApiIntegrationLog;
use App\Models\BranchOffice;
use App\Models\CoreTransactionReference;
use App\Models\EarlyTerminationTransaction;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EarlyTerminationActionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_early_termination_payload_signing_storage_and_retry_uses_new_reference(): void
    {
        config([
            'core_banking.base_url' => 'http://core.test',
            'core_banking.signature_secret' => 'secret-key',
        ]);
        Carbon::setTestNow('2026-05-31 10:20:30');
        $this->seedDependencies();
        $user = $this->userWithRole('accounting_approver', '000');
        $receivable = InsuranceReceivable::factory()->create([
            'branch_code' => '001',
            'branch_office_id' => BranchOffice::query()->where('branch_code', '001')->firstOrFail()->id,
            'loan_account_number' => '3010010000000068',
            'alt_number' => 'ALT-1',
            'loan_outstanding' => '230929055.00',
            'receivable_amount' => '230929055.00',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
        ]);
        $expectedFirstRawBody = '{"trxReference":"ETERM1001","accountNumber":"3010010000000068","altNumber":"ALT-1","principalPaid":230929055,"interestPaid":0,"penaltyPaid":0,"principalWaive":0,"interestWaive":0,"description":"Pelunasan Debitur MD","branchCode":"001"}';
        $expectedSecondRawBody = '{"trxReference":"ETERM1002","accountNumber":"3010010000000068","altNumber":"ALT-1","principalPaid":230929055,"interestPaid":0,"penaltyPaid":0,"principalWaive":0,"interestWaive":0,"description":"Pelunasan Debitur MD","branchCode":"001"}';

        Http::fake([
            'http://core.test/loan/earlytermination/' => Http::sequence()
                ->push([
                    'responseCode' => '99',
                    'description' => 'Temporary failure',
                    'data' => [],
                ])
                ->push([
                    'responseCode' => '00',
                    'description' => 'Success',
                    'data' => [
                        'transactionId' => 'TRX-1',
                        'journalId' => 'JRN-1',
                        'trxReference' => 'CORE-REF-1',
                        'alternateNumber' => 'ALT-1',
                        'status' => 'SUCCESS',
                    ],
                ]),
        ]);

        $first = app(ExecuteEarlyTerminationAction::class)->handle($receivable, $user);
        $this->assertSame(EarlyTerminationTransaction::STATUS_FAILED, $first->status);
        $this->assertSame('ETERM1001', $first->trx_reference);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $receivable->refresh()->workflow_status);

        $second = app(ExecuteEarlyTerminationAction::class)->handle($receivable->refresh(), $user);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('ETERM1002', $second->trx_reference);
        $this->assertSame(EarlyTerminationTransaction::STATUS_FAILED, $first->refresh()->status);
        $this->assertSame(EarlyTerminationTransaction::STATUS_SUCCESS, $second->status);
        $this->assertSame('TRX-1', $second->transaction_id);
        $this->assertSame('JRN-1', $second->journal_id);
        $this->assertSame('CORE-REF-1', $second->core_trx_reference);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_EXECUTED, $receivable->refresh()->workflow_status);
        $this->assertSame([
            'trxReference' => 'ETERM1002',
            'accountNumber' => '3010010000000068',
            'altNumber' => 'ALT-1',
            'principalPaid' => 230929055,
            'interestPaid' => 0,
            'penaltyPaid' => 0,
            'principalWaive' => 0,
            'interestWaive' => 0,
            'description' => 'Pelunasan Debitur MD',
            'branchCode' => '001',
        ], $second->request_payload);

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) use ($expectedFirstRawBody): bool {
            return $request->url() === 'http://core.test/loan/earlytermination/'
                && $request->body() === $expectedFirstRawBody
                && $request->header('Signature')[0] === hash_hmac('sha256', $expectedFirstRawBody, 'secret-key');
        });
        Http::assertSent(function (Request $request) use ($expectedSecondRawBody): bool {
            return $request->url() === 'http://core.test/loan/earlytermination/'
                && $request->body() === $expectedSecondRawBody
                && $request->header('Signature')[0] === hash_hmac('sha256', $expectedSecondRawBody, 'secret-key');
        });

        $this->assertSame(2, ApiIntegrationLog::query()->count());
        $expectedBodies = [
            json_decode($expectedFirstRawBody, true, flags: JSON_THROW_ON_ERROR),
            json_decode($expectedSecondRawBody, true, flags: JSON_THROW_ON_ERROR),
        ];
        ApiIntegrationLog::query()->orderBy('id')->get()->each(function (ApiIntegrationLog $log, int $index) use ($expectedBodies): void {
            $this->assertSame('/loan/earlytermination/', $log->endpoint);
            $this->assertSame($expectedBodies[$index], $log->request_body);
            $this->assertSame('[masked]', $log->request_headers['Signature']);
        });
        $this->assertSame(['ETERM1001', 'ETERM1002'], CoreTransactionReference::query()->orderBy('id')->pluck('reference')->all());

        $logs = ApiIntegrationLog::query()->orderBy('id')->get();
        $this->assertSame('99', $logs[0]->response_body['responseCode']);
        $this->assertSame('00', $logs[1]->response_body['responseCode']);

    }

    public function test_ambiguous_core_code_requires_reconciliation_instead_of_retry(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        $this->seedDependencies();
        $user = $this->userWithRole('accounting_approver', '000');
        $receivable = InsuranceReceivable::factory()->create([
            'branch_code' => '001',
            'branch_office_id' => BranchOffice::query()->where('branch_code', '001')->firstOrFail()->id,
            'loan_account_number' => '3010010000000068',
            'loan_outstanding' => '1000.00',
            'receivable_amount' => '1000.00',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
        ]);
        Http::fake(['http://core.test/loan/earlytermination/' => Http::response(['responseCode' => '07', 'description' => 'Timeout / Transaction is being processed'])]);

        $first = app(ExecuteEarlyTerminationAction::class)->handle($receivable, $user);

        $this->assertSame(EarlyTerminationTransaction::STATUS_UNKNOWN_TIMEOUT, $first->status);
        $this->expectException(ValidationException::class);

        try {
            app(ExecuteEarlyTerminationAction::class)->handle($receivable->refresh(), $user);
        } finally {
            Http::assertSentCount(1);
        }
    }

    // Codex re-review #5: an ambiguous ET that Core never posted can be resolved as not posted (capture, after D11), then retried.
    public function test_ambiguous_early_termination_resolved_not_posted_can_be_retried(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        Carbon::setTestNow('2026-05-31 10:20:30');
        $this->seedDependencies();
        Storage::fake(InsuranceReceivable::DOCUMENT_DISK);
        Storage::disk(InsuranceReceivable::DOCUMENT_DISK)->put('early-termination-resolutions/capture.png', 'core capture');
        $user = $this->userWithRole('accounting_approver', '000');
        $receivable = $this->formedReceivable();
        Http::fake(['http://core.test/loan/earlytermination/' => Http::sequence()
            ->push(['responseCode' => '07', 'description' => 'Timeout / Transaction is being processed'])
            ->push(['responseCode' => '00', 'description' => 'Success', 'data' => ['journalId' => 'J-ET']])]);
        app(ExecuteEarlyTerminationAction::class)->handle($receivable, $user);
        $receivable->forceFill(['system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_FAILED])->save();
        $resolve = fn () => app(ResolveEarlyTerminationNotPostedAction::class)->handle($receivable->refresh(), $user, 'Not in Core.', 'early-termination-resolutions/capture.png');

        try {
            $resolve();
            $this->fail('Not posted must wait until Core has settled.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('may still post', $exception->errors()['outcome'][0]);
        }

        Carbon::setTestNow(now()->addMinutes(16));
        $resolve();
        $second = app(ExecuteEarlyTerminationAction::class)->handle($receivable->refresh(), $user);

        $this->assertSame(EarlyTerminationTransaction::STATUS_SUCCESS, $second->status);
        Http::assertSentCount(2);
    }

    // Codex review R3: an ET resolved not posted is retryable even when the principal changed meanwhile.
    public function test_not_posted_early_termination_retries_after_principal_changed(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        Carbon::setTestNow('2026-05-31 10:20:30');
        $this->seedDependencies();
        Storage::fake(InsuranceReceivable::DOCUMENT_DISK);
        Storage::disk(InsuranceReceivable::DOCUMENT_DISK)->put('early-termination-resolutions/capture.png', 'core capture');
        $user = $this->userWithRole('accounting_approver', '000');
        $receivable = $this->formedReceivable();
        Http::fake(['http://core.test/loan/earlytermination/' => Http::sequence()
            ->push(['responseCode' => '07', 'description' => 'Timeout / Transaction is being processed'])
            ->push(['responseCode' => '00', 'description' => 'Success', 'data' => ['journalId' => 'J-ET']])]);
        app(ExecuteEarlyTerminationAction::class)->handle($receivable, $user);
        $receivable->forceFill(['system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_FAILED])->save();
        Carbon::setTestNow(now()->addMinutes(16));
        app(ResolveEarlyTerminationNotPostedAction::class)->handle($receivable->refresh(), $user, 'Not in Core.', 'early-termination-resolutions/capture.png');
        $receivable->forceFill(['loan_outstanding' => '1100.00'])->save();

        try {
            app(ExecuteEarlyTerminationAction::class)->handle($receivable->refresh(), $user);
        } catch (ValidationException) {
        }

        Http::assertSentCount(2);
    }

    // #4: a posted ET records its receivable status in the same transaction as the Core answer.
    public function test_successful_early_termination_writes_receivable_status_atomically(): void
    {
        config(['core_banking.base_url' => 'http://core.test', 'core_banking.signature_secret' => 'secret-key']);
        $this->seedDependencies();
        $receivable = $this->formedReceivable();
        Http::fake(['http://core.test/loan/earlytermination/' => Http::response(['responseCode' => '00', 'description' => 'Success', 'data' => ['journalId' => 'J-ET']])]);

        app(ExecuteEarlyTerminationAction::class)->handle($receivable, $this->userWithRole('accounting_approver', '000'));

        $receivable->refresh();
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_EXECUTED, $receivable->system_status);
        $this->assertNotNull($receivable->early_termination_executed_at);
    }

    private function formedReceivable(): InsuranceReceivable
    {
        return InsuranceReceivable::factory()->create([
            'branch_code' => '001',
            'branch_office_id' => BranchOffice::query()->where('branch_code', '001')->firstOrFail()->id,
            'loan_account_number' => '3010010000000068',
            'loan_outstanding' => '1000.00',
            'receivable_amount' => '1000.00',
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
        ]);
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

    private function userWithRole(string $role, string $branchCode): User
    {
        $branchOffice = BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail();
        $user = User::factory()->create(['branch_office_id' => $branchOffice->id]);
        $user->assignRole($role);

        return $user;
    }
}
