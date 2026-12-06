<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'insurance_receivable_installment_repayment_id',
    'api_integration_log_id',
    'attempt_no',
    'reference_number',
    'request_payload',
    'response_payload',
    'response_code',
    'response_description',
    'journal_id',
    'status',
    'error_message',
    'executed_by',
    'executed_at',
])]
class InsuranceReceivableInstallmentRepaymentAttempt extends Model
{
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNKNOWN_TIMEOUT = 'unknown_timeout';

    /**
     * @return BelongsTo<InsuranceReceivableInstallmentRepayment, $this>
     */
    public function repayment(): BelongsTo
    {
        return $this->belongsTo(InsuranceReceivableInstallmentRepayment::class, 'insurance_receivable_installment_repayment_id');
    }

    /**
     * @return BelongsTo<ApiIntegrationLog, $this>
     */
    public function apiIntegrationLog(): BelongsTo
    {
        return $this->belongsTo(ApiIntegrationLog::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    /**
     * Core journal id: the one the resolver confirmed from the Core capture, else the stored Core response (`data.journalId`).
     *
     * @return Attribute<?string, ?string>
     */
    protected function journalId(): Attribute
    {
        return Attribute::get(function (?string $value): ?string {
            $journal = trim((string) ($value ?? data_get($this->response_payload, 'data.journalId')));

            return $journal === '' ? null : $journal;
        });
    }

    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'response_payload' => 'array',
            'executed_at' => 'datetime',
        ];
    }
}
