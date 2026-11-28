<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Rahasia123';

    private function makeUser(string $state = 'active'): User
    {
        $factory = User::factory();

        $factory = match ($state) {
            'pending' => $factory->pending(),
            'rejected' => $factory->rejected(),
            'inactive' => $factory->inactive(),
            default => $factory,
        };

        return $factory->create([
            'email' => 'karyawan@example.test',
            'password' => self::PASSWORD,
        ]);
    }

    private function attempt(string $password = self::PASSWORD, string $email = 'karyawan@example.test')
    {
        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function test_active_employee_can_login(): void
    {
        $user = $this->makeUser();

        $this->attempt()
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.role', 'employee')
            ->assertJsonMissingPath('user.password');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.login', 'user_id' => $user->id]);
    }

    public function test_email_is_case_insensitive_on_login(): void
    {
        $this->makeUser();

        $this->attempt(self::PASSWORD, 'KARYAWAN@Example.TEST')->assertOk();
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->makeUser();

        $this->attempt('salah-banget')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertGuest();
    }

    public function test_unknown_email_gets_the_same_message_as_wrong_password(): void
    {
        $this->makeUser();

        $unknown = $this->attempt(self::PASSWORD, 'tidak-ada@example.test')->json('errors.email.0');
        $wrong = $this->attempt('salah-banget')->json('errors.email.0');

        $this->assertNotNull($unknown);
        $this->assertSame($unknown, $wrong);
    }

    public function test_pending_account_cannot_login(): void
    {
        $this->makeUser('pending');

        $this->attempt()
            ->assertForbidden()
            ->assertJsonPath('code', 'account_pending');

        $this->assertGuest();
    }

    public function test_pending_status_is_not_leaked_when_password_is_wrong(): void
    {
        $this->makeUser('pending');

        $this->attempt('salah-banget')
            ->assertUnprocessable()
            ->assertJsonMissingPath('code');
    }

    public function test_rejected_account_cannot_login_and_shows_reason(): void
    {
        $this->makeUser('rejected');

        $this->attempt()
            ->assertForbidden()
            ->assertJsonPath('code', 'account_rejected')
            ->assertJsonPath('reason', 'Data tidak lengkap.');

        $this->assertGuest();
    }

    public function test_inactive_account_cannot_login(): void
    {
        $this->makeUser('inactive');

        $this->attempt()
            ->assertForbidden()
            ->assertJsonPath('code', 'account_inactive');

        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_five_failures(): void
    {
        $this->makeUser();

        for ($i = 0; $i < 5; $i++) {
            $this->attempt('salah-banget')->assertUnprocessable();
        }

        // Percobaan ke-6 diblokir, bahkan dengan password yang benar.
        $this->attempt()
            ->assertStatus(429)
            ->assertJsonPath('code', 'too_many_attempts');

        $this->assertGuest();
    }

    public function test_login_requires_email_and_password(): void
    {
        $this->postJson('/api/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_user_can_logout(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->postJson('/api/auth/logout')->assertNoContent();

        $this->assertGuest();
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.logout', 'user_id' => $user->id]);
    }

    public function test_guest_cannot_logout(): void
    {
        $this->postJson('/api/auth/logout')->assertUnauthorized();
    }

    public function test_current_user_is_null_for_guests(): void
    {
        $this->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('user', null);
    }

    public function test_current_user_returns_profile_for_authenticated_user(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('user.email', 'karyawan@example.test')
            ->assertJsonPath('user.role_label', 'Karyawan')
            ->assertJsonPath('user.can_view_all_transactions', false);
    }

    public function test_deactivated_user_is_logged_out_on_next_request(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);

        // Super admin menonaktifkan akun saat pengguna masih login.
        $user->forceFill(['status' => User::STATUS_INACTIVE]);

        $this->getJson('/api/auth/user')
            ->assertForbidden()
            ->assertJsonPath('code', 'account_inactive');

        $this->assertGuest();
    }
}
