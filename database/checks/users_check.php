<?php

use App\Exceptions\UserActionException;
use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

$check = function (string $name, callable $fn): void {
    try {
        $result = $fn();
        $ok = $result === true;
        $note = is_string($result) ? " -> {$result}" : '';
    } catch (Throwable $e) {
        $ok = false;
        $note = ' -> ' . $e->getMessage();
    }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . $note . PHP_EOL;
};

$service = app(UserManagementService::class);
$admin = User::query()->superAdmins()->active()->orderBy('id')->first();

echo 'Pengecekan manajemen pengguna (database development)' . PHP_EOL . PHP_EOL;

$check('Ada minimal satu super admin aktif', fn () => $admin !== null);

// ---------- Hitungan ----------
$counts = $service->counts();
$sql = fn (string $status) => DB::table('users')->where('status', $status)->count();

$check('Total pengguna = SQL', fn () => $counts['all'] === DB::table('users')->count());
foreach (['pending', 'active', 'rejected', 'inactive'] as $status) {
    $check("Jumlah {$status} = SQL", fn () => $counts[$status] === $sql($status)
        ?: "service={$counts[$status]} sql={$sql($status)}");
}
$check('Jumlah per status berjumlah total', fn () =>
    $counts['pending'] + $counts['active'] + $counts['rejected'] + $counts['inactive'] === $counts['all']);

// ---------- Invarian data ----------
$one = fn (string $query) => (int) (DB::selectOne($query)->n ?? 0);

$check('Semua role valid', fn () => $one("SELECT COUNT(*) n FROM users WHERE role NOT IN ('super_admin','employee')") === 0);
$check('Semua status valid', fn () => $one("SELECT COUNT(*) n FROM users WHERE status NOT IN ('pending','active','rejected','inactive')") === 0);
$check('Akun pending dan rejected belum pernah disetujui', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM users WHERE status IN ('pending','rejected') AND approved_at IS NOT NULL");

    return $n === 0 ?: "{$n} akun pending/rejected memiliki approved_at";
});
$check('Alasan penolakan hanya pada akun yang ditolak', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM users WHERE rejection_reason IS NOT NULL AND status <> 'rejected'");

    return $n === 0 ?: "{$n} akun non-rejected memiliki alasan penolakan";
});
$check('Hak akses khusus hanya pada karyawan', function () use ($one) {
    $n = $one("SELECT COUNT(*) n FROM users WHERE can_view_all_transactions = 1 AND role <> 'employee'");

    return $n === 0 ?: "{$n} non-karyawan memiliki hak akses khusus";
});
$check('Email tidak ada yang ganda (tanpa memperhatikan huruf besar)', function () use ($one) {
    $n = $one('SELECT COUNT(*) n FROM (SELECT LOWER(email) FROM users GROUP BY LOWER(email) HAVING COUNT(*) > 1) d');

    return $n === 0 ?: "{$n} email ganda";
});

$missing = [];
User::query()->whereNotNull('avatar_path')->each(function (User $user) use (&$missing) {
    if (! Storage::disk('public')->exists($user->avatar_path)) {
        $missing[] = $user->email;
    }
});
$check('Semua foto profil ada di penyimpanan', fn () => $missing === [] ?: 'hilang: ' . implode(', ', $missing));

// ---------- Alur status (dibatalkan dengan rollback) ----------
$beforeUsers = DB::table('users')->count();
$beforeLogs = DB::table('activity_logs')->count();

if (! $admin) {
    echo '[SKIP] Tidak ada super admin aktif, pengujian alur dilewati.' . PHP_EOL;
} else {
    DB::beginTransaction();

    try {
        $pending = User::factory()->employee()->pending()->create();

        $approved = $service->approve($admin, $pending->id);
        $check('Setujui: pending menjadi active dan tercatat penyetujunya', fn () =>
            $approved->status === 'active' && $approved->approved_by === $admin->id && $approved->approved_at !== null);

        $check('Setujui ulang ditolak (409)', function () use ($service, $admin, $pending) {
            try {
                $service->approve($admin, $pending->id);
            } catch (UserActionException $e) {
                return $e->errorCode() === 'invalid_state' ?: "kode {$e->errorCode()}";
            }

            return 'akun aktif berhasil disetujui lagi';
        });

        $deactivated = $service->deactivate($admin, $pending->id);
        $check('Nonaktifkan: active menjadi inactive', fn () => $deactivated->status === 'inactive');

        $reactivated = $service->activate($admin, $pending->id);
        $check('Aktifkan: inactive menjadi active', fn () => $reactivated->status === 'active');

        $check('Admin tidak bisa menonaktifkan dirinya sendiri', function () use ($service, $admin) {
            try {
                $service->deactivate($admin, $admin->id);
            } catch (UserActionException $e) {
                return $e->errorCode() === 'self_action' ?: "kode {$e->errorCode()}";
            }

            return 'admin berhasil menonaktifkan dirinya sendiri';
        });

        [$reset, $password] = $service->resetPassword($admin, $pending->id);
        $check('Reset password: password baru berlaku, password lama tidak', fn () =>
            Hash::check($password, $reset->password) && ! Hash::check('password', $reset->password));
        $check('Reset password: 12 karakter huruf dan angka', fn () => preg_match('/^[A-Za-z0-9]{12}$/', $password) === 1);

        $granted = $service->setTransactionAccess($admin, $pending->id, true);
        $check('Hak akses khusus dapat diberikan ke karyawan', fn () => $granted->can_view_all_transactions === true);
        $check('Hak akses khusus ditolak untuk super admin', function () use ($service, $admin) {
            try {
                $service->setTransactionAccess($admin, $admin->id, true);
            } catch (UserActionException $e) {
                return true;
            }

            return 'super admin berhasil diberi hak khusus';
        });
    } finally {
        DB::rollBack();
    }
}

$check('Setelah rollback, jumlah pengguna dan log kembali seperti semula', fn () =>
    DB::table('users')->count() === $beforeUsers && DB::table('activity_logs')->count() === $beforeLogs);

echo PHP_EOL . 'Selesai.' . PHP_EOL;
