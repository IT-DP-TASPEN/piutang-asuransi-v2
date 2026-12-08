<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Tindak lanjut klaim yang ditolak asuransi (Manual Book 4.8): Ex-Gratia or Tidak Dilanjutkan.
 */
#[Fillable([
    'insurance_receivable_id',
    'decision',
    'reason',
    'decision_date',
    'status',
    'outcome_notes',
    'completed_at',
    'created_by',
    'approved_by',
    'approved_at',
])]
class ClaimFollowUp extends Model
{
    public const DECISION_EX_GRATIA = 'ex_gratia';

    public const DECISION_NOT_CONTINUED = 'not_continued';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_COMPLETED = 'completed';

    /** Every status but rejected keeps the claim's one follow-up slot taken. */
    public const OPEN_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_RETURNED,
        self::STATUS_APPROVED,
        self::STATUS_COMPLETED,
    ];

    /**
     * @return array<string, string>
     */
    public static function decisionOptions(): array
    {
        return [
            self::DECISION_EX_GRATIA => 'Ex-Gratia',
            self::DECISION_NOT_CONTINUED => 'Tidak Dilanjutkan',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_SUBMITTED => 'Menunggu Approval',
            self::STATUS_APPROVED => 'Disetujui',
            self::STATUS_REJECTED => 'Ditolak',
            self::STATUS_RETURNED => 'Dikembalikan',
            self::STATUS_COMPLETED => 'Selesai',
        ];
    }

    /**
     * @return BelongsTo<InsuranceReceivable, $this>
     */
    public function insuranceReceivable(): BelongsTo
    {
        return $this->belongsTo(InsuranceReceivable::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Pejabat yang menyetujui.
     *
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

    protected function casts(): array
    {
        return [
            'decision_date' => 'date',
            'completed_at' => 'date',
            'approved_at' => 'datetime',
        ];
    }
}
