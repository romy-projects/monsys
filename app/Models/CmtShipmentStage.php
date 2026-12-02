<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CmtShipmentStage extends Model
{
    protected $fillable = [
        'shipment_id',
        'stage',
        'event_timestamp',
        'created_by',
        'reason',
        'corrects_stage_id',
    ];

    protected function casts(): array
    {
        return ['event_timestamp' => 'datetime'];
    }
}
