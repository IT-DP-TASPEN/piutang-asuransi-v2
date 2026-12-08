<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Staf Asuransi records the date the registered claim went to the insurer: Dalam Proses Asuransi (Manual Book 6.1).
 */
class MarkClaimSentToInsurerAction
{
    public function __construct(
        private readonly InsuranceReceivableStageLogger $stageLogger,
    ) {}

    public static function canMark(InsuranceReceivable $receivable, User $user): bool
    {
        return $user->hasAnyRole(['insurance_maker', 'super_admin'])
            && filled($receivable->claim_number)
            && $receivable->sent_to_insurer_at === null
            && ! $receivable->isTerminal();
    }

    public function handle(InsuranceReceivable $receivable, User $user, mixed $sentAt): InsuranceReceivable
    {
        if (! self::canMark($receivable, $user)) {
            throw ValidationException::withMessages([
                'sent_to_insurer_at' => 'Hanya klaim Terdaftar yang belum dikirim yang dapat ditandai oleh Staf Asuransi.',
            ]);
        }

        if (blank($sentAt)) {
            throw ValidationException::withMessages(['sent_to_insurer_at' => 'Tanggal kirim wajib diisi.']);
        }

        $date = Carbon::parse($sentAt)->startOfDay();

        if ($date->isAfter(today()) || ($receivable->registered_at && $date->lt($receivable->registered_at->copy()->startOfDay()))) {
            throw ValidationException::withMessages([
                'sent_to_insurer_at' => 'Tanggal kirim harus antara tanggal registrasi dan hari ini.',
            ]);
        }

        $receivable->forceFill(['sent_to_insurer_at' => $date->toDateString()])->save();

        $this->stageLogger->log(
            receivable: $receivable,
            event: 'claim_sent_to_insurer',
            description: 'Klaim dikirim ke asuransi pada '.$date->format('d/m/Y').'.',
            actor: $user,
        );

        return $receivable->refresh();
    }
}
