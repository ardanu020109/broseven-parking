<?php

namespace Tests\Feature;

use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeDashboardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/employee/dashboard';

    private int $plateSequence = 0;

    private int $paymentSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
    }

    private function ticket(User $employee, string $number, string $entryAt, array $overrides = []): ParkingTransaction
    {
        return ParkingTransaction::create(array_merge([
            'ticket_number' => $number,
            'qr_token' => hash('sha256', $number),
            'employee_id' => $employee->id,
            'plate_number' => sprintf('DD %04d AB', ++$this->plateSequence),
            'vehicle_type' => 'motor',
            'entry_at' => $entryAt,
            'ticket_status' => ParkingTransaction::STATUS_ACTIVE,
            'payment_status' => ParkingTransaction::PAYMENT_UNPAID,
            'rate_per_hour' => 5000,
        ], $overrides));
    }

    private function completed(
        User $employee,
        string $number,
        string $entryAt,
        string $exitAt,
        int $amount
    ): ParkingTransaction {
        $ticket = $this->ticket($employee, $number, $entryAt, [
            'ticket_status' => ParkingTransaction::STATUS_COMPLETED,
            'payment_status' => ParkingTransaction::PAYMENT_PAID,
            'exit_at' => $exitAt,
            'total_fee' => $amount,
            'duration_minutes' => 60,
        ]);

        ParkingPayment::create([
            'payment_number' => sprintf('TRX%06d', ++$this->paymentSequence),
            'parking_transaction_id' => $ticket->id,
            'employee_id' => $employee->id,
            'method' => ParkingPayment::METHOD_CASH,
            'amount' => $amount,
            'duration_minutes' => 60,
            'paid_at' => $exitAt,
        ]);

        return $ticket;
    }

    /** @return array{0: User, 1: User} [andi, sari] */
    private function scenario(): array
    {
        $andi = User::factory()->employee()->create(['name' => 'Andi']);
        $sari = User::factory()->employee()->create(['name' => 'Sari']);

        $this->completed($andi, 'AND-1', '2026-11-29 08:00:00', '2026-11-29 10:00:00', 10000);
        $this->ticket($andi, 'AND-2', '2026-11-29 09:00:00');
        $this->ticket($andi, 'AND-3', '2026-11-28 20:00:00');
        $this->completed($andi, 'AND-4', '2026-11-28 09:00:00', '2026-11-29 07:30:00', 5000);
        $this->ticket($andi, 'AND-5', '2026-11-29 11:00:00', [
            'ticket_status' => ParkingTransaction::STATUS_CANCELLED,
            'payment_status' => ParkingTransaction::PAYMENT_CANCELLED,
        ]);
        $this->completed($andi, 'AND-6', '2026-11-28 08:00:00', '2026-11-28 10:00:00', 7000);

        $this->completed($sari, 'SAR-1', '2026-11-29 11:00:00', '2026-11-29 11:30:00', 50000);
        $this->ticket($sari, 'SAR-2', '2026-11-29 10:00:00');

        return [$andi, $sari];
    }

    public function test_guest_and_super_admin_cannot_access_the_employee_dashboard(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->getJson(self::URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_new_employee_sees_zeros_and_empty_lists(): void
    {
        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 0)
            ->assertJsonPath('stats.active_tickets', 0)
            ->assertJsonPath('stats.unpaid_transactions', 0)
            ->assertJsonPath('stats.entries_today', 0)
            ->assertJsonPath('stats.exits_today', 0)
            ->assertJsonPath('stats.transactions_today', 0)
            ->assertJsonPath('stats.revenue_today', 0)
            ->assertJsonPath('stats.oldest_parked_minutes', null)
            ->assertJsonPath('parked_vehicles', [])
            ->assertJsonPath('recent_transactions', []);
    }

    public function test_stat_numbers_are_accurate_for_the_logged_in_employee(): void
    {
        [$andi] = $this->scenario();

        $this->actingAs($andi)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 2)             // AND-2, AND-3
            ->assertJsonPath('stats.active_tickets', 2)
            ->assertJsonPath('stats.unpaid_transactions', 2)    // AND-5 dibatalkan tidak dihitung
            ->assertJsonPath('stats.entries_today', 2)          // AND-1, AND-2 (AND-5 batal, lainnya kemarin)
            ->assertJsonPath('stats.exits_today', 2)            // AND-1, AND-4
            ->assertJsonPath('stats.transactions_today', 2)     // pembayaran AND-1 dan AND-4
            ->assertJsonPath('stats.revenue_today', 15000)      // AND-6 kemarin tidak dihitung
            ->assertJsonPath('stats.oldest_parked_minutes', 960);
    }

    public function test_each_employee_only_gets_their_own_numbers(): void
    {
        [$andi, $sari] = $this->scenario();

        $this->actingAs($sari)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 1)
            ->assertJsonPath('stats.entries_today', 2)
            ->assertJsonPath('stats.exits_today', 1)
            ->assertJsonPath('stats.transactions_today', 1)
            ->assertJsonPath('stats.revenue_today', 50000)
            ->assertJsonPath('stats.oldest_parked_minutes', 120);

        $this->actingAs($andi)->getJson(self::URL)
            ->assertJsonPath('stats.revenue_today', 15000);
    }

    public function test_no_data_from_other_employees_leaks_into_the_response(): void
    {
        [$andi] = $this->scenario();

        $response = $this->actingAs($andi)->getJson(self::URL)->assertOk();
        $content = $response->getContent();

        $this->assertStringNotContainsString('SAR-', $content);
        $this->assertStringNotContainsString('Sari', $content);
        $this->assertStringNotContainsString('50000', $content);

        $tickets = collect($response->json('parked_vehicles'))
            ->merge($response->json('recent_transactions'))
            ->pluck('ticket_number');

        $this->assertTrue($tickets->every(fn ($number) => str_starts_with($number, 'AND-')));
    }

    public function test_employee_with_special_access_still_only_sees_their_own_numbers(): void
    {
        [, $sari] = $this->scenario();

        $special = User::factory()->employee()->withAllTransactionAccess()->create();
        $this->ticket($special, 'SPC-1', '2026-11-29 09:30:00');

        $response = $this->actingAs($special)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 1)
            ->assertJsonPath('stats.entries_today', 1)
            ->assertJsonPath('stats.revenue_today', 0);

        $this->assertStringNotContainsString('SAR-', $response->getContent());
        $this->assertStringNotContainsString('AND-', $response->getContent());
    }

    public function test_parked_vehicles_are_listed_oldest_first_with_duration(): void
    {
        [$andi] = $this->scenario();

        $this->actingAs($andi)->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(2, 'parked_vehicles')
            ->assertJsonPath('parked_vehicles.0.ticket_number', 'AND-3')
            ->assertJsonPath('parked_vehicles.0.duration_minutes', 960)
            ->assertJsonPath('parked_vehicles.1.ticket_number', 'AND-2')
            ->assertJsonPath('parked_vehicles.1.duration_minutes', 180)
            ->assertJsonPath('parked_vehicles.1.vehicle_type_label', 'Motor')
            ->assertJsonPath('parked_vehicles.1.ticket_status', 'active');
    }

    public function test_parked_vehicle_list_is_limited_but_the_count_is_complete(): void
    {
        $employee = User::factory()->employee()->create();

        foreach (range(0, 9) as $hour) {
            $this->ticket($employee, "LIM-{$hour}", sprintf('2026-11-29 %02d:00:00', $hour));
        }

        $this->actingAs($employee)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 10)
            ->assertJsonPath('stats.active_tickets', 10)
            ->assertJsonCount(8, 'parked_vehicles')
            ->assertJsonPath('parked_vehicles.0.ticket_number', 'LIM-0')
            ->assertJsonPath('parked_vehicles.0.duration_minutes', 720)
            ->assertJsonCount(8, 'recent_transactions')
            ->assertJsonPath('recent_transactions.0.ticket_number', 'LIM-9');
    }

    public function test_recent_transactions_are_latest_first_and_hide_the_qr_token(): void
    {
        [$andi] = $this->scenario();

        $response = $this->actingAs($andi)->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(6, 'recent_transactions');

        $this->assertSame(
            ['AND-5', 'AND-2', 'AND-1', 'AND-3', 'AND-4', 'AND-6'],
            collect($response->json('recent_transactions'))->pluck('ticket_number')->all()
        );

        $first = $response->json('recent_transactions.0');
        $this->assertSame('cancelled', $first['ticket_status']);
        $this->assertSame('cancelled', $first['payment_status']);

        $paid = $response->json('recent_transactions.2'); // AND-1
        $this->assertSame(10000, $paid['total_fee']);
        $this->assertSame('paid', $paid['payment_status']);

        $this->assertStringNotContainsString('qr_token', $response->getContent());
        $this->assertStringNotContainsString('password', $response->getContent());
    }

    public function test_day_boundaries_use_the_start_of_the_current_day(): void
    {
        $employee = User::factory()->employee()->create();

        // Keluar 28/11 23:59:59 tidak dihitung hari ini, keluar 29/11 00:00:00 dihitung.
        $this->completed($employee, 'BND-1', '2026-11-28 22:00:00', '2026-11-28 23:59:59', 1000);
        $this->completed($employee, 'BND-2', '2026-11-28 23:00:00', '2026-11-29 00:00:00', 2000);
        $this->ticket($employee, 'BND-3', '2026-11-29 00:00:00', [
            'ticket_status' => ParkingTransaction::STATUS_COMPLETED,
            'payment_status' => ParkingTransaction::PAYMENT_PAID,
            'exit_at' => '2026-11-29 00:30:00',
        ]);

        $this->actingAs($employee)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('stats.entries_today', 1)      // hanya BND-3 (masuk tepat 00:00:00)
            ->assertJsonPath('stats.exits_today', 2)        // BND-2 dan BND-3
            ->assertJsonPath('stats.transactions_today', 1) // hanya pembayaran BND-2
            ->assertJsonPath('stats.revenue_today', 2000);
    }

    public function test_unpaid_count_is_computed_independently_from_parked_vehicles(): void
    {
        $employee = User::factory()->employee()->create();

        $this->ticket($employee, 'ODD-1', '2026-11-29 09:00:00');

        // Data janggal: karcis selesai tetapi belum lunas.
        $this->ticket($employee, 'ODD-2', '2026-11-29 08:00:00', [
            'ticket_status' => ParkingTransaction::STATUS_COMPLETED,
            'payment_status' => ParkingTransaction::PAYMENT_UNPAID,
            'exit_at' => '2026-11-29 09:00:00',
        ]);

        $this->actingAs($employee)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 1)
            ->assertJsonPath('stats.active_tickets', 1)
            ->assertJsonPath('stats.unpaid_transactions', 2);
    }

    public function test_response_has_the_expected_structure(): void
    {
        [$andi] = $this->scenario();

        $this->actingAs($andi)->getJson(self::URL)
            ->assertOk()
            ->assertJsonStructure([
                'generated_at',
                'stats' => [
                    'parked_now',
                    'active_tickets',
                    'unpaid_transactions',
                    'entries_today',
                    'exits_today',
                    'transactions_today',
                    'revenue_today',
                    'oldest_parked_minutes',
                ],
                'parked_vehicles' => [
                    '*' => ['id', 'ticket_number', 'plate_number', 'vehicle_type_label', 'entry_at', 'duration_minutes', 'ticket_status'],
                ],
                'recent_transactions' => [
                    '*' => [
                        'id', 'ticket_number', 'plate_number', 'vehicle_type_label',
                        'entry_at', 'exit_at', 'total_fee', 'ticket_status', 'payment_status',
                    ],
                ],
            ]);
    }

    public function test_deactivated_employee_with_a_live_session_is_blocked(): void
    {
        $inactive = User::factory()->employee()->inactive()->create();

        $this->actingAs($inactive)->getJson(self::URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'account_inactive');
    }
}
