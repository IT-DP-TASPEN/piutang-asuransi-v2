<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'approval_request_id',
    'step_order',
    'role_name',
    'assigned_user_id',
    'status',
    'acted_by',
    'acted_at',
    'notes',
])]
class ApprovalStep extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_SKIPPED = 'skipped';

    /**
     * Staff steps of the Manual Book chains: they verify ("Verifikasi") before their manager approves.
     */
    public const VERIFIER_ROLES = ['business_maker', 'insurance_maker', 'it_maker', 'accounting_maker'];

    public function isVerification(): bool
    {
        return in_array($this->role_name, self::VERIFIER_ROLES, true);
    }

    /**
     * The step a request is currently waiting on: pending, with no earlier pending step.
     *
     * @param  Builder<ApprovalStep>  $query
     */
    public function scopeCurrentPending(Builder $query): void
    {
        $query
            ->where('approval_steps.status', self::STATUS_PENDING)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('approval_steps as earlier_steps')
                    ->whereColumn('earlier_steps.approval_request_id', 'approval_steps.approval_request_id')
                    ->where('earlier_steps.status', self::STATUS_PENDING)
                    ->whereColumn('earlier_steps.step_order', '<', 'approval_steps.step_order');
            });
    }

    /**
     * @return BelongsTo<ApprovalRequest, $this>
     */
    public function approvalRequest(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step_order' => 'integer',
            'acted_at' => 'datetime',
        ];
    }
}
