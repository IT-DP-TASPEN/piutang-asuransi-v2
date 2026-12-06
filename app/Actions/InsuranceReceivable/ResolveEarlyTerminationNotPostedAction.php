<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\EarlyTerminationTransaction;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Support\CoreOutcomeResolution;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An Early Termination whose Core outcome is unknown, proven absent from Core by capture once Core has settled (D11),
 * becomes retryable. "Posted" stays with Verify & Resolve, which proves loan closure by inquiry code 77.
 */
class ResolveEarlyTerminationNotPostedAction
{
    public const CAPTURE_DIRECTORY = 'early-termination-resolutions';

    public function __construct(
        private readonly InsuranceReceivableStageLogger $stageLogger,
    ) {}

    public function handle(InsuranceReceivable $receivable, User $user, string $notes, string $capturePath): EarlyTerminationTransaction
    {
        if (! $user->can('resolveEarlyTermination', $receivable)) {
            throw ValidationException::withMessages(['permission' => 'Only accounting approver can resolve Early Termination.']);
        }

        if (trim($notes) === '') {
            throw ValidationException::withMessages(['notes' => 'Resolution notes are required.']);
        }

        CoreOutcomeResolution::assertCapture($capturePath, self::CAPTURE_DIRECTORY);

        return DB::transaction(function () use ($receivable, $user, $notes, $capturePath): EarlyTerminationTransaction {
            $attempt = $receivable->earlyTerminationTransactions()->lockForUpdate()->latest('id')->first();

            if (! $attempt instanceof EarlyTerminationTransaction || ! $attempt->awaitsReconciliation()) {
                throw ValidationException::withMessages([
                    'outcome' => 'Only an Early Termination whose Core outcome is unknown can be resolved as not posted.',
                ]);
            }

            CoreOutcomeResolution::assertSettled($attempt->created_at, 'Early Termination');

            $attempt->forceFill([
                'status' => EarlyTerminationTransaction::STATUS_FAILED,
                'resolution_status' => EarlyTerminationTransaction::RESOLUTION_STATUS_RESOLVED,
                'resolution_outcome' => EarlyTerminationTransaction::RESOLUTION_OUTCOME_NOT_POSTED,
                'resolution_reason' => 'Manually confirmed as not posted with Core transaction capture.',
                'resolution_payload' => ['original_status' => $attempt->status, ...CoreOutcomeResolution::capturePayload($capturePath)],
                'resolution_notes' => $notes,
                'resolved_by' => $user->id,
                'resolved_at' => now(),
            ])->save();

            $this->stageLogger->log(
                receivable: $receivable,
                event: 'early_termination_resolved_not_posted',
                description: $notes,
                metadata: ['early_termination_transaction_id' => $attempt->id, 'trx_reference' => $attempt->trx_reference],
                actor: $user,
            );

            return $attempt->refresh();
        });
    }
}
