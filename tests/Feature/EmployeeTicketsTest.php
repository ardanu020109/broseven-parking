<?php

namespace Tests\Feature;

use App\Models\ParkingLocation;
use App\Models\ParkingSetting;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Services\TicketService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeTicketsTest extends TestCase
{
    use RefreshDatabase;

    private const LIST_URL = '/api/employee/tickets';

    private const DEFAULT_FOOTER = 'Simpan karcis ini. Karcis hilang dapat dikenakan denda sesuai ketentuan.';

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
    }

    private function ticket(User $employee, string $number, string $plate, array $overrides = []): ParkingTransaction
    {
        $this->counter++;

        return ParkingTransaction::create(array_merge([
            'ticket_number' => $number,
            'qr_token' => app(TicketService::class)->generateQrToken(),
            'employee_id' => $employee->id,
            'plate_number' => $plate,
            'vehicle_type' => 'motor',
            'entry_at' => now()->subMinutes(30 + $this->counter),
            'ticket_status' => ParkingTransaction::STATUS_ACTIVE,
            'payment_status' => ParkingTransaction::PAYMENT_UNPAID,
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
        ], $overrides));
    }

    /* ---------- Akses ---------- */

    public function test_guest_and_super_admin_cannot_read_tickets(): void
    {
        $owner = User::factory()->employee()->create();
        $ticket = $this->ticket($owner, 'PARK00001', 'DD 1111 AA');

        $this->getJson(self::LIST_URL)->assertUnauthorized();
        $this->getJson(self::LIST_URL . '/' . $ticket->id)->assertUnauthorized();

        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->getJson(self::LIST_URL)->assertForbidden();
        $this->actingAs($admin)->getJson(self::LIST_URL . '/' . $ticket->id)->assertForbidden();
    }

    /* ---------- Daftar ---------- */

    public function test_list_only_contains_the_employees_own_active_tickets_oldest_first(): void
    {
        $me = User::factory()->employee()->create(['name' => 'Andi']);
        $other = User::factory()->employee()->create(['name' => 'Sari']);

        $this->ticket($me, 'PARK00001', 'DD 1001 AA', ['entry_at' => now()->subHours(1)]);
        $this->ticket($me, 'PARK00002', 'DD 1002 AA', ['entry_at' => now()->subHours(3)]);
        $this->ticket($me, 'PARK00003', 'DD 1003 AA', [
            'ticket_status' => ParkingTransaction::STATUS_COMPLETED,
            'payment_status' => ParkingTransaction::PAYMENT_PAID,
            'exit_at' => now()->subMinutes(10),
        ]);
        $this->ticket($me, 'PARK00004', 'DD 1004 AA', [
            'ticket_status' => ParkingTransaction::STATUS_CANCELLED,
            'payment_status' => ParkingTransaction::PAYMENT_CANCELLED,
        ]);
        $this->ticket($other, 'PARK00005', 'DD 1005 AA');

        $response = $this->actingAs($me)->getJson(self::LIST_URL)
            ->assertOk()
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.ticket_number', 'PARK00002')
            ->assertJsonPath('items.0.duration_minutes', 180)
            ->assertJsonPath('items.1.ticket_number', 'PARK00001')
            ->assertJsonPath('items.1.duration_minutes', 60)
            ->assertJsonPath('items.1.vehicle_type_label', 'Motor')
            ->assertJsonPath('items.1.rate_per_hour', 5000)
            ->assertJsonPath('items.1.ticket_status', 'active')
            ->assertJsonPath('meta.total', 2);

        $content = $response->getContent();

        $this->assertStringNotContainsString('PARK00005', $content);
        $this->assertStringNotContainsString('Sari', $content);
    }

    public function test_list_never_exposes_qr_tokens_or_payloads(): void
    {
        $me = User::factory()->employee()->create();
        $ticket = $this->ticket($me, 'PARK00001', 'DD 1001 AA');

        $content = $this->actingAs($me)->getJson(self::LIST_URL)->assertOk()->getContent();

        $this->assertStringNotContainsString('qr_', $content);
        $this->assertStringNotContainsString($ticket->qr_token, $content);
        $this->assertStringNotContainsString('BS7:', $content);
    }

    public function test_list_can_be_searched_by_ticket_number_or_plate(): void
    {
        $me = User::factory()->employee()->create();

        $this->ticket($me, 'PARK00001', 'DD 1111 AA');
        $this->ticket($me, 'PARK00002', 'DP 2222 BB');
        $this->ticket($me, 'TKT00003', 'DW 3333 CC');

        $numbers = fn (string $term) => collect(
            $this->actingAs($me)->getJson(self::LIST_URL . '?search=' . urlencode($term))->assertOk()->json('items')
        )->pluck('ticket_number')->sort()->values()->all();

        $this->assertSame(['PARK00001', 'PARK00002'], $numbers('PARK'));
        $this->assertSame(['PARK00002'], $numbers('2222'));
        $this->assertSame(['PARK00002'], $numbers('dp 2222'));
        $this->assertSame(['PARK00002'], $numbers('DP2222BB'));
        $this->assertSame(['TKT00003'], $numbers('tkt'));
        $this->assertSame([], $numbers('tidak-ada'));
    }

    public function test_list_is_paginated(): void
    {
        $me = User::factory()->employee()->create();

        foreach (range(1, 23) as $i) {
            $this->ticket($me, sprintf('PARK%05d', $i), sprintf('DD %04d AA', $i));
        }

        $this->actingAs($me)->getJson(self::LIST_URL)
            ->assertOk()
            ->assertJsonCount(10, 'items')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 23)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 10);

        $this->actingAs($me)->getJson(self::LIST_URL . '?page=3')
            ->assertOk()
            ->assertJsonCount(3, 'items')
            ->assertJsonPath('meta.from', 21)
            ->assertJsonPath('meta.to', 23);

        $this->actingAs($me)->getJson(self::LIST_URL . '?page=4')
            ->assertOk()
            ->assertJsonCount(0, 'items')
            ->assertJsonPath('meta.current_page', 4)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.from', null);
    }

    public function test_list_parameters_are_validated(): void
    {
        $me = User::factory()->employee()->create();

        $this->actingAs($me)->getJson(self::LIST_URL . '?search=' . str_repeat('a', 51))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['search']);

        $this->actingAs($me)->getJson(self::LIST_URL . '?page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['page']);

        $this->actingAs($me)->getJson(self::LIST_URL . '?page=abc')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['page']);
    }

    /* ---------- Detail ---------- */

    public function test_owner_can_read_the_ticket_detail_with_qr_payload(): void
    {
        $location = ParkingLocation::create(['name' => 'Lokasi Uji', 'address' => 'Jl. Uji No. 1']);
        $me = User::factory()->employee()->create(['name' => 'Andi']);

        $ticket = $this->ticket($me, 'PARK00001', 'dd 1111  aa', [
            'location_id' => $location->id,
            'vehicle_type' => 'mobil',
            'vehicle_note' => 'Mobil putih',
            'rate_per_hour' => 7000,
            'minimum_fee' => 7000,
        ]);

        ParkingSetting::setValue('receipt_footer_note', 'Catatan uji.', $me->id);

        $this->actingAs($me)->getJson(self::LIST_URL . '/' . $ticket->id)
            ->assertOk()
            ->assertJsonPath('ticket.id', $ticket->id)
            ->assertJsonPath('ticket.ticket_number', 'PARK00001')
            ->assertJsonPath('ticket.qr_payload', 'BS7:' . $ticket->qr_token)
            ->assertJsonPath('ticket.plate_number', 'DD 1111 AA')
            ->assertJsonPath('ticket.vehicle_type_label', 'Mobil')
            ->assertJsonPath('ticket.vehicle_note', 'Mobil putih')
            ->assertJsonPath('ticket.ticket_status', 'active')
            ->assertJsonPath('ticket.payment_status', 'unpaid')
            ->assertJsonPath('ticket.employee_name', 'Andi')
            ->assertJsonPath('ticket.location.name', 'Lokasi Uji')
            ->assertJsonPath('ticket.location.address', 'Jl. Uji No. 1')
            ->assertJsonPath('ticket.rate.per_hour', 7000)
            ->assertJsonPath('ticket.rate.minimum_fee', 7000)
            ->assertJsonPath('ticket.rate.rounding_minutes', 60)
            ->assertJsonPath('ticket.footer_note', 'Catatan uji.');
    }

    public function test_detail_uses_the_default_footer_and_tolerates_a_missing_location(): void
    {
        $me = User::factory()->employee()->create();
        $ticket = $this->ticket($me, 'PARK00001', 'DD 1111 AA');

        $this->actingAs($me)->getJson(self::LIST_URL . '/' . $ticket->id)
            ->assertOk()
            ->assertJsonPath('ticket.location', null)
            ->assertJsonPath('ticket.footer_note', self::DEFAULT_FOOTER);
    }

    public function test_detail_never_returns_the_raw_token_as_a_separate_field(): void
    {
        $me = User::factory()->employee()->create();
        $ticket = $this->ticket($me, 'PARK00001', 'DD 1111 AA');

        $content = $this->actingAs($me)->getJson(self::LIST_URL . '/' . $ticket->id)->assertOk()->getContent();

        $this->assertStringNotContainsString('"qr_token"', $content);
    }

    public function test_other_employees_tickets_are_not_found_even_with_special_access(): void
    {
        $owner = User::factory()->employee()->create();
        $other = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();

        $ticket = $this->ticket($owner, 'PARK00001', 'DD 1111 AA');
        $url = self::LIST_URL . '/' . $ticket->id;

        foreach ([$other, $special] as $intruder) {
            $this->actingAs($intruder)->getJson($url)
                ->assertNotFound()
                ->assertJsonPath('message', 'Karcis tidak ditemukan.');
        }

        $this->actingAs($owner)->getJson($url)->assertOk();
    }

    public function test_unknown_and_malformed_ids_are_not_found(): void
    {
        $me = User::factory()->employee()->create();

        $this->actingAs($me)->getJson(self::LIST_URL . '/999999')->assertNotFound();
        $this->actingAs($me)->getJson(self::LIST_URL . '/abc')->assertNotFound();
    }

    public function test_completed_tickets_can_still_be_opened_by_their_owner(): void
    {
        $me = User::factory()->employee()->create();

        $ticket = $this->ticket($me, 'PARK00001', 'DD 1111 AA', [
            'ticket_status' => ParkingTransaction::STATUS_COMPLETED,
            'payment_status' => ParkingTransaction::PAYMENT_PAID,
            'exit_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($me)->getJson(self::LIST_URL . '/' . $ticket->id)
            ->assertOk()
            ->assertJsonPath('ticket.ticket_status', 'completed')
            ->assertJsonPath('ticket.payment_status', 'paid');
    }
}
