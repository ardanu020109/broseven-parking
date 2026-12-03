<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ForcedPasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private function reset(User $admin, User $target): string
    {
        return (string) $this->actingAs($admin)
            ->postJson("/api/admin/users/{$target->id}/reset-password")
            ->assertOk()
            ->json('temporary_password');
    }

    public function test_accounts_are_not_flagged_by_default(): void
    {
        $user = User::factory()->employee()->create();

        $this->assertFalse($user->fresh()->must_change_password);

        $this->actingAs($user)->getJson('/api/employee/dashboard')->assertOk();
        $this->actingAs($user)->getJson('/api/auth/user')->assertOk()->assertJsonPath('user.must_change_password', false);
    }

    public function test_an_admin_reset_flags_the_account_and_locks_every_other_feature(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create(['email' => 'andi@example.test']);

        $password = $this->reset($admin, $andi);

        $this->assertTrue($andi->fresh()->must_change_password);

        // Login dengan password sementara berhasil dan membawa penanda.
        $this->postJson('/api/auth/login', ['email' => 'andi@example.test', 'password' => $password])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true);

        $flagged = $andi->fresh();

        foreach (['/api/employee/dashboard', '/api/employee/summary', '/api/employee/transactions', '/api/notifications'] as $url) {
            $this->actingAs($flagged)->getJson($url)
                ->assertForbidden()
                ->assertJsonPath('code', 'password_change_required');
        }

        $this->actingAs($flagged)->postJson('/api/employee/entries', ['plate_number' => 'DD 1234 AB', 'vehicle_type' => 'motor'])
            ->assertForbidden()
            ->assertJsonPath('code', 'password_change_required');

        $this->actingAs($flagged)->putJson('/api/account/profile', ['name' => 'Nama Baru', 'email' => 'andi@example.test'])
            ->assertForbidden()
            ->assertJsonPath('code', 'password_change_required');

        // Yang tetap boleh: melihat akun, melihat data login, dan mengganti password.
        $this->actingAs($flagged)->getJson('/api/account')->assertOk()->assertJsonPath('user.must_change_password', true);
        $this->actingAs($flagged)->getJson('/api/auth/user')->assertOk()->assertJsonPath('user.must_change_password', true);
    }

    public function test_changing_the_password_unlocks_the_account(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create(['email' => 'andi@example.test']);

        $temporary = $this->reset($admin, $andi);

        // Password baru harus berbeda dari password sementara.
        $this->actingAs($andi->fresh())->putJson('/api/account/password', [
            'current_password' => $temporary,
            'password' => $temporary,
            'password_confirmation' => $temporary,
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->assertTrue($andi->fresh()->must_change_password);

        $this->actingAs($andi->fresh())->putJson('/api/account/password', [
            'current_password' => $temporary,
            'password' => 'BaruAman123',
            'password_confirmation' => 'BaruAman123',
        ])->assertOk();

        $fresh = $andi->fresh();

        $this->assertFalse($fresh->must_change_password);
        $this->assertTrue(Hash::check('BaruAman123', $fresh->password));

        $this->actingAs($fresh)->getJson('/api/employee/dashboard')->assertOk();
        $this->actingAs($fresh)->getJson('/api/auth/user')->assertOk()->assertJsonPath('user.must_change_password', false);
    }

    public function test_a_flagged_super_admin_is_locked_out_of_admin_features_too(): void
    {
        $first = User::factory()->superAdmin()->create();
        $second = User::factory()->superAdmin()->create();

        $this->reset($first, $second);

        $this->actingAs($second->fresh())->getJson('/api/admin/dashboard')
            ->assertForbidden()
            ->assertJsonPath('code', 'password_change_required');

        $this->actingAs($second->fresh())->getJson('/api/account')->assertOk();
        $this->actingAs($first)->getJson('/api/admin/dashboard')->assertOk();
    }

    public function test_logout_remains_available(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create();

        $this->reset($admin, $andi);

        $this->actingAs($andi->fresh())->postJson('/api/auth/logout')->assertNoContent();
    }

    public function test_the_flag_cannot_be_cleared_or_set_through_user_inputs(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create(['email' => 'andi@example.test']);

        $this->reset($admin, $andi);

        // Admin tidak bisa menghapus penanda lewat pembaruan data.
        $this->actingAs($admin)->patchJson("/api/admin/users/{$andi->id}", [
            'name' => 'Andi Baru',
            'email' => 'andi@example.test',
            'must_change_password' => false,
        ])->assertOk();

        $this->assertTrue($andi->fresh()->must_change_password);

        // Karyawan biasa tidak bisa menandai dirinya lewat profil.
        $sari = User::factory()->employee()->create(['email' => 'sari@example.test']);

        $this->actingAs($sari)->putJson('/api/account/profile', [
            'name' => 'Sari Baru',
            'email' => 'sari@example.test',
            'must_change_password' => true,
        ])->assertOk();

        $this->assertFalse($sari->fresh()->must_change_password);
    }

    public function test_a_voluntary_password_change_does_not_set_the_flag(): void
    {
        $andi = User::factory()->employee()->create();

        $this->actingAs($andi)->putJson('/api/account/password', [
            'current_password' => 'password',
            'password' => 'BaruAman123',
            'password_confirmation' => 'BaruAman123',
        ])->assertOk();

        $this->assertFalse($andi->fresh()->must_change_password);
    }
}
