<?php

namespace Tests\Feature;

use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PerformanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $andi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->admin = User::factory()->superAdmin()->create();
        $this->andi = User::factory()->employee()->create(['name' => 'Andi']);

        foreach (['motor' => 5000, 'mobil' => 10000] as $type => $perHour) {
            ParkingRate::create([
                'vehicle_type' => $type,
                'rate_per_hour' => $perHour,
                'minimum_fee' => $perHour,
                'grace_period_minutes' => 0,
                'rounding_minutes' => 60,
                'effective_from' => now()->subDay(),
                'is_active' => true,
            ]);
        }
    }

    /** Menambah transaksi (selesai, aktif, dibatalkan) beserta pembayarannya lewat insert massal. */
    private function bulk(User $employee, int $count, int $offset): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $n = $offset + $i;
            $state = ['completed', 'completed', 'active', 'cancelled'][$n % 4];
            $entry = now()->startOfDay()->addMinutes($n % 700);
            $exit = $state === 'completed' ? $entry->copy()->addMinutes(60) : null;

            $rows[] = [
                'ticket_number' => sprintf('PERF%05d', $n),
                'qr_token' => bin2hex(random_bytes(24)),
                'employee_id' => $employee->id,
                'plate_number' => sprintf('DD %05d XX', $n),
                'plate_number_normalized' => sprintf('DD%05dXX', $n),
                'vehicle_type' => ['motor', 'mobil'][$n % 2],
                'entry_at' => $entry->format('Y-m-d H:i:s'),
                'exit_at' => $exit?->format('Y-m-d H:i:s'),
                'ticket_status' => $state,
                'payment_status' => $state === 'completed' ? 'paid' : ($state === 'cancelled' ? 'cancelled' : 'unpaid'),
                'rate_per_hour' => 5000,
                'minimum_fee' => 5000,
                'grace_period_minutes' => 0,
                'rounding_minutes' => 60,
                'duration_minutes' => $state === 'completed' ? 60 : null,
                'total_fee' => $state === 'completed' ? 5000 : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            ParkingTransaction::query()->insert($chunk);
        }

        $payments = [];

        ParkingTransaction::query()
            ->where('ticket_status', 'completed')
            ->whereDoesntHave('payment')
            ->get(['id', 'ticket_number', 'exit_at', 'employee_id'])
            ->each(function (ParkingTransaction $ticket) use (&$payments, $now) {
                $payments[] = [
                    'payment_number' => 'PRF' . substr($ticket->ticket_number, 4),
                    'parking_transaction_id' => $ticket->id,
                    'employee_id' => $ticket->employee_id,
                    'method' => 'cash',
                    'amount' => 5000,
                    'amount_received' => 5000,
                    'change_amount' => 0,
                    'duration_minutes' => 60,
                    'paid_at' => $ticket->exit_at->format('Y-m-d H:i:s'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            });

        foreach (array_chunk($payments, 500) as $chunk) {
            ParkingPayment::query()->insert($chunk);
        }
    }

    private function logs(int $count): void
    {
        $now = now()->format('Y-m-d H:i:s');

        DB::table('activity_logs')->insert(array_map(fn (int $i) => [
            'user_id' => $this->andi->id,
            'action' => 'ticket.created',
            'description' => "Aktivitas uji {$i}",
            'created_at' => $now,
        ], range(1, $count)));
    }

    private function countQueries(User $actor, string $url): int
    {
        // Pemanasan agar pembukaan awal (cache, koneksi) tidak ikut terhitung.
        $this->actingAs($actor)->getJson($url)->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($actor)->getJson($url)->assertOk();

        $count = count(DB::getQueryLog());

        DB::disableQueryLog();

        return $count;
    }

    private function assertIndex(string $table, array $columns, bool $unique = false): void
    {
        $found = collect(Schema::getIndexes($table))
            ->contains(fn ($index) => $index['columns'] === $columns && (! $unique || $index['unique']));

        $this->assertTrue($found, sprintf('Indeks%s (%s) pada tabel %s tidak ditemukan.', $unique ? ' unik' : '', implode(', ', $columns), $table));
    }

    public function test_the_indexes_the_queries_depend_on_exist(): void
    {
        $required = [
            'parking_transactions' => [
                [['ticket_number'], true], [['qr_token'], true], [['active_plate_key'], true],
                [['plate_number_normalized'], false], [['employee_id', 'entry_at'], false],
                [['ticket_status', 'payment_status'], false], [['entry_at'], false], [['exit_at'], false],
            ],
            'parking_payments' => [
                [['payment_number'], true], [['parking_transaction_id'], true],
                [['method'], false], [['paid_at'], false], [['employee_id', 'paid_at'], false],
            ],
            'activity_logs' => [
                [['action'], false], [['created_at'], false], [['user_id', 'created_at'], false],
                [['subject_type', 'subject_id'], false],
            ],
            'users' => [[['email'], true], [['role', 'status'], false], [['status'], false]],
            'parking_rates' => [[['vehicle_type', 'is_active', 'effective_from'], false]],
            'sessions' => [[['user_id'], false]],
        ];

        foreach ($required as $table => $indexes) {
            foreach ($indexes as [$columns, $unique]) {
                $this->assertIndex($table, $columns, $unique);
            }
        }
    }

    public function test_list_endpoints_run_a_constant_number_of_queries_as_data_grows(): void
    {
        $this->bulk($this->andi, 3, 0);
        User::factory()->employee()->count(2)->create();
        $this->logs(3);

        $endpoints = [
            ['Riwayat karyawan', 'andi', '/api/employee/transactions'],
            ['Karcis aktif', 'andi', '/api/employee/tickets'],
            ['Dashboard karyawan', 'andi', '/api/employee/dashboard'],
            ['Ringkasan sidebar karyawan', 'andi', '/api/employee/summary'],
            ['Tarif', 'andi', '/api/employee/rates'],
            ['Transaksi admin', 'admin', '/api/admin/transactions'],
            ['Dashboard admin', 'admin', '/api/admin/dashboard'],
            ['Laporan', 'admin', '/api/admin/reports?preset=today'],
            ['Pengguna', 'admin', '/api/admin/users'],
            ['Aktivitas', 'admin', '/api/admin/activities'],
        ];

        $before = [];

        foreach ($endpoints as [$label, $who, $url]) {
            $before[$label] = $this->countQueries($this->{$who}, $url);
        }

        $this->bulk($this->andi, 40, 100);
        User::factory()->employee()->count(25)->create();
        $this->logs(40);

        foreach ($endpoints as [$label, $who, $url]) {
            $this->assertSame(
                $before[$label],
                $this->countQueries($this->{$who}, $url),
                "{$label}: jumlah kueri berubah saat data bertambah (kemungkinan N+1 query)."
            );
        }
    }

    public function test_page_sizes_are_capped(): void
    {
        $this->bulk($this->andi, 60, 0);

        foreach ([
            [$this->andi, '/api/employee/transactions'],
            [$this->admin, '/api/admin/transactions'],
            [$this->admin, '/api/admin/users'],
            [$this->admin, '/api/admin/activities'],
        ] as [$actor, $url]) {
            $this->actingAs($actor)->getJson($url . '?per_page=500')->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
        }

        $this->actingAs($this->admin)->getJson('/api/admin/transactions?per_page=50')
            ->assertOk()
            ->assertJsonCount(50, 'items');
    }

    public function test_reports_stay_consistent_on_a_larger_data_set(): void
    {
        $this->bulk($this->andi, 400, 0);
        $this->bulk(User::factory()->employee()->create(['name' => 'Sari']), 200, 1000);

        $report = $this->actingAs($this->admin)->getJson('/api/admin/reports?preset=today')->assertOk()->json();
        $summary = $report['summary'];

        $this->assertSame((int) ParkingPayment::query()->sum('amount'), $summary['revenue']);
        $this->assertSame(ParkingPayment::query()->count(), $summary['transactions']);
        $this->assertSame(ParkingTransaction::query()->where('ticket_status', '!=', 'cancelled')->count(), $summary['vehicles_in']);
        $this->assertSame(ParkingTransaction::query()->where('ticket_status', 'completed')->count(), $summary['vehicles_out']);
        $this->assertSame(ParkingTransaction::query()->where('ticket_status', 'cancelled')->count(), $summary['cancelled']);

        foreach (['by_employee', 'by_vehicle_type', 'by_method'] as $key) {
            $this->assertSame($summary['revenue'], array_sum(array_column($report[$key], 'revenue')), $key);
            $this->assertSame($summary['transactions'], array_sum(array_column($report[$key], 'transactions')), $key);
        }

        $admin = $this->actingAs($this->admin)->getJson('/api/admin/dashboard')->assertOk()->json();

        $this->assertSame($summary['revenue'], $admin['stats']['revenue_today']);
        $this->assertSame($summary['vehicles_in'], $admin['stats']['transactions_today']);
    }
}
