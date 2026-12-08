<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\User;
use App\Support\Export\SafeXlsxRow;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Monitoring reports (Manual Book 8.3): the rows and columns the user sees on the list, as XLSX.
 * The query already carries the resource's branch scope, the active tab and the filters.
 */
class ExportInsuranceReceivableReportAction
{
    /**
     * @param  array<Column>  $columns
     * @param  list<string>  $filters
     */
    public function handle(string $reportName, Builder $query, array $columns, array $filters, User $user): StreamedResponse
    {
        $headerBlock = [
            ['Laporan', $reportName],
            ['Filter', $filters === [] ? '-' : implode('; ', $filters)],
            ['Dibuat oleh', $user->name],
            ['Dibuat pada', now()->toDateTimeString()],
        ];

        return response()->streamDownload(function () use ($headerBlock, $query, $columns): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $bold = (new Style)->setFontBold();
            $date = (new Style)->setFormat('yyyy-mm-dd');
            $dateTime = (new Style)->setFormat('yyyy-mm-dd hh:mm');
            $styles = array_map(fn (Column $column): ?Style => match (true) {
                ! $column instanceof TextColumn => null,
                $column->isDateTime() => $dateTime,
                $column->isDate() => $date,
                default => null,
            }, array_values($columns));

            foreach ($headerBlock as $row) {
                $writer->addRow(SafeXlsxRow::fromValues($row, [0 => $bold]));
            }

            $writer->addRow(Row::fromValues([]));
            $writer->addRow(SafeXlsxRow::fromValues(array_map(fn (Column $column): string => (string) $column->getLabel(), array_values($columns)), array_fill(0, count($columns), $bold)));

            foreach ($query->lazy(500) as $record) {
                $writer->addRow(SafeXlsxRow::fromValues(
                    array_map(fn (Column $column): mixed => $this->cell($column, $record), array_values($columns)),
                    array_filter($styles),
                ));
            }

            $writer->close();
        }, str($reportName)->slug()->append('-', now()->format('Ymd-His'), '.xlsx')->toString(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function cell(Column $column, Model $record): mixed
    {
        $state = $column->record($record)->getState();

        if (blank($state)) {
            return null;
        }

        if ($column instanceof TextColumn && ($column->isDate() || $column->isDateTime())) {
            return $state instanceof DateTimeInterface ? $state : CarbonImmutable::parse($state);
        }

        if ($column instanceof TextColumn && ($column->isMoney() || $column->isNumeric())) {
            return (float) $state;
        }

        if (is_int($state)) {
            return $state;
        }

        $text = (string) $column->formatState($state);

        return $column instanceof TextColumn && $column->isHtml($state, $record) ? strip_tags($text) : $text;
    }
}
