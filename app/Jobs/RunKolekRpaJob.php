<?php

namespace App\Jobs;

use App\Models\ApiIntegrationLog;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Services\InsuranceReceivable\OperRepaymentAccount;
use App\Services\KolekRpa\KolekRpaClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Submits a Fincloud change through Fincloud Web. Not retried automatically: the RPA
 * creates a pending change in Fincloud, so a blind retry after a lost response can
 * file a duplicate. Failures are logged and retried manually from the receivable page.
 */
class RunKolekRpaJob implements ShouldQueue
{
    use Queueable;

    public const OPERATION_OPER_ACCOUNT = 'oper_account';

    public const OPERATION_COLLECTABILITY = 'collectability';

    public const OPERATION_RESTORE_REPAYMENT_ACCOUNT = 'restore_repayment_account';

    public const OPERATION_RESTORE_COLLECTABILITY = 'restore_collectability';

    public int $tries = 1;

    // ponytail: must stay below the queue's retry_after (90s default) or a slow RPA call gets re-reserved
    // and marked failed while still running. Up to three Fincloud Web calls (FINCLOUD_WEB_TIMEOUT each) plus
    // one 30s core banking inquiry must fit; raise DB_QUEUE_RETRY_AFTER together with either.
    public int $timeout = 85;

    public function __construct(
        public readonly int $insuranceReceivableId,
        public readonly string $operation,
        public readonly ?int $requestedById = null,
    ) {}

    public function handle(KolekRpaClient $client, OperRepaymentAccount $operAccount, InsuranceReceivableStageLogger $logger): void
    {
        $receivable = InsuranceReceivable::query()->findOrFail($this->insuranceReceivableId);

        // Remember the pre-OPER (AGF) account so it can be restored after Early Termination or Reject. A loan already on
        // OPER (an earlier receivable rejected before its restore was approved) takes the account that receivable saved.
        if ($this->operation === self::OPERATION_OPER_ACCOUNT
            && $receivable->workflow_status === InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED
            && blank($receivable->original_saving_account_for_loan_repayment)) {
            $receivable->forceFill([
                'original_saving_account_for_loan_repayment' => $receivable->debtorSavingAccount() ?: $receivable->earlierOriginalSavingAccount(),
            ])->saveQuietly();
        }

        if (! self::isApplicable($receivable, $this->operation)) {
            return;
        }

        $requestedBy = $this->requestedById ? User::query()->find($this->requestedById) : null;

        try {
            $metadata = match ($this->operation) {
                self::OPERATION_OPER_ACCOUNT => $client->setRepaymentAccount(
                    $receivable->loan_account_number,
                    $operAccount->expected($receivable),
                    $receivable,
                    $requestedBy,
                ),
                self::OPERATION_COLLECTABILITY => $client->updateCollectability(
                    $receivable->loan_account_number,
                    5,
                    5,
                    'Manual',
                    'Manual',
                    $receivable,
                    $requestedBy,
                ),
                self::OPERATION_RESTORE_REPAYMENT_ACCOUNT => $client->setRepaymentAccount(
                    $receivable->loan_account_number,
                    $receivable->original_saving_account_for_loan_repayment,
                    $receivable,
                    $requestedBy,
                ),
                self::OPERATION_RESTORE_COLLECTABILITY => $client->updateCollectability(
                    $receivable->loan_account_number,
                    (int) $receivable->original_collectability,
                    (int) ($receivable->original_collectability_bpr ?? $receivable->original_collectability),
                    $receivable->originalCollectabilityModes()[0],
                    $receivable->originalCollectabilityModes()[1],
                    $receivable,
                    $requestedBy,
                ),
            };
        } catch (ValidationException $exception) {
            $this->logFailure($receivable, $logger, collect($exception->errors())->flatten()->first() ?: $exception->getMessage());

            return;
        }

        // Another RPA operation's failure stays on the receivable until that operation itself succeeds.
        if (! $this->otherOperationFailed($receivable)) {
            $receivable->forceFill(['last_error_message' => null])->saveQuietly();
        }

        // Remember the pre-RPA collectability so a Reject can put it back. A loan already at 5/5 from an earlier
        // rejected receivable takes the values that receivable saved; without one, 5/5 and its modes are the original.
        if ($this->operation === self::OPERATION_COLLECTABILITY && blank($receivable->original_collectability)) {
            $bi = $metadata['old_kolek_bi'] ?? null;
            $bpr = $metadata['old_kolek_bpr'] ?? null;
            $earlier = $receivable->earlierOriginalCollectability();
            $receivable->forceFill(is_int($bi) && is_int($bpr) && ($bi !== 5 || $bpr !== 5 || $earlier === null)
                ? [
                    'original_collectability' => (string) $bi,
                    'original_collectability_bpr' => (string) $bpr,
                    'original_collectability_mode' => $metadata['old_change_type_bi'] ?? null,
                    'original_collectability_mode_bpr' => $metadata['old_change_type_bpr'] ?? null,
                ]
                : [
                    'original_collectability' => $earlier?->original_collectability,
                    'original_collectability_bpr' => $earlier?->original_collectability_bpr,
                    'original_collectability_mode' => $earlier?->original_collectability_mode,
                    'original_collectability_mode_bpr' => $earlier?->original_collectability_mode_bpr,
                ],
            )->saveQuietly();
        }

        $logger->log(
            receivable: $receivable,
            event: "{$this->operation}_rpa_succeeded",
            description: match ($this->operation) {
                self::OPERATION_OPER_ACCOUNT => 'RPA submitted the repayment account change to branch OPER in Fincloud. Awaiting approval in Fincloud before BM approval.',
                self::OPERATION_COLLECTABILITY => 'RPA submitted the collectability change to 5 (Manual) in Fincloud. Awaiting IT approval in Fincloud.',
                self::OPERATION_RESTORE_REPAYMENT_ACCOUNT => "RPA submitted the repayment account change back to {$receivable->original_saving_account_for_loan_repayment} in Fincloud. Awaiting approval in Fincloud.",
                self::OPERATION_RESTORE_COLLECTABILITY => "RPA submitted the collectability change back to BI {$receivable->original_collectability} / BPR ".($receivable->original_collectability_bpr ?? $receivable->original_collectability).' ('.implode(' / ', $receivable->originalCollectabilityModes()).') in Fincloud. Awaiting approval in Fincloud.',
            },
            metadata: $metadata,
            actor: $requestedBy,
            apiLog: $this->latestApiLog($receivable),
            triggeredByType: $requestedBy instanceof User ? null : 'job',
        );
    }

    public function failed(?Throwable $exception): void
    {
        $receivable = InsuranceReceivable::query()->find($this->insuranceReceivableId);

        if ($receivable instanceof InsuranceReceivable && $exception instanceof Throwable) {
            $this->logFailure($receivable, app(InsuranceReceivableStageLogger::class), $exception->getMessage());
        }
    }

    /**
     * Hands the loan back after Reject or Cancel: undo the OPER repayment account and the kolek 5 the receivable asked for.
     */
    public static function dispatchHandBack(InsuranceReceivable $receivable, User $user): void
    {
        foreach ([self::OPERATION_RESTORE_REPAYMENT_ACCOUNT, self::OPERATION_RESTORE_COLLECTABILITY] as $operation) {
            if (self::isApplicable($receivable, $operation)) {
                self::dispatch($receivable->id, $operation, $user->id)->afterCommit();
            }
        }
    }

    /**
     * Whether the receivable is still at the stage this RPA operation belongs to.
     */
    public static function isApplicable(InsuranceReceivable $receivable, string $operation): bool
    {
        // A rejected or cancelled receivable hands the loan back: the repayment account and collectability it changed are restored.
        if ($receivable->isTerminal()) {
            return match ($operation) {
                self::OPERATION_RESTORE_REPAYMENT_ACCOUNT => $receivable->hasOperRpaRun()
                    && filled($receivable->original_saving_account_for_loan_repayment),
                self::OPERATION_RESTORE_COLLECTABILITY => filled($receivable->original_collectability),
                default => false,
            };
        }

        return match ($operation) {
            self::OPERATION_OPER_ACCOUNT => $receivable->workflow_status === InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED
                && ! app(OperRepaymentAccount::class)->matches($receivable),
            // Feature gate: when off, collectability is changed by hand in Fincloud and IT confirms as usual.
            self::OPERATION_COLLECTABILITY => config('services.fincloud_web.collectability_rpa_enabled', true)
                && $receivable->workflow_status === InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING
                && ! $receivable->awaitsItApproval(),
            self::OPERATION_RESTORE_REPAYMENT_ACCOUNT => in_array($receivable->workflow_status, [
                InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_EXECUTED,
                InsuranceReceivable::WORKFLOW_STATUS_EARLY_TERMINATION_RESOLVED,
            ], true) && filled($receivable->original_saving_account_for_loan_repayment),
            default => false,
        };
    }

    /**
     * Manual retry is offered only after the latest attempt for this operation failed.
     */
    public static function canRetry(InsuranceReceivable $receivable, string $operation): bool
    {
        return self::isApplicable($receivable, $operation)
            && $receivable->stageLogs()
                ->whereIn('event', ["{$operation}_rpa_succeeded", "{$operation}_rpa_failed"])
                ->latest('id')
                ->value('event') === "{$operation}_rpa_failed";
    }

    private function otherOperationFailed(InsuranceReceivable $receivable): bool
    {
        $operations = [self::OPERATION_OPER_ACCOUNT, self::OPERATION_COLLECTABILITY, self::OPERATION_RESTORE_REPAYMENT_ACCOUNT, self::OPERATION_RESTORE_COLLECTABILITY];

        return collect($operations)
            ->reject(fn (string $operation): bool => $operation === $this->operation)
            ->contains(fn (string $operation): bool => self::canRetry($receivable, $operation));
    }

    private function logFailure(InsuranceReceivable $receivable, InsuranceReceivableStageLogger $logger, string $message): void
    {
        $receivable->forceFill(['last_error_message' => $message])->saveQuietly();

        $logger->log(
            receivable: $receivable,
            event: "{$this->operation}_rpa_failed",
            description: $message,
            apiLog: $this->latestApiLog($receivable),
            triggeredByType: 'job',
        );
    }

    private function latestApiLog(InsuranceReceivable $receivable): ?ApiIntegrationLog
    {
        return ApiIntegrationLog::query()
            ->where('related_type', $receivable->getMorphClass())
            ->where('related_id', $receivable->getKey())
            ->where('service_name', 'kolek_rpa')
            ->latest('id')
            ->first();
    }
}
