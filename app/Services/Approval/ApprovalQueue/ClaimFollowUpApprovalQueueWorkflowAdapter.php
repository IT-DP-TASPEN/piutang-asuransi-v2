<?php

namespace App\Services\Approval\ApprovalQueue;

use App\Actions\ClaimFollowUp\ClaimFollowUpAction;
use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\ApprovalRequest;
use App\Models\ClaimFollowUp;
use App\Models\User;

class ClaimFollowUpApprovalQueueWorkflowAdapter extends BaseApprovalQueueWorkflowAdapter
{
    public function label(ApprovalRequest $request): string
    {
        return 'Tindak Lanjut Klaim Ditolak';
    }

    public function summary(ApprovalRequest $request): string
    {
        $followUp = $this->followUp($request)?->loadMissing('insuranceReceivable');

        return $followUp
            ? collect([
                $followUp->insuranceReceivable?->customer_name,
                ClaimFollowUp::decisionOptions()[$followUp->decision] ?? $followUp->decision,
            ])->filter()->join(' - ')
            : 'Tindak lanjut klaim';
    }

    public function reference(ApprovalRequest $request): ?string
    {
        $followUp = $this->followUp($request);

        return $followUp ? ($followUp->insuranceReceivable?->claim_number ?? 'IR #'.$followUp->insurance_receivable_id) : null;
    }

    public function branchLabel(ApprovalRequest $request): ?string
    {
        $receivable = $this->followUp($request)?->loadMissing('insuranceReceivable.branchOffice')->insuranceReceivable;

        return $receivable?->branchOffice?->branch_name ?? $receivable?->branch_code;
    }

    public function amountLabel(ApprovalRequest $request): ?string
    {
        return $this->money($this->followUp($request)?->insuranceReceivable?->remaining_receivable_amount);
    }

    public function detailRoute(ApprovalRequest $request): ?string
    {
        $receivable = $this->followUp($request)?->insuranceReceivable;

        return $receivable ? InsuranceReceivableResource::getUrl('view', ['record' => $receivable]) : null;
    }

    public function canApprove(ApprovalRequest $request, User $user): bool
    {
        return $this->canMutate($request, $user);
    }

    public function canReturn(ApprovalRequest $request, User $user): bool
    {
        return $this->canMutate($request, $user);
    }

    public function canReject(ApprovalRequest $request, User $user): bool
    {
        return $this->canMutate($request, $user);
    }

    public function approve(ApprovalRequest $request, User $user, ?string $notes = null): void
    {
        app(ClaimFollowUpAction::class)->approve($this->followUpOrFail($request), $user, $notes);
    }

    public function return(ApprovalRequest $request, User $user, ?string $notes = null): void
    {
        app(ClaimFollowUpAction::class)->return($this->followUpOrFail($request), $user, $notes);
    }

    public function reject(ApprovalRequest $request, User $user, ?string $notes = null): void
    {
        app(ClaimFollowUpAction::class)->reject($this->followUpOrFail($request), $user, $notes);
    }

    public function notesRequired(string $action, ApprovalRequest $request): bool
    {
        return in_array($action, ['return', 'reject'], true);
    }

    public function snapshot(ApprovalRequest $request): array
    {
        $followUp = $this->followUp($request)?->loadMissing(['insuranceReceivable', 'creator']);

        if (! $followUp) {
            return [];
        }

        return [
            'Customer' => $this->value($followUp->insuranceReceivable?->customer_name),
            'Nomor klaim' => $this->value($followUp->insuranceReceivable?->claim_number),
            'Branch' => $this->branchLabel($request),
            'Keputusan' => ClaimFollowUp::decisionOptions()[$followUp->decision] ?? $followUp->decision,
            'Alasan' => $this->value($followUp->reason),
            'Tanggal keputusan' => $followUp->decision_date?->format('d/m/Y'),
            'Diajukan oleh' => $this->value($followUp->creator?->name),
        ];
    }

    private function canMutate(ApprovalRequest $request, User $user): bool
    {
        $followUp = $this->followUp($request);

        return $followUp instanceof ClaimFollowUp
            && $followUp->status === ClaimFollowUp::STATUS_SUBMITTED
            && ! $followUp->insuranceReceivable->isTerminal()
            && ClaimFollowUpAction::claimIsRejected($followUp)
            && $this->submittedAndCurrent($request)
            && $this->canActOnCurrentStep($request, $user);
    }

    private function followUp(ApprovalRequest $request): ?ClaimFollowUp
    {
        return $this->approvable($request, ClaimFollowUp::class);
    }

    private function followUpOrFail(ApprovalRequest $request): ClaimFollowUp
    {
        return $this->followUp($request) ?? throw new \RuntimeException('Claim follow-up not found.');
    }
}
