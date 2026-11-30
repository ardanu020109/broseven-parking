<?php

use App\Models\ParkingTransaction;
use App\Models\User;

if (app()->isProduction()) {
    echo 'Tidak boleh dijalankan di production.' . PHP_EOL;

    return;
}

$user = User::query()->where('email', 'demo.andi@broseven.test')->first();
$ticket = $user
    ? ParkingTransaction::query()->active()->where('employee_id', $user->id)->orderByDesc('id')->first()
    : null;

if (! $ticket) {
    echo 'Karcis aktif milik demo.andi@broseven.test tidak ditemukan. Terbitkan karcis dulu atau jalankan DemoDataSeeder.' . PHP_EOL;

    return;
}

// Durasi tepat 60 menit: biaya masih satu satuan. Sekitar 40 detik lagi durasi menjadi
// 61 menit dan biaya naik ke satuan berikutnya.
$ticket->update(['entry_at' => now()->subMinutes(60)->subSeconds(20)]);

echo "Karcis {$ticket->ticket_number} ({$ticket->plate_number}) kini berdurasi 60 menit." . PHP_EOL;
echo 'Dalam sekitar 40 detik biayanya naik ke satuan berikutnya.' . PHP_EOL;
