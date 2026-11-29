<?php

namespace Database\Seeders;

use App\Models\ParkingLocation;
use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Data contoh untuk pengembangan lokal. BUKAN untuk production.
 *
 * Jalankan : php artisan db:seed --class=DemoDataSeeder
 * Hapus    : php artisan db:seed --class=DemoDataCleanSeeder
 *
 * Password semua akun demo: Demo12345
 */
class DemoDataSeeder extends Seeder
{
    private const DAYS = 30;

    private int $sequence = 0;

    /** @var array<string, int> */
    private array $rates = [];

    /** @var array<int, array{at: CarbonInterface, user_id: int, action: string, description: string, subject_id: int}> */
    private array $events = [];

    /** Hapus seluruh data demo (aman dipanggil berulang kali). */
    public static function clean(): void
    {
        $transactionIds = ParkingTransaction::query()
            ->where('ticket_number', 'like', 'DEMO%')
            ->pluck('id');

        DB::table('activity_logs')
            ->where('subject_type', 'parking_transaction')
            ->whereIn('subject_id', $transactionIds)
            ->delete();

        ParkingPayment::query()->whereIn('parking_transaction_id', $transactionIds)->delete();
        ParkingTransaction::query()->whereIn('id', $transactionIds)->delete();

        // Akun demo yang sudah dipakai membuat transaksi sungguhan dipertahankan.
        User::query()
            ->where('email', 'like', 'demo.%@broseven.test')
            ->whereDoesntHave('transactions')
            ->whereDoesntHave('payments')
            ->delete();
    }

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('DemoDataSeeder tidak boleh dijalankan di production.');

            return;
        }

        self::clean();
        mt_srand(2026);

        $employees = $this->createEmployees();
        $location = ParkingLocation::default();
        $now = now();

        foreach (range(self::DAYS - 1, 0) as $offset) {
            $this->seedDay(
                $now->copy()->subDays($offset)->startOfDay(),
                $offset === 0,
                $employees,
                $location,
                $now
            );
        }

        $this->seedActiveTickets($employees, $location, $now);
        $this->writeActivityLogs();

        $this->command?->info(sprintf(
            'Data demo dibuat: %d karcis, %d pembayaran. Password akun demo: Demo12345',
            ParkingTransaction::query()->where('ticket_number', 'like', 'DEMO%')->count(),
            ParkingPayment::query()->where('payment_number', 'like', 'DMP%')->count()
        ));
    }

    /** @return array<int, User> Karyawan demo yang berstatus aktif. */
    private function createEmployees(): array
    {
        $people = [
            ['Andi Pratama', 'demo.andi@broseven.test', '081355500001', User::STATUS_ACTIVE],
            ['Sari Wulandari', 'demo.sari@broseven.test', '081355500002', User::STATUS_ACTIVE],
            ['Rudi Hartono', 'demo.rudi@broseven.test', '081355500003', User::STATUS_ACTIVE],
            ['Dewi Lestari', 'demo.dewi@broseven.test', '081355500004', User::STATUS_PENDING],
            ['Ahmad Fauzi', 'demo.ahmad@broseven.test', '081355500005', User::STATUS_PENDING],
            ['Rina Marlina', 'demo.rina@broseven.test', '081355500006', User::STATUS_REJECTED],
            ['Bayu Saputra', 'demo.bayu@broseven.test', '081355500007', User::STATUS_INACTIVE],
        ];

        $active = [];

        foreach ($people as $index => [$name, $email, $phone, $status]) {
            $user = User::query()->where('email', $email)->first();

            if (! $user) {
                $user = new User([
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'password' => 'Demo12345',
                ]);

                $attributes = [
                    'role' => User::ROLE_EMPLOYEE,
                    'status' => $status,
                    'created_at' => now()->subDays(26 - $index * 3)->subHours($index),
                ];

                if (in_array($status, [User::STATUS_ACTIVE, User::STATUS_INACTIVE], true)) {
                    $attributes += [
                        'approved_at' => now()->subDays(24 - $index),
                        'email_verified_at' => now()->subDays(24 - $index),
                        'last_login_at' => now()->subMinutes(mt_rand(5, 600)),
                    ];
                }

                if ($status === User::STATUS_REJECTED) {
                    $attributes['rejection_reason'] = 'Data tidak lengkap (data demo).';
                }

                if ($status === User::STATUS_PENDING) {
                    $attributes['created_at'] = now()->subHours(3 + $index * 4);
                }

                $user->forceFill($attributes)->save();
            }

            if ($status === User::STATUS_ACTIVE) {
                $active[] = $user;
            }
        }

        return $active;
    }

    /** @param  array<int, User>  $employees */
    private function seedDay(
        CarbonInterface $day,
        bool $isToday,
        array $employees,
        ?ParkingLocation $location,
        CarbonInterface $now
    ): void {
        $earliest = $day->copy()->setTime(7, 0);
        $latest = $isToday ? $now->copy()->subHours(2) : $day->copy()->setTime(18, 0);

        if ($latest->lessThanOrEqualTo($earliest)) {
            return;
        }

        $span = intdiv($latest->getTimestamp() - $earliest->getTimestamp(), 60);
        $count = $isToday ? mt_rand(4, 9) : mt_rand(10, 28);

        for ($i = 0; $i < $count; $i++) {
            $employee = $employees[mt_rand(0, count($employees) - 1)];
            $entry = $earliest->copy()->addMinutes(mt_rand(0, $span));
            $duration = $isToday ? mt_rand(30, 120) : mt_rand(30, 300);
            $exit = $entry->copy()->addMinutes($duration);
            $state = mt_rand(1, 100) <= 3 ? 'cancelled' : 'completed';

            $this->makeTicket($employee, $location, $this->pickType(), $entry, $exit, $state);
        }
    }

    /**
     * Beberapa kendaraan yang masih parkir, supaya "Kendaraan Parkir" tidak
     * nol meskipun seeder dijalankan di malam hari.
     *
     * @param  array<int, User>  $employees
     */
    private function seedActiveTickets(array $employees, ?ParkingLocation $location, CarbonInterface $now): void
    {
        $types = ['motor', 'mobil', 'motor'];

        foreach ([25, 70, 115] as $i => $minutesAgo) {
            $this->makeTicket(
                $employees[$i % count($employees)],
                $location,
                $types[$i],
                $now->copy()->subMinutes($minutesAgo),
                null,
                'active'
            );
        }
    }

    private function makeTicket(
        User $employee,
        ?ParkingLocation $location,
        string $type,
        CarbonInterface $entry,
        ?CarbonInterface $exit,
        string $state
    ): ParkingTransaction {
        $this->sequence++;

        $perHour = $this->rateFor($type);
        $minutes = null;
        $fee = null;

        if ($state === 'completed' && $exit) {
            $minutes = max(1, (int) round(($exit->getTimestamp() - $entry->getTimestamp()) / 60));
            $fee = max(1, (int) ceil($minutes / 60)) * $perHour;
        }

        $ticket = new ParkingTransaction([
            'ticket_number' => sprintf('DEMO%05d', $this->sequence),
            'qr_token' => hash('sha256', 'demo-' . $this->sequence),
            'location_id' => $location?->id,
            'employee_id' => $employee->id,
            'plate_number' => $this->plate($this->sequence),
            'vehicle_type' => $type,
            'entry_at' => $entry,
            'ticket_status' => $state,
            'payment_status' => match ($state) {
                'completed' => ParkingTransaction::PAYMENT_PAID,
                'cancelled' => ParkingTransaction::PAYMENT_CANCELLED,
                default => ParkingTransaction::PAYMENT_UNPAID,
            },
            'rate_per_hour' => $perHour,
            'minimum_fee' => $perHour,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
        ]);

        if ($state === 'completed') {
            $ticket->fill([
                'exit_at' => $exit,
                'duration_minutes' => $minutes,
                'total_fee' => $fee,
            ]);
        }

        if ($state === 'cancelled') {
            $ticket->fill([
                'cancelled_at' => $entry->copy()->addMinutes(3),
                'cancelled_by' => $employee->id,
                'cancel_reason' => 'Salah input (data demo)',
            ]);
        }

        $ticket->forceFill([
            'created_at' => $entry,
            'updated_at' => $exit ?? $entry,
        ])->save();

        if ($state !== 'cancelled') {
            $this->events[] = [
                'at' => $entry,
                'user_id' => $employee->id,
                'action' => 'ticket.created',
                'description' => "Karcis {$ticket->ticket_number} diterbitkan untuk {$ticket->plate_number}",
                'subject_id' => $ticket->id,
            ];
        }

        if ($state === 'completed' && $exit && $fee !== null && $minutes !== null) {
            $this->pay($ticket, $employee, $fee, $minutes, $exit);
        }

        return $ticket;
    }

    private function pay(
        ParkingTransaction $ticket,
        User $employee,
        int $fee,
        int $minutes,
        CarbonInterface $paidAt
    ): void {
        $method = $this->pickMethod();
        $received = $method === ParkingPayment::METHOD_CASH ? (int) (ceil($fee / 10000) * 10000) : null;

        ParkingPayment::query()->create([
            'payment_number' => sprintf('DMP%06d', $this->sequence),
            'parking_transaction_id' => $ticket->id,
            'employee_id' => $employee->id,
            'method' => $method,
            'amount' => $fee,
            'amount_received' => $received,
            'change_amount' => $received !== null ? $received - $fee : 0,
            'duration_minutes' => $minutes,
            'paid_at' => $paidAt,
        ]);

        $this->events[] = [
            'at' => $paidAt,
            'user_id' => $employee->id,
            'action' => 'payment.paid',
            'description' => sprintf(
                'Pembayaran karcis %s sebesar Rp%s (%s)',
                $ticket->ticket_number,
                number_format($fee, 0, ',', '.'),
                ParkingPayment::METHODS[$method]
            ),
            'subject_id' => $ticket->id,
        ];
    }

    /** Hanya 15 aktivitas terakhir yang dicatat sebagai log. */
    private function writeActivityLogs(): void
    {
        usort($this->events, fn ($a, $b) => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());

        $rows = array_map(fn (array $event) => [
            'user_id' => $event['user_id'],
            'action' => $event['action'],
            'description' => $event['description'],
            'subject_type' => 'parking_transaction',
            'subject_id' => $event['subject_id'],
            'properties' => null,
            'ip_address' => null,
            'user_agent' => null,
            'created_at' => $event['at']->format('Y-m-d H:i:s'),
        ], array_slice($this->events, -15));

        DB::table('activity_logs')->insert($rows);
    }

    private function rateFor(string $type): int
    {
        return $this->rates[$type] ??= (ParkingRate::currentFor($type)?->rate_per_hour ?? 5000);
    }

    private function plate(int $n): string
    {
        $prefix = ['DD', 'DP', 'DW', 'DC'][$n % 4];
        $letters = 'ABCDEFGHJKLMNPRSTUVWXYZ';

        return sprintf('%s %04d %s%s', $prefix, 1000 + $n, $letters[$n % 23], $letters[($n * 7) % 23]);
    }

    private function pickType(): string
    {
        $roll = mt_rand(1, 100);

        return match (true) {
            $roll <= 60 => 'motor',
            $roll <= 90 => 'mobil',
            $roll <= 97 => 'truk',
            default => 'lainnya',
        };
    }

    private function pickMethod(): string
    {
        $roll = mt_rand(1, 100);

        return match (true) {
            $roll <= 60 => ParkingPayment::METHOD_CASH,
            $roll <= 85 => ParkingPayment::METHOD_QRIS,
            $roll <= 95 => ParkingPayment::METHOD_DEBIT,
            default => ParkingPayment::METHOD_OTHER,
        };
    }
}
