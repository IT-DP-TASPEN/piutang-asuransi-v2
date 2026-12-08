<?php

/**
 * Demo data for user-guide screenshots. Run ONLY inside the sandbox (docs/user-guide/_tools/shoot.sh):
 * it expects a throwaway sqlite DB that was just `migrate --seed`-ed. It refuses to run on anything else.
 *
 * Claims walk the Manual Book v1 chain through ApprovalService and the claim actions. Steps that call core banking
 * (loan inquiry, IT fresh inquiry) are skipped: their approval step is approved directly, as the action would.
 */

use App\Actions\Ckpn\GenerateMonthlyCkpnWorkpaperAction;
use App\Actions\CkpnAdjustment\PrepareCkpnAdjustmentDataAction;
use App\Actions\CkpnAdjustment\SubmitCkpnAdjustmentAction;
use App\Actions\CkpnWorkpaper\SubmitCkpnWorkpaperAction;
use App\Actions\ClaimFollowUp\ClaimFollowUpAction;
use App\Actions\ClaimStatusChangeRequest\ApproveClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\CreateAndSubmitClaimStatusChangeFromReceivableAction;
use App\Actions\InsuranceCoverLetter\GenerateInsuranceCoverLetterAction;
use App\Actions\InsuranceReceivable\AutoSubmitInsuranceReceivableForInitialApprovalAction;
use App\Actions\InsuranceReceivable\DocumentCompletenessAction;
use App\Actions\InsuranceReceivable\VerifyClaimDocumentAction;
use App\Models\ApprovalRequest;
use App\Models\BranchOffice;
use App\Models\CkpnAdjustment;
use App\Models\CkpnAgeBucket;
use App\Models\CkpnWorkpaper;
use App\Models\ClaimDocumentRequirement;
use App\Models\ClaimFollowUp;
use App\Models\ClaimStatus;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable as R;
use App\Models\ReceivablePayment;
use App\Models\ReceivablePaymentRequest;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'sqlite' || ! str_contains((string) config('database.connections.sqlite.database'), 'guide.sqlite')) {
    fwrite(STDERR, "Refusing: not the sandbox guide.sqlite DB.\n");
    exit(1);
}
if (filter_var(config('services.whatsapp.enabled'), FILTER_VALIDATE_BOOL)) {
    fwrite(STDERR, "Refusing: WhatsApp must be disabled in the sandbox.\n");
    exit(1);
}

$approvals = app(ApprovalService::class);
$stage = app(InsuranceReceivableStageLogger::class);
$u = fn (string $username): User => User::query()->where('username', $username)->firstOrFail();
$maker = $u('maker_002');
$bm = $u('approver_002');
$bizMaker = $u('business_maker');
$biz = $u('business_approver');
$insMaker = $u('insurance_maker');
$ins = $u('insurance_approver');
$itMaker = $u('it_maker');
$itApp = $u('it_approver');
$accMaker = $u('accounting_maker');
$accApp = $u('accounting_approver');
$admin = $u('test');
$branch = BranchOffice::query()->where('branch_code', '002')->firstOrFail();
$company = InsuranceCompany::query()->where('name', 'TASPEN LIFE')->firstOrFail();
// Reliance has a reminder schedule, document expiry and payment TAT (Manual Book Bab 5).
$reliance = InsuranceCompany::query()->where('name', 'PT ASURANSI JIWA RELIANCE')->firstOrFail();
$status = fn (string $code): ClaimStatus => ClaimStatus::query()->where('code', $code)->firstOrFail();
$onProcess = $status(ClaimStatus::ON_PROCESS_CODE);
$approved = $status(ClaimStatus::APPROVED_CODE);
$rejected = $status(ClaimStatus::REJECTED_CODE);

Storage::disk(R::DOCUMENT_DISK)->put('demo/sample.pdf', "%PDF-1.4\n% demo\n");

$names = ['SITI AMINAH', 'BUDI SANTOSO', 'AHMAD FAUZI', 'DEWI LESTARI', 'RUDI HARTONO', 'NURHAYATI', 'AGUS SETIAWAN', 'SRI WAHYUNI', 'HENDRA GUNAWAN', 'YULIANA', 'BAMBANG SUGIONO', 'RATNA SARI', 'JOKO PRASETYO', 'WATI SUSANTI', 'EKO PURNOMO', 'LINA MARLINA', 'SUPARMAN', 'KARTIKA DEWI', 'IMAM SANTOSO', 'MARYAM'];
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
        'policy_number' => 'POL/TSP/2023/'.substr($account, -5),
        'date_of_death' => now()->subDays(20 + $i * 3)->toDateString(),
        'death_document_condition' => R::DEATH_DOCUMENT_CONDITION_HOSPITAL,
        'insurance_company_id' => $company->id,
        'claim_status_id' => $onProcess->id,
        'credit_limit' => 50_000_000,
        'loan_outstanding' => $outstanding,
        // Filled by the contract-outstanding inquiry in real runs; needed for formation and the cover letter.
        'contract_outstanding_amount' => round($outstanding * 0.97, 2),
        'contract_outstanding_as_of' => now()->subDays(10)->toDateString(),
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

// $skip: number of required documents to leave missing (from the end of the list).
$uploadDocs = function (R $r, int $skip = 0) use ($maker): void {
    $reqs = ClaimDocumentRequirement::query()
        ->where('claim_type', $r->insuranceCompany->claim_type)
        ->where(fn ($q) => $q->where('is_conditional', false)->orWhere('condition_key', $r->death_document_condition))
        ->orderBy('id')
        ->get();
    $reqs->take($reqs->count() - $skip)->each(fn ($req) => $r->documents()->create([
        'claim_document_type_id' => $req->claim_document_type_id,
        'file_path' => 'demo/sample.pdf',
        'original_file_name' => str($req->claimDocumentType->name)->slug().'.pdf',
        'mime_type' => 'application/pdf',
        'uploaded_by' => $maker->id,
        'uploaded_at' => now()->subDays(9),
    ]));
};

$submit = function (R $r) use ($maker, $approvals): ApprovalRequest {
    Auth::setUser($maker);
    app(AutoSubmitInsuranceReceivableForInitialApprovalAction::class)->handle($r, $maker);

    return $approvals->latestActiveRequest($r->refresh(), ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH);
};

$approveSteps = function (R $r, string $workflow, array $users) use ($approvals): void {
    foreach ($users as $user) {
        Auth::setUser($user);
        $approvals->approveCurrentStep($approvals->latestActiveRequest($r->refresh(), $workflow), $user, 'Sudah dicek, OK.');
    }
};
$branchChain = [$bm, $bizMaker, $biz, $insMaker, $ins];
// Approves chain steps $from+1..$to (1 = Pinca, 2 = Staf Bisnis, 3 = Manajer Bisnis, 4 = Staf Asuransi, 5 = Manajer Asuransi).
$approveBranch = fn (R $r, int $to, int $from = 0) => $approveSteps($r, ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH, array_slice($branchChain, $from, $to - $from));
// IT staff verification normally re-inquires Fincloud; here the step is approved as if the inquiry returned kol 5.
$approveIt = function (R $r, int $steps) use ($approveSteps, $itMaker, $itApp): void {
    if ($steps > 0) {
        $r->forceFill(['collectability' => '5'])->save();
    }
    $approveSteps($r, ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION, array_slice([$itMaker, $itApp], 0, $steps));
};
$approveAcc = fn (R $r, int $steps) => $approveSteps($r, ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION, array_slice([$accMaker, $accApp], 0, $steps));

// Staf Asuransi verifies each document: [document type name => reject reason] rejects, $acceptOnly limits accepts.
$verifyDocs = function (R $r, array $reject = [], ?int $acceptOnly = null) use ($insMaker): void {
    Auth::setUser($insMaker);
    $action = app(VerifyClaimDocumentAction::class);
    $accepted = 0;
    foreach ($r->documents()->with('claimDocumentType')->orderBy('id')->get() as $doc) {
        $reason = $reject[$doc->claimDocumentType->name] ?? null;
        if ($reason === null && $acceptOnly !== null && $accepted >= $acceptOnly) {
            continue;
        }
        $action->handle($doc, $insMaker, $reason === null, $reason);
        $accepted += $reason === null ? 1 : 0;
    }
};
// Staf Asuransi declares Dokumen Lengkap; Manajer Asuransi approves it unless $approve is false.
$declareComplete = function (R $r, bool $approve = true) use ($insMaker, $ins): void {
    $action = app(DocumentCompletenessAction::class);
    Auth::setUser($insMaker);
    $action->submit($r->refresh(), $insMaker, 'Semua dokumen wajib sudah diterima.');
    if ($approve) {
        Auth::setUser($ins);
        $action->approve($r->refresh(), $ins, 'Dokumen lengkap disetujui.');
    }
};

// Formed: full chain (KC → Bisnis → Asuransi → IT → Keuangan). The Early Termination job is queued, never run.
$formed = function (string $account, array $attrs = [], array $after = []) use ($make, $uploadDocs, $submit, $approveBranch, $approveIt, $approveAcc, $verifyDocs, $declareComplete): R {
    $r = $make($account, $attrs);
    $uploadDocs($r);
    $submit($r);
    $approveBranch($r, 3);
    $verifyDocs($r);
    $declareComplete($r);
    $approveBranch($r, 5, 3);
    $approveIt($r, 2);
    $approveAcc($r, 2);
    $r->refresh()->forceFill([
        'system_status' => R::SYSTEM_STATUS_EARLY_TERMINATION_EXECUTED,
        'early_termination_executed_at' => now(),
        ...$after,
    ])->save();

    return $r->refresh();
};

// Insurer decision: Staf Asuransi records it with tanggal keputusan, Manajer Asuransi approves.
$decide = function (R $r, ClaimStatus $to, string $decisionDate, string $reason, bool $approve = true) use ($insMaker, $ins) {
    Auth::setUser($insMaker);
    $req = app(CreateAndSubmitClaimStatusChangeFromReceivableAction::class)->handle($r->refresh(), $insMaker, [
        'to_claim_status_id' => $to->id,
        'decision_date' => $decisionDate,
        'reason' => $reason,
        'supporting_document_path' => 'demo/sample.pdf',
    ]);
    if ($approve) {
        Auth::setUser($ins);
        app(ApproveClaimStatusChangeRequestAction::class)->handle($req, $ins, 'Sesuai surat asuransi.');
    }

    return $req;
};

$coverLetter = function (R $r) use ($insMaker): void {
    Auth::setUser($insMaker);
    app(GenerateInsuranceCoverLetterAction::class)->handle($r->refresh(), $insMaker);
};

// ---- Formed claims (before CKPN: a workpaper cannot be generated while receivables are pending) ----

// Automatic Early Termination fails later (Accounting Approver: Retry or Verify & Resolve).
$formed('3010010000000123');

// Main sample: formed, Dokumen Lengkap, registered (cover letter + claim number); pending decision added after CKPN.
$main = $formed('3010010000000065');
$coverLetter($main);

// Approved by insurer earlier, partly paid; an open payment request is added after CKPN.
$paid = $formed('3010010000000156', [], ['receivable_formation_date' => now()->subMonths(3)->toDateString(), 'early_termination_executed_at' => now()->subMonths(3)]);
$coverLetter($paid);
$decide($paid, $approved, now()->subMonths(2)->toDateString(), 'Asuransi menyetujui klaim.');
ReceivablePayment::query()->create(['insurance_receivable_id' => $paid->id, 'amount' => 10_000_000, 'paid_at' => now()->subMonth(), 'created_by' => $accApp->id]);
$paid->refresh()->forceFill(['remaining_receivable_amount' => (float) $paid->receivable_amount - 10_000_000])->save();

// Approved but unpaid, past the insurer's payment TAT (Reliance: 30 working days from the decision date).
$unpaid = $formed('3010010000000263', ['insurance_company_id' => $reliance->id], ['receivable_formation_date' => now()->subMonths(2)->toDateString()]);
$coverLetter($unpaid);
$decide($unpaid, $approved, now()->subDays(50)->toDateString(), 'Asuransi menyetujui klaim; menunggu transfer.');

// Rejected by insurer, Ex-Gratia approved (Proses Ex-Gratia). Formed before last month-end, so CKPN weighs it 100%.
$ditolak = $formed('3010010000000255', [], ['receivable_formation_date' => now()->subMonths(4)->toDateString()]);
$coverLetter($ditolak);
$decide($ditolak, $rejected, now()->subMonths(2)->toDateString(), 'Penyakit bawaan (pre-existing) tidak dijamin polis.');
Auth::setUser($insMaker);
$fu = app(ClaimFollowUpAction::class)->createAndSubmit($ditolak->refresh(), $insMaker, [
    'decision' => ClaimFollowUp::DECISION_EX_GRATIA,
    'reason' => 'Asuransi bersedia mempertimbangkan Ex-Gratia 50% atas permohonan bank.',
    'decision_date' => now()->subMonth()->toDateString(),
]);
Auth::setUser($ins);
app(ClaimFollowUpAction::class)->approve($fu, $ins, 'Lanjutkan Ex-Gratia.');

// Legacy receivables, older ages for CKPN buckets.
foreach ([['3010010000000164', 8], ['3010010000000172', 14], ['3010010000000180', 26]] as [$acc, $months]) {
    $make($acc, [
        'origin_type' => R::ORIGIN_TYPE_LEGACY,
        'workflow_status' => R::WORKFLOW_STATUS_RECEIVABLE_FORMED,
        'system_status' => R::SYSTEM_STATUS_LEGACY_IMPORTED,
        'collectability' => '5',
        'policy_number' => null,
        'receivable_formation_date' => now()->subMonths($months)->toDateString(),
        'receivable_amount' => 18_500_000 + $months * 100_000,
        'remaining_receivable_amount' => 18_500_000 + $months * 100_000,
    ]);
}
$depok = BranchOffice::query()->where('branch_code', '003')->firstOrFail();
$make('3010030000000019', [
    'branch_office_id' => $depok->id, 'branch_code' => '003', 'saving_account_for_loan_repayment' => '003000OPER',
    'origin_type' => R::ORIGIN_TYPE_LEGACY, 'workflow_status' => R::WORKFLOW_STATUS_RECEIVABLE_FORMED,
    'system_status' => R::SYSTEM_STATUS_LEGACY_IMPORTED, 'collectability' => '5', 'policy_number' => null,
    'receivable_formation_date' => now()->subMonths(5)->toDateString(),
    'receivable_amount' => 22_750_000, 'remaining_receivable_amount' => 22_750_000,
]);

// ---- CKPN: last month-end workpaper for 002 (with a draft adjustment) and a submitted one for 003 ----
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
$wp2 = CkpnWorkpaper::query()->create(CkpnWorkpaper::queuedCreationAttributes($period, $depok->id, $accMaker->id));
$wp2 = app(GenerateMonthlyCkpnWorkpaperAction::class)->handle($wp2);
app(SubmitCkpnWorkpaperAction::class)->handle($wp2, $accMaker, 'CKPN bulan lalu KC Depok.');

// CKPN parameter change log (Manual Book 7.3): an admin edits an age bucket weight and an insurer weight.
// Done after the workpapers so last month's figures stay as generated.
Auth::setUser($admin);
CkpnAgeBucket::query()->where('min_months', 7)->first()?->update(['ckpn_weight' => 1]);
InsuranceCompany::query()->where('name', 'MPM INSURANCE')->first()?->update(['ckpn_weight' => 25]);

// ---- Pending claims, one per step of the chain ----
// Waiting for Branch Approver.
$r = $make('3010010000000073');
$uploadDocs($r);
$submit($r);

// Waiting for Staf Bisnis (verify).
$r = $make('3010010000000198');
$uploadDocs($r);
$submit($r);
$approveBranch($r, 1);

// Waiting for Manajer Bisnis.
$r = $make('3010010000000099');
$uploadDocs($r);
$submit($r);
$approveBranch($r, 2);

// Waiting for Staf Asuransi, documents incomplete: one missing, one rejected, two accepted, rest waiting for
// verification. Submitted 12 days ago to Reliance (reminder every 5 days), so the reminder command sends day 10.
$incomplete = $make('3010010000000206', ['insurance_company_id' => $reliance->id]);
$uploadDocs($incomplete, 1);
$submit($incomplete);
$approveBranch($incomplete, 3);
$firstDoc = $incomplete->documents()->with('claimDocumentType')->orderBy('id')->first();
$verifyDocs($incomplete, [$firstDoc->claimDocumentType->name => 'Scan buram, mohon unggah ulang.'], 2);
$incomplete->refresh()->forceFill(['submitted_at' => now()->subDays(12)])->save();
Artisan::call('claims:send-document-reminders');

// Waiting for Manajer Asuransi: all documents accepted, Dokumen Lengkap declared and waiting for approval too.
$r = $make('3010010000000081');
$uploadDocs($r);
$submit($r);
$approveBranch($r, 4);
$verifyDocs($r);
$declareComplete($r, false);

// Waiting for Staf IT (collectability 5 + OPER confirmation).
$r = $make('3010010000000107', ['collectability' => '5']);
$uploadDocs($r);
$submit($r);
$approveBranch($r, 5);

// Waiting for Asmen IT.
$r = $make('3010010000000214');
$uploadDocs($r);
$submit($r);
$approveBranch($r, 5);
$approveIt($r, 1);

// Waiting for Staf Keuangan (accounting verify).
$r = $make('3010010000000222');
$uploadDocs($r);
$submit($r);
$approveBranch($r, 5);
$approveIt($r, 2);

// Waiting for Accounting Approver (accounting validation).
$r = $make('3010010000000115');
$uploadDocs($r);
$submit($r);
$approveBranch($r, 5);
$approveIt($r, 2);
$approveAcc($r, 1);

// Returned to Branch Maker.
$r = $make('3010010000000131');
$uploadDocs($r);
$req = $submit($r);
Auth::setUser($bm);
$approvals->returnCurrentStep($req->refresh(), $bm, 'KTP ahli waris buram, mohon upload ulang.');
$r->refresh()->forceFill(['workflow_status' => R::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER])->save();
$stage->log(receivable: $r, event: 'approval_returned', fromStatus: R::WORKFLOW_STATUS_SUBMITTED, toStatus: R::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER, description: 'KTP ahli waris buram, mohon upload ulang.', actor: $bm, approvalRequest: $req);

// Draft whose inquiry failed (Retry Inquiry).
$make('3010010000000149', [
    'customer_name' => null, 'loan_outstanding' => null, 'collectability' => null, 'product_name' => null,
    'contract_outstanding_amount' => null, 'contract_outstanding_as_of' => null,
    'system_status' => R::SYSTEM_STATUS_INQUIRY_FAILED, 'inquiry_completed_at' => null,
    'last_error_message' => 'Core banking timeout while inquiring loan account.',
]);

// Automatic Early Termination failed (Accounting Approver: Retry or Verify & Resolve).
$r = R::query()->where('loan_account_number', '3010010000000123')->firstOrFail();
$r->forceFill([
    'system_status' => R::SYSTEM_STATUS_EARLY_TERMINATION_FAILED,
    'last_error_message' => 'Core banking: insufficient OPER balance for early termination.',
])->save();
$stage->log(receivable: $r, event: 'early_termination_failed', fromStatus: R::SYSTEM_STATUS_EARLY_TERMINATION_PENDING, toStatus: R::SYSTEM_STATUS_EARLY_TERMINATION_FAILED, description: $r->last_error_message, triggeredByType: 'job');

// Main sample: insurer decision waiting for Manajer Asuransi.
$decide($main, $approved, now()->subDay()->toDateString(), 'Asuransi menyetujui klaim per surat tanggal '.now()->subDay()->format('d/m/Y').'.', false);

// Open payment request on the partly paid claim.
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
