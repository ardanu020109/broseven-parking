<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Notifications\NewEmployeeRegistered;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/users';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan: Minggu, 29/11/2026 12:00:00 (WITA).
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->admin = User::factory()->superAdmin()->create(['name' => 'Admin Utama', 'phone' => '081200000000']);
    }

    private function call(string $method, string $url, array $data = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->json($method, $url, $data);
    }

    private function url(User $user, string $suffix = ''): string
    {
        return self::URL . '/' . $user->id . $suffix;
    }

    private function addSession(User $user, string $id): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'x',
            'last_activity' => time(),
        ]);
    }

    private function sessionCount(User $user): int
    {
        return DB::table('sessions')->where('user_id', $user->id)->count();
    }

    /** @return array<string, User> */
    private function fixtures(): array
    {
        $make = fn (string $state, array $attrs) => match ($state) {
            'pending' => User::factory()->employee()->pending()->create($attrs),
            'rejected' => User::factory()->employee()->rejected()->create($attrs),
            'inactive' => User::factory()->employee()->inactive()->create($attrs),
            default => User::factory()->employee()->create($attrs),
        };

        return [
            'andi' => $make('active', ['name' => 'Andi Pratama', 'email' => 'andi@example.test', 'phone' => '081355500001', 'created_at' => '2026-11-01 08:00:00']),
            'sari' => $make('active', ['name' => 'Sari Wulandari', 'email' => 'sari@example.test', 'phone' => '081355500002', 'created_at' => '2026-11-02 08:00:00']),
            'budi' => $make('pending', ['name' => 'Budi Santoso', 'email' => 'budi@example.test', 'phone' => '081355500003', 'created_at' => '2026-11-10 08:00:00']),
            'citra' => $make('pending', ['name' => 'Citra Lestari', 'email' => 'citra@example.test', 'phone' => '081355500004', 'created_at' => '2026-11-20 08:00:00']),
            'dewi' => $make('rejected', ['name' => 'Dewi Anggraini', 'email' => 'dewi@example.test', 'phone' => '081355500005', 'created_at' => '2026-11-05 08:00:00']),
            'eko' => $make('inactive', ['name' => 'Eko Prasetyo', 'email' => 'eko@example.test', 'phone' => '081355500006', 'created_at' => '2026-11-03 08:00:00']),
        ];
    }

    /* ---------- Akses ---------- */

    public function test_only_super_admins_can_use_the_endpoints(): void
    {
        $target = User::factory()->employee()->pending()->create();
        $employee = User::factory()->employee()->create();

        $endpoints = [
            ['GET', self::URL, []],
            ['GET', $this->url($target), []],
            ['PATCH', $this->url($target), ['name' => 'Nama Baru', 'email' => 'baru@example.test']],
            ['POST', $this->url($target, '/approve'), []],
            ['POST', $this->url($target, '/reject'), []],
            ['POST', $this->url($target, '/activate'), []],
            ['POST', $this->url($target, '/deactivate'), []],
            ['PUT', $this->url($target, '/transaction-access'), ['enabled' => true]],
            ['POST', $this->url($target, '/reset-password'), []],
            ['GET', '/api/admin/activities', []],
        ];

        foreach ($endpoints as [$method, $url, $data]) {
            $this->json($method, $url, $data)->assertUnauthorized();
            $this->actingAs($employee)->json($method, $url, $data)->assertForbidden()->assertJsonPath('code', 'forbidden');
        }

        $this->assertSame(User::STATUS_PENDING, $target->fresh()->status);
    }

    /* ---------- Daftar ---------- */

    public function test_the_list_puts_pending_accounts_first_and_reports_counts(): void
    {
        $d = $this->fixtures();

        $response = $this->call('GET', self::URL)
            ->assertOk()
            ->assertJsonPath('meta.total', 7)
            ->assertJsonPath('counts.all', 7)
            ->assertJsonPath('counts.pending', 2)
            ->assertJsonPath('counts.active', 3)
            ->assertJsonPath('counts.rejected', 1)
            ->assertJsonPath('counts.inactive', 1);

        $this->assertSame(
            [$d['citra']->id, $d['budi']->id, $this->admin->id, $d['dewi']->id, $d['eko']->id, $d['sari']->id, $d['andi']->id],
            collect($response->json('items'))->pluck('id')->all()
        );
    }

    public function test_rows_describe_the_account_and_never_expose_secrets(): void
    {
        $d = $this->fixtures();

        $response = $this->call('GET', self::URL)->assertOk();
        $rows = collect($response->json('items'))->keyBy('id');

        $andi = $rows[$d['andi']->id];
        $this->assertSame('Andi Pratama', $andi['name']);
        $this->assertSame('andi@example.test', $andi['email']);
        $this->assertSame('Karyawan', $andi['role_label']);
        $this->assertSame('active', $andi['status']);
        $this->assertFalse($andi['special_access']);
        $this->assertFalse($andi['sees_all']);
        $this->assertFalse($andi['is_self']);

        $this->assertTrue($rows[$this->admin->id]['is_self']);
        $this->assertTrue($rows[$this->admin->id]['sees_all']);

        $content = $response->getContent();

        foreach (['password', 'remember_token', 'last_login_ip'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }

    public function test_filters_and_search(): void
    {
        $d = $this->fixtures();

        $ids = fn (array $query) => collect($this->call('GET', self::URL . '?' . http_build_query($query))->assertOk()->json('items'))->pluck('id')->all();

        $this->assertSame([$d['andi']->id], $ids(['search' => 'andi']));
        $this->assertSame([$d['sari']->id], $ids(['search' => 'sari@example']));
        $this->assertSame([$d['budi']->id], $ids(['search' => '081355500003']));
        $this->assertSame([], $ids(['search' => 'tidak-ada']));

        $this->assertSame([$this->admin->id], $ids(['role' => 'super_admin']));
        $this->assertCount(6, $ids(['role' => 'employee']));

        $this->assertSame([$d['citra']->id, $d['budi']->id], $ids(['status' => 'pending']));
        $this->assertSame([$d['dewi']->id], $ids(['status' => 'rejected']));
        $this->assertSame([$d['eko']->id], $ids(['status' => 'inactive']));

        $this->assertSame([$d['budi']->id], $ids(['status' => 'pending', 'search' => 'budi']));
    }

    public function test_filter_parameters_are_validated(): void
    {
        $cases = [
            'pencarian terlalu panjang' => [['search' => str_repeat('a', 51)], 'search'],
            'role tidak dikenal' => [['role' => 'owner'], 'role'],
            'status tidak dikenal' => [['status' => 'banned'], 'status'],
            'per halaman tidak diizinkan' => [['per_page' => 7], 'per_page'],
            'halaman nol' => [['page' => 0], 'page'],
        ];

        foreach ($cases as $label => [$query, $field]) {
            $response = $this->call('GET', self::URL . '?' . http_build_query($query));

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }
    }

    public function test_pagination(): void
    {
        User::factory()->employee()->count(14)->create();

        $this->call('GET', self::URL)->assertOk()
            ->assertJsonCount(10, 'items')
            ->assertJsonPath('meta.total', 15)
            ->assertJsonPath('meta.last_page', 2);

        $this->call('GET', self::URL . '?page=2')->assertOk()->assertJsonCount(5, 'items');
        $this->call('GET', self::URL . '?per_page=25')->assertOk()->assertJsonCount(15, 'items');
    }

    /* ---------- Detail ---------- */

    public function test_the_detail_includes_stats_and_recent_activities(): void
    {
        $d = $this->fixtures();
        $andi = $d['andi'];

        $ticket = ParkingTransaction::create([
            'ticket_number' => 'PARK00001',
            'qr_token' => bin2hex(random_bytes(24)),
            'employee_id' => $andi->id,
            'plate_number' => 'DD 1111 AA',
            'vehicle_type' => 'motor',
            'entry_at' => '2026-11-29 08:00:00',
            'exit_at' => '2026-11-29 09:00:00',
            'ticket_status' => 'completed',
            'payment_status' => 'paid',
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'duration_minutes' => 60,
            'total_fee' => 5000,
        ]);

        ParkingPayment::create([
            'payment_number' => 'TRX000001',
            'parking_transaction_id' => $ticket->id,
            'employee_id' => $andi->id,
            'method' => 'cash',
            'amount' => 5000,
            'amount_received' => 5000,
            'change_amount' => 0,
            'duration_minutes' => 60,
            'paid_at' => '2026-11-29 09:00:00',
        ]);

        ActivityLog::record('ticket.created', 'Karcis PARK00001 diterbitkan', $ticket, [], $andi);

        $response = $this->call('GET', $this->url($andi))
            ->assertOk()
            ->assertJsonPath('user.id', $andi->id)
            ->assertJsonPath('user.stats.tickets_total', 1)
            ->assertJsonPath('user.stats.tickets_active', 0)
            ->assertJsonPath('user.stats.payments_count', 1)
            ->assertJsonPath('user.stats.revenue_total', 5000)
            ->assertJsonPath('user.recent_activities.0.action', 'ticket.created')
            ->assertJsonPath('user.recent_activities.0.label', 'Karcis diterbitkan')
            ->assertJsonPath('user.recent_activities.0.category', 'parking');

        $this->assertStringNotContainsString('"password"', $response->getContent());

        $this->call('GET', self::URL . '/999999')->assertNotFound()->assertJsonPath('code', 'user_not_found');
        $this->call('GET', self::URL . '/abc')->assertNotFound();
    }

    /* ---------- Setujui dan tolak ---------- */

    public function test_approving_a_registration(): void
    {
        $pending = User::factory()->employee()->pending()->create(['name' => 'Budi', 'email' => 'budi@example.test']);
        $this->admin->notify(new NewEmployeeRegistered($pending));
        $this->assertSame(1, $this->admin->unreadNotifications()->count());

        $this->call('POST', $this->url($pending, '/approve'))
            ->assertOk()
            ->assertJsonPath('user.status', 'active')
            ->assertJsonPath('user.approved_by', 'Admin Utama');

        $fresh = $pending->fresh();

        $this->assertSame(User::STATUS_ACTIVE, $fresh->status);
        $this->assertSame($this->admin->id, $fresh->approved_by);
        $this->assertSame('2026-11-29 12:00:00', $fresh->approved_at->format('Y-m-d H:i:s'));
        $this->assertSame(0, $this->admin->unreadNotifications()->count(), 'Notifikasi registrasi ditandai terbaca.');

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'user.approved',
            'user_id' => $this->admin->id,
            'subject_type' => 'user',
            'subject_id' => $pending->id,
        ]);

        // Setelah disetujui, karyawan bisa login.
        $this->postJson('/api/auth/login', ['email' => 'budi@example.test', 'password' => 'password'])->assertOk();
    }

    public function test_only_pending_accounts_can_be_approved_or_rejected(): void
    {
        $d = $this->fixtures();

        foreach (['andi', 'dewi', 'eko'] as $key) {
            $this->call('POST', $this->url($d[$key], '/approve'))->assertStatus(409)->assertJsonPath('code', 'invalid_state');
            $this->call('POST', $this->url($d[$key], '/reject'))->assertStatus(409)->assertJsonPath('code', 'invalid_state');
        }

        $this->assertSame('active', $d['andi']->fresh()->status);
        $this->assertSame('rejected', $d['dewi']->fresh()->status);
    }

    public function test_rejecting_a_registration_with_a_reason(): void
    {
        $pending = User::factory()->employee()->pending()->create(['email' => 'budi@example.test']);

        $this->call('POST', $this->url($pending, '/reject'), ['reason' => '  Data tidak lengkap  '])
            ->assertOk()
            ->assertJsonPath('user.status', 'rejected')
            ->assertJsonPath('user.rejection_reason', 'Data tidak lengkap');

        $this->assertDatabaseHas('activity_logs', ['action' => 'user.rejected', 'subject_id' => $pending->id]);

        $this->postJson('/api/auth/login', ['email' => 'budi@example.test', 'password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('code', 'account_rejected')
            ->assertJsonPath('reason', 'Data tidak lengkap');
    }

    public function test_the_rejection_reason_is_optional_and_limited(): void
    {
        $a = User::factory()->employee()->pending()->create();
        $b = User::factory()->employee()->pending()->create();

        $this->call('POST', $this->url($a, '/reject'))->assertOk()->assertJsonPath('user.rejection_reason', null);

        $this->call('POST', $this->url($b, '/reject'), ['reason' => str_repeat('a', 501)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->assertSame('pending', $b->fresh()->status);
    }

    /* ---------- Aktifkan dan nonaktifkan ---------- */

    public function test_activating_inactive_and_rejected_accounts(): void
    {
        $d = $this->fixtures();

        $this->call('POST', $this->url($d['eko'], '/activate'))->assertOk()->assertJsonPath('user.status', 'active');
        $this->call('POST', $this->url($d['dewi'], '/activate'))->assertOk()->assertJsonPath('user.status', 'active');

        $this->assertNull($d['dewi']->fresh()->rejection_reason);
        $this->assertNotNull($d['dewi']->fresh()->approved_at);
        $this->assertSame(2, ActivityLog::query()->where('action', 'user.activated')->count());
    }

    public function test_pending_and_active_accounts_cannot_be_activated(): void
    {
        $d = $this->fixtures();

        $this->call('POST', $this->url($d['budi'], '/activate'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'invalid_state');

        $this->call('POST', $this->url($d['andi'], '/activate'))->assertStatus(409);

        $this->assertSame('pending', $d['budi']->fresh()->status);
    }

    public function test_deactivating_an_account_ends_its_sessions_and_blocks_login(): void
    {
        $andi = User::factory()->employee()->create(['email' => 'andi@example.test']);
        $this->addSession($andi, 'session-andi');
        $previousToken = $andi->remember_token;

        $this->call('POST', $this->url($andi, '/deactivate'))
            ->assertOk()
            ->assertJsonPath('user.status', 'inactive');

        $this->assertSame(0, $this->sessionCount($andi));
        $this->assertNotSame($previousToken, $andi->fresh()->remember_token);
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.deactivated', 'subject_id' => $andi->id]);

        $this->postJson('/api/auth/login', ['email' => 'andi@example.test', 'password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('code', 'account_inactive');
    }

    public function test_an_admin_cannot_deactivate_themselves_but_can_deactivate_another_admin(): void
    {
        $this->call('POST', $this->url($this->admin, '/deactivate'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'self_action');

        $this->assertSame('active', $this->admin->fresh()->status);

        $other = User::factory()->superAdmin()->create();

        $this->call('POST', $this->url($other, '/deactivate'))->assertOk()->assertJsonPath('user.status', 'inactive');
    }

    public function test_only_active_accounts_can_be_deactivated(): void
    {
        $d = $this->fixtures();

        foreach (['budi', 'dewi', 'eko'] as $key) {
            $this->call('POST', $this->url($d[$key], '/deactivate'))->assertStatus(409)->assertJsonPath('code', 'invalid_state');
        }
    }

    /* ---------- Ubah data ---------- */

    public function test_updating_profile_data_is_cleaned_and_logged(): void
    {
        $d = $this->fixtures();

        $this->call('PATCH', $this->url($d['andi']), [
            'name' => '  Andi   Saputra ',
            'email' => 'ANDI.BARU@Example.TEST',
            'phone' => '0813-5550-0099',
        ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Andi Saputra')
            ->assertJsonPath('user.email', 'andi.baru@example.test')
            ->assertJsonPath('user.phone', '081355500099');

        $log = ActivityLog::query()->where('action', 'user.updated')->latest('id')->firstOrFail();

        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame(['name', 'email', 'phone'], array_keys($log->properties['changed']));
    }

    public function test_unchanged_data_writes_no_log_and_the_phone_may_be_cleared(): void
    {
        $d = $this->fixtures();
        $andi = $d['andi'];

        $this->call('PATCH', $this->url($andi), ['name' => $andi->name, 'email' => $andi->email, 'phone' => $andi->phone])->assertOk();
        $this->assertSame(0, ActivityLog::query()->where('action', 'user.updated')->count());

        $this->call('PATCH', $this->url($andi), ['name' => $andi->name, 'email' => $andi->email, 'phone' => ''])
            ->assertOk()
            ->assertJsonPath('user.phone', null);
    }

    public function test_update_validation(): void
    {
        $d = $this->fixtures();
        $andi = $d['andi'];

        $cases = [
            'nama terlalu pendek' => [['name' => 'Al'], 'name'],
            'email salah format' => [['email' => 'bukan-email'], 'email'],
            'email sudah dipakai' => [['email' => 'sari@example.test'], 'email'],
            'email sudah dipakai (huruf besar)' => [['email' => 'SARI@example.test'], 'email'],
            'telepon tidak valid' => [['phone' => '12345'], 'phone'],
            'role tidak dikenal' => [['role' => 'owner'], 'role'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->call('PATCH', $this->url($andi), array_merge(
                ['name' => 'Andi Pratama', 'email' => 'andi@example.test', 'phone' => '081355500001'],
                $override
            ));

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        // Email sendiri boleh dipertahankan.
        $this->call('PATCH', $this->url($andi), ['name' => 'Andi Baru', 'email' => 'andi@example.test'])->assertOk();
    }

    public function test_status_and_other_protected_columns_cannot_be_changed_through_update(): void
    {
        $pending = User::factory()->employee()->pending()->create(['name' => 'Budi Santoso', 'email' => 'budi@example.test']);
        $oldPassword = $pending->password;

        $this->call('PATCH', $this->url($pending), [
            'name' => 'Budi Baru',
            'email' => 'budi@example.test',
            'status' => 'active',
            'password' => 'HackedPass123',
            'can_view_all_transactions' => true,
            'approved_by' => $this->admin->id,
        ])->assertOk();

        $fresh = $pending->fresh();

        $this->assertSame('Budi Baru', $fresh->name);
        $this->assertSame('pending', $fresh->status);
        $this->assertSame($oldPassword, $fresh->password);
        $this->assertFalse($fresh->can_view_all_transactions);
        $this->assertNull($fresh->approved_by);
    }

    public function test_changing_a_role(): void
    {
        $d = $this->fixtures();
        $andi = $d['andi'];
        $this->addSession($andi, 'session-andi');

        $base = ['name' => 'Andi Pratama', 'email' => 'andi@example.test'];

        $this->call('PATCH', $this->url($andi), $base + ['role' => 'super_admin'])
            ->assertOk()
            ->assertJsonPath('user.role', 'super_admin');

        $this->assertSame('super_admin', $andi->fresh()->role);
        $this->assertSame(0, $this->sessionCount($andi), 'Perubahan role mengakhiri sesi.');
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.role_changed', 'subject_id' => $andi->id]);

        // Kembali menjadi karyawan oleh admin utama.
        $this->call('PATCH', $this->url($andi), $base + ['role' => 'employee'])->assertOk()->assertJsonPath('user.role', 'employee');
    }

    public function test_role_changes_are_refused_for_self_and_for_inactive_accounts(): void
    {
        $d = $this->fixtures();

        $this->call('PATCH', $this->url($this->admin), ['name' => 'Admin Utama', 'email' => $this->admin->email, 'role' => 'employee'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'self_action');

        $this->assertSame('super_admin', $this->admin->fresh()->role);

        $this->call('PATCH', $this->url($d['eko']), ['name' => 'Eko Prasetyo', 'email' => 'eko@example.test', 'role' => 'super_admin'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'invalid_state');

        // Mengubah data diri sendiri tanpa mengubah role tetap boleh.
        $this->call('PATCH', $this->url($this->admin), ['name' => 'Admin Baru', 'email' => $this->admin->email, 'role' => 'super_admin'])->assertOk();
    }

    /* ---------- Hak akses khusus ---------- */

    public function test_special_access_lets_an_employee_see_everyones_transactions(): void
    {
        $d = $this->fixtures();
        $sari = $d['sari'];

        $this->actingAs($sari)->getJson('/api/employee/transactions')->assertOk()->assertJsonPath('scope', 'own');

        $this->call('PUT', $this->url($sari, '/transaction-access'), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('user.special_access', true)
            ->assertJsonPath('user.sees_all', true);

        $this->assertDatabaseHas('activity_logs', ['action' => 'user.access_granted', 'subject_id' => $sari->id]);
        $this->actingAs($sari)->getJson('/api/employee/transactions')->assertOk()->assertJsonPath('scope', 'all');

        $this->call('PUT', $this->url($sari, '/transaction-access'), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('user.special_access', false);

        $this->assertDatabaseHas('activity_logs', ['action' => 'user.access_revoked', 'subject_id' => $sari->id]);
        $this->actingAs($sari)->getJson('/api/employee/transactions')->assertOk()->assertJsonPath('scope', 'own');
    }

    public function test_special_access_is_idempotent_and_only_for_employees(): void
    {
        $d = $this->fixtures();

        $this->call('PUT', $this->url($d['sari'], '/transaction-access'), ['enabled' => false])->assertOk();
        $this->assertSame(0, ActivityLog::query()->where('action', 'like', 'user.access_%')->count());

        $this->call('PUT', $this->url($this->admin, '/transaction-access'), ['enabled' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', 'invalid_state');

        $this->call('PUT', $this->url($d['sari'], '/transaction-access'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['enabled']);

        $this->call('PUT', $this->url($d['sari'], '/transaction-access'), ['enabled' => 'mungkin'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['enabled']);
    }

    /* ---------- Reset password ---------- */

    public function test_resetting_a_password_returns_a_one_time_password_and_ends_all_sessions(): void
    {
        $andi = User::factory()->employee()->create(['email' => 'andi@example.test']);
        $this->addSession($andi, 'session-1');
        $this->addSession($andi, 'session-2');
        $previousToken = $andi->remember_token;

        $response = $this->call('POST', $this->url($andi, '/reset-password'))
            ->assertOk()
            ->assertJsonPath('user.id', $andi->id);

        $password = $response->json('temporary_password');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{12}$/', $password);
        $this->assertMatchesRegularExpression('/[a-z]/', $password);
        $this->assertMatchesRegularExpression('/[A-Z]/', $password);
        $this->assertMatchesRegularExpression('/[0-9]/', $password);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $fresh = $andi->fresh();

        $this->assertTrue(Hash::check($password, $fresh->password));
        $this->assertFalse(Hash::check('password', $fresh->password));
        $this->assertNotSame($previousToken, $fresh->remember_token);
        $this->assertSame(0, $this->sessionCount($andi));

        // Password tidak pernah masuk log.
        $log = ActivityLog::query()->where('action', 'user.password_reset')->firstOrFail();

        $this->assertSame($andi->id, $log->subject_id);
        $this->assertStringNotContainsString($password, json_encode($log->toArray()));

        $this->postJson('/api/auth/login', ['email' => 'andi@example.test', 'password' => 'password'])->assertUnprocessable();
        $this->postJson('/api/auth/login', ['email' => 'andi@example.test', 'password' => $password])->assertOk();
    }

    public function test_password_resets_follow_the_safety_rules(): void
    {
        $d = $this->fixtures();

        $this->call('POST', $this->url($this->admin, '/reset-password'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'self_action');

        foreach (['budi', 'dewi'] as $key) {
            $this->call('POST', $this->url($d[$key], '/reset-password'))->assertStatus(409)->assertJsonPath('code', 'invalid_state');
        }

        // Akun nonaktif boleh direset (misalnya sebelum diaktifkan kembali).
        $this->call('POST', $this->url($d['eko'], '/reset-password'))->assertOk();
    }

    public function test_generated_passwords_are_strong_and_unique(): void
    {
        $service = app(\App\Services\UserManagementService::class);
        $seen = [];

        for ($i = 0; $i < 200; $i++) {
            $password = $service->generatePassword();

            $this->assertMatchesRegularExpression('/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{12}$/', $password);
            $seen[$password] = true;
        }

        $this->assertCount(200, $seen);
        $this->assertDoesNotMatchRegularExpression('/[0O1lI]/', implode('', array_keys($seen)));
    }

    /* ---------- Keadaan tak terduga ---------- */

    public function test_unknown_users_are_not_found_for_every_action(): void
    {
        foreach ([
            ['POST', self::URL . '/999999/approve', []],
            ['POST', self::URL . '/999999/reject', []],
            ['POST', self::URL . '/999999/activate', []],
            ['POST', self::URL . '/999999/deactivate', []],
            ['POST', self::URL . '/999999/reset-password', []],
            ['PUT', self::URL . '/999999/transaction-access', ['enabled' => true]],
        ] as [$method, $url, $data]) {
            $this->call($method, $url, $data)->assertNotFound()->assertJsonPath('code', 'user_not_found');
        }
    }
}
