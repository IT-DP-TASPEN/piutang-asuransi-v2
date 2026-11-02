<?php

/**
 * Demo data for user-guide screenshots. Run ONLY inside the sandbox (docs/user-guide/_tools/README.md):
 * it expects a throwaway sqlite DB that was just `migrate --seed`-ed. It refuses to run on anything else.
 */

use App\Actions\Ckpn\GenerateMonthlyCkpnWorkpaperAction;
use App\Actions\CkpnAdjustment\PrepareCkpnAdjustmentDataAction;
use App\Actions\CkpnAdjustment\SubmitCkpnAdjustmentAction;
use App\Actions\CkpnWorkpaper\SubmitCkpnWorkpaperAction;
use App\Actions\ClaimStatusChangeRequest\SubmitClaimStatusChangeRequestAction;
use App\Actions\InsuranceCoverLetter\GenerateInsuranceCoverLetterAction;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\CkpnAdjustment;
use App\Models\CkpnWorkpaper;
use App\Models\ClaimDocumentRequirement;
use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable as R;
use App\Models\ReceivablePayment;
use App\Models\ReceivablePaymentRequest;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'sqlite' || ! str_contains((string) config('database.connections.sqlite.database'), 'guide.sqlite')) {
    fwrite(STDERR, "Refusing: not the sandbox guide.sqlite DB.\n");
    exit(1);
}

$approvals = app(ApprovalService::class);
$stage = app(InsuranceReceivableStageLogger::class);
$u = fn (string $username): User => User::query()->where('username', $username)->firstOrFail();
$maker = $u('maker_002');
$bm = $u('approver_002');
$ins = $u('insurance_approver');
$biz = $u('business_approver');
$bizMaker = $u('business_maker');
$it = $u('it_user');
$accMaker = $u('accounting_maker');
$accApp = $u('accounting_approver');
$branch = BranchOffice::query()->where('branch_code', '002')->firstOrFail();
$company = InsuranceCompany::query()->where('name', 'TASPEN LIFE')->firstOrFail();
$onProcess = ClaimStatus::query()->where('code', ClaimStatus::ON_PROCESS_CODE)->firstOrFail();
$approved = ClaimStatus::query()->where('code', ClaimStatus::APPROVED_CODE)->firstOrFail();

Storage::disk(R::DOCUMENT_DISK)->put('demo/sample.pdf', "%PDF-1.4\n% demo\n");

$names = ['SITI AMINAH', 'BUDI SANTOSO', 'AHMAD FAUZI', 'DEWI LESTARI', 'RUDI HARTONO', 'NURHAYATI', 'AGUS SETIAWAN', 'SRI WAHYUNI', 'HENDRA GUNAWAN', 'YULIANA', 'BAMBANG SUGIONO', 'RATNA SARI', 'JOKO PRASETYO', 'WATI SUSANTI', 'EKO PURNOMO', 'LINA MARLINA'];
$i = 0;

$make = function (string $account, array $attrs = []) use (&$i, $names, $branch, $company, $onProcess, $maker): R {
    $outstanding = 25_000_000 + $i * 3_250_000;

    return R::query()->forceCreate([
        'origin_type' => R::ORIGIN_TYPE_WORKFLOW,
        'branch_office_id' => $branch->id,
        'branch_code' => '002',
        'loan_account_number' => $account,
        'alt_number' => 'ALT'.substr($account, -6),
        'cif_no' => '0020'.str_pad((string) (1201 + $i), 6, '0', STR_PAD_LEFT),
        'customer_name' => $names[$i++ % count($names)],
        'date_of_death' => now()->subDays(20 + $i * 3)->toDateString(),
        'death_document_condition' => R::DEATH_DOCUMENT_CONDITION_HOSPITAL,
        'insurance_company_id' => $company->id,
        'claim_status_id' => $onProcess->id,
        'credit_limit' => 50_000_000,
        'loan_outstanding' => $outstanding,
        'collectability' => '2',
        'dpd' => 15,
        'product_id' => 'KPR01',
        'product_name' => 'KREDIT PENSIUN',
        'saving_account_for_loan_repayment' => '002000OPER',
        'original_saving_account_for_loan_repayment' => '0021'.substr($account, -8),
        'start_period' => '2023-01-15',
        'end_period' => '2031-01-15',
        'workflow_status' => R::WORKFLOW_STATUS_DRAFT,
        'system_status' => R::SYSTEM_STATUS_INQUIRY_COMPLETED,
        'inquiry_completed_at' => now()->subDays(10),
        'created_by' => $maker->id,
        ...$attrs,
    ]);
};

$uploadDocs = function (R $r) use ($maker): void {
    ClaimDocumentRequirement::query()
        ->where('claim_type', $r->insuranceCompany->claim_type)
        ->where(fn ($q) => $q->where('is_conditional', false)->orWhere('condition_key', $r->death_document_condition))
        ->get()
        ->each(fn ($req) => $r->documents()->create([
            'claim_document_type_id' => $req->claim_document_type_id,
            'file_path' => 'demo/sample.pdf',
            'original_file_name' => str($req->claimDocumentType->name)->slug().'.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_by' => $maker->id,
            'uploaded_at' => now()->subDays(9),
        ]));
};

$submit = function (R $r) use ($approvals, $stage, $maker): ApprovalRequest {
    $req = $approvals->submit($r, ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH, $maker, 'Submitted for initial formation approval.');
    $r->forceFill(['workflow_status' => R::WORKFLOW_STATUS_SUBMITTED, 'submitted_at' => now()->subDays(9)])->save();
    $stage->log(receivable: $r, event: 'inquiry_completed', description: 'Loan inquiry completed.', actor: $maker);
    $stage->log(receivable: $r, event: 'submitted_for_initial_approval', fromStatus: R::WORKFLOW_STATUS_DRAFT, toStatus: R::WORKFLOW_STATUS_SUBMITTED, description: 'Submitted for initial formation approval.', actor: $maker, approvalRequest: $req);

    return $req;
};

$approveSteps = function (ApprovalRequest $req, array $users) use ($approvals): void {
    foreach ($users as $user) {
        Auth::setUser($user);
        $approvals->approveCurrentStep($req->refresh(), $user, 'Dokumen lengkap, OK.');
    }
};

// Pending items are seeded after CKPN: a workpaper cannot be generated while receivables are pending.
$seedPending = function () use ($make, $uploadDocs, $submit, $approveSteps, $approvals, $stage, $bm, $ins, $biz, $it) {
    // 1) Waiting for Branch Approver.
    $r = $make('3010010000000073');
    $uploadDocs($r);
    $submit($r);

    // 2) Waiting for Insurance Approver.
    $r = $make('3010010000000081');
    $uploadDocs($r);
    $approveSteps($submit($r), [$bm]);

    // 3) Waiting for Business Approver.
    $r = $make('3010010000000099');
    $uploadDocs($r);
    $approveSteps($submit($r), [$bm, $ins]);

    // 4) Waiting for IT (collectability 5 + OPER confirmation).
    $r = $make('3010010000000107');
    $uploadDocs($r);
    $approveSteps($submit($r), [$bm, $ins, $biz]);

    // 5) Waiting for Accounting Approver (accounting validation).
    $r = $make('3010010000000115', ['collectability' => '5']);
    $uploadDocs($r);
    $approveSteps($submit($r), [$bm, $ins, $biz]);
    $req = $approvals->submit($r, ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION, $it, 'Fresh collectability 5 and branch OPER repayment account validated by IT.');
    $r->forceFill(['workflow_status' => R::WORKFLOW_STATUS_ACCOUNTING_VALIDATION])->save();
    $stage->log(receivable: $r, event: 'collectability_change_confirmed', fromStatus: R::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING, toStatus: R::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, description: 'IT verified fresh collectability 5 and branch OPER repayment account. Accounting approval requested.', actor: $it, approvalRequest: $req);

    // 6) Returned to Branch Maker.
    $r = $make('3010010000000131');
    $uploadDocs($r);
    $req = $submit($r);
    Auth::setUser($bm);
    $approvals->returnCurrentStep($req->refresh(), $bm, 'KTP ahli waris buram, mohon upload ulang.');
    $r->forceFill(['workflow_status' => R::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER])->save();
    $stage->log(receivable: $r, event: 'approval_returned', fromStatus: R::WORKFLOW_STATUS_SUBMITTED, toStatus: R::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER, description: 'KTP ahli waris buram, mohon upload ulang.', actor: $bm, approvalRequest: $req);

    // 7) Draft whose inquiry failed (Retry Inquiry).
    $make('3010010000000149', [
        'customer_name' => null, 'loan_outstanding' => null, 'collectability' => null, 'product_name' => null,
        'system_status' => R::SYSTEM_STATUS_INQUIRY_FAILED, 'inquiry_completed_at' => null,
        'last_error_message' => 'Core banking timeout while inquiring loan account.',
    ]);
};

DB::transaction(function () use ($make, $uploadDocs, $submit, $approveSteps, $stage, $bm, $ins, $biz, $accApp, $approved) {
    // 8) Formed, Early Termination needs manual execution (Accounting Maker).
    $formed = function (string $account, array $attrs = [], array $approvers = []) use ($make, $uploadDocs, $submit, $approveSteps): R {
        $r = $make($account, ['collectability' => '5']);
        $uploadDocs($r);
        $approveSteps($submit($r), $approvers);
        $amount = (string) round((float) $r->loan_outstanding * 0.97, 2);
        $r->forceFill([
            'workflow_status' => R::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'system_status' => R::SYSTEM_STATUS_EARLY_TERMINATION_EXECUTED,
            'contract_outstanding_amount' => $amount,
            'contract_outstanding_as_of' => now()->subDays(5)->toDateString(),
            'receivable_formation_date' => now()->subDays(5)->toDateString(),
            'receivable_amount' => $amount,
            'remaining_receivable_amount' => $amount,
            'approved_at' => now()->subDays(5),
            ...$attrs,
        ])->save();

        return $r;
    };

    $formed('3010010000000123', [], [$bm, $ins, $biz]);

    // 9) Main sample (rekening 3010010000000065): formed + ET executed, cover letter, claim status & payment requests.
    $main = $formed('3010010000000065', ['early_termination_executed_at' => now()->subDays(4)], [$bm, $ins, $biz]);
    $stage->log(receivable: $main, event: 'accounting_validation_approved', fromStatus: R::WORKFLOW_STATUS_ACCOUNTING_VALIDATION, toStatus: R::WORKFLOW_STATUS_RECEIVABLE_FORMED, description: 'Accounting validation approved.', actor: $accApp);
    $stage->log(receivable: $main, event: 'early_termination_executed', fromStatus: R::WORKFLOW_STATUS_RECEIVABLE_FORMED, toStatus: R::WORKFLOW_STATUS_RECEIVABLE_FORMED, description: 'Early Termination executed in core.', actor: $accApp);

    // 10) Formed earlier, claim approved by insurer and partially paid.
    $paid = $formed('3010010000000156', [
        'claim_status_id' => $approved->id,
        'receivable_formation_date' => now()->subMonths(3)->toDateString(),
        'early_termination_executed_at' => now()->subMonths(3),
    ], [$bm, $ins, $biz]);
    $payment = ReceivablePayment::query()->create([
        'insurance_receivable_id' => $paid->id, 'amount' => 10_000_000, 'paid_at' => now()->subMonth(), 'created_by' => $accApp->id,
    ]);
    $paid->forceFill(['remaining_receivable_amount' => (float) $paid->receivable_amount - 10_000_000])->save();

    // Legacy receivables, older ages for CKPN buckets.
    foreach ([['3010010000000164', 8], ['3010010000000172', 14], ['3010010000000180', 26]] as [$acc, $months]) {
        $make($acc, [
            'origin_type' => R::ORIGIN_TYPE_LEGACY,
            'workflow_status' => R::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'system_status' => R::SYSTEM_STATUS_LEGACY_IMPORTED,
            'collectability' => '5',
            'receivable_formation_date' => now()->subMonths($months)->toDateString(),
            'receivable_amount' => 18_500_000 + $months * 100_000,
            'remaining_receivable_amount' => 18_500_000 + $months * 100_000,
        ]);
    }
    $depok = BranchOffice::query()->where('branch_code', '003')->firstOrFail();
    $make('3010030000000019', [
        'branch_office_id' => $depok->id, 'branch_code' => '003', 'saving_account_for_loan_repayment' => '003000OPER',
        'origin_type' => R::ORIGIN_TYPE_LEGACY, 'workflow_status' => R::WORKFLOW_STATUS_RECEIVABLE_FORMED,
        'system_status' => R::SYSTEM_STATUS_LEGACY_IMPORTED, 'collectability' => '5',
        'receivable_formation_date' => now()->subMonths(5)->toDateString(),
        'receivable_amount' => 22_750_000, 'remaining_receivable_amount' => 22_750_000,
    ]);
});

// CKPN: last month-end workpaper for branch 002, generated and submitted; plus a draft adjustment.
Auth::setUser($accMaker);
$period = now()->subMonthNoOverflow()->endOfMonth()->toDateString();
$wp = CkpnWorkpaper::query()->create(CkpnWorkpaper::queuedCreationAttributes($period, $branch->id, $accMaker->id));
$wp = app(GenerateMonthlyCkpnWorkpaperAction::class)->handle($wp);
$item = $wp->items()->orderByDesc('receivable_amount')->first();
if ($item) {
    $adj = CkpnAdjustment::query()->create(app(PrepareCkpnAdjustmentDataAction::class)->handle([
        'ckpn_workpaper_item_id' => $item->id,
        'requested_adjusted_ckpn_amount' => round((float) $item->receivable_amount * 0.5, 2),
        'reason' => 'Asuransi sudah konfirmasi pembayaran 50% via email.',
    ], $accMaker));
    app(SubmitCkpnAdjustmentAction::class)->handle($adj, $accMaker, 'Mohon approval penyesuaian CKPN.');
}
$wp2 = CkpnWorkpaper::query()->create(CkpnWorkpaper::queuedCreationAttributes($period, BranchOffice::query()->where('branch_code', '003')->value('id'), $accMaker->id));
$wp2 = app(GenerateMonthlyCkpnWorkpaperAction::class)->handle($wp2);
app(SubmitCkpnWorkpaperAction::class)->handle($wp2, $accMaker, 'CKPN bulan lalu KC Depok.');

// After CKPN: pending receivables and open requests.
DB::transaction($seedPending);
// Automatic Early Termination failed (Accounting Approver: Retry or Verify & Resolve).
$r = R::query()->where('loan_account_number', '3010010000000123')->firstOrFail();
$r->forceFill([
    'system_status' => R::SYSTEM_STATUS_EARLY_TERMINATION_FAILED,
    'last_error_message' => 'Core banking: insufficient OPER balance for early termination.',
])->save();
$stage->log(receivable: $r, event: 'early_termination_failed', fromStatus: R::SYSTEM_STATUS_EARLY_TERMINATION_PENDING, toStatus: R::SYSTEM_STATUS_EARLY_TERMINATION_FAILED, description: $r->last_error_message, triggeredByType: 'job');

$main = R::query()->where('loan_account_number', '3010010000000065')->firstOrFail();
Auth::setUser($bizMaker);
app(GenerateInsuranceCoverLetterAction::class)->handle($main, $bizMaker);
$csr = ClaimStatusChangeRequest::query()->create([
    'insurance_receivable_id' => $main->id,
    'from_claim_status_id' => $onProcess->id,
    'to_claim_status_id' => $approved->id,
    'reason' => 'Asuransi menyetujui klaim per surat tanggal '.now()->subDay()->format('d/m/Y').'.',
    'supporting_document_path' => 'demo/sample.pdf',
    'requested_by' => $bizMaker->id,
    'status' => ClaimStatusChangeRequest::STATUS_DRAFT,
]);
app(SubmitClaimStatusChangeRequestAction::class)->handle($csr, $bizMaker);

$paid = R::query()->where('loan_account_number', '3010010000000156')->firstOrFail();
$pr = ReceivablePaymentRequest::query()->create([
    'insurance_receivable_id' => $paid->id,
    'requested_by' => $accMaker->id,
    'amount' => 5_000_000,
    'payment_source' => ReceivablePaymentRequest::PAYMENT_SOURCE_DEBTOR_SAVING,
    'saving_account_number' => $paid->saving_account_for_loan_repayment,
    'status' => ReceivablePaymentRequest::STATUS_SUBMITTED,
    'maker_notes' => 'Pembayaran klaim dari asuransi masuk ke tabungan debitur.',
    'submitted_at' => now(),
]);
$pr->forceFill(['approval_request_id' => $approvals->submit($pr, ApprovalRequest::WORKFLOW_RECEIVABLE_PAYMENT, $accMaker, $pr->maker_notes)->id])->save();

echo "Demo data seeded.\n";
