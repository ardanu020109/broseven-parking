<?php

namespace Tests\Feature;

use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TicketFormatTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/employee/ticket-format';

    protected function setUp(): void
    {
        parent::setUp();

        TicketSequence::create([
            'name' => TicketSequence::NAME_TICKET,
            'prefix' => 'PARK',
            'digits' => 5,
            'next_number' => 1,
        ]);
    }

    private function sequence(): TicketSequence
    {
        return TicketSequence::query()->where('name', TicketSequence::NAME_TICKET)->firstOrFail();
    }

    private function issue(User $employee, string $number): void
    {
        ParkingTransaction::create([
            'ticket_number' => $number,
            'qr_token' => app(TicketService::class)->generateQrToken(),
            'employee_id' => $employee->id,
            'plate_number' => 'DD ' . random_int(1000, 9999) . ' ZZ',
            'vehicle_type' => 'motor',
            'entry_at' => now(),
            'rate_per_hour' => 5000,
        ]);
    }

    public function test_guest_and_super_admin_cannot_use_the_endpoints(): void
    {
        $payload = ['prefix' => 'PARK', 'digits' => 5, 'next_number' => 1];

        $this->getJson(self::URL)->assertUnauthorized();
        $this->putJson(self::URL, $payload)->assertUnauthorized();

        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->getJson(self::URL)->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->actingAs($admin)->putJson(self::URL, $payload)->assertForbidden();

        $this->assertSame(1, $this->sequence()->next_number);
    }

    public function test_employee_can_read_the_current_format(): void
    {
        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('prefix', 'PARK')
            ->assertJsonPath('digits', 5)
            ->assertJsonPath('next_number', 1)
            ->assertJsonPath('next_ticket_number', 'PARK00001')
            ->assertJsonPath('examples', ['PARK00001', 'PARK00002', 'PARK00003'])
            ->assertJsonPath('capacity', 99999)
            ->assertJsonPath('last_issued', null);
    }

    public function test_last_issued_number_is_reported(): void
    {
        $employee = User::factory()->employee()->create();
        $this->issue($employee, 'PARK00007');

        $this->actingAs($employee)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('last_issued', 'PARK00007');
    }

    public function test_employee_can_change_the_format(): void
    {
        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)
            ->putJson(self::URL, ['prefix' => 'TKT', 'digits' => 4, 'next_number' => 25])
            ->assertOk()
            ->assertJsonPath('prefix', 'TKT')
            ->assertJsonPath('digits', 4)
            ->assertJsonPath('next_number', 25)
            ->assertJsonPath('next_ticket_number', 'TKT0025');

        $this->assertDatabaseHas('ticket_sequences', [
            'name' => 'ticket',
            'prefix' => 'TKT',
            'digits' => 4,
            'next_number' => 25,
            'updated_by' => $employee->id,
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'ticket.format_updated',
            'user_id' => $employee->id,
        ]);
    }

    public function test_the_prefix_is_uppercased_and_trimmed(): void
    {
        $employee = User::factory()->employee()->create();

        $this->actingAs($employee)
            ->putJson(self::URL, ['prefix' => '  tkt-a ', 'digits' => 5, 'next_number' => 1])
            ->assertOk()
            ->assertJsonPath('prefix', 'TKT-A');
    }

    public function test_invalid_input_is_rejected_and_nothing_changes(): void
    {
        $employee = User::factory()->employee()->create();
        $valid = ['prefix' => 'PARK', 'digits' => 5, 'next_number' => 10];

        $cases = [
            'prefix kosong' => [['prefix' => ''], 'prefix'],
            'prefix mengandung spasi' => [['prefix' => 'PA RK'], 'prefix'],
            'prefix terlalu panjang' => [['prefix' => 'PARKIR-12345'], 'prefix'],
            'prefix mengandung simbol' => [['prefix' => 'PARK!'], 'prefix'],
            'digit terlalu sedikit' => [['digits' => 2], 'digits'],
            'digit terlalu banyak' => [['digits' => 11], 'digits'],
            'digit bukan angka' => [['digits' => 'abc'], 'digits'],
            'nomor nol' => [['next_number' => 0], 'next_number'],
            'nomor negatif' => [['next_number' => -5], 'next_number'],
            'nomor desimal' => [['next_number' => 1.5], 'next_number'],
            'nomor bukan angka' => [['next_number' => 'x'], 'next_number'],
            'nomor melebihi kapasitas digit' => [['digits' => 3, 'next_number' => 1000], 'next_number'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->actingAs($employee)->putJson(self::URL, array_merge($valid, $override));

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->assertSame('PARK', $this->sequence()->prefix);
        $this->assertSame(1, $this->sequence()->next_number);
    }

    public function test_a_number_that_was_already_used_is_refused_with_a_helpful_message(): void
    {
        $employee = User::factory()->employee()->create();
        $this->issue($employee, 'PARK00010');

        $response = $this->actingAs($employee)
            ->putJson(self::URL, ['prefix' => 'PARK', 'digits' => 5, 'next_number' => 5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['next_number']);

        $this->assertStringContainsString('minimal 11', $response->json('errors.next_number.0'));
        $this->assertSame(1, $this->sequence()->next_number);

        $this->actingAs($employee)
            ->putJson(self::URL, ['prefix' => 'PARK', 'digits' => 5, 'next_number' => 11])
            ->assertOk()
            ->assertJsonPath('next_ticket_number', 'PARK00011');
    }

    public function test_the_change_applies_to_every_employee_and_to_new_tickets(): void
    {
        $alice = User::factory()->employee()->create();
        $bob = User::factory()->employee()->create();

        $this->actingAs($alice)
            ->putJson(self::URL, ['prefix' => 'GLB', 'digits' => 4, 'next_number' => 100])
            ->assertOk();

        $this->actingAs($bob)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('prefix', 'GLB')
            ->assertJsonPath('next_ticket_number', 'GLB0100');

        $number = DB::transaction(fn () => app(TicketService::class)->nextTicketNumber());

        $this->assertSame('GLB0100', $number);
    }

    public function test_a_deactivated_employee_with_a_live_session_is_blocked(): void
    {
        $inactive = User::factory()->employee()->inactive()->create();

        $this->actingAs($inactive)->getJson(self::URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'account_inactive');
    }
}
