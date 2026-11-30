<?php

namespace Tests\Feature;

use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\ParkingService;
use App\Services\PaymentService;
use App\Services\TicketService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const SCAN = '/api/employee/checkout/scan';

    private const BY_ID = '/api/employee/checkout/tickets/';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->employee = User::factory()->employee()->create(['name' => 'Andi']);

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
    }

    private function parked(?User $owner = null, string $plate = 'DD 1111 AA'): ParkingTransaction
    {
        return app(ParkingService::class)->checkIn($owner ?? $this->employee, $plate, 'motor');
    }

    private function payload(ParkingTransaction $ticket): string
    {
        return app(TicketService::class)->qrPayload($ticket->qr_token);
    }

    public function test_guests_and_super_admins_cannot_use_the_endpoints(): void
    {
        $ticket = $this->parked();
        $admin = User::factory()->superAdmin()->create();

        $this->postJson(self::SCAN, ['code' => $this->payload($ticket)])->assertUnauthorized();
        $this->getJson(self::BY_ID . $ticket->id)->assertUnauthorized();

        $this->actingAs($admin)->postJson(self::SCAN, ['code' => $this->payload($ticket)])->assertForbidden();
        $this->actingAs($admin)->getJson(self::BY_ID . $ticket->id)->assertForbidden();
    }

    public function test_scanning_an_active_ticket_returns_the_quote(): void
    {
        $ticket = $this->parked();
        $this->travel(150)->minutes();

        $response = $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => $this->payload($ticket)])
            ->assertOk()
            ->assertJsonPath('state', 'payable')
            ->assertJsonPath('ticket.id', $ticket->id)
            ->assertJsonPath('ticket.ticket_number', 'PARK00001')
            ->assertJsonPath('ticket.plate_number', 'DD 1111 AA')
            ->assertJsonPath('ticket.vehicle_type_label', 'Motor')
            ->assertJsonPath('ticket.ticket_status', 'active')
            ->assertJsonPath('ticket.payment_status', 'unpaid')
            ->assertJsonPath('fee.duration_minutes', 150)
            ->assertJsonPath('fee.billable_units', 3)
            ->assertJsonPath('fee.total_fee', 15000)
            ->assertJsonPath('payment', null);

        $content = $response->getContent();

        $this->assertStringNotContainsString($ticket->qr_token, $content);
        $this->assertStringNotContainsString('BS7:', $content);
        $this->assertStringNotContainsString('qr_token', $content);
    }

    public function test_scanning_changes_nothing(): void
    {
        $ticket = $this->parked();

        $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => $this->payload($ticket)])->assertOk();

        $this->assertSame('active', $ticket->fresh()->ticket_status);
        $this->assertSame('unpaid', $ticket->fresh()->payment_status);
        $this->assertDatabaseCount('parking_payments', 0);
        $this->assertSame(1, (int) TicketSequence::query()->where('name', 'payment')->value('next_number'));
    }

    public function test_the_scanned_code_may_be_the_raw_token_or_have_odd_formatting(): void
    {
        $ticket = $this->parked();
        $payload = $this->payload($ticket);

        foreach ([$ticket->qr_token, "  {$payload}\n", strtolower($payload), 'bs7:' . strtoupper($ticket->qr_token)] as $code) {
            $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => $code])
                ->assertOk()
                ->assertJsonPath('ticket.id', $ticket->id);
        }
    }

    public function test_invalid_codes_are_rejected(): void
    {
        foreach (['abc', 'PARK00001', 'DD 1111 AA', 'BS7:123', 'BS7:' . str_repeat('z', 48), 'BS7:'] as $code) {
            $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => $code])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['code']);
        }

        $this->actingAs($this->employee)->postJson(self::SCAN, [])->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => ''])->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => str_repeat('a', 201)])->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => ['x']])->assertUnprocessable()->assertJsonValidationErrors(['code']);
    }

    public function test_an_unknown_token_is_not_found(): void
    {
        $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => 'BS7:' . str_repeat('a', 48)])
            ->assertNotFound()
            ->assertJsonPath('code', 'ticket_not_found')
            ->assertJsonPath('message', 'Karcis tidak ditemukan atau bukan milik Anda.');
    }

    public function test_other_employees_tickets_look_exactly_like_unknown_ones(): void
    {
        $owner = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();
        $ticket = $this->parked($owner);

        $unknown = $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => 'BS7:' . str_repeat('a', 48)])->json();

        foreach ([$this->employee, $special] as $intruder) {
            $this->actingAs($intruder)->postJson(self::SCAN, ['code' => $this->payload($ticket)])
                ->assertNotFound()
                ->assertExactJson($unknown);

            $this->actingAs($intruder)->getJson(self::BY_ID . $ticket->id)->assertNotFound();
        }

        $this->actingAs($owner)->postJson(self::SCAN, ['code' => $this->payload($ticket)])->assertOk();
    }

    public function test_a_used_ticket_cannot_be_processed_again(): void
    {
        $ticket = $this->parked();
        $this->travel(60)->minutes();

        app(PaymentService::class)->pay($this->employee, $ticket->id, 'cash', 5000, 10000);

        $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => $this->payload($ticket)])
            ->assertOk()
            ->assertJsonPath('state', 'used')
            ->assertJsonPath('fee', null)
            ->assertJsonPath('ticket.ticket_status', 'completed')
            ->assertJsonPath('ticket.payment_status', 'paid')
            ->assertJsonPath('payment.payment_number', 'TRX000001')
            ->assertJsonPath('payment.method_label', 'Tunai')
            ->assertJsonPath('payment.amount', 5000);
    }

    public function test_a_cancelled_ticket_is_reported_as_cancelled(): void
    {
        $ticket = $this->parked();
        $ticket->update(['ticket_status' => 'cancelled', 'payment_status' => 'cancelled']);

        $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => $this->payload($ticket)])
            ->assertOk()
            ->assertJsonPath('state', 'cancelled')
            ->assertJsonPath('fee', null);
    }

    public function test_an_inconsistent_ticket_is_reported_as_invalid(): void
    {
        $ticket = $this->parked();
        $ticket->update(['payment_status' => 'paid']);

        $this->actingAs($this->employee)->postJson(self::SCAN, ['code' => $this->payload($ticket)])
            ->assertOk()
            ->assertJsonPath('state', 'invalid')
            ->assertJsonPath('fee', null);
    }

    public function test_a_ticket_can_also_be_checked_by_id(): void
    {
        $ticket = $this->parked();
        $this->travel(150)->minutes();

        $this->actingAs($this->employee)->getJson(self::BY_ID . $ticket->id)
            ->assertOk()
            ->assertJsonPath('state', 'payable')
            ->assertJsonPath('ticket.ticket_number', 'PARK00001')
            ->assertJsonPath('fee.total_fee', 15000);

        $this->actingAs($this->employee)->getJson(self::BY_ID . '999999')->assertNotFound();
        $this->actingAs($this->employee)->getJson(self::BY_ID . 'abc')->assertNotFound();
    }
}
