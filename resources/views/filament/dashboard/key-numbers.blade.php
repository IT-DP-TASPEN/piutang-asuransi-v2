@php
    use App\Support\Format\CompactRupiah;
    use Illuminate\Support\Number;

    $fmt = fn ($n) => Number::format($n, locale: 'id');
@endphp

<x-filament-widgets::widget>
    <x-filament::section>
        <div class="dsh dsh-kpis">
            <div class="dsh-kpi">
                <div class="dsh-label">Outstanding receivable</div>
                <div class="dsh-kpi-value dsh-num" title="Rp {{ Number::format($outstanding['amount'], locale: 'id') }}">{{ CompactRupiah::format($outstanding['amount']) }}</div>
                <div class="dsh-muted">{{ $fmt($outstanding['debtors']) }} debtors</div>
            </div>

            @if ($payments)
                <div class="dsh-kpi">
                    <div class="dsh-label">Paid this month</div>
                    <div class="dsh-kpi-value dsh-num" title="Rp {{ Number::format($payments['amount'], locale: 'id') }}">{{ CompactRupiah::format($payments['amount']) }}</div>
                    <div class="dsh-muted">
                        {{ $fmt($payments['count']) }} {{ str('payment')->plural($payments['count']) }} recorded
                        · {{ CompactRupiah::format($payments['previous']) }} last month
                    </div>
                </div>
            @endif

            <div class="dsh-kpi">
                <div class="dsh-label">Active cases</div>
                <div class="dsh-kpi-value dsh-num">{{ $fmt($active) }}</div>
                <div class="dsh-muted">Draft through accounting validation</div>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
