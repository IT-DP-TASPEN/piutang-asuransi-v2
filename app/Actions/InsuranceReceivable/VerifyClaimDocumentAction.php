<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableDocument;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Services\Notification\BranchClaimNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staf Asuransi accepts or rejects one uploaded claim document (Manual Book 4.3). Accepted is final; rejected goes
 * back to KC for a re-upload.
 */
class VerifyClaimDocumentAction
{
    public function __construct(
        private readonly InsuranceReceivableStageLogger $stageLogger,
        private readonly BranchClaimNotifier $notifier,
    ) {}

    public static function canVerify(User $user, InsuranceReceivable $receivable): bool
    {
        return $user->hasAnyRole(['insurance_maker', 'super_admin'])
            && $receivable->isWorkflowOrigin()
            && ! $receivable->isTerminal()
            && $receivable->documents_completed_at === null;
    }

    public function handle(InsuranceReceivableDocument $document, User $user, bool $accept, ?string $reason = null): InsuranceReceivableDocument
    {
        $reason = trim((string) $reason);

        if (! $accept && $reason === '') {
            throw ValidationException::withMessages(['rejection_reason' => 'A rejection reason is required.']);
        }

        $document = DB::transaction(function () use ($document, $user, $accept, $reason): InsuranceReceivableDocument {
            $document = InsuranceReceivableDocument::query()->with('claimDocumentType')->lockForUpdate()->findOrFail($document->id);
            $receivable = InsuranceReceivable::query()->findOrFail($document->insurance_receivable_id);

            if (! self::canVerify($user, $receivable)) {
                throw ValidationException::withMessages(['document' => 'You cannot verify documents of this receivable.']);
            }

            if ($document->verification_status !== InsuranceReceivableDocument::VERIFICATION_PENDING || blank($document->file_path)) {
                throw ValidationException::withMessages(['document' => 'Only a document waiting for verification can be accepted or rejected.']);
            }

            $status = $accept ? InsuranceReceivableDocument::VERIFICATION_ACCEPTED : InsuranceReceivableDocument::VERIFICATION_REJECTED;

            $document->forceFill([
                'verification_status' => $status,
                'rejection_reason' => $accept ? null : $reason,
                'verified_by' => $user->id,
                'verified_at' => now(),
            ])->save();

            $name = $document->claimDocumentType?->name;
            $this->stageLogger->log(
                receivable: $receivable,
                event: $accept ? 'claim_document_accepted' : 'claim_document_rejected',
                description: $accept ? "Dokumen {$name} diterima." : "Dokumen {$name} ditolak: {$reason}",
                metadata: ['document_id' => $document->id, 'claim_document_type_id' => $document->claim_document_type_id],
                actor: $user,
            );

            if (! $accept) {
                $this->notifier->notify(
                    $receivable,
                    'claim_document_rejected',
                    'Dokumen klaim ditolak',
                    "Dokumen {$name} untuk {$receivable->customer_name} ({$receivable->loan_account_number}) ditolak oleh Staf Asuransi.\nAlasan: {$reason}\nSilakan unggah ulang dokumen tersebut.",
                );
            }

            return $document;
        });

        return $document->refresh();
    }
}
