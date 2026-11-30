<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ParkingSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class PrintService
{
    public const TYPE_TICKET = 'ticket';

    public const TYPE_RECEIPT = 'receipt';

    public const TYPES = [self::TYPE_TICKET, self::TYPE_RECEIPT];

    /** Lebar kertas thermal (mm). */
    public const PAPER_WIDTHS = ['58', '80'];

    public const DEFAULT_PAPER = '58';

    private const ACTIONS = [
        self::TYPE_TICKET => 'ticket.printed',
        self::TYPE_RECEIPT => 'receipt.printed',
    ];

    /** Lebar kertas bawaan dari database. Nilai yang tidak valid diganti dengan bawaan aplikasi. */
    public function paperWidth(): string
    {
        $value = (string) ParkingSetting::getValue('receipt_paper_width', self::DEFAULT_PAPER);

        return in_array($value, self::PAPER_WIDTHS, true) ? $value : self::DEFAULT_PAPER;
    }

    /** Berapa kali karcis atau struk ini sudah dicetak. */
    public function count(string $type, Model $subject): int
    {
        return ActivityLog::query()
            ->where('action', $this->action($type))
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->count();
    }

    /**
     * Mencatat satu pencetakan di audit log.
     *
     * @return array{copy: int} nomor cetak ini (1 = cetakan pertama, 2 atau lebih = cetak ulang)
     */
    public function record(User $employee, string $type, Model $subject, string $paper): array
    {
        $copy = $this->count($type, $subject) + 1;

        $label = $type === self::TYPE_RECEIPT
            ? sprintf('Struk %s', $subject->payment_number)
            : sprintf('Karcis %s', $subject->ticket_number);

        ActivityLog::record(
            $this->action($type),
            sprintf('%s dicetak (ke-%d%s)', $label, $copy, $copy > 1 ? ', cetak ulang' : ''),
            $subject,
            ['copy' => $copy, 'paper' => $paper, 'reprint' => $copy > 1],
            $employee
        );

        return ['copy' => $copy];
    }

    private function action(string $type): string
    {
        return self::ACTIONS[$type] ?? throw new InvalidArgumentException("Jenis cetak tidak dikenal: {$type}");
    }
}
