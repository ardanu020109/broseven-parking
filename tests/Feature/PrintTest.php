<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingLocation;
use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingSetting;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\ParkingService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PrintTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = '/api/employee/print-settings';

    private const STORE = '/api/employee/prints';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->employee = User::factory()->employee()->create(['name' => 'Andi']);

        ParkingLocation::create(['name' => 'Lokasi Uji']);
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

    private function parked(string $plate = 'DD 1111 AA', ?User $owner = null): ParkingTransaction
    {
        return app(ParkingService::class)->checkIn($owner ?? $this->employee, $plate, 'motor');
    }

    private function paid(ParkingTransaction $ticket, ?User $owner = null): ParkingPayment
    {
        return app(PaymentService::class)->pay($owner ?? $this->employee, $ticket->id, 'cash', 5000, 5000);
    }

    private function print(User $user, string $type, int $id, string $paper = '58'): TestResponse
    {
        return $this->actingAs($user)->postJson(self::STORE, ['type' => $type, 'id' => $id, 'paper' => $paper]);
    }

    private function logs(string $action): int
    {
        return ActivityLog::query()->where('action', $action)->count();
    }

    public function test_guests_and_super_admins_cannot_use_the_endpoints(): void
    {
        $ticket = $this->parked();
        $admin = User::factory()->superAdmin()->create();

        $this->getJson(self::SETTINGS)->assertUnauthorized();
        $this->postJson(self::STORE, ['type' => 'ticket', 'id' => $ticket->id, 'paper' => '58'])->assertUnauthorized();

        $this->actingAs($admin)->getJson(self::SETTINGS)->assertForbidden();
        $this->print($admin, 'ticket', $ticket->id)->assertForbidden();

        $this->assertSame(0, $this->logs('ticket.printed'));
    }

    public function test_the_default_paper_width_comes_from_the_settings_with_a_safe_fallback(): void
    {
        $this->actingAs($this->employee)->getJson(self::SETTINGS)
            ->assertOk()
            ->assertJsonPath('paper_width', '58')
            ->assertJsonPath('paper_options', ['58', '80']);

        ParkingSetting::setValue('receipt_paper_width', '80');

        $this->actingAs($this->employee)->getJson(self::SETTINGS)->assertOk()->assertJsonPath('paper_width', '80');

        ParkingSetting::setValue('receipt_paper_width', 'abc');

        $this->actingAs($this->employee)->getJson(self::SETTINGS)->assertOk()->assertJsonPath('paper_width', '58');
    }

    public function test_printing_a_ticket_is_logged_and_the_copy_number_counts_up(): void
    {
        $ticket = $this->parked();

        $this->print($this->employee, 'ticket', $ticket->id, '58')->assertCreated()->assertJsonPath('copy', 1);
        $this->print($this->employee, 'ticket', $ticket->id, '80')->assertCreated()->assertJsonPath('copy', 2);

        $this->assertSame(2, $this->logs('ticket.printed'));
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'ticket.printed',
            'user_id' => $this->employee->id,
            'subject_type' => 'parking_transaction',
            'subject_id' => $ticket->id,
        ]);

        $last = ActivityLog::query()->where('action', 'ticket.printed')->latest('id')->firstOrFail();

        $this->assertSame(2, $last->properties['copy']);
        $this->assertSame('80', $last->properties['paper']);
        $this->assertTrue($last->properties['reprint']);
        $this->assertStringContainsString('cetak ulang', $last->description);

        $this->actingAs($this->employee)->getJson("/api/employee/tickets/{$ticket->id}")
            ->assertOk()
            ->assertJsonPath('ticket.print_count', 2);
    }

    public function test_printing_a_receipt_is_logged_separately_from_tickets(): void
    {
        $ticket = $this->parked();
        $payment = $this->paid($ticket);

        $this->print($this->employee, 'receipt', $payment->id)->assertCreated()->assertJsonPath('copy', 1);
        $this->print($this->employee, 'receipt', $payment->id)->assertCreated()->assertJsonPath('copy', 2);
        $this->print($this->employee, 'ticket', $ticket->id)->assertCreated()->assertJsonPath('copy', 1);

        $this->assertSame(2, $this->logs('receipt.printed'));
        $this->assertSame(1, $this->logs('ticket.printed'));
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'receipt.printed',
            'subject_type' => 'parking_payment',
            'subject_id' => $payment->id,
        ]);

        $this->actingAs($this->employee)->getJson("/api/employee/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('payment.print_count', 2);
    }

    public function test_print_counts_are_kept_per_item(): void
    {
        $a = $this->parked('DD 1111 AA');
        $b = $this->parked('DD 2222 BB');

        $this->print($this->employee, 'ticket', $a->id)->assertJsonPath('copy', 1);
        $this->print($this->employee, 'ticket', $a->id)->assertJsonPath('copy', 2);
        $this->print($this->employee, 'ticket', $b->id)->assertJsonPath('copy', 1);
    }

    public function test_new_tickets_and_payments_start_with_no_prints(): void
    {
        $ticketId = $this->actingAs($this->employee)
            ->postJson('/api/employee/entries', ['plate_number' => 'DD 4444 DD', 'vehicle_type' => 'motor'])
            ->assertCreated()
            ->assertJsonPath('ticket.print_count', 0)
            ->json('ticket.id');

        $this->actingAs($this->employee)
            ->postJson('/api/employee/payments', [
                'ticket_id' => $ticketId,
                'method' => 'cash',
                'expected_amount' => 5000,
                'amount_received' => 5000,
            ])
            ->assertCreated()
            ->assertJsonPath('payment.print_count', 0);
    }

    public function test_other_employees_items_cannot_be_printed_even_with_special_access(): void
    {
        $owner = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();
        $ticket = $this->parked('DD 1111 AA', $owner);
        $payment = $this->paid($ticket, $owner);

        foreach ([$this->employee, $special] as $intruder) {
            $this->print($intruder, 'ticket', $ticket->id)->assertNotFound();
            $this->print($intruder, 'receipt', $payment->id)->assertNotFound();
        }

        $this->print($this->employee, 'ticket', 999999)->assertNotFound();
        $this->print($this->employee, 'receipt', 999999)->assertNotFound();

        $this->assertSame(0, $this->logs('ticket.printed'));
        $this->assertSame(0, $this->logs('receipt.printed'));

        $this->print($owner, 'ticket', $ticket->id)->assertCreated();
    }

    public function test_invalid_input_is_rejected_and_nothing_is_logged(): void
    {
        $ticket = $this->parked();
        $valid = ['type' => 'ticket', 'id' => $ticket->id, 'paper' => '58'];

        $cases = [
            'jenis tidak dikenal' => [['type' => 'invoice'], 'type'],
            'jenis kosong' => [['type' => null], 'type'],
            'id nol' => [['id' => 0], 'id'],
            'id bukan angka' => [['id' => 'abc'], 'id'],
            'lebar tidak diizinkan' => [['paper' => '100'], 'paper'],
            'lebar kosong' => [['paper' => null], 'paper'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->actingAs($this->employee)->postJson(self::STORE, array_merge($valid, $override));

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->assertSame(0, $this->logs('ticket.printed'));
    }

    public function test_printing_changes_nothing_about_the_ticket_or_payment(): void
    {
        $ticket = $this->parked();

        $this->print($this->employee, 'ticket', $ticket->id)->assertCreated();

        $this->assertSame('active', $ticket->fresh()->ticket_status);
        $this->assertSame('unpaid', $ticket->fresh()->payment_status);
        $this->assertSame(0, ParkingPayment::query()->count());
    }

    public function test_a_completed_ticket_can_be_reprinted_by_its_owner(): void
    {
        $ticket = $this->parked();
        $this->paid($ticket);

        $this->print($this->employee, 'ticket', $ticket->id)->assertCreated()->assertJsonPath('copy', 1);
    }
}
