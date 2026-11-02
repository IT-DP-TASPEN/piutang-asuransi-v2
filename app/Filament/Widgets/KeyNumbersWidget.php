<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\ReceivablePayment;
use App\Models\User;
use App\Support\Dashboard\ReceivableDashboard;
use Filament\Widgets\Widget;

class KeyNumbersWidget extends Widget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.dashboard.key-numbers';

    public static function canView(): bool
    {
        return InsuranceReceivableResource::canViewAny();
    }

    /**
     * Payments are not branch-scoped, so they stay limited to the roles that saw them before.
     */
    public static function canViewPayments(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->hasAnyRole(['accounting_maker', 'accounting_approver', 'super_admin']);
    }

    protected function getViewData(): array
    {
        $statuses = ReceivableDashboard::statusCounts();

        return [
            'outstanding' => ReceivableDashboard::outstanding(),
            'active' => collect(ReceivableDashboard::ACTIVE_STATUSES)->sum(fn (string $status): int => $statuses[$status] ?? 0),
            'payments' => self::canViewPayments() ? $this->payments() : null,
        ];
    }

    /**
     * @return array{amount: float, count: int, previous: float}
     */
    private function payments(): array
    {
        $start = now()->startOfMonth();
        $previousStart = $start->copy()->subMonth();
        $row = ReceivablePayment::query()
            ->whereBetween('paid_at', [$previousStart, now()->endOfMonth()])
            ->selectRaw('coalesce(sum(case when paid_at >= ? then amount else 0 end), 0) as amount', [$start])
            ->selectRaw('coalesce(sum(case when paid_at >= ? then 1 else 0 end), 0) as payments', [$start])
            ->selectRaw('coalesce(sum(case when paid_at < ? then amount else 0 end), 0) as previous', [$start])
            ->toBase()
            ->first();

        return ['amount' => (float) $row->amount, 'count' => (int) $row->payments, 'previous' => (float) $row->previous];
    }
}
