<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ParkingPayment extends Model
{
    public const METHOD_CASH = 'cash';
    public const METHOD_QRIS = 'qris';
    public const METHOD_DEBIT = 'debit';
    public const METHOD_OTHER = 'other';

    public const METHODS = [
        self::METHOD_CASH => 'Tunai',
        self::METHOD_QRIS => 'QRIS',
        self::METHOD_DEBIT => 'Debit',
        self::METHOD_OTHER => 'Metode Lainnya',
    ];

    protected $fillable = [
        'payment_number',
        'parking_transaction_id',
        'employee_id',
        'method',
        'amount',
        'amount_received',
        'change_amount',
        'reference_note',
        'duration_minutes',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'amount_received' => 'integer',
            'change_amount' => 'integer',
            'duration_minutes' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(ParkingTransaction::class, 'parking_transaction_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    /** Pembatasan akses data, sama seperti pada transaksi. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->canViewAllTransactions()
            ? $query
            : $query->where($this->qualifyColumn('employee_id'), $user->id);
    }

    protected function methodLabel(): Attribute
    {
        return Attribute::get(fn () => self::METHODS[$this->method] ?? $this->method);
    }
}
