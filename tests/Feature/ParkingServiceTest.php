<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingLocation;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\ParkingService;
use App\Services\TicketService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ParkingServiceTest extends TestCase
{
    use RefreshDatabase;

    private ParkingService $parking;

    private User $employee;

    private ParkingLocation $location;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->parking = app(ParkingService::class);
        $this->employee = User::factory()->employee()->create();
        $this->location = ParkingLocation::create(['name' => 'Lokasi Uji', 'address' => 'Jl. Uji No. 1']);

        TicketSequence::create([
            'name' => TicketSequence::NAME_TICKET,
            'prefix' => 'PARK',
            'digits' => 5,
            'next_number' => 1,
        ]);

        $this->rate('motor', 5000);
    }

    private function rate(string $type, int $perHour, array $override = []): ParkingRate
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

    private function nextNumber(): int
    {
        return (int) TicketSequence::query()->where('name', TicketSequence::NAME_TICKET)->value('next_number');
    }

    /** @return array<string, array<int, string>> */
    private function errorsOf(callable $fn): array
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('ValidationException seharusnya dilempar.');
    }

    /** Membuat karcis langsung lewat model (untuk menguji pelanggaran constraint database). */
    private function manualTicket(array $override = []): ParkingTransaction
    {
        return ParkingTransaction::create(array_merge([
            'ticket_number' => 'MAN00001',
            'qr_token' => app(TicketService::class)->generateQrToken(),
            'employee_id' => $this->employee->id,
            'plate_number' => 'DD 9999 ZZ',
            'vehicle_type' => 'motor',
            'entry_at' => now(),
            'rate_per_hour' => 5000,
        ], $override));
    }

    public function test_check_in_creates_an_active_unpaid_ticket_stamped_by_the_server(): void
    {
        $ticket = $this->parking->checkIn($this->employee, 'dd 1234  ab', 'motor', 'Helm hitam')->fresh();

        $this->assertSame('PARK00001', $ticket->ticket_number);
        $this->assertSame('DD 1234 AB', $ticket->plate_number);
        $this->assertSame('DD1234AB', $ticket->plate_number_normalized);
        $this->assertSame('motor', $ticket->vehicle_type);
        $this->assertSame('Helm hitam', $ticket->vehicle_note);
        $this->assertSame(ParkingTransaction::STATUS_ACTIVE, $ticket->ticket_status);
        $this->assertSame(ParkingTransaction::PAYMENT_UNPAID, $ticket->payment_status);
        $this->assertSame('2026-11-29 12:00:00', $ticket->entry_at->format('Y-m-d H:i:s'));
        $this->assertNull($ticket->exit_at);
        $this->assertNull($ticket->total_fee);
        $this->assertNull($ticket->duration_minutes);
        $this->assertSame($this->employee->id, $ticket->employee_id);
        $this->assertSame($this->location->id, $ticket->location_id);
        $this->assertMatchesRegularExpression(TicketService::TOKEN_PATTERN, $ticket->qr_token);
        $this->assertSame(2, $this->nextNumber());

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'ticket.created',
            'user_id' => $this->employee->id,
            'subject_type' => 'parking_transaction',
            'subject_id' => $ticket->id,
        ]);
    }

    public function test_the_note_is_optional_and_blank_notes_become_null(): void
    {
        $plain = $this->parking->checkIn($this->employee, 'DD 1111 AA', 'motor');
        $blank = $this->parking->checkIn($this->employee, 'DD 2222 BB', 'motor', "   \n ");

        $this->assertNull($plain->fresh()->vehicle_note);
        $this->assertNull($blank->fresh()->vehicle_note);
    }

    public function test_different_plates_receive_sequential_numbers_and_unique_tokens(): void
    {
        $a = $this->parking->checkIn($this->employee, 'DD 1111 AA', 'motor');
        $b = $this->parking->checkIn($this->employee, 'DD 2222 BB', 'motor');
        $c = $this->parking->checkIn($this->employee, 'DD 3333 CC', 'motor');

        $this->assertSame(['PARK00001', 'PARK00002', 'PARK00003'], [$a->ticket_number, $b->ticket_number, $c->ticket_number]);
        $this->assertCount(3, array_unique([$a->qr_token, $b->qr_token, $c->qr_token]));
        $this->assertSame(4, $this->nextNumber());
    }

    public function test_the_rate_is_snapshotted_and_later_rate_changes_do_not_affect_the_ticket(): void
    {
        $first = $this->parking->checkIn($this->employee, 'DD 1111 AA', 'motor');
        $oldRate = ParkingRate::query()->where('vehicle_type', 'motor')->firstOrFail();

        // Tarif naik menjadi Rp7.000/jam.
        $oldRate->update(['is_active' => false, 'ended_at' => now()]);
        $newRate = $this->rate('motor', 7000, ['effective_from' => now()]);

        $second = $this->parking->checkIn($this->employee, 'DD 2222 BB', 'motor');

        $first = $first->fresh();
        $second = $second->fresh();

        $this->assertSame(5000, $first->rate_per_hour);
        $this->assertSame($oldRate->id, $first->parking_rate_id);

        $this->assertSame(7000, $second->rate_per_hour);
        $this->assertSame($newRate->id, $second->parking_rate_id);
    }

    public function test_every_rate_setting_is_copied_onto_the_ticket(): void
    {
        $this->rate('mobil', 10000, [
            'minimum_fee' => 12000,
            'grace_period_minutes' => 15,
            'rounding_minutes' => 30,
        ]);

        $ticket = $this->parking->checkIn($this->employee, 'DD 1111 AA', 'mobil')->fresh();

        $this->assertSame(10000, $ticket->rate_per_hour);
        $this->assertSame(12000, $ticket->minimum_fee);
        $this->assertSame(15, $ticket->grace_period_minutes);
        $this->assertSame(30, $ticket->rounding_minutes);
    }

    public function test_each_vehicle_type_uses_its_own_rate(): void
    {
        $this->rate('mobil', 10000);

        $motor = $this->parking->checkIn($this->employee, 'DD 1111 AA', 'motor');
        $mobil = $this->parking->checkIn($this->employee, 'DD 2222 BB', 'mobil');

        $this->assertSame(5000, $motor->rate_per_hour);
        $this->assertSame(10000, $mobil->rate_per_hour);
    }

    public function test_future_and_inactive_rates_are_not_used(): void
    {
        $this->rate('truk', 9000, ['effective_from' => now()->addDay()]);
        $this->rate('lainnya', 3000, ['is_active' => false]);

        foreach (['truk', 'lainnya'] as $type) {
            $errors = $this->errorsOf(fn () => $this->parking->checkIn($this->employee, 'DD 1111 AA', $type));

            $this->assertArrayHasKey('vehicle_type', $errors);
        }

        $this->assertSame(0, ParkingTransaction::query()->count());
    }

    public function test_a_missing_rate_is_refused_and_no_ticket_number_is_consumed(): void
    {
        $errors = $this->errorsOf(fn () => $this->parking->checkIn($this->employee, 'DD 1111 AA', 'truk'));

        $this->assertStringContainsString('belum diatur', $errors['vehicle_type'][0]);
        $this->assertSame(0, ParkingTransaction::query()->count());
        $this->assertSame(1, $this->nextNumber());
    }

    public function test_an_unknown_vehicle_type_is_refused(): void
    {
        $errors = $this->errorsOf(fn () => $this->parking->checkIn($this->employee, 'DD 1111 AA', 'pesawat'));

        $this->assertArrayHasKey('vehicle_type', $errors);
        $this->assertSame(1, $this->nextNumber());
    }

    public function test_a_plate_without_letters_or_digits_is_refused(): void
    {
        $errors = $this->errorsOf(fn () => $this->parking->checkIn($this->employee, ' - - ', 'motor'));

        $this->assertArrayHasKey('plate_number', $errors);
        $this->assertSame(1, $this->nextNumber());
    }

    public function test_a_plate_that_is_still_parked_is_refused_regardless_of_formatting(): void
    {
        $this->parking->checkIn($this->employee, 'DD 1234 AB', 'motor');

        foreach (['dd1234ab', 'DD-1234-AB', 'dd  1234   ab'] as $variant) {
            $errors = $this->errorsOf(fn () => $this->parking->checkIn($this->employee, $variant, 'mobil'));

            $this->assertStringContainsString('PARK00001', $errors['plate_number'][0]);
        }

        $this->assertSame(1, ParkingTransaction::query()->count());
        $this->assertSame(2, $this->nextNumber(), 'Percobaan yang ditolak tidak boleh memakai nomor karcis.');
    }

    public function test_a_duplicate_across_employees_is_refused_without_leaking_the_ticket_number(): void
    {
        $other = User::factory()->employee()->create();

        $this->parking->checkIn($other, 'DD 1234 AB', 'motor');

        $errors = $this->errorsOf(fn () => $this->parking->checkIn($this->employee, 'DD 1234 AB', 'motor'));

        $this->assertStringContainsString('petugas lain', $errors['plate_number'][0]);
        $this->assertStringNotContainsString('PARK00001', $errors['plate_number'][0]);
    }

    public function test_a_plate_can_enter_again_after_its_ticket_is_completed_or_cancelled(): void
    {
        $first = $this->parking->checkIn($this->employee, 'DD 1234 AB', 'motor');
        $first->update(['ticket_status' => ParkingTransaction::STATUS_COMPLETED, 'exit_at' => now()]);

        $second = $this->parking->checkIn($this->employee, 'DD 1234 AB', 'motor');
        $second->update(['ticket_status' => ParkingTransaction::STATUS_CANCELLED]);

        $third = $this->parking->checkIn($this->employee, 'DD 1234 AB', 'motor');

        $this->assertSame(['PARK00001', 'PARK00002', 'PARK00003'], [
            $first->ticket_number, $second->ticket_number, $third->ticket_number,
        ]);
        $this->assertSame(1, ParkingTransaction::query()->active()->count());
    }

    public function test_a_refused_check_in_leaves_no_trace(): void
    {
        $this->parking->checkIn($this->employee, 'DD 1234 AB', 'motor');

        $this->errorsOf(fn () => $this->parking->checkIn($this->employee, 'DD 1234 AB', 'motor'));

        $this->assertSame(1, ParkingTransaction::query()->count());
        $this->assertSame(1, ActivityLog::query()->where('action', 'ticket.created')->count());
        $this->assertSame(2, $this->nextNumber());
    }

    public function test_the_active_plate_database_violation_is_recognised(): void
    {
        $this->manualTicket();

        try {
            $this->manualTicket([
                'ticket_number' => 'MAN00002',
                'qr_token' => app(TicketService::class)->generateQrToken(),
            ]);
            $this->fail('Karcis aktif ganda seharusnya ditolak database.');
        } catch (QueryException $e) {
            $this->assertTrue($this->parking->isActivePlateViolation($e));
        }

        try {
            // Plat berbeda, tetapi nomor karcis sama: pelanggaran lain, bukan active_plate_key.
            $this->manualTicket(['plate_number' => 'DD 8888 ZZ']);
            $this->fail('Nomor karcis ganda seharusnya ditolak database.');
        } catch (QueryException $e) {
            $this->assertFalse($this->parking->isActivePlateViolation($e));
        }
    }
}
