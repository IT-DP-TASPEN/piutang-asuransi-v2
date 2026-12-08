<?php

namespace App\Filament\Resources\InsuranceReceivables\RelationManagers;

use App\Actions\ClaimFollowUp\ClaimFollowUpAction;
use App\Models\ClaimFollowUp;
use App\Models\ClaimStatus;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Tindak lanjut klaim ditolak (Manual Book 4.8). Manajer Asuransi approves from the approval queue.
 */
class ClaimFollowUpsRelationManager extends RelationManager
{
    protected static string $relationship = 'claimFollowUps';

    protected static ?string $title = 'Tindak lanjut klaim ditolak';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof InsuranceReceivable
            && ($ownerRecord->claimStatus?->code === ClaimStatus::REJECTED_CODE || $ownerRecord->claimFollowUps()->exists());
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->columns([
                TextColumn::make('decision')
                    ->label('Keputusan')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ClaimFollowUp::decisionOptions()[$state] ?? $state),
                TextColumn::make('reason')->label('Alasan')->wrap(),
                TextColumn::make('decision_date')->label('Tgl keputusan')->date(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ClaimFollowUp::statusOptions()[$state] ?? $state),
                TextColumn::make('creator.name')->label('Diajukan oleh'),
                TextColumn::make('approver.name')->label('Pejabat yang menyetujui')->placeholder('-'),
                TextColumn::make('approved_at')->label('Disetujui')->dateTime()->placeholder('-'),
                TextColumn::make('outcome_notes')->label('Hasil')->wrap()->placeholder('-'),
                TextColumn::make('completed_at')->label('Selesai')->date()->placeholder('-'),
            ])
            ->headerActions([
                Action::make('createFollowUp')
                    ->label('Ajukan tindak lanjut')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (): bool => $this->user() instanceof User
                        && app(ClaimFollowUpAction::class)->canCreate($this->getOwnerRecord(), $this->user()))
                    ->form($this->decisionForm())
                    ->action(function (array $data): void {
                        app(ClaimFollowUpAction::class)->createAndSubmit($this->getOwnerRecord(), $this->user(), $data);

                        Notification::make()->success()->title('Tindak lanjut diajukan ke Manajer Asuransi')->send();
                    }),
            ])
            ->recordActions([
                Action::make('resubmit')
                    ->label('Edit & Ajukan')
                    ->visible(fn (ClaimFollowUp $record): bool => $this->user() instanceof User
                        && app(ClaimFollowUpAction::class)->canResubmit($record, $this->user()))
                    ->fillForm(fn (ClaimFollowUp $record): array => $record->only(['decision', 'reason', 'decision_date']))
                    ->form($this->decisionForm())
                    ->action(function (ClaimFollowUp $record, array $data): void {
                        app(ClaimFollowUpAction::class)->resubmit($record, $this->user(), $data);

                        Notification::make()->success()->title('Tindak lanjut diajukan ulang')->send();
                    }),
                Action::make('complete')
                    ->label('Catat hasil Ex-Gratia')
                    ->color('success')
                    ->visible(fn (ClaimFollowUp $record): bool => $this->user() instanceof User
                        && app(ClaimFollowUpAction::class)->canComplete($record, $this->user()))
                    ->form([
                        Textarea::make('outcome_notes')->label('Hasil Ex-Gratia')->required()->maxLength(65535),
                        DatePicker::make('completed_at')->label('Tanggal selesai')->default(today())->maxDate(today())->required(),
                    ])
                    ->action(function (ClaimFollowUp $record, array $data): void {
                        app(ClaimFollowUpAction::class)->complete($record, $this->user(), $data);

                        Notification::make()->success()->title('Ex-Gratia selesai')->send();
                    }),
            ]);
    }

    /**
     * @return list<mixed>
     */
    private function decisionForm(): array
    {
        return [
            Select::make('decision')->label('Keputusan')->options(ClaimFollowUp::decisionOptions())->required(),
            Textarea::make('reason')->label('Alasan')->required()->maxLength(65535),
            DatePicker::make('decision_date')->label('Tanggal keputusan')->default(today())->maxDate(today())->required(),
        ];
    }

    private function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
