<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CmtMovementLine extends Model
{
    protected $fillable = [
        'movement_event_id',
        'cylinder_type_id',
        'status',
        'condition_subtype',
        'quantity',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(CmtMovementEvent::class, 'movement_event_id');
    }

    public function cylinderType(): BelongsTo
    {
        return $this->belongsTo(CmtCylinderType::class, 'cylinder_type_id');
    }

    public function panelxLinks(): HasMany
    {
        return $this->hasMany(CmtPanelxLink::class, 'movement_line_id');
    }
}
