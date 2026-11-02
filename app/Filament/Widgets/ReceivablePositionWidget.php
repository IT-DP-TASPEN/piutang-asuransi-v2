<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Support\Dashboard\ReceivableDashboard;
use Filament\Widgets\Widget;

class ReceivablePositionWidget extends Widget
{
    protected static ?int $sort = 4;

    protected string $view = 'filament.dashboard.receivable-position';

    public static function canView(): bool
    {
        return InsuranceReceivableResource::canViewAny();
    }

    protected function getViewData(): array
    {
        return [
            'outstanding' => ReceivableDashboard::outstanding(),
            'aging' => ReceivableDashboard::aging(),
        ];
    }
}
