<?php

namespace App\Filament\Resources\CkpnWorkpapers\RelationManagers;

use App\Actions\CkpnAdjustment\PrepareCkpnAdjustmentDataAction;
use App\Actions\CkpnAdjustment\SubmitCkpnAdjustmentAction;
use App\Models\CkpnAdjustment;
use App\Models\CkpnWorkpaper;
use App\Models\CkpnWorkpaperItem;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'CKPN items';

    public function form(Schema $schema): Schema
    {
        return $schema;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('loan_account_number')
            ->columns([
                TextColumn::make('source_label')->label('Source')->badge()->sortable(),
                TextColumn::make('branch_code')->label('Branch')->sortable(),
                TextColumn::make('branch_name')->label('Branch name')->toggleable(),
                TextColumn::make('cif_no')->label('CIF')->searchable(),
                TextColumn::make('loan_account_number')->label('Loan account')->searchable()->sortable(),
                TextColumn::make('customer_name')->label('Customer')->searchable(),
                TextColumn::make('insurance_company_name')->label('Insurance'),
                TextColumn::make('claim_status_name')->label('Claim status')->badge(),
                TextColumn::make('claim_status_keterangan')->label('Keterangan')->badge(),
                TextColumn::make('age_days')->label('Age days')->sortable(),
                TextColumn::make('age_bucket_name')->label('Age bucket'),
                TextColumn::make('receivable_amount')->money('IDR', 0, 'id_ID')->sortable(),
                TextColumn::make('remaining_receivable_amount')->label('Remaining')->money('IDR', 0, 'id_ID')->sortable(),
                TextColumn::make('claim_status_weight')->label('Claim status factor')->numeric(4)->suffix('%')->sortable(),
                TextColumn::make('calculated_ckpn_rate')->label('Calculated rate')->numeric(4)->suffix('%')->sortable(),
                TextColumn::make('calculated_ckpn_amount')->label('Calculated CKPN')->money('IDR', 0, 'id_ID')->sortable(),
                TextColumn::make('adjusted_ckpn_rate')->label('Adjusted rate')->numeric(4)->suffix('%')->placeholder('-')->sortable(),
                TextColumn::make('adjusted_ckpn_amount')->label('Adjusted CKPN')->money('IDR', 0, 'id_ID')->placeholder('-')->sortable(),
                TextColumn::make('effective_ckpn_rate')->label('Effective rate')->numeric(4)->suffix('%')->sortable(),
                TextColumn::make('effective_ckpn_amount')->label('Effective CKPN')->money('IDR', 0, 'id_ID')->sortable(),
                TextColumn::make('adjustment_applied_at')->label('Adjusted at')->dateTime()->placeholder('-')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('origin_type')
                    ->label('Source')
                    ->options([
                        InsuranceReceivable::ORIGIN_TYPE_LEGACY => 'Legacy',
                        InsuranceReceivable::ORIGIN_TYPE_WORKFLOW => 'Insurance Receivable',
                    ]),
                SelectFilter::make('branch_code')
                    ->label('Branch')
                    ->options(fn (): array => $this->getOwnerRecord()->items()
                        ->whereNotNull('branch_code')
                        ->distinct()
                        ->orderBy('branch_code')
                        ->pluck('branch_code', 'branch_code')
                        ->all()),
                SelectFilter::make('claim_status_name')
                    ->label('Claim status')
                    ->options(fn (): array => $this->getOwnerRecord()->items()
                        ->whereNotNull('claim_status_name')
                        ->distinct()
                        ->orderBy('claim_status_name')
                        ->pluck('claim_status_name', 'claim_status_name')
                        ->all()),
                SelectFilter::make('claim_status_keterangan')
                    ->label('Keterangan')
                    ->options(fn (): array => $this->getOwnerRecord()->items()
                        ->whereNotNull('claim_status_keterangan')
                        ->distinct()
                        ->orderBy('claim_status_keterangan')
                        ->pluck('claim_status_keterangan', 'claim_status_keterangan')
                        ->all()),
                SelectFilter::make('insurance_company_name')
                    ->label('Insurance company')
                    ->options(fn (): array => $this->getOwnerRecord()->items()
                        ->whereNotNull('insurance_company_name')
                        ->distinct()
                        ->orderBy('insurance_company_name')
                        ->pluck('insurance_company_name', 'insurance_company_name')
                        ->all()),
            ])
            ->recordActions([
                Action::make('createAdjustment')
                    ->label('Request CKPN Adjustment')
                    ->visible(fn (): bool => (auth()->user()?->can('Create:CkpnAdjustment') ?? false)
                        && in_array($this->getOwnerRecord()->status, CkpnWorkpaper::submittableStatuses(), true))
                    ->form([
                        TextInput::make('adjustment_type')
                            ->default(CkpnAdjustment::TYPE_OVERRIDE_FINAL_CKPN_AMOUNT)
                            ->required()
                            ->maxLength(255),
                        TextInput::make('calculated_ckpn_amount')
                            ->default(fn (CkpnWorkpaperItem $record): string => $record->calculated_ckpn_amount)
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->step('0.01'),
                        TextInput::make('effective_ckpn_amount')
                            ->default(fn (CkpnWorkpaperItem $record): string => $record->effective_ckpn_amount)
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->step('0.01'),
                        TextInput::make('requested_adjusted_ckpn_amount')
                            ->label('Requested final CKPN amount')
                            ->numeric()
                            ->required()
                            ->step('0.01'),
                        Textarea::make('reason')
                            ->required()
                            ->maxLength(65535),
                    ])
                    ->action(function (CkpnWorkpaperItem $record, array $data): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        $payload = app(PrepareCkpnAdjustmentDataAction::class)->handle([
                            ...$data,
                            'ckpn_workpaper_item_id' => $record->id,
                        ], $user);

                        $adjustment = $record->adjustments()->create($payload);
                        app(SubmitCkpnAdjustmentAction::class)->handle($adjustment, $user);

                        Notification::make()->success()->title('CKPN adjustment submitted')->send();
                    }),
            ]);
    }
}
