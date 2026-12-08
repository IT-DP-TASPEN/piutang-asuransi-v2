<?php

namespace App\Filament\Resources\InsuranceReceivables\RelationManagers;

use App\Actions\InsuranceReceivable\StoreClaimDocumentAction;
use App\Actions\InsuranceReceivable\VerifyClaimDocumentAction;
use App\Data\ClaimDocuments\ClaimDocumentChecklist;
use App\Data\ClaimDocuments\ClaimDocumentChecklistItem;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableDocument;
use App\Models\User;
use App\Services\InsuranceReceivable\ResolveClaimDocumentChecklist;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    protected static ?string $title = 'Checklist dokumen klaim';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof InsuranceReceivable
            && $ownerRecord->isWorkflowOrigin()
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn () => $this->checklist()->tableRecords())
            ->recordAction(null)
            ->recordUrl(null)
            ->paginated(false)
            ->heading(fn (): string => $this->checklist()->progressLabel())
            ->description(fn (): string => implode(' • ', $this->checklist()->warnings))
            ->columns([
                TextColumn::make('name')
                    ->label('Document / data')
                    ->description(fn (array $record): ?string => $record['description']),
                TextColumn::make('conditional')
                    ->label('Requirement')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Conditional' : 'Required')
                    ->color(fn (bool $state): string => $state ? 'warning' : 'primary'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ClaimDocumentChecklistItem::label($state))
                    ->description(fn (array $record): ?string => filled($record['rejection_reason'] ?? null) && $record['status'] === ClaimDocumentChecklistItem::STATUS_REJECTED
                        ? 'Alasan: '.$record['rejection_reason']
                        : null)
                    ->color(fn (string $state): string => match ($state) {
                        ClaimDocumentChecklistItem::STATUS_COMPLETE,
                        ClaimDocumentChecklistItem::STATUS_ACCEPTED => 'success',
                        ClaimDocumentChecklistItem::STATUS_UPLOADED => 'info',
                        ClaimDocumentChecklistItem::STATUS_MISSING,
                        ClaimDocumentChecklistItem::STATUS_REJECTED,
                        ClaimDocumentChecklistItem::STATUS_MISSING_DATA => 'danger',
                        ClaimDocumentChecklistItem::STATUS_PENDING_CONDITION => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('original_file_name')->label('File'),
                TextColumn::make('uploaded_by')->label('Diunggah oleh'),
                TextColumn::make('uploaded_at')->label('Diunggah pada')->dateTime(),
                TextColumn::make('verified_by')->label('Diverifikasi oleh'),
                TextColumn::make('verified_at')->label('Diverifikasi pada')->dateTime(),
            ])
            ->headerActions([
                Action::make('setDeathDocumentCondition')
                    ->label('Set death condition')
                    ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                    // The death condition decides which documents are required, so it follows the draft lock.
                    ->visible(fn (): bool => $this->canMutateDocuments() && $this->getOwnerRecord()->isEditable())
                    ->fillForm(fn (): array => [
                        'death_document_condition' => $this->getOwnerRecord()->death_document_condition,
                    ])
                    ->form([
                        Select::make('death_document_condition')
                            ->label('Death document condition')
                            ->options(InsuranceReceivable::deathDocumentConditionOptions())
                            ->required(),
                    ])
                    ->action(function (array $data): void {
                        abort_unless($this->canMutateDocuments() && $this->getOwnerRecord()->isEditable(), 403);

                        $this->getOwnerRecord()->forceFill([
                            'death_document_condition' => $data['death_document_condition'],
                        ])->save();

                        $this->resetTable();
                        Notification::make()->success()->title('Death condition updated')->send();
                    }),
            ])
            ->recordActions([
                Action::make('download')
                    ->label('Download')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (array $record): bool => filled($record['uploaded_document_id']))
                    ->url(fn (array $record): string => route('insurance-receivable-documents.download', $record['uploaded_document_id']))
                    ->openUrlInNewTab(),
                Action::make('acceptDocument')
                    ->label('Terima')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (array $record): bool => $this->canVerify($record))
                    ->requiresConfirmation()
                    ->action(fn (array $record) => $this->verify($record, accept: true)),
                Action::make('rejectDocument')
                    ->label('Tolak')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (array $record): bool => $this->canVerify($record))
                    ->form([
                        Textarea::make('rejection_reason')
                            ->label('Alasan penolakan')
                            ->required(),
                    ])
                    ->action(fn (array $data, array $record) => $this->verify($record, accept: false, reason: $data['rejection_reason'])),
                Action::make('upload')
                    ->label(fn (array $record): string => filled($record['uploaded_document_id']) ? 'Unggah ulang' : 'Unggah')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->visible(fn (array $record): bool => $this->canUpload($record))
                    ->form([
                        FileUpload::make('file_path')
                            ->label('PDF file')
                            ->disk(InsuranceReceivable::DOCUMENT_DISK)
                            ->directory('insurance-receivable-documents')
                            ->acceptedFileTypes(['application/pdf'])
                            ->preventFilePathTampering()
                            ->storeFileNamesIn('original_file_name')
                            ->required(),
                    ])
                    ->action(function (array $data, array $record): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        app(StoreClaimDocumentAction::class)->handle(
                            insuranceReceivable: $this->getOwnerRecord(),
                            claimDocumentTypeId: (int) $record['document_type_id'],
                            filePath: $this->singleFilePath($data['file_path']),
                            originalFileName: $this->singleFilePath($data['original_file_name'] ?? null),
                            user: $user,
                        );

                        $this->getOwnerRecord()->unsetRelation('documents');
                        $this->resetTable();
                        Notification::make()->success()->title('Claim document saved')->send();
                    }),
            ]);
    }

    /** @param array<string, mixed> $record */
    private function canVerify(array $record): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $record['status'] === ClaimDocumentChecklistItem::STATUS_UPLOADED
            && filled($record['uploaded_document_id'])
            && VerifyClaimDocumentAction::canVerify($user, $this->getOwnerRecord());
    }

    /** @param array<string, mixed> $record */
    private function verify(array $record, bool $accept, ?string $reason = null): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $this->canVerify($record), 403);

        $document = InsuranceReceivableDocument::query()
            ->where('insurance_receivable_id', $this->getOwnerRecord()->id)
            ->findOrFail($record['uploaded_document_id']);

        app(VerifyClaimDocumentAction::class)->handle($document, $user, $accept, $reason);

        $this->resetTable();
        Notification::make()->success()->title($accept ? 'Dokumen diterima' : 'Dokumen ditolak')->send();
    }

    private function checklist(): ClaimDocumentChecklist
    {
        $this->getOwnerRecord()->unsetRelation('documents');

        return app(ResolveClaimDocumentChecklist::class)->handle($this->getOwnerRecord());
    }

    /** @param array<string, mixed> $record */
    private function canUpload(array $record): bool
    {
        return $this->canMutateDocuments()
            && $record['uploadable']
            && $this->getOwnerRecord()->allowsClaimDocumentUpload($record['status']);
    }

    private function canMutateDocuments(): bool
    {
        $user = auth()->user();
        $owner = $this->getOwnerRecord();

        return $user instanceof User
            && $owner instanceof InsuranceReceivable
            && $owner->isWorkflowOrigin()
            && ($user->can('Create:InsuranceReceivableDocument') || $user->can('Update:InsuranceReceivableDocument'))
            && ($user->can('view', $owner) ?? false);
    }

    private function singleFilePath(mixed $value): string
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        return (string) $value;
    }
}
