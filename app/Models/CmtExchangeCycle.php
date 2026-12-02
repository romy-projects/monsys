<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CmtExchangeCycle extends Model
{
    protected $fillable = [
        'branch_id',
        'cylinder_type_id',
        'empty_return_event_id',
        'full_dispatch_event_id',
        'cycle_type',
        'empties_quantity',
        'fulls_quantity',
        'warning',
        'override_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'empties_quantity' => 'integer',
            'fulls_quantity' => 'integer',
            'warning' => 'array',
        ];
    }
}
