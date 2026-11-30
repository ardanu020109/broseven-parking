<?php

namespace Tests\Feature;

use App\Models\ParkingLocation;
use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\ParkingService;
use App\Services\TicketService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PaymentApiTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = '/api/employee/payments';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->employee = User::factory()->employee()->create(['name' => 'Andi']);

        ParkingLocation::create(['name' => 'Lokasi Uji', 'address' => 'Jl. Uji No. 1']);
        TicketSequence::create(['name' => 'ticket', 'prefix' => 'PARK', 'digits' => 5, 'next_number' => 1]);
        TicketSequence::create(['name' => 'payment', 'prefix' => 'TRX', 'digits' => 6, 'next_number' => 1]);

        $this->rate('motor', 5000);
    }

    private function rate(string $type, int $perHour, array $override = []): void
    {
        ParkingRate::create(array_merge([
            'vehicle_type' => $type,
            'rate_per_hour' => $perHour,
            'minimum_fee' => $perHour,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ], $override));
    }

    private function parked(string $plate = 'DD 1111 AA', string $type = 'motor', ?User $owner = null): ParkingTransaction
    {
        return app(ParkingService::class)->checkIn($owner ?? $this->employee, $plate, $type);
    }

    private function pay(User $user, ParkingTransaction $ticket, array $override = []): TestResponse
    {
        return $this->actingAs($user)->postJson(self::STORE, array_merge([
            'ticket_id' => $ticket->id,
            'method' => 'cash',
            'expected_amount' => 5000,
            'amount_received' => 5000,
        ], $override));
    }

    private function untouched(ParkingTransaction $ticket): void
    {
        $this->assertSame('active', $ticket->fresh()->ticket_status);
        $this->assertSame(0, ParkingPayment::query()->count());
        $this->assertSame(1, (int) TicketSequence::query()->where('name', 'payment')->value('next_number'));
    }

    public function test_guests_and_super_admins_cannot_use_the_endpoints(): void
    {
        $ticket = $this->parked();
        $admin = User::factory()->superAdmin()->create();

        $this->postJson(self::STORE, [])->assertUnauthorized();
        $this->getJson(self::STORE . '/1')->assertUnauthorized();

        $this->pay($admin, $ticket)->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->actingAs($admin)->getJson(self::STORE . '/1')->assertForbidden();

        $this->untouched($ticket);
    }

    public function test_a_deactivated_employee_with_a_live_session_cannot_pay(): void
    {
        $ticket = $this->parked();
        $this->employee->forceFill(['status' => User::STATUS_INACTIVE])->save();

        $this->pay($this->employee, $ticket)->assertForbidden()->assertJsonPath('code', 'account_inactive');

        $this->assertSame('active', $ticket->fresh()->ticket_status);
    }

    public function test_a_cash_payment_returns_the_full_detail(): void
    {
        $ticket = $this->parked();
        $this->travel(150)->minutes();

        $response = $this->pay($this->employee, $ticket, ['expected_amount' => 15000, 'amount_received' => 20000])
            ->assertCreated()
            ->assertJsonPath('payment.payment_number', 'TRX000001')
            ->assertJsonPath('payment.status', 'paid')
            ->assertJsonPath('payment.method', 'cash')
            ->assertJsonPath('payment.method_label', 'Tunai')
            ->assertJsonPath('payment.amount', 15000)
            ->assertJsonPath('payment.amount_received', 20000)
            ->assertJsonPath('payment.change_amount', 5000)
            ->assertJsonPath('payment.duration_minutes', 150)
            ->assertJsonPath('payment.is_free', false)
            ->assertJsonPath('payment.employee_name', 'Andi')
            ->assertJsonPath('payment.ticket.ticket_number', 'PARK00001')
            ->assertJsonPath('payment.ticket.plate_number', 'DD 1111 AA')
            ->assertJsonPath('payment.ticket.ticket_status', 'completed')
            ->assertJsonPath('payment.ticket.payment_status', 'paid')
            ->assertJsonPath('payment.ticket.location.name', 'Lokasi Uji')
            ->assertJsonPath('payment.fee.total_fee', 15000)
            ->assertJsonPath('payment.fee.billable_units', 3)
            ->assertJsonPath('payment.fee.rate_per_hour', 5000);

        $this->assertStringNotContainsString('qr_token', $response->getContent());

        $this->assertDatabaseHas('parking_transactions', [
            'id' => $ticket->id,
            'ticket_status' => 'completed',
            'payment_status' => 'paid',
            'total_fee' => 15000,
            'duration_minutes' => 150,
        ]);
        $this->assertDatabaseHas('parking_payments', [
            'parking_transaction_id' => $ticket->id,
            'employee_id' => $this->employee->id,
            'amount' => 15000,
        ]);
    }

    public function test_a_qris_payment_is_recorded_as_a_method_only(): void
    {
        $ticket = $this->parked();

        $this->pay($this->employee, $ticket, ['method' => 'qris', 'amount_received' => 99999, 'reference_note' => "  QR 123\n"])
            ->assertCreated()
            ->assertJsonPath('payment.method', 'qris')
            ->assertJsonPath('payment.method_label', 'QRIS')
            ->assertJsonPath('payment.amount_received', null)
            ->assertJsonPath('payment.change_amount', 0)
            ->assertJsonPath('payment.reference_note', 'QR 123');
    }

    public function test_the_other_method_needs_a_note(): void
    {
        $ticket = $this->parked();

        $this->pay($this->employee, $ticket, ['method' => 'other'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reference_note']);

        $this->untouched($ticket);

        $this->pay($this->employee, $ticket, ['method' => 'other', 'reference_note' => 'Voucher parkir'])
            ->assertCreated()
            ->assertJsonPath('payment.method_label', 'Metode Lainnya');
    }

    public function test_invalid_input_is_rejected_and_nothing_changes(): void
    {
        $ticket = $this->parked();

        $cases = [
            'karcis kosong' => [['ticket_id' => null], 'ticket_id'],
            'karcis nol' => [['ticket_id' => 0], 'ticket_id'],
            'karcis bukan angka' => [['ticket_id' => 'abc'], 'ticket_id'],
            'metode kosong' => [['method' => ''], 'method'],
            'metode tidak dikenal' => [['method' => 'bitcoin'], 'method'],
            'total kosong' => [['expected_amount' => null], 'expected_amount'],
            'total negatif' => [['expected_amount' => -1], 'expected_amount'],
            'total bukan angka' => [['expected_amount' => 'abc'], 'expected_amount'],
            'uang negatif' => [['amount_received' => -1], 'amount_received'],
            'uang desimal' => [['amount_received' => 10.5], 'amount_received'],
            'uang terlalu besar' => [['amount_received' => 4294967296], 'amount_received'],
            'catatan terlalu panjang' => [['reference_note' => str_repeat('a', 256)], 'reference_note'],
            'catatan berupa array' => [['reference_note' => ['x']], 'reference_note'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->pay($this->employee, $ticket, $override);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->untouched($ticket);
    }

    public function test_cash_must_cover_the_total(): void
    {
        $ticket = $this->parked();

        $this->pay($this->employee, $ticket, ['amount_received' => 4999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_received']);

        $this->pay($this->employee, $ticket, ['amount_received' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_received']);

        $this->untouched($ticket);
    }

    public function test_a_changed_fee_returns_the_new_quote_with_status_409(): void
    {
        $ticket = $this->parked();
        $this->travel(70)->minutes(); // kasir melihat Rp5.000, kini Rp10.000

        $this->pay($this->employee, $ticket)
            ->assertStatus(409)
            ->assertJsonPath('code', 'fee_changed')
            ->assertJsonPath('fee.total_fee', 10000)
            ->assertJsonPath('fee.duration_minutes', 70);

        $this->untouched($ticket);

        $this->pay($this->employee, $ticket, ['expected_amount' => 10000, 'amount_received' => 10000])->assertCreated();
    }

    public function test_a_ticket_cannot_be_paid_twice(): void
    {
        $ticket = $this->parked();

        $id = $this->pay($this->employee, $ticket)->assertCreated()->json('payment.id');

        $this->pay($this->employee, $ticket)
            ->assertStatus(409)
            ->assertJsonPath('code', 'already_used')
            ->assertJsonPath('payment_id', $id);

        $this->assertSame(1, ParkingPayment::query()->count());
    }

    public function test_another_employees_ticket_cannot_be_paid(): void
    {
        $owner = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();
        $ticket = $this->parked('DD 1111 AA', 'motor', $owner);

        foreach ([$this->employee, $special] as $intruder) {
            $this->pay($intruder, $ticket)->assertNotFound()->assertJsonPath('code', 'ticket_not_found');
        }

        $this->assertSame('active', $ticket->fresh()->ticket_status);
        $this->assertSame(0, ParkingPayment::query()->count());
    }

    public function test_a_stay_within_the_grace_period_exits_for_free(): void
    {
        $this->rate('mobil', 10000, ['grace_period_minutes' => 15]);
        $ticket = $this->parked('DD 2222 BB', 'mobil');
        $this->travel(10)->minutes();

        $this->pay($this->employee, $ticket, ['expected_amount' => 0, 'amount_received' => null])
            ->assertCreated()
            ->assertJsonPath('payment.amount', 0)
            ->assertJsonPath('payment.is_free', true)
            ->assertJsonPath('payment.method', 'cash')
            ->assertJsonPath('payment.fee.is_free', true)
            ->assertJsonPath('payment.ticket.ticket_status', 'completed');

        $second = $this->parked('DD 3333 CC', 'mobil');
        $this->travel(10)->minutes();

        $this->pay($this->employee, $second, ['expected_amount' => 0, 'method' => 'qris'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['method']);
    }

    public function test_the_payment_detail_is_visible_only_to_its_owner(): void
    {
        $ticket = $this->parked();
        $this->travel(150)->minutes();

        $id = $this->pay($this->employee, $ticket, ['expected_amount' => 15000, 'amount_received' => 15000])
            ->assertCreated()->json('payment.id');

        $other = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();
        $admin = User::factory()->superAdmin()->create();

        $response = $this->actingAs($this->employee)->getJson(self::STORE . '/' . $id)
            ->assertOk()
            ->assertJsonPath('payment.id', $id)
            ->assertJsonPath('payment.payment_number', 'TRX000001')
            ->assertJsonPath('payment.amount', 15000)
            ->assertJsonPath('payment.fee.total_fee', 15000)
            ->assertJsonPath('payment.fee.billable_minutes', 180);

        $this->assertStringNotContainsString('qr_token', $response->getContent());

        foreach ([$other, $special] as $intruder) {
            $this->actingAs($intruder)->getJson(self::STORE . '/' . $id)
                ->assertNotFound()
                ->assertJsonPath('code', 'payment_not_found');
        }

        $this->actingAs($admin)->getJson(self::STORE . '/' . $id)->assertForbidden();
        $this->actingAs($this->employee)->getJson(self::STORE . '/999999')->assertNotFound();
        $this->actingAs($this->employee)->getJson(self::STORE . '/abc')->assertNotFound();
    }

    public function test_dashboard_and_sidebar_numbers_reflect_the_payment(): void
    {
        $ticket = $this->parked();
        $this->parked('DD 2222 BB');
        $this->travel(150)->minutes();

        $this->pay($this->employee, $ticket, ['expected_amount' => 15000, 'amount_received' => 15000])->assertCreated();

        $this->actingAs($this->employee)->getJson('/api/employee/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 1)
            ->assertJsonPath('stats.exits_today', 1)
            ->assertJsonPath('stats.transactions_today', 1)
            ->assertJsonPath('stats.revenue_today', 15000);

        $this->actingAs($this->employee)->getJson('/api/employee/summary')
            ->assertOk()
            ->assertExactJson(['active_tickets' => 1]);

        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.revenue_today', 15000)
            ->assertJsonPath('stats.parked_now', 1);
    }

    public function test_after_payment_the_qr_code_cannot_be_used_again(): void
    {
        $ticket = $this->parked();
        $code = app(TicketService::class)->qrPayload($ticket->qr_token);

        $this->pay($this->employee, $ticket)->assertCreated();

        $this->actingAs($this->employee)->postJson('/api/employee/checkout/scan', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('state', 'used')
            ->assertJsonPath('fee', null);

        $this->pay($this->employee, $ticket)->assertStatus(409)->assertJsonPath('code', 'already_used');
    }
}
