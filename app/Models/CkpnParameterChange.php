<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['subject_type', 'subject_id', 'field', 'old_value', 'new_value', 'changed_by', 'changed_at'])]
class CkpnParameterChange extends Model
{
    public $timestamps = false;

    /**
     * A change made on day C takes effect from C + 1 (Manual Book 7.3), so the value in force on
     * $valuationDate is what the first change made on or after that day replaced; with none it is the current value.
     */
    public static function valueAsOf(Model $subject, string $field, CarbonInterface $valuationDate): ?string
    {
        $laterChange = self::query()
            ->where('subject_type', $subject::class)
            ->where('subject_id', $subject->getKey())
            ->where('field', $field)
            ->where('changed_at', '>=', $valuationDate->copy()->startOfDay())
            ->orderBy('changed_at')
            ->orderBy('id')
            ->first();

        if ($laterChange instanceof self) {
            // A create has no old value: its first value is the closest one to a date before it existed.
            return $laterChange->old_value ?? $laterChange->new_value;
        }

        return self::stringify($subject->getAttribute($field));
    }

    public static function stringify(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public function subjectLabel(): string
    {
        return class_basename($this->subject_type)." #{$this->subject_id}";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
        ];
    }
}
