<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ParkingLocation;
use App\Models\ParkingRate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationalDayTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_full_operational_day_from_registration_to_report(): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 08:00:00'));

        ParkingLocation::create(['name' => 'Lokasi Utama', 'address' => 'Makassar']);
        $admin = User::factory()->superAdmin()->create(['name' => 'Admin Utama', 'email' => 'admin@example.test']);

        // 1. Karyawan mendaftar: akun pending dan super admin mendapat notifikasi.
        $this->postJson('/api/auth/register', [
            'name' => 'Andi Pratama',
            'email' => 'andi@example.test',
            'phone' => '081355500001',
            'password' => 'Rahasia123',
            'password_confirmation' => 'Rahasia123',
        ])->assertCreated()->assertJsonPath('status', 'pending');

        $andi = User::query()->where('email', 'andi@example.test')->firstOrFail();

        $this->assertSame(1, $admin->unreadNotifications()->count());

        // 2. Akun pending belum bisa login.
        $this->postJson('/api/auth/login', ['email' => 'andi@example.test', 'password' => 'Rahasia123'])
            ->assertForbidden()
            ->assertJsonPath('code', 'account_pending');

        // 3. Super admin menyetujui.
        $this->actingAs($admin)->getJson('/api/admin/summary')->assertOk()->assertJsonPath('pending_users', 1);
        $this->actingAs($admin)->postJson("/api/admin/users/{$andi->id}/approve")
            ->assertOk()
            ->assertJsonPath('user.status', 'active');

        $this->assertSame(0, $admin->unreadNotifications()->count());

        $andi = $andi->fresh();

        // 4. Kedua role dapat login.
        $this->postJson('/api/auth/login', ['email' => 'andi@example.test', 'password' => 'Rahasia123'])
            ->assertOk()
            ->assertJsonPath('user.role', 'employee');
        $this->postJson('/api/auth/login', ['email' => 'admin@example.test', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.role', 'super_admin');

        // 5. Pembatasan role di kedua arah.
        $this->actingAs($andi)->getJson('/api/admin/dashboard')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/employee/dashboard')->assertForbidden();

        // 6. Sebelum tarif diatur, karcis tidak dapat diterbitkan.
        $enter = fn (string $plate, string $type) => $this->actingAs($andi)->postJson('/api/employee/entries', [
            'plate_number' => $plate,
            'vehicle_type' => $type,
        ]);

        $enter('DD 1234 AB', 'motor')->assertUnprocessable()->assertJsonValidationErrors(['vehicle_type']);

        // 7. Karyawan mengatur tarif dan format nomor karcis.
        $this->actingAs($andi)->putJson('/api/employee/rates/motor', [
            'rate_per_hour' => 5000, 'minimum_fee' => 5000, 'grace_period_minutes' => 0, 'rounding_minutes' => 60,
        ])->assertOk()->assertJsonPath('rate.current.rate_per_hour', 5000);

        $this->actingAs($andi)->putJson('/api/employee/rates/mobil', [
            'rate_per_hour' => 10000, 'minimum_fee' => 10000, 'grace_period_minutes' => 0, 'rounding_minutes' => 60,
        ])->assertOk();

        $this->actingAs($andi)->putJson('/api/employee/ticket-format', ['prefix' => 'PARK', 'digits' => 5, 'next_number' => 1])
            ->assertOk()
            ->assertJsonPath('next_ticket_number', 'PARK00001');

        // 8. Kendaraan masuk: nomor berurutan, plat ganda ditolak tanpa memakai nomor.
        $first = $enter('DD 1234 AB', 'motor')->assertCreated()->assertJsonPath('ticket.ticket_number', 'PARK00001');
        $second = $enter('DD 5678 CD', 'mobil')->assertCreated()->assertJsonPath('ticket.ticket_number', 'PARK00002');

        $enter('dd-1234-ab', 'mobil')->assertUnprocessable()->assertJsonValidationErrors(['plate_number']);

        $firstId = $first->json('ticket.id');
        $secondId = $second->json('ticket.id');
        $firstQr = $first->json('ticket.qr_payload');

        $this->assertStringStartsWith('BS7:', $firstQr);

        // 9. Dua jam lima menit kemudian: pindai QR, biaya dari snapshot tarif.
        $this->travel(125)->minutes();

        $this->actingAs($andi)->postJson('/api/employee/checkout/scan', ['code' => $firstQr])
            ->assertOk()
            ->assertJsonPath('state', 'payable')
            ->assertJsonPath('fee.duration_minutes', 125)
            ->assertJsonPath('fee.total_fee', 15000);

        $this->actingAs($admin)->postJson('/api/employee/checkout/scan', ['code' => $firstQr])->assertForbidden();

        // 10. Pembayaran tunai, lalu pembayaran ganda dan QR yang sama ditolak.
        $payload = fn (int $ticketId, string $method, int $amount, ?int $received = null) => [
            'ticket_id' => $ticketId,
            'method' => $method,
            'expected_amount' => $amount,
            'amount_received' => $received,
        ];

        $pay1 = $this->actingAs($andi)->postJson('/api/employee/payments', $payload($firstId, 'cash', 15000, 20000))
            ->assertCreated()
            ->assertJsonPath('payment.payment_number', 'TRX000001')
            ->assertJsonPath('payment.change_amount', 5000)
            ->assertJsonPath('payment.ticket.ticket_status', 'completed');

        $this->actingAs($andi)->postJson('/api/employee/payments', $payload($firstId, 'cash', 15000, 20000))
            ->assertStatus(409)
            ->assertJsonPath('code', 'already_used');

        $this->actingAs($andi)->postJson('/api/employee/checkout/scan', ['code' => $firstQr])
            ->assertOk()
            ->assertJsonPath('state', 'used');

        // 11. Nomor polisi yang sama boleh masuk lagi setelah keluar.
        $third = $enter('DD 1234 AB', 'motor')->assertCreated()->assertJsonPath('ticket.ticket_number', 'PARK00003');
        $thirdId = $third->json('ticket.id');

        // 12. Satu jam kemudian: mobil dibayar lewat QRIS (185 menit, 4 satuan, Rp40.000).
        $this->travel(60)->minutes();

        $pay2 = $this->actingAs($andi)->postJson('/api/employee/payments', $payload($secondId, 'qris', 40000))
            ->assertCreated()
            ->assertJsonPath('payment.payment_number', 'TRX000002')
            ->assertJsonPath('payment.amount_received', null);

        // 13. Cetak karcis dan struk: nomor cetak naik dan tercatat.
        $print = fn (string $type, int $id) => $this->actingAs($andi)->postJson('/api/employee/prints', [
            'type' => $type, 'id' => $id, 'paper' => '58',
        ]);

        $print('ticket', $firstId)->assertCreated()->assertJsonPath('copy', 1);
        $print('ticket', $firstId)->assertCreated()->assertJsonPath('copy', 2);
        $print('receipt', $pay1->json('payment.id'))->assertCreated()->assertJsonPath('copy', 1);

        // 14. Riwayat karyawan.
        $history = $this->actingAs($andi)->getJson('/api/employee/transactions')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('summary.active', 1)
            ->assertJsonPath('summary.completed', 2)
            ->assertJsonPath('summary.cancelled', 0)
            ->assertJsonPath('summary.revenue', 55000);

        $this->assertSame([$thirdId, $secondId, $firstId], collect($history->json('items'))->pluck('id')->all());

        $this->actingAs($andi)->getJson('/api/employee/transactions?search=' . urlencode('DD 1234'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        // 15. Karyawan lain tidak melihat dan tidak dapat memakai data Andi.
        $sari = User::factory()->employee()->create(['name' => 'Sari']);

        $this->actingAs($sari)->getJson('/api/employee/transactions')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($sari)->getJson('/api/employee/payments/' . $pay1->json('payment.id'))->assertNotFound();
        $this->actingAs($sari)->postJson('/api/employee/checkout/scan', ['code' => $firstQr])->assertNotFound();

        // 16. Dashboard karyawan.
        $this->actingAs($andi)->getJson('/api/employee/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 1)
            ->assertJsonPath('stats.active_tickets', 1)
            ->assertJsonPath('stats.unpaid_transactions', 1)
            ->assertJsonPath('stats.entries_today', 3)
            ->assertJsonPath('stats.exits_today', 2)
            ->assertJsonPath('stats.transactions_today', 2)
            ->assertJsonPath('stats.revenue_today', 55000);

        // 17. Dashboard super admin dan seluruh transaksi.
        $this->actingAs($admin)->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.total_users', 3)
            ->assertJsonPath('stats.active_employees', 2)
            ->assertJsonPath('stats.pending_users', 0)
            ->assertJsonPath('stats.parked_now', 1)
            ->assertJsonPath('stats.transactions_today', 3)
            ->assertJsonPath('stats.revenue_today', 55000)
            ->assertJsonPath('stats.revenue_month', 55000);

        $this->actingAs($admin)->getJson('/api/admin/transactions')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('summary.revenue', 55000);

        // 18. Laporan harian cocok dengan semuanya.
        $this->actingAs($admin)->getJson('/api/admin/reports?preset=today')
            ->assertOk()
            ->assertJsonPath('summary.vehicles_in', 3)
            ->assertJsonPath('summary.vehicles_out', 2)
            ->assertJsonPath('summary.transactions', 2)
            ->assertJsonPath('summary.revenue', 55000)
            ->assertJsonPath('summary.average_fee', 27500)
            ->assertJsonPath('by_employee.0.name', 'Andi Pratama')
            ->assertJsonPath('by_employee.0.revenue', 55000)
            ->assertJsonPath('by_employee.0.share_pm', 1000)
            ->assertJsonPath('by_method.0.method', 'qris')
            ->assertJsonPath('by_method.0.revenue', 40000)
            ->assertJsonPath('by_method.1.method', 'cash')
            ->assertJsonPath('by_vehicle_type.0.type', 'mobil')
            ->assertJsonPath('by_vehicle_type.1.type', 'motor');

        // 19. Tarif naik: karcis yang masih aktif tetap memakai tarif lamanya.
        $this->actingAs($andi)->putJson('/api/employee/rates/motor', [
            'rate_per_hour' => 7000, 'minimum_fee' => 7000, 'grace_period_minutes' => 0, 'rounding_minutes' => 60,
        ])->assertOk()->assertJsonPath('rate.current.rate_per_hour', 7000);

        $this->actingAs($andi)->getJson("/api/employee/tickets/{$thirdId}/fee")
            ->assertOk()
            ->assertJsonPath('fee.rate_per_hour', 5000)
            ->assertJsonPath('fee.total_fee', 5000);

        // 20. Pengaturan website: hanya super admin, langsung tampil untuk pengunjung.
        $this->actingAs($andi)->putJson('/api/admin/website-settings', ['app_name' => 'Parkir Sejahtera'])->assertForbidden();
        $this->actingAs($admin)->putJson('/api/admin/website-settings', ['app_name' => 'Parkir Sejahtera'])
            ->assertOk()
            ->assertJsonPath('site.app_name', 'Parkir Sejahtera');

        $this->getJson('/api/public/home')->assertOk()->assertJsonPath('site.app_name', 'Parkir Sejahtera');

        // 21. Seluruh tindakan penting tercatat di audit log.
        $actions = ActivityLog::query()->pluck('action')->unique()->all();

        foreach ([
            'user.registered', 'auth.login_blocked', 'user.approved', 'auth.login', 'ticket.format_updated',
            'rate.changed', 'ticket.created', 'payment.paid', 'ticket.printed', 'receipt.printed', 'website.updated',
        ] as $action) {
            $this->assertContains($action, $actions, "Log aktivitas '{$action}' tidak tercatat.");
        }

        // 22. Logout.
        $this->actingAs($andi)->postJson('/api/auth/logout')->assertNoContent();
    }

    public function test_an_overnight_stay_is_split_correctly_between_days(): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 23:30:00'));

        ParkingLocation::create(['name' => 'Lokasi Utama']);
        ParkingRate::create([
            'vehicle_type' => 'motor',
            'rate_per_hour' => 5000,
            'minimum_fee' => 5000,
            'grace_period_minutes' => 0,
            'rounding_minutes' => 60,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ]);

        $admin = User::factory()->superAdmin()->create();
        $andi = User::factory()->employee()->create();

        $ticketId = $this->actingAs($andi)->postJson('/api/employee/entries', [
            'plate_number' => 'DD 1234 AB',
            'vehicle_type' => 'motor',
        ])->assertCreated()->json('ticket.id');

        // 75 menit kemudian sudah melewati tengah malam: 2 satuan = Rp10.000.
        $this->travelTo(Carbon::parse('2026-11-30 00:45:00'));

        $this->actingAs($andi)->postJson('/api/employee/payments', [
            'ticket_id' => $ticketId,
            'method' => 'cash',
            'expected_amount' => 10000,
            'amount_received' => 10000,
        ])->assertCreated()->assertJsonPath('payment.duration_minutes', 75);

        // Laporan kemarin: kendaraan masuk, belum ada yang keluar atau dibayar.
        $this->actingAs($admin)->getJson('/api/admin/reports?preset=yesterday')
            ->assertOk()
            ->assertJsonPath('period.from', '2026-11-29')
            ->assertJsonPath('summary.vehicles_in', 1)
            ->assertJsonPath('summary.vehicles_out', 0)
            ->assertJsonPath('summary.transactions', 0)
            ->assertJsonPath('summary.revenue', 0);

        // Laporan hari ini: keluar dan pendapatan jatuh pada hari pembayaran.
        $this->actingAs($admin)->getJson('/api/admin/reports?preset=today')
            ->assertOk()
            ->assertJsonPath('period.from', '2026-11-30')
            ->assertJsonPath('summary.vehicles_in', 0)
            ->assertJsonPath('summary.vehicles_out', 1)
            ->assertJsonPath('summary.transactions', 1)
            ->assertJsonPath('summary.revenue', 10000);

        $this->actingAs($andi)->getJson('/api/employee/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.parked_now', 0)
            ->assertJsonPath('stats.entries_today', 0)
            ->assertJsonPath('stats.exits_today', 1)
            ->assertJsonPath('stats.transactions_today', 1)
            ->assertJsonPath('stats.revenue_today', 10000);
    }
}
