<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\ApiIntegrationLog;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Services\InsuranceReceivable\PostDeathRefundAssessment;
use Illuminate\Validation\ValidationException;

/**
 * Posts the refunds {@see PostDeathRefundAssessment} finds owed, through the product's LSA GL to the debtor's saving account.
 */
class ProcessPostDeathAutodebitRefundAction
{
    public function __construct(
        private readonly PostDeathRefundAssessment $assessment,
        private readonly ExecuteEarlyTerminationRepaymentTopUpAction $glAction,
        private readonly InsuranceReceivableStageLogger $stageLogger,
    ) {}

    public function handle(InsuranceReceivable $receivable, User $user): void
    {
        // Accounting closes refund follow-ups, so a block must stay on the receivable, not only in a toast.
        try {
            $this->refund($receivable, $user);
        } catch (ValidationException $exception) {
            $message = (string) collect($exception->errors())->flatten()->first();
            $receivable->forceFill(['last_error_message' => $message])->save();
            $this->stageLogger->log(receivable: $receivable, event: 'post_death_refund_blocked', description: $message, actor: $user);

            throw $exception;
        }
    }

    private function refund(InsuranceReceivable $receivable, User $user): void
    {
        // Accounting is settling this loan's refunds by hand for a rejected receivable; posting here could pay twice.
        if (InsuranceReceivable::loanHasOpenAccountingFollowUp((string) $receivable->loan_account_number, $receivable->id)) {
            $this->fail('Another receivable of this loan has an open Accounting follow-up; close it before refunding post-death payments.');
        }

        if ($receivable->date_of_death === null) {
            return;
        }

        $log = ApiIntegrationLog::query()->find($receivable->contract_outstanding_api_log_id);

        if (! $log instanceof ApiIntegrationLog) {
            $this->fail('Contract Outstanding response is required to check post-death payments.');
        }

        if (InsuranceReceivable::loanHasUnsettledCoreOutcome((string) $receivable->loan_account_number, $receivable->id)) {
            $this->fail('Another receivable of this loan has a Core posting (refund or installment repayment) that is not settled; resolve it there before refunding post-death payments.');
        }

        // A refund Core may still be processing blocks AV even when the refreshed history no longer lists its journal.
        if ($receivable->glToGlTransactions()
            ->where('purpose', GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND)
            ->get()
            ->contains(fn (GlToGlTransaction $transaction): bool => ! $transaction->isSatisfied() && ! $transaction->canRetry())) {
            $this->fail('A post-death refund awaits reconciliation; resolve it before completing Accounting Validation.');
        }

        $assessment = $this->assessment->assess($receivable, $log);

        if (in_array(PostDeathRefundAssessment::RECONCILE_REVERSAL, array_column($assessment['reconcile'], 'reason'), true)) {
            $this->fail('Post-death repayment history contains a reversal; reconcile the refund manually.');
        }

        if ($assessment['owed'] === []) {
            return;
        }

        $trxType = trim((string) $receivable->contract_outstanding_trx_type);

        if ($trxType === '') {
            $this->fail('Post-death refund requires a mapped LSA transaction type.');
        }

        if ($assessment['destination_saving_account'] === null) {
            $this->fail('Debtor saving account is unknown; post-death refund needs manual handling.');
        }

        foreach ($assessment['owed'] as $payment) {
            $transaction = $this->glAction->handlePostDeathAutodebitRefund(
                insuranceReceivable: $receivable,
                journalNumber: $payment['journal_number'],
                amount: $payment['amount'],
                trxType: $trxType,
                destAccount: $assessment['destination_saving_account'],
                user: $user,
            );

            if (! $transaction->isSatisfied()) {
                $this->fail($transaction->canRetry()
                    ? "Post-death refund for journal {$payment['journal_number']} did not post: ".($transaction->response_description ?: $transaction->status).'.'
                    : "Post-death refund for journal {$payment['journal_number']} has an unknown outcome in Core (".($transaction->response_description ?: $transaction->status).'); reconcile it before completing Accounting Validation.');
            }

            $this->stageLogger->log(
                receivable: $receivable,
                event: 'post_death_refund_posted',
                description: "Post-death refund of {$payment['amount']} for journal {$payment['journal_number']} posted to {$assessment['destination_saving_account']}.",
                actor: $user,
            );
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['post_death_refund' => $message]);
    }
}
