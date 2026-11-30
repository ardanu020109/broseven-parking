<?php

use App\Models\ParkingTransaction;
use App\Models\User;
use App\Services\TicketService;

if (app()->isProduction()) {
    echo 'Tidak boleh dijalankan di production.' . PHP_EOL;

    return;
}

$service = app(TicketService::class);

foreach (User::query()->employees()->active()->orderBy('id')->get() as $user) {
    echo PHP_EOL . "{$user->name} ({$user->email})" . PHP_EOL;

    $tickets = ParkingTransaction::query()->active()->where('employee_id', $user->id)->orderBy('entry_at')->limit(3)->get();

    if ($tickets->isEmpty()) {
        echo '  (tidak ada karcis aktif)' . PHP_EOL;
    }

    foreach ($tickets as $ticket) {
        echo "  {$ticket->ticket_number}  {$ticket->plate_number}" . PHP_EOL;
        echo '  ' . $service->qrPayload($ticket->qr_token) . PHP_EOL;
    }
}

echo PHP_EOL;
