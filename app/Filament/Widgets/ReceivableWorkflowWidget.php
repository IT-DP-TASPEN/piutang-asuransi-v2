<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\InsuranceReceivable;
use App\Support\Dashboard\ReceivableDashboard;
use Filament\Widgets\Widget;

class ReceivableWorkflowWidget extends Widget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.dashboard.receivable-workflow';

    public static function canView(): bool
    {
        return InsuranceReceivableResource::canViewAny();
    }

    protected function getViewData(): array
    {
        $statuses = ReceivableDashboard::statusCounts();

        return [
            'stages' => ReceivableDashboard::pipeline(),
            'earlyTermination' => collect(ReceivableDashboard::EARLY_TERMINATION_STATUSES)
                ->filter(fn (string $status): bool => ($statuses[$status] ?? 0) > 0)
                ->map(fn (string $status): array => [
                    'label' => InsuranceReceivable::workflowStatusOptions()[$status],
                    'count' => $statuses[$status],
                    'url' => ReceivableDashboard::listUrl($status),
                ])
                ->values()
                ->all(),
        ];
    }
}
