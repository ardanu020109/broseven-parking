<?php

namespace Tests\Feature;

use App\Models\ParkingTransaction;
use App\Services\ParkingFeeService;
use Carbon\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

class ParkingFeeServiceTest extends TestCase
{
    private ParkingFeeService $fees;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fees = new ParkingFeeService();
    }

    private function total(int $rate, int $min, int $grace, int $rounding, int $minutes): int
    {
        return $this->fees->forDuration($rate, $min, $grace, $rounding, $minutes)['total_fee'];
    }

    public function test_the_examples_from_the_specification(): void
    {
        // Tarif Rp5.000/jam, pembulatan ke atas per jam, minimum satu jam.
        $this->assertSame(5000, $this->total(5000, 5000, 0, 60, 60));    // 1 jam
        $this->assertSame(10000, $this->total(5000, 5000, 0, 60, 120));  // 2 jam
        $this->assertSame(20000, $this->total(5000, 5000, 0, 60, 210)); // 3 jam 30 menit
    }

    public function test_the_calculation_table(): void
    {
        // [tarif/jam, minimum, toleransi, pembulatan, durasi (menit), hasil yang diharapkan]
        $cases = [
            // Bawaan: Rp5.000/jam, minimum Rp5.000, tanpa toleransi, pembulatan per jam.
            [5000, 5000, 0, 60, 0, 5000],
            [5000, 5000, 0, 60, 1, 5000],
            [5000, 5000, 0, 60, 59, 5000],
            [5000, 5000, 0, 60, 60, 5000],
            [5000, 5000, 0, 60, 61, 10000],
            [5000, 5000, 0, 60, 119, 10000],
            [5000, 5000, 0, 60, 120, 10000],
            [5000, 5000, 0, 60, 121, 15000],
            [5000, 5000, 0, 60, 210, 20000],
            [5000, 5000, 0, 60, 1440, 120000],

            // Tarif minimum lebih tinggi dari hasil hitung.
            [5000, 8000, 0, 60, 60, 8000],
            [5000, 8000, 0, 60, 90, 10000],
            [5000, 8000, 0, 60, 120, 10000],
            [5000, 0, 0, 60, 1, 5000],

            // Toleransi: gratis jika durasi tidak melebihi toleransi, tidak dikurangkan dari durasi.
            [5000, 5000, 15, 60, 0, 0],
            [5000, 5000, 15, 60, 15, 0],
            [5000, 5000, 15, 60, 16, 5000],
            [5000, 5000, 15, 60, 60, 5000],
            [5000, 5000, 15, 60, 75, 10000],

            // Pembulatan per 30 menit.
            [5000, 0, 0, 30, 1, 2500],
            [5000, 0, 0, 30, 30, 2500],
            [5000, 0, 0, 30, 31, 5000],
            [5000, 0, 0, 30, 90, 7500],
            [5000, 5000, 0, 30, 1, 5000],

            // Pembulatan per 15 menit.
            [7000, 0, 0, 15, 15, 1750],
            [7000, 0, 0, 15, 16, 3500],

            // Pembulatan ke rupiah utuh (selalu ke atas).
            [7000, 0, 0, 1, 1, 117],
            [7000, 0, 0, 1, 60, 7000],
            [5000, 0, 0, 5, 5, 417],
            [5000, 0, 0, 10, 10, 834],
        ];

        foreach ($cases as [$rate, $min, $grace, $rounding, $minutes, $expected]) {
            $this->assertSame(
                $expected,
                $this->total($rate, $min, $grace, $rounding, $minutes),
                "tarif {$rate}, minimum {$min}, toleransi {$grace}, pembulatan {$rounding}, durasi {$minutes} menit"
            );
        }
    }

    public function test_a_negative_duration_is_treated_as_zero(): void
    {
        $result = $this->fees->forDuration(5000, 5000, 0, 60, -5);

        $this->assertSame(0, $result['duration_minutes']);
        $this->assertSame(5000, $result['total_fee']);
    }

    public function test_the_result_explains_how_the_fee_was_calculated(): void
    {
        $result = $this->fees->forDuration(5000, 5000, 15, 60, 210);

        $this->assertSame(210, $result['duration_minutes']);
        $this->assertFalse($result['is_free']);
        $this->assertSame(4, $result['billable_units']);
        $this->assertSame(240, $result['billable_minutes']);
        $this->assertSame(20000, $result['calculated_fee']);
        $this->assertFalse($result['minimum_applied']);
        $this->assertFalse($result['capped']);
        $this->assertSame(20000, $result['total_fee']);

        $minimum = $this->fees->forDuration(5000, 8000, 0, 60, 30);
        $this->assertTrue($minimum['minimum_applied']);
        $this->assertSame(5000, $minimum['calculated_fee']);
        $this->assertSame(8000, $minimum['total_fee']);
    }

    public function test_a_stay_within_the_grace_period_is_free(): void
    {
        $result = $this->fees->forDuration(5000, 5000, 15, 60, 10);

        $this->assertTrue($result['is_free']);
        $this->assertSame(0, $result['billable_units']);
        $this->assertSame(0, $result['billable_minutes']);
        $this->assertSame(0, $result['calculated_fee']);
        $this->assertFalse($result['minimum_applied']);
        $this->assertSame(0, $result['total_fee']);
    }

    public function test_zero_grace_period_means_there_is_no_free_window(): void
    {
        $this->assertFalse($this->fees->forDuration(5000, 5000, 0, 60, 0)['is_free']);
        $this->assertTrue($this->fees->forDuration(5000, 5000, 1, 60, 0)['is_free']);
    }

    public function test_the_total_is_capped_at_the_database_column_limit(): void
    {
        $result = $this->fees->forDuration(1000000, 0, 0, 60, 300000);

        $this->assertTrue($result['capped']);
        $this->assertSame(ParkingFeeService::MAX_FEE, $result['total_fee']);
        $this->assertGreaterThan(ParkingFeeService::MAX_FEE, $result['calculated_fee']);

        $this->assertFalse($this->fees->forDuration(5000, 5000, 0, 60, 210)['capped']);
    }

    public function test_invalid_parameters_are_refused(): void
    {
        foreach ([
            [-1, 0, 0, 60],
            [5000, -1, 0, 60],
            [5000, 0, -1, 60],
            [5000, 0, 0, 0],
            [5000, 0, 0, -30],
        ] as [$rate, $min, $grace, $rounding]) {
            try {
                $this->fees->forDuration($rate, $min, $grace, $rounding, 60);
                $this->fail("Seharusnya ditolak: {$rate}, {$min}, {$grace}, {$rounding}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_duration_is_counted_in_whole_minutes(): void
    {
        $entry = Carbon::parse('2026-11-29 12:00:00');

        $this->assertSame(60, $this->fees->durationMinutes($entry, Carbon::parse('2026-11-29 13:00:00')));
        $this->assertSame(60, $this->fees->durationMinutes($entry, Carbon::parse('2026-11-29 13:00:59')));
        $this->assertSame(0, $this->fees->durationMinutes($entry, Carbon::parse('2026-11-29 12:00:59')));
        $this->assertSame(0, $this->fees->durationMinutes($entry, Carbon::parse('2026-11-29 11:00:00')));
        $this->assertSame(1560, $this->fees->durationMinutes($entry, Carbon::parse('2026-11-30 14:00:00')));
    }

    public function test_a_ticket_is_charged_from_its_own_snapshot_rate(): void
    {
        $entry = Carbon::parse('2026-11-29 09:00:00');
        $exit = Carbon::parse('2026-11-29 12:30:00'); // 3 jam 30 menit

        $old = (new ParkingTransaction())->forceFill([
            'entry_at' => $entry,
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
        ]);

        $new = (new ParkingTransaction())->forceFill([
            'entry_at' => $entry,
            'rate_per_hour' => 7000,
            'minimum_fee' => 7000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
        ]);

        $oldResult = $this->fees->forTransaction($old, $exit);
        $newResult = $this->fees->forTransaction($new, $exit);

        $this->assertSame(210, $oldResult['duration_minutes']);
        $this->assertSame(20000, $oldResult['total_fee']);
        $this->assertSame(28000, $newResult['total_fee']);

        $this->assertTrue(Carbon::parse($oldResult['entry_at'])->equalTo($entry));
        $this->assertTrue(Carbon::parse($oldResult['exit_at'])->equalTo($exit));
    }

    public function test_a_ticket_without_rounding_defaults_to_per_hour_and_exit_defaults_to_now(): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $ticket = (new ParkingTransaction())->forceFill([
            'entry_at' => Carbon::parse('2026-11-29 09:00:00'),
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
        ]);

        $result = $this->fees->forTransaction($ticket);

        $this->assertSame(60, $result['rounding_minutes']);
        $this->assertSame(180, $result['duration_minutes']);
        $this->assertSame(15000, $result['total_fee']);
    }

    public function test_previews_return_one_result_per_duration(): void
    {
        $results = $this->fees->previews(5000, 5000, 0, 60, [60, 120, 210]);

        $this->assertSame([5000, 10000, 20000], array_column($results, 'total_fee'));
        $this->assertSame([60, 120, 210], array_column($results, 'duration_minutes'));
    }
}
