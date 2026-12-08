<?php

namespace App\Actions\ClaimFollowUp;

use App\Models\ApprovalRequest;
use App\Models\ClaimFollowUp;
use App\Models\ClaimStatus;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tindak lanjut klaim ditolak (Manual Book 4.8): Staf Asuransi submits Ex-Gratia or Tidak Dilanjutkan, Manajer
 * Asuransi approves (ApprovalFinalizationService). An approved Ex-Gratia is finished by recording its outcome.
 * Ex-Gratia money comes in through the normal receivable payment request flow.
 */
class ClaimFollowUpAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly InsuranceReceivableStageLogger $stageLogger,
    ) {}

    public function canCreate(InsuranceReceivable $receivable, User $user): bool
    {
        return $user->hasAnyRole(['insurance_maker', 'super_admin'])
            && ! $receivable->isTerminal()
            && $receivable->claimStatus()->value('code') === ClaimStatus::REJECTED_CODE
            && ! $receivable->claimFollowUps()->whereIn('status', ClaimFollowUp::OPEN_STATUSES)->exists();
    }

    /**
     * @param  array{decision?: string, reason?: string, decision_date?: mixed}  $data
     */
    public function createAndSubmit(InsuranceReceivable $receivable, User $user, array $data): ClaimFollowUp
    {
        return DB::transaction(function () use ($receivable, $user, $data): ClaimFollowUp {
            $receivable = InsuranceReceivable::query()->lockForUpdate()->findOrFail($receivable->id);

            if (! $this->canCreate($receivable, $user)) {
                throw ValidationException::withMessages([
                    'follow_up' => 'Tindak lanjut hanya dapat dibuat Staf Asuransi untuk klaim Ditolak tanpa tindak lanjut lain yang masih terbuka.',
                ]);
            }

            $followUp = $receivable->claimFollowUps()->create([
                ...$this->validated($data),
                'status' => ClaimFollowUp::STATUS_DRAFT,
                'created_by' => $user->id,
            ]);

            return $this->submit($followUp, $user);
        });
    }

    public function canResubmit(ClaimFollowUp $followUp, User $user): bool
    {
        return $user->hasAnyRole(['insurance_maker', 'super_admin'])
            && in_array($followUp->status, [ClaimFollowUp::STATUS_DRAFT, ClaimFollowUp::STATUS_RETURNED], true)
            && ! $followUp->insuranceReceivable->isTerminal();
    }

    /**
     * @param  array{decision?: string, reason?: string, decision_date?: mixed}  $data
     */
    public function resubmit(ClaimFollowUp $followUp, User $user, array $data): ClaimFollowUp
    {
        if (! $this->canResubmit($followUp, $user)) {
            throw ValidationException::withMessages([
                'follow_up' => 'Hanya tindak lanjut draft atau dikembalikan yang dapat diajukan ulang oleh Staf Asuransi.',
            ]);
        }

        return DB::transaction(function () use ($followUp, $user, $data): ClaimFollowUp {
            $followUp->forceFill($this->validated($data))->save();

            return $this->submit($followUp, $user);
        });
    }

    public function approve(ClaimFollowUp $followUp, User $user, ?string $notes = null): ClaimFollowUp
    {
        $this->approvalService->approveCurrentStep($this->activeRequestOrFail($followUp), $user, $notes);

        return $followUp->refresh();
    }

    public function return(ClaimFollowUp $followUp, User $user, ?string $notes = null): ClaimFollowUp
    {
        return $this->close($followUp, $user, $notes, ClaimFollowUp::STATUS_RETURNED, 'claim_follow_up_returned', 'Tindak lanjut dikembalikan ke Staf Asuransi.');
    }

    public function reject(ClaimFollowUp $followUp, User $user, ?string $notes = null): ClaimFollowUp
    {
        return $this->close($followUp, $user, $notes, ClaimFollowUp::STATUS_REJECTED, 'claim_follow_up_rejected', 'Tindak lanjut ditolak Manajer Asuransi.');
    }

    public function canComplete(ClaimFollowUp $followUp, User $user): bool
    {
        return $user->hasAnyRole(['insurance_maker', 'super_admin'])
            && $followUp->decision === ClaimFollowUp::DECISION_EX_GRATIA
            && $followUp->status === ClaimFollowUp::STATUS_APPROVED
            && self::claimIsRejected($followUp);
    }

    /**
     * @param  array{outcome_notes?: string, completed_at?: mixed}  $data
     */
    public function complete(ClaimFollowUp $followUp, User $user, array $data): ClaimFollowUp
    {
        if (! $this->canComplete($followUp, $user)) {
            throw ValidationException::withMessages([
                'follow_up' => 'Hanya Ex-Gratia yang sudah disetujui yang dapat diselesaikan oleh Staf Asuransi.',
            ]);
        }

        if (blank($data['outcome_notes'] ?? null)) {
            throw ValidationException::withMessages(['outcome_notes' => 'Hasil Ex-Gratia wajib diisi.']);
        }

        $completedAt = $this->pastOrToday($data['completed_at'] ?? null, 'completed_at', 'Tanggal selesai');
        self::assertClaimStillRejected($followUp);

        return DB::transaction(function () use ($followUp, $user, $data, $completedAt): ClaimFollowUp {
            $followUp->forceFill([
                'status' => ClaimFollowUp::STATUS_COMPLETED,
                'outcome_notes' => $data['outcome_notes'],
                'completed_at' => $completedAt,
            ])->save();

            $receivable = $followUp->insuranceReceivable;
            $this->stageLogger->log(
                receivable: $receivable,
                event: 'claim_follow_up_completed',
                toStatus: ClaimFollowUp::STATUS_COMPLETED,
                description: "Ex-Gratia selesai: {$data['outcome_notes']}",
                actor: $user,
            );
            $receivable->refreshClaimLifecycleStatus();

            return $followUp->refresh();
        });
    }

    /**
     * A later insurer decision replaces Ditolak; the follow-up no longer applies then.
     */
    public static function claimIsRejected(ClaimFollowUp $followUp): bool
    {
        // Read fresh: a cached receivable may predate the newer decision.
        return ClaimStatus::query()
            ->whereKey(InsuranceReceivable::query()->whereKey($followUp->insurance_receivable_id)->value('claim_status_id'))
            ->value('code') === ClaimStatus::REJECTED_CODE;
    }

    public static function assertClaimStillRejected(ClaimFollowUp $followUp): void
    {
        if (! self::claimIsRejected($followUp)) {
            throw ValidationException::withMessages([
                'follow_up' => 'Status klaim bukan lagi Ditolak; tindak lanjut tidak dapat diproses.',
            ]);
        }
    }

    public function activeRequest(ClaimFollowUp $followUp): ?ApprovalRequest
    {
        return $this->approvalService->latestActiveRequest($followUp, ApprovalRequest::WORKFLOW_CLAIM_FOLLOW_UP);
    }

    private function submit(ClaimFollowUp $followUp, User $user): ClaimFollowUp
    {
        $followUp->forceFill(['status' => ClaimFollowUp::STATUS_SUBMITTED])->save();
        $request = $this->approvalService->submit($followUp, ApprovalRequest::WORKFLOW_CLAIM_FOLLOW_UP, $user, $followUp->reason);

        $this->stageLogger->log(
            receivable: $followUp->insuranceReceivable,
            event: 'claim_follow_up_submitted',
            toStatus: $followUp->decision,
            description: 'Tindak lanjut klaim ditolak diajukan: '.ClaimFollowUp::decisionOptions()[$followUp->decision].". {$followUp->reason}",
            actor: $user,
            approvalRequest: $request,
        );

        return $followUp->refresh();
    }

    private function close(ClaimFollowUp $followUp, User $user, ?string $notes, string $status, string $event, string $description): ClaimFollowUp
    {
        return DB::transaction(function () use ($followUp, $user, $notes, $status, $event, $description): ClaimFollowUp {
            $request = $this->activeRequestOrFail($followUp);

            $request = $status === ClaimFollowUp::STATUS_RETURNED
                ? $this->approvalService->returnCurrentStep($request, $user, $notes)
                : $this->approvalService->rejectCurrentStep($request, $user, $notes);

            $followUp->forceFill(['status' => $status])->save();
            $this->stageLogger->log(
                receivable: $followUp->insuranceReceivable,
                event: $event,
                description: filled($notes) ? "{$description} {$notes}" : $description,
                actor: $user,
                approvalRequest: $request,
            );

            return $followUp->refresh();
        });
    }

    private function activeRequestOrFail(ClaimFollowUp $followUp): ApprovalRequest
    {
        return $this->activeRequest($followUp) ?? throw ValidationException::withMessages([
            'approval' => 'Tidak ada tindak lanjut yang menunggu approval.',
        ]);
    }

    /**
     * @param  array{decision?: string, reason?: string, decision_date?: mixed}  $data
     * @return array{decision: string, reason: string, decision_date: string}
     */
    private function validated(array $data): array
    {
        if (! array_key_exists($data['decision'] ?? '', ClaimFollowUp::decisionOptions())) {
            throw ValidationException::withMessages(['decision' => 'Keputusan harus Ex-Gratia atau Tidak Dilanjutkan.']);
        }

        if (blank($data['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => 'Alasan wajib diisi.']);
        }

        return [
            'decision' => $data['decision'],
            'reason' => $data['reason'],
            'decision_date' => $this->pastOrToday($data['decision_date'] ?? null, 'decision_date', 'Tanggal keputusan'),
        ];
    }

    private function pastOrToday(mixed $date, string $field, string $label): string
    {
        if (blank($date)) {
            throw ValidationException::withMessages([$field => "{$label} wajib diisi."]);
        }

        $parsed = Carbon::parse($date)->startOfDay();

        if ($parsed->isAfter(today())) {
            throw ValidationException::withMessages([$field => "{$label} tidak boleh di masa depan."]);
        }

        return $parsed->toDateString();
    }
}
