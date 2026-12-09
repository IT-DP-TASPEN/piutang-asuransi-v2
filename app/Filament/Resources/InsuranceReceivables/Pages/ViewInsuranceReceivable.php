<?php

namespace App\Filament\Resources\InsuranceReceivables\Pages;

use App\Actions\ClaimStatusChangeRequest\ApproveClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\CreateAndSubmitClaimStatusChangeFromReceivableAction;
use App\Actions\ClaimStatusChangeRequest\RejectClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\ReturnClaimStatusChangeRequestAction;
use App\Actions\InsuranceReceivable\ApproveInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\CancelInsuranceReceivableAction;
use App\Actions\InsuranceReceivable\CloseAccountingFollowUpAction;
use App\Actions\InsuranceReceivable\ConfirmCollectabilityChangeCompletedAction;
use App\Actions\InsuranceReceivable\DocumentCompletenessAction;
use App\Actions\InsuranceReceivable\MarkClaimSentToInsurerAction;
use App\Actions\InsuranceReceivable\QueueEarlyTerminationAction;
use App\Actions\InsuranceReceivable\RejectInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\ResolveEarlyTerminationManuallyAction;
use App\Actions\InsuranceReceivable\ResolveEarlyTerminationNotPostedAction;
use App\Actions\InsuranceReceivable\ResolveEarlyTerminationTopUpReconciliationAction;
use App\Actions\InsuranceReceivable\ResolveInstallmentRepaymentAction;
use App\Actions\InsuranceReceivable\RetryInstallmentRepaymentAction;
use App\Actions\InsuranceReceivable\ReturnInsuranceReceivableApprovalAction;
use App\Actions\InsuranceReceivable\SubmitManualEarlyTerminationConfirmationAction;
use App\Filament\Resources\ApiIntegrationLogs\ApiIntegrationLogResource;
use App\Filament\Resources\ClaimStatusChangeRequests\Schemas\ClaimStatusChangeRequestForm;
use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Jobs\RunKolekRpaJob;
use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\EarlyTerminationTransaction;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableInstallmentRepayment;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableInquiryDispatcher;
use App\Services\InsuranceReceivable\PostDeathRefundAssessment;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class ViewInsuranceReceivable extends ViewRecord
{
    protected static string $resource = InsuranceReceivableResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->visible(fn (): bool => auth()->user()?->can('update', $this->getRecord()) ?? false),
            ActionGroup::make([
                $this->approveAction(),
                $this->returnToPreviousStepAction(),
                $this->rejectAction(),
                $this->returnAction(),
            ])
                ->label('Approval')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->button()
                ->color('primary')
                ->visible(fn (): bool => $this->hasVisibleApprovalActions()),
            ActionGroup::make([
                $this->retryInquiryAction(),
                $this->retryRpaAction(RunKolekRpaJob::OPERATION_OPER_ACCOUNT),
                $this->retryRpaAction(RunKolekRpaJob::OPERATION_COLLECTABILITY),
                $this->retryRpaAction(RunKolekRpaJob::OPERATION_RESTORE_REPAYMENT_ACCOUNT),
                $this->retryRpaAction(RunKolekRpaJob::OPERATION_RESTORE_COLLECTABILITY),
                $this->retryInstallmentRepaymentAction(),
                $this->resolveInstallmentRepaymentAction(),
                $this->cancelReceivableAction(),
                $this->retryEarlyTerminationAction(),
                $this->resolveEarlyTerminationTopUpReconciliationAction(),
                $this->closeAccountingFollowUpAction(),
                $this->submitManualEarlyTerminationConfirmationAction(),
                $this->resolveEarlyTerminationAction(),
                $this->resolveEarlyTerminationNotPostedAction(),
                $this->confirmCollectabilityChangeAction(),
                Action::make('viewApiLogs')
                    ->label('View API Logs')
                    ->visible(fn (): bool => auth()->user()?->can('ViewAny:ApiIntegrationLog') ?? false)
                    ->url(ApiIntegrationLogResource::getUrl('index')),
            ])
                ->label('System')
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->button()
                ->color('gray')
                ->visible(fn (): bool => $this->hasVisibleSystemActions()),
            ActionGroup::make([
                $this->updateClaimStatusAction(),
                $this->approveClaimStatusAction(),
                $this->rejectClaimStatusAction(),
                $this->returnClaimStatusAction(),
                $this->markSentToInsurerAction(),
            ])
                ->label('Claim Status')
                ->icon(Heroicon::OutlinedTag)
                ->button()
                ->color('warning')
                ->visible(fn (): bool => $this->hasVisibleClaimActions()),
            $this->submitDocumentCompletenessAction(),
        ];
    }

    private function submitDocumentCompletenessAction(): Action
    {
        return Action::make('submitDocumentCompleteness')
            ->label('Ajukan Dokumen Lengkap')
            ->icon(Heroicon::OutlinedDocumentCheck)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('Semua dokumen wajib sudah diterima. Deklarasi Dokumen Lengkap akan diteruskan ke Manajer Asuransi untuk disetujui.')
            ->visible(function (): bool {
                $user = auth()->user();

                return $user instanceof User && app(DocumentCompletenessAction::class)->canSubmit($this->getRecord(), $user);
            })
            ->form([
                Textarea::make('notes')->label('Catatan')->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(DocumentCompletenessAction::class)->submit($this->getRecord(), $user, $data['notes'] ?? null);
                $this->record = $this->getRecord()->refresh();

                Notification::make()->success()->title('Dokumen Lengkap diajukan ke Manajer Asuransi')->send();
            });
    }

    private function approveAction(): Action
    {
        return Action::make('approveApproval')
            ->label(fn (): string => $this->currentApprovalStep()?->isVerification() ? 'Verifikasi' : 'Approve')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canApproveCurrentStep())
            ->form([
                Textarea::make('notes')->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                try {
                    app(ApproveInsuranceReceivableApprovalAction::class)->handle($this->getRecord(), $user, $data['notes'] ?? null);
                    Notification::make()->success()->title('Approval completed')->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('Error approving')
                        ->body($e->getMessage())
                        ->send();
                }
            });
    }

    private function returnToPreviousStepAction(): Action
    {
        return Action::make('returnToPreviousStep')
            ->label('Kembalikan ke step sebelumnya')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canReturnToPreviousStep())
            ->form([
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(ReturnInsuranceReceivableApprovalAction::class)->returnToPreviousStep($this->getRecord(), $user, $data['notes'] ?? null);

                Notification::make()->success()->title('Returned to the previous step')->send();
            });
    }

    private function rejectAction(): Action
    {
        return Action::make('rejectApproval')
            ->label('Reject')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (): bool => (auth()->user()?->can('rejectApproval', $this->getRecord()) ?? false)
                && ! $this->getRecord()->isTerminal()
                && $this->canActOnCurrentApproval()
                && in_array($this->getRecord()->workflow_status, [
                    InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
                    InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
                ], true))
            ->form([
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(RejectInsuranceReceivableApprovalAction::class)->handle($this->getRecord(), $user, $data['notes'] ?? null);

                Notification::make()->success()->title('Approval rejected')->send();
            });
    }

    private function returnAction(): Action
    {
        return Action::make('returnApproval')
            ->label('Return')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (): bool => (auth()->user()?->can('returnApproval', $this->getRecord()) ?? false)
                && ! $this->getRecord()->isTerminal()
                && $this->canActOnCurrentApproval()
                && in_array($this->getRecord()->workflow_status, [
                    InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
                    InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
                ], true))
            ->form([
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(ReturnInsuranceReceivableApprovalAction::class)->handle($this->getRecord(), $user, $data['notes'] ?? null);

                Notification::make()->success()->title('Approval returned')->send();
            });
    }

    private function retryInquiryAction(): Action
    {
        return Action::make('retryInquiry')
            ->label('Retry Inquiry')
            ->requiresConfirmation()
            ->visible(fn (): bool => (auth()->user()?->can('runInquiry', $this->getRecord()) ?? false)
                && $this->getRecord()->canRetryInquiry())
            ->action(function (): void {
                app(InsuranceReceivableInquiryDispatcher::class)->dispatch($this->getRecord(), 'inquiry_retry_queued');

                Notification::make()->success()->title('Loan inquiry retry queued')->send();
            });
    }

    private function retryRpaAction(string $operation): Action
    {
        [$name, $label] = match ($operation) {
            RunKolekRpaJob::OPERATION_OPER_ACCOUNT => ['retryOperAccountRpa', 'Retry OPER Account RPA'],
            RunKolekRpaJob::OPERATION_COLLECTABILITY => ['retryCollectabilityRpa', 'Retry Collectability RPA'],
            RunKolekRpaJob::OPERATION_RESTORE_REPAYMENT_ACCOUNT => ['retryRestoreRepaymentAccountRpa', 'Retry Restore Repayment Account RPA'],
            RunKolekRpaJob::OPERATION_RESTORE_COLLECTABILITY => ['retryRestoreCollectabilityRpa', 'Retry Restore Collectability RPA'],
        };

        return Action::make($name)
            ->label($label)
            ->requiresConfirmation()
            ->modalDescription('Only retry after confirming in Fincloud that no change from the failed attempt is pending, otherwise a duplicate change is submitted.')
            ->visible(fn (): bool => $this->canRetryRpa($operation))
            ->action(function () use ($operation): void {
                RunKolekRpaJob::dispatch($this->getRecord()->id, $operation, auth()->id());

                Notification::make()->success()->title('RPA retry queued')->send();
            });
    }

    private function canRetryRpa(string $operation): bool
    {
        $user = auth()->user();
        $record = $this->getRecord();
        $allowed = match ($operation) {
            RunKolekRpaJob::OPERATION_OPER_ACCOUNT => ($user?->can('approveApproval', $record) ?? false) && $this->canActOnCurrentApproval(),
            RunKolekRpaJob::OPERATION_COLLECTABILITY => $user?->can('confirmCollectabilityChange', $record) ?? false,
            RunKolekRpaJob::OPERATION_RESTORE_REPAYMENT_ACCOUNT => $record->isTerminal()
                ? $user?->can('retryLoanRestore', [$record, 'ExecuteEarlyTermination']) ?? false
                : $user?->can('executeEarlyTermination', $record) ?? false,
            RunKolekRpaJob::OPERATION_RESTORE_COLLECTABILITY => $user?->can('retryLoanRestore', [$record, 'ConfirmCollectabilityChange']) ?? false,
        };

        return $allowed && RunKolekRpaJob::canRetry($record, $operation);
    }

    private function retryEarlyTerminationAction(): Action
    {
        return Action::make('retryEarlyTermination')
            ->label('Retry Early Termination')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Retry reuses proven funding components, then reruns balance, fresh-loan, and Early Termination checks. Use Resolve only when Early Termination has already been executed manually in core.')
            ->visible(fn (): bool => (auth()->user()?->can('executeEarlyTermination', $this->getRecord()) ?? false)
                && ! $this->getRecord()->isTerminal()
                && in_array($this->getRecord()->system_status, [
                    InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_TOP_UP_FAILED,
                    InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_FAILED,
                ], true)
                && $this->canRetryEarlyTerminationCore()
                && ! in_array($this->getRecord()->workflow_status, [
                    InsuranceReceivable::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_PENDING,
                    InsuranceReceivable::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_SUBMITTED,
                ], true))
            ->action(function (): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(QueueEarlyTerminationAction::class)->handle($this->getRecord(), $user);

                Notification::make()->success()->title('Early termination retry queued')->send();
            });
    }

    private function retryInstallmentRepaymentAction(): Action
    {
        return Action::make('retryInstallmentRepayment')
            ->label('Retry Repayment')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('Retry re-inquires loan and balance before posting repayment again. Unknown or already-posted states must use Resolve Repayment.')
            ->visible(fn (): bool => (auth()->user()?->can('retryInstallmentRepayment', $this->getRecord()) ?? false)
                && $this->getRecord()->canRetryInstallmentRepayment())
            ->form([
                Textarea::make('notes')->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(RetryInstallmentRepaymentAction::class)->handle($this->getRecord(), $user, $data['notes'] ?? null);
                $this->record = $this->getRecord()->refresh();

                Notification::make()->success()->title('Installment repayment retried')->send();
            });
    }

    private function resolveInstallmentRepaymentAction(): Action
    {
        return Action::make('resolveInstallmentRepayment')
            ->label('Resolve Repayment')
            ->color('warning')
            ->modalDescription('Check the repayment in Core and upload the capture. Posted: enter its Core journal number; the app also verifies that loan outstanding decreased. Not posted: only for an unknown Core outcome, 15 minutes after it was sent; Retry Repayment becomes available.')
            ->visible(fn (): bool => (auth()->user()?->can('resolveInstallmentRepayment', $this->getRecord()) ?? false)
                && $this->getRecord()->canResolveInstallmentRepayment())
            ->form([
                Select::make('outcome')
                    ->label('Core outcome')
                    ->options([
                        InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_POSTED => 'Posted in Core',
                        InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_NOT_POSTED => 'Not posted in Core',
                    ])
                    ->live()
                    ->required(),
                TextInput::make('journal_id')
                    ->label('Core journal number')
                    ->visible(fn ($get): bool => $get('outcome') === InsuranceReceivableInstallmentRepayment::RESOLUTION_OUTCOME_POSTED)
                    ->required()
                    ->maxLength(255),
                $this->coreCaptureUpload(ResolveInstallmentRepaymentAction::CAPTURE_DIRECTORY),
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(ResolveInstallmentRepaymentAction::class)->handle(
                    $this->getRecord(),
                    $user,
                    $data['notes'],
                    $data['outcome'],
                    $this->coreCapturePath($data),
                    $data['journal_id'] ?? null,
                );
                $this->record = $this->getRecord()->refresh();

                Notification::make()->success()->title('Installment repayment resolved')->send();
            });
    }

    private function coreCaptureUpload(string $directory): FileUpload
    {
        return FileUpload::make('capture_path')
            ->label('Core transaction capture')
            ->disk(InsuranceReceivable::DOCUMENT_DISK)
            ->directory($directory)
            ->acceptedFileTypes(['application/pdf', 'image/png', 'image/jpeg'])
            ->preventFilePathTampering()
            ->required();
    }

    private function coreCapturePath(array $data): string
    {
        $capture = $data['capture_path'] ?? '';

        return (string) (is_array($capture) ? reset($capture) : $capture);
    }

    private function resolveEarlyTerminationTopUpReconciliationAction(): Action
    {
        return Action::make('resolveEarlyTerminationTopUpReconciliation')
            ->label('Resolve Top Up Transaction')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('Resolve only after verifying the exact GL reference in Core and uploading its capture. OPER balance does not prove this transaction posted. Not posted is accepted 15 minutes after the transaction was sent.')
            ->visible(fn (): bool => (auth()->user()?->can('reconcileEarlyTerminationTopUp', $this->getRecord()) ?? false))
            ->form([
                Select::make('purpose')
                    ->label('Component')
                    ->options(fn (): array => $this->getRecord()
                        ->glToGlTransactions()
                        ->awaitingReconciliation()
                        ->whereIn('purpose', InsuranceReceivable::reconcilableGlPurposes())
                        ->oldest('id')
                        ->get()
                        // Keyed by purpose, so the latest attempt wins (the one the action resolves); another stuck refund appears after it is resolved.
                        ->mapWithKeys(fn (GlToGlTransaction $transaction): array => [
                            $transaction->purpose => collect([
                                match ($transaction->purpose) {
                                    GlToGlTransaction::PURPOSE_EARLY_TERMINATION_FLAT_SPREAD_TOP_UP => 'LSA',
                                    GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND => 'Post-death refund',
                                    default => 'PiutangAsuransi',
                                },
                                $transaction->reference_number,
                                'IDR '.($transaction->request_payload['amount'] ?? '-'),
                            ])->join(' | '),
                        ])
                        ->all())
                    ->required(),
                Select::make('outcome')
                    ->label('Manual decision')
                    ->options([
                        GlToGlTransaction::RESOLUTION_OUTCOME_POSTED => 'Mark as Posted',
                        GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED => 'Mark as Not Posted',
                    ])
                    ->required(),
                $this->coreCaptureUpload(ResolveEarlyTerminationTopUpReconciliationAction::CAPTURE_DIRECTORY),
                Textarea::make('notes')
                    ->label('Reconciliation reason')
                    ->required()
                    ->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                try {
                    app(ResolveEarlyTerminationTopUpReconciliationAction::class)
                        ->handle($this->getRecord(), $data['purpose'], $data['outcome'], $user, $data['notes'] ?? null, $this->coreCapturePath($data));
                    $this->record = $this->getRecord()->refresh();

                    Notification::make()->success()->title('Top up reconciliation resolved')->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('Error resolving top up reconciliation')
                        ->body($e->getMessage())
                        ->send();
                }
            });
    }

    private function closeAccountingFollowUpAction(): Action
    {
        return Action::make('closeAccountingFollowUp')
            ->label('Close Accounting Follow-up')
            ->color('warning')
            ->modalDescription('Settle every listed journal in Core first: refunded manually (with its Core reference) or not required. Upload the evidence. Journals closed here are never refunded again for this loan.')
            ->visible(fn (): bool => auth()->user()?->can('closeAccountingFollowUp', $this->getRecord()) ?? false)
            ->fillForm(function (): array {
                // One row per listed journal not yet settled for the loan; Accounting may add journals it settled besides these.
                return ['dispositions' => CloseAccountingFollowUpAction::listedJournals($this->openedFollowUp())
                    ->diff(app(PostDeathRefundAssessment::class)->settledJournals($this->getRecord()))
                    ->map(fn (string $journal): array => ['journal_number' => $journal])->values()->all()];
            })
            ->form([
                Repeater::make('dispositions')
                    ->schema([
                        TextInput::make('journal_number')->required()->maxLength(255),
                        Select::make('disposition')
                            ->options([
                                CloseAccountingFollowUpAction::DISPOSITION_REFUNDED_MANUALLY => 'Refunded manually',
                                CloseAccountingFollowUpAction::DISPOSITION_NOT_REQUIRED => 'Not required',
                            ])
                            ->live()
                            ->required(),
                        TextInput::make('core_reference')
                            ->label('Core reference of the manual refund')
                            ->required(fn ($get): bool => $get('disposition') === CloseAccountingFollowUpAction::DISPOSITION_REFUNDED_MANUALLY)
                            ->maxLength(255),
                    ])
                    ->columns(3)
                    ->defaultItems(0),
                Select::make('installment_disposition')
                    ->label('Bank installment posted from OPER')
                    ->helperText(fn (): string => 'Installment '.($this->openedFollowUp()['installment_repayment']['amount'] ?? '').' (journal '.($this->openedFollowUp()['installment_repayment']['journal_id'] ?? 'unknown').').')
                    ->options([
                        CloseAccountingFollowUpAction::INSTALLMENT_RECOVERED => 'Recovered in Core',
                        CloseAccountingFollowUpAction::INSTALLMENT_ABSORBED_BY_BANK => 'Absorbed by the bank',
                    ])
                    ->live()
                    ->required()
                    ->visible(fn (): bool => ($this->openedFollowUp()['installment_repayment'] ?? null) !== null),
                TextInput::make('installment_core_reference')
                    ->label('Core reference of the recovery')
                    ->required(fn ($get): bool => $get('installment_disposition') === CloseAccountingFollowUpAction::INSTALLMENT_RECOVERED)
                    ->visible(fn ($get): bool => $get('installment_disposition') === CloseAccountingFollowUpAction::INSTALLMENT_RECOVERED)
                    ->maxLength(255),
                Checkbox::make('nothing_owed_confirmed')
                    ->label('I checked Core: no post-death payment needed a refund')
                    ->visible(fn (): bool => ($this->openedFollowUp()['assessed'] ?? true) === false),
                $this->coreCaptureUpload(CloseAccountingFollowUpAction::CAPTURE_DIRECTORY)->label('Evidence'),
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(CloseAccountingFollowUpAction::class)->handle(
                    $this->getRecord(), $user, $data['notes'], $this->coreCapturePath($data), array_values($data['dispositions'] ?? []), (bool) ($data['nothing_owed_confirmed'] ?? false),
                    ['disposition' => $data['installment_disposition'] ?? null, 'core_reference' => $data['installment_core_reference'] ?? null],
                );
                $this->record = $this->getRecord()->refresh();

                Notification::make()->success()->title('Accounting follow-up closed')->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function openedFollowUp(): array
    {
        return $this->getRecord()->stageLogs()->where('event', InsuranceReceivable::EVENT_ACCOUNTING_FOLLOW_UP_OPENED)->first()?->metadata ?? [];
    }

    private function submitManualEarlyTerminationConfirmationAction(): Action
    {
        return Action::make('submitManualEarlyTerminationConfirmation')
            ->label('Submit Manual Early Termination Confirmation')
            ->requiresConfirmation()
            ->modalDescription('Submit only after Accounting Maker has executed Early Termination manually in core. This only forwards the confirmation to Accounting Approver.')
            ->visible(fn (): bool => (auth()->user()?->can('submitManualEarlyTerminationConfirmation', $this->getRecord()) ?? false)
                && $this->getRecord()->canSubmitManualEarlyTerminationConfirmation())
            ->form([
                Textarea::make('notes')->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(SubmitManualEarlyTerminationConfirmationAction::class)
                    ->handle($this->getRecord(), $user, $data['notes'] ?? null);
                $this->record = $this->getRecord()->refresh();

                Notification::make()->success()->title('Manual Early Termination confirmation submitted')->send();
            });
    }

    private function cancelReceivableAction(): Action
    {
        return Action::make('cancelReceivable')
            ->label('Cancel')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (): bool => (auth()->user()?->can('cancel', $this->getRecord()) ?? false)
                && $this->getRecord()->canCancelFailedInquiry())
            ->form([
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(CancelInsuranceReceivableAction::class)->handle($this->getRecord(), $user, $data['notes']);
                $this->record = $this->getRecord()->refresh();

                Notification::make()->success()->title('Insurance receivable cancelled')->send();
            });
    }

    private function resolveEarlyTerminationAction(): Action
    {
        return Action::make('resolveEarlyTermination')
            ->label('Verify & Resolve Early Termination')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('Use this only after Early Termination has been executed manually in core. The app only verifies the loan account through inquiry and resolves it when core returns response code 77 (Data Not Found). When the last Core attempt is unknown, upload the Core capture.')
            ->visible(fn (): bool => (auth()->user()?->can('resolveEarlyTermination', $this->getRecord()) ?? false)
                && $this->getRecord()->canResolveEarlyTermination())
            ->form(fn (): array => $this->latestEarlyTerminationAttemptIsAmbiguous()
                ? [
                    $this->coreCaptureUpload(ResolveEarlyTerminationNotPostedAction::CAPTURE_DIRECTORY),
                    Textarea::make('notes')->required()->maxLength(65535),
                ]
                : [Textarea::make('notes')->maxLength(65535)])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                try {
                    app(ResolveEarlyTerminationManuallyAction::class)->handle($this->getRecord(), $user, $data['notes'] ?? null, $this->coreCapturePath($data) ?: null);
                    $this->record = $this->getRecord()->refresh();

                    Notification::make()->success()->title('Early termination resolved')->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('Error resolving early termination')
                        ->body($e->getMessage())
                        ->send();
                }
            });
    }

    private function resolveEarlyTerminationNotPostedAction(): Action
    {
        return Action::make('resolveEarlyTerminationNotPosted')
            ->label('Resolve Early Termination as Not Posted')
            ->color('warning')
            ->modalDescription('Use only when Core has no record of this Early Termination, 15 minutes after it was sent. Upload the Core capture; Retry Early Termination becomes available.')
            ->visible(fn (): bool => $this->canResolveEarlyTerminationNotPosted())
            ->form([
                $this->coreCaptureUpload(ResolveEarlyTerminationNotPostedAction::CAPTURE_DIRECTORY),
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(ResolveEarlyTerminationNotPostedAction::class)->handle($this->getRecord(), $user, $data['notes'], $this->coreCapturePath($data));
                $this->record = $this->getRecord()->refresh();

                Notification::make()->success()->title('Early termination marked as not posted')->send();
            });
    }

    private function canResolveEarlyTerminationNotPosted(): bool
    {
        return (auth()->user()?->can('resolveEarlyTermination', $this->getRecord()) ?? false)
            && $this->latestEarlyTerminationAttemptIsAmbiguous();
    }

    private function latestEarlyTerminationAttemptIsAmbiguous(): bool
    {
        return $this->getRecord()->earlyTerminationTransactions()->latest('id')->first()?->awaitsReconciliation() === true;
    }

    private function confirmCollectabilityChangeAction(): Action
    {
        return Action::make('confirmCollectabilityChange')
            ->label('Confirm Collectability & OPER Change')
            ->requiresConfirmation()
            ->modalDescription('Before confirming, approve the RPA collectability change (5, Manual) in Fincloud. Fresh loan inquiry verifies collectability 5 and the branch OPER repayment account.')
            ->visible(fn (): bool => (auth()->user()?->can('confirmCollectabilityChange', $this->getRecord()) ?? false)
                && ! $this->getRecord()->isTerminal()
                && $this->getRecord()->workflow_status === InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING
                && $this->awaitsItVerification())
            ->action(function (): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                try {
                    $receivable = app(ConfirmCollectabilityChangeCompletedAction::class)->handle($this->getRecord(), $user);
                    $this->record = $receivable;

                    Notification::make()->success()->title('Collectability and OPER change confirmed')->send();
                } catch (\Throwable $e) {
                    $message = (string) ($e instanceof ValidationException
                        ? collect($e->errors())->flatten()->first()
                        : $e->getMessage());
                    Notification::make()->danger()->title('IT changes confirmation blocked')->body($message)->send();
                }
            });
    }

    private function updateClaimStatusAction(): Action
    {
        return Action::make('updateClaimStatus')
            ->label('Update Claim Status')
            ->visible(fn (): bool => (auth()->user()?->can('Create:ClaimStatusChangeRequest') ?? false)
                && (auth()->user()?->can('Submit:ClaimStatusChangeRequest') ?? false)
                && $this->getRecord()->isFormed()
                && ! $this->getRecord()->isClaimStatusLocked()
                && ! $this->hasOpenClaimStatusRequest())
            ->form([
                TextInput::make('current_claim_status')
                    ->default(fn () => $this->getRecord()->claimStatus?->name)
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
                Textarea::make('reason')->maxLength(65535),
                FileUpload::make('supporting_document_path')
                    ->label('Supporting document')
                    ->disk('local')
                    ->directory('claim-status-change-documents')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                    ->preventFilePathTampering(),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                app(CreateAndSubmitClaimStatusChangeFromReceivableAction::class)->handle($this->getRecord(), $user, $data);

                Notification::make()->success()->title('Claim status update submitted')->send();
            });
    }

    private function markSentToInsurerAction(): Action
    {
        return Action::make('markSentToInsurer')
            ->label('Tandai dikirim ke asuransi')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->visible(function (): bool {
                $user = auth()->user();

                return $user instanceof User && MarkClaimSentToInsurerAction::canMark($this->getRecord(), $user);
            })
            ->form([
                DatePicker::make('sent_to_insurer_at')
                    ->label('Tanggal kirim')
                    ->default(today())
                    ->maxDate(today())
                    ->required(),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                $this->record = app(MarkClaimSentToInsurerAction::class)->handle($this->getRecord(), $user, $data['sent_to_insurer_at']);

                Notification::make()->success()->title('Klaim ditandai dikirim ke asuransi')->send();
            });
    }

    private function approveClaimStatusAction(): Action
    {
        return Action::make('approveClaimStatusUpdate')
            ->label('Approve Claim Status Update')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canActOnPendingClaimStatus('approve'))
            ->form([
                Textarea::make('notes')->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();
                $request = $this->pendingClaimStatusRequest();

                if ($user instanceof User && $request instanceof ClaimStatusChangeRequest) {
                    app(ApproveClaimStatusChangeRequestAction::class)->handle($request, $user, $data['notes'] ?? null);
                }

                Notification::make()->success()->title('Claim status update approved')->send();
            });
    }

    private function rejectClaimStatusAction(): Action
    {
        return Action::make('rejectClaimStatusUpdate')
            ->label('Reject Claim Status Update')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canActOnPendingClaimStatus('reject'))
            ->form([
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();
                $request = $this->pendingClaimStatusRequest();

                if ($user instanceof User && $request instanceof ClaimStatusChangeRequest) {
                    app(RejectClaimStatusChangeRequestAction::class)->handle($request, $user, $data['notes'] ?? null);
                }

                Notification::make()->success()->title('Claim status update rejected')->send();
            });
    }

    private function returnClaimStatusAction(): Action
    {
        return Action::make('returnClaimStatusUpdate')
            ->label('Return Claim Status Update')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canActOnPendingClaimStatus('returnRequest'))
            ->form([
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();
                $request = $this->pendingClaimStatusRequest();

                if ($user instanceof User && $request instanceof ClaimStatusChangeRequest) {
                    app(ReturnClaimStatusChangeRequestAction::class)->handle($request, $user, $data['notes'] ?? null);
                }

                Notification::make()->success()->title('Claim status update returned')->send();
            });
    }

    private function hasVisibleApprovalActions(): bool
    {
        $user = auth()->user();
        $record = $this->getRecord();
        $approvalPending = in_array($record->workflow_status, [
            InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
            InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
        ], true);

        $canAct = $this->canActOnCurrentApproval();
        $canReject = ($user?->can('rejectApproval', $record) ?? false) && ! $record->isTerminal() && $approvalPending && $canAct;
        $canReturn = ($user?->can('returnApproval', $record) ?? false) && ! $record->isTerminal() && $approvalPending && $canAct;

        return $this->canApproveCurrentStep() || $this->canReturnToPreviousStep() || $canReject || $canReturn;
    }

    /**
     * Approve/Verifikasi on the claim, IT and Accounting chains. The IT staff step runs Confirm Collectability instead.
     */
    private function canApproveCurrentStep(): bool
    {
        $record = $this->getRecord();
        $request = app(ApprovalService::class)->latestActiveRequest($record);

        return $request !== null
            && (auth()->user()?->can('approveApproval', $record) ?? false)
            && ! $record->isTerminal()
            && $this->canActOnCurrentApproval()
            && InsuranceReceivable::approvalWorkflowStatus($request->workflow_code) === $record->workflow_status
            && ! ($request->workflow_code === ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION && $this->currentApprovalStep()?->isVerification());
    }

    private function canReturnToPreviousStep(): bool
    {
        $user = auth()->user();
        $record = $this->getRecord();
        $request = app(ApprovalService::class)->latestActiveRequest($record);

        return $user instanceof User
            && $request !== null
            && $user->can('returnApproval', $record)
            && ! $record->isTerminal()
            && InsuranceReceivable::approvalWorkflowStatus($request->workflow_code) === $record->workflow_status
            && app(ApprovalService::class)->canReturnToPreviousStep($request, $user);
    }

    /**
     * Staf IT's step, or a pre-Phase-2 receivable with no IT request yet (Confirm backfills it).
     */
    private function awaitsItVerification(): bool
    {
        if (app(ApprovalService::class)->latestActiveRequest($this->getRecord(), ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION) === null) {
            return true;
        }

        return $this->currentApprovalStep()?->isVerification() === true && $this->canActOnCurrentApproval();
    }

    private function currentApprovalStep(): ?ApprovalStep
    {
        $request = app(ApprovalService::class)->latestActiveRequest($this->getRecord());

        return $request?->steps()->where('status', ApprovalStep::STATUS_PENDING)->orderBy('step_order')->first();
    }

    private function hasVisibleSystemActions(): bool
    {
        $user = auth()->user();
        $record = $this->getRecord();

        $canRetryInquiry = ($user?->can('runInquiry', $record) ?? false)
            && $record->canRetryInquiry();

        $canRetryEarlyTermination = ($user?->can('executeEarlyTermination', $record) ?? false)
            && ! $record->isTerminal()
            && in_array($record->system_status, [
                InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_TOP_UP_FAILED,
                InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_FAILED,
            ], true)
            && $this->canRetryEarlyTerminationCore()
            && ! in_array($record->workflow_status, [
                InsuranceReceivable::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_PENDING,
                InsuranceReceivable::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_SUBMITTED,
            ], true);

        $canCancel = ($user?->can('cancel', $record) ?? false)
            && $record->canCancelFailedInquiry();

        $canSubmitManualEarlyTerminationConfirmation = ($user?->can('submitManualEarlyTerminationConfirmation', $record) ?? false)
            && $record->canSubmitManualEarlyTerminationConfirmation();

        $canResolveEarlyTermination = ($user?->can('resolveEarlyTermination', $record) ?? false)
            && $record->canResolveEarlyTermination();

        $canResolveEarlyTerminationTopUpReconciliation = ($user?->can('reconcileEarlyTerminationTopUp', $record) ?? false)
            && $record->canReconcileEarlyTerminationTopUp();

        $canCloseAccountingFollowUp = $user?->can('closeAccountingFollowUp', $record) ?? false;

        $canRetryInstallmentRepayment = ($user?->can('retryInstallmentRepayment', $record) ?? false)
            && $record->canRetryInstallmentRepayment();

        $canResolveInstallmentRepayment = ($user?->can('resolveInstallmentRepayment', $record) ?? false)
            && $record->canResolveInstallmentRepayment();

        return $canRetryInquiry
            || $this->canResolveEarlyTerminationNotPosted()
            || $this->canRetryRpa(RunKolekRpaJob::OPERATION_OPER_ACCOUNT)
            || $this->canRetryRpa(RunKolekRpaJob::OPERATION_COLLECTABILITY)
            || $this->canRetryRpa(RunKolekRpaJob::OPERATION_RESTORE_REPAYMENT_ACCOUNT)
            || $this->canRetryRpa(RunKolekRpaJob::OPERATION_RESTORE_COLLECTABILITY)
            || $canRetryInstallmentRepayment
            || $canResolveInstallmentRepayment
            || $canCancel
            || $canRetryEarlyTermination
            || $canResolveEarlyTerminationTopUpReconciliation
            || $canCloseAccountingFollowUp
            || $canSubmitManualEarlyTerminationConfirmation
            || $canResolveEarlyTermination
            || (($user?->can('confirmCollectabilityChange', $record) ?? false)
                && ! $record->isTerminal()
                && $record->workflow_status === InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING)
            || ($user?->can('ViewAny:ApiIntegrationLog') ?? false);
    }

    private function canRetryEarlyTerminationCore(): bool
    {
        $latest = $this->getRecord()
            ->earlyTerminationTransactions()
            ->latest('id')
            ->first();

        return ! $latest instanceof EarlyTerminationTransaction || $latest->canRetry();
    }

    private function canActOnCurrentApproval(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        $request = app(ApprovalService::class)->latestActiveRequest($this->getRecord());

        return $request !== null && app(ApprovalService::class)->canActOnCurrentStep($request, $user);
    }

    private function hasVisibleClaimActions(): bool
    {
        $user = auth()->user();

        $canCreateRequest = ($user?->can('Create:ClaimStatusChangeRequest') ?? false)
            && ($user?->can('Submit:ClaimStatusChangeRequest') ?? false)
            && $this->getRecord()->isFormed()
            && ! $this->hasOpenClaimStatusRequest();

        return $canCreateRequest
            || ($user instanceof User && MarkClaimSentToInsurerAction::canMark($this->getRecord(), $user))
            || $this->canActOnPendingClaimStatus('approve')
            || $this->canActOnPendingClaimStatus('reject')
            || $this->canActOnPendingClaimStatus('returnRequest');
    }

    private function pendingClaimStatusRequest(): ?ClaimStatusChangeRequest
    {
        return $this->getRecord()
            ->claimStatusChangeRequests()
            ->where('status', ClaimStatusChangeRequest::STATUS_SUBMITTED)
            ->latest('id')
            ->first();
    }

    private function hasOpenClaimStatusRequest(): bool
    {
        return $this->getRecord()
            ->claimStatusChangeRequests()
            ->whereIn('status', [
                ClaimStatusChangeRequest::STATUS_DRAFT,
                ClaimStatusChangeRequest::STATUS_SUBMITTED,
                ClaimStatusChangeRequest::STATUS_RETURNED,
            ])
            ->exists();
    }

    private function canActOnPendingClaimStatus(string $ability): bool
    {
        $user = auth()->user();
        $request = $this->pendingClaimStatusRequest();

        return $user instanceof User
            && $request instanceof ClaimStatusChangeRequest
            && ! $this->getRecord()->isTerminal()
            // A finished claim can still have its stale request rejected or returned, never approved.
            && ($ability !== 'approve' || ! $this->getRecord()->isClaimStatusLocked())
            && $user->can($ability, $request);
    }
}
