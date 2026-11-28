<?php

use App\Models\ActivityLog;
use App\Models\ParkingLocation;
use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingSetting;
use App\Models\ParkingTransaction;
use App\Models\TicketSequence;
use App\Models\User;
use App\Models\WebsiteSetting;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$check = function (string $name, callable $fn): void {
    try {
        $ok = (bool) $fn();
        $note = '';
    } catch (Throwable $e) {
        $ok = false;
        $note = ' -> ' . get_class($e) . ': ' . $e->getMessage();
    }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . $note . PHP_EOL;
};

echo 'Pengecekan model BroSeven! Parking' . PHP_EOL . PHP_EOL;

DB::beginTransaction();

try {
    // ---------- Data uji ----------
    $admin = User::factory()->superAdmin()->create();
    $e1 = User::factory()->employee()->create();
    $e2 = User::factory()->employee()->create();
    $e3 = User::factory()->employee()->withAllTransactionAccess()->create();
    $location = ParkingLocation::default();

    $mk = fn (User $employee, string $ticket, string $plate) => ParkingTransaction::create([
        'ticket_number' => $ticket,
        'qr_token' => hash('sha256', $ticket),
        'location_id' => $location?->id,
        'employee_id' => $employee->id,
        'plate_number' => $plate,
        'vehicle_type' => 'motor',
        'entry_at' => now(),
        'ticket_status' => ParkingTransaction::STATUS_ACTIVE,
        'payment_status' => ParkingTransaction::PAYMENT_UNPAID,
        'rate_per_hour' => 5000,
        'minimum_fee' => 5000,
        'grace_period_minutes' => 0,
        'rounding_minutes' => 60,
    ]);

    $t1 = $mk($e1, 'TST00001', 'dd 1111  aa');
    $t2 = $mk($e2, 'TST00002', 'DD 2222 BB');
    $t3 = $mk($e1, 'TST00003', 'DD 3333 CC');
    $ids = [$t1->id, $t2->id, $t3->id];

    // ---------- User: role dan hak akses ----------
    $check('User: isSuperAdmin / isEmployee', fn () =>
        $admin->isSuperAdmin() && ! $admin->isEmployee() && $e1->isEmployee() && ! $e1->isSuperAdmin());
    $check('User: canLogin hanya untuk status active', fn () =>
        $e1->canLogin()
        && ! User::factory()->pending()->make()->canLogin()
        && ! User::factory()->rejected()->make()->canLogin()
        && ! User::factory()->inactive()->make()->canLogin());
    $check('User: canViewAllTransactions (admin, hak khusus, karyawan biasa)', fn () =>
        $admin->canViewAllTransactions() && $e3->canViewAllTransactions() && ! $e1->canViewAllTransactions());
    $check('User: label role dan status', fn () =>
        $admin->role_label === 'Super Admin' && $e1->status_label === 'Aktif');

    $mass = User::create([
        'name' => 'Budi Santoso',
        'email' => 'mass@example.test',
        'password' => 'secret123',
        'role' => 'super_admin',
        'status' => 'active',
        'can_view_all_transactions' => true,
    ]);
    $mass->refresh();
    $check('Mass-assignment role/status/hak akses DIABAIKAN', fn () =>
        $mass->role === 'employee' && $mass->status === 'pending' && $mass->can_view_all_transactions === false);
    $check('Password otomatis di-hash', fn () =>
        $mass->password !== 'secret123' && password_verify('secret123', $mass->password));
    $check('User: inisial nama (Budi Santoso -> BS)', fn () => $mass->initials === 'BS');

    // ---------- User: alur persetujuan ----------
    $mass->approve($admin);
    $mass->refresh();
    $check('approve(): status active, approved_by dan approved_at terisi', fn () =>
        $mass->status === 'active' && $mass->approved_by === $admin->id && $mass->approved_at !== null);
    $check('Relasi approver', fn () => $mass->approver?->is($admin));

    $rej = User::factory()->pending()->create();
    $rej->reject($admin, 'Data tidak lengkap');
    $rej->refresh();
    $check('reject(): status rejected dan alasan tersimpan', fn () =>
        $rej->status === 'rejected' && $rej->rejection_reason === 'Data tidak lengkap');

    $rej->activate($admin);
    $rej->refresh();
    $check('activate(): kembali active, alasan penolakan dihapus', fn () =>
        $rej->status === 'active' && $rej->rejection_reason === null);

    $rej->deactivate();
    $check('deactivate(): status inactive', fn () => $rej->fresh()->status === 'inactive');

    $check('Scope User::pending / active / employees', fn () =>
        User::pending()->where('id', $rej->id)->doesntExist()
        && User::active()->whereKey($admin->id)->exists()
        && User::employees()->whereKey($e1->id)->exists()
        && User::superAdmins()->whereKey($e1->id)->doesntExist());

    // ---------- Nomor polisi ----------
    $check('Mutator nopol: dirapikan dan dinormalisasi', fn () =>
        $t1->plate_number === 'DD 1111 AA' && $t1->plate_number_normalized === 'DD1111AA');
    $check('normalizePlate("dd-1234 ab") = DD1234AB', fn () =>
        ParkingTransaction::normalizePlate('dd-1234 ab') === 'DD1234AB');
    $t1->plate_number = ' dd  1111   aa ';
    $check('Mutator nopol saat diubah', fn () => $t1->plate_number === 'DD 1111 AA');

    // ---------- Pembatasan akses data ----------
    $check('visibleTo: karyawan hanya melihat transaksinya sendiri', fn () =>
        ParkingTransaction::visibleTo($e1)->whereIn('id', $ids)->pluck('id')->sort()->values()->all()
            === collect([$t1->id, $t3->id])->sort()->values()->all());
    $check('visibleTo: karyawan lain tidak melihat transaksi e1', fn () =>
        ParkingTransaction::visibleTo($e2)->whereIn('id', $ids)->pluck('id')->all() === [$t2->id]);
    $check('visibleTo: super admin melihat semua', fn () =>
        ParkingTransaction::visibleTo($admin)->whereIn('id', $ids)->count() === 3);
    $check('visibleTo: karyawan dengan hak khusus melihat semua', fn () =>
        ParkingTransaction::visibleTo($e3)->whereIn('id', $ids)->count() === 3);

    // ---------- Relasi transaksi ----------
    $check('Relasi transaksi: employee, location', fn () =>
        $t1->employee->is($e1) && ($location === null || $t1->location->is($location)));
    $check('Relasi User->transactions', fn () => $e1->transactions()->whereIn('id', $ids)->count() === 2);
    $check('Label transaksi (jenis, status karcis, status bayar)', fn () =>
        $t1->vehicle_type_label === 'Motor'
        && $t1->ticket_status_label === 'Aktif'
        && $t1->payment_status_label === 'Belum Dibayar');
    $check('Token QR disembunyikan dari array/JSON', fn () =>
        ! array_key_exists('qr_token', $t1->toArray())
        && array_key_exists('qr_token', $t1->makeVisible('qr_token')->toArray()));
    $check('Scope search (nomor karcis dan nopol)', fn () =>
        ParkingTransaction::search('TST00002')->pluck('id')->all() === [$t2->id]
        && ParkingTransaction::search('dd 3333')->pluck('id')->all() === [$t3->id]
        && ParkingTransaction::search('DD3333CC')->pluck('id')->all() === [$t3->id]);
    $check('Scope enteredToday / active / unpaid', fn () =>
        ParkingTransaction::enteredToday()->whereIn('id', $ids)->count() === 3
        && ParkingTransaction::active()->whereIn('id', $ids)->count() === 3
        && ParkingTransaction::unpaid()->whereIn('id', $ids)->count() === 3);

    // ---------- Pembayaran ----------
    $payment = ParkingPayment::create([
        'payment_number' => 'TRXTST01',
        'parking_transaction_id' => $t1->id,
        'employee_id' => $e1->id,
        'method' => ParkingPayment::METHOD_CASH,
        'amount' => 5000,
        'amount_received' => 10000,
        'change_amount' => 5000,
        'duration_minutes' => 60,
        'paid_at' => now(),
    ]);
    $check('Relasi payment (hasOne) dan transaction (belongsTo)', fn () =>
        $t1->payment?->amount === 5000 && $payment->transaction->is($t1) && $payment->employee->is($e1));
    $check('Label metode pembayaran', fn () => $payment->method_label === 'Tunai');
    $check('ParkingPayment::visibleTo', fn () =>
        ParkingPayment::visibleTo($e2)->whereKey($payment->id)->doesntExist()
        && ParkingPayment::visibleTo($e1)->whereKey($payment->id)->exists()
        && ParkingPayment::visibleTo($admin)->whereKey($payment->id)->exists());

    // ---------- Tarif ----------
    $check('ParkingRate::currentFor(motor) = Rp5.000/jam', function () {
        $rate = ParkingRate::currentFor('motor');
        return $rate && $rate->rate_per_hour === 5000 && $rate->rounding_minutes === 60
            && $rate->vehicle_type_label === 'Motor';
    });
    $check('ParkingRate::currentFor(jenis tidak ada) = null', fn () =>
        ParkingRate::currentFor('pesawat') === null);

    // ---------- Nomor karcis ----------
    $check('TicketSequence::formatNumber (PARK00007)', fn () =>
        TicketSequence::where('name', TicketSequence::NAME_TICKET)->first()->formatNumber(7) === 'PARK00007');
    $check('TicketSequence::formatNumber pembayaran (TRX000012)', fn () =>
        TicketSequence::where('name', TicketSequence::NAME_PAYMENT)->first()->formatNumber(12) === 'TRX000012');

    // ---------- Pengaturan ----------
    $check('ParkingSetting get/set', function () use ($admin) {
        ParkingSetting::setValue('uji_key', 'abc', $admin->id);
        return ParkingSetting::getValue('uji_key') === 'abc'
            && ParkingSetting::getValue('tidak_ada', 'bawaan') === 'bawaan';
    });
    $check('WebsiteSetting get/set + cache otomatis diperbarui', function () use ($admin) {
        WebsiteSetting::setValue('uji_judul', 'Halo', 'hero', 'text', $admin->id);
        $first = WebsiteSetting::getValue('uji_judul');
        WebsiteSetting::setValue('uji_judul', 'Halo Dunia', 'hero', 'text', $admin->id);
        return $first === 'Halo' && WebsiteSetting::getValue('uji_judul') === 'Halo Dunia';
    });
    $check('WebsiteSetting tipe json di-encode dan di-decode', function () use ($admin) {
        WebsiteSetting::setValue('uji_faq', [['q' => 'A?', 'a' => 'B']], 'faq', 'json', $admin->id);
        return WebsiteSetting::getValue('uji_faq') === [['q' => 'A?', 'a' => 'B']];
    });

    // ---------- Activity log dan morph map ----------
    $log = ActivityLog::record('uji.aksi', 'Deskripsi uji', $t1, ['a' => 1], $e1);
    $check('ActivityLog::record menyimpan user, properti, dan subject', fn () =>
        $log->user_id === $e1->id && $log->properties === ['a' => 1]);
    $check('Morph map: subject_type bernama pendek', fn () =>
        DB::table('activity_logs')->where('id', $log->id)->value('subject_type') === 'parking_transaction');
    $check('Relasi subject() mengembalikan transaksi yang benar', fn () =>
        ActivityLog::find($log->id)->subject?->is($t1));
    $check('Relasi User->activityLogs', fn () => $e1->activityLogs()->where('id', $log->id)->exists());
    $check('Relation::getMorphedModel("user") = User', fn () =>
        Relation::getMorphedModel('user') === User::class);
} finally {
    DB::rollBack();
    Cache::forget(WebsiteSetting::CACHE_KEY);
}

$check('Rollback bersih: data uji tidak tersisa', fn () =>
    User::where('email', 'mass@example.test')->doesntExist()
    && ParkingTransaction::where('ticket_number', 'like', 'TST%')->doesntExist()
    && ParkingSetting::getValue('uji_key') === null);

echo PHP_EOL . 'Selesai.' . PHP_EOL;
