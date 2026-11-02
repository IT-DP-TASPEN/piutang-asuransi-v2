<x-filament-widgets::widget>
    <x-filament::section heading="Receivable workflow" description="Receivables currently waiting at each formation stage">
        <div class="dsh">
            <div class="dsh-pipe">
                @foreach ($stages as $stage)
                    @if (! $loop->first)
                        <svg class="dsh-arrow" width="16" height="16" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.17 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
                    @endif

                    <{{ $stage['url'] ? 'a' : 'div' }}
                        @if ($stage['url']) href="{{ $stage['url'] }}" @endif
                        @class(['dsh-stage', 'dsh-stage-zero' => $stage['count'] === 0])
                    >
                        <div class="dsh-stage-count dsh-num">{{ Illuminate\Support\Number::format($stage['count'], locale: 'id') }}</div>
                        <div class="dsh-stage-name">{{ $stage['label'] }}</div>
                        <div class="dsh-stage-hint">{{ $stage['hint'] }}</div>
                        @if ($stage['note'])
                            <div class="dsh-stage-note">{{ $stage['note'] }}</div>
                        @endif
                    </{{ $stage['url'] ? 'a' : 'div' }}>
                @endforeach
            </div>

            @if ($earlyTermination)
                <div class="dsh-pipe-foot">
                    <span>After formation:</span>
                    @foreach ($earlyTermination as $item)
                        <a class="dsh-link" href="{{ $item['url'] }}">{{ $item['label'] }}: {{ $item['count'] }}</a>
                    @endforeach
                </div>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
