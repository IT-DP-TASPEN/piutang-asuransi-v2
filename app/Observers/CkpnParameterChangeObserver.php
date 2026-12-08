<?php

namespace App\Observers;

use App\Models\CkpnAgeBucket;
use App\Models\CkpnCalculationRule;
use App\Models\CkpnParameterChange;
use App\Models\InsuranceCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Audit trail for the CKPN parameters (Manual Book 7.3). The weight history also drives effective dating.
 */
class CkpnParameterChangeObserver
{
    private const TRACKED_FIELDS = [
        InsuranceCompany::class => ['ckpn_weight'],
        CkpnAgeBucket::class => ['name', 'min_months', 'max_months', 'ckpn_weight', 'is_active'],
        CkpnCalculationRule::class => ['is_active', 'strategy_class'],
    ];

    public function created(Model $model): void
    {
        foreach ($this->fields($model) as $field) {
            $this->record($model, $field, null, $model->getAttribute($field));
        }
    }

    public function updated(Model $model): void
    {
        foreach ($this->fields($model) as $field) {
            if ($model->wasChanged($field)) {
                $this->record($model, $field, $model->getOriginal($field), $model->getAttribute($field));
            }
        }
    }

    public function deleted(Model $model): void
    {
        foreach ($this->fields($model) as $field) {
            $this->record($model, $field, $model->getAttribute($field), null);
        }
    }

    /**
     * @return list<string>
     */
    private function fields(Model $model): array
    {
        return self::TRACKED_FIELDS[$model::class] ?? [];
    }

    private function record(Model $model, string $field, mixed $old, mixed $new): void
    {
        CkpnParameterChange::create([
            'subject_type' => $model::class,
            'subject_id' => $model->getKey(),
            'field' => $field,
            'old_value' => CkpnParameterChange::stringify($old),
            'new_value' => CkpnParameterChange::stringify($new),
            'changed_by' => auth()->id(),
            'changed_at' => now(),
        ]);
    }
}
