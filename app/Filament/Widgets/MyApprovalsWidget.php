<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ApprovalQueues\ApprovalQueueResource;
use App\Models\ApprovalRequest;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

class MyApprovalsWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return ApprovalQueueResource::canViewAny();
    }

    protected function getStats(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $url = ApprovalQueueResource::getUrl('index');
        $waiting = ApprovalQueueResource::scopeToMyPending(ApprovalQueueResource::getEloquentQuery(), $user)
            ->reorder()
            ->selectRaw('workflow_code, count(*) as total')
            ->groupBy('workflow_code')
            ->pluck('total', 'workflow_code');
        $labels = ApprovalQueueResource::workflowOptions();
        $inProgress = ApprovalQueueResource::getEloquentQuery()
            ->where('submitted_by', $user->id)
            ->where('status', ApprovalRequest::STATUS_SUBMITTED)
            ->count();

        return [
            Stat::make('Waiting for your approval', Number::format($waiting->sum(), locale: 'id'))
                ->description($waiting->isEmpty()
                    ? 'Nothing to act on'
                    : $waiting->map(fn (int $total, string $code): string => ($labels[$code] ?? $code).": {$total}")->implode(' · '))
                ->color($waiting->isEmpty() ? 'success' : 'warning')
                ->url($url),
            Stat::make('My requests in progress', Number::format($inProgress, locale: 'id'))
                ->description('Submitted by you, still in approval')
                ->url($url.'?tab=my_requests'),
        ];
    }
}
