<?php

namespace App\Data\ClaimDocuments;

use Illuminate\Support\Collection;

final readonly class ClaimDocumentChecklist
{
    /**
     * @param  list<ClaimDocumentChecklistItem>  $items
     * @param  list<string>  $warnings
     * @param  list<string>  $missingDocuments  required documents KC still has to upload: missing or rejected
     * @param  list<string>  $missingDataWarnings
     * @param  list<string>  $applicableAttachments
     */
    public function __construct(
        public array $items,
        public int $uploadedCount,
        public int $acceptedCount,
        public int $requiredUploadCount,
        public bool $complete,
        public array $warnings,
        public array $missingDocuments,
        public array $missingDataWarnings,
        public array $applicableAttachments,
    ) {}

    public function progressLabel(): string
    {
        return "{$this->uploadedCount}/{$this->requiredUploadCount} dokumen diunggah, {$this->acceptedCount} diterima";
    }

    /**
     * Missing and rejected documents, the rejected ones with their reason (for reminders to KC).
     *
     * @return list<string>
     */
    public function outstandingDocumentLines(): array
    {
        return collect($this->items)
            ->filter(fn (ClaimDocumentChecklistItem $item): bool => $item->uploadable && $item->required && in_array($item->status, [
                ClaimDocumentChecklistItem::STATUS_MISSING,
                ClaimDocumentChecklistItem::STATUS_REJECTED,
            ], true))
            ->map(fn (ClaimDocumentChecklistItem $item): string => $item->status === ClaimDocumentChecklistItem::STATUS_REJECTED
                ? "{$item->name} (ditolak: {$item->uploadedDocument?->rejection_reason})"
                : $item->name)
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function tableRecords(): Collection
    {
        return collect($this->items)->map(
            fn (ClaimDocumentChecklistItem $item): array => $item->toArray(),
        );
    }

    public function itemByDocumentTypeId(int $documentTypeId): ?ClaimDocumentChecklistItem
    {
        return collect($this->items)->first(
            fn (ClaimDocumentChecklistItem $item): bool => $item->documentTypeId === $documentTypeId,
        );
    }
}
