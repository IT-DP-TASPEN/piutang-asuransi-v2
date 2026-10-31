<?php

namespace App\Filament\Widgets;

use App\Models\ApiIntegrationLog;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

class ItStatsWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->hasAnyRole(['it_user', 'super_admin']);
    }

    protected function getStats(): array
    {
        $collectability = InsuranceReceivable::query()
            ->where('workflow_status', InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING)
            ->count();
        $failing = InsuranceReceivable::query()->whereNotNull('last_error_message')->count();
        $apiFailures = ApiIntegrationLog::query()
            ->where('is_success', false)
            ->where('requested_at', '>=', now()->subDay())
            ->selectRaw('service_name, count(*) as total')
            ->groupBy('service_name')
            ->pluck('total', 'service_name');

        return [
            Stat::make('Collectability confirmation', Number::format($collectability, locale: 'id'))
                ->description('Waiting for IT to confirm kolek 5 and OPER account'),
            Stat::make('Receivables with errors', Number::format($failing, locale: 'id'))
                ->description('Last RPA / core call failed')
                ->color($failing > 0 ? 'danger' : 'success'),
            Stat::make('API failures (24h)', Number::format($apiFailures->sum(), locale: 'id'))
                ->description($apiFailures->isEmpty()
                    ? 'All integrations healthy'
                    : $apiFailures->map(fn (int $total, string $service): string => "{$service}: {$total}")->implode(' · '))
                ->color($apiFailures->isEmpty() ? 'success' : 'danger'),
        ];
    }
}
