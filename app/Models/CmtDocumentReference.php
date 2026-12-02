<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CmtDocumentReference extends Model
{
    protected $fillable = [
        'normalized_document_id',
        'display_document_id',
        'verification_state',
        'source_system',
        'notes',
        'created_by',
    ];

    public function movements(): HasMany
    {
        return $this->hasMany(CmtMovementEvent::class, 'document_reference_id');
    }
}
