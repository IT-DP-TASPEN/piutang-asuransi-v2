<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\InsuranceReceivable;
use App\Support\Format\CompactRupiah;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

class InsuranceReceivableStatsWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 3;

    public static function canView(): bool
    {
        return InsuranceReceivableResource::canViewAny();
    }

    protected function getStats(): array
    {
        // Same branch scoping as the receivable list, so nobody sees totals they cannot open.
        $query = fn () => InsuranceReceivableResource::getEloquentQuery();
        $outstanding = $query()->where('remaining_receivable_amount', '>', 0);

        return [
            Stat::make('Outstanding receivable', CompactRupiah::format($total = (clone $outstanding)->sum('remaining_receivable_amount')))
                ->extraAttributes(['title' => 'Rp '.Number::format((float) $total, locale: 'id')])
                ->description(Number::format((clone $outstanding)->count(), locale: 'id').' debtors'),
            Stat::make('In approval', Number::format($query()->whereIn('workflow_status', [
                InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
                InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING,
                InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
            ])->count(), locale: 'id'))
                ->description('Submitted, IT confirmation, accounting validation'),
            Stat::make('Returned / draft', Number::format($query()->whereIn('workflow_status', [
                InsuranceReceivable::WORKFLOW_STATUS_DRAFT,
                InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
            ])->count(), locale: 'id'))
                ->description('Waiting on branch maker'),
            Stat::make('Needs attention', Number::format($query()->whereNotNull('last_error_message')->count(), locale: 'id'))
                ->description('Last RPA / core call failed')
                ->color('danger'),
        ];
    }
}
