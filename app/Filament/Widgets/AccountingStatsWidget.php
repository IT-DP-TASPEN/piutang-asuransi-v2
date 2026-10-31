<?php

namespace App\Filament\Widgets;

use App\Models\CkpnWorkpaper;
use App\Models\GlToGlTransaction;
use App\Models\ReceivablePayment;
use App\Models\ReceivablePaymentRequest;
use App\Models\User;
use App\Support\Format\CompactRupiah;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

class AccountingStatsWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->hasAnyRole(['accounting_maker', 'accounting_approver', 'super_admin']);
    }

    protected function getStats(): array
    {
        $paidThisMonth = ReceivablePayment::query()->whereBetween('paid_at', [now()->startOfMonth(), now()->endOfMonth()]);
        $openRequests = ReceivablePaymentRequest::query()->whereIn('status', [
            ReceivablePaymentRequest::STATUS_SUBMITTED,
            ReceivablePaymentRequest::STATUS_VALIDATION_FAILED,
            ReceivablePaymentRequest::STATUS_GL_FAILED,
        ])->count();
        $reconciliation = GlToGlTransaction::query()
            ->where('resolution_status', GlToGlTransaction::RESOLUTION_STATUS_RECONCILIATION_REQUIRED)
            ->count();
        $workpaper = CkpnWorkpaper::query()->latest('period')->latest('id')->first();

        return [
            Stat::make('Payments this month', CompactRupiah::format($total = (clone $paidThisMonth)->sum('amount')))
                ->extraAttributes(['title' => 'Rp '.Number::format((float) $total, locale: 'id')])
                ->description(Number::format((clone $paidThisMonth)->count(), locale: 'id').' payments recorded'),
            Stat::make('Open payment requests', Number::format($openRequests, locale: 'id'))
                ->description('Submitted, validation failed, or GL failed'),
            Stat::make('GL needs reconciliation', Number::format($reconciliation, locale: 'id'))
                ->description('GL-to-GL with unknown or mismatched result')
                ->color($reconciliation > 0 ? 'danger' : 'success'),
            Stat::make('Latest CKPN workpaper', $workpaper?->period ? CkpnWorkpaper::normalizePeriod($workpaper->period)->translatedFormat('d M Y') : '-')
                ->description($workpaper ? ucfirst($workpaper->status) : 'No workpaper yet'),
        ];
    }
}
