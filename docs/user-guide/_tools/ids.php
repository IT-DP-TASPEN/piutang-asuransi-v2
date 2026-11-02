<?php

use App\Models\CkpnAdjustment;
use App\Models\CkpnWorkpaper;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceReceivable;
use Illuminate\Contracts\Console\Kernel;

// Prints {"rec:<loan account>": id, "wp:<branch code>": id, ...} for the screenshot spec. Sandbox only.
require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$map = [];
foreach (InsuranceReceivable::query()->get(['id', 'loan_account_number']) as $r) {
    $map['rec:'.$r->loan_account_number] = $r->id;
}
foreach (CkpnWorkpaper::query()->with('branchOffice')->get() as $w) {
    $map['wp:'.$w->branchOffice?->branch_code] = $w->id;
}
foreach (ClaimStatusChangeRequest::query()->get(['id']) as $c) {
    $map['csr'] = $c->id;
}
foreach (CkpnAdjustment::query()->get(['id']) as $a) {
    $map['adj'] = $a->id;
}
echo json_encode($map);
