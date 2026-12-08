<?php

namespace App\Models;

use App\Observers\CkpnParameterChangeObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable([
    'code',
    'name',
    'claim_type',
    'legal_name',
    'letter_recipient_name',
    'letter_recipient_address',
    'ckpn_weight',
    'sla_description',
    'is_active',
    'reminder_interval_days',
    'reminder_last_day',
    'document_expiry_value',
    'document_expiry_unit',
    'payment_tat_value',
    'payment_tat_unit',
    'payment_tat_warning_value',
])]
#[ObservedBy([CkpnParameterChangeObserver::class])]
class InsuranceCompany extends Model
{
    public const CLAIM_TYPE_AJK = 'ajk';

    public const CLAIM_TYPE_CREDIT = 'credit';

    public const DAY_UNIT_CALENDAR = 'calendar';

    public const DAY_UNIT_WORKING = 'working';

    /**
     * @return array<string, string>
     */
    public static function dayUnitOptions(): array
    {
        return [
            self::DAY_UNIT_CALENDAR => 'Hari kalender',
            self::DAY_UNIT_WORKING => 'Hari kerja',
        ];
    }

    /**
     * Working days are Monday to Friday; there is no holiday table (Manual Book Bab 5).
     */
    public static function addDays(Carbon $from, int $days, string $unit): Carbon
    {
        $date = $from->copy()->startOfDay();

        return $unit === self::DAY_UNIT_WORKING ? $date->addWeekdays($days) : $date->addDays($days);
    }

    public function hasReminderConfig(): bool
    {
        return $this->reminder_interval_days > 0 && $this->reminder_last_day > 0;
    }

    public function documentExpiryDate(Carbon $submittedAt): ?Carbon
    {
        if (! $this->document_expiry_value || blank($this->document_expiry_unit)) {
            return null;
        }

        return self::addDays($submittedAt, $this->document_expiry_value, $this->document_expiry_unit);
    }

    /**
     * @return array<string, string>
     */
    public static function claimTypeOptions(): array
    {
        return [
            self::CLAIM_TYPE_AJK => 'AJK',
            self::CLAIM_TYPE_CREDIT => 'Credit Insurance',
        ];
    }

    public function isAjk(): bool
    {
        return $this->claim_type === self::CLAIM_TYPE_AJK;
    }

    public function isCreditInsurance(): bool
    {
        return $this->claim_type === self::CLAIM_TYPE_CREDIT;
    }

    public function resolvedLetterRecipientName(): string
    {
        return $this->letter_recipient_name
            ?? $this->legal_name
            ?? $this->name;
    }

    /**
     * @return HasMany<InsuranceReceivable, $this>
     */
    public function insuranceReceivables(): HasMany
    {
        return $this->hasMany(InsuranceReceivable::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ckpn_weight' => 'decimal:4',
            'is_active' => 'boolean',
            'reminder_interval_days' => 'integer',
            'reminder_last_day' => 'integer',
            'document_expiry_value' => 'integer',
            'payment_tat_value' => 'integer',
            'payment_tat_warning_value' => 'integer',
        ];
    }
}
