<?php

namespace App\Filament\Resources\InsuranceReceivables\Pages;

use App\Actions\Ckpn\ExportCkpnNominativeAction;
use App\Actions\InsuranceReceivable\ExportInsuranceReceivableReportAction;
use App\Filament\Resources\CkpnWorkpapers\CkpnWorkpaperResource;
use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\ClaimStatus;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListInsuranceReceivables extends ListRecords
{
    public const TAB_ALL = 'semua';

    public const TAB_DOCUMENTS_INCOMPLETE = 'dokumen_belum_lengkap';

    public const TAB_DOCUMENTS_EXPIRY = 'kedaluwarsa';

    public const TAB_APPROVED_UNPAID = 'disetujui_belum_dibayar';

    public const TAB_RECEIVABLE_AGE = 'umur_piutang';

    public const TAB_REJECTED = 'ditolak';

    protected static string $resource = InsuranceReceivableResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('downloadReport')
                ->label('Download Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->authorize('viewAny')
                ->action(fn (): StreamedResponse => $this->downloadReport()),
            Action::make('ckpnNominative')
                ->label('Nominatif CKPN')
                ->icon(Heroicon::OutlinedDocumentChartBar)
                ->color('gray')
                ->url(fn (): string => CkpnWorkpaperResource::getUrl('index'))
                ->visible(fn (): bool => ($user = auth()->user()) instanceof User && ExportCkpnNominativeAction::canExport($user)),
        ];
    }

    public function getTabs(): array
    {
        return [
            self::TAB_ALL => Tab::make('Semua klaim'),
            self::TAB_DOCUMENTS_INCOMPLETE => Tab::make('Dokumen belum lengkap')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->documentsOutstanding()
                    ->whereNull('documents_expired_at')
                    ->with(['insuranceCompany', 'documents.claimDocumentType', 'documents.uploader', 'documents.verifier'])
                    ->withMax('documentReminders', 'sent_at')
                    ->withMax('documentReminders', 'reminder_day')),
            self::TAB_DOCUMENTS_EXPIRY => Tab::make('Mendekati/lewat kedaluwarsa')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereIn('insurance_receivables.id', InsuranceReceivable::documentExpiryNearOrPastIds())
                    ->with('insuranceCompany')),
            self::TAB_APPROVED_UNPAID => Tab::make('Disetujui belum dibayar')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where('claim_lifecycle_status', InsuranceReceivable::CLAIM_LIFECYCLE_DISETUJUI)
                    ->where('remaining_receivable_amount', '>', 0)
                    ->withLatestDecision()
                    ->with(['claimStatus', 'insuranceCompany'])),
            self::TAB_RECEIVABLE_AGE => Tab::make('Umur piutang')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->formedReceivable()),
            // The insurer decision stays Ditolak through Ex-Gratia, so this follows claim_status, not the lifecycle.
            self::TAB_REJECTED => Tab::make('Ditolak & tindak lanjut')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereHas('claimStatus', fn (Builder $query): Builder => $query->where('code', ClaimStatus::REJECTED_CODE))
                    ->withLatestDecision()
                    ->with('latestClaimFollowUp')),
        ];
    }

    private function downloadReport(): StreamedResponse
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return app(ExportInsuranceReceivableReportAction::class)->handle(
            ($this->getCachedTabs()[(string) $this->activeTab] ?? null)?->getLabel() ?? 'Semua klaim',
            $this->getFilteredSortedTableQuery(),
            $this->getTable()->getVisibleColumns(),
            array_map(fn (Indicator $indicator): string => strip_tags((string) $indicator->getLabel()), $this->getTable()->getFilterIndicators()),
            $user,
        );
    }
}
