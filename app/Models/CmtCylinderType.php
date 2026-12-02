<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CmtCylinderType extends Model
{
    protected $fillable = [
        'code',
        'name',
        'weight_kg',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'weight_kg' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function movementLines(): HasMany
    {
        return $this->hasMany(CmtMovementLine::class, 'cylinder_type_id');
    }
}
