<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CmtPhysicalCount extends Model
{
    protected $fillable = [
        'location_id',
        'cylinder_type_id',
        'status',
        'condition_subtype',
        'counted_at',
        'counted_quantity',
        'derived_quantity',
        'variance',
        'reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'counted_at' => 'datetime',
            'counted_quantity' => 'integer',
            'derived_quantity' => 'integer',
            'variance' => 'integer',
        ];
    }
}
