<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\ApprovalRequest;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Services\InsuranceReceivable\ResolveClaimDocumentChecklist;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Dokumen Lengkap" declaration (Manual Book 4.3): Staf Asuransi declares, Manajer Asuransi approves. It runs beside
 * the formation flow and never blocks it; final approval (ApprovalFinalizationService) sets documents_completed_at.
 */
class DocumentCompletenessAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly ResolveClaimDocumentChecklist $checklistResolver,
        private readonly InsuranceReceivableStageLogger $stageLogger,
    ) {}

    public function canSubmit(InsuranceReceivable $receivable, User $user): bool
    {
        return $user->hasAnyRole(['insurance_maker', 'super_admin'])
            && $receivable->isWorkflowOrigin()
            && ! $receivable->isTerminal()
            && $receivable->submitted_at !== null
            && $receivable->documents_completed_at === null
            && ! $this->activeRequest($receivable) instanceof ApprovalRequest
            && $this->checklistResolver->handle($receivable)->complete;
    }

    public function submit(InsuranceReceivable $receivable, User $user, ?string $notes = null): ApprovalRequest
    {
        return DB::transaction(function () use ($receivable, $user, $notes): ApprovalRequest {
            $receivable = InsuranceReceivable::query()->lockForUpdate()->findOrFail($receivable->id);

            if (! $this->canSubmit($receivable, $user)) {
                throw ValidationException::withMessages([
                    'documents' => 'Documents can be declared complete only by Staf Asuransi, once every required document is accepted.',
                ]);
            }

            $request = $this->approvalService->submit($receivable, ApprovalRequest::WORKFLOW_DOCUMENT_COMPLETENESS, $user, $notes);
            $this->log($receivable, 'document_completeness_submitted', 'Dokumen Lengkap diajukan ke Manajer Asuransi.', $user, $request, $notes);

            return $request;
        });
    }

    public function approve(InsuranceReceivable $receivable, User $user, ?string $notes = null): ApprovalRequest
    {
        return $this->approvalService->approveCurrentStep($this->activeRequestOrFail($receivable), $user, $notes);
    }

    public function return(InsuranceReceivable $receivable, User $user, ?string $notes = null): ApprovalRequest
    {
        return DB::transaction(function () use ($receivable, $user, $notes): ApprovalRequest {
            $request = $this->approvalService->returnCurrentStep($this->activeRequestOrFail($receivable), $user, $notes);
            $this->log($receivable, 'document_completeness_returned', 'Dokumen Lengkap dikembalikan ke Staf Asuransi.', $user, $request, $notes);

            return $request;
        });
    }

    public function reject(InsuranceReceivable $receivable, User $user, ?string $notes = null): ApprovalRequest
    {
        return DB::transaction(function () use ($receivable, $user, $notes): ApprovalRequest {
            $request = $this->approvalService->rejectCurrentStep($this->activeRequestOrFail($receivable), $user, $notes);
            $this->log($receivable, 'document_completeness_rejected', 'Dokumen Lengkap ditolak.', $user, $request, $notes);

            return $request;
        });
    }

    /**
     * The declaration covers one required set; when that set changes (death condition, insurer) and is no longer
     * fully accepted, the receivable goes back to Belum Lengkap so documents can be verified and declared again.
     */
    public function reopenIfStale(InsuranceReceivable $receivable): void
    {
        if ($receivable->documents_completed_at === null || $receivable->isTerminal()
            || $this->checklistResolver->handle($receivable->unsetRelation('documents'))->complete) {
            return;
        }

        $receivable->forceFill(['documents_completed_at' => null])->saveQuietly();
        $receivable->refreshClaimLifecycleStatus();
        $this->stageLogger->log(
            receivable: $receivable,
            event: 'document_completeness_reopened',
            description: 'Dokumen Lengkap dibuka kembali: dokumen wajib berubah dan belum semuanya diterima.',
        );
    }

    /**
     * A rejected or cancelled receivable leaves no Dokumen Lengkap request waiting in the queue.
     */
    public function closeForTerminal(InsuranceReceivable $receivable): void
    {
        $request = $this->activeRequest($receivable);

        if (! $request instanceof ApprovalRequest) {
            return;
        }

        $note = 'Ditutup otomatis: piutang ditolak/dibatalkan.';
        $request->forceFill(['status' => ApprovalRequest::STATUS_CANCELLED])->save();
        $request->logs()->create(['actor_id' => null, 'action' => 'cancelled', 'notes' => $note]);
        $this->stageLogger->log(
            receivable: $receivable,
            event: 'document_completeness_cancelled',
            description: $note,
            approvalRequest: $request,
        );
    }

    public function activeRequest(InsuranceReceivable $receivable): ?ApprovalRequest
    {
        return $this->approvalService->latestActiveRequest($receivable, ApprovalRequest::WORKFLOW_DOCUMENT_COMPLETENESS);
    }

    private function activeRequestOrFail(InsuranceReceivable $receivable): ApprovalRequest
    {
        return $this->activeRequest($receivable) ?? throw ValidationException::withMessages([
            'approval' => 'No pending Dokumen Lengkap declaration.',
        ]);
    }

    private function log(InsuranceReceivable $receivable, string $event, string $description, User $user, ApprovalRequest $request, ?string $notes): void
    {
        $this->stageLogger->log(
            receivable: $receivable,
            event: $event,
            description: filled($notes) ? "{$description} {$notes}" : $description,
            actor: $user,
            approvalRequest: $request,
        );
    }
}
