<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/account';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->user = User::factory()->employee()->create([
            'name' => 'Andi Pratama',
            'email' => 'andi@example.test',
            'phone' => '081355500001',
        ]);
    }

    private function requireGd(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('Ekstensi GD tidak aktif.');
        }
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

    /* ---------- Akses ---------- */

    public function test_guests_cannot_use_the_endpoints_and_both_roles_can_read_their_account(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->putJson(self::URL . '/profile', [])->assertUnauthorized();
        $this->putJson(self::URL . '/password', [])->assertUnauthorized();
        $this->postJson(self::URL . '/avatar', [])->assertUnauthorized();
        $this->deleteJson(self::URL . '/avatar')->assertUnauthorized();

        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($this->user)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('user.email', 'andi@example.test')
            ->assertJsonPath('user.role', 'employee')
            ->assertJsonPath('user.has_avatar', false)
            ->assertJsonMissingPath('user.password');

        $this->actingAs($admin)->getJson(self::URL)->assertOk()->assertJsonPath('user.role', 'super_admin');
    }

    public function test_a_deactivated_user_with_a_live_session_is_blocked(): void
    {
        $inactive = User::factory()->employee()->inactive()->create();

        $this->actingAs($inactive)->getJson(self::URL)->assertForbidden()->assertJsonPath('code', 'account_inactive');
    }

    /* ---------- Profil ---------- */

    public function test_name_and_phone_can_be_changed_without_a_password(): void
    {
        $this->actingAs($this->user)->putJson(self::URL . '/profile', [
            'name' => '  Andi   Saputra ',
            'email' => 'ANDI@Example.TEST',
            'phone' => '0813-5550-0077',
        ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Andi Saputra')
            ->assertJsonPath('user.email', 'andi@example.test')
            ->assertJsonPath('user.phone', '081355500077');

        $log = ActivityLog::query()->where('action', 'account.profile_updated')->firstOrFail();

        $this->assertSame($this->user->id, $log->user_id);
        $this->assertSame(['name', 'phone'], array_keys($log->properties['changed']));
    }

    public function test_changing_the_email_requires_the_current_password(): void
    {
        $payload = ['name' => 'Andi Pratama', 'email' => 'andi.baru@example.test', 'phone' => '081355500001'];

        $this->actingAs($this->user)->putJson(self::URL . '/profile', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->actingAs($this->user)->putJson(self::URL . '/profile', $payload + ['current_password' => 'salah-banget'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->assertSame('andi@example.test', $this->user->fresh()->email);

        $this->actingAs($this->user)->putJson(self::URL . '/profile', $payload + ['current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.email', 'andi.baru@example.test');

        $this->assertSame('andi.baru@example.test', $this->user->fresh()->email);
    }

    public function test_profile_validation(): void
    {
        User::factory()->employee()->create(['email' => 'sari@example.test']);

        $base = ['name' => 'Andi Pratama', 'email' => 'andi@example.test', 'phone' => '081355500001'];

        $cases = [
            'nama kosong' => [['name' => ''], 'name'],
            'nama terlalu pendek' => [['name' => 'Al'], 'name'],
            'email kosong' => [['email' => ''], 'email'],
            'email salah format' => [['email' => 'bukan-email'], 'email'],
            'email milik orang lain' => [['email' => 'SARI@example.test', 'current_password' => 'password'], 'email'],
            'telepon tidak valid' => [['phone' => '12345'], 'phone'],
        ];

        foreach ($cases as $label => [$override, $field]) {
            $response = $this->actingAs($this->user)->putJson(self::URL . '/profile', array_merge($base, $override));

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->assertSame('Andi Pratama', $this->user->fresh()->name);
    }

    public function test_a_profile_update_cannot_touch_protected_columns(): void
    {
        $this->actingAs($this->user)->putJson(self::URL . '/profile', [
            'name' => 'Andi Pratama',
            'email' => 'andi@example.test',
            'role' => 'super_admin',
            'status' => 'inactive',
            'can_view_all_transactions' => true,
        ])->assertOk();

        $fresh = $this->user->fresh();

        $this->assertSame('employee', $fresh->role);
        $this->assertSame('active', $fresh->status);
        $this->assertFalse($fresh->can_view_all_transactions);
    }

    /* ---------- Password ---------- */

    public function test_changing_the_password_ends_other_sessions_and_logs_it(): void
    {
        $other = User::factory()->employee()->create();
        $this->addSession($this->user, 'other-device');
        $this->addSession($other, 'someone-else');
        $previousToken = $this->user->remember_token;

        $this->actingAs($this->user)->putJson(self::URL . '/password', [
            'current_password' => 'password',
            'password' => 'BaruAman123',
            'password_confirmation' => 'BaruAman123',
        ])->assertOk();

        $fresh = $this->user->fresh();

        $this->assertTrue(Hash::check('BaruAman123', $fresh->password));
        $this->assertNotSame($previousToken, $fresh->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('id', 'other-device')->count());
        $this->assertSame(1, DB::table('sessions')->where('id', 'someone-else')->count());
        $this->assertDatabaseHas('activity_logs', ['action' => 'account.password_changed', 'user_id' => $this->user->id]);

        $this->postJson('/api/auth/login', ['email' => 'andi@example.test', 'password' => 'password'])->assertUnprocessable();
        $this->postJson('/api/auth/login', ['email' => 'andi@example.test', 'password' => 'BaruAman123'])->assertOk();
    }

    public function test_password_validation(): void
    {
        $cases = [
            'password lama salah' => [['current_password' => 'salah-banget'], 'current_password'],
            'password lama kosong' => [['current_password' => ''], 'current_password'],
            'password baru kosong' => [['password' => '', 'password_confirmation' => ''], 'password'],
            'password baru terlalu pendek' => [['password' => 'Ab1', 'password_confirmation' => 'Ab1'], 'password'],
            'password baru tanpa angka' => [['password' => 'HurufSaja', 'password_confirmation' => 'HurufSaja'], 'password'],
            'konfirmasi tidak cocok' => [['password_confirmation' => 'Berbeda123'], 'password'],
            'sama dengan password lama' => [['password' => 'password', 'password_confirmation' => 'password'], 'password'],
        ];

        $base = ['current_password' => 'password', 'password' => 'BaruAman123', 'password_confirmation' => 'BaruAman123'];

        foreach (array_slice($cases, 0, 5, true) as $label => [$override, $field]) {
            $response = $this->actingAs($this->user)->putJson(self::URL . '/password', array_merge($base, $override));

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }

        $this->assertTrue(Hash::check('password', $this->user->fresh()->password));
    }

    public function test_password_edge_cases_and_rate_limit(): void
    {
        $base = ['current_password' => 'password', 'password' => 'BaruAman123', 'password_confirmation' => 'BaruAman123'];

        $this->actingAs($this->user)->putJson(self::URL . '/password', array_merge($base, ['password_confirmation' => 'Berbeda123']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->actingAs($this->user)->putJson(self::URL . '/password', array_merge($base, ['password' => 'password', 'password_confirmation' => 'password']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        // Percobaan password lama yang salah dibatasi 6 per menit.
        for ($i = 0; $i < 4; $i++) {
            $this->actingAs($this->user)->putJson(self::URL . '/password', array_merge($base, ['current_password' => 'salah']))->assertUnprocessable();
        }

        $this->actingAs($this->user)->putJson(self::URL . '/password', $base)->assertStatus(429);
    }

    /* ---------- Foto profil ---------- */

    public function test_uploading_an_avatar_re_encodes_it_as_a_square_jpeg(): void
    {
        $this->requireGd();

        $response = $this->actingAs($this->user)
            ->post(self::URL . '/avatar', ['avatar' => UploadedFile::fake()->image('foto.png', 600, 400)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('user.has_avatar', true);

        $path = $this->user->fresh()->avatar_path;

        $this->assertStringStartsWith('avatars/', $path);
        $this->assertStringEndsWith('.jpg', $path);
        $this->assertNotNull($response->json('user.avatar_url'));
        Storage::disk('public')->assertExists($path);

        [$width, $height, $type] = getimagesizefromstring(Storage::disk('public')->get($path));

        $this->assertSame(256, $width);
        $this->assertSame(256, $height);
        $this->assertSame(IMAGETYPE_JPEG, $type);

        $this->assertDatabaseHas('activity_logs', ['action' => 'account.avatar_updated', 'user_id' => $this->user->id]);
    }

    public function test_replacing_and_removing_the_avatar_deletes_the_old_file(): void
    {
        $this->requireGd();

        $this->actingAs($this->user)->post(self::URL . '/avatar', ['avatar' => UploadedFile::fake()->image('a.jpg', 300, 300)], ['Accept' => 'application/json'])->assertOk();
        $first = $this->user->fresh()->avatar_path;

        $this->actingAs($this->user)->post(self::URL . '/avatar', ['avatar' => UploadedFile::fake()->image('b.jpg', 300, 300)], ['Accept' => 'application/json'])->assertOk();
        $second = $this->user->fresh()->avatar_path;

        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->actingAs($this->user)->deleteJson(self::URL . '/avatar')
            ->assertOk()
            ->assertJsonPath('user.has_avatar', false)
            ->assertJsonPath('user.avatar_url', null);

        Storage::disk('public')->assertMissing($second);
        $this->assertNull($this->user->fresh()->avatar_path);
        $this->assertDatabaseHas('activity_logs', ['action' => 'account.avatar_removed']);

        // Menghapus saat tidak ada foto tidak menimbulkan error.
        $this->actingAs($this->user)->deleteJson(self::URL . '/avatar')->assertOk();
    }

    public function test_invalid_avatars_are_rejected(): void
    {
        $this->requireGd();

        $cases = [
            'bukan gambar' => [UploadedFile::fake()->create('dokumen.pdf', 100, 'application/pdf')],
            'format tidak diizinkan' => [UploadedFile::fake()->image('animasi.gif', 200, 200)],
            'terlalu besar' => [UploadedFile::fake()->image('besar.jpg', 600, 400)->size(3000)],
            'terlalu kecil' => [UploadedFile::fake()->image('kecil.jpg', 40, 40)],
            'terlalu lebar' => [UploadedFile::fake()->image('lebar.jpg', 3100, 200)],
        ];

        foreach ($cases as $label => [$file]) {
            $response = $this->actingAs($this->user)->post(self::URL . '/avatar', ['avatar' => $file], ['Accept' => 'application/json']);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors(['avatar']);
        }

        $this->actingAs($this->user)->postJson(self::URL . '/avatar', [])->assertUnprocessable()->assertJsonValidationErrors(['avatar']);

        $this->assertNull($this->user->fresh()->avatar_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
