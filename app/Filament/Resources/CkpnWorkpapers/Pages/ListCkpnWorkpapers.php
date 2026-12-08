<?php

namespace App\Filament\Resources\CkpnWorkpapers\Pages;

use App\Actions\Ckpn\CreateAllBranchCkpnWorkpapersAction;
use App\Actions\Ckpn\ExportCkpnNominativeAction;
use App\Filament\Resources\CkpnWorkpapers\CkpnWorkpaperResource;
use App\Models\BranchOffice;
use App\Models\CkpnWorkpaper;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListCkpnWorkpapers extends ListRecords
{
    protected static string $resource = CkpnWorkpaperResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->downloadNominativeAction(),
            $this->createAllBranchWorkpapersAction(),
        ];
    }

    private function createAllBranchWorkpapersAction(): Action
    {
        return Action::make('createAllBranchWorkpapers')
            ->label('Create CKPN Workpapers')
            ->form([
                DatePicker::make('period')
                    ->label('Tanggal Cutoff')
                    ->required(),
                $this->branchSelect()
                    ->helperText('Leave empty for all active branches.'),
            ])
            ->visible(fn (): bool => auth()->user()?->can('create', CkpnWorkpaper::class) ?? false)
            ->action(function (array $data): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                try {
                    $workpapers = app(CreateAllBranchCkpnWorkpapersAction::class)->handle($data, $user);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title($this->validationMessage($exception))
                        ->send();

                    $this->halt(true);
                }

                Notification::make()
                    ->success()
                    ->title("{$workpapers->count()} CKPN Workpapers have been queued for generation.")
                    ->send();
            });
    }

    private function downloadNominativeAction(): Action
    {
        return Action::make('downloadNominative')
            ->label('Download Nominatif CKPN')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->modalDescription('One XLSX for the selected branches at the cutoff date, for the manual CKPN journal in core.')
            ->form([
                Select::make('period')
                    ->label('Tanggal Cutoff')
                    ->options(fn (): array => ExportCkpnNominativeAction::periodOptions())
                    ->required(),
                $this->branchSelect()
                    ->helperText('Leave empty for all branches.'),
            ])
            ->modalSubmitActionLabel('Download')
            ->visible(fn (): bool => ($user = auth()->user()) instanceof User && ExportCkpnNominativeAction::canExport($user))
            ->action(function (array $data): ?StreamedResponse {
                $user = auth()->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                try {
                    return app(ExportCkpnNominativeAction::class)->handle($data['period'], $user, $data['branch_office_ids'] ?? []);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title($this->validationMessage($exception))
                        ->send();

                    $this->halt(true);
                }

                return null;
            });
    }

    private function branchSelect(): Select
    {
        return Select::make('branch_office_ids')
            ->label('Kantor Cabang')
            ->multiple()
            ->searchable()
            ->options(fn (): array => BranchOffice::query()
                ->where('is_active', true)
                ->where('branch_code', '!=', '000')
                ->orderBy('branch_code')
                ->get()
                ->mapWithKeys(fn (BranchOffice $branch): array => [$branch->id => "{$branch->branch_code} - {$branch->branch_name}"])
                ->all());
    }

    private function validationMessage(ValidationException $exception): string
    {
        return collect($exception->errors())
            ->flatten()
            ->first() ?: $exception->getMessage();
    }
}
