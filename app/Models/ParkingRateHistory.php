<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ParkingRateHistory extends Model
{
    /** Tabel ini hanya memiliki created_at. */
    public const UPDATED_AT = null;

    protected $fillable = [
        'parking_rate_id',
        'vehicle_type',
        'action',
        'old_values',
        'new_values',
        'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function rate(): BelongsTo
    {
        return $this->belongsTo(ParkingRate::class, 'parking_rate_id');
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
