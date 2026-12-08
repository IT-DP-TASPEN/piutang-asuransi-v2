<?php

namespace App\Actions\Ckpn;

use App\Data\CkpnReceivableCandidate;
use App\Models\CkpnParameterChange;
use App\Models\CkpnWorkpaper;
use App\Models\InsuranceReceivable;
use App\Services\Ckpn\ResolveClaimStatusAsOf;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CollectCurrentReceivableCandidatesAction
{
    public function __construct(
        private readonly ResolveClaimStatusAsOf $resolveClaimStatusAsOf,
    ) {}

    /**
     * @return Collection<int, CkpnReceivableCandidate>
     */
    public function handle(CkpnWorkpaper $workpaper): Collection
    {
        $valuationDate = $workpaper->periodEnd();
        $periodEnd = $valuationDate->toDateString();
        $remainingAtCutoff = InsuranceReceivable::remainingAtCutoffSql();
        $insurerWeights = [];

        return InsuranceReceivable::query()
            ->with(['branchOffice', 'insuranceCompany', 'claimStatus', 'claimStatusChangeRequests.fromClaimStatus', 'claimStatusChangeRequests.toClaimStatus'])
            ->select('insurance_receivables.*')
            ->selectRaw("{$remainingAtCutoff} as remaining_at_cutoff", [$periodEnd])
            ->whereNotNull('receivable_formation_date')
            ->whereNotNull('receivable_amount')
            ->whereDate('receivable_formation_date', '<=', $periodEnd)
            // Manual Book 7.2: only receivables with a balance at the valuation date (Lunas is not computed).
            ->whereRaw("{$remainingAtCutoff} > 0", [$periodEnd])
            ->whereNotIn('workflow_status', [
                InsuranceReceivable::WORKFLOW_STATUS_REJECTED,
                InsuranceReceivable::WORKFLOW_STATUS_CANCELLED,
            ])
            ->when($workpaper->branch_office_id !== null, fn (Builder $query) => $query->where('branch_office_id', $workpaper->branch_office_id))
            ->orderBy('id')
            ->get()
            ->map(function (InsuranceReceivable $receivable) use ($valuationDate, &$insurerWeights): CkpnReceivableCandidate {
                $claimStatus = $this->resolveClaimStatusAsOf->handle($receivable, $valuationDate);
                $insurerWeights[$receivable->insurance_company_id] ??= (string) CkpnParameterChange::valueAsOf($receivable->insuranceCompany, 'ckpn_weight', $valuationDate);

                return new CkpnReceivableCandidate(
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
                    insuranceCompanyWeight: $insurerWeights[$receivable->insurance_company_id],
                    claimStatusId: $claimStatus->id,
                    claimStatusCode: $claimStatus->code,
                    claimStatusName: $claimStatus->name,
                    receivableFormationDate: $receivable->receivable_formation_date->toDateString(),
                    receivableAmount: $receivable->receivable_amount,
                    remainingReceivableAmount: (string) BigDecimal::of((string) $receivable->getAttribute('remaining_at_cutoff'))->toScale(2, RoundingMode::HalfUp),
                    dateOfDeath: $receivable->date_of_death?->toDateString(),
                    creditLimit: $receivable->credit_limit,
                    loanOutstanding: $receivable->loan_outstanding,
                    startPeriod: $receivable->start_period?->toDateString(),
                    endPeriod: $receivable->end_period?->toDateString(),
                    alternateLoanAccountNumber: $receivable->alt_number,
                    claimNumber: $receivable->claim_number,
                    policyNumber: $receivable->policy_number,
                );
            });
    }
}
