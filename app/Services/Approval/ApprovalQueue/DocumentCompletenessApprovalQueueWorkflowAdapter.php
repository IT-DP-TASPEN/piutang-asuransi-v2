<?php

namespace App\Services\Approval\ApprovalQueue;

use App\Actions\InsuranceReceivable\DocumentCompletenessAction;
use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\ApprovalRequest;
use App\Models\InsuranceReceivable;
use App\Models\User;

class DocumentCompletenessApprovalQueueWorkflowAdapter extends BaseApprovalQueueWorkflowAdapter
{
    public function label(ApprovalRequest $request): string
    {
        return 'Dokumen Lengkap';
    }

    public function summary(ApprovalRequest $request): string
    {
        $receivable = $this->receivable($request);

        return $receivable
            ? collect([$receivable->customer_name, $receivable->loan_account_number])->filter()->join(' - ')
            : 'Dokumen Lengkap';
    }

    public function reference(ApprovalRequest $request): ?string
    {
        return $this->receivable($request) ? 'IR #'.$request->approvable_id : null;
    }

    public function branchLabel(ApprovalRequest $request): ?string
    {
        $receivable = $this->receivable($request)?->loadMissing('branchOffice');

        return $receivable?->branchOffice?->branch_name ?? $receivable?->branch_code;
    }

    public function amountLabel(ApprovalRequest $request): ?string
    {
        return null;
    }

    public function detailRoute(ApprovalRequest $request): ?string
    {
        $receivable = $this->receivable($request);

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
        app(DocumentCompletenessAction::class)->approve($this->receivableOrFail($request), $user, $notes);
    }

    public function return(ApprovalRequest $request, User $user, ?string $notes = null): void
    {
        app(DocumentCompletenessAction::class)->return($this->receivableOrFail($request), $user, $notes);
    }

    public function reject(ApprovalRequest $request, User $user, ?string $notes = null): void
    {
        app(DocumentCompletenessAction::class)->reject($this->receivableOrFail($request), $user, $notes);
    }

    public function notesRequired(string $action, ApprovalRequest $request): bool
    {
        return in_array($action, ['return', 'reject'], true);
    }

    public function snapshot(ApprovalRequest $request): array
    {
        $receivable = $this->receivable($request)?->loadMissing(['branchOffice', 'insuranceCompany']);

        if (! $receivable) {
            return [];
        }

        return [
            'Customer' => $this->value($receivable->customer_name),
            'Loan account' => $this->value($receivable->loan_account_number),
            'Branch' => $this->branchLabel($request),
            'Insurance company' => $receivable->insuranceCompany?->name,
            'Status dokumen' => $receivable->documentStatusLabel(),
        ];
    }

    private function canMutate(ApprovalRequest $request, User $user): bool
    {
        $receivable = $this->receivable($request);

        return $receivable instanceof InsuranceReceivable
            && ! $receivable->isTerminal()
            && $receivable->documents_completed_at === null
            && $this->submittedAndCurrent($request)
            && $this->canActOnCurrentStep($request, $user);
    }

    private function receivable(ApprovalRequest $request): ?InsuranceReceivable
    {
        return $this->approvable($request, InsuranceReceivable::class);
    }

    private function receivableOrFail(ApprovalRequest $request): InsuranceReceivable
    {
        return $this->receivable($request) ?? throw new \RuntimeException('Insurance receivable not found.');
    }
}
