<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Services\InsuranceReceivable\PostDeathRefundAssessment;
use App\Support\CoreOutcomeResolution;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accounting closes the follow-up a rejected Accounting Validation opened, with evidence and a disposition for every
 * journal it listed. Journals disposed of here count as settled for the loan, so no later receivable refunds them again.
 */
class CloseAccountingFollowUpAction
{
    public const CAPTURE_DIRECTORY = 'accounting-follow-up-closures';

    public const DISPOSITION_REFUNDED_MANUALLY = 'refunded_manually';

    public const DISPOSITION_NOT_REQUIRED = 'not_required';

    public const INSTALLMENT_RECOVERED = 'recovered';

    public const INSTALLMENT_ABSORBED_BY_BANK = 'absorbed_by_bank';

    public function __construct(
        private readonly InsuranceReceivableStageLogger $stageLogger,
        private readonly PostDeathRefundAssessment $refundAssessment,
    ) {}

    /**
     * @param  list<array{journal_number?: string|null, disposition?: string|null, core_reference?: string|null}>  $dispositions
     * @param  array{disposition?: string|null, core_reference?: string|null}|null  $installmentDisposition
     */
    public function handle(InsuranceReceivable $receivable, User $user, ?string $notes, ?string $capturePath, array $dispositions, bool $nothingOwedConfirmed = false, ?array $installmentDisposition = null): InsuranceReceivable
    {
        if (! $user->can('closeAccountingFollowUp', $receivable)) {
            throw ValidationException::withMessages(['authorization' => 'You are not allowed to close this Accounting follow-up.']);
        }

        if (trim((string) $notes) === '') {
            throw ValidationException::withMessages(['notes' => 'Closing notes are required.']);
        }

        CoreOutcomeResolution::assertCapture($capturePath, self::CAPTURE_DIRECTORY);
        $dispositions = $this->validDispositions($dispositions);

        return DB::transaction(function () use ($receivable, $user, $notes, $capturePath, $dispositions, $nothingOwedConfirmed, $installmentDisposition): InsuranceReceivable {
            $locked = InsuranceReceivable::query()->whereKey($receivable->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->hasOpenAccountingFollowUp()) {
                throw ValidationException::withMessages(['follow_up' => 'This receivable has no open Accounting follow-up.']);
            }

            $opened = $locked->stageLogs()->where('event', InsuranceReceivable::EVENT_ACCOUNTING_FOLLOW_UP_OPENED)->firstOrFail();
            // Journals settled for the loan meanwhile (another receivable's refund or closed follow-up) need nothing more.
            $settled = $this->refundAssessment->settledJournals($locked);
            $missing = self::listedJournals($opened->metadata ?? [])
                ->diff($settled)
                ->diff(array_column($dispositions, 'journal_number'));

            if ($missing->isNotEmpty()) {
                throw ValidationException::withMessages(['dispositions' => 'Record a disposition for journal(s): '.$missing->join(', ').'.']);
            }

            $refundedAgain = collect($dispositions)
                ->where('disposition', self::DISPOSITION_REFUNDED_MANUALLY)
                ->pluck('journal_number')
                ->intersect($settled);

            if ($refundedAgain->isNotEmpty()) {
                throw ValidationException::withMessages(['dispositions' => 'Journal(s) '.$refundedAgain->join(', ').' were already refunded for this loan; do not refund them again.']);
            }

            // Not assessed: the app could not list journals, so "none" must be an explicit statement, not an empty form.
            if (($opened->metadata['assessed'] ?? true) === false && $dispositions === [] && ! $nothingOwedConfirmed) {
                throw ValidationException::withMessages(['dispositions' => 'Refunds were not assessed. Record every journal you refunded or cleared, or confirm that no post-death payment needed one.']);
            }

            // Owner decision D3: the bank's own installment posted from OPER must be accounted for, not just the refunds.
            $installment = ($opened->metadata['installment_repayment'] ?? null) === null
                ? null
                : $this->validInstallmentDisposition($installmentDisposition ?? []);

            $this->stageLogger->log(
                receivable: $locked,
                event: InsuranceReceivable::EVENT_ACCOUNTING_FOLLOW_UP_CLOSED,
                description: $notes,
                metadata: [
                    'opened_stage_log_id' => $opened->id,
                    'dispositions' => $dispositions,
                    'nothing_owed_confirmed' => $nothingOwedConfirmed,
                    'installment_disposition' => $installment,
                    ...CoreOutcomeResolution::capturePayload((string) $capturePath),
                ],
                actor: $user,
            );

            return $locked->refresh();
        });
    }

    /**
     * Journals the opening assessment listed (owed and reconcile items).
     *
     * @param  array<string, mixed>  $metadata
     * @return Collection<int, string>
     */
    public static function listedJournals(array $metadata): Collection
    {
        return collect([...$metadata['owed'] ?? [], ...$metadata['reconcile'] ?? []])
            ->pluck('journal_number')
            ->filter()
            ->unique()
            ->values();
    }

    /**
     * @param  array{disposition?: string|null, core_reference?: string|null}  $row
     * @return array{disposition: string, core_reference: string|null}
     */
    private function validInstallmentDisposition(array $row): array
    {
        $disposition = $row['disposition'] ?? null;
        $reference = trim((string) ($row['core_reference'] ?? ''));

        if (! in_array($disposition, [self::INSTALLMENT_RECOVERED, self::INSTALLMENT_ABSORBED_BY_BANK], true)) {
            throw ValidationException::withMessages(['installment_disposition' => 'Record what happened to the bank installment posted from OPER: recovered in Core or absorbed by the bank.']);
        }

        if ($disposition === self::INSTALLMENT_RECOVERED && $reference === '') {
            throw ValidationException::withMessages(['installment_disposition' => 'Enter the Core reference that recovered the bank installment.']);
        }

        return ['disposition' => $disposition, 'core_reference' => $reference === '' ? null : $reference];
    }

    /**
     * @return list<array{journal_number: string, disposition: string, core_reference: string|null}>
     */
    private function validDispositions(array $dispositions): array
    {
        return collect($dispositions)->map(function (array $row): array {
            $journal = trim((string) ($row['journal_number'] ?? ''));
            $disposition = $row['disposition'] ?? null;
            $reference = trim((string) ($row['core_reference'] ?? ''));

            if ($journal === '' || ! in_array($disposition, [self::DISPOSITION_REFUNDED_MANUALLY, self::DISPOSITION_NOT_REQUIRED], true)) {
                throw ValidationException::withMessages(['dispositions' => 'Each disposition needs a journal number and whether it was refunded manually or is not required.']);
            }

            if ($disposition === self::DISPOSITION_REFUNDED_MANUALLY && $reference === '') {
                throw ValidationException::withMessages(['dispositions' => "Enter the Core reference of the manual refund for journal {$journal}."]);
            }

            return ['journal_number' => $journal, 'disposition' => $disposition, 'core_reference' => $reference === '' ? null : $reference];
        })->values()->all();
    }
}
