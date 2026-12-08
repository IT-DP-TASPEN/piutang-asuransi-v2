<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'insurance_receivable_id',
    'reminder_day',
    'sent_at',
    'channels',
])]
class InsuranceReceivableDocumentReminder extends Model
{
    protected function casts(): array
    {
        return [
            'reminder_day' => 'integer',
            'sent_at' => 'datetime',
            'channels' => 'array',
        ];
    }
}
