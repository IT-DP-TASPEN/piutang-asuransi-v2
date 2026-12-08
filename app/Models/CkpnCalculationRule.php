<?php

namespace App\Models;

use App\Observers\CkpnParameterChangeObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['code', 'name', 'strategy_class', 'description', 'is_active'])]
#[ObservedBy([CkpnParameterChangeObserver::class])]
class CkpnCalculationRule extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
