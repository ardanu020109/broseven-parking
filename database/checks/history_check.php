<?php

use App\Models\User;
use App\Services\TransactionHistoryService;
use Illuminate\Support\Facades\DB;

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

$history = app(TransactionHistoryService::class);
$today = now()->toDateString();

$sql = fn (?int $employeeId = null) => DB::table('parking_transactions')
    ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId));

echo 'Pengecekan riwayat transaksi (dibandingkan dengan SQL mentah)' . PHP_EOL . PHP_EOL;

// ---------- Setiap karyawan aktif hanya melihat miliknya ----------
foreach (User::query()->employees()->active()->orderBy('id')->get() as $user) {
    if ($user->canViewAllTransactions()) {
        continue;
    }

    $result = $history->paginate($user, ['per_page' => 50]);
    $expected = $sql($user->id);

    $check("{$user->name}: total transaksi = SQL", fn () => $result['summary']['total'] === $expected->count()
        ?: "service={$result['summary']['total']} sql={$expected->count()}");
    $check("{$user->name}: total tagihan lunas = SQL", fn () => $result['summary']['revenue'] === (int) $sql($user->id)->where('payment_status', 'paid')->sum('total_fee')
        ?: 'selisih total tagihan');
    $check("{$user->name}: semua baris miliknya sendiri", fn () => collect($result['items'])->every(fn ($row) => $row['is_mine'] === true)
        ?: 'ada baris milik karyawan lain');
    $check("{$user->name}: aktif + selesai + dibatalkan = total", fn () =>
        $result['summary']['active'] + $result['summary']['completed'] + $result['summary']['cancelled'] === $result['summary']['total']);
    $check("{$user->name}: filter hari ini = SQL", function () use ($history, $user, $today, $sql) {
        $filtered = $history->paginate($user, ['date_from' => $today, 'date_to' => $today]);

        return $filtered['summary']['total'] === $sql($user->id)->whereDate('entry_at', $today)->count()
            ?: 'selisih filter tanggal';
    });
}

// ---------- Super admin dan hak khusus melihat semuanya ----------
$admin = User::query()->superAdmins()->active()->orderBy('id')->first();

if ($admin) {
    $all = $history->paginate($admin, ['per_page' => 50]);

    $check('Super admin: total = seluruh transaksi', fn () => $all['summary']['total'] === $sql()->count()
        ?: "service={$all['summary']['total']} sql={$sql()->count()}");
    $check('Super admin: total tagihan lunas = SQL', fn () => $all['summary']['revenue'] === (int) $sql()->where('payment_status', 'paid')->sum('total_fee'));
    $check('Super admin: pilihan petugas = petugas yang punya transaksi', fn () =>
        count($all['employees']) === DB::table('parking_transactions')->distinct()->count('employee_id'));
}

DB::beginTransaction();

try {
    $special = User::factory()->employee()->withAllTransactionAccess()->create();
    $view = $history->paginate($special, ['per_page' => 50]);

    $check('Karyawan hak khusus: melihat seluruh transaksi', fn () => $view['summary']['total'] === $sql()->count() && $view['scope'] === 'all');
    $check('Karyawan hak khusus: tidak ada baris yang dianggap miliknya', fn () => collect($view['items'])->every(fn ($row) => $row['is_mine'] === false));
} finally {
    DB::rollBack();
}

$check('Setelah rollback, pengguna uji tidak tersisa', fn () => User::query()->where('can_view_all_transactions', true)
    ->whereDoesntHave('transactions')->where('created_at', '>=', now()->subMinute())->doesntExist());

echo PHP_EOL . 'Selesai.' . PHP_EOL;
