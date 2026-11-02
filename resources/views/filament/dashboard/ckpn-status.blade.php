@php
    use App\Models\CkpnWorkpaper;
    use App\Support\Format\CompactRupiah;
@endphp

<x-filament-widgets::widget>
    <x-filament::section heading="CKPN">
        @if ($url)
            <x-slot name="afterHeader">
                <a class="dsh dsh-link" href="{{ $url }}">View workpaper</a>
            </x-slot>
        @endif

        <div class="dsh">
            @if (! $workpaper)
                <p class="dsh-muted">No workpaper yet.</p>
            @else
                <div style="display: flex; align-items: center; gap: .5rem; flex-wrap: wrap">
                    <span style="font-weight: 600">Workpaper cutoff {{ CkpnWorkpaper::normalizePeriod($workpaper->period)->translatedFormat('j M Y') }}</span>
                    <span @class(['dsh-badge', 'dsh-badge-'.$statusColor])>{{ CkpnWorkpaper::statusOptions()[$workpaper->status] ?? ucfirst((string) $workpaper->status) }}</span>
                </div>
                <div class="dsh-muted">{{ $workpaper->branchOffice?->branch_name ?? 'All branches' }}</div>

                <dl class="dsh-dl">
                    @if ($workpaper->total_receivable_amount !== null)
                        <dt>Receivable</dt>
                        <dd class="dsh-num">{{ CompactRupiah::format($workpaper->total_receivable_amount) }}</dd>
                    @endif
                    @if ($workpaper->total_effective_ckpn_amount !== null)
                        <dt>Effective CKPN</dt>
                        <dd class="dsh-num">{{ CompactRupiah::format($workpaper->total_effective_ckpn_amount) }}</dd>
                    @endif
                    <dt>Adjustments</dt>
                    <dd class="dsh-num">{{ $workpaper->adjustments_count }}</dd>
                    @if ($workpaper->generated_at)
                        <dt>Calculated</dt>
                        <dd>{{ $workpaper->generated_at->translatedFormat('j M Y H:i') }}</dd>
                    @endif
                    @if ($workpaper->approved_at)
                        <dt>Approved</dt>
                        <dd>{{ $workpaper->approved_at->translatedFormat('j M Y H:i') }}</dd>
                    @endif
                </dl>

                @if ($workpaper->status === CkpnWorkpaper::STATUS_GENERATION_FAILED && filled($workpaper->last_error_message))
                    <p class="dsh-item-detail" style="color: var(--danger-600); margin-top: .5rem">{{ Str::limit($workpaper->last_error_message, 160) }}</p>
                @endif
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
