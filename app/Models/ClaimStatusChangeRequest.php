<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'insurance_receivable_id',
    'from_claim_status_id',
    'to_claim_status_id',
    'reason',
    'decision_date',
    'supporting_document_path',
    'requested_by',
    'approved_by',
    'approved_at',
    'status',
])]
class ClaimStatusChangeRequest extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_SUBMITTED => 'Submitted',
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_REJECTED => 'Rejected',
            self::STATUS_RETURNED => 'Returned',
            self::STATUS_CANCELLED => 'Cancelled',
        ];
    }

    /**
     * The target must be an active decision status. Disetujui and Ditolak are insurer decisions (Manual Book
     * 4.6-4.7): they need the decision date, not in the future, and Ditolak needs its reason for KC.
     */
    public static function assertValidDecision(mixed $toClaimStatusId, mixed $decisionDate, mixed $reason): void
    {
        $code = ClaimStatus::query()
            ->whereKey($toClaimStatusId)
            ->where('is_active', true)
            ->whereIn('code', ClaimStatus::DECISION_CODES)
            ->value('code');

        if ($code === null) {
            throw ValidationException::withMessages([
                'to_claim_status_id' => 'Target claim status must be an active claim decision status.',
            ]);
        }

        if ($code === ClaimStatus::ON_PROCESS_CODE) {
            return;
        }

        if (blank($decisionDate)) {
            throw ValidationException::withMessages([
                'decision_date' => 'Tanggal keputusan asuransi wajib diisi untuk status Disetujui atau Ditolak.',
            ]);
        }

        if (Carbon::parse($decisionDate)->startOfDay()->isAfter(today())) {
            throw ValidationException::withMessages([
                'decision_date' => 'Tanggal keputusan asuransi tidak boleh di masa depan.',
            ]);
        }

        if ($code === ClaimStatus::REJECTED_CODE && blank($reason)) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan penolakan asuransi wajib diisi.',
            ]);
        }
    }

    /**
     * @return BelongsTo<InsuranceReceivable, $this>
     */
    public function insuranceReceivable(): BelongsTo
    {
        return $this->belongsTo(InsuranceReceivable::class);
    }

    /**
     * @return BelongsTo<ClaimStatus, $this>
     */
    public function fromClaimStatus(): BelongsTo
    {
        return $this->belongsTo(ClaimStatus::class, 'from_claim_status_id');
    }

    /**
     * @return BelongsTo<ClaimStatus, $this>
     */
    public function toClaimStatus(): BelongsTo
    {
        return $this->belongsTo(ClaimStatus::class, 'to_claim_status_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return MorphMany<ApprovalRequest, $this>
     */
    public function approvalRequests(): MorphMany
    {
        return $this->morphMany(ApprovalRequest::class, 'approvable');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'decision_date' => 'date',
        ];
    }
}
