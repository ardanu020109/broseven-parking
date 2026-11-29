<?php

namespace Tests\Feature;

use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Membuktikan bahwa beberapa PROSES terpisah (seperti beberapa karyawan yang
 * bertransaksi bersamaan) tidak pernah mendapat nomor karcis yang sama.
 *
 * Kelas ini sengaja tidak memakai RefreshDatabase: data harus benar-benar
 * ter-commit agar bisa dilihat proses lain. Skema direset sendiri.
 */
class TicketConcurrencyTest extends TestCase
{
    private const WORKERS = 4;

    private const PER_WORKER = 40;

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

    public function test_parallel_processes_never_receive_the_same_ticket_number(): void
    {
        set_time_limit(180);

        $results = $this->runWorkers();
        $all = array_merge(...$results);
        $total = self::WORKERS * self::PER_WORKER;

        $this->assertCount($total, $all);
        $this->assertCount($total, array_unique($all), 'Ada nomor karcis ganda antar proses.');

        sort($all);
        $expected = array_map(fn (int $i) => sprintf('PARK%05d', $i), range(1, $total));
        $this->assertSame($expected, $all, 'Nomor harus berurutan tanpa celah.');

        $this->assertSame($total, ParkingTransaction::query()->count());
        $this->assertSame($total, ParkingTransaction::query()->distinct()->count('ticket_number'));
        $this->assertSame($total, ParkingTransaction::query()->distinct()->count('qr_token'));

        $this->assertSame(
            $total + 1,
            TicketSequence::query()->where('name', TicketSequence::NAME_TICKET)->value('next_number')
        );
    }

    /** @return array<int, array<int, string>> Nomor karcis yang diterima tiap pekerja. */
    private function runWorkers(): array
    {
        $script = base_path('tests/Support/ticket_worker.php');
        $startAt = sprintf('%.4F', microtime(true) + 4.0);
        $env = $this->workerEnvironment();

        $processes = [];

        for ($i = 0; $i < self::WORKERS; $i++) {
            $process = proc_open(
                [PHP_BINARY, $script, $startAt, (string) self::PER_WORKER, (string) $this->employee->id, (string) $i],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $env
            );

            if (! is_resource($process)) {
                throw new RuntimeException('Gagal menjalankan proses pekerja.');
            }

            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $results = [];

        foreach ($processes as $index => [$process, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);

            fclose($pipes[1]);
            fclose($pipes[2]);

            $code = proc_close($process);

            $this->assertSame(0, $code, "Pekerja #{$index} gagal (kode {$code}). STDERR: {$stderr} STDOUT: {$stdout}");

            $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), 'strlen'));
            $decoded = json_decode((string) end($lines), true);

            $this->assertIsArray($decoded, "Keluaran pekerja #{$index} bukan JSON: {$stdout}");

            $results[] = $decoded;
        }

        return $results;
    }

    /** @return array<string, string> */
    private function workerEnvironment(): array
    {
        $connection = config('database.default');
        $db = config("database.connections.{$connection}");

        $env = array_merge(
            array_filter(getenv(), 'is_string'),
            array_filter($_ENV, 'is_string'),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => (string) $connection,
                'DB_DATABASE' => (string) $db['database'],
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'BCRYPT_ROUNDS' => '4',
            ]
        );

        foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT', 'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'] as $key => $name) {
            if (! empty($db[$key])) {
                $env[$name] = (string) $db[$key];
            }
        }

        return $env;
    }
}
