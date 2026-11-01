<?php

namespace App\Actions\Ckpn;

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
 * accounting one nominative XLSX per cutoff date covering every branch.
 */
class ExportCkpnNominativeAction
{
    private const EXPORTABLE_STATUSES = [
        CkpnWorkpaper::STATUS_APPROVED,
    ];

    private const IGNORED_STATUSES = [
        CkpnWorkpaper::STATUS_REJECTED,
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

    public function handle(string $period, User $user): StreamedResponse
    {
        if (! self::canExport($user)) {
            throw ValidationException::withMessages([
                'permission' => 'Only central accounting users can download the CKPN nominative.',
            ]);
        }

        $period = CkpnWorkpaper::normalizePeriod($period)->toDateString();
        $workpapers = $this->workpapers($period);
        $filename = "nominatif-ckpn-{$period}.xlsx";

        return response()->streamDownload(function () use ($workpapers): void {
            $this->writeXlsx($workpapers, 'php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @return Collection<int, CkpnWorkpaper>
     */
    private function workpapers(string $period): Collection
    {
        $workpapers = CkpnWorkpaper::query()
            ->with('branchOffice')
            ->whereDate('period', $period)
            ->whereNotIn('status', self::IGNORED_STATUSES)
            ->get()
            ->sortBy(fn (CkpnWorkpaper $workpaper): string => (string) $workpaper->branchOffice?->branch_code)
            ->values();

        if ($workpapers->isEmpty()) {
            $this->fail("No CKPN workpaper exists for cutoff date {$period}.");
        }

        $unfinished = $workpapers->reject(fn (CkpnWorkpaper $workpaper): bool => in_array($workpaper->status, self::EXPORTABLE_STATUSES, true));

        if ($unfinished->isNotEmpty()) {
            $this->fail('All CKPN workpapers for this date must be approved first. Not yet approved: '.$this->branchList($unfinished).'.');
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
     */
    private function writeXlsx(Collection $workpapers, string $path): void
    {
        $options = new Options;
        $options->DEFAULT_COLUMN_WIDTH = 16;
        $options->setColumnWidth(8, 1);
        $options->setColumnWidth(14, 2, 3, 4);
        $options->setColumnWidth(24, 5, 6, 7, 8, 11, 21);
        $options->setColumnWidth(18, 9, 10, 12);
        $options->setColumnWidth(20, 13, 18, 19, 20);
        $options->setColumnWidth(16, 14, 15, 16, 17);

        $writer = new Writer($options);
        $writer->openToFile($path);

        $writer->getCurrentSheet()->setName('Nominatif CKPN');
        $writer->getCurrentSheet()->setSheetView((new SheetView)->setFreezeRow(2));
        $writer->addRow(Row::fromValues($this->headers(), $this->headerStyle()));

        $styles = $this->columnStyles();
        $number = 0;

        CkpnWorkpaperItem::query()
            ->whereIn('ckpn_workpaper_id', $workpapers->pluck('id'))
            ->orderBy('branch_code')
            ->orderBy('id')
            ->each(function (CkpnWorkpaperItem $item) use ($writer, $styles, &$number): void {
                $writer->addRow(SafeXlsxRow::fromValues($this->rowValues($item, $number++), $styles));
            });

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
            'Cabang',
            'Jenis Piutang / Source',
            'CIF',
            'Nama Debitur',
            'No Rekening Kredit',
            'No Rekening Alternatif',
            'Perusahaan Asuransi',
            'Tanggal Meninggal',
            'Tanggal Pembentukan Piutang',
            'Status Klaim',
            'Keterangan Status Klaim',
            'Umur Piutang',
            'Nominal Piutang',
            'Sisa Piutang',
            'Faktor Asuransi',
            'Faktor Umur Piutang',
            'Faktor Status Klaim Digunakan',
            'Bobot CKPN',
            'Calculated CKPN',
            'Adjustment Delta',
            'Effective CKPN',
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
            $item->cif_no,
            $item->customer_name,
            $item->loan_account_number,
            $this->alternateAccountNumber($snapshot),
            $item->insurance_company_name,
            $this->dateCell($snapshot['date_of_death'] ?? null),
            $this->dateCell($item->receivable_formation_date),
            $item->claim_status_name,
            $item->claim_status_keterangan,
            $item->age_days,
            $this->decimalCell($item->receivable_amount),
            $this->decimalCell($item->remaining_receivable_amount),
            $this->percentCell($item->insurance_company_weight),
            $this->percentCell($item->age_weight),
            $this->percentCell($item->claim_status_weight),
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
    private function branchList(Collection $workpapers): string
    {
        return $workpapers
            ->map(fn (CkpnWorkpaper $workpaper): string => $workpaper->branchOffice?->branch_code ?? CkpnWorkpaper::BRANCH_SCOPE_CENTRAL)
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
            8 => $date,
            9 => $date,
            12 => $money,
            13 => $percent,
            14 => $percent,
            15 => $percent,
            16 => $percent,
            17 => $money,
            18 => $money,
            19 => $money,
        ];
    }
}
