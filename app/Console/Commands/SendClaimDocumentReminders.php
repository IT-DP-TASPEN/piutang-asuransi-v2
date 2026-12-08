<?php

namespace App\Console\Commands;

use App\Models\InsuranceReceivable;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Services\InsuranceReceivable\ResolveClaimDocumentChecklist;
use App\Services\Notification\BranchClaimNotifier;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Manual Book Bab 5: reminds KC of outstanding claim documents on the insurer's schedule and flags expiry.
 */
class SendClaimDocumentReminders extends Command
{
    protected $signature = 'claims:send-document-reminders';

    protected $description = 'Send scheduled claim document reminders to KC and mark expired claim documents';

    public function handle(
        ResolveClaimDocumentChecklist $checklistResolver,
        BranchClaimNotifier $notifier,
        InsuranceReceivableStageLogger $stageLogger,
    ): int {
        $reminded = 0;
        $expired = 0;

        InsuranceReceivable::query()
            ->with('insuranceCompany')
            ->where(fn (Builder $query) => $query->whereNull('origin_type')->orWhere('origin_type', InsuranceReceivable::ORIGIN_TYPE_WORKFLOW))
            ->whereNotIn('workflow_status', [InsuranceReceivable::WORKFLOW_STATUS_REJECTED, InsuranceReceivable::WORKFLOW_STATUS_CANCELLED])
            ->whereNotIn('claim_lifecycle_status', InsuranceReceivable::CLOSED_CLAIM_LIFECYCLE_STATUSES)
            ->whereNotNull('submitted_at')
            ->whereNull('documents_completed_at')
            ->whereNull('documents_expired_at')
            ->whereHas('insuranceCompany', fn (Builder $query) => $query
                ->whereNotNull('reminder_interval_days')
                ->orWhereNotNull('document_expiry_value'))
            ->lazyById()
            ->each(function (InsuranceReceivable $receivable) use ($checklistResolver, $notifier, $stageLogger, &$reminded, &$expired): void {
                DB::transaction(function () use ($receivable, $checklistResolver, $notifier, $stageLogger, &$reminded, &$expired): void {
                    $expiresAt = $receivable->documentExpiryDate();
                    $subject = "{$receivable->customer_name} ({$receivable->loan_account_number})";

                    if ($expiresAt !== null && today()->greaterThan($expiresAt)) {
                        $receivable->forceFill(['documents_expired_at' => now()])->save();
                        $stageLogger->log(
                            receivable: $receivable,
                            event: 'claim_documents_expired',
                            description: "Dokumen klaim kedaluwarsa per {$expiresAt->toDateString()}; pengingat dihentikan.",
                        );
                        $notifier->notify(
                            $receivable,
                            'claim_documents_expired',
                            'Dokumen klaim kedaluwarsa',
                            "Batas waktu dokumen klaim {$subject} telah lewat pada {$expiresAt->locale('id')->translatedFormat('d F Y')}. Dokumen masih dapat diunggah.",
                        );
                        $expired++;

                        return;
                    }

                    $day = $receivable->dueDocumentReminderDay();

                    if ($day === null) {
                        return;
                    }

                    $lines = $checklistResolver->handle($receivable)->outstandingDocumentLines();
                    $list = $lines === [] ? 'Semua dokumen sudah diunggah dan menunggu verifikasi.' : "Dokumen yang belum lengkap:\n- ".implode("\n- ", $lines);
                    $deadline = $expiresAt ? "\nBatas waktu: {$expiresAt->locale('id')->translatedFormat('d F Y')}." : '';

                    $channels = $notifier->notify(
                        $receivable,
                        'claim_document_reminder',
                        "Pengingat dokumen klaim (hari ke-{$day})",
                        "Dokumen klaim {$subject} belum lengkap.\n{$list}{$deadline}",
                    );
                    $receivable->documentReminders()->create(['reminder_day' => $day, 'sent_at' => now(), 'channels' => $channels]);
                    $reminded++;
                });
            });

        $this->info("Reminders sent: {$reminded}. Expired: {$expired}.");

        return self::SUCCESS;
    }
}
