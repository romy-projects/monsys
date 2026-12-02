<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CmtDiscrepancy extends Model
{
    protected $fillable = [
        'kind',
        'status',
        'document_reference_id',
        'branch_id',
        'cylinder_type_id',
        'expected_quantity',
        'reported_quantity',
        'resolved_quantity',
        'comments',
        'evidence_reference',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'expected_quantity' => 'integer',
            'reported_quantity' => 'integer',
            'resolved_quantity' => 'integer',
        ];
    }

    public function resolutions(): HasMany
    {
        return $this->hasMany(CmtDiscrepancyResolution::class, 'discrepancy_id');
    }
}
