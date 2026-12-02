<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Services\ReportService;
use App\Services\WebsiteSettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/reports';

    private const EXPORT = '/api/admin/reports/export';

    private User $admin;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->admin = User::factory()->superAdmin()->create(['name' => 'Admin Utama']);
    }

    private function paid(
        User $employee,
        string $plate,
        string $type,
        string $entry,
        string $exit,
        int $amount,
        string $method = 'cash',
        ?string $note = null
    ): ParkingTransaction {
        $n = ++$this->sequence;
        $minutes = (int) round((strtotime($exit) - strtotime($entry)) / 60);

        $ticket = ParkingTransaction::create([
            'ticket_number' => sprintf('PARK%05d', $n),
            'qr_token' => bin2hex(random_bytes(24)),
            'employee_id' => $employee->id,
            'plate_number' => $plate,
            'vehicle_type' => $type,
            'entry_at' => $entry,
            'exit_at' => $exit,
            'ticket_status' => 'completed',
            'payment_status' => 'paid',
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'duration_minutes' => $minutes,
            'total_fee' => $amount,
        ]);

        ParkingPayment::create([
            'payment_number' => sprintf('TRX%05d', $n),
            'parking_transaction_id' => $ticket->id,
            'employee_id' => $employee->id,
            'method' => $method,
            'amount' => $amount,
            'amount_received' => $method === 'cash' ? $amount : null,
            'change_amount' => 0,
            'reference_note' => $note,
            'duration_minutes' => $minutes,
            'paid_at' => $exit,
        ]);

        return $ticket;
    }

    private function open(User $employee, string $plate, string $entry, string $status): void
    {
        $n = ++$this->sequence;

        ParkingTransaction::create([
            'ticket_number' => sprintf('PARK%05d', $n),
            'qr_token' => bin2hex(random_bytes(24)),
            'employee_id' => $employee->id,
            'plate_number' => $plate,
            'vehicle_type' => 'motor',
            'entry_at' => $entry,
            'ticket_status' => $status,
            'payment_status' => $status === 'cancelled' ? 'cancelled' : 'unpaid',
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
        ]);
    }

    /** @return array<string, User> */
    private function scenario(): array
    {
        $andi = User::factory()->employee()->create(['name' => 'Andi']);
        $sari = User::factory()->employee()->create(['name' => 'Sari']);

        $this->paid($andi, 'DD 1111 AA', 'motor', '2026-11-29 08:00:00', '2026-11-29 10:00:00', 10000, 'cash');
        $this->paid($andi, 'DD 2222 BB', 'mobil', '2026-11-29 09:00:00', '2026-11-29 11:00:00', 20000, 'qris');
        $this->paid($sari, 'DP 3333 CC', 'motor', '2026-11-29 10:00:00', '2026-11-29 10:30:00', 0, 'cash');
        $this->paid($andi, 'DD 4444 DD', 'motor', '2026-11-28 09:00:00', '2026-11-28 10:00:00', 5000, 'debit');
        $this->paid($sari, 'DW 5555 EE', 'truk', '2026-11-28 23:30:00', '2026-11-29 00:30:00', 8000, 'other');
        $this->paid($sari, 'DP 6666 FF', 'motor', '2026-11-25 08:00:00', '2026-11-25 09:00:00', 5000, 'cash');
        $this->paid($andi, 'DD 7777 GG', 'mobil', '2026-11-10 08:00:00', '2026-11-10 10:00:00', 12000, 'qris');
        $this->paid($sari, 'DP 8888 HH', 'motor', '2026-10-30 08:00:00', '2026-10-30 09:00:00', 7000, 'cash');
        $this->paid($andi, 'DD 9999 II', 'motor', '2025-12-30 10:00:00', '2025-12-30 10:30:00', 6000, 'cash');

        $this->open($andi, 'DD 1010 JJ', '2026-11-29 11:00:00', 'active');
        $this->open($sari, 'DP 1212 KK', '2026-11-29 11:30:00', 'cancelled');

        return ['andi' => $andi, 'sari' => $sari];
    }

    private function report(array $query = []): TestResponse
    {
        return $this->actingAs($this->admin)->getJson(self::URL . ($query ? '?' . http_build_query($query) : ''));
    }

    /** @return array<int, array<int, string|null>> */
    private function csv(TestResponse $response): array
    {
        $content = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $content, 'CSV harus diawali BOM UTF-8.');

        return array_map(
            fn (string $line) => str_getcsv($line, ';', '"', ''),
            preg_split('/\r?\n/', rtrim(substr($content, 3), "\r\n"))
        );
    }

    /* ---------- Akses ---------- */

    public function test_only_super_admins_can_read_or_export_reports(): void
    {
        $employee = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();

        foreach ([self::URL, self::EXPORT . '?type=summary'] as $url) {
            $this->getJson($url)->assertUnauthorized();

            foreach ([$employee, $special] as $user) {
                $this->actingAs($user)->getJson($url)->assertForbidden()->assertJsonPath('code', 'forbidden');
            }
        }

        $this->assertSame(0, ActivityLog::query()->where('action', 'report.exported')->count());
    }

    /* ---------- Ringkasan per periode ---------- */

    public function test_today(): void
    {
        $this->scenario();

        $this->report(['preset' => 'today'])
            ->assertOk()
            ->assertJsonPath('period.preset', 'today')
            ->assertJsonPath('period.from', '2026-11-29')
            ->assertJsonPath('period.to', '2026-11-29')
            ->assertJsonPath('period.days', 1)
            ->assertJsonPath('period.group', 'day')
            ->assertJsonPath('period.groups', ['day', 'month', 'year'])
            ->assertJsonPath('summary.vehicles_in', 4)
            ->assertJsonPath('summary.vehicles_out', 4)
            ->assertJsonPath('summary.cancelled', 1)
            ->assertJsonPath('summary.transactions', 4)
            ->assertJsonPath('summary.free_transactions', 1)
            ->assertJsonPath('summary.revenue', 38000)
            ->assertJsonPath('summary.average_fee', 9500)
            ->assertJsonCount(1, 'series')
            ->assertJsonPath('series.0.key', '2026-11-29')
            ->assertJsonPath('series.0.revenue', 38000)
            ->assertJsonPath('series.0.transactions', 4)
            ->assertJsonPath('series.0.entries', 4)
            ->assertJsonPath('series.0.exits', 4);
    }

    public function test_yesterday(): void
    {
        $this->scenario();

        $this->report(['preset' => 'yesterday'])
            ->assertOk()
            ->assertJsonPath('period.from', '2026-11-28')
            ->assertJsonPath('period.to', '2026-11-28')
            ->assertJsonPath('summary.vehicles_in', 2)
            ->assertJsonPath('summary.vehicles_out', 1)
            ->assertJsonPath('summary.transactions', 1)
            ->assertJsonPath('summary.revenue', 5000)
            ->assertJsonPath('summary.average_fee', 5000)
            ->assertJsonPath('summary.free_transactions', 0)
            ->assertJsonPath('by_employee.0.name', 'Andi');
    }

    public function test_the_week_starts_on_monday_and_ends_today(): void
    {
        $this->scenario();

        $response = $this->report(['preset' => 'week'])
            ->assertOk()
            ->assertJsonPath('period.from', '2026-11-23')
            ->assertJsonPath('period.to', '2026-11-29')
            ->assertJsonPath('period.days', 7)
            ->assertJsonPath('period.group', 'day')
            ->assertJsonPath('summary.vehicles_in', 7)
            ->assertJsonPath('summary.vehicles_out', 6)
            ->assertJsonPath('summary.transactions', 6)
            ->assertJsonPath('summary.revenue', 48000)
            ->assertJsonPath('summary.average_fee', 8000)
            ->assertJsonCount(7, 'series');

        $series = collect($response->json('series'))->keyBy('key');

        $this->assertSame(
            ['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27', '2026-11-28', '2026-11-29'],
            $series->keys()->all()
        );
        $this->assertSame(['revenue' => 5000, 'transactions' => 1, 'entries' => 1, 'exits' => 1], collect($series['2026-11-25'])->except('key')->all());
        $this->assertSame(['revenue' => 5000, 'transactions' => 1, 'entries' => 2, 'exits' => 1], collect($series['2026-11-28'])->except('key')->all());
        $this->assertSame(['revenue' => 38000, 'transactions' => 4, 'entries' => 4, 'exits' => 4], collect($series['2026-11-29'])->except('key')->all());
        $this->assertSame(['revenue' => 0, 'transactions' => 0, 'entries' => 0, 'exits' => 0], collect($series['2026-11-26'])->except('key')->all());
    }

    public function test_the_month_is_the_default_and_covers_the_first_day_until_today(): void
    {
        $this->scenario();

        $response = $this->report()
            ->assertOk()
            ->assertJsonPath('period.preset', 'month')
            ->assertJsonPath('period.from', '2026-11-01')
            ->assertJsonPath('period.to', '2026-11-29')
            ->assertJsonPath('period.days', 29)
            ->assertJsonPath('period.group', 'day')
            ->assertJsonPath('summary.vehicles_in', 8)
            ->assertJsonPath('summary.vehicles_out', 7)
            ->assertJsonPath('summary.cancelled', 1)
            ->assertJsonPath('summary.transactions', 7)
            ->assertJsonPath('summary.free_transactions', 1)
            ->assertJsonPath('summary.revenue', 60000)
            ->assertJsonPath('summary.average_fee', 8571)
            ->assertJsonCount(29, 'series');

        $this->assertSame(12000, collect($response->json('series'))->firstWhere('key', '2026-11-10')['revenue']);
    }

    public function test_the_year_is_grouped_by_month_by_default(): void
    {
        $this->scenario();

        $response = $this->report(['preset' => 'year'])
            ->assertOk()
            ->assertJsonPath('period.from', '2026-01-01')
            ->assertJsonPath('period.days', 333)
            ->assertJsonPath('period.group', 'month')
            ->assertJsonPath('summary.vehicles_in', 9)
            ->assertJsonPath('summary.vehicles_out', 8)
            ->assertJsonPath('summary.transactions', 8)
            ->assertJsonPath('summary.revenue', 67000)
            ->assertJsonPath('summary.average_fee', 8375)
            ->assertJsonCount(11, 'series');

        $series = collect($response->json('series'))->keyBy('key');

        $this->assertSame('2026-01', $series->keys()->first());
        $this->assertSame('2026-11', $series->keys()->last());
        $this->assertSame(['revenue' => 7000, 'transactions' => 1, 'entries' => 1, 'exits' => 1], collect($series['2026-10'])->except('key')->all());
        $this->assertSame(['revenue' => 60000, 'transactions' => 7, 'entries' => 8, 'exits' => 7], collect($series['2026-11'])->except('key')->all());
        $this->assertSame(0, $series['2026-03']['revenue']);
    }

    /* ---------- Rincian ---------- */

    public function test_revenue_by_employee(): void
    {
        $this->scenario();

        $this->report(['preset' => 'today'])->assertOk()
            ->assertJsonCount(2, 'by_employee')
            ->assertJsonPath('by_employee.0.name', 'Andi')
            ->assertJsonPath('by_employee.0.transactions', 2)
            ->assertJsonPath('by_employee.0.revenue', 30000)
            ->assertJsonPath('by_employee.0.share_pm', 789)
            ->assertJsonPath('by_employee.1.name', 'Sari')
            ->assertJsonPath('by_employee.1.transactions', 2)
            ->assertJsonPath('by_employee.1.revenue', 8000)
            ->assertJsonPath('by_employee.1.share_pm', 211);

        $this->report(['preset' => 'month'])->assertOk()
            ->assertJsonPath('by_employee.0.revenue', 47000)
            ->assertJsonPath('by_employee.0.transactions', 4)
            ->assertJsonPath('by_employee.0.share_pm', 783)
            ->assertJsonPath('by_employee.1.revenue', 13000)
            ->assertJsonPath('by_employee.1.transactions', 3)
            ->assertJsonPath('by_employee.1.share_pm', 217);
    }

    public function test_revenue_by_vehicle_type_uses_the_ticket_type(): void
    {
        $this->scenario();

        $response = $this->report(['preset' => 'today'])->assertOk();

        $this->assertSame(
            [
                ['type' => 'mobil', 'label' => 'Mobil', 'transactions' => 1, 'revenue' => 20000, 'share_pm' => 526],
                ['type' => 'motor', 'label' => 'Motor', 'transactions' => 2, 'revenue' => 10000, 'share_pm' => 263],
                ['type' => 'truk', 'label' => 'Truk', 'transactions' => 1, 'revenue' => 8000, 'share_pm' => 211],
            ],
            $response->json('by_vehicle_type')
        );

        $month = $this->report(['preset' => 'month'])->assertOk()->json('by_vehicle_type');

        $this->assertSame(['mobil', 'motor', 'truk'], array_column($month, 'type'));
        $this->assertSame([32000, 20000, 8000], array_column($month, 'revenue'));
        $this->assertSame([533, 333, 133], array_column($month, 'share_pm'));
    }

    public function test_revenue_by_payment_method(): void
    {
        $this->scenario();

        $this->assertSame(
            [
                ['method' => 'qris', 'label' => 'QRIS', 'transactions' => 1, 'revenue' => 20000, 'share_pm' => 526],
                ['method' => 'cash', 'label' => 'Tunai', 'transactions' => 2, 'revenue' => 10000, 'share_pm' => 263],
                ['method' => 'other', 'label' => 'Metode Lainnya', 'transactions' => 1, 'revenue' => 8000, 'share_pm' => 211],
            ],
            $this->report(['preset' => 'today'])->assertOk()->json('by_method')
        );

        $month = $this->report(['preset' => 'month'])->assertOk()->json('by_method');

        $this->assertSame(['qris', 'cash', 'other', 'debit'], array_column($month, 'method'));
        $this->assertSame([32000, 15000, 8000, 5000], array_column($month, 'revenue'));
    }

    public function test_every_breakdown_adds_up_to_the_summary(): void
    {
        $this->scenario();

        foreach (['today', 'yesterday', 'week', 'month', 'year'] as $preset) {
            $data = $this->report(['preset' => $preset])->assertOk()->json();

            foreach (['by_employee', 'by_vehicle_type', 'by_method'] as $key) {
                $this->assertSame($data['summary']['revenue'], array_sum(array_column($data[$key], 'revenue')), "{$preset}: {$key} pendapatan");
                $this->assertSame($data['summary']['transactions'], array_sum(array_column($data[$key], 'transactions')), "{$preset}: {$key} transaksi");
            }

            $series = $data['series'];

            $this->assertSame($data['summary']['revenue'], array_sum(array_column($series, 'revenue')), "{$preset}: seri pendapatan");
            $this->assertSame($data['summary']['transactions'], array_sum(array_column($series, 'transactions')), "{$preset}: seri transaksi");
            $this->assertSame($data['summary']['vehicles_in'], array_sum(array_column($series, 'entries')), "{$preset}: seri masuk");
            $this->assertSame($data['summary']['vehicles_out'], array_sum(array_column($series, 'exits')), "{$preset}: seri keluar");
        }
    }

    public function test_an_empty_database_returns_zeros_and_filled_buckets(): void
    {
        $response = $this->report(['preset' => 'month'])
            ->assertOk()
            ->assertJsonPath('summary.vehicles_in', 0)
            ->assertJsonPath('summary.vehicles_out', 0)
            ->assertJsonPath('summary.cancelled', 0)
            ->assertJsonPath('summary.transactions', 0)
            ->assertJsonPath('summary.free_transactions', 0)
            ->assertJsonPath('summary.revenue', 0)
            ->assertJsonPath('summary.average_fee', 0)
            ->assertJsonPath('by_employee', [])
            ->assertJsonPath('by_vehicle_type', [])
            ->assertJsonPath('by_method', [])
            ->assertJsonCount(29, 'series');

        foreach ($response->json('series') as $row) {
            $this->assertSame(0, $row['revenue'] + $row['transactions'] + $row['entries'] + $row['exits']);
        }
    }

    public function test_cancelled_tickets_are_not_counted_as_vehicles_in(): void
    {
        $andi = User::factory()->employee()->create();

        $this->open($andi, 'DD 1111 AA', '2026-11-29 08:00:00', 'cancelled');
        $this->open($andi, 'DD 2222 BB', '2026-11-29 09:00:00', 'active');

        $this->report(['preset' => 'today'])->assertOk()
            ->assertJsonPath('summary.vehicles_in', 1)
            ->assertJsonPath('summary.cancelled', 1)
            ->assertJsonPath('summary.transactions', 0);
    }

    public function test_day_boundaries_use_the_start_of_the_server_day(): void
    {
        $andi = User::factory()->employee()->create();

        $this->paid($andi, 'DD 1111 AA', 'motor', '2026-11-28 22:00:00', '2026-11-28 23:59:59', 1000);
        $this->paid($andi, 'DD 2222 BB', 'motor', '2026-11-28 23:00:00', '2026-11-29 00:00:00', 2000);

        $this->report(['preset' => 'today'])->assertOk()->assertJsonPath('summary.revenue', 2000)->assertJsonPath('summary.transactions', 1);
        $this->report(['preset' => 'yesterday'])->assertOk()->assertJsonPath('summary.revenue', 1000)->assertJsonPath('summary.transactions', 1);
    }

    public function test_the_report_matches_the_admin_dashboard(): void
    {
        $this->scenario();

        $dashboard = $this->actingAs($this->admin)->getJson('/api/admin/dashboard')->assertOk()->json();

        $today = $this->report(['preset' => 'today'])->json('summary');
        $month = $this->report(['preset' => 'month'])->json('summary');
        $week = $this->report(['preset' => 'custom', 'date_from' => '2026-11-23', 'date_to' => '2026-11-29'])->json('summary');

        $this->assertSame($dashboard['stats']['revenue_today'], $today['revenue']);
        $this->assertSame($dashboard['stats']['transactions_today'], $today['vehicles_in']);
        $this->assertSame($dashboard['stats']['revenue_month'], $month['revenue']);

        $this->assertSame($dashboard['period']['revenue'], $week['revenue']);
        $this->assertSame($dashboard['period']['paid_transactions'], $week['transactions']);
        $this->assertSame($dashboard['period']['vehicles_in'], $week['vehicles_in']);
        $this->assertSame($dashboard['period']['vehicles_out'], $week['vehicles_out']);
        $this->assertSame($dashboard['period']['average_fee'], $week['average_fee']);
    }

    /* ---------- Rentang kustom dan pengelompokan ---------- */

    public function test_a_custom_range(): void
    {
        $this->scenario();

        $response = $this->report(['preset' => 'custom', 'date_from' => '2025-12-01', 'date_to' => '2026-11-29'])
            ->assertOk()
            ->assertJsonPath('period.preset', 'custom')
            ->assertJsonPath('period.days', 364)
            ->assertJsonPath('period.group', 'month')
            ->assertJsonPath('summary.revenue', 73000)
            ->assertJsonPath('summary.transactions', 9)
            ->assertJsonCount(12, 'series');

        $keys = array_column($response->json('series'), 'key');

        $this->assertSame('2025-12', $keys[0]);
        $this->assertSame('2026-11', $keys[11]);
        $this->assertSame(6000, $response->json('series.0.revenue'));
    }

    public function test_a_single_day_custom_range_equals_that_preset(): void
    {
        $this->scenario();

        $this->assertSame(
            $this->report(['preset' => 'today'])->json('summary'),
            $this->report(['preset' => 'custom', 'date_from' => '2026-11-29', 'date_to' => '2026-11-29'])->json('summary')
        );
    }

    public function test_dates_are_ignored_when_the_preset_is_not_custom(): void
    {
        $this->scenario();

        $this->report(['preset' => 'today', 'date_from' => '2020-01-01', 'date_to' => '2020-01-02'])
            ->assertOk()
            ->assertJsonPath('period.from', '2026-11-29');
    }

    public function test_the_grouping_can_be_chosen(): void
    {
        $this->scenario();

        $this->report(['preset' => 'month', 'group' => 'month'])->assertOk()
            ->assertJsonPath('period.group', 'month')
            ->assertJsonCount(1, 'series')
            ->assertJsonPath('series.0.key', '2026-11')
            ->assertJsonPath('series.0.revenue', 60000);

        $this->report(['preset' => 'year', 'group' => 'year'])->assertOk()
            ->assertJsonPath('period.group', 'year')
            ->assertJsonCount(1, 'series')
            ->assertJsonPath('series.0.key', '2026')
            ->assertJsonPath('series.0.revenue', 67000)
            ->assertJsonPath('series.0.transactions', 8);

        $year = $this->report(['preset' => 'year', 'group' => 'day'])->assertOk()->assertJsonCount(333, 'series');

        $this->assertSame(67000, array_sum(array_column($year->json('series'), 'revenue')));

        $this->report(['preset' => 'today', 'group' => 'auto'])->assertOk()->assertJsonPath('period.group', 'day');
    }

    public function test_partial_months_only_count_data_inside_the_range(): void
    {
        $this->scenario();

        $this->report(['preset' => 'custom', 'date_from' => '2026-11-11', 'date_to' => '2026-11-29', 'group' => 'month'])->assertOk()
            ->assertJsonCount(1, 'series')
            ->assertJsonPath('series.0.revenue', 48000);
    }

    public function test_range_limits_are_enforced_at_their_boundaries(): void
    {
        // 366 hari: per hari masih diizinkan. 367 hari: ditolak.
        $this->report(['preset' => 'custom', 'date_from' => '2025-11-29', 'date_to' => '2026-11-29', 'group' => 'day'])
            ->assertOk()
            ->assertJsonPath('period.days', 366)
            ->assertJsonCount(366, 'series');

        $this->report(['preset' => 'custom', 'date_from' => '2025-11-28', 'date_to' => '2026-11-29', 'group' => 'day'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['group']);

        $this->report(['preset' => 'custom', 'date_from' => '2025-11-28', 'date_to' => '2026-11-29'])
            ->assertOk()
            ->assertJsonPath('period.groups', ['month', 'year']);

        // 1.830 hari: diizinkan dan otomatis per tahun. 1.831 hari: ditolak.
        $this->report(['preset' => 'custom', 'date_from' => '2021-11-26', 'date_to' => '2026-11-29'])
            ->assertOk()
            ->assertJsonPath('period.days', 1830)
            ->assertJsonPath('period.group', 'year')
            ->assertJsonCount(6, 'series');

        $this->report(['preset' => 'custom', 'date_from' => '2021-11-25', 'date_to' => '2026-11-29'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $cases = [
            'periode tidak dikenal' => [['preset' => 'decade'], 'preset'],
            'tanggal awal salah format' => [['preset' => 'custom', 'date_from' => '29/11/2026', 'date_to' => '2026-11-29'], 'date_from'],
            'tanggal tidak ada' => [['preset' => 'custom', 'date_from' => '2026-02-31', 'date_to' => '2026-11-29'], 'date_from'],
            'kustom tanpa tanggal' => [['preset' => 'custom'], 'date_from'],
            'kustom tanpa tanggal akhir' => [['preset' => 'custom', 'date_from' => '2026-11-01'], 'date_to'],
            'rentang terbalik' => [['preset' => 'custom', 'date_from' => '2026-11-29', 'date_to' => '2026-11-01'], 'date_to'],
            'akhir setelah hari ini' => [['preset' => 'custom', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30'], 'date_to'],
            'pengelompokan tidak dikenal' => [['group' => 'week'], 'group'],
        ];

        foreach ($cases as $label => [$query, $field]) {
            $response = $this->report($query);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->actingAs($this->admin)->getJson(self::EXPORT . '?type=pdf')->assertUnprocessable()->assertJsonValidationErrors(['type']);
    }

    /* ---------- Ekspor ---------- */

    public function test_the_summary_export(): void
    {
        $this->scenario();

        $response = $this->actingAs($this->admin)->get(self::EXPORT . '?type=summary&preset=today')->assertOk();

        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('laporan-ringkasan-20261129-20261129.csv', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $rows = $this->csv($response);

        $this->assertSame(['Laporan Parkir', 'BroSeven! Parking'], $rows[0]);
        $this->assertSame(['Periode', '29/11/2026 - 29/11/2026'], $rows[1]);
        $this->assertSame(['Dibuat pada', '29/11/2026 12:00:00'], $rows[2]);

        foreach ([
            ['Kendaraan Masuk', '4'],
            ['Kendaraan Keluar', '4'],
            ['Karcis Dibatalkan', '1'],
            ['Total Transaksi', '4'],
            ['Transaksi Gratis', '1'],
            ['Total Pendapatan (Rp)', '38000'],
            ['Rata-rata per Transaksi (Rp)', '9500'],
            ['PENDAPATAN PER HARI'],
            ['Periode', 'Kendaraan Masuk', 'Kendaraan Keluar', 'Transaksi', 'Pendapatan (Rp)'],
            ['29/11/2026', '4', '4', '4', '38000'],
            ['TOTAL', '4', '4', '4', '38000'],
            ['PENDAPATAN PER KARYAWAN'],
            ['Karyawan', 'Transaksi', 'Pendapatan (Rp)', 'Persentase (%)'],
            ['Andi', '2', '30000', '78,9'],
            ['Sari', '2', '8000', '21,1'],
            ['PENDAPATAN PER JENIS KENDARAAN'],
            ['Mobil', '1', '20000', '52,6'],
            ['Motor', '2', '10000', '26,3'],
            ['Truk', '1', '8000', '21,1'],
            ['PENDAPATAN PER METODE PEMBAYARAN'],
            ['QRIS', '1', '20000', '52,6'],
            ['Tunai', '2', '10000', '26,3'],
            ['Metode Lainnya', '1', '8000', '21,1'],
        ] as $expected) {
            $this->assertContains($expected, $rows, 'Baris tidak ditemukan: ' . implode(' | ', $expected));
        }
    }

    public function test_the_summary_export_uses_the_chosen_grouping_and_the_app_name(): void
    {
        $this->scenario();

        $this->admin->forceFill([])->save();
        app(WebsiteSettingsService::class)->update($this->admin, ['app_name' => 'Parkir Sejahtera']);

        $rows = $this->csv(
            $this->actingAs($this->admin)->get(self::EXPORT . '?type=summary&preset=year&group=month')->assertOk()
        );

        $this->assertSame(['Laporan Parkir', 'Parkir Sejahtera'], $rows[0]);
        $this->assertContains(['PENDAPATAN PER BULAN'], $rows);
        $this->assertContains(['10/2026', '1', '1', '1', '7000'], $rows);
        $this->assertContains(['11/2026', '8', '7', '7', '60000'], $rows);
        $this->assertContains(['TOTAL', '9', '8', '8', '67000'], $rows);
    }

    public function test_the_summary_is_the_default_export_type(): void
    {
        $this->scenario();

        $response = $this->actingAs($this->admin)->get(self::EXPORT . '?preset=week')->assertOk();

        $this->assertStringContainsString('laporan-ringkasan-20261123-20261129.csv', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_the_transactions_export_lists_one_row_per_payment_in_time_order(): void
    {
        $this->scenario();

        $response = $this->actingAs($this->admin)->get(self::EXPORT . '?type=transactions&preset=today')->assertOk();

        $this->assertStringContainsString('laporan-transaksi-20261129-20261129.csv', (string) $response->headers->get('Content-Disposition'));

        $rows = $this->csv($response);

        $this->assertSame([
            'No. Transaksi', 'Waktu Bayar', 'No. Karcis', 'Nopol', 'Jenis Kendaraan', 'Petugas', 'Waktu Masuk',
            'Waktu Keluar', 'Durasi (menit)', 'Metode', 'Total (Rp)', 'Uang Diterima (Rp)', 'Kembalian (Rp)', 'Referensi',
        ], $rows[0]);

        $this->assertCount(5, $rows);
        $this->assertSame(['PARK00005', 'PARK00001', 'PARK00003', 'PARK00002'], array_column(array_slice($rows, 1), 2));

        $this->assertSame(
            ['TRX00005', '29/11/2026 00:30:00', 'PARK00005', 'DW 5555 EE', 'Truk', 'Sari', '28/11/2026 23:30:00', '29/11/2026 00:30:00', '60', 'Metode Lainnya', '8000', '', '0', ''],
            $rows[1]
        );
        $this->assertSame('Tunai', $rows[2][9]);
        $this->assertSame('10000', $rows[2][11]);
        $this->assertSame('0', $rows[3][10], 'Transaksi gratis ikut diekspor dengan total 0.');

        $total = array_sum(array_map('intval', array_column(array_slice($rows, 1), 10)));

        $this->assertSame(38000, $total);
    }

    public function test_the_transactions_export_streams_in_chunks_without_losing_or_repeating_rows(): void
    {
        $andi = User::factory()->employee()->create();

        // 2.300 pembayaran, sebagian berwaktu sama persis, melewati batas potongan 1.000 baris.
        $rows = [];

        for ($i = 1; $i <= 2300; $i++) {
            $n = ++$this->sequence;
            $at = sprintf('2026-11-29 %02d:%02d:00', intdiv($i, 120), intdiv($i % 120, 2));

            $rows[] = [
                'ticket_number' => sprintf('PARK%05d', $n),
                'qr_token' => bin2hex(random_bytes(24)),
                'employee_id' => $andi->id,
                'plate_number' => sprintf('DD %04d AA', $n),
                'plate_number_normalized' => sprintf('DD%04dAA', $n),
                'vehicle_type' => 'motor',
                'entry_at' => $at,
                'exit_at' => $at,
                'ticket_status' => 'completed',
                'payment_status' => 'paid',
                'rate_per_hour' => 5000,
                'minimum_fee' => 5000,
                'grace_period_minutes' => 0,
                'rounding_minutes' => 60,
                'duration_minutes' => 0,
                'total_fee' => 1000,
                'created_at' => $at,
                'updated_at' => $at,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            ParkingTransaction::query()->insert($chunk);
        }

        $payments = [];

        foreach (ParkingTransaction::query()->orderBy('id')->get(['id', 'ticket_number', 'exit_at']) as $ticket) {
            $payments[] = [
                'payment_number' => 'TRX' . substr($ticket->ticket_number, 4),
                'parking_transaction_id' => $ticket->id,
                'employee_id' => $andi->id,
                'method' => 'cash',
                'amount' => 1000,
                'amount_received' => 1000,
                'change_amount' => 0,
                'duration_minutes' => 0,
                'paid_at' => $ticket->exit_at->format('Y-m-d H:i:s'),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        foreach (array_chunk($payments, 500) as $chunk) {
            ParkingPayment::query()->insert($chunk);
        }

        $csv = $this->csv($this->actingAs($this->admin)->get(self::EXPORT . '?type=transactions&preset=today')->assertOk());
        $data = array_slice($csv, 1);

        $this->assertCount(2300, $data);
        $this->assertCount(2300, array_unique(array_column($data, 0)), 'Tidak boleh ada baris ganda.');
        $this->assertSame(2300000, array_sum(array_map('intval', array_column($data, 10))));
    }

    public function test_spreadsheet_formulas_in_text_cells_are_neutralised(): void
    {
        $evil = User::factory()->employee()->create(['name' => '=HYPERLINK("http://x.test","klik")']);

        $this->paid($evil, 'DD 1111 AA', 'motor', '2026-11-29 08:00:00', '2026-11-29 09:00:00', 5000, 'other', '+1+1');
        $this->paid($evil, 'DD 2222 BB', 'motor', '2026-11-29 08:00:00', '2026-11-29 09:30:00', 5000, 'other', '@SUM(1)');

        $rows = $this->csv($this->actingAs($this->admin)->get(self::EXPORT . '?type=transactions&preset=today')->assertOk());

        $this->assertStringStartsWith("'=HYPERLINK", $rows[1][5]);
        $this->assertSame("'+1+1", $rows[1][13]);
        $this->assertSame("'@SUM(1)", $rows[2][13]);

        $summary = $this->csv($this->actingAs($this->admin)->get(self::EXPORT . '?type=summary&preset=today')->assertOk());

        $this->assertStringStartsWith("'=HYPERLINK", collect($summary)->first(fn ($row) => str_contains((string) ($row[0] ?? ''), 'HYPERLINK'))[0]);

        // Angka tetap angka biasa (tidak diberi awalan).
        $this->assertSame('5000', $rows[1][10]);
    }

    public function test_a_transactions_export_over_the_limit_is_refused(): void
    {
        $this->scenario();

        $this->app->singleton(ReportService::class, fn ($app) => new ReportService($app->make(WebsiteSettingsService::class), 2));

        $response = $this->actingAs($this->admin)->getJson(self::EXPORT . '?type=transactions&preset=month')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from']);

        $this->assertStringContainsString('Persempit rentang', $response->json('errors.date_from.0'));
        $this->assertSame(0, ActivityLog::query()->where('action', 'report.exported')->count());

        // Ekspor ringkasan tidak terkena batas baris.
        $this->actingAs($this->admin)->get(self::EXPORT . '?type=summary&preset=month')->assertOk();
    }

    public function test_exports_are_written_to_the_activity_log(): void
    {
        $this->scenario();

        $this->actingAs($this->admin)->get(self::EXPORT . '?type=summary&preset=week')->assertOk()->streamedContent();
        $this->actingAs($this->admin)->get(self::EXPORT . '?type=transactions&preset=today')->assertOk()->streamedContent();

        $logs = ActivityLog::query()->where('action', 'report.exported')->orderBy('id')->get();

        $this->assertCount(2, $logs);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertSame('Laporan ringkasan diekspor (23/11/2026 - 29/11/2026)', $logs[0]->description);
        $this->assertSame(['type' => 'summary', 'from' => '2026-11-23', 'to' => '2026-11-29'], $logs[0]->properties);
        $this->assertSame('transactions', $logs[1]->properties['type']);
        $this->assertSame(4, $logs[1]->properties['rows']);

        $this->actingAs($this->admin)->getJson('/api/admin/activities?category=report')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('items.0.label', 'Laporan diekspor')
            ->assertJsonPath('items.0.category', 'report');
    }
}
