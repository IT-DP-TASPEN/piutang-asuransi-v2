<?php

namespace App\Filament\Resources\InsuranceReceivables\RelationManagers;

use App\Actions\ClaimStatusChangeRequest\CancelClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\PrepareClaimStatusChangeRequestDataAction;
use App\Actions\ClaimStatusChangeRequest\SubmitClaimStatusChangeRequestAction;
use App\Filament\Resources\ClaimStatusChangeRequests\Schemas\ClaimStatusChangeRequestForm;
use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ClaimStatusChangeRequestsRelationManager extends RelationManager
{
    protected static string $relationship = 'claimStatusChangeRequests';

    protected static ?string $title = 'Claim status history';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('from_claim_status_id')
                    ->label('Current claim status')
                    ->relationship('fromClaimStatus', 'name')
                    ->default(fn (): int => $this->getOwnerRecord()->claim_status_id)
                    ->disabled()
                    ->dehydrated(false),
                Select::make('to_claim_status_id')
                    ->label('Target claim status')
                    ->options(fn (): array => ClaimStatus::query()
                        ->where('is_active', true)
                        ->whereIn('code', ClaimStatus::DECISION_CODES)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->live()
                    ->required(),
                ClaimStatusChangeRequestForm::decisionDateField(),
                Textarea::make('reason')
                    ->columnSpanFull()
                    ->maxLength(65535),
                FileUpload::make('supporting_document_path')
                    ->label('Supporting document')
                    ->disk('local')
                    ->directory('claim-status-change-documents')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                    ->preventFilePathTampering()
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->columns([
                TextColumn::make('id')
                    ->label('Request #')
                    ->sortable(),
                TextColumn::make('fromClaimStatus.name')
                    ->label('From')
                    ->badge(),
                TextColumn::make('toClaimStatus.name')
                    ->label('To')
                    ->badge(),
                TextColumn::make('decision_date')
                    ->label('Tgl keputusan')
                    ->date()
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->sortable(),
                TextColumn::make('requester.name')
                    ->label('Requested by')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->visible(fn (): bool => (auth()->user()?->can('Create:ClaimStatusChangeRequest') ?? false)
                        && $this->getOwnerRecord()->isFormed()
                        && ! $this->getOwnerRecord()->isClaimStatusLocked()
                        && ! $this->getOwnerRecord()->claimStatusChangeRequests()
                            ->whereIn('status', [
                                ClaimStatusChangeRequest::STATUS_DRAFT,
                                ClaimStatusChangeRequest::STATUS_SUBMITTED,
                                ClaimStatusChangeRequest::STATUS_RETURNED,
                            ])
                            ->exists())
                    ->mutateDataUsing(function (array $data): array {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return $data;
                        }

                        return app(PrepareClaimStatusChangeRequestDataAction::class)->handle([
                            ...$data,
                            'insurance_receivable_id' => $this->getOwnerRecord()->id,
                        ], $user);
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (ClaimStatusChangeRequest $record): bool => ! $this->getOwnerRecord()->isClaimStatusLocked()
                        && (auth()->user()?->can('update', $record) ?? false)),
                // Edit is read-only on the receivable view page, so a returned request is corrected and resubmitted here.
                Action::make('submit')
                    ->label('Edit & Submit')
                    ->color('primary')
                    ->fillForm(fn (ClaimStatusChangeRequest $record): array => $record->only(['to_claim_status_id', 'decision_date', 'reason', 'supporting_document_path']))
                    ->schema(fn (Schema $schema): Schema => $this->form($schema))
                    ->visible(fn (ClaimStatusChangeRequest $record): bool => in_array($record->status, [
                        ClaimStatusChangeRequest::STATUS_DRAFT,
                        ClaimStatusChangeRequest::STATUS_RETURNED,
                    ], true) && ! $this->getOwnerRecord()->isClaimStatusLocked()
                        && (auth()->user()?->can('submit', $record) ?? false))
                    ->action(function (ClaimStatusChangeRequest $record, array $data): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        $record->fill(collect($data)->only(['to_claim_status_id', 'decision_date', 'reason', 'supporting_document_path'])->all())->save();
                        app(SubmitClaimStatusChangeRequestAction::class)->handle($record, $user);

                        Notification::make()->success()->title('Claim status request submitted')->send();
                    }),
                Action::make('cancel')
                    ->label('Cancel')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (ClaimStatusChangeRequest $record): bool => auth()->user()?->can('cancel', $record) ?? false)
                    ->form([
                        Textarea::make('notes')->maxLength(65535),
                    ])
                    ->action(function (ClaimStatusChangeRequest $record, array $data): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        app(CancelClaimStatusChangeRequestAction::class)->handle($record, $user, $data['notes'] ?? null);

                        Notification::make()->success()->title('Claim status request cancelled')->send();
                    }),
            ]);
    }
}
