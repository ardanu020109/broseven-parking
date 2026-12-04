<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG = 'Parkir!Aman#2026';

    private function run_(array $options, string $password = self::STRONG, ?string $confirmation = null)
    {
        return $this->artisan('broseven:create-admin', $options)
            ->expectsQuestion('Password', $password)
            ->expectsQuestion('Ulangi password', $confirmation ?? $password);
    }

    private function options(array $override = []): array
    {
        return array_merge(['--name' => 'Pengelola Parkir', '--email' => 'Pengelola@Parkir.Co.ID', '--phone' => '0812-3456-7890'], $override);
    }

    public function test_it_creates_an_active_super_admin_with_cleaned_input(): void
    {
        $this->run_($this->options())->assertSuccessful();

        $user = User::query()->where('email', 'pengelola@parkir.co.id')->firstOrFail();

        $this->assertSame('Pengelola Parkir', $user->name);
        $this->assertSame('081234567890', $user->phone);
        $this->assertSame('super_admin', $user->role);
        $this->assertSame('active', $user->status);
        $this->assertNotNull($user->approved_at);
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(Hash::check(self::STRONG, $user->password));
        $this->assertNotSame(self::STRONG, $user->password);

        $this->assertDatabaseHas('activity_logs', ['action' => 'user.created', 'subject_id' => $user->id]);

        $this->postJson('/api/auth/login', ['email' => 'pengelola@parkir.co.id', 'password' => self::STRONG])
            ->assertOk()
            ->assertJsonPath('user.role', 'super_admin');
    }

    public function test_missing_options_are_asked_interactively(): void
    {
        $this->artisan('broseven:create-admin')
            ->expectsQuestion('Nama lengkap', 'Admin Kedua')
            ->expectsQuestion('Email', 'kedua@parkir.test')
            ->expectsQuestion('Nomor telepon (opsional, Enter untuk melewati)', '')
            ->expectsQuestion('Password', self::STRONG)
            ->expectsQuestion('Ulangi password', self::STRONG)
            ->assertSuccessful();

        $this->assertNull(User::query()->where('email', 'kedua@parkir.test')->value('phone'));
    }

    public function test_weak_default_and_mismatched_passwords_are_refused(): void
    {
        foreach ([
            'terlalu pendek' => ['Ab1!', null],
            'tanpa simbol' => ['ParkirAman2026', null],
            'tanpa angka' => ['ParkirAman!!!!', null],
            'tanpa huruf besar' => ['parkir!aman#2026', null],
            'password bawaan pengembangan' => ['BroSeven@2026', null],
            'konfirmasi berbeda' => [self::STRONG, 'Parkir!Aman#2027'],
        ] as $label => [$password, $confirmation]) {
            $this->run_($this->options(), $password, $confirmation)->assertFailed();

            $this->assertSame(0, User::query()->count(), "Kasus: {$label}");
        }
    }

    public function test_invalid_identity_is_refused_before_any_password_is_asked(): void
    {
        User::factory()->employee()->create(['email' => 'sudah@ada.test']);

        foreach ([
            ['--email' => 'bukan-email'],
            ['--email' => 'SUDAH@ada.test'],
            ['--name' => 'Al'],
            ['--phone' => '12345'],
        ] as $override) {
            $this->artisan('broseven:create-admin', $this->options($override))->assertFailed();
        }

        $this->assertSame(1, User::query()->count());
    }

    public function test_the_development_admin_can_be_retired_in_the_same_step(): void
    {
        $dev = User::factory()->superAdmin()->create(['email' => 'admin@broseven.test']);

        DB::table('sessions')->insert([
            'id' => 'sesi-dev', 'user_id' => $dev->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => 'x', 'last_activity' => time(),
        ]);

        $this->run_($this->options())
            ->expectsConfirmation('Nonaktifkan akun pengembangan admin@broseven.test sekarang?', 'yes')
            ->assertSuccessful();

        $this->assertSame('inactive', $dev->fresh()->status);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $dev->id)->count());
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.deactivated', 'subject_id' => $dev->id]);
    }

    public function test_the_development_admin_stays_active_when_declined(): void
    {
        $dev = User::factory()->superAdmin()->create(['email' => 'admin@broseven.test']);

        $this->run_($this->options())
            ->expectsConfirmation('Nonaktifkan akun pengembangan admin@broseven.test sekarang?', 'no')
            ->assertSuccessful();

        $this->assertSame('active', $dev->fresh()->status);
    }
}
