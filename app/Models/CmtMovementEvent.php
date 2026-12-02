<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CmtMovementEvent extends Model
{
    protected $fillable = [
        'event_key',
        'event_type',
        'event_date',
        'entry_timestamp',
        'document_reference_id',
        'source_location_id',
        'destination_location_id',
        'carrier_id',
        'branch_id',
        'created_by',
        'corrects_event_id',
        'idempotency_key',
        'reason',
        'warning',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'entry_timestamp' => 'datetime',
            'warning' => 'array',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): bool => false);
        static::deleting(fn (): bool => false);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CmtMovementLine::class, 'movement_event_id');
    }

    public function documentReference(): BelongsTo
    {
        return $this->belongsTo(CmtDocumentReference::class, 'document_reference_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function correctedEvent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_event_id');
    }
}
