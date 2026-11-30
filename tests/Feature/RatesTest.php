<?php

namespace Tests\Feature;

use App\Models\ParkingRate;
use App\Models\ParkingRateHistory;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Services\ParkingFeeService;
use App\Services\ParkingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RatesTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = '/api/employee/rates';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->employee = User::factory()->employee()->create(['name' => 'Andi']);

        $this->seedRate('motor', 5000);
        $this->seedRate('mobil', 10000);
    }

    private function seedRate(string $type, int $perHour, array $override = []): ParkingRate
    {
        return ParkingRate::create(array_merge([
            'vehicle_type' => $type,
            'rate_per_hour' => $perHour,
            'minimum_fee' => $perHour,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ], $override));
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'rate_per_hour' => 7000,
            'minimum_fee' => 7000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => null,
        ], $override);
    }

    private function changeRate(User $user, string $type, array $override = []): TestResponse
    {
        return $this->actingAs($user)->putJson(self::INDEX . '/' . $type, $this->payload($override));
    }

    private function parkedTicket(string $plate = 'DD 1111 AA', string $type = 'motor'): ParkingTransaction
    {
        return app(ParkingService::class)->checkIn($this->employee, $plate, $type);
    }

    private function firstMotorRate(): ParkingRate
    {
        return ParkingRate::query()->where('vehicle_type', 'motor')->orderBy('id')->firstOrFail();
    }

    /** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> */
    private function endpoints(): array
    {
        return [
            ['GET', self::INDEX, []],
            ['GET', self::INDEX . '/history', []],
            ['PUT', self::INDEX . '/motor', $this->payload()],
            ['DELETE', self::INDEX . '/motor/pending', []],
            ['POST', '/api/employee/fee-simulation', [
                'rate_per_hour' => 5000, 'minimum_fee' => 5000, 'grace_period_minutes' => 0,
                'rounding_minutes' => 60, 'durations' => [60],
            ]],
            ['GET', '/api/employee/tickets/1/fee', []],
        ];
    }

    /* ---------- Akses ---------- */

    public function test_guests_and_super_admins_cannot_use_any_rate_endpoint(): void
    {
        $admin = User::factory()->superAdmin()->create();

        foreach ($this->endpoints() as [$method, $url, $data]) {
            $this->json($method, $url, $data)->assertUnauthorized();
            $this->actingAs($admin)->json($method, $url, $data)->assertForbidden();
        }

        $this->assertSame(0, ParkingRateHistory::query()->count());
        $this->assertSame(5000, ParkingRate::currentFor('motor')->rate_per_hour);
    }

    /* ---------- Tampilan ---------- */

    public function test_the_overview_lists_every_vehicle_type_with_examples(): void
    {
        $this->actingAs($this->employee)->getJson(self::INDEX)
            ->assertOk()
            ->assertJsonCount(4, 'rates')
            ->assertJsonPath('rounding_options', [1, 5, 10, 15, 30, 60])
            ->assertJsonPath('limits.max_rate_per_hour', 1000000)
            ->assertJsonPath('rates.0.vehicle_type', 'motor')
            ->assertJsonPath('rates.0.label', 'Motor')
            ->assertJsonPath('rates.0.current.rate_per_hour', 5000)
            ->assertJsonPath('rates.0.current.rounding_minutes', 60)
            ->assertJsonPath('rates.0.pending', null)
            ->assertJsonPath('rates.0.examples.0.duration_minutes', 60)
            ->assertJsonPath('rates.0.examples.0.total_fee', 5000)
            ->assertJsonPath('rates.0.examples.1.total_fee', 10000)
            ->assertJsonPath('rates.0.examples.2.total_fee', 20000)
            ->assertJsonPath('rates.1.vehicle_type', 'mobil')
            ->assertJsonPath('rates.1.examples.2.total_fee', 40000)
            ->assertJsonPath('rates.2.vehicle_type', 'truk')
            ->assertJsonPath('rates.2.current', null)
            ->assertJsonPath('rates.2.examples', [])
            ->assertJsonPath('rates.3.vehicle_type', 'lainnya')
            ->assertJsonPath('rates.3.current', null);
    }

    /* ---------- Perubahan langsung ---------- */

    public function test_an_immediate_change_creates_a_new_version_and_closes_the_old_one(): void
    {
        $this->changeRate($this->employee, 'motor', ['minimum_fee' => 7000, 'grace_period_minutes' => 10, 'rounding_minutes' => 30])
            ->assertOk()
            ->assertJsonPath('rate.vehicle_type', 'motor')
            ->assertJsonPath('rate.current.rate_per_hour', 7000)
            ->assertJsonPath('rate.current.grace_period_minutes', 10)
            ->assertJsonPath('rate.current.rounding_minutes', 30)
            ->assertJsonPath('rate.current.created_by', 'Andi')
            ->assertJsonPath('rate.pending', null);

        $old = $this->firstMotorRate();

        $this->assertSame('2026-11-29 12:00:00', $old->ended_at->format('Y-m-d H:i:s'));
        $this->assertSame(5000, $old->rate_per_hour, 'Versi lama tidak boleh ditimpa.');

        $new = ParkingRate::currentFor('motor');

        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(7000, $new->rate_per_hour);
        $this->assertSame($this->employee->id, $new->created_by);
        $this->assertSame(2, ParkingRate::query()->where('vehicle_type', 'motor')->count());
    }

    public function test_a_change_is_written_to_the_history_and_the_audit_log(): void
    {
        $this->changeRate($this->employee, 'motor')->assertOk();

        $history = ParkingRateHistory::query()->firstOrFail();

        $this->assertSame('created', $history->action);
        $this->assertSame('motor', $history->vehicle_type);
        $this->assertSame($this->employee->id, $history->changed_by);
        $this->assertSame(5000, $history->old_values['rate_per_hour']);
        $this->assertSame(7000, $history->new_values['rate_per_hour']);
        $this->assertFalse($history->new_values['scheduled']);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'rate.changed',
            'user_id' => $this->employee->id,
            'subject_type' => 'parking_rate',
        ]);
    }

    public function test_the_overview_examples_follow_the_new_rate(): void
    {
        $this->changeRate($this->employee, 'motor')
            ->assertOk()
            ->assertJsonPath('rate.examples.0.total_fee', 7000)
            ->assertJsonPath('rate.examples.1.total_fee', 14000)
            ->assertJsonPath('rate.examples.2.total_fee', 28000);
    }

    public function test_a_rate_change_never_alters_tickets_that_are_already_active(): void
    {
        $old = $this->parkedTicket('DD 1111 AA');

        $this->changeRate($this->employee, 'motor')->assertOk();

        $new = $this->parkedTicket('DD 2222 BB');

        $this->assertSame(5000, $old->fresh()->rate_per_hour);
        $this->assertSame(7000, $new->fresh()->rate_per_hour);

        $later = now()->addMinutes(210);
        $fees = app(ParkingFeeService::class);

        $this->assertSame(20000, $fees->forTransaction($old->fresh(), $later)['total_fee']);
        $this->assertSame(28000, $fees->forTransaction($new->fresh(), $later)['total_fee']);
    }

    public function test_the_change_applies_to_every_employee(): void
    {
        $other = User::factory()->employee()->create();

        $this->changeRate($this->employee, 'motor')->assertOk();

        $this->actingAs($other)->getJson(self::INDEX)
            ->assertOk()
            ->assertJsonPath('rates.0.current.rate_per_hour', 7000);
    }

    public function test_a_vehicle_type_without_a_rate_can_receive_its_first_rate(): void
    {
        $this->changeRate($this->employee, 'truk', ['rate_per_hour' => 9000, 'minimum_fee' => 9000])
            ->assertOk()
            ->assertJsonPath('rate.current.rate_per_hour', 9000)
            ->assertJsonPath('rate.pending', null);

        $history = ParkingRateHistory::query()->where('vehicle_type', 'truk')->firstOrFail();

        $this->assertNull($history->old_values);
        $this->assertSame(9000, $history->new_values['rate_per_hour']);

        $ticket = $this->parkedTicket('DD 3333 CC', 'truk');
        $this->assertSame(9000, $ticket->rate_per_hour);
    }

    public function test_identical_values_are_refused_without_creating_anything(): void
    {
        $this->changeRate($this->employee, 'motor', ['rate_per_hour' => 5000, 'minimum_fee' => 5000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rate_per_hour']);

        $this->assertSame(1, ParkingRate::query()->where('vehicle_type', 'motor')->count());
        $this->assertSame(0, ParkingRateHistory::query()->count());
        $this->assertNull($this->firstMotorRate()->ended_at);
    }

    public function test_changing_only_one_setting_is_enough(): void
    {
        $this->changeRate($this->employee, 'motor', [
            'rate_per_hour' => 5000, 'minimum_fee' => 5000, 'rounding_minutes' => 30,
        ])->assertOk()->assertJsonPath('rate.current.rounding_minutes', 30);
    }

    /* ---------- Perubahan terjadwal ---------- */

    public function test_a_scheduled_change_waits_for_its_start_time(): void
    {
        $old = $this->parkedTicket('DD 1111 AA');

        $this->changeRate($this->employee, 'motor', ['effective_from' => '2026-12-01 08:00'])
            ->assertOk()
            ->assertJsonPath('rate.current.rate_per_hour', 5000)
            ->assertJsonPath('rate.pending.rate_per_hour', 7000)
            ->assertJsonPath('rate.examples.0.total_fee', 5000);

        $this->assertSame('2026-12-01 08:00:00', $this->firstMotorRate()->ended_at->format('Y-m-d H:i:s'));
        $this->assertTrue(ParkingRateHistory::query()->firstOrFail()->new_values['scheduled']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'rate.scheduled']);

        // Sebelum jadwal: tarif lama. Tepat pada jadwal: tarif baru.
        $this->travelTo(Carbon::parse('2026-12-01 07:59:59'));
        $this->assertSame(5000, ParkingRate::currentFor('motor')->rate_per_hour);

        $this->travelTo(Carbon::parse('2026-12-01 08:00:00'));
        $this->assertSame(7000, ParkingRate::currentFor('motor')->rate_per_hour);

        // Karcis baru memakai tarif baru, karcis lama tetap memakai tarif saat masuk.
        $new = $this->parkedTicket('DD 2222 BB');
        $this->assertSame(7000, $new->rate_per_hour);

        $oldResult = app(ParkingFeeService::class)->forTransaction($old->fresh());

        $this->assertSame(5000, $oldResult['rate_per_hour']);
        $this->assertSame(2640, $oldResult['duration_minutes']); // 44 jam
        $this->assertSame(220000, $oldResult['total_fee']);
    }

    public function test_a_new_schedule_replaces_the_previous_one(): void
    {
        $this->changeRate($this->employee, 'motor', ['effective_from' => '2026-12-01 08:00'])->assertOk();

        $this->changeRate($this->employee, 'motor', [
            'rate_per_hour' => 8000, 'minimum_fee' => 8000, 'effective_from' => '2026-12-05 08:00',
        ])
            ->assertOk()
            ->assertJsonPath('rate.pending.rate_per_hour', 8000)
            ->assertJsonPath('rate.current.rate_per_hour', 5000);

        $pending = ParkingRate::query()
            ->where('vehicle_type', 'motor')->where('is_active', true)->where('effective_from', '>', now())->get();

        $this->assertCount(1, $pending);
        $this->assertSame(8000, $pending->first()->rate_per_hour);
        $this->assertSame('2026-12-05 08:00:00', $this->firstMotorRate()->ended_at->format('Y-m-d H:i:s'));

        $superseded = ParkingRateHistory::query()->where('action', 'deactivated')->firstOrFail();
        $this->assertSame('superseded', $superseded->new_values['reason']);
        $this->assertSame(7000, $superseded->old_values['rate_per_hour']);
    }

    public function test_an_immediate_change_cancels_the_pending_schedule(): void
    {
        $this->changeRate($this->employee, 'motor', ['effective_from' => '2026-12-01 08:00'])->assertOk();

        $this->changeRate($this->employee, 'motor', ['rate_per_hour' => 6000, 'minimum_fee' => 6000])
            ->assertOk()
            ->assertJsonPath('rate.current.rate_per_hour', 6000)
            ->assertJsonPath('rate.pending', null);

        $this->travelTo(Carbon::parse('2026-12-02 00:00:00'));
        $this->assertSame(6000, ParkingRate::currentFor('motor')->rate_per_hour, 'Jadwal lama tidak boleh berlaku lagi.');
    }

    public function test_a_pending_schedule_can_be_cancelled(): void
    {
        $this->changeRate($this->employee, 'motor', ['effective_from' => '2026-12-01 08:00'])->assertOk();

        $this->actingAs($this->employee)->deleteJson(self::INDEX . '/motor/pending')
            ->assertOk()
            ->assertJsonPath('rate.current.rate_per_hour', 5000)
            ->assertJsonPath('rate.pending', null);

        $this->assertNull($this->firstMotorRate()->ended_at, 'Tarif berlaku kembali tanpa tanggal berakhir.');

        $cancelled = ParkingRateHistory::query()->where('action', 'deactivated')->firstOrFail();
        $this->assertSame('cancelled', $cancelled->new_values['reason']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'rate.pending_cancelled']);

        $this->travelTo(Carbon::parse('2026-12-02 00:00:00'));
        $this->assertSame(5000, ParkingRate::currentFor('motor')->rate_per_hour);
    }

    public function test_cancelling_without_a_pending_schedule_is_refused(): void
    {
        $this->actingAs($this->employee)->deleteJson(self::INDEX . '/motor/pending')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vehicle_type']);

        $this->assertSame(0, ParkingRateHistory::query()->count());
    }

    public function test_identical_values_with_a_pending_schedule_point_to_the_cancel_button(): void
    {
        $this->changeRate($this->employee, 'motor', ['effective_from' => '2026-12-01 08:00'])->assertOk();

        $response = $this->changeRate($this->employee, 'motor', ['rate_per_hour' => 5000, 'minimum_fee' => 5000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rate_per_hour']);

        $this->assertStringContainsString('terjadwal', $response->json('errors.rate_per_hour.0'));
    }

    public function test_a_start_time_inside_the_current_minute_is_applied_immediately(): void
    {
        $this->changeRate($this->employee, 'motor', ['effective_from' => '2026-11-29 12:00'])
            ->assertOk()
            ->assertJsonPath('rate.current.rate_per_hour', 7000)
            ->assertJsonPath('rate.pending', null);

        $this->assertFalse(ParkingRateHistory::query()->firstOrFail()->new_values['scheduled']);
    }

    /* ---------- Validasi ---------- */

    public function test_invalid_input_is_rejected_and_nothing_changes(): void
    {
        $cases = [
            'tarif nol' => [['rate_per_hour' => 0], 'rate_per_hour'],
            'tarif bukan angka' => [['rate_per_hour' => 'abc'], 'rate_per_hour'],
            'tarif desimal' => [['rate_per_hour' => 1.5], 'rate_per_hour'],
            'tarif terlalu besar' => [['rate_per_hour' => 1000001], 'rate_per_hour'],
            'tarif berupa array' => [['rate_per_hour' => [5000]], 'rate_per_hour'],
            'minimum negatif' => [['minimum_fee' => -1], 'minimum_fee'],
            'minimum terlalu besar' => [['minimum_fee' => 10000001], 'minimum_fee'],
            'toleransi negatif' => [['grace_period_minutes' => -1], 'grace_period_minutes'],
            'toleransi terlalu besar' => [['grace_period_minutes' => 241], 'grace_period_minutes'],
            'pembulatan nol' => [['rounding_minutes' => 0], 'rounding_minutes'],
            'pembulatan tidak diizinkan' => [['rounding_minutes' => 7], 'rounding_minutes'],
            'pembulatan bukan angka' => [['rounding_minutes' => 'jam'], 'rounding_minutes'],
            'tanggal format salah' => [['effective_from' => '01/12/2026 08:00'], 'effective_from'],
            'tanggal dengan T' => [['effective_from' => '2026-12-01T08:00'], 'effective_from'],
            'tanggal tidak ada' => [['effective_from' => '2026-02-31 10:00'], 'effective_from'],
            'tanggal di masa lalu' => [['effective_from' => '2026-11-29 11:59'], 'effective_from'],
            'tanggal terlalu jauh' => [['effective_from' => '2028-01-01 10:00'], 'effective_from'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->changeRate($this->employee, 'motor', $override);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->actingAs($this->employee)->putJson(self::INDEX . '/motor', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rate_per_hour', 'minimum_fee', 'grace_period_minutes', 'rounding_minutes']);

        $this->assertSame(1, ParkingRate::query()->where('vehicle_type', 'motor')->count());
        $this->assertSame(0, ParkingRateHistory::query()->count());
    }

    public function test_an_unknown_vehicle_type_is_not_found(): void
    {
        $this->changeRate($this->employee, 'pesawat')->assertNotFound();
        $this->actingAs($this->employee)->deleteJson(self::INDEX . '/pesawat/pending')->assertNotFound();
    }

    /* ---------- Riwayat ---------- */

    public function test_history_lists_changes_newest_first(): void
    {
        $this->changeRate($this->employee, 'motor')->assertOk();
        $this->changeRate($this->employee, 'motor', ['rate_per_hour' => 8000, 'minimum_fee' => 8000])->assertOk();

        $this->actingAs($this->employee)->getJson(self::INDEX . '/history')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('items.0.action', 'created')
            ->assertJsonPath('items.0.scheduled', false)
            ->assertJsonPath('items.0.vehicle_type', 'motor')
            ->assertJsonPath('items.0.vehicle_type_label', 'Motor')
            ->assertJsonPath('items.0.user_name', 'Andi')
            ->assertJsonPath('items.0.old.rate_per_hour', 7000)
            ->assertJsonPath('items.0.new.rate_per_hour', 8000)
            ->assertJsonPath('items.1.old.rate_per_hour', 5000)
            ->assertJsonPath('items.1.new.rate_per_hour', 7000);
    }

    public function test_history_can_be_filtered_and_is_paginated(): void
    {
        foreach (range(1, 12) as $i) {
            ParkingRateHistory::create([
                'vehicle_type' => 'motor',
                'action' => 'created',
                'old_values' => null,
                'new_values' => ['rate_per_hour' => 1000 + $i, 'effective_from' => '2026-11-28 00:00:00'],
                'changed_by' => null,
            ]);
        }

        $this->changeRate($this->employee, 'mobil', ['rate_per_hour' => 12000, 'minimum_fee' => 12000])->assertOk();

        $this->actingAs($this->employee)->getJson(self::INDEX . '/history')
            ->assertOk()
            ->assertJsonCount(10, 'items')
            ->assertJsonPath('meta.total', 13)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('items.0.vehicle_type', 'mobil');

        $this->actingAs($this->employee)->getJson(self::INDEX . '/history?page=2')
            ->assertOk()
            ->assertJsonCount(3, 'items');

        $this->actingAs($this->employee)->getJson(self::INDEX . '/history?vehicle_type=mobil')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($this->employee)->getJson(self::INDEX . '/history?vehicle_type=truk')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('items', []);
    }

    public function test_history_tolerates_old_rows_without_a_user_or_a_timezone(): void
    {
        ParkingRateHistory::create([
            'vehicle_type' => 'motor',
            'action' => 'created',
            'old_values' => null,
            'new_values' => ['rate_per_hour' => 5000, 'minimum_fee' => 5000, 'grace_period_minutes' => 0,
                'rounding_minutes' => 60, 'effective_from' => '2026-11-28 00:00:00'],
            'changed_by' => null,
        ]);

        $item = $this->actingAs($this->employee)->getJson(self::INDEX . '/history')
            ->assertOk()
            ->assertJsonPath('items.0.user_name', null)
            ->assertJsonPath('items.0.old', null)
            ->json('items.0');

        $this->assertTrue(Carbon::parse($item['effective_from'])->equalTo(Carbon::parse('2026-11-28 00:00:00')));
    }

    public function test_history_parameters_are_validated(): void
    {
        $this->actingAs($this->employee)->getJson(self::INDEX . '/history?vehicle_type=pesawat')
            ->assertUnprocessable()->assertJsonValidationErrors(['vehicle_type']);

        $this->actingAs($this->employee)->getJson(self::INDEX . '/history?page=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['page']);
    }

    /* ---------- Simulasi dan biaya karcis ---------- */

    private function simulation(array $override = []): array
    {
        return array_merge([
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'durations' => [60, 120, 210],
        ], $override);
    }

    public function test_the_simulation_reproduces_the_specification_examples(): void
    {
        $response = $this->actingAs($this->employee)->postJson('/api/employee/fee-simulation', $this->simulation())
            ->assertOk()
            ->assertJsonCount(3, 'results')
            ->assertJsonPath('results.0.total_fee', 5000)
            ->assertJsonPath('results.1.total_fee', 10000)
            ->assertJsonPath('results.2.total_fee', 20000)
            ->assertJsonPath('results.2.billable_minutes', 240);

        $this->assertSame(3, count($response->json('results')));
    }

    public function test_the_simulation_supports_grace_and_rounding_and_changes_nothing(): void
    {
        $this->actingAs($this->employee)->postJson('/api/employee/fee-simulation', $this->simulation([
            'grace_period_minutes' => 15, 'rounding_minutes' => 30, 'minimum_fee' => 0, 'durations' => [10, 31],
        ]))
            ->assertOk()
            ->assertJsonPath('results.0.is_free', true)
            ->assertJsonPath('results.0.total_fee', 0)
            ->assertJsonPath('results.1.total_fee', 5000);

        $this->assertSame(0, ParkingRateHistory::query()->count());
        $this->assertSame(5000, ParkingRate::currentFor('motor')->rate_per_hour);
    }

    public function test_simulation_input_is_validated(): void
    {
        $cases = [
            'tanpa durasi' => [['durations' => []], 'durations'],
            'terlalu banyak durasi' => [['durations' => [1, 2, 3, 4, 5, 6, 7]], 'durations'],
            'durasi negatif' => [['durations' => [-1]], 'durations.0'],
            'durasi terlalu panjang' => [['durations' => [525601]], 'durations.0'],
            'durasi bukan angka' => [['durations' => ['abc']], 'durations.0'],
            'pembulatan tidak diizinkan' => [['rounding_minutes' => 7], 'rounding_minutes'],
            'tarif nol' => [['rate_per_hour' => 0], 'rate_per_hour'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->actingAs($this->employee)
                ->postJson('/api/employee/fee-simulation', $this->simulation($override));

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }
    }

    public function test_the_ticket_fee_uses_the_snapshot_rate_and_the_current_time(): void
    {
        $ticket = $this->parkedTicket('DD 1111 AA');

        $this->changeRate($this->employee, 'motor')->assertOk();
        $this->travel(150)->minutes();

        $this->actingAs($this->employee)->getJson("/api/employee/tickets/{$ticket->id}/fee")
            ->assertOk()
            ->assertJsonPath('ticket.id', $ticket->id)
            ->assertJsonPath('ticket.ticket_number', $ticket->ticket_number)
            ->assertJsonPath('fee.duration_minutes', 150)
            ->assertJsonPath('fee.rate_per_hour', 5000)
            ->assertJsonPath('fee.billable_units', 3)
            ->assertJsonPath('fee.total_fee', 15000);
    }

    public function test_the_ticket_fee_is_only_available_for_the_owners_active_tickets(): void
    {
        $other = User::factory()->employee()->create();
        $special = User::factory()->employee()->withAllTransactionAccess()->create();
        $ticket = $this->parkedTicket('DD 1111 AA');
        $url = "/api/employee/tickets/{$ticket->id}/fee";

        foreach ([$other, $special] as $intruder) {
            $this->actingAs($intruder)->getJson($url)->assertNotFound();
        }

        $this->actingAs($this->employee)->getJson('/api/employee/tickets/999999/fee')->assertNotFound();

        $ticket->update(['ticket_status' => ParkingTransaction::STATUS_COMPLETED, 'exit_at' => now()]);

        $this->actingAs($this->employee)->getJson($url)->assertNotFound();
    }

    public function test_the_active_ticket_list_includes_the_estimated_fee(): void
    {
        $this->parkedTicket('DD 1111 AA');
        $this->travel(150)->minutes();

        $content = $this->actingAs($this->employee)->getJson('/api/employee/tickets')
            ->assertOk()
            ->assertJsonPath('items.0.duration_minutes', 150)
            ->assertJsonPath('items.0.estimated_fee', 15000)
            ->getContent();

        $this->assertStringNotContainsString('qr_', $content);
    }
}
