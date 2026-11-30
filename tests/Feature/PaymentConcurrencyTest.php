<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\RunsParallelWorkers;
use Tests\TestCase;

/**
 * Beberapa PROSES terpisah (seperti beberapa kasir) membayar karcis yang sama
 * bersamaan. Kelas ini tidak memakai RefreshDatabase karena data harus
 * ter-commit agar terlihat oleh proses lain. Skema direset sendiri.
 */
class PaymentConcurrencyTest extends TestCase
{
    use RunsParallelWorkers;

    private const WORKERS = 4;

    private const TICKETS = 10;

    /** 75 menit, Rp5.000/jam, dibulatkan per jam = 2 jam. Batas berikutnya (120 menit) masih jauh. */
    private const AMOUNT = 10000;

    private User $employee;

    /** @var array<int, int> */
    private array $ticketIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDatabaseName() !== 'broseven_parking_test') {
            throw new RuntimeException('Test konkurensi hanya boleh berjalan di database broseven_parking_test.');
        }

        $this->artisan('migrate:fresh')->assertSuccessful();

        TicketSequence::create(['name' => 'ticket', 'prefix' => 'PARK', 'digits' => 5, 'next_number' => 1]);
        TicketSequence::create(['name' => 'payment', 'prefix' => 'TRX', 'digits' => 6, 'next_number' => 1]);

        ParkingRate::create([
            'vehicle_type' => 'motor',
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ]);

        $this->employee = User::factory()->employee()->create();

        foreach (range(1, self::TICKETS) as $i) {
            $this->ticketIds[] = ParkingTransaction::create([
                'ticket_number' => sprintf('PARK%05d', $i),
                'qr_token' => bin2hex(random_bytes(24)),
                'employee_id' => $this->employee->id,
                'plate_number' => sprintf('DD%04dAA', 2000 + $i),
                'vehicle_type' => 'motor',
                'entry_at' => now()->subMinutes(75),
                'ticket_status' => ParkingTransaction::STATUS_ACTIVE,
                'payment_status' => ParkingTransaction::PAYMENT_UNPAID,
                'rate_per_hour' => 5000,
                'minimum_fee' => 5000,
                'grace_period_minutes' => 0,
                'rounding_minutes' => 60,
            ])->id;
        }
    }

    protected function tearDown(): void
    {
        // Kembalikan database testing ke keadaan kosong agar test lain tidak terpengaruh.
        if (DB::connection()->getDatabaseName() === 'broseven_parking_test') {
            $this->artisan('migrate:fresh')->run();
        }

        parent::tearDown();
    }

    public function test_parallel_processes_pay_each_ticket_exactly_once(): void
    {
        set_time_limit(240);

        $argumentSets = [];

        for ($w = 0; $w < self::WORKERS; $w++) {
            $order = array_merge(array_slice($this->ticketIds, $w * 3), array_slice($this->ticketIds, 0, $w * 3));
            $argumentSets[] = [$this->employee->id, implode(',', $order), self::AMOUNT];
        }

        $results = $this->runWorkers(base_path('tests/Support/payment_worker.php'), $argumentSets);
        $all = array_merge(...$results);

        $unexpected = array_filter($all, fn ($row) => ! in_array($row['result'], ['ok', 'already_used'], true));
        $this->assertSame([], array_values($unexpected), 'Ada hasil yang bukan "ok" atau "already_used".');

        $this->assertCount(self::WORKERS * self::TICKETS, $all);

        $success = array_values(array_filter($all, fn ($row) => $row['result'] === 'ok'));

        $this->assertCount(self::TICKETS, $success, 'Setiap karcis harus berhasil dibayar tepat satu kali.');

        foreach ($this->ticketIds as $id) {
            $times = count(array_filter($success, fn ($row) => $row['ticket'] === $id));

            $this->assertSame(1, $times, "Karcis {$id} berhasil dibayar {$times} kali.");
        }

        // Nomor transaksi berurutan tanpa celah, walaupun 30 percobaan lain ditolak.
        $numbers = array_column($success, 'payment');
        sort($numbers);

        $this->assertSame(
            array_map(fn (int $i) => sprintf('TRX%06d', $i), range(1, self::TICKETS)),
            $numbers
        );

        $this->assertSame(self::TICKETS, ParkingPayment::query()->count());
        $this->assertSame(self::TICKETS, ParkingPayment::query()->distinct()->count('payment_number'));
        $this->assertSame(self::TICKETS, ParkingPayment::query()->distinct()->count('parking_transaction_id'));
        $this->assertSame(self::TICKETS * self::AMOUNT, (int) ParkingPayment::query()->sum('amount'));
        $this->assertSame(self::TICKETS, ParkingTransaction::query()->completed()->paid()->count());
        $this->assertSame(0, ParkingTransaction::query()->active()->count());
        $this->assertSame(self::TICKETS, ActivityLog::query()->where('action', 'payment.paid')->count());

        $this->assertSame(
            self::TICKETS + 1,
            (int) TicketSequence::query()->where('name', 'payment')->value('next_number')
        );
    }
}
