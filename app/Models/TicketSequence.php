<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketSequence extends Model
{
    public const NAME_TICKET = 'ticket';
    public const NAME_PAYMENT = 'payment';

    protected $fillable = [
        'name',
        'prefix',
        'digits',
        'next_number',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'digits' => 'integer',
            'next_number' => 'integer',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Contoh: prefix PARK, 5 digit, nomor 7 menjadi PARK00007. */
    public function formatNumber(int $number): string
    {
        return $this->prefix . str_pad((string) $number, $this->digits, '0', STR_PAD_LEFT);
    }
}
