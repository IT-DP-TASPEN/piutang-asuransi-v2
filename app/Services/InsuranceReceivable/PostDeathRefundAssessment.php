<?php

namespace App\Services\InsuranceReceivable;

use App\Models\ApiIntegrationLog;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableInstallmentRepaymentAttempt;
use App\Models\InsuranceReceivableStageLog;
use App\Services\ContractOutstanding\ContractOutstandingClient;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;

/**
 * Read-only: which post-death payments are still owed back to the debtor, from the TRS history on file. No Core or TRS
 * call. Shared by the AV refund run and the AV Reject, so both agree on what is owed and what was already settled.
 *
 * The debtor's obligation ends on the date of death: every loan payment posted on or after it is refunded, except the
 * bank's own OPER installment repayments (any receivable of the loan) and journals already settled for the loan, by a
 * refund GL of any of its receivables or by a manual disposition in a closed Accounting follow-up.
 */
class PostDeathRefundAssessment
{
    public const RECONCILE_REVERSAL = 'reversal';

    public const RECONCILE_DESTINATION_UNKNOWN = 'destination_unknown';

    public const RECONCILE_FAILED_REFUND_NOT_IN_HISTORY = 'failed_refund_not_in_history';

    public function __construct(
        private readonly ContractOutstandingClient $contractOutstandingClient,
        private readonly OperRepaymentAccount $operAccount,
    ) {}

    /**
     * @return array{
     *     assessed: bool,
     *     history_log_id: int|null,
     *     destination_saving_account: string|null,
     *     owed: list<array{journal_number: string, payment_date: string, amount: string}>,
     *     reconcile: list<array{journal_number: string|null, reason: string, amount: string|null}>
     * }
     */
    public function assess(InsuranceReceivable $receivable, ?ApiIntegrationLog $log = null): array
    {
        $log ??= $this->latestHistoryLog($receivable);
        $settled = $this->settledJournals($receivable);
        $owed = [];
        $reconcile = [];

        if ($receivable->date_of_death !== null && $log instanceof ApiIntegrationLog) {
            $deathDate = $receivable->date_of_death->toDateString();
            $excluded = [...$this->ownRepaymentJournals($receivable), ...$settled];

            foreach ($this->contractOutstandingClient->repaymentHistoryFromLog($log) as $payment) {
                $amount = BigDecimal::of($payment['total_payment']);

                if ($payment['payment_date'] < $deathDate || in_array($payment['journal_number'], $excluded, true) || $amount->isZero()) {
                    continue;
                }

                if ($amount->isNegative()) {
                    $reconcile[] = ['journal_number' => $payment['journal_number'], 'reason' => self::RECONCILE_REVERSAL, 'amount' => $payment['total_payment']];

                    continue;
                }

                $owed[] = ['journal_number' => $payment['journal_number'], 'payment_date' => $payment['payment_date'], 'amount' => $payment['total_payment']];
            }
        }

        // A declined refund whose journal the refreshed history no longer lists must not silently drop out.
        $listed = [...array_column($owed, 'journal_number'), ...array_column($reconcile, 'journal_number')];
        $receivable->glToGlTransactions()
            ->where('purpose', GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND)
            ->latest('id')
            ->get()
            ->unique('idempotency_key')
            ->filter(fn (GlToGlTransaction $refund): bool => $refund->canRetry())
            ->each(function (GlToGlTransaction $refund) use ($listed, $settled, &$reconcile): void {
                $journal = self::journalOf($refund);

                if (! in_array($journal, $listed, true) && ! in_array($journal, $settled, true)) {
                    $reconcile[] = ['journal_number' => $journal, 'reason' => self::RECONCILE_FAILED_REFUND_NOT_IN_HISTORY, 'amount' => $refund->request_payload['amount'] ?? null];
                }
            });

        $destination = $this->savingAccount($receivable);

        if ($owed !== [] && $destination === null) {
            $reconcile[] = ['journal_number' => null, 'reason' => self::RECONCILE_DESTINATION_UNKNOWN, 'amount' => null];
        }

        return [
            'assessed' => $receivable->date_of_death === null || $log instanceof ApiIntegrationLog,
            'history_log_id' => $log?->id,
            'destination_saving_account' => $destination,
            'owed' => $owed,
            'reconcile' => $reconcile,
        ];
    }

    public static function journalOf(GlToGlTransaction $refund): string
    {
        return Str::after((string) $refund->idempotency_key, ':post-death-refund:');
    }

    /**
     * Newest successful TRS contractual response stored for this receivable whose primary account is this loan.
     */
    private function latestHistoryLog(InsuranceReceivable $receivable): ?ApiIntegrationLog
    {
        $loan = trim((string) $receivable->loan_account_number);

        return ApiIntegrationLog::query()
            ->where('service_name', 'contract_outstanding')
            ->where('related_type', $receivable->getMorphClass())
            ->where('related_id', $receivable->getKey())
            ->where('is_success', true)
            ->latest('id')
            ->get()
            ->first(fn (ApiIntegrationLog $log): bool => $loan !== ''
                && trim((string) (json_decode((string) ($log->response_body['raw'] ?? ''), true)['primary_account'] ?? '')) === $loan);
    }

    /**
     * @return list<string>
     */
    private function ownRepaymentJournals(InsuranceReceivable $receivable): array
    {
        return InsuranceReceivableInstallmentRepaymentAttempt::query()
            // Every receivable of this loan: a rejected earlier one may have paid an installment from the bank OPER.
            ->whereHas('repayment', fn ($query) => $query->where(fn ($query) => $query
                ->where('insurance_receivable_id', $receivable->id)
                ->orWhere('account_number', trim((string) $receivable->loan_account_number))))
            ->get()
            ->map(fn (InsuranceReceivableInstallmentRepaymentAttempt $attempt): ?string => $attempt->journal_id)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Journals refunded by any receivable of the loan, or disposed of by hand in a closed Accounting follow-up.
     *
     * @return list<string>
     */
    public function settledJournals(InsuranceReceivable $receivable): array
    {
        $loan = fn ($query) => $query->where('loan_account_number', trim((string) $receivable->loan_account_number));

        $refunded = GlToGlTransaction::query()
            ->where('purpose', GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND)
            ->where(fn ($query) => $query->where('insurance_receivable_id', $receivable->id)->orWhereHas('insuranceReceivable', $loan))
            ->get()
            ->toBase()
            ->filter(fn (GlToGlTransaction $refund): bool => $refund->isSatisfied())
            ->map(fn (GlToGlTransaction $refund): string => self::journalOf($refund));

        $disposed = InsuranceReceivableStageLog::query()
            ->where('event', InsuranceReceivable::EVENT_ACCOUNTING_FOLLOW_UP_CLOSED)
            ->whereHas('insuranceReceivable', $loan)
            ->get()
            ->flatMap(fn (InsuranceReceivableStageLog $log): array => array_column($log->metadata['dispositions'] ?? [], 'journal_number'));

        return $refunded->merge($disposed)->filter()->unique()->values()->all();
    }

    private function savingAccount(InsuranceReceivable $receivable): ?string
    {
        $original = trim((string) $receivable->original_saving_account_for_loan_repayment);

        if ($original !== '') {
            return $original;
        }

        $current = trim((string) $receivable->saving_account_for_loan_repayment);

        return $current !== '' && ! $this->operAccount->matches($receivable) ? $current : null;
    }
}
