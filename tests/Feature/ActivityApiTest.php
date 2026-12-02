<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ActivityApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/activities';

    private User $admin;

    private User $andi;

    private User $sari;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->admin = User::factory()->superAdmin()->create(['name' => 'Admin Utama']);
        $this->andi = User::factory()->employee()->create(['name' => 'Andi']);
        $this->sari = User::factory()->employee()->create(['name' => 'Sari']);
    }

    private function log(string $action, string $description, ?User $user, string $at = '2026-11-29 10:00:00', array $properties = []): ActivityLog
    {
        $log = ActivityLog::record($action, $description, null, $properties, $user);
        $log->forceFill(['created_at' => $at])->save();

        return $log;
    }

    private function list(array $query = []): TestResponse
    {
        return $this->actingAs($this->admin)->getJson(self::URL . ($query ? '?' . http_build_query($query) : ''));
    }

    /** @return array<int, string> */
    private function descriptions(TestResponse $response): array
    {
        return collect($response->json('items'))->pluck('description')->all();
    }

    private function seedLogs(): void
    {
        $this->log('auth.login', 'Login berhasil', $this->andi, '2026-11-27 08:00:00');
        $this->log('ticket.created', 'Karcis PARK00001 diterbitkan', $this->andi, '2026-11-28 09:00:00', ['plate_number' => 'DD 1111 AA']);
        $this->log('payment.paid', 'Pembayaran karcis PARK00001 sebesar Rp5.000 (Tunai)', $this->andi, '2026-11-28 10:00:00');
        $this->log('user.approved', 'Registrasi Sari disetujui', $this->admin, '2026-11-29 09:00:00');
        $this->log('rate.changed', 'Tarif Motor diubah menjadi Rp7.000/jam', $this->sari, '2026-11-29 11:00:00');
        $this->log('security.forbidden', 'Akses ditolak ke GET /api/admin/summary', $this->sari, '2026-11-29 11:30:00');
    }

    public function test_the_list_is_newest_first_with_labels_and_categories(): void
    {
        $this->seedLogs();

        $response = $this->list()
            ->assertOk()
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('items.0.action', 'security.forbidden')
            ->assertJsonPath('items.0.label', 'Akses ditolak')
            ->assertJsonPath('items.0.category', 'security')
            ->assertJsonPath('items.0.user.name', 'Sari')
            ->assertJsonPath('items.0.user.role_label', 'Karyawan')
            ->assertJsonPath('items.5.action', 'auth.login');

        $this->assertSame('2026-11-29 11:30:00', Carbon::parse($response->json('items.0.created_at'))->format('Y-m-d H:i:s'));
        $this->assertSame(['Admin Utama', 'Andi', 'Sari'], collect($response->json('users'))->pluck('name')->all());
        $this->assertCount(7, $response->json('categories'));
    }

    public function test_properties_and_unknown_actions_are_reported(): void
    {
        $this->log('ticket.created', 'Karcis PARK00001 diterbitkan', $this->andi, '2026-11-28 09:00:00', ['plate_number' => 'DD 1111 AA']);
        $this->log('sesuatu.baru', 'Aksi yang belum dikenal', null, '2026-11-29 09:00:00');

        $this->list()->assertOk()
            ->assertJsonPath('items.0.label', 'sesuatu.baru')
            ->assertJsonPath('items.0.category', null)
            ->assertJsonPath('items.0.user', null)
            ->assertJsonPath('items.1.properties.plate_number', 'DD 1111 AA');
    }

    public function test_filters(): void
    {
        $this->seedLogs();

        $this->assertSame(['Login berhasil'], $this->descriptions($this->list(['category' => 'auth'])));
        $this->assertCount(2, $this->list(['category' => 'user'])->assertOk()->json('items') + [1 => 1]);
        $this->assertSame(['Registrasi Sari disetujui'], $this->descriptions($this->list(['category' => 'user'])));
        $this->assertSame(['Karcis PARK00001 diterbitkan'], $this->descriptions($this->list(['category' => 'parking'])));
        $this->assertCount(1, $this->descriptions($this->list(['category' => 'payment'])));

        $this->assertCount(3, $this->list(['user_id' => $this->andi->id])->json('items'));
        $this->assertCount(2, $this->list(['user_id' => $this->sari->id])->json('items'));

        $this->assertSame(['Pembayaran karcis PARK00001 sebesar Rp5.000 (Tunai)'], $this->descriptions($this->list(['search' => 'Rp5.000'])));
        $this->assertSame([], $this->descriptions($this->list(['search' => 'tidak-ada'])));

        $this->assertCount(2, $this->list(['date_from' => '2026-11-28', 'date_to' => '2026-11-28'])->json('items'));
        $this->assertCount(3, $this->list(['date_from' => '2026-11-29'])->json('items'));
        $this->assertCount(1, $this->list(['date_to' => '2026-11-27'])->json('items'));

        $this->assertCount(1, $this->list(['category' => 'security', 'user_id' => $this->sari->id])->json('items'));
    }

    public function test_pagination_and_validation(): void
    {
        foreach (range(1, 30) as $i) {
            $this->log('auth.login', "Login {$i}", $this->andi);
        }

        $this->list()->assertOk()->assertJsonCount(25, 'items')->assertJsonPath('meta.last_page', 2);
        $this->list(['per_page' => 10, 'page' => 3])->assertOk()->assertJsonCount(10, 'items');

        $cases = [
            'kategori tidak dikenal' => [['category' => 'lainnya'], 'category'],
            'pengguna bukan angka' => [['user_id' => 'abc'], 'user_id'],
            'tanggal salah format' => [['date_from' => '29/11/2026'], 'date_from'],
            'rentang terbalik' => [['date_from' => '2026-11-29', 'date_to' => '2026-11-01'], 'date_to'],
            'per halaman tidak diizinkan' => [['per_page' => 7], 'per_page'],
            'pencarian terlalu panjang' => [['search' => str_repeat('a', 51)], 'search'],
        ];

        foreach ($cases as $label => [$query, $field]) {
            $response = $this->list($query);

            $this->assertSame(422, $response->status(), "Kasus: {$label}");
            $response->assertJsonValidationErrors([$field]);
        }
    }
}
