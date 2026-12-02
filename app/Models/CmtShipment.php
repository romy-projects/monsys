<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CmtShipment extends Model
{
    protected $fillable = [
        'movement_event_id',
        'document_reference_id',
        'carrier_id',
        'source_location_id',
        'destination_location_id',
        'stage',
        'overdue',
        'dispatched_at',
        'arrived_at',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'overdue' => 'boolean',
            'dispatched_at' => 'datetime',
            'arrived_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function stages(): HasMany
    {
        return $this->hasMany(CmtShipmentStage::class, 'shipment_id');
    }

    public function movementEvent(): BelongsTo
    {
        return $this->belongsTo(CmtMovementEvent::class, 'movement_event_id');
    }
}
