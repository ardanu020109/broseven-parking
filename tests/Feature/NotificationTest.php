<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\NewEmployeeRegistered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private function notify(User $recipient, string $name = 'Calon Karyawan'): void
    {
        $employee = User::factory()->pending()->create(['name' => $name]);
        $recipient->notify(new NewEmployeeRegistered($employee));
    }

    public function test_guest_cannot_read_notifications(): void
    {
        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->postJson('/api/notifications/read-all')->assertUnauthorized();
    }

    public function test_user_sees_only_their_own_notifications(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $other = User::factory()->superAdmin()->create();

        $this->notify($admin, 'Budi Santoso');
        $this->notify($other, 'Siti Aminah');

        $this->actingAs($admin)->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.title', 'Registrasi karyawan baru')
            ->assertJsonPath('items.0.read', false)
            ->assertJsonPath('items.0.url', '/admin/pengguna');

        $this->assertStringContainsString(
            'Budi Santoso',
            $this->getJson('/api/notifications')->json('items.0.message')
        );
    }

    public function test_only_the_ten_latest_are_listed_but_unread_count_is_complete(): void
    {
        $admin = User::factory()->superAdmin()->create();

        for ($i = 0; $i < 12; $i++) {
            $this->notify($admin, "Calon {$i}");
        }

        $this->actingAs($admin)->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 12)
            ->assertJsonCount(10, 'items');
    }

    public function test_user_can_mark_a_notification_as_read(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $this->notify($admin);
        $this->notify($admin);

        $id = $admin->notifications()->first()->id;

        $this->actingAs($admin)->postJson("/api/notifications/{$id}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        $this->assertNotNull($admin->notifications()->whereKey($id)->first()->read_at);
    }

    public function test_user_cannot_mark_someone_elses_notification(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $other = User::factory()->superAdmin()->create();
        $this->notify($other);

        $id = $other->notifications()->first()->id;

        $this->actingAs($admin)->postJson("/api/notifications/{$id}/read")->assertNotFound();

        $this->assertNull($other->notifications()->first()->read_at);
    }

    public function test_user_can_mark_all_as_read(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $other = User::factory()->superAdmin()->create();

        $this->notify($admin);
        $this->notify($admin);
        $this->notify($other);

        $this->actingAs($admin)->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->assertSame(0, $admin->unreadNotifications()->count());
        $this->assertSame(1, $other->unreadNotifications()->count());
    }
}
