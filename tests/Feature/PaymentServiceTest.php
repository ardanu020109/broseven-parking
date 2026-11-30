<?php

namespace Tests\Feature;

use App\Exceptions\PaymentException;
use App\Models\ParkingLocation;
use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\ParkingService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    private PaymentService $payments;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->payments = app(PaymentService::class);
        $this->employee = User::factory()->employee()->create(['name' => 'Andi']);

        ParkingLocation::create(['name' => 'Lokasi Uji', 'address' => 'Jl. Uji No. 1']);

        TicketSequence::create(['name' => 'ticket', 'prefix' => 'PARK', 'digits' => 5, 'next_number' => 1]);
        TicketSequence::create(['name' => 'payment', 'prefix' => 'TRX', 'digits' => 6, 'next_number' => 1]);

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

    private function parked(string $plate = 'DD 1111 AA', string $type = 'motor'): ParkingTransaction
    {
        return app(ParkingService::class)->checkIn($this->employee, $plate, $type);
    }

    private function nextPaymentNumber(): int
    {
        return (int) TicketSequence::query()->where('name', 'payment')->value('next_number');
    }

    private function failure(callable $fn): PaymentException
    {
        try {
            $fn();
        } catch (PaymentException $e) {
            return $e;
        }

        $this->fail('PaymentException seharusnya dilempar.');
    }

    /** @return array<string, array<int, string>> */
    private function validationErrors(callable $fn): array
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('ValidationException seharusnya dilempar.');
    }

    private function assertUntouched(ParkingTransaction $ticket): void
    {
        $this->assertSame(ParkingTransaction::STATUS_ACTIVE, $ticket->fresh()->ticket_status);
        $this->assertSame(ParkingTransaction::PAYMENT_UNPAID, $ticket->fresh()->payment_status);
        $this->assertNull($ticket->fresh()->exit_at);
        $this->assertSame(0, ParkingPayment::query()->count());
        $this->assertSame(1, $this->nextPaymentNumber(), 'Nomor pembayaran tidak boleh terpakai.');
    }

    public function test_a_cash_payment_completes_the_ticket_and_records_everything(): void
    {
        $ticket = $this->parked();
        $this->travel(210)->minutes(); // 15:30:00

        $payment = $this->payments->pay($this->employee, $ticket->id, 'cash', 20000, 50000)->fresh();
        $ticket = $ticket->fresh();

        $this->assertSame('TRX000001', $payment->payment_number);
        $this->assertSame('cash', $payment->method);
        $this->assertSame(20000, $payment->amount);
        $this->assertSame(50000, $payment->amount_received);
        $this->assertSame(30000, $payment->change_amount);
        $this->assertSame(210, $payment->duration_minutes);
        $this->assertSame('2026-11-29 15:30:00', $payment->paid_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->employee->id, $payment->employee_id);
        $this->assertSame($ticket->id, $payment->parking_transaction_id);

        $this->assertSame(ParkingTransaction::STATUS_COMPLETED, $ticket->ticket_status);
        $this->assertSame(ParkingTransaction::PAYMENT_PAID, $ticket->payment_status);
        $this->assertSame('2026-11-29 15:30:00', $ticket->exit_at->format('Y-m-d H:i:s'));
        $this->assertSame(210, $ticket->duration_minutes);
        $this->assertSame(20000, $ticket->total_fee);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'payment.paid',
            'user_id' => $this->employee->id,
            'subject_type' => 'parking_transaction',
            'subject_id' => $ticket->id,
        ]);

        $this->assertSame(2, $this->nextPaymentNumber());
    }

    public function test_exact_cash_gives_zero_change(): void
    {
        $ticket = $this->parked();
        $this->travel(30)->minutes();

        $payment = $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000);

        $this->assertSame(0, $payment->change_amount);
        $this->assertSame(5000, $payment->amount_received);
    }

    public function test_non_cash_methods_record_no_cash_figures(): void
    {
        $tickets = [
            $this->parked('DD 1111 AA'),
            $this->parked('DD 2222 BB'),
            $this->parked('DD 3333 CC'),
        ];

        $this->travel(60)->minutes();

        foreach (['qris', 'debit', 'other'] as $index => $method) {
            // Uang diterima dari klien diabaikan untuk metode non-tunai.
            $payment = $this->payments->pay($this->employee, $tickets[$index]->id, $method, 5000, 99999, 'Ref 123');

            $this->assertSame($method, $payment->method);
            $this->assertSame(5000, $payment->amount);
            $this->assertNull($payment->amount_received);
            $this->assertSame(0, $payment->change_amount);
            $this->assertSame('Ref 123', $payment->reference_note);
        }
    }

    public function test_the_other_method_requires_a_note(): void
    {
        $ticket = $this->parked();

        foreach ([null, '', "  \n "] as $note) {
            $errors = $this->validationErrors(fn () => $this->payments->pay($this->employee, $ticket->id, 'other', 5000, null, $note));

            $this->assertArrayHasKey('reference_note', $errors);
        }

        $this->assertUntouched($ticket);
    }

    public function test_an_unknown_method_is_refused(): void
    {
        $ticket = $this->parked();

        $errors = $this->validationErrors(fn () => $this->payments->pay($this->employee, $ticket->id, 'bitcoin', 5000, 5000));

        $this->assertArrayHasKey('method', $errors);
        $this->assertUntouched($ticket);
    }

    public function test_a_stay_within_the_grace_period_exits_for_free_as_cash(): void
    {
        $this->rate('mobil', 10000, ['grace_period_minutes' => 15]);
        $ticket = $this->parked('DD 1111 AA', 'mobil');
        $this->travel(10)->minutes();

        $payment = $this->payments->pay($this->employee, $ticket->id, 'cash', 0)->fresh();

        $this->assertSame(0, $payment->amount);
        $this->assertSame(0, $payment->amount_received);
        $this->assertSame(0, $payment->change_amount);
        $this->assertSame(10, $payment->duration_minutes);
        $this->assertSame(ParkingTransaction::STATUS_COMPLETED, $ticket->fresh()->ticket_status);
        $this->assertSame(0, $ticket->fresh()->total_fee);

        $this->assertDatabaseHas('activity_logs', ['action' => 'payment.paid']);
        $this->assertStringContainsString('tanpa biaya', \App\Models\ActivityLog::query()->latest('id')->value('description'));
    }

    public function test_a_free_exit_cannot_be_recorded_with_a_non_cash_method(): void
    {
        $this->rate('mobil', 10000, ['grace_period_minutes' => 15]);
        $ticket = $this->parked('DD 1111 AA', 'mobil');
        $this->travel(10)->minutes();

        $errors = $this->validationErrors(fn () => $this->payments->pay($this->employee, $ticket->id, 'qris', 0));

        $this->assertArrayHasKey('method', $errors);
        $this->assertUntouched($ticket);
    }

    public function test_the_fee_is_calculated_from_the_snapshot_not_the_current_rate(): void
    {
        $ticket = $this->parked(); // snapshot Rp5.000/jam

        ParkingRate::query()->where('vehicle_type', 'motor')->update(['is_active' => false, 'ended_at' => now()]);
        $this->rate('motor', 7000, ['effective_from' => now()]);

        $this->travel(210)->minutes();

        // Tarif yang berlaku sekarang (Rp28.000) tidak boleh dipakai.
        $e = $this->failure(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 28000, 30000));

        $this->assertSame('fee_changed', $e->errorCode());
        $this->assertSame(20000, $e->extra()['fee']['total_fee']);

        $payment = $this->payments->pay($this->employee, $ticket->id, 'cash', 20000, 20000);

        $this->assertSame(20000, $payment->amount);
    }

    public function test_minimum_fee_and_rounding_come_from_the_snapshot(): void
    {
        $this->rate('mobil', 10000, ['minimum_fee' => 15000, 'rounding_minutes' => 30]);
        $ticket = $this->parked('DD 1111 AA', 'mobil');
        $this->travel(20)->minutes(); // satu satuan 30 menit = Rp5.000, di bawah minimum

        $payment = $this->payments->pay($this->employee, $ticket->id, 'cash', 15000, 20000);

        $this->assertSame(15000, $payment->amount);
        $this->assertSame(5000, $payment->change_amount);
    }

    public function test_a_changed_fee_is_refused_with_the_new_quote_and_nothing_changes(): void
    {
        $ticket = $this->parked();
        $this->travel(30)->minutes();   // kasir melihat Rp5.000
        $this->travel(40)->minutes();   // 70 menit kemudian: Rp10.000

        $e = $this->failure(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000));

        $this->assertSame('fee_changed', $e->errorCode());
        $this->assertSame(409, $e->getStatusCode());
        $this->assertSame(10000, $e->extra()['fee']['total_fee']);
        $this->assertSame(70, $e->extra()['fee']['duration_minutes']);
        $this->assertUntouched($ticket);

        $payment = $this->payments->pay($this->employee, $ticket->id, 'cash', 10000, 10000);

        $this->assertSame(10000, $payment->amount);
    }

    public function test_cash_must_cover_the_total(): void
    {
        $ticket = $this->parked();

        $short = $this->validationErrors(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 4999));
        $missing = $this->validationErrors(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, null));

        $this->assertStringContainsString('kurang', $short['amount_received'][0]);
        $this->assertArrayHasKey('amount_received', $missing);
        $this->assertUntouched($ticket);

        $this->assertSame(0, $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000)->change_amount);
    }

    public function test_a_paid_ticket_cannot_be_paid_again(): void
    {
        $ticket = $this->parked();
        $first = $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000);

        $e = $this->failure(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000));

        $this->assertSame('already_used', $e->errorCode());
        $this->assertSame(409, $e->getStatusCode());
        $this->assertSame($first->id, $e->extra()['payment_id']);
        $this->assertSame(1, ParkingPayment::query()->count());
        $this->assertSame(2, $this->nextPaymentNumber());
    }

    public function test_a_cancelled_ticket_cannot_be_paid(): void
    {
        $ticket = $this->parked();
        $ticket->update([
            'ticket_status' => ParkingTransaction::STATUS_CANCELLED,
            'payment_status' => ParkingTransaction::PAYMENT_CANCELLED,
        ]);

        $e = $this->failure(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000));

        $this->assertSame('cancelled', $e->errorCode());
        $this->assertSame(0, ParkingPayment::query()->count());
    }

    public function test_an_inconsistent_ticket_is_refused(): void
    {
        $ticket = $this->parked();
        $ticket->update(['payment_status' => ParkingTransaction::PAYMENT_PAID]);

        $e = $this->failure(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000));

        $this->assertSame('invalid_state', $e->errorCode());
        $this->assertSame(0, ParkingPayment::query()->count());
    }

    public function test_other_employees_tickets_and_unknown_ids_are_not_found(): void
    {
        $ticket = $this->parked();
        $other = User::factory()->employee()->create();

        foreach ([[$other, $ticket->id], [$this->employee, 999999]] as [$user, $id]) {
            $e = $this->failure(fn () => $this->payments->pay($user, $id, 'cash', 5000, 5000));

            $this->assertSame('ticket_not_found', $e->errorCode());
            $this->assertSame(404, $e->getStatusCode());
        }

        $this->assertUntouched($ticket);
    }

    public function test_failed_attempts_do_not_consume_payment_numbers(): void
    {
        $ticket = $this->parked();

        $this->failure(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 4000, 5000));
        $this->validationErrors(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 100));

        $payment = $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000);

        $this->assertSame('TRX000001', $payment->payment_number);
    }

    public function test_payment_numbers_are_sequential_and_taken_numbers_are_skipped(): void
    {
        $a = $this->parked('DD 1111 AA');
        $b = $this->parked('DD 2222 BB');
        $c = $this->parked('DD 3333 CC');

        $first = $this->payments->pay($this->employee, $a->id, 'cash', 5000, 5000);

        // TRX000002 sudah dipakai oleh pembayaran lain.
        ParkingPayment::create([
            'payment_number' => 'TRX000002',
            'parking_transaction_id' => $b->id,
            'employee_id' => $this->employee->id,
            'method' => 'cash',
            'amount' => 5000,
            'amount_received' => 5000,
            'change_amount' => 0,
            'duration_minutes' => 0,
            'paid_at' => now(),
        ]);
        $b->update(['ticket_status' => ParkingTransaction::STATUS_COMPLETED, 'payment_status' => ParkingTransaction::PAYMENT_PAID]);

        $third = $this->payments->pay($this->employee, $c->id, 'cash', 5000, 5000);

        $this->assertSame('TRX000001', $first->payment_number);
        $this->assertSame('TRX000003', $third->payment_number);
    }

    public function test_the_unique_constraint_is_the_last_line_of_defence(): void
    {
        $ticket = $this->parked();

        // Data janggal: sudah ada pembayaran, tetapi karcis masih tercatat aktif.
        ParkingPayment::create([
            'payment_number' => 'TRX000099',
            'parking_transaction_id' => $ticket->id,
            'employee_id' => $this->employee->id,
            'method' => 'cash',
            'amount' => 5000,
            'amount_received' => 5000,
            'change_amount' => 0,
            'duration_minutes' => 0,
            'paid_at' => now(),
        ]);

        $e = $this->failure(fn () => $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000));

        $this->assertSame('already_used', $e->errorCode());
        $this->assertSame(409, $e->getStatusCode());
        $this->assertSame(ParkingTransaction::STATUS_ACTIVE, $ticket->fresh()->ticket_status);
        $this->assertSame(1, ParkingPayment::query()->count());
        $this->assertSame(1, $this->nextPaymentNumber());
    }

    public function test_a_plate_can_enter_again_after_its_ticket_is_paid(): void
    {
        $ticket = $this->parked('DD 1234 AB');
        $this->payments->pay($this->employee, $ticket->id, 'cash', 5000, 5000);

        $again = $this->parked('DD 1234 AB');

        $this->assertSame('PARK00002', $again->ticket_number);
        $this->assertSame(1, ParkingTransaction::query()->active()->count());
    }

    public function test_the_payment_detail_describes_the_bill(): void
    {
        $ticket = $this->parked('DD 1111 AA');
        $this->travel(210)->minutes();

        $payment = $this->payments->pay($this->employee, $ticket->id, 'cash', 20000, 50000);
        $detail = $this->payments->presentPayment($payment->fresh());

        $this->assertSame('TRX000001', $detail['payment_number']);
        $this->assertSame('paid', $detail['status']);
        $this->assertSame('Tunai', $detail['method_label']);
        $this->assertSame(20000, $detail['amount']);
        $this->assertSame(30000, $detail['change_amount']);
        $this->assertFalse($detail['is_free']);
        $this->assertSame('Andi', $detail['employee_name']);
        $this->assertSame('PARK00001', $detail['ticket']['ticket_number']);
        $this->assertSame('completed', $detail['ticket']['ticket_status']);
        $this->assertSame('Lokasi Uji', $detail['ticket']['location']['name']);

        // Rincian dihitung ulang dari snapshot dan harus sama dengan tagihan.
        $this->assertSame(20000, $detail['fee']['total_fee']);
        $this->assertSame(210, $detail['fee']['duration_minutes']);
        $this->assertSame(240, $detail['fee']['billable_minutes']);
        $this->assertTrue(Carbon::parse($detail['fee']['entry_at'])->equalTo(Carbon::parse('2026-11-29 12:00:00')));
        $this->assertTrue(Carbon::parse($detail['fee']['exit_at'])->equalTo(Carbon::parse('2026-11-29 15:30:00')));
    }
}
