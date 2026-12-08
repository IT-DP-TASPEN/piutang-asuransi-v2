<?php

namespace App\Actions\Ckpn;

use App\Models\BranchOffice;
use App\Models\CkpnAdjustment;
use App\Models\CkpnWorkpaper;
use App\Models\CkpnWorkpaperItem;
use App\Models\User;
use App\Support\Access\RoleScope;
use App\Support\Export\SafeXlsxRow;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CKPN is journaled manually in core (the API cannot backdate), so the system only hands
 * accounting one nominative XLSX per cutoff date for the selected branches (Manual Book 7.5).
 */
class ExportCkpnNominativeAction
{
    private const EXPORTABLE_STATUSES = [
        CkpnWorkpaper::STATUS_APPROVED,
    ];

    private const IGNORED_STATUSES = [
        CkpnWorkpaper::STATUS_CANCELLED,
    ];

    private const PENDING_ADJUSTMENT_STATUSES = [
        CkpnAdjustment::STATUS_DRAFT,
        CkpnAdjustment::STATUS_SUBMITTED,
        CkpnAdjustment::STATUS_RETURNED,
    ];

    public static function canExport(User $user): bool
    {
        return $user->can('GenerateExport:CkpnWorkpaper') && RoleScope::canViewAllBranches($user);
    }

    /**
     * Cutoff dates that have at least one approved workpaper, newest first.
     *
     * @return array<string, string>
     */
    public static function periodOptions(): array
    {
        return CkpnWorkpaper::query()
            ->whereIn('status', self::EXPORTABLE_STATUSES)
            ->orderByDesc('period')
            ->pluck('period')
            ->map(fn (mixed $period): string => CkpnWorkpaper::normalizePeriod($period)->toDateString())
            ->unique()
            ->mapWithKeys(fn (string $period): array => [$period => CarbonImmutable::parse($period)->translatedFormat('d M Y')])
            ->all();
    }

    /**
     * @param  array<int|string>  $branchOfficeIds  empty means every branch
     */
    public function handle(string $period, User $user, array $branchOfficeIds = []): StreamedResponse
    {
        if (! self::canExport($user)) {
            throw ValidationException::withMessages([
                'permission' => 'Only central accounting users can download the CKPN nominative.',
            ]);
        }

        $period = CkpnWorkpaper::normalizePeriod($period)->toDateString();
        $branchOfficeIds = array_values(array_filter($branchOfficeIds));
        $workpapers = $this->workpapers($period, $branchOfficeIds);
        $filename = "nominatif-ckpn-{$period}.xlsx";
        $headerBlock = [
            ['Tanggal Valuasi CKPN', $this->dateCell($period)],
            ['Kantor Cabang', $branchOfficeIds === [] ? 'Semua Cabang' : $this->branchList($workpapers, withNames: true)],
            ['Dibuat oleh', $user->name],
            ['Dibuat pada', now()->toDateTimeString()],
        ];

        return response()->streamDownload(function () use ($workpapers, $headerBlock): void {
            $this->writeXlsx($workpapers, $headerBlock, 'php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  list<int|string>  $branchOfficeIds
     * @return Collection<int, CkpnWorkpaper>
     */
    private function workpapers(string $period, array $branchOfficeIds): Collection
    {
        $workpapers = CkpnWorkpaper::query()
            ->with('branchOffice')
            ->whereDate('period', $period)
            ->when($branchOfficeIds !== [], fn ($query) => $query->whereIn('branch_office_id', $branchOfficeIds))
            ->whereNotIn('status', self::IGNORED_STATUSES)
            ->get()
            ->sortBy(fn (CkpnWorkpaper $workpaper): string => (string) $workpaper->branchOffice?->branch_code)
            ->values();

        if ($workpapers->isEmpty()) {
            $this->fail("No CKPN workpaper exists for cutoff date {$period}.");
        }

        // A branch without a workpaper would silently drop out of the journal.
        $missing = BranchOffice::query()
            ->when(
                $branchOfficeIds !== [],
                fn ($query) => $query->whereIn('id', $branchOfficeIds),
                fn ($query) => $query->where('is_active', true)->where('branch_code', '!=', '000'),
            )
            ->whereNotIn('id', $workpapers->pluck('branch_office_id')->filter())
            ->orderBy('branch_code')
            ->pluck('branch_code');

        if ($missing->isNotEmpty()) {
            $this->fail("No CKPN workpaper exists for cutoff date {$period} for: {$missing->join(', ')}.");
        }

        $unfinished = $workpapers->reject(fn (CkpnWorkpaper $workpaper): bool => in_array($workpaper->status, self::EXPORTABLE_STATUSES, true));

        if ($unfinished->isNotEmpty()) {
            $this->fail('All selected CKPN workpapers for this date must be approved first. Not yet approved: '.$this->branchList($unfinished).'.');
        }

        $pending = $workpapers->filter(fn (CkpnWorkpaper $workpaper): bool => $workpaper->adjustments()
            ->whereIn('status', self::PENDING_ADJUSTMENT_STATUSES)
            ->exists());

        if ($pending->isNotEmpty()) {
            $this->fail('CKPN adjustments are still pending for: '.$this->branchList($pending).'.');
        }

        return $workpapers;
    }

    /**
     * @param  Collection<int, CkpnWorkpaper>  $workpapers
     * @param  list<array{0: string, 1: mixed}>  $headerBlock
     */
    private function writeXlsx(Collection $workpapers, array $headerBlock, string $path): void
    {
        $options = new Options;
        $options->DEFAULT_COLUMN_WIDTH = 16;
        $options->setColumnWidth(8, 1);
        $options->setColumnWidth(24, 2, 6, 10);
        $options->setColumnWidth(20, 3, 4, 7, 8, 9, 14, 24);
        $options->setColumnWidth(18, 15, 16, 21, 22, 23);

        $writer = new Writer($options);
        $writer->openToFile($path);

        $writer->getCurrentSheet()->setName('Nominatif CKPN');
        $bold = (new Style)->setFontBold();
        $date = (new Style)->setFormat('yyyy-mm-dd');

        foreach ($headerBlock as [$label, $value]) {
            $writer->addRow(SafeXlsxRow::fromValues([$label, $value], [0 => $bold, 1 => $date]));
        }

        $writer->addRow(Row::fromValues([]));
        $writer->getCurrentSheet()->setSheetView((new SheetView)->setFreezeRow(count($headerBlock) + 3));
        $writer->addRow(Row::fromValues($this->headers(), $this->headerStyle()));

        $styles = $this->columnStyles();
        $number = 0;
        $branch = null;
        $subtotal = $this->emptyTotals();
        $grandTotal = $this->emptyTotals();

        CkpnWorkpaperItem::query()
            ->whereIn('ckpn_workpaper_id', $workpapers->pluck('id'))
            ->orderBy('branch_code')
            ->orderBy('id')
            ->each(function (CkpnWorkpaperItem $item) use ($writer, $styles, &$number, &$branch, &$subtotal, &$grandTotal): void {
                $itemBranch = (string) ($item->branch_code ?? $item->branch_name);

                if ($branch !== null && $itemBranch !== $branch) {
                    $this->addTotalRow($writer, "Subtotal {$branch}", $subtotal);
                    $subtotal = $this->emptyTotals();
                }

                $branch = $itemBranch;
                $writer->addRow(SafeXlsxRow::fromValues($this->rowValues($item, $number++), $styles));

                foreach (['remaining' => $item->remaining_receivable_amount, 'calculated' => $item->calculated_ckpn_amount, 'effective' => $item->effective_ckpn_amount] as $key => $amount) {
                    $subtotal[$key] = $subtotal[$key]->plus((string) $amount);
                    $grandTotal[$key] = $grandTotal[$key]->plus((string) $amount);
                }
            });

        if ($branch !== null) {
            $this->addTotalRow($writer, "Subtotal {$branch}", $subtotal);
        }

        $this->addTotalRow($writer, 'GRAND TOTAL', $grandTotal);

        $writer->addNewSheetAndMakeItCurrent()->setName('Ringkasan per Cabang');
        $writer->getCurrentSheet()->setSheetView((new SheetView)->setFreezeRow(2));
        $writer->addRow(Row::fromValues($this->summaryHeaders(), $this->headerStyle()));
        $money = (new Style)->setFormat('#,##0.00');
        $totals = ['items' => 0, 'remaining' => BigDecimal::zero(), 'ckpn' => BigDecimal::zero(), 'previous' => BigDecimal::zero()];

        foreach ($workpapers as $workpaper) {
            $ckpn = BigDecimal::of((string) ($workpaper->total_effective_ckpn_amount ?? '0'));
            $previous = BigDecimal::of((string) ($this->previousWorkpaper($workpaper)?->total_effective_ckpn_amount ?? '0'));
            $remaining = BigDecimal::of((string) $workpaper->items()->sum('remaining_receivable_amount'));
            $items = $workpaper->items()->count();

            $writer->addRow(SafeXlsxRow::fromValues([
                $workpaper->branchOffice?->branch_code,
                $workpaper->branchOffice?->branch_name,
                $items,
                $this->money($remaining),
                $this->money($previous),
                $this->money($ckpn),
                $this->money($ckpn->minus($previous)),
            ], [3 => $money, 4 => $money, 5 => $money, 6 => $money]));

            $totals['items'] += $items;
            $totals['remaining'] = $totals['remaining']->plus($remaining);
            $totals['ckpn'] = $totals['ckpn']->plus($ckpn);
            $totals['previous'] = $totals['previous']->plus($previous);
        }

        $writer->addRow(Row::fromValuesWithStyles([
            'TOTAL',
            null,
            $totals['items'],
            $this->money($totals['remaining']),
            $this->money($totals['previous']),
            $this->money($totals['ckpn']),
            $this->money($totals['ckpn']->minus($totals['previous'])),
        ], (new Style)->setFontBold(), [3 => $money, 4 => $money, 5 => $money, 6 => $money]));

        $writer->close();
    }

    /**
     * @return array{remaining: BigDecimal, calculated: BigDecimal, effective: BigDecimal}
     */
    private function emptyTotals(): array
    {
        return ['remaining' => BigDecimal::zero(), 'calculated' => BigDecimal::zero(), 'effective' => BigDecimal::zero()];
    }

    /**
     * @param  array{remaining: BigDecimal, calculated: BigDecimal, effective: BigDecimal}  $totals
     */
    private function addTotalRow(Writer $writer, string $label, array $totals): void
    {
        $values = array_fill(0, count($this->headers()), null);
        $values[1] = $label;
        $values[15] = $this->money($totals['remaining']);
        $values[20] = $this->money($totals['calculated']);
        $values[22] = $this->money($totals['effective']);
        $money = (new Style)->setFontBold()->setFormat('#,##0.00');

        $writer->addRow(SafeXlsxRow::fromValues($values, [1 => (new Style)->setFontBold(), 15 => $money, 20 => $money, 22 => $money]));
    }

    /**
     * Latest earlier approved workpaper of the same branch: the balance the manual journal moves from.
     */
    private function previousWorkpaper(CkpnWorkpaper $workpaper): ?CkpnWorkpaper
    {
        return CkpnWorkpaper::query()
            ->where('branch_scope_key', $workpaper->branchScopeKey())
            ->where('period', '<', CkpnWorkpaper::normalizePeriod($workpaper->period)->toDateString())
            ->whereIn('status', self::EXPORTABLE_STATUSES)
            ->orderByDesc('period')
            ->first();
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        return [
            'No',
            'Kantor Cabang',
            'Jenis Piutang / Source',
            'Nomor Klaim / Registrasi',
            'CIF',
            'Nama Debitur / Tertanggung',
            'No Rekening Kredit',
            'No Rekening Alternatif',
            'Nomor Polis / Sertifikat',
            'Perusahaan Asuransi',
            'Tanggal Meninggal',
            'Tanggal Piutang Terbentuk',
            'Usia Piutang (bulan)',
            'Status Klaim',
            'Nominal Piutang',
            'Saldo Piutang',
            'Bobot SLA %',
            'Bobot Status Klaim %',
            'Bobot Usia Piutang %',
            'Persentase CKPN %',
            'Nilai CKPN',
            'Adjustment Delta',
            'CKPN Efektif',
            'Catatan Adjustment',
        ];
    }

    /**
     * @return list<string>
     */
    private function summaryHeaders(): array
    {
        return [
            'Kode Cabang',
            'Nama Cabang',
            'Jumlah Debitur',
            'Sisa Piutang',
            'CKPN Periode Sebelumnya',
            'CKPN Efektif',
            'Selisih (Dijurnal)',
        ];
    }

    /**
     * @return list<bool|DateTimeInterface|float|int|string|null>
     */
    private function rowValues(CkpnWorkpaperItem $item, int $index): array
    {
        $snapshot = $item->snapshot ?? [];

        return [
            $index + 1,
            $item->branch_code ?? $item->branch_name,
            $snapshot['source'] ?? $item->source_label,
            // Claim and policy numbers arrive in Phase 4; until then the snapshot has none.
            $this->filledString($snapshot['claim_number'] ?? null) ?? '-',
            $item->cif_no,
            $item->customer_name,
            $item->loan_account_number,
            $this->alternateAccountNumber($snapshot),
            $this->filledString($snapshot['policy_number'] ?? null) ?? '-',
            $item->insurance_company_name,
            $this->dateCell($snapshot['date_of_death'] ?? null),
            $this->dateCell($item->receivable_formation_date),
            $item->age_months,
            $item->claim_status_name,
            $this->decimalCell($item->receivable_amount),
            $this->decimalCell($item->remaining_receivable_amount),
            $this->percentCell($item->insurance_company_weight),
            $this->percentCell($item->claim_status_weight),
            $this->percentCell($item->age_weight),
            $this->percentCell($item->calculated_ckpn_rate),
            $this->decimalCell($item->calculated_ckpn_amount),
            $this->decimalCell($this->adjustmentDelta($item, $snapshot)),
            $this->decimalCell($item->effective_ckpn_amount),
            $item->adjustment_reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function alternateAccountNumber(array $snapshot): ?string
    {
        return $this->filledString($snapshot['loan_alt_account_number'] ?? null)
            ?? $this->filledString($snapshot['alt_number'] ?? null)
            ?? $this->filledString($snapshot['alternate_account_number'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function adjustmentDelta(CkpnWorkpaperItem $item, array $snapshot): string
    {
        $storedDelta = $snapshot['adjustment_delta'] ?? $snapshot['adjustment_delta_amount'] ?? $item->getAttribute('adjustment_delta');

        if ($storedDelta !== null && $storedDelta !== '') {
            return (string) BigDecimal::of((string) $storedDelta)->toScale(2, RoundingMode::HalfUp);
        }

        return (string) BigDecimal::of((string) $item->effective_ckpn_amount)
            ->minus((string) $item->calculated_ckpn_amount)
            ->toScale(2, RoundingMode::HalfUp);
    }

    private function money(BigDecimal $value): float
    {
        return $value->toScale(2, RoundingMode::HalfUp)->toFloat();
    }

    private function decimalCell(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp)->toFloat();
    }

    private function percentCell(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return BigDecimal::of((string) $value)
            ->dividedBy('100', 8, RoundingMode::HalfUp)
            ->toFloat();
    }

    private function dateCell(mixed $value): ?DateTimeInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value;
        }

        return CarbonImmutable::parse((string) $value)->startOfDay();
    }

    private function filledString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    /**
     * @param  Collection<int, CkpnWorkpaper>  $workpapers
     */
    private function branchList(Collection $workpapers, bool $withNames = false): string
    {
        return $workpapers
            ->map(fn (CkpnWorkpaper $workpaper): string => $withNames && $workpaper->branchOffice
                ? "{$workpaper->branchOffice->branch_code} - {$workpaper->branchOffice->branch_name}"
                : $workpaper->branchOffice?->branch_code ?? CkpnWorkpaper::BRANCH_SCOPE_CENTRAL)
            ->join(', ');
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['period' => $message]);
    }

    private function headerStyle(): Style
    {
        return (new Style)
            ->setFontBold()
            ->setShouldWrapText()
            ->setCellAlignment(CellAlignment::CENTER);
    }

    /**
     * @return array<int, Style>
     */
    private function columnStyles(): array
    {
        $date = (new Style)->setFormat('yyyy-mm-dd');
        $money = (new Style)->setFormat('#,##0.00');
        $percent = (new Style)->setFormat('0.0000%');

        return [
            10 => $date,
            11 => $date,
            14 => $money,
            15 => $money,
            16 => $percent,
            17 => $percent,
            18 => $percent,
            19 => $percent,
            20 => $money,
            21 => $money,
            22 => $money,
        ];
    }
}
