<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CmtAttachment extends Model
{
    protected $fillable = [
        'document_reference_id',
        'movement_event_id',
        'original_name',
        'stored_name',
        'disk',
        'path',
        'mime_type',
        'size',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function documentReference(): BelongsTo
    {
        return $this->belongsTo(CmtDocumentReference::class, 'document_reference_id');
    }

    public function movementEvent(): BelongsTo
    {
        return $this->belongsTo(CmtMovementEvent::class, 'movement_event_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
