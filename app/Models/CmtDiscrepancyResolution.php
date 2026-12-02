<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CmtDiscrepancyResolution extends Model
{
    protected $fillable = [
        'discrepancy_id',
        'movement_event_id',
        'resolved_quantity',
        'reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return ['resolved_quantity' => 'integer'];
    }
}
