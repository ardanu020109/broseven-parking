<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ParkingTransaction extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const PAYMENT_UNPAID = 'unpaid';
    public const PAYMENT_PAID = 'paid';
    public const PAYMENT_CANCELLED = 'cancelled';

    public const TICKET_STATUSES = [
        self::STATUS_ACTIVE => 'Aktif',
        self::STATUS_COMPLETED => 'Selesai',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    public const PAYMENT_STATUSES = [
        self::PAYMENT_UNPAID => 'Belum Dibayar',
        self::PAYMENT_PAID => 'Lunas',
        self::PAYMENT_CANCELLED => 'Dibatalkan',
    ];

    protected $fillable = [
        'ticket_number',
        'qr_token',
        'location_id',
        'employee_id',
        'plate_number',
        'vehicle_type',
        'vehicle_note',
        'entry_at',
        'exit_at',
        'ticket_status',
        'payment_status',
        'parking_rate_id',
        'rate_per_hour',
        'minimum_fee',
        'grace_period_minutes',
        'rounding_minutes',
        'duration_minutes',
        'total_fee',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
    ];

    /**
     * Token QR tidak ikut keluar di JSON secara default (daftar, riwayat).
     * Tampilkan hanya di endpoint karcis dengan makeVisible('qr_token').
     */
    protected $hidden = [
        'qr_token',
    ];

    protected function casts(): array
    {
        return [
            'entry_at' => 'datetime',
            'exit_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'rate_per_hour' => 'integer',
            'minimum_fee' => 'integer',
            'grace_period_minutes' => 'integer',
            'rounding_minutes' => 'integer',
            'duration_minutes' => 'integer',
            'total_fee' => 'integer',
        ];
    }

    /** Hilangkan semua karakter selain huruf/angka lalu huruf besar: "dd 1234 ab" -> "DD1234AB". */
    public static function normalizePlate(string $plate): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));
    }

    /* ----------------------------------------------------------------
     | Mutator
     | ---------------------------------------------------------------- */

    /** Mengisi plate_number (rapi) dan plate_number_normalized sekaligus. */
    protected function plateNumber(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => [
                'plate_number' => strtoupper(trim((string) preg_replace('/\s+/', ' ', $value))),
                'plate_number_normalized' => self::normalizePlate($value),
            ]
        );
    }

    /* ----------------------------------------------------------------
     | Relasi
     | ---------------------------------------------------------------- */

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(ParkingLocation::class, 'location_id');
    }

    public function rate(): BelongsTo
    {
        return $this->belongsTo(ParkingRate::class, 'parking_rate_id');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(ParkingPayment::class, 'parking_transaction_id');
    }

    /* ----------------------------------------------------------------
     | Scope
     | ---------------------------------------------------------------- */

    /**
     * Pembatasan akses data: karyawan hanya melihat transaksinya sendiri,
     * kecuali super admin atau karyawan dengan hak khusus.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->canViewAllTransactions()
            ? $query
            : $query->where($this->qualifyColumn('employee_id'), $user->id);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('ticket_status', self::STATUS_ACTIVE);
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('ticket_status', self::STATUS_COMPLETED);
    }

    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->where('payment_status', self::PAYMENT_UNPAID);
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('payment_status', self::PAYMENT_PAID);
    }

    public function scopeEnteredToday(Builder $query): Builder
    {
        return $query->whereBetween('entry_at', [now()->startOfDay(), now()->endOfDay()]);
    }

    public function scopeExitedToday(Builder $query): Builder
    {
        return $query->whereBetween('exit_at', [now()->startOfDay(), now()->endOfDay()]);
    }

    /** Cari berdasarkan nomor karcis atau nomor polisi. */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        $like = '%' . addcslashes($term, '%_\\') . '%';
        $normalized = self::normalizePlate($term);

        return $query->where(function (Builder $q) use ($like, $normalized) {
            $q->where('ticket_number', 'like', $like)
                ->orWhere('plate_number', 'like', $like);

            if ($normalized !== '') {
                $q->orWhere('plate_number_normalized', 'like', '%' . $normalized . '%');
            }
        });
    }

    /* ----------------------------------------------------------------
     | Helper status
     | ---------------------------------------------------------------- */

    public function isActive(): bool
    {
        return $this->ticket_status === self::STATUS_ACTIVE;
    }

    public function isCompleted(): bool
    {
        return $this->ticket_status === self::STATUS_COMPLETED;
    }

    public function isCancelled(): bool
    {
        return $this->ticket_status === self::STATUS_CANCELLED;
    }

    public function isPaid(): bool
    {
        return $this->payment_status === self::PAYMENT_PAID;
    }

    /* ----------------------------------------------------------------
     | Accessor
     | ---------------------------------------------------------------- */

    protected function vehicleTypeLabel(): Attribute
    {
        return Attribute::get(fn () => ParkingRate::VEHICLE_TYPES[$this->vehicle_type] ?? $this->vehicle_type);
    }

    protected function ticketStatusLabel(): Attribute
    {
        return Attribute::get(fn () => self::TICKET_STATUSES[$this->ticket_status] ?? $this->ticket_status);
    }

    protected function paymentStatusLabel(): Attribute
    {
        return Attribute::get(fn () => self::PAYMENT_STATUSES[$this->payment_status] ?? $this->payment_status);
    }
}
