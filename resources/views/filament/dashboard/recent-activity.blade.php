@php
    use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
    use App\Filament\Resources\InsuranceReceivables\RelationManagers\StageLogsRelationManager;
    use App\Support\Dashboard\ReceivableDashboard;
@endphp

<x-filament-widgets::widget>
    <x-filament::section heading="Recent activity">
        <div class="dsh">
            @if ($logs->isEmpty())
                <p class="dsh-muted">No receivable activity yet.</p>
            @else
                <ul class="dsh-feed">
                    @foreach ($logs as $log)
                        <li>
                            <span class="dsh-muted dsh-num">{{ ReceivableDashboard::timeLabel($log->created_at) }}</span>
                            <div style="min-width: 0">
                                <div>
                                    <span style="font-weight: 500">{{ StageLogsRelationManager::eventLabel($log->event) }}</span>
                                    @if ($receivable = $log->insuranceReceivable)
                                        · <a class="dsh-plain" href="{{ InsuranceReceivableResource::getUrl('view', ['record' => $receivable]) }}">{{ $receivable->customer_name ?: $receivable->loan_account_number }}</a>
                                    @endif
                                </div>
                                <div class="dsh-item-detail">
                                    {{ $log->actor?->name ?? ucfirst($log->triggered_by_type) }}@if (filled($log->description)) — {{ Str::limit($log->description, 110) }}@endif
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
