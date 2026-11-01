<?php

namespace App\Filament\Resources\CkpnWorkpapers\Pages;

use App\Actions\Ckpn\RecalculateCkpnWorkpaperAction;
use App\Actions\CkpnWorkpaper\ApproveCkpnWorkpaperAction;
use App\Actions\CkpnWorkpaper\RejectCkpnWorkpaperAction;
use App\Actions\CkpnWorkpaper\ReturnCkpnWorkpaperAction;
use App\Actions\CkpnWorkpaper\SubmitCkpnWorkpaperAction;
use App\Filament\Resources\CkpnWorkpapers\CkpnWorkpaperResource;
use App\Jobs\GenerateCkpnWorkpaperJob;
use App\Models\ApprovalRequest;
use App\Models\CkpnWorkpaper;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class ViewCkpnWorkpaper extends ViewRecord
{
    protected static string $resource = CkpnWorkpaperResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                $this->retryGenerationAction(),
                $this->recalculateAction(),
                $this->submitAction(),
            ])
                ->label('Workpaper')
                ->icon(Heroicon::OutlinedDocumentText)
                ->button()
                ->color('primary')
                ->visible(fn (): bool => $this->hasVisibleWorkpaperActions()),
            ActionGroup::make([
                $this->approveAction(),
                $this->rejectAction(),
                $this->returnAction(),
            ])
                ->label('Approval')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->button()
                ->color('success')
                ->visible(fn (): bool => $this->hasVisibleApprovalActions()),
        ];
    }

    private function retryGenerationAction(): Action
    {
        return Action::make('retryGeneration')
            ->label('Retry Generation')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canRetryGeneration())
            ->action(function (): void {
                $user = auth()->user();

                if (! ($user?->can('generate', $this->workpaper()) ?? false)) {
                    abort(403);
                }

                $workpaper = $this->workpaper();
                $queued = CkpnWorkpaper::query()
                    ->whereKey($workpaper->id)
                    ->where('status', CkpnWorkpaper::STATUS_GENERATION_FAILED)
                    ->update([
                        'status' => CkpnWorkpaper::STATUS_GENERATION_QUEUED,
                        'last_error_message' => null,
                    ]) === 1;

                if (! $queued) {
                    Notification::make()->warning()->title('CKPN generation is no longer failed.')->send();

                    return;
                }

                GenerateCkpnWorkpaperJob::dispatch($workpaper->id)->afterCommit();
                $this->refreshWorkpaperData();

                Notification::make()->success()->title('CKPN generation retry queued')->send();
            });
    }

    private function recalculateAction(): Action
    {
        return Action::make('recalculate')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canRecalculate())
            ->action(function (): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                try {
                    app(RecalculateCkpnWorkpaperAction::class)->handle($this->workpaper(), $user);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(collect($exception->errors())->flatten()->first() ?: $exception->getMessage())
                        ->send();

                    return;
                }

                $this->refreshWorkpaperData();

                Notification::make()->success()->title('CKPN workpaper recalculated')->send();
            });
    }

    private function submitAction(): Action
    {
        return Action::make('submit')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canSubmit())
            ->form([
                Textarea::make('notes')->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    return;
                }

                app(SubmitCkpnWorkpaperAction::class)->handle($this->workpaper(), $user, $data['notes'] ?? null);
                $this->refreshWorkpaperData();

                Notification::make()->success()->title('CKPN workpaper submitted')->send();
            });
    }

    private function approveAction(): Action
    {
        return Action::make('approve')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canApprove())
            ->form([
                Textarea::make('notes')->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    return;
                }

                app(ApproveCkpnWorkpaperAction::class)->handle($this->workpaper(), $user, $data['notes'] ?? null);
                $this->refreshWorkpaperData();

                Notification::make()->success()->title('CKPN workpaper approved')->send();
            });
    }

    private function rejectAction(): Action
    {
        return Action::make('reject')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canReject())
            ->form([
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    return;
                }

                app(RejectCkpnWorkpaperAction::class)->handle($this->workpaper(), $user, $data['notes'] ?? null);
                $this->refreshWorkpaperData();

                Notification::make()->success()->title('CKPN workpaper rejected')->send();
            });
    }

    private function returnAction(): Action
    {
        return Action::make('returnRequest')
            ->label('Return')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->canReturn())
            ->form([
                Textarea::make('notes')->required()->maxLength(65535),
            ])
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    return;
                }

                app(ReturnCkpnWorkpaperAction::class)->handle($this->workpaper(), $user, $data['notes'] ?? null);
                $this->refreshWorkpaperData();

                Notification::make()->success()->title('CKPN workpaper returned')->send();
            });
    }

    private function hasVisibleWorkpaperActions(): bool
    {
        return $this->canRetryGeneration() || $this->canRecalculate() || $this->canSubmit();
    }

    private function hasVisibleApprovalActions(): bool
    {
        return $this->canApprove() || $this->canReject() || $this->canReturn();
    }

    private function canRetryGeneration(): bool
    {
        return (auth()->user()?->can('generate', $this->workpaper()) ?? false)
            && $this->workpaper()->status === CkpnWorkpaper::STATUS_GENERATION_FAILED;
    }

    private function canRecalculate(): bool
    {
        return (auth()->user()?->can('recalculate', $this->workpaper()) ?? false)
            && in_array($this->workpaper()->status, [
                CkpnWorkpaper::STATUS_DRAFT,
                CkpnWorkpaper::STATUS_GENERATED,
                CkpnWorkpaper::STATUS_RETURNED,
            ], true);
    }

    private function canSubmit(): bool
    {
        return (auth()->user()?->can('submit', $this->workpaper()) ?? false)
            && in_array($this->workpaper()->status, CkpnWorkpaper::submittableStatuses(), true)
            && $this->workpaper()->items()->exists()
            && ! $this->workpaper()
                ->approvalRequests()
                ->where('workflow_code', ApprovalRequest::WORKFLOW_MONTHLY_CKPN_WORKPAPER)
                ->where('status', ApprovalRequest::STATUS_SUBMITTED)
                ->exists();
    }

    private function canApprove(): bool
    {
        return (auth()->user()?->can('approve', $this->workpaper()) ?? false)
            && $this->workpaper()->status === CkpnWorkpaper::STATUS_SUBMITTED;
    }

    private function canReject(): bool
    {
        return (auth()->user()?->can('reject', $this->workpaper()) ?? false)
            && $this->workpaper()->status === CkpnWorkpaper::STATUS_SUBMITTED;
    }

    private function canReturn(): bool
    {
        return (auth()->user()?->can('returnRequest', $this->workpaper()) ?? false)
            && $this->workpaper()->status === CkpnWorkpaper::STATUS_SUBMITTED;
    }

    private function workpaper(): CkpnWorkpaper
    {
        $record = $this->getRecord();

        if (! $record instanceof CkpnWorkpaper) {
            abort(404);
        }

        return $record;
    }

    private function refreshWorkpaperData(): void
    {
        $this->record = $this->workpaper()->refresh();
    }
}
