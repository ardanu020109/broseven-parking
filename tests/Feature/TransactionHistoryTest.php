<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TransactionHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const EMPLOYEE_URL = '/api/employee/transactions';

    private const ADMIN_URL = '/api/admin/transactions';

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
    }

    private function ticket(
        User $employee,
        string $number,
        string $plate,
        string $type,
        string $entryAt,
        string $state = 'active',
        ?int $fee = null
    ): ParkingTransaction {
        $completed = $state === 'completed';
        $cancelled = $state === 'cancelled';
        $exitAt = $completed ? Carbon::parse($entryAt)->addHour() : null;

        $ticket = ParkingTransaction::create([
            'ticket_number' => $number,
            'qr_token' => bin2hex(random_bytes(24)),
            'employee_id' => $employee->id,
            'plate_number' => $plate,
            'vehicle_type' => $type,
            'entry_at' => $entryAt,
            'exit_at' => $exitAt,
            'ticket_status' => $state,
            'payment_status' => $completed ? 'paid' : ($cancelled ? 'cancelled' : 'unpaid'),
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'duration_minutes' => $completed ? 60 : null,
            'total_fee' => $completed ? ($fee ?? 5000) : null,
        ]);

        if ($completed) {
            ParkingPayment::create([
                'payment_number' => 'TRX' . substr($number, 4),
                'parking_transaction_id' => $ticket->id,
                'employee_id' => $employee->id,
                'method' => 'cash',
                'amount' => $fee ?? 5000,
                'amount_received' => $fee ?? 5000,
                'change_amount' => 0,
                'duration_minutes' => 60,
                'paid_at' => $exitAt,
            ]);
        }

        return $ticket;
    }

    /** @return array<string, mixed> */
    private function scenario(): array
    {
        $andi = User::factory()->employee()->create(['name' => 'Andi']);
        $sari = User::factory()->employee()->create(['name' => 'Sari']);

        return [
            'andi' => $andi,
            'sari' => $sari,
            'a1' => $this->ticket($andi, 'PARK00001', 'DD 1111 AA', 'motor', '2026-11-29 08:00:00', 'completed', 10000),
            'a2' => $this->ticket($andi, 'PARK00002', 'DD 2222 BB', 'mobil', '2026-11-29 09:00:00', 'active'),
            'a3' => $this->ticket($andi, 'PARK00003', 'DD 3333 CC', 'motor', '2026-11-28 09:00:00', 'completed', 5000),
            'a4' => $this->ticket($andi, 'PARK00004', 'DD 4444 DD', 'motor', '2026-11-27 09:00:00', 'cancelled'),
            's1' => $this->ticket($sari, 'PARK00005', 'DP 5555 EE', 'motor', '2026-11-29 11:00:00', 'completed', 7000),
            's2' => $this->ticket($sari, 'PARK00006', 'DW 6666 FF', 'truk', '2026-11-20 10:00:00', 'active'),
        ];
    }

    /** @return array<int, int> */
    private function ids(TestResponse $response): array
    {
        return collect($response->json('items'))->pluck('id')->all();
    }

    private function list(User $user, array $query = [], string $url = self::EMPLOYEE_URL): TestResponse
    {
        return $this->actingAs($user)->getJson($url . ($query ? '?' . http_build_query($query) : ''));
    }

    /* ---------- Akses ---------- */

    public function test_access_is_limited_by_role(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create();

        $this->getJson(self::EMPLOYEE_URL)->assertUnauthorized();
        $this->getJson(self::ADMIN_URL)->assertUnauthorized();

        $this->actingAs($admin)->getJson(self::EMPLOYEE_URL)->assertForbidden();
        $this->actingAs($admin)->getJson(self::EMPLOYEE_URL . '/1')->assertForbidden();
        $this->actingAs($andi)->getJson(self::ADMIN_URL)->assertForbidden();
        $this->actingAs($andi)->getJson(self::ADMIN_URL . '/1')->assertForbidden();
    }

    public function test_a_deactivated_employee_with_a_live_session_is_blocked(): void
    {
        $inactive = User::factory()->employee()->inactive()->create();

        $this->actingAs($inactive)->getJson(self::EMPLOYEE_URL)
            ->assertForbidden()
            ->assertJsonPath('code', 'account_inactive');
    }

    /* ---------- Daftar ---------- */

    public function test_an_employee_only_sees_their_own_transactions_newest_first(): void
    {
        $d = $this->scenario();

        $response = $this->list($d['andi'])
            ->assertOk()
            ->assertJsonPath('scope', 'own')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('employees', []);

        $this->assertSame([$d['a2']->id, $d['a1']->id, $d['a3']->id, $d['a4']->id], $this->ids($response));

        $content = $response->getContent();

        foreach (['s1', 's2'] as $other) {
            $this->assertStringNotContainsString($d[$other]->ticket_number, $content);
        }

        $this->assertStringNotContainsString('Sari', $content);
    }

    public function test_the_list_never_exposes_qr_data(): void
    {
        $d = $this->scenario();

        $content = $this->list($d['andi'])->assertOk()->getContent();

        $this->assertStringNotContainsString('qr_', $content);
        $this->assertStringNotContainsString('BS7:', $content);
        $this->assertStringNotContainsString($d['a1']->qr_token, $content);
    }

    public function test_row_fields_describe_each_transaction(): void
    {
        $d = $this->scenario();

        $rows = collect($this->list($d['andi'])->assertOk()->json('items'))->keyBy('id');

        $a1 = $rows[$d['a1']->id];
        $this->assertSame('PARK00001', $a1['ticket_number']);
        $this->assertSame('DD 1111 AA', $a1['plate_number']);
        $this->assertSame('Motor', $a1['vehicle_type_label']);
        $this->assertSame('completed', $a1['ticket_status']);
        $this->assertSame('paid', $a1['payment_status']);
        $this->assertSame(60, $a1['duration_minutes']);
        $this->assertFalse($a1['duration_is_live']);
        $this->assertSame(10000, $a1['total_fee']);
        $this->assertSame('Andi', $a1['employee']['name']);
        $this->assertTrue($a1['is_mine']);
        $this->assertSame('TRX00001', $a1['payment']['payment_number']);
        $this->assertSame('Tunai', $a1['payment']['method_label']);

        $a2 = $rows[$d['a2']->id];
        $this->assertSame(180, $a2['duration_minutes']);
        $this->assertTrue($a2['duration_is_live']);
        $this->assertNull($a2['total_fee']);
        $this->assertNull($a2['payment']);
        $this->assertNull($a2['exit_at']);

        $a4 = $rows[$d['a4']->id];
        $this->assertNull($a4['duration_minutes']);
        $this->assertNull($a4['total_fee']);
        $this->assertSame('cancelled', $a4['ticket_status']);
    }

    public function test_an_employee_with_special_access_sees_everyones_transactions(): void
    {
        $d = $this->scenario();
        $rudi = User::factory()->employee()->withAllTransactionAccess()->create(['name' => 'Rudi']);

        $response = $this->list($rudi)
            ->assertOk()
            ->assertJsonPath('scope', 'all')
            ->assertJsonPath('meta.total', 6);

        $this->assertSame(
            [$d['s1']->id, $d['a2']->id, $d['a1']->id, $d['a3']->id, $d['a4']->id, $d['s2']->id],
            $this->ids($response)
        );

        $this->assertSame(['Andi', 'Sari'], collect($response->json('employees'))->pluck('name')->all());
        $this->assertSame([false], collect($response->json('items'))->pluck('is_mine')->unique()->all());
    }

    public function test_the_super_admin_sees_everything_through_the_admin_endpoint(): void
    {
        $d = $this->scenario();
        $admin = User::factory()->superAdmin()->create();

        $response = $this->list($admin, [], self::ADMIN_URL)
            ->assertOk()
            ->assertJsonPath('scope', 'all')
            ->assertJsonPath('meta.total', 6);

        $this->assertCount(6, $this->ids($response));
        $this->assertCount(2, $response->json('employees'));
    }

    public function test_the_summary_covers_the_whole_filtered_result(): void
    {
        $d = $this->scenario();
        $rudi = User::factory()->employee()->withAllTransactionAccess()->create();

        $this->list($d['andi'], ['per_page' => 10])->assertOk()
            ->assertJsonPath('summary.total', 4)
            ->assertJsonPath('summary.active', 1)
            ->assertJsonPath('summary.completed', 2)
            ->assertJsonPath('summary.cancelled', 1)
            ->assertJsonPath('summary.revenue', 15000);

        $this->list($rudi)->assertOk()
            ->assertJsonPath('summary.total', 6)
            ->assertJsonPath('summary.active', 2)
            ->assertJsonPath('summary.completed', 3)
            ->assertJsonPath('summary.cancelled', 1)
            ->assertJsonPath('summary.revenue', 22000);

        // Ringkasan mengikuti filter, bukan hanya halaman yang tampil.
        $this->list($rudi, ['vehicle_type' => 'motor', 'per_page' => 10])->assertOk()
            ->assertJsonPath('summary.total', 4)
            ->assertJsonPath('summary.revenue', 22000);
    }

    public function test_an_empty_history_returns_zeros(): void
    {
        $andi = User::factory()->employee()->create();

        $this->list($andi)->assertOk()
            ->assertJsonPath('items', [])
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('summary.total', 0)
            ->assertJsonPath('summary.revenue', 0);
    }

    /* ---------- Filter ---------- */

    public function test_search_matches_ticket_numbers_and_plates_in_any_format(): void
    {
        $d = $this->scenario();

        $this->assertSame([$d['a2']->id], $this->ids($this->list($d['andi'], ['search' => 'PARK00002'])));
        $this->assertSame([$d['a3']->id], $this->ids($this->list($d['andi'], ['search' => 'dd 3333'])));
        $this->assertSame([$d['a3']->id], $this->ids($this->list($d['andi'], ['search' => 'DD3333CC'])));
        $this->assertCount(4, $this->ids($this->list($d['andi'], ['search' => 'PARK'])));
        $this->assertSame([], $this->ids($this->list($d['andi'], ['search' => 'tidak-ada'])));
    }

    public function test_status_and_vehicle_type_filters(): void
    {
        $d = $this->scenario();
        $andi = $d['andi'];

        $this->assertSame([$d['a1']->id, $d['a3']->id], $this->ids($this->list($andi, ['ticket_status' => 'completed'])));
        $this->assertSame([$d['a4']->id], $this->ids($this->list($andi, ['ticket_status' => 'cancelled'])));
        $this->assertSame([$d['a2']->id], $this->ids($this->list($andi, ['ticket_status' => 'active'])));

        $this->assertSame([$d['a1']->id, $d['a3']->id], $this->ids($this->list($andi, ['payment_status' => 'paid'])));
        $this->assertSame([$d['a2']->id], $this->ids($this->list($andi, ['payment_status' => 'unpaid'])));
        $this->assertSame([$d['a4']->id], $this->ids($this->list($andi, ['payment_status' => 'cancelled'])));

        $this->assertSame([$d['a2']->id], $this->ids($this->list($andi, ['vehicle_type' => 'mobil'])));
        $this->assertSame([$d['a1']->id, $d['a3']->id, $d['a4']->id], $this->ids($this->list($andi, ['vehicle_type' => 'motor'])));
    }

    public function test_date_filters_use_the_entry_date_inclusively(): void
    {
        $d = $this->scenario();
        $andi = $d['andi'];

        $this->assertSame([$d['a3']->id], $this->ids($this->list($andi, ['date_from' => '2026-11-28', 'date_to' => '2026-11-28'])));
        $this->assertSame([$d['a2']->id, $d['a1']->id], $this->ids($this->list($andi, ['date_from' => '2026-11-29'])));
        $this->assertSame([$d['a4']->id], $this->ids($this->list($andi, ['date_to' => '2026-11-27'])));

        // Gabungan beberapa filter.
        $this->assertSame(
            [$d['a1']->id],
            $this->ids($this->list($andi, ['vehicle_type' => 'motor', 'ticket_status' => 'completed', 'date_from' => '2026-11-29']))
        );
    }

    public function test_date_boundaries_include_the_first_and_last_second_of_the_day(): void
    {
        $andi = User::factory()->employee()->create();

        $lastSecond = $this->ticket($andi, 'PARK00010', 'DD 1010 AA', 'motor', '2026-11-28 23:59:59');
        $firstSecond = $this->ticket($andi, 'PARK00011', 'DD 1011 AA', 'motor', '2026-11-29 00:00:00');
        $dayBefore = $this->ticket($andi, 'PARK00012', 'DD 1012 AA', 'motor', '2026-11-27 23:59:59');

        $this->assertSame([$lastSecond->id], $this->ids($this->list($andi, ['date_from' => '2026-11-28', 'date_to' => '2026-11-28'])));
        $this->assertSame([$firstSecond->id], $this->ids($this->list($andi, ['date_from' => '2026-11-29', 'date_to' => '2026-11-29'])));
        $this->assertSame([$dayBefore->id], $this->ids($this->list($andi, ['date_to' => '2026-11-27'])));
    }

    public function test_the_employee_filter_works_only_within_what_the_viewer_may_see(): void
    {
        $d = $this->scenario();
        $rudi = User::factory()->employee()->withAllTransactionAccess()->create();

        $this->assertSame([$d['s1']->id, $d['s2']->id], $this->ids($this->list($rudi, ['employee_id' => $d['sari']->id])));

        // Karyawan biasa tidak bisa memakai filter petugas untuk mengintip karyawan lain.
        $other = $this->list($d['andi'], ['employee_id' => $d['sari']->id])->assertOk();

        $this->assertSame([], $this->ids($other));
        $this->assertSame(0, $other->json('meta.total'));
        $this->assertCount(4, $this->ids($this->list($d['andi'], ['employee_id' => $d['andi']->id])));
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $andi = User::factory()->employee()->create();

        $cases = [
            'pencarian terlalu panjang' => [['search' => str_repeat('a', 51)], 'search'],
            'tanggal awal salah format' => [['date_from' => '29/11/2026'], 'date_from'],
            'tanggal akhir salah format' => [['date_to' => '2026-13-45'], 'date_to'],
            'tanggal tidak ada' => [['date_from' => '2026-02-31'], 'date_from'],
            'rentang terbalik' => [['date_from' => '2026-11-29', 'date_to' => '2026-11-01'], 'date_to'],
            'status karcis tidak dikenal' => [['ticket_status' => 'selesai'], 'ticket_status'],
            'status pembayaran tidak dikenal' => [['payment_status' => 'lunas'], 'payment_status'],
            'jenis tidak dikenal' => [['vehicle_type' => 'pesawat'], 'vehicle_type'],
            'petugas bukan angka' => [['employee_id' => 'abc'], 'employee_id'],
            'per halaman tidak diizinkan' => [['per_page' => 7], 'per_page'],
            'halaman nol' => [['page' => 0], 'page'],
        ];

        foreach ($cases as $label => [$query, $field]) {
            $response = $this->list($andi, $query);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }
    }

    public function test_pagination(): void
    {
        $andi = User::factory()->employee()->create();

        foreach (range(1, 12) as $i) {
            $this->ticket($andi, sprintf('PARK%05d', 100 + $i), sprintf('DD %04d AA', 2000 + $i), 'motor', sprintf('2026-11-29 %02d:00:00', $i - 1));
        }

        $this->list($andi)->assertOk()
            ->assertJsonCount(10, 'items')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 10)
            ->assertJsonPath('summary.total', 12);

        $this->list($andi, ['page' => 2])->assertOk()
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('meta.from', 11)
            ->assertJsonPath('meta.to', 12);

        $this->list($andi, ['per_page' => 25])->assertOk()
            ->assertJsonCount(12, 'items')
            ->assertJsonPath('meta.last_page', 1);

        $this->list($andi, ['page' => 5])->assertOk()
            ->assertJsonCount(0, 'items')
            ->assertJsonPath('meta.current_page', 5)
            ->assertJsonPath('meta.last_page', 2);
    }

    /* ---------- Detail ---------- */

    public function test_the_detail_of_a_completed_transaction_explains_the_bill(): void
    {
        $d = $this->scenario();

        $response = $this->actingAs($d['andi'])->getJson(self::EMPLOYEE_URL . '/' . $d['a3']->id)
            ->assertOk()
            ->assertJsonPath('transaction.ticket_number', 'PARK00003')
            ->assertJsonPath('transaction.is_mine', true)
            ->assertJsonPath('transaction.employee.name', 'Andi')
            ->assertJsonPath('transaction.rate.per_hour', 5000)
            ->assertJsonPath('transaction.fee_is_estimate', false)
            ->assertJsonPath('transaction.fee.total_fee', 5000)
            ->assertJsonPath('transaction.fee.billable_minutes', 60)
            ->assertJsonPath('transaction.payment_detail.payment_number', 'TRX00003')
            ->assertJsonPath('transaction.payment_detail.method_label', 'Tunai')
            ->assertJsonPath('transaction.payment_detail.amount', 5000)
            ->assertJsonPath('transaction.cancellation', null)
            ->assertJsonPath('transaction.prints.ticket', 0)
            ->assertJsonPath('transaction.prints.receipt', 0);

        $this->assertStringNotContainsString('qr_', $response->getContent());
        $this->assertStringNotContainsString($d['a3']->qr_token, $response->getContent());
    }

    public function test_the_detail_of_an_active_transaction_is_a_live_estimate(): void
    {
        $d = $this->scenario();

        $this->actingAs($d['andi'])->getJson(self::EMPLOYEE_URL . '/' . $d['a2']->id)
            ->assertOk()
            ->assertJsonPath('transaction.fee_is_estimate', true)
            ->assertJsonPath('transaction.fee.duration_minutes', 180)
            ->assertJsonPath('transaction.fee.total_fee', 15000)
            ->assertJsonPath('transaction.payment_detail', null);
    }

    public function test_the_detail_of_a_cancelled_transaction_shows_the_cancellation(): void
    {
        $d = $this->scenario();

        $d['a4']->update([
            'cancelled_at' => '2026-11-27 09:05:00',
            'cancelled_by' => $d['andi']->id,
            'cancel_reason' => 'Salah input',
        ]);

        $this->actingAs($d['andi'])->getJson(self::EMPLOYEE_URL . '/' . $d['a4']->id)
            ->assertOk()
            ->assertJsonPath('transaction.fee', null)
            ->assertJsonPath('transaction.payment_detail', null)
            ->assertJsonPath('transaction.cancellation.cancelled_by', 'Andi')
            ->assertJsonPath('transaction.cancellation.reason', 'Salah input');
    }

    public function test_the_detail_reports_how_often_it_was_printed(): void
    {
        $d = $this->scenario();
        $prints = '/api/employee/prints';

        $paymentId = $d['a3']->payment()->value('id');

        $this->actingAs($d['andi'])->postJson($prints, ['type' => 'ticket', 'id' => $d['a3']->id, 'paper' => '58'])->assertCreated();
        $this->actingAs($d['andi'])->postJson($prints, ['type' => 'ticket', 'id' => $d['a3']->id, 'paper' => '58'])->assertCreated();
        $this->actingAs($d['andi'])->postJson($prints, ['type' => 'receipt', 'id' => $paymentId, 'paper' => '80'])->assertCreated();

        $this->assertSame(3, ActivityLog::query()->whereIn('action', ['ticket.printed', 'receipt.printed'])->count());

        $this->actingAs($d['andi'])->getJson(self::EMPLOYEE_URL . '/' . $d['a3']->id)
            ->assertOk()
            ->assertJsonPath('transaction.prints.ticket', 2)
            ->assertJsonPath('transaction.prints.receipt', 1);
    }

    public function test_the_detail_of_other_employees_transactions_follows_the_access_rules(): void
    {
        $d = $this->scenario();
        $rudi = User::factory()->employee()->withAllTransactionAccess()->create();
        $admin = User::factory()->superAdmin()->create();
        $url = self::EMPLOYEE_URL . '/' . $d['a1']->id;

        // Karyawan biasa: tidak ditemukan.
        $this->actingAs($d['sari'])->getJson($url)
            ->assertNotFound()
            ->assertJsonPath('message', 'Transaksi tidak ditemukan.');

        // Hak khusus: boleh melihat, tetapi bukan miliknya sehingga tidak boleh mencetak ulang.
        $this->actingAs($rudi)->getJson($url)
            ->assertOk()
            ->assertJsonPath('transaction.is_mine', false)
            ->assertJsonPath('transaction.employee.name', 'Andi');

        $this->actingAs($rudi)->postJson('/api/employee/prints', ['type' => 'ticket', 'id' => $d['a1']->id, 'paper' => '58'])->assertNotFound();
        $this->actingAs($rudi)->getJson('/api/employee/tickets/' . $d['a1']->id)->assertNotFound();

        // Super admin lewat endpoint admin.
        $this->actingAs($admin)->getJson(self::ADMIN_URL . '/' . $d['a1']->id)
            ->assertOk()
            ->assertJsonPath('transaction.ticket_number', 'PARK00001')
            ->assertJsonPath('transaction.is_mine', false);

        $this->actingAs($d['andi'])->getJson(self::EMPLOYEE_URL . '/999999')->assertNotFound();
        $this->actingAs($d['andi'])->getJson(self::EMPLOYEE_URL . '/abc')->assertNotFound();
    }
}
