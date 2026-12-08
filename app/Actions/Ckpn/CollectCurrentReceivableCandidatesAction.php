<?php

namespace App\Actions\Ckpn;

use App\Data\CkpnReceivableCandidate;
use App\Models\CkpnWorkpaper;
use App\Models\InsuranceReceivable;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CollectCurrentReceivableCandidatesAction
{
    /**
     * @return Collection<int, CkpnReceivableCandidate>
     */
    public function handle(CkpnWorkpaper $workpaper): Collection
    {
        $periodEnd = $workpaper->periodEnd()->toDateString();
        $monthStart = $workpaper->periodEnd()->startOfMonth()->toDateString();
        // Owner decision D2: the balance as of the cutoff, so payments made after it are added back.
        // date() because a datetime cast stores paid_at with a time part on SQLite; MySQL's DATE column is unaffected.
        $paidAfterCutoff = '(select coalesce(sum(amount), 0) from receivable_payments where receivable_payments.insurance_receivable_id = insurance_receivables.id and date(receivable_payments.paid_at) > ?)';

        return InsuranceReceivable::query()
            ->with(['branchOffice', 'insuranceCompany', 'claimStatus'])
            ->select('insurance_receivables.*')
            ->selectRaw("remaining_receivable_amount + {$paidAfterCutoff} as remaining_at_cutoff", [$periodEnd])
            ->whereNotNull('receivable_formation_date')
            ->whereNotNull('receivable_amount')
            ->whereDate('receivable_formation_date', '<=', $periodEnd)
            // Owner decision D1: a receivable paid off during the cutoff month stays in, labelled SUDAH DIBAYAR.
            ->where(fn (Builder $query) => $query
                ->whereRaw("remaining_receivable_amount + {$paidAfterCutoff} > 0", [$periodEnd])
                ->orWhereHas('payments', fn (Builder $payments) => $payments->whereDate('paid_at', '>=', $monthStart)->whereDate('paid_at', '<=', $periodEnd)))
            ->whereNotIn('workflow_status', [
                InsuranceReceivable::WORKFLOW_STATUS_REJECTED,
                InsuranceReceivable::WORKFLOW_STATUS_CANCELLED,
            ])
            ->when($workpaper->branch_office_id !== null, fn (Builder $query) => $query->where('branch_office_id', $workpaper->branch_office_id))
            ->orderBy('id')
            ->get()
            ->map(fn (InsuranceReceivable $receivable): CkpnReceivableCandidate => new CkpnReceivableCandidate(
                receivableId: $receivable->id,
                originType: $receivable->origin_type ?? InsuranceReceivable::ORIGIN_TYPE_WORKFLOW,
                branchOfficeId: $receivable->branch_office_id,
                branchCode: $receivable->branch_code ?: $receivable->branchOffice->branch_code,
                branchName: $receivable->branchOffice->branch_name,
                cif: $receivable->cif_no,
                loanAccountNumber: $receivable->loan_account_number,
                customerName: $receivable->customer_name,
                insuranceCompanyId: $receivable->insurance_company_id,
                insuranceCompanyName: $receivable->insuranceCompany->name,
                insuranceCompanyWeight: $receivable->insuranceCompany->ckpn_weight,
                claimStatusId: $receivable->claim_status_id,
                claimStatusCode: $receivable->claimStatus->code,
                claimStatusName: $receivable->claimStatus->name,
                receivableFormationDate: $receivable->receivable_formation_date->toDateString(),
                receivableAmount: $receivable->receivable_amount,
                remainingReceivableAmount: (string) BigDecimal::of((string) $receivable->getAttribute('remaining_at_cutoff'))->toScale(2, RoundingMode::HalfUp),
                dateOfDeath: $receivable->date_of_death?->toDateString(),
                creditLimit: $receivable->credit_limit,
                loanOutstanding: $receivable->loan_outstanding,
                startPeriod: $receivable->start_period?->toDateString(),
                endPeriod: $receivable->end_period?->toDateString(),
                alternateLoanAccountNumber: $receivable->alt_number,
            ));
    }
}
