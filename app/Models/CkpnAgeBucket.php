<?php

namespace App\Models;

use App\Observers\CkpnParameterChangeObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'min_months', 'max_months', 'ckpn_weight', 'is_active'])]
#[ObservedBy([CkpnParameterChangeObserver::class])]
class CkpnAgeBucket extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_months' => 'integer',
            'max_months' => 'integer',
            'ckpn_weight' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }
}
