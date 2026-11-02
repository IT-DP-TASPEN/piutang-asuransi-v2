<?php

namespace App\Console\Commands;

use App\Models\BranchOffice;
use App\Models\ClaimStatus;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ImportPreGoLiveInsuranceReceivables extends Command
{
    protected $signature = 'insurance-receivables:import-legacy {path=mewgrazie3.csv : CSV path}';

    protected $description = 'Import pre-go-live insurance receivables from CSV';

    private const REQUIRED_HEADERS = [
        'customer_name',
        'loan_account_number',
        'loan_alt_account_number',
        'loan_outstanding',
        'insurance_company',
        'date_of_death',
        'receivable_formation_date',
        'original_receivable_amount',
        'remaining_receivable_amount',
        'claim_status',
        'branch_office',
    ];

    public function handle(): int
    {
        $path = $this->resolvePath((string) $this->argument('path'));

        if (! is_file($path)) {
            $this->log('error', "CSV file not found: {$path}");

            return self::FAILURE;
        }

        $this->log('info', "Import started: {$path}");

        try {
            $count = DB::transaction(fn (): int => $this->import($path));
        } catch (Throwable $exception) {
            $this->log('error', $exception->getMessage());
            $this->log('error', 'Import failed; every row was rolled back.');

            return self::FAILURE;
        }

        $this->log('info', "Imported {$count} pre-go-live insurance receivable(s).");

        return self::SUCCESS;
    }

    private function import(string $path): int
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException("Cannot open CSV file: {$path}");
        }

        try {
            $headers = $this->readHeaders($handle);
            $count = 0;
            $line = 1;

            while (($row = fgetcsv($handle, 0, ';', '"', '\\')) !== false) {
                $line++;

                if ($this->isBlankRow($row)) {
                    continue;
                }

                if (count($row) !== count($headers)) {
                    throw new RuntimeException("Line {$line}: column count does not match header count.");
                }

                $this->createReceivable($line, array_combine($headers, array_map($this->cleanValue(...), $row)));
                $count++;
            }

            return $count;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @return array<int, string>
     */
    private function readHeaders(mixed $handle): array
    {
        $headers = fgetcsv($handle, 0, ';', '"', '\\');

        if ($headers === false) {
            throw new RuntimeException('CSV file is empty.');
        }

        $headers = array_map($this->normalizeHeader(...), $headers);
        $missing = array_diff(self::REQUIRED_HEADERS, $headers);

        if ($missing !== []) {
            throw new RuntimeException('Missing CSV headers: '.implode(', ', $missing));
        }

        if (count($headers) !== count(array_unique($headers))) {
            throw new RuntimeException('CSV headers must be unique.');
        }

        return $headers;
    }

    /**
     * @param  array<int, string|null>  $row
     */
    private function isBlankRow(array $row): bool
    {
        return collect($row)->every(fn (?string $value): bool => $this->cleanValue($value) === '');
    }

    /**
     * @param  array<string, string>  $row
     */
    private function createReceivable(int $line, array $row): void
    {
        $branchOffice = $this->branchOffice($line, $row['branch_office']);
        $loan = $this->loanData($line, $row);
        $receivableAmount = $this->nominal($line, 'original_receivable_amount', $row['original_receivable_amount']);
        $remainingAmount = $this->optionalNominal($line, 'remaining_receivable_amount', $row['remaining_receivable_amount'])
            ?? $receivableAmount;

        $receivable = InsuranceReceivable::create([
            'origin_type' => InsuranceReceivable::ORIGIN_TYPE_LEGACY,
            'customer_name' => $row['customer_name'],
            ...$loan,
            'branch_office_id' => $branchOffice->id,
            'branch_code' => $branchOffice->branch_code,
            'loan_outstanding' => $this->nominal($line, 'loan_outstanding', $row['loan_outstanding']),
            'insurance_company_id' => $this->nameId($line, InsuranceCompany::class, 'insurance company', $row['insurance_company']),
            'date_of_death' => $this->blankToNull($row['date_of_death']),
            'receivable_formation_date' => $this->blankToNull($row['receivable_formation_date'])
                ?? $this->blankToNull($row['date_of_death']),
            'receivable_amount' => $receivableAmount,
            'remaining_receivable_amount' => $remainingAmount,
            'claim_status_id' => $this->nameId($line, ClaimStatus::class, 'claim status', $row['claim_status']),
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'system_status' => InsuranceReceivable::SYSTEM_STATUS_LEGACY_IMPORTED,
        ]);

        if ($receivable->saving_account_for_loan_repayment === null) {
            $this->log('warning', "Line {$line}: no autodebit saving account found for {$receivable->loan_account_number}.");
        }
    }

    /**
     * The CSV repeats one identifier in both account columns: a Fincloud account (16 digits) or an
     * MSO number (10 digits once dots are dropped). The real account/alt pair and every field the
     * CSV lacks come from DWH for Fincloud loans and from MSO for loans that never migrated.
     *
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    private function loanData(int $line, array $row): array
    {
        $digits = str_replace('.', '', $row['loan_account_number'] ?: $row['loan_alt_account_number']);

        if ($digits === '') {
            throw new RuntimeException("Line {$line}: loan account number is required.");
        }

        if (preg_match('/^\d{10}$/', $digits) !== 1) {
            $loan = $this->dwhLoan('account_no', $digits)
                ?? throw new RuntimeException("Line {$line}: loan not found in DWH by account_no: {$digits}");
            $this->log('info', "Line {$line}: {$digits} -> Fincloud {$loan->account_no} (DWH).");

            return $this->fromDwh($line, $loan);
        }

        $msoAccount = $this->msoAccount($line, $digits, $row);
        $migrated = $this->dwhLoan('alt_no', str_replace('.', '', $msoAccount));

        if ($migrated === null) {
            $this->log('info', "Line {$line}: {$digits} -> MSO {$msoAccount}, not migrated (MSO).");

            return $this->fromMso($line, $msoAccount, $this->dayBeforeDeath($line, $row));
        }

        $this->log('info', "Line {$line}: {$digits} -> MSO {$msoAccount}, migrated to Fincloud {$migrated->account_no} (DWH).");

        return $this->fromDwh($line, $migrated);
    }

    /**
     * A 10-digit number can be one loan's MSO account and another loan's kre_alternatif; the loan
     * whose balance the day before death equals the CSV outstanding is the receivable's loan.
     *
     * @param  array<string, string>  $row
     */
    private function msoAccount(int $line, string $digits, array $row): string
    {
        $dotted = substr($digits, 0, 2).'.'.substr($digits, 2, 3).'.'.substr($digits, 5);
        $accounts = DB::connection('mso')
            ->table('data_kredit_master')
            ->where('kre_rekening', $dotted)
            ->orWhere('kre_alternatif', $dotted)
            ->distinct()
            ->pluck('kre_rekening');

        if ($accounts->isEmpty()) {
            throw new RuntimeException("Line {$line}: loan not found in MSO: {$dotted}");
        }

        if ($accounts->count() === 1) {
            return $accounts->first();
        }

        $date = $this->dayBeforeDeath($line, $row);
        $outstanding = $this->nominal($line, 'loan_outstanding', $row['loan_outstanding']);
        $balances = $accounts->mapWithKeys(fn (string $account): array => [
            $account => BigDecimal::of((string) DB::connection('mso')->selectOne('SELECT HitungKreditBakiDebet(?, ?) AS baki', [$account, $date])->baki),
        ]);
        $matches = $balances->filter(fn (BigDecimal $baki): bool => $baki->isEqualTo($outstanding));

        $rule = 'balance equals CSV outstanding';

        if ($matches->isEmpty()) {
            $matches = $balances->filter(fn (BigDecimal $baki): bool => $baki->isPositive());
            $rule = 'only loan with a balance';
        }

        if ($matches->count() !== 1) {
            throw new RuntimeException("Line {$line}: more than one MSO loan matches {$dotted}: ".$accounts->implode(', '));
        }

        $picked = (string) $matches->keys()->first();
        $candidates = $balances->map(fn (BigDecimal $baki, string $account): string => "{$account}={$baki}")->implode(', ');
        $this->log('warning', "Line {$line}: {$dotted} matches {$accounts->count()} MSO loans on {$date} ({$candidates}); picked {$picked} ({$rule}).");

        return $picked;
    }

    private function dwhLoan(string $column, string $value): ?object
    {
        return DB::connection('dwh')
            ->table('fincloud_loan_details')
            ->where($column, $value)
            ->first(['account_no', 'alt_no', 'cif_no', 'product_id', 'product_code', 'credit_limit', 'collectability_bi', 'dpd', 'installment_payment_account']);
    }

    /**
     * @return array<string, mixed>
     */
    private function fromDwh(int $line, object $loan): array
    {
        $eod = DB::connection('dwh')
            ->table('fincloud_eod_detail_outstanding_rekening_pinjaman')
            ->where('no_rekening', $loan->account_no)
            ->orderByDesc('as_of_date')
            ->first(['no_cif_alt', 'produk', 'periode_mulai', 'periode_akhir']);

        if ($eod === null) {
            throw new RuntimeException("Line {$line}: loan outstanding detail not found in DWH: {$loan->account_no}");
        }

        return [
            'loan_account_number' => $loan->account_no,
            'alt_number' => $this->blankToNull(trim((string) $loan->alt_no)),
            'cif_no' => $this->blankToNull(trim((string) $loan->cif_no)),
            'cif_no_alt' => $this->blankToNull(trim((string) $eod->no_cif_alt)),
            'credit_limit' => $loan->credit_limit,
            'collectability' => $loan->collectability_bi === null ? null : (string) $loan->collectability_bi,
            'dpd' => $loan->dpd,
            'product_id' => $this->blankToNull(trim((string) $loan->product_code)),
            // "301 - Kredit Pegawai Aktif" / "301-Kredit Pegawai Aktif"
            'product_name' => $this->labelPart($loan->product_id) ?? $this->labelPart($eod->produk),
            // "1000010000000189 - DEBTOR NAME"
            'saving_account_for_loan_repayment' => $this->blankToNull(trim(explode(' - ', (string) $loan->installment_payment_account)[0])),
            'start_period' => $this->dwhDate($line, 'periode_mulai', $eod->periode_mulai),
            'end_period' => $this->dwhDate($line, 'periode_akhir', $eod->periode_akhir),
        ];
    }

    /**
     * Loans that never reached Fincloud; collectability and DPD are as of the day before death.
     *
     * @return array<string, mixed>
     */
    private function fromMso(int $line, string $account, string $date): array
    {
        $loan = DB::connection('mso')->selectOne(
            'SELECT m.kre_rekening, m.kre_alternatif, m.kre_nasabah, m.kre_produk, p.produk_nama, m.kre_plafon1,
                m.kre_tabungan, m.kre_tgl_realisasi, m.kre_tgl_jthtempo,
                GetKreditKolnum(GetKreditKolek(m.kre_rekening, ?)) AS kolek,
                HitungKreditTunggakHari(m.kre_rekening, ?) AS dpd
            FROM data_kredit_master m
            LEFT JOIN data_kredit_produk p ON p.produk_kode = m.kre_produk
            WHERE m.kre_rekening = ?',
            [$date, $date, $account],
        ) ?? throw new RuntimeException("Line {$line}: loan not found in MSO: {$account}");
        $cifAlt = $this->blankToNull(str_replace('.', '', trim((string) $loan->kre_nasabah)));
        $cif = $cifAlt === null ? null : DB::connection('dwh')->table('fincloud_cifs')->where('alt_no', $cifAlt)->value('cif_no');

        if ($cif === null) {
            $this->log('warning', "Line {$line}: MSO CIF {$cifAlt} has no Fincloud CIF; keeping the MSO CIF.");
        }

        $msoSaving = $this->blankToNull(str_replace('.', '', trim((string) $loan->kre_tabungan)));
        // The AGF (autodebit) saving account migrated to Fincloud; record its Fincloud number.
        $saving = $msoSaving === null ? null : DB::connection('dwh')->table('fincloud_saving_details')->where('alt_no', $msoSaving)->value('account_no');

        if ($msoSaving !== null && $saving === null) {
            $this->log('warning', "Line {$line}: MSO saving account {$msoSaving} not found in DWH; keeping the MSO number.");
        }

        return [
            'loan_account_number' => str_replace('.', '', $loan->kre_rekening),
            'alt_number' => $this->blankToNull(trim((string) $loan->kre_alternatif)),
            // Debtors never onboarded to Fincloud keep their MSO CIF.
            'cif_no' => $cif ?? $cifAlt,
            'cif_no_alt' => $cifAlt,
            'credit_limit' => $loan->kre_plafon1,
            'collectability' => $this->blankToNull(trim((string) $loan->kolek)),
            'dpd' => $loan->dpd === null ? null : (int) $loan->dpd,
            'product_id' => $this->blankToNull(trim((string) $loan->kre_produk)),
            'product_name' => $this->blankToNull(trim((string) $loan->produk_nama)),
            'saving_account_for_loan_repayment' => $saving ?? $msoSaving,
            'start_period' => $this->msoDate($loan->kre_tgl_realisasi),
            'end_period' => $this->msoDate($loan->kre_tgl_jthtempo),
        ];
    }

    /**
     * @param  array<string, string>  $row
     */
    private function dayBeforeDeath(int $line, array $row): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $row['date_of_death']);

        if ($date === false || $date->format('Y-m-d') !== $row['date_of_death']) {
            throw new RuntimeException("Line {$line}: date_of_death (YYYY-MM-DD) is required to look up MSO loans.");
        }

        return $date->modify('-1 day')->format('Y-m-d');
    }

    private function msoDate(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || str_starts_with($value, '0000-00-00') ? null : substr($value, 0, 10);
    }

    private function labelPart(mixed $value): ?string
    {
        $parts = preg_split('/\s*-\s*/', trim((string) $value), 2);

        return $this->blankToNull(trim($parts[1] ?? ''));
    }

    private function dwhDate(int $line, string $field, mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!d/m/Y', $value);

        if ($date === false || $date->format('d/m/Y') !== $value) {
            throw new RuntimeException("Line {$line}: invalid DWH {$field}: {$value}");
        }

        return $date->format('Y-m-d');
    }

    private function branchOffice(int $line, string $branchCode): BranchOffice
    {
        if ($branchCode === '') {
            throw new RuntimeException("Line {$line}: branch office is required.");
        }

        $branchOffice = BranchOffice::query()
            ->where('branch_code', $branchCode)
            ->first();

        if (! $branchOffice instanceof BranchOffice) {
            throw new RuntimeException("Line {$line}: branch office not found: {$branchCode}");
        }

        return $branchOffice;
    }

    /**
     * @param  class-string<InsuranceCompany|ClaimStatus>  $model
     */
    private function nameId(int $line, string $model, string $label, string $name): int
    {
        if ($name === '') {
            throw new RuntimeException("Line {$line}: {$label} is required.");
        }

        $id = $model::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($name)])
            ->value('id');

        if ($id === null) {
            throw new RuntimeException("Line {$line}: {$label} not found: {$name}");
        }

        return (int) $id;
    }

    /**
     * Indonesian format: dots group thousands, a comma starts at most two decimals ("51.851.851,85").
     */
    private function nominal(int $line, string $field, string $value): string
    {
        $value = str_replace('.', '', trim($value));

        if ($value === '' || ! preg_match('/^-?\d+(,\d{1,2})?$/', $value)) {
            throw new RuntimeException("Line {$line}: {$field} must be a nominal number.");
        }

        return str_replace(',', '.', $value);
    }

    private function optionalNominal(int $line, string $field, string $value): ?string
    {
        return trim($value) === '' ? null : $this->nominal($line, $field, $value);
    }

    private function cleanValue(?string $value): string
    {
        return trim((string) $value);
    }

    private function normalizeHeader(?string $header): string
    {
        return trim(str_replace("\xEF\xBB\xBF", '', (string) $header));
    }

    private function blankToNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private function log(string $level, string $message): void
    {
        Log::channel('legacy_import')->log($level, $message);

        match ($level) {
            'error' => $this->error($message),
            'warning' => $this->warn($message),
            default => $this->line($message),
        };
    }

    private function resolvePath(string $path): string
    {
        return is_file($path) ? $path : base_path($path);
    }
}
