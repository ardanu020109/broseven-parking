<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Tugas terjadwal
|--------------------------------------------------------------------------
| Dijalankan oleh "php artisan schedule:run" yang dipanggil setiap menit
| (Task Scheduler di Windows atau cron di Linux). Lihat docs/DEPLOYMENT.md.
*/

if (config('deployment.backup.enabled')) {
    Schedule::command('broseven:backup')
        ->dailyAt((string) config('deployment.backup.time'))
        ->withoutOverlapping(60)
        ->onFailure(fn () => Log::error('Pencadangan database terjadwal gagal. Jalankan php artisan broseven:backup untuk melihat sebabnya.'));
}
