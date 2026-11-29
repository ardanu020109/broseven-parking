<?php

namespace Tests\Feature;

use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class TicketServiceTest extends TestCase
{
    use RefreshDatabase;

    private TicketService $service;

    private ?User $employee = null;

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(TicketService::class);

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

    private function next(): string
    {
        return DB::transaction(fn () => $this->service->nextTicketNumber());
    }

    private function issue(string $number): ParkingTransaction
    {
        $this->employee ??= User::factory()->employee()->create();

        return ParkingTransaction::create([
            'ticket_number' => $number,
            'qr_token' => $this->service->generateQrToken(),
            'employee_id' => $this->employee->id,
            'plate_number' => sprintf('DD %04d AB', ++$this->counter),
            'vehicle_type' => 'motor',
            'entry_at' => now(),
            'rate_per_hour' => 5000,
        ]);
    }

    /* ---------- Nomor karcis ---------- */

    public function test_numbers_are_sequential_and_padded(): void
    {
        $this->assertSame('PARK00001', $this->next());
        $this->assertSame('PARK00002', $this->next());
        $this->assertSame('PARK00003', $this->next());
        $this->assertSame(4, $this->sequence()->next_number);
    }

    public function test_numbers_follow_a_custom_format(): void
    {
        $this->sequence()->update(['prefix' => 'TKT', 'digits' => 3, 'next_number' => 7]);

        $this->assertSame('TKT007', $this->next());
        $this->assertSame('TKT008', $this->next());
    }

    public function test_number_grows_beyond_the_configured_digits_instead_of_repeating(): void
    {
        $this->sequence()->update(['digits' => 3, 'next_number' => 999]);

        $this->assertSame('PARK999', $this->next());
        $this->assertSame('PARK1000', $this->next());
    }

    public function test_issuing_a_number_outside_a_transaction_is_refused(): void
    {
        // Menutup transaksi pembungkus test agar kondisi "tanpa transaksi" terjadi.
        DB::rollBack();

        $this->expectException(LogicException::class);

        $this->service->nextTicketNumber();
    }

    public function test_a_rolled_back_transaction_does_not_consume_a_number(): void
    {
        try {
            DB::transaction(function () {
                $this->service->nextTicketNumber();

                throw new RuntimeException('Penyimpanan karcis gagal.');
            });
        } catch (RuntimeException) {
            // diharapkan
        }

        $this->assertSame('PARK00001', $this->next());
        $this->assertSame(2, $this->sequence()->next_number);
    }

    public function test_numbers_that_are_already_taken_are_skipped(): void
    {
        $this->issue('PARK00002');

        [$first, $second] = DB::transaction(fn () => [
            $this->service->nextTicketNumber(),
            $this->service->nextTicketNumber(),
        ]);

        $this->assertSame('PARK00001', $first);
        $this->assertSame('PARK00003', $second);
        $this->assertSame(4, $this->sequence()->next_number);
    }

    public function test_the_missing_counter_row_is_created_on_demand(): void
    {
        TicketSequence::query()->delete();

        $this->assertSame('PARK00001', $this->next());
        $this->assertSame(2, $this->sequence()->next_number);
    }

    /* ---------- Token dan isi QR ---------- */

    public function test_tokens_are_random_unique_and_well_formed(): void
    {
        $tokens = [];

        for ($i = 0; $i < 500; $i++) {
            $token = $this->service->generateQrToken();

            $this->assertMatchesRegularExpression(TicketService::TOKEN_PATTERN, $token);
            $tokens[$token] = true;
        }

        $this->assertCount(500, $tokens);
    }

    public function test_qr_payload_round_trip_and_rejection_of_bad_input(): void
    {
        $token = $this->service->generateQrToken();
        $payload = $this->service->qrPayload($token);

        $this->assertSame('BS7:' . $token, $payload);
        $this->assertSame($token, $this->service->extractToken($payload));
        $this->assertSame($token, $this->service->extractToken("  {$payload}\n"));
        $this->assertSame($token, $this->service->extractToken($token));
        $this->assertSame($token, $this->service->extractToken('bs7:' . strtoupper($token)));

        $bad = [
            null,
            '',
            '   ',
            'BS7:',
            'DD 1234 AB',
            'PARK00001',
            'BS7:' . substr($token, 0, 47),
            'BS7:' . $token . '0',
            'BS7:' . str_repeat('z', 48),
            'BS7:BS7:' . $token,
            'https://example.test/' . $token,
        ];

        foreach ($bad as $value) {
            $this->assertNull($this->service->extractToken($value), 'Seharusnya ditolak: ' . var_export($value, true));
        }
    }

    public function test_the_qr_payload_never_contains_the_plate_or_ticket_number(): void
    {
        $ticket = $this->issue('PARK00001');

        $payload = $this->service->qrPayload($ticket->qr_token);

        $this->assertStringNotContainsString('PARK00001', $payload);
        $this->assertStringNotContainsString('DD', $payload);
        $this->assertStringNotContainsString((string) $ticket->id, str_replace($ticket->qr_token, '', $payload));
    }

    /* ---------- Format nomor ---------- */

    public function test_highest_used_number_only_considers_the_given_prefix(): void
    {
        $this->issue('PARK00003');
        $this->issue('PARK00010');
        $this->issue('OTHER00099');
        $this->issue('PARK1X');

        $this->assertSame(10, $this->service->highestUsedNumber('PARK'));
        $this->assertSame(99, $this->service->highestUsedNumber('OTHER'));
        $this->assertSame(0, $this->service->highestUsedNumber('ZZZ'));
    }

    public function test_update_format_changes_the_sequence_and_writes_an_audit_log(): void
    {
        $user = User::factory()->employee()->create();

        $sequence = $this->service->updateFormat($user, 'TKT', 4, 25);

        $this->assertSame('TKT', $sequence->prefix);
        $this->assertSame(4, $sequence->digits);
        $this->assertSame(25, $sequence->next_number);
        $this->assertSame($user->id, $sequence->updated_by);
        $this->assertSame('TKT0025', $this->next());

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'ticket.format_updated',
            'user_id' => $user->id,
        ]);
    }

    public function test_update_format_refuses_a_number_that_was_already_used(): void
    {
        $user = User::factory()->employee()->create();
        $this->issue('PARK00010');

        try {
            $this->service->updateFormat($user, 'PARK', 5, 10);
            $this->fail('Seharusnya ditolak karena PARK00010 sudah terbit.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('minimal 11', $e->errors()['next_number'][0]);
        }

        $this->assertSame(1, $this->sequence()->next_number, 'Penghitung tidak boleh berubah saat ditolak.');

        $this->service->updateFormat($user, 'PARK', 5, 11);
        $this->assertSame('PARK00011', $this->next());
    }

    public function test_update_format_allows_a_low_number_for_a_fresh_prefix(): void
    {
        $user = User::factory()->employee()->create();
        $this->issue('PARK00010');

        $this->service->updateFormat($user, 'NEW', 5, 1);

        $this->assertSame('NEW00001', $this->next());
    }

    public function test_format_summary_reports_examples_capacity_and_last_issued(): void
    {
        $this->assertNull($this->service->format()['last_issued']);

        $this->issue('PARK00007');

        $format = $this->service->format();

        $this->assertSame('PARK', $format['prefix']);
        $this->assertSame(5, $format['digits']);
        $this->assertSame(1, $format['next_number']);
        $this->assertSame('PARK00001', $format['next_ticket_number']);
        $this->assertSame(['PARK00001', 'PARK00002', 'PARK00003'], $format['examples']);
        $this->assertSame(99999, $format['capacity']);
        $this->assertSame('PARK00007', $format['last_issued']);
    }
}
