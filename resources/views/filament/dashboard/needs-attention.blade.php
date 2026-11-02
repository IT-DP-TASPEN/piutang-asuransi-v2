<x-filament-widgets::widget>
    <x-filament::section heading="Needs attention">
        <div class="dsh">
            @if ($items === [])
                <div class="dsh-ok">
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd"/></svg>
                    <div>
                        <div style="color: var(--dsh-text); font-weight: 500">No pending actions</div>
                        @if ($checked)
                            <div class="dsh-item-detail">Checked {{ implode(', ', $checked) }}.</div>
                        @endif
                    </div>
                </div>
            @else
                <ul class="dsh-items">
                    @foreach ($items as $item)
                        <li class="dsh-item">
                            <span @class(['dsh-sev', 'dsh-sev-'.$item['severity']])></span>
                            <div class="dsh-item-body">
                                <div class="dsh-item-title">{{ $item['title'] }}</div>
                                @if (filled($item['detail'] ?? null))
                                    <div class="dsh-item-detail">{{ $item['detail'] }}</div>
                                @endif
                                @if (filled($item['entries'] ?? null))
                                    <ul class="dsh-sublist">
                                        @foreach ($item['entries'] as $entry)
                                            <li>
                                                @if ($entry['url'])
                                                    <a class="dsh-plain" href="{{ $entry['url'] }}" title="{{ $entry['text'] }}">{{ $entry['text'] }}</a>
                                                @else
                                                    <span title="{{ $entry['text'] }}">{{ $entry['text'] }}</span>
                                                @endif
                                                <span class="dsh-muted dsh-num" style="flex: none">{{ $entry['meta'] }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                            @if ($item['action'])
                                <div class="dsh-item-side">
                                    @if ($item['url'])
                                        <a class="dsh-link" href="{{ $item['url'] }}">{{ $item['action'] }}</a>
                                    @else
                                        <span class="dsh-muted">{{ $item['action'] }}</span>
                                    @endif
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
