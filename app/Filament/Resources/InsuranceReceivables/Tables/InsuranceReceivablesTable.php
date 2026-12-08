<?php

namespace App\Filament\Resources\InsuranceReceivables\Tables;

use App\Filament\Resources\InsuranceReceivables\Pages\ListInsuranceReceivables;
use App\Filament\Resources\InsuranceReceivables\Schemas\InsuranceReceivableInfolist;
use App\Models\CkpnAgeBucket;
use App\Models\ClaimFollowUp;
use App\Models\InsuranceReceivable;
use App\Services\InsuranceReceivable\ResolveClaimDocumentChecklist;
use Brick\Math\BigDecimal;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Component;

class InsuranceReceivablesTable
{
    private const IDENTITY_COLUMNS = ['branch_code', 'claim_number', 'customer_name', 'loan_account_number', 'insuranceCompany.name'];

    /**
     * Columns each monitoring report (Manual Book 8.3) shows; the default tab keeps the full working list.
     *
     * @var array<string, list<string>>
     */
    public const REPORT_COLUMNS = [
        ListInsuranceReceivables::TAB_DOCUMENTS_INCOMPLETE => [...self::IDENTITY_COLUMNS, 'submitted_at', 'document_age_days', 'outstanding_documents_count', 'document_reminders_max_sent_at', 'next_reminder_date', 'document_expiry_date'],
        ListInsuranceReceivables::TAB_DOCUMENTS_EXPIRY => [...self::IDENTITY_COLUMNS, 'submitted_at', 'document_expiry_date', 'document_expiry_state'],
        ListInsuranceReceivables::TAB_APPROVED_UNPAID => [...self::IDENTITY_COLUMNS, 'latest_decision_date', 'payment_tat_due_date', 'payment_tat_status', 'remaining_receivable_amount'],
        ListInsuranceReceivables::TAB_RECEIVABLE_AGE => [...self::IDENTITY_COLUMNS, 'receivable_formation_date', 'receivable_age_months', 'receivable_status', 'receivable_amount', 'paid_amount', 'remaining_receivable_amount'],
        ListInsuranceReceivables::TAB_REJECTED => [...self::IDENTITY_COLUMNS, 'latest_decision_date', 'latest_decision_reason', 'follow_up_decision', 'follow_up_status', 'follow_up_decision_date'],
    ];

    private const REPORT_ONLY_COLUMNS = [
        'document_age_days', 'outstanding_documents_count', 'document_reminders_max_sent_at', 'next_reminder_date', 'document_expiry_date',
        'document_expiry_state', 'latest_decision_date', 'payment_tat_due_date', 'payment_tat_status', 'receivable_formation_date',
        'receivable_age_months', 'receivable_amount', 'paid_amount', 'latest_decision_reason', 'follow_up_decision', 'follow_up_status',
        'follow_up_decision_date',
    ];

    public static function configure(Table $table): Table
    {
        $checklist = app(ResolveClaimDocumentChecklist::class);

        return $table
            ->columns(array_map(self::showOnItsTabs(...), [
                TextColumn::make('branch_code')
                    ->label('Branch')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('loan_account_number')
                    ->label('Loan account')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('customer_name')
                    ->label('Customer')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('claim_number')
                    ->label('Nomor klaim')
                    ->searchable()
                    ->sortable()
                    ->placeholder('-'),
                TextColumn::make('policy_number')
                    ->label('Nomor polis')
                    ->searchable()
                    ->toggleable()
                    ->placeholder('-'),
                TextColumn::make('origin_type')
                    ->label('Origin')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => InsuranceReceivable::originTypeOptions()[$state] ?? (string) $state)
                    ->sortable(),
                TextColumn::make('insuranceCompany.name')
                    ->label('Insurance')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('claim_lifecycle_status')
                    ->label('Status klaim')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => InsuranceReceivable::claimLifecycleStatusOptions()[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => InsuranceReceivableInfolist::claimLifecycleColor($state))
                    ->sortable(),
                TextColumn::make('claimStatus.name')
                    ->label('Keputusan asuransi')
                    ->badge()
                    ->toggleable()
                    ->sortable(),
                TextColumn::make('receivable_status')
                    ->label('Status piutang')
                    ->badge()
                    ->state(fn (InsuranceReceivable $record): string => InsuranceReceivable::receivableStatusOptions()[$record->receivableStatus()]),
                TextColumn::make('loan_outstanding')
                    ->label('Outstanding')
                    ->money('IDR', 0, 'id_ID')
                    ->sortable(),
                TextColumn::make('remaining_receivable_amount')
                    ->label('Remaining')
                    ->money('IDR', 0, 'id_ID')
                    ->sortable(),
                TextColumn::make('workflow_status')
                    ->label('Workflow')
                    ->badge()
                    ->sortable(),
                TextColumn::make('system_status')
                    ->label('System')
                    ->badge()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('submitted_at')
                    ->label('Tanggal pengajuan')
                    ->date()
                    ->sortable()
                    ->placeholder('-'),
                TextColumn::make('document_age_days')
                    ->label('Umur kekurangan dokumen (hari)')
                    ->state(fn (InsuranceReceivable $record): ?int => $record->submitted_at === null ? null : (int) $record->submitted_at->copy()->startOfDay()->diffInDays(today())),
                TextColumn::make('outstanding_documents_count')
                    ->label('Dokumen kurang/ditolak')
                    ->state(fn (InsuranceReceivable $record): int => count($checklist->handle($record)->missingDocuments)),
                TextColumn::make('document_reminders_max_sent_at')
                    ->label('Reminder terakhir')
                    ->dateTime()
                    ->placeholder('-'),
                TextColumn::make('next_reminder_date')
                    ->label('Reminder berikutnya')
                    ->state(fn (InsuranceReceivable $record): ?Carbon => $record->nextDocumentReminderDate())
                    ->date()
                    ->placeholder('-'),
                TextColumn::make('document_expiry_date')
                    ->label('Batas kedaluwarsa')
                    ->state(fn (InsuranceReceivable $record): ?Carbon => $record->documentExpiryDate())
                    ->date()
                    ->placeholder('-'),
                TextColumn::make('document_expiry_state')
                    ->label('Status kedaluwarsa')
                    ->badge()
                    ->state(fn (InsuranceReceivable $record): string => $record->documentsExpiredOrPastExpiry() ? 'Lewat' : 'Mendekati')
                    ->color(fn (string $state): string => $state === 'Lewat' ? 'danger' : 'warning'),
                TextColumn::make('latest_decision_date')
                    ->label('Tanggal keputusan')
                    ->state(fn (InsuranceReceivable $record): ?Carbon => $record->latestDecisionDate())
                    ->date()
                    ->placeholder('-'),
                TextColumn::make('payment_tat_due_date')
                    ->label('Batas TAT')
                    ->state(fn (InsuranceReceivable $record): ?Carbon => $record->paymentTat()['due_date'] ?? null)
                    ->date()
                    ->placeholder('-'),
                TextColumn::make('payment_tat_status')
                    ->label('Status TAT')
                    ->badge()
                    ->state(fn (InsuranceReceivable $record): ?string => $record->paymentTat()['status'] ?? null)
                    ->formatStateUsing(fn (?string $state): string => InsuranceReceivable::paymentTatStatusOptions()[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        InsuranceReceivable::PAYMENT_TAT_OVERDUE => 'danger',
                        InsuranceReceivable::PAYMENT_TAT_WARNING => 'warning',
                        InsuranceReceivable::PAYMENT_TAT_WITHIN => 'success',
                        default => 'gray',
                    })
                    ->placeholder('-'),
                TextColumn::make('receivable_formation_date')
                    ->label('Tanggal piutang terbentuk')
                    ->date()
                    ->sortable()
                    ->placeholder('-'),
                TextColumn::make('receivable_age_months')
                    ->label('Umur piutang (bulan)')
                    ->state(fn (InsuranceReceivable $record): ?int => $record->receivableAgeMonths())
                    ->placeholder('-'),
                TextColumn::make('receivable_amount')
                    ->label('Nilai piutang')
                    ->money('IDR', 0, 'id_ID')
                    ->sortable(),
                TextColumn::make('paid_amount')
                    ->label('Total dibayar')
                    ->state(fn (InsuranceReceivable $record): string => (string) BigDecimal::of((string) ($record->receivable_amount ?? '0'))->minus((string) ($record->remaining_receivable_amount ?? '0')))
                    ->money('IDR', 0, 'id_ID'),
                TextColumn::make('latest_decision_reason')
                    ->label('Alasan')
                    ->wrap()
                    ->placeholder('-'),
                TextColumn::make('follow_up_decision')
                    ->label('Tindak lanjut')
                    ->state(fn (InsuranceReceivable $record): string => ClaimFollowUp::decisionOptions()[$record->latestClaimFollowUp?->decision] ?? 'Belum ada'),
                TextColumn::make('follow_up_status')
                    ->label('Status tindak lanjut')
                    ->badge()
                    ->state(fn (InsuranceReceivable $record): ?string => ClaimFollowUp::statusOptions()[$record->latestClaimFollowUp?->status] ?? null)
                    ->placeholder('-'),
                TextColumn::make('follow_up_decision_date')
                    ->label('Tanggal keputusan tindak lanjut')
                    ->state(fn (InsuranceReceivable $record): mixed => $record->latestClaimFollowUp?->decision_date)
                    ->date()
                    ->placeholder('-'),
            ]))
            ->filters([
                SelectFilter::make('branch_office_id')
                    ->label('Branch')
                    ->relationship('branchOffice', 'branch_name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('insurance_company_id')
                    ->label('Insurance company')
                    ->relationship('insuranceCompany', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('claim_status_id')
                    ->label('Claim status')
                    ->relationship('claimStatus', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('claim_lifecycle_status')
                    ->label('Status klaim')
                    ->options(InsuranceReceivable::claimLifecycleStatusOptions())
                    ->multiple(),
                Filter::make('submission_period')
                    ->label('Periode pengajuan')
                    ->schema([
                        DatePicker::make('from')->label('Pengajuan dari'),
                        DatePicker::make('until')->label('Pengajuan sampai'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('submitted_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('submitted_at', '<=', $date)))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        filled($data['from'] ?? null) ? 'Pengajuan dari '.Carbon::parse($data['from'])->toDateString() : null,
                        filled($data['until'] ?? null) ? 'Pengajuan sampai '.Carbon::parse($data['until'])->toDateString() : null,
                    ]))),
                SelectFilter::make('receivable_age_bucket')
                    ->label('Umur piutang')
                    ->options(fn (): array => CkpnAgeBucket::query()->where('is_active', true)->orderBy('min_months')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : self::whereAgeBucket($query, CkpnAgeBucket::query()->findOrFail($data['value']))),
                SelectFilter::make('receivable_status')
                    ->label('Status piutang')
                    ->options(InsuranceReceivable::receivableStatusOptions())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->receivableStatus($data['value'])),
                Filter::make('payment_tat_overdue')
                    ->label('Lewat TAT pembayaran')
                    ->query(fn (Builder $query): Builder => $query->whereIn('id', InsuranceReceivable::paymentTatOverdueIds())),
                SelectFilter::make('origin_type')
                    ->label('Origin')
                    ->options(InsuranceReceivable::originTypeOptions()),
                SelectFilter::make('workflow_status')
                    ->label('Workflow status')
                    ->options(InsuranceReceivable::workflowStatusOptions())
                    ->multiple(),
                SelectFilter::make('system_status')
                    ->label('System status')
                    ->options(InsuranceReceivable::systemStatusOptions()),
                Filter::make('accounting_follow_up_open')
                    ->label('Accounting follow-up open')
                    ->query(fn (Builder $query): Builder => $query->accountingFollowUpOpen()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (InsuranceReceivable $record): bool => auth()->user()?->can('update', $record) ?? false),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * Age in whole months as CKPN counts it (floor of diffInMonths from formation), turned into a formation date range.
     */
    public static function whereAgeBucket(Builder $query, CkpnAgeBucket $bucket): Builder
    {
        return $query->formedReceivable()
            ->whereNotNull('receivable_formation_date')
            ->when($bucket->min_months !== null, fn (Builder $query): Builder => $query->whereDate('receivable_formation_date', '<=', today()->subMonthsNoOverflow($bucket->min_months)))
            ->when($bucket->max_months !== null, fn (Builder $query): Builder => $query->whereDate('receivable_formation_date', '>', today()->subMonthsNoOverflow($bucket->max_months + 1)));
    }

    private static function showOnItsTabs(Column $column): Column
    {
        return $column->visible(function (Component $livewire) use ($column): bool {
            $tabColumns = self::REPORT_COLUMNS[$livewire->activeTab ?? null] ?? null;

            return $tabColumns === null
                ? ! in_array($column->getName(), self::REPORT_ONLY_COLUMNS, true)
                : in_array($column->getName(), $tabColumns, true);
        });
    }
}
