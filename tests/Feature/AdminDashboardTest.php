<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/dashboard';

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
    }

    private function ticket(User $employee, string $entryAt, array $overrides = []): ParkingTransaction
    {
        $n = ++$this->sequence;

        return ParkingTransaction::create(array_merge([
            'ticket_number' => sprintf('TST%05d', $n),
            'qr_token' => hash('sha256', "tst-{$n}"),
            'employee_id' => $employee->id,
            'plate_number' => sprintf('DD %04d AB', $n),
            'vehicle_type' => 'motor',
            'entry_at' => $entryAt,
            'ticket_status' => ParkingTransaction::STATUS_COMPLETED,
            'payment_status' => ParkingTransaction::PAYMENT_PAID,
            'rate_per_hour' => 5000,
        ], $overrides));
    }

    /** Karcis selesai + pembayarannya (dibayar saat keluar). */
    private function completed(User $employee, string $entryAt, string $exitAt, int $amount): ParkingTransaction
    {
        $ticket = $this->ticket($employee, $entryAt, [
            'exit_at' => $exitAt,
            'total_fee' => $amount,
            'duration_minutes' => 60,
        ]);

        ParkingPayment::create([
            'payment_number' => sprintf('TRX%06d', $ticket->id),
            'parking_transaction_id' => $ticket->id,
            'employee_id' => $employee->id,
            'method' => ParkingPayment::METHOD_CASH,
            'amount' => $amount,
            'duration_minutes' => 60,
            'paid_at' => $exitAt,
        ]);

        return $ticket;
    }

    /** @return array{0: User, 1: User, 2: User} [admin, andi, sari] */
    private function scenario(): array
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create(['name' => 'Andi', 'last_login_at' => '2026-11-28 08:00:00']);
        $sari = User::factory()->employee()->create(['name' => 'Sari', 'last_login_at' => '2026-11-29 09:00:00']);

        User::factory()->pending()->create();
        User::factory()->rejected()->create();
        User::factory()->inactive()->create();

        $this->completed($andi, '2026-11-29 08:00:00', '2026-11-29 10:00:00', 10000); // T1
        $this->ticket($andi, '2026-11-29 09:00:00', [                                  // T2
            'ticket_status' => ParkingTransaction::STATUS_ACTIVE,
            'payment_status' => ParkingTransaction::PAYMENT_UNPAID,
        ]);
        $this->completed($sari, '2026-11-28 09:00:00', '2026-11-28 11:00:00', 5000);   // T3
        $this->completed($sari, '2026-11-05 09:00:00', '2026-11-05 12:00:00', 20000);  // T4
        $this->completed($sari, '2026-10-30 08:00:00', '2026-10-30 09:00:00', 7000);   // T5
        $this->ticket($sari, '2026-11-29 11:00:00', [                                  // T6
            'ticket_status' => ParkingTransaction::STATUS_CANCELLED,
            'payment_status' => ParkingTransaction::PAYMENT_CANCELLED,
        ]);

        return [$admin, $andi, $sari];
    }

    public function test_guest_and_employee_cannot_access_the_dashboard(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)->getJson(self::URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_empty_database_returns_zeros_and_empty_lists(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $response = $this->actingAs($admin)->getJson(self::URL)->assertOk();

        $response
            ->assertJsonPath('stats.total_users', 1)
            ->assertJsonPath('stats.active_employees', 0)
            ->assertJsonPath('stats.pending_users', 0)
            ->assertJsonPath('stats.parked_now', 0)
            ->assertJsonPath('stats.transactions_today', 0)
            ->assertJsonPath('stats.revenue_today', 0)
            ->assertJsonPath('stats.revenue_month', 0)
            ->assertJsonPath('period.revenue', 0)
            ->assertJsonPath('period.average_fee', 0)
            ->assertJsonPath('recent_transactions', [])
            ->assertJsonPath('active_employees', [])
            ->assertJsonPath('recent_registrations', [])
            ->assertJsonPath('recent_activities', [])
            ->assertJsonCount(7, 'series');

        foreach ($response->json('series') as $row) {
            $this->assertSame(0, $row['revenue']);
            $this->assertSame(0, $row['entries']);
            $this->assertSame(0, $row['exits']);
        }
    }

    public function test_stat_cards_are_accurate(): void
    {
        [$admin] = $this->scenario();

        $this->actingAs($admin)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('stats.total_users', 6)        // admin + andi + sari + pending + rejected + inactive
            ->assertJsonPath('stats.active_employees', 2)
            ->assertJsonPath('stats.pending_users', 1)
            ->assertJsonPath('stats.parked_now', 1)         // T2
            ->assertJsonPath('stats.transactions_today', 2) // T1 + T2 (T6 dibatalkan tidak dihitung)
            ->assertJsonPath('stats.revenue_today', 10000)  // T1
            ->assertJsonPath('stats.revenue_month', 35000); // T1 + T3 + T4 (T5 bulan lalu)
    }

    public function test_seven_day_chart_and_period_summary(): void
    {
        [$admin] = $this->scenario();

        $response = $this->actingAs($admin)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('range.days', 7)
            ->assertJsonPath('range.start', '2026-11-23')
            ->assertJsonPath('range.end', '2026-11-29')
            ->assertJsonCount(7, 'series')
            ->assertJsonPath('series.0.date', '2026-11-23')
            ->assertJsonPath('series.6.date', '2026-11-29')
            ->assertJsonPath('period.revenue', 15000)       // 10.000 + 5.000
            ->assertJsonPath('period.paid_transactions', 2)
            ->assertJsonPath('period.vehicles_in', 3)       // T1, T2, T3
            ->assertJsonPath('period.vehicles_out', 2)      // T1, T3
            ->assertJsonPath('period.average_fee', 7500);

        $series = collect($response->json('series'));

        $today = $series->firstWhere('date', '2026-11-29');
        $this->assertSame(10000, $today['revenue']);
        $this->assertSame(1, $today['transactions']);
        $this->assertSame(2, $today['entries']);
        $this->assertSame(1, $today['exits']);

        $yesterday = $series->firstWhere('date', '2026-11-28');
        $this->assertSame(5000, $yesterday['revenue']);
        $this->assertSame(1, $yesterday['entries']);
        $this->assertSame(1, $yesterday['exits']);

        $this->assertSame(0, $series->firstWhere('date', '2026-11-27')['revenue']);
    }

    public function test_thirty_day_range_includes_earlier_days_but_not_older_ones(): void
    {
        [$admin] = $this->scenario();

        $response = $this->actingAs($admin)->getJson(self::URL . '?days=30')
            ->assertOk()
            ->assertJsonPath('range.days', 30)
            ->assertJsonPath('range.start', '2026-10-31')
            ->assertJsonCount(30, 'series')
            ->assertJsonPath('period.revenue', 35000)       // T5 (30/10) di luar rentang
            ->assertJsonPath('period.paid_transactions', 3)
            ->assertJsonPath('period.vehicles_in', 4)       // T1, T2, T3, T4
            ->assertJsonPath('period.vehicles_out', 3);     // T1, T3, T4

        $dates = collect($response->json('series'))->pluck('date');

        $this->assertTrue($dates->contains('2026-11-05'));
        $this->assertFalse($dates->contains('2026-10-30'));
    }

    public function test_range_boundaries_are_inclusive_at_the_start_of_day(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create();

        // 22/11 23:59:59 berada di luar rentang 7 hari, 23/11 00:00:00 tepat di dalam.
        $this->completed($andi, '2026-11-22 23:00:00', '2026-11-22 23:59:59', 1000);
        $this->completed($andi, '2026-11-23 00:00:00', '2026-11-23 00:00:00', 2000);

        $response = $this->actingAs($admin)->getJson(self::URL)->assertOk();

        $this->assertSame('2026-11-23', $response->json('series.0.date'));
        $this->assertSame(2000, $response->json('series.0.revenue'));
        $this->assertSame(2000, $response->json('period.revenue'));
    }

    public function test_range_parameter_is_validated(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->getJson(self::URL . '?days=14')
            ->assertOk()
            ->assertJsonCount(14, 'series');

        $this->actingAs($admin)->getJson(self::URL . '?days=5')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['days']);

        $this->actingAs($admin)->getJson(self::URL . '?days=abc')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['days']);
    }

    public function test_active_employee_table_shows_only_active_employees_with_their_own_numbers(): void
    {
        [$admin, $andi, $sari] = $this->scenario();

        $employees = collect(
            $this->actingAs($admin)->getJson(self::URL)->assertOk()->json('active_employees')
        );

        $this->assertCount(2, $employees);
        $this->assertSame($sari->id, $employees->first()['id']); // login terakhir paling baru

        $a = $employees->firstWhere('id', $andi->id);
        $this->assertSame(1, $a['parked_now']);
        $this->assertSame(2, $a['today_transactions']);
        $this->assertSame(10000, $a['today_revenue']);

        $s = $employees->firstWhere('id', $sari->id);
        $this->assertSame(0, $s['parked_now']);
        $this->assertSame(0, $s['today_transactions']); // T6 dibatalkan, T3 kemarin
        $this->assertSame(0, $s['today_revenue']);
    }

    public function test_recent_transactions_are_latest_first_limited_and_hide_the_qr_token(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create(['name' => 'Andi']);

        for ($hour = 0; $hour < 10; $hour++) {
            $this->ticket($andi, sprintf('2026-11-29 %02d:00:00', $hour));
        }

        $response = $this->actingAs($admin)->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(8, 'recent_transactions')
            ->assertJsonPath('recent_transactions.0.ticket_number', 'TST00010')
            ->assertJsonPath('recent_transactions.0.employee_name', 'Andi')
            ->assertJsonPath('recent_transactions.0.vehicle_type_label', 'Motor')
            ->assertJsonPath('recent_transactions.7.ticket_number', 'TST00003');

        $this->assertStringNotContainsString('qr_token', $response->getContent());
    }

    public function test_recent_registrations_only_list_employees_newest_first_and_limited(): void
    {
        $admin = User::factory()->superAdmin()->create();

        foreach (range(1, 6) as $i) {
            User::factory()->pending()->create([
                'name' => "Karyawan {$i}",
                'created_at' => now()->subDays($i),
            ]);
        }

        $response = $this->actingAs($admin)->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(5, 'recent_registrations')
            ->assertJsonPath('recent_registrations.0.name', 'Karyawan 1')
            ->assertJsonPath('recent_registrations.0.status', 'pending');

        $emails = collect($response->json('recent_registrations'))->pluck('email');

        $this->assertFalse($emails->contains($admin->email));
    }

    public function test_recent_activities_are_latest_first_limited_and_name_the_user(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create(['name' => 'Andi']);

        foreach (range(1, 12) as $i) {
            ActivityLog::record('test.action', "Aktivitas {$i}", null, [], $andi);
        }

        $this->actingAs($admin)->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(10, 'recent_activities')
            ->assertJsonPath('recent_activities.0.description', 'Aktivitas 12')
            ->assertJsonPath('recent_activities.0.user_name', 'Andi')
            ->assertJsonPath('recent_activities.9.description', 'Aktivitas 3');
    }

    public function test_response_does_not_leak_sensitive_fields(): void
    {
        [$admin] = $this->scenario();

        $content = $this->actingAs($admin)->getJson(self::URL)->assertOk()->getContent();

        foreach (['password', 'remember_token', 'qr_token'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }
}
