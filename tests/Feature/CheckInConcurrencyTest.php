<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingLocation;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\RunsParallelWorkers;
use Tests\TestCase;

/**
 * Beberapa PROSES terpisah (seperti beberapa karyawan) mencatat plat yang sama
 * bersamaan. Kelas ini tidak memakai RefreshDatabase karena data harus
 * ter-commit agar terlihat oleh proses lain. Skema direset sendiri.
 */
class CheckInConcurrencyTest extends TestCase
{
    use RunsParallelWorkers;

    private const WORKERS = 4;

    private const PLATES = 12;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDatabaseName() !== 'broseven_parking_test') {
            throw new RuntimeException('Test konkurensi hanya boleh berjalan di database broseven_parking_test.');
        }

        $this->artisan('migrate:fresh')->assertSuccessful();

        TicketSequence::create([
            'name' => TicketSequence::NAME_TICKET,
            'prefix' => 'PARK',
            'digits' => 5,
            'next_number' => 1,
        ]);

        ParkingLocation::create(['name' => 'Lokasi Uji']);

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
    }

    protected function tearDown(): void
    {
        // Kembalikan database testing ke keadaan kosong agar test lain tidak terpengaruh.
        if (DB::connection()->getDatabaseName() === 'broseven_parking_test') {
            $this->artisan('migrate:fresh')->run();
        }

        parent::tearDown();
    }

    public function test_parallel_check_ins_of_the_same_plates_issue_exactly_one_ticket_per_plate(): void
    {
        set_time_limit(240);

        $plates = array_map(fn (int $i) => sprintf('DD%04dAA', 1000 + $i), range(1, self::PLATES));

        // Tiap pekerja mencoba plat yang sama dengan urutan berbeda.
        $argumentSets = [];

        for ($w = 0; $w < self::WORKERS; $w++) {
            $order = array_merge(array_slice($plates, $w * 3), array_slice($plates, 0, $w * 3));
            $argumentSets[] = [$this->employee->id, implode(',', $order)];
        }

        $results = $this->runWorkers(base_path('tests/Support/checkin_worker.php'), $argumentSets);
        $all = array_merge(...$results);

        $errors = array_filter($all, fn ($row) => ! in_array($row['result'], ['ok', 'duplicate'], true));
        $this->assertSame([], array_values($errors), 'Ada hasil yang bukan "ok" atau "duplicate".');

        $this->assertCount(self::WORKERS * self::PLATES, $all);

        $success = array_values(array_filter($all, fn ($row) => $row['result'] === 'ok'));

        $this->assertCount(self::PLATES, $success, 'Setiap plat harus berhasil tepat satu kali.');

        foreach ($plates as $plate) {
            $count = count(array_filter($success, fn ($row) => $row['plate'] === $plate));

            $this->assertSame(1, $count, "Plat {$plate} berhasil {$count} kali.");
        }

        // Nomor berurutan tanpa celah, walaupun 36 percobaan lain gagal dan dibatalkan.
        $numbers = array_column($success, 'ticket');
        sort($numbers);

        $expected = array_map(fn (int $i) => sprintf('PARK%05d', $i), range(1, self::PLATES));
        $this->assertSame($expected, $numbers);

        $this->assertSame(self::PLATES, ParkingTransaction::query()->count());
        $this->assertSame(self::PLATES, ParkingTransaction::query()->active()->count());
        $this->assertSame(self::PLATES, ParkingTransaction::query()->distinct()->count('qr_token'));
        $this->assertSame(self::PLATES, ParkingTransaction::query()->distinct()->count('plate_number_normalized'));
        $this->assertSame(self::PLATES, ActivityLog::query()->where('action', 'ticket.created')->count());

        $this->assertSame(
            self::PLATES + 1,
            (int) TicketSequence::query()->where('name', TicketSequence::NAME_TICKET)->value('next_number')
        );
    }
}
