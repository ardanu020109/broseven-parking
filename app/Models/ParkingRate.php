<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ParkingRate extends Model
{
    public const VEHICLE_TYPES = [
        'motor' => 'Motor',
        'mobil' => 'Mobil',
        'truk' => 'Truk',
        'lainnya' => 'Kendaraan Lainnya',
    ];

    protected $fillable = [
        'vehicle_type',
        'rate_per_hour',
        'minimum_fee',
        'grace_period_minutes',
        'rounding_minutes',
        'effective_from',
        'ended_at',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'rate_per_hour' => 'integer',
            'minimum_fee' => 'integer',
            'grace_period_minutes' => 'integer',
            'rounding_minutes' => 'integer',
            'effective_from' => 'datetime',
            'ended_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(ParkingRateHistory::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(ParkingTransaction::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForVehicle(Builder $query, string $vehicleType): Builder
    {
        return $query->where('vehicle_type', $vehicleType);
    }

    /** Tarif yang sudah berlaku dan belum berakhir pada waktu tertentu. */
    public function scopeEffectiveAt(Builder $query, CarbonInterface $at): Builder
    {
        return $query
            ->where('effective_from', '<=', $at)
            ->where(function (Builder $q) use ($at) {
                $q->whereNull('ended_at')->orWhere('ended_at', '>', $at);
            });
    }

    /** Tarif aktif terbaru untuk satu jenis kendaraan. */
    public static function currentFor(string $vehicleType, ?CarbonInterface $at = null): ?self
    {
        $at ??= now();

        return static::query()
            ->active()
            ->forVehicle($vehicleType)
            ->effectiveAt($at)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    protected function vehicleTypeLabel(): Attribute
    {
        return Attribute::get(fn () => self::VEHICLE_TYPES[$this->vehicle_type] ?? $this->vehicle_type);
    }
}
