<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\CkpnWorkpapers\CkpnWorkpaperResource;
use App\Models\CkpnWorkpaper;
use Filament\Widgets\Widget;

class CkpnStatusWidget extends Widget
{
    protected static ?int $sort = 5;

    protected string $view = 'filament.dashboard.ckpn-status';

    public static function canView(): bool
    {
        return CkpnWorkpaperResource::canViewAny();
    }

    protected function getViewData(): array
    {
        $workpaper = CkpnWorkpaperResource::getEloquentQuery()
            ->with('branchOffice')
            ->withCount('adjustments')
            ->latest('period')
            ->latest('id')
            ->first();

        return [
            'workpaper' => $workpaper,
            'statusColor' => match ($workpaper?->status) {
                CkpnWorkpaper::STATUS_APPROVED => 'success',
                CkpnWorkpaper::STATUS_GENERATION_FAILED, CkpnWorkpaper::STATUS_REJECTED => 'danger',
                CkpnWorkpaper::STATUS_SUBMITTED, CkpnWorkpaper::STATUS_RETURNED => 'warning',
                default => 'gray',
            },
            'url' => $workpaper && CkpnWorkpaperResource::canView($workpaper)
                ? CkpnWorkpaperResource::getUrl('view', ['record' => $workpaper])
                : null,
        ];
    }
}
