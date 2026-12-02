<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CmtPanelxLink extends Model
{
    protected $fillable = [
        'movement_line_id',
        'target_type',
        'target_id',
        'allocated_quantity',
        'created_by',
    ];

    protected function casts(): array
    {
        return ['allocated_quantity' => 'integer'];
    }

    public function movementLine(): BelongsTo
    {
        return $this->belongsTo(CmtMovementLine::class, 'movement_line_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
