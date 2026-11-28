<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $override = []): array
    {
        return array_merge([
            'name' => 'Budi Santoso',
            'email' => 'budi@example.test',
            'phone' => '081234567890',
            'password' => 'Rahasia123',
            'password_confirmation' => 'Rahasia123',
        ], $override);
    }

    public function test_employee_can_register_and_is_pending(): void
    {
        $this->postJson('/api/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $user = User::where('email', 'budi@example.test')->first();

        $this->assertNotNull($user);
        $this->assertSame(User::ROLE_EMPLOYEE, $user->role);
        $this->assertSame(User::STATUS_PENDING, $user->status);
        $this->assertNotSame('Rahasia123', $user->password);
        $this->assertTrue(password_verify('Rahasia123', $user->password));
        $this->assertGuest();
    }

    public function test_registration_ignores_role_and_status_from_input(): void
    {
        $this->postJson('/api/auth/register', $this->payload([
            'role' => 'super_admin',
            'status' => 'active',
            'can_view_all_transactions' => true,
        ]))->assertCreated();

        $user = User::where('email', 'budi@example.test')->first();

        $this->assertSame(User::ROLE_EMPLOYEE, $user->role);
        $this->assertSame(User::STATUS_PENDING, $user->status);
        $this->assertFalse($user->can_view_all_transactions);
    }

    public function test_phone_number_is_normalized(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['phone' => '0812-3456-7890']))
            ->assertCreated();

        $this->assertSame('081234567890', User::where('email', 'budi@example.test')->value('phone'));
    }

    public function test_email_must_be_unique_case_insensitive(): void
    {
        User::factory()->create(['email' => 'budi@example.test']);

        $this->postJson('/api/auth/register', $this->payload(['email' => 'BUDI@Example.test']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_weak_passwords_are_rejected(): void
    {
        $this->postJson('/api/auth/register', $this->payload([
            'password' => '12345678',
            'password_confirmation' => '12345678',
        ]))->assertJsonValidationErrors(['password']);

        $this->postJson('/api/auth/register', $this->payload([
            'password' => 'Ab1',
            'password_confirmation' => 'Ab1',
        ]))->assertJsonValidationErrors(['password']);

        $this->postJson('/api/auth/register', $this->payload([
            'password_confirmation' => 'Berbeda123',
        ]))->assertJsonValidationErrors(['password']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_invalid_phone_is_rejected(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['phone' => '12345']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_required_fields_are_validated(): void
    {
        $this->postJson('/api/auth/register', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'phone', 'password']);
    }

    public function test_registration_is_written_to_the_activity_log(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->assertDatabaseHas('activity_logs', ['action' => 'user.registered']);
    }

    public function test_only_active_super_admins_are_notified(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $inactiveAdmin = User::factory()->superAdmin()->inactive()->create();
        $employee = User::factory()->create();

        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->assertCount(1, $admin->fresh()->unreadNotifications);
        $this->assertSame('employee_registered', $admin->fresh()->unreadNotifications->first()->data['type']);
        $this->assertCount(0, $inactiveAdmin->fresh()->notifications);
        $this->assertCount(0, $employee->fresh()->notifications);

        // Morph map: tipe penerima tersimpan sebagai nama pendek.
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => 'user',
            'notifiable_id' => $admin->id,
        ]);
    }
}
