<?php

namespace Tests\Feature;

use App\Models\ParkingLocation;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EntryTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = '/api/employee/entries';

    private const OPTIONS = '/api/employee/entry-options';

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        ParkingLocation::create(['name' => 'Lokasi Uji', 'address' => 'Jl. Uji No. 1']);

        TicketSequence::create([
            'name' => TicketSequence::NAME_TICKET,
            'prefix' => 'PARK',
            'digits' => 5,
            'next_number' => 1,
        ]);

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

    private function enter(User $user, array $payload = []): TestResponse
    {
        return $this->actingAs($user)->postJson(self::STORE, array_merge([
            'plate_number' => 'DD 1234 AB',
            'vehicle_type' => 'motor',
        ], $payload));
    }

    private function nextNumber(): int
    {
        return (int) TicketSequence::query()->where('name', TicketSequence::NAME_TICKET)->value('next_number');
    }

    /* ---------- Akses ---------- */

    public function test_guests_and_super_admins_cannot_use_the_endpoints(): void
    {
        $this->getJson(self::OPTIONS)->assertUnauthorized();
        $this->postJson(self::STORE, ['plate_number' => 'DD 1234 AB', 'vehicle_type' => 'motor'])->assertUnauthorized();

        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->getJson(self::OPTIONS)->assertForbidden();
        $this->enter($admin)->assertForbidden()->assertJsonPath('code', 'forbidden');

        $this->assertSame(0, ParkingTransaction::query()->count());
    }

    public function test_a_deactivated_employee_with_a_live_session_cannot_issue_tickets(): void
    {
        $inactive = User::factory()->employee()->inactive()->create();

        $this->enter($inactive)->assertForbidden()->assertJsonPath('code', 'account_inactive');

        $this->assertSame(0, ParkingTransaction::query()->count());
    }

    /* ---------- Opsi form ---------- */

    public function test_options_list_every_vehicle_type_with_its_active_rate(): void
    {
        $employee = User::factory()->employee()->create();

        $response = $this->actingAs($employee)->getJson(self::OPTIONS)
            ->assertOk()
            ->assertJsonPath('location.name', 'Lokasi Uji')
            ->assertJsonCount(4, 'vehicle_types')
            ->assertJsonPath('vehicle_types.0.value', 'motor')
            ->assertJsonPath('vehicle_types.0.label', 'Motor')
            ->assertJsonPath('vehicle_types.0.available', true)
            ->assertJsonPath('vehicle_types.0.rate.per_hour', 5000)
            ->assertJsonPath('vehicle_types.0.rate.rounding_minutes', 60)
            ->assertJsonPath('vehicle_types.1.value', 'mobil')
            ->assertJsonPath('vehicle_types.1.rate.per_hour', 10000)
            ->assertJsonPath('vehicle_types.2.value', 'truk')
            ->assertJsonPath('vehicle_types.2.available', false)
            ->assertJsonPath('vehicle_types.2.rate', null)
            ->assertJsonPath('vehicle_types.3.value', 'lainnya')
            ->assertJsonPath('vehicle_types.3.available', false);

        $this->assertSame(
            ['motor', 'mobil', 'truk', 'lainnya'],
            collect($response->json('vehicle_types'))->pluck('value')->all()
        );
    }

    /* ---------- Penerbitan ---------- */

    public function test_an_employee_can_issue_a_ticket(): void
    {
        $employee = User::factory()->employee()->create(['name' => 'Andi']);

        $response = $this->enter($employee, ['vehicle_note' => 'Helm hitam'])
            ->assertCreated()
            ->assertJsonPath('ticket.ticket_number', 'PARK00001')
            ->assertJsonPath('ticket.plate_number', 'DD 1234 AB')
            ->assertJsonPath('ticket.vehicle_type', 'motor')
            ->assertJsonPath('ticket.vehicle_type_label', 'Motor')
            ->assertJsonPath('ticket.vehicle_note', 'Helm hitam')
            ->assertJsonPath('ticket.ticket_status', 'active')
            ->assertJsonPath('ticket.payment_status', 'unpaid')
            ->assertJsonPath('ticket.exit_at', null)
            ->assertJsonPath('ticket.employee_name', 'Andi')
            ->assertJsonPath('ticket.location.name', 'Lokasi Uji')
            ->assertJsonPath('ticket.rate.per_hour', 5000)
            ->assertJsonPath('ticket.rate.minimum_fee', 5000);

        $this->assertStringStartsWith('BS7:', $response->json('ticket.qr_payload'));
        $this->assertStringNotContainsString('"qr_token"', $response->getContent());

        $this->assertDatabaseHas('parking_transactions', [
            'ticket_number' => 'PARK00001',
            'employee_id' => $employee->id,
            'plate_number_normalized' => 'DD1234AB',
            'ticket_status' => 'active',
            'payment_status' => 'unpaid',
            'rate_per_hour' => 5000,
        ]);

        $this->assertDatabaseHas('activity_logs', ['action' => 'ticket.created', 'user_id' => $employee->id]);
        $this->assertSame(2, $this->nextNumber());
    }

    public function test_fields_owned_by_the_server_are_ignored_in_the_request(): void
    {
        $employee = User::factory()->employee()->create();
        $other = User::factory()->employee()->create();

        $this->enter($employee, [
            'employee_id' => $other->id,
            'entry_at' => '2000-01-01 00:00:00',
            'exit_at' => '2000-01-02 00:00:00',
            'ticket_status' => 'completed',
            'payment_status' => 'paid',
            'ticket_number' => 'HACK1',
            'qr_token' => 'x',
            'rate_per_hour' => 1,
            'total_fee' => 1,
            'location_id' => 999,
        ])->assertCreated();

        $ticket = ParkingTransaction::query()->firstOrFail();

        $this->assertSame($employee->id, $ticket->employee_id);
        $this->assertSame('PARK00001', $ticket->ticket_number);
        $this->assertSame('2026-11-29 12:00:00', $ticket->entry_at->format('Y-m-d H:i:s'));
        $this->assertNull($ticket->exit_at);
        $this->assertSame('active', $ticket->ticket_status);
        $this->assertSame('unpaid', $ticket->payment_status);
        $this->assertSame(5000, $ticket->rate_per_hour);
        $this->assertNull($ticket->total_fee);
        $this->assertNotSame('x', $ticket->qr_token);
        $this->assertNotSame(999, $ticket->location_id);
    }

    public function test_input_is_cleaned_before_it_is_stored(): void
    {
        $employee = User::factory()->employee()->create();

        $this->enter($employee, [
            'plate_number' => '  dd   1234   ab ',
            'vehicle_type' => ' MOBIL ',
            'vehicle_note' => "Helm\nhitam\t",
        ])
            ->assertCreated()
            ->assertJsonPath('ticket.plate_number', 'DD 1234 AB')
            ->assertJsonPath('ticket.vehicle_type', 'mobil')
            ->assertJsonPath('ticket.vehicle_note', 'Helm hitam')
            ->assertJsonPath('ticket.rate.per_hour', 10000);

        $this->enter($employee, ['plate_number' => 'DD 2222 BB', 'vehicle_note' => '   '])
            ->assertCreated()
            ->assertJsonPath('ticket.vehicle_note', null);
    }

    public function test_hyphenated_plates_are_accepted(): void
    {
        $employee = User::factory()->employee()->create();

        $this->enter($employee, ['plate_number' => 'dd-1234-ab'])
            ->assertCreated()
            ->assertJsonPath('ticket.plate_number', 'DD-1234-AB');

        $this->assertSame('DD1234AB', ParkingTransaction::query()->value('plate_number_normalized'));
    }

    /* ---------- Validasi ---------- */

    public function test_required_fields_are_validated(): void
    {
        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)->postJson(self::STORE, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plate_number', 'vehicle_type']);
    }

    public function test_invalid_input_is_rejected_and_nothing_is_created(): void
    {
        $employee = User::factory()->employee()->create();

        $cases = [
            'nopol terlalu pendek' => [['plate_number' => 'DD'], 'plate_number'],
            'nopol satu karakter' => [['plate_number' => 'A1'], 'plate_number'],
            'nopol hanya angka' => [['plate_number' => '1234'], 'plate_number'],
            'nopol hanya huruf' => [['plate_number' => 'ABCD'], 'plate_number'],
            'nopol berisi simbol' => [['plate_number' => 'DD 1234 AB!'], 'plate_number'],
            'nopol terlalu panjang (karakter)' => [['plate_number' => 'DD 1234 AB DD 1234 AB'], 'plate_number'],
            'nopol terlalu panjang (huruf dan angka)' => [['plate_number' => 'DD 12345678901 AB'], 'plate_number'],
            'nopol berupa array' => [['plate_number' => ['DD 1234 AB']], 'plate_number'],
            'jenis tidak dikenal' => [['vehicle_type' => 'pesawat'], 'vehicle_type'],
            'jenis kosong' => [['vehicle_type' => ''], 'vehicle_type'],
            'keterangan terlalu panjang' => [['vehicle_note' => str_repeat('a', 256)], 'vehicle_note'],
            'keterangan berupa array' => [['vehicle_note' => ['x']], 'vehicle_note'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->enter($employee, $override);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->assertSame(0, ParkingTransaction::query()->count());
        $this->assertSame(1, $this->nextNumber());
    }

    public function test_a_missing_rate_is_reported_on_the_vehicle_type_field(): void
    {
        $employee = User::factory()->employee()->create();

        $response = $this->enter($employee, ['vehicle_type' => 'truk'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vehicle_type']);

        $this->assertStringContainsString('belum diatur', $response->json('errors.vehicle_type.0'));
        $this->assertSame(0, ParkingTransaction::query()->count());
        $this->assertSame(1, $this->nextNumber());
    }

    /* ---------- Karcis ganda ---------- */

    public function test_a_plate_that_is_still_parked_cannot_be_issued_twice(): void
    {
        $employee = User::factory()->employee()->create();

        $this->enter($employee)->assertCreated();

        $response = $this->enter($employee, ['plate_number' => 'dd-1234 ab', 'vehicle_type' => 'mobil'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plate_number']);

        $this->assertStringContainsString('PARK00001', $response->json('errors.plate_number.0'));
        $this->assertSame(1, ParkingTransaction::query()->count());
        $this->assertSame(2, $this->nextNumber());
    }

    public function test_the_duplicate_message_does_not_reveal_another_employees_ticket(): void
    {
        $andi = User::factory()->employee()->create();
        $sari = User::factory()->employee()->create();

        $this->enter($andi)->assertCreated();

        $response = $this->enter($sari)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plate_number']);

        $message = $response->json('errors.plate_number.0');

        $this->assertStringContainsString('petugas lain', $message);
        $this->assertStringNotContainsString('PARK00001', $message);
    }

    /* ---------- Dampak ke fitur lain ---------- */

    public function test_the_new_ticket_is_visible_only_to_its_owner(): void
    {
        $owner = User::factory()->employee()->create();
        $other = User::factory()->employee()->create();

        $id = $this->enter($owner)->assertCreated()->json('ticket.id');

        $this->actingAs($owner)->getJson('/api/employee/tickets')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.ticket_number', 'PARK00001');

        $this->actingAs($owner)->getJson("/api/employee/tickets/{$id}")
            ->assertOk()
            ->assertJsonPath('ticket.ticket_number', 'PARK00001');

        $this->actingAs($other)->getJson("/api/employee/tickets/{$id}")->assertNotFound();
        $this->actingAs($other)->getJson('/api/employee/tickets')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_dashboard_and_sidebar_numbers_reflect_the_new_ticket(): void
    {
        $employee = User::factory()->employee()->create();

        $this->enter($employee)->assertCreated();

        $this->actingAs($employee)->getJson('/api/employee/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 1)
            ->assertJsonPath('stats.active_tickets', 1)
            ->assertJsonPath('stats.entries_today', 1)
            ->assertJsonPath('stats.unpaid_transactions', 1)
            ->assertJsonPath('parked_vehicles.0.ticket_number', 'PARK00001');

        $this->actingAs($employee)->getJson('/api/employee/summary')
            ->assertOk()
            ->assertExactJson(['active_tickets' => 1]);
    }

    public function test_two_employees_share_one_global_number_sequence(): void
    {
        $andi = User::factory()->employee()->create();
        $sari = User::factory()->employee()->create();

        $a = $this->enter($andi, ['plate_number' => 'DD 1111 AA'])->assertCreated()->json('ticket.ticket_number');
        $s = $this->enter($sari, ['plate_number' => 'DD 2222 BB'])->assertCreated()->json('ticket.ticket_number');
        $a2 = $this->enter($andi, ['plate_number' => 'DD 3333 CC'])->assertCreated()->json('ticket.ticket_number');

        $this->assertSame(['PARK00001', 'PARK00002', 'PARK00003'], [$a, $s, $a2]);
    }

    public function test_a_custom_ticket_format_is_used_for_new_tickets(): void
    {
        $employee = User::factory()->employee()->create();

        TicketSequence::query()->where('name', 'ticket')->update(['prefix' => 'TKT', 'digits' => 4, 'next_number' => 25]);

        $this->enter($employee)->assertCreated()->assertJsonPath('ticket.ticket_number', 'TKT0025');
    }
}
