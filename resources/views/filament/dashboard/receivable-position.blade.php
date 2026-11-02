@php
    use App\Support\Format\CompactRupiah;
    use Illuminate\Support\Number;

    $max = max(1, ...array_column($aging, 'amount'));
@endphp

<x-filament-widgets::widget>
    <x-filament::section heading="Receivable position">
        <div class="dsh">
            <div style="display: flex; align-items: baseline; gap: .75rem; flex-wrap: wrap">
                <span class="dsh-kpi-value dsh-num" style="margin: 0" title="Rp {{ Number::format($outstanding['amount'], locale: 'id') }}">{{ CompactRupiah::format($outstanding['amount']) }}</span>
                <span class="dsh-muted">outstanding · {{ Number::format($outstanding['debtors'], locale: 'id') }} debtors</span>
            </div>

            @if ($outstanding['debtors'] > 0 && $aging !== [])
                <div class="dsh-aging">
                    @foreach ($aging as $bucket)
                        <span>{{ $bucket['label'] }}</span>
                        <div class="dsh-track" role="img" aria-label="{{ $bucket['label'] }}: {{ CompactRupiah::format($bucket['amount']) }}">
                            <div class="dsh-fill" style="width: {{ round($bucket['amount'] / $max * 100, 1) }}%"></div>
                        </div>
                        <span class="dsh-num" style="text-align: right" title="Rp {{ Number::format($bucket['amount'], locale: 'id') }}">
                            {{ CompactRupiah::format($bucket['amount']) }}
                            <span class="dsh-muted">· {{ Number::format($bucket['count'], locale: 'id') }}</span>
                        </span>
                    @endforeach
                </div>
                <p class="dsh-muted" style="font-size: .75rem; margin-top: .75rem">Age since receivable formation date, as of today, grouped by the active CKPN age buckets.</p>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
