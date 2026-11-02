<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\InsuranceReceivableStageLog;
use App\Support\Dashboard\ReceivableDashboard;
use Filament\Widgets\Widget;

class RecentActivityWidget extends Widget
{
    protected static ?int $sort = 6;

    protected string $view = 'filament.dashboard.recent-activity';

    public static function canView(): bool
    {
        return InsuranceReceivableResource::canViewAny();
    }

    protected function getViewData(): array
    {
        return [
            'logs' => InsuranceReceivableStageLog::query()
                ->whereIn('insurance_receivable_id', ReceivableDashboard::receivables()->select('insurance_receivables.id'))
                ->with(['insuranceReceivable:id,customer_name,loan_account_number', 'actor:id,name'])
                ->latest('id')
                ->limit(8)
                ->get(),
        ];
    }
}
