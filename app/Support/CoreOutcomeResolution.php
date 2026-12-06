<?php

namespace App\Support;

use App\Models\InsuranceReceivable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Shared rules for manually resolving a Core transaction whose outcome is unknown (D2, D10, D11):
 * the resolver uploads the Core transaction capture, and "not posted" waits until Core has settled.
 */
final class CoreOutcomeResolution
{
    public const SETTLE_MINUTES = 15;

    public static function assertCapture(?string $path, string $directory): void
    {
        $path = (string) $path;

        if (! str_starts_with($path, $directory.'/')
            || str_contains($path, '..')
            || ! Storage::disk(InsuranceReceivable::DOCUMENT_DISK)->exists($path)) {
            throw ValidationException::withMessages(['capture' => 'Upload the Core transaction capture as evidence.']);
        }
    }

    /**
     * @return array{capture_disk: string, capture_path: string}
     */
    public static function capturePayload(string $path): array
    {
        return ['capture_disk' => InsuranceReceivable::DOCUMENT_DISK, 'capture_path' => $path];
    }

    /**
     * Core may still be processing an ambiguous answer (e.g. 07); an empty Core check is only trustworthy after it settles.
     */
    public static function assertSettled(?CarbonInterface $sentAt, string $what): void
    {
        if ($sentAt?->gt(now()->subMinutes(self::SETTLE_MINUTES)) !== false) {
            throw ValidationException::withMessages([
                'outcome' => "Core may still post this {$what}. Check Core again after "
                    .$sentAt?->copy()->addMinutes(self::SETTLE_MINUTES)->format('H:i')
                    .' before resolving it as not posted.',
            ]);
        }
    }
}
