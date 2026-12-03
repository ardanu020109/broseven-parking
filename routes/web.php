<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\CurrentUserController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Employee\CheckoutController as EmployeeCheckoutController;
use App\Http\Controllers\Employee\DashboardController as EmployeeDashboardController;
use App\Http\Controllers\Employee\EntryController as EmployeeEntryController;
use App\Http\Controllers\Employee\FeeController as EmployeeFeeController;
use App\Http\Controllers\Employee\PaymentController as EmployeePaymentController;
use App\Http\Controllers\Employee\PrintController as EmployeePrintController;
use App\Http\Controllers\Employee\RateController as EmployeeRateController;
use App\Http\Controllers\Employee\SummaryController as EmployeeSummaryController;
use App\Http\Controllers\Employee\TicketController as EmployeeTicketController;
use App\Http\Controllers\Employee\TicketFormatController as EmployeeTicketFormatController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PublicSiteController;
use App\Http\Controllers\SpaController;
use App\Http\Controllers\SuperAdmin\ActivityController as SuperAdminActivityController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboardController;
use App\Http\Controllers\SuperAdmin\ReportController as SuperAdminReportController;
use App\Http\Controllers\SuperAdmin\SummaryController as SuperAdminSummaryController;
use App\Http\Controllers\SuperAdmin\UserController as SuperAdminUserController;
use App\Http\Controllers\SuperAdmin\WebsiteSettingController as SuperAdminWebsiteSettingController;
use App\Http\Controllers\TransactionController;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsurePasswordIsChanged;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Autentikasi (session + CSRF, grup middleware "web")
|--------------------------------------------------------------------------
*/
Route::prefix('api/auth')->name('api.auth.')->group(function () {
    Route::post('login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('login');

    Route::post('register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('register');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth')
        ->name('logout');

    Route::get('user', CurrentUserController::class)
        ->middleware(EnsureAccountIsActive::class)
        ->name('user');
});

/*
|--------------------------------------------------------------------------
| API Publik (tanpa login)
|--------------------------------------------------------------------------
| Hanya data yang memang untuk pengunjung beranda. Tidak pernah memuat data
| internal seperti updated_by atau jalur file.
*/
Route::prefix('api/public')
    ->name('api.public.')
    ->middleware('throttle:60,1,public')
    ->group(function () {
        Route::get('home', [PublicSiteController::class, 'home'])->name('home');
    });

/*
|--------------------------------------------------------------------------
| API Terproteksi
|--------------------------------------------------------------------------
| Urutan middleware: login -> akun masih aktif -> (role, per grup).
| Pembatasan akses data yang sebenarnya ada di sini (backend), bukan hanya
| menyembunyikan menu di frontend.
*/
Route::prefix('api')
    ->middleware(['auth', EnsureAccountIsActive::class, EnsurePasswordIsChanged::class, 'throttle:120,1'])
    ->group(function () {

        // Semua pengguna yang login (hanya menyentuh notifikasi miliknya)
        Route::get('notifications', [NotificationController::class, 'index'])
            ->name('api.notifications.index');
        Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead'])
            ->name('api.notifications.read-all');
        Route::post('notifications/{id}/read', [NotificationController::class, 'markAsRead'])
            ->name('api.notifications.read');

        // Pengaturan akun (semua pengguna yang login; selalu akun sendiri)
        Route::prefix('account')->name('api.account.')->group(function () {
            Route::get('/', [AccountController::class, 'show'])->name('show');
            Route::put('profile', [AccountController::class, 'updateProfile'])
                ->middleware('throttle:20,1,profile')
                ->name('profile');
            Route::put('password', [AccountController::class, 'changePassword'])
                ->middleware('throttle:6,1,password')
                ->name('password');
            Route::post('avatar', [AccountController::class, 'storeAvatar'])
                ->middleware('throttle:10,1,avatar')
                ->name('avatar.store');
            Route::delete('avatar', [AccountController::class, 'destroyAvatar'])
                ->middleware('throttle:10,1,avatar')
                ->name('avatar.destroy');
        });

        // Khusus super admin
        Route::prefix('admin')
            ->name('api.admin.')
            ->middleware('role:super_admin')
            ->group(function () {
                Route::get('summary', SuperAdminSummaryController::class)->name('summary');
                Route::get('dashboard', SuperAdminDashboardController::class)->name('dashboard');

                // Seluruh transaksi parkir
                Route::get('transactions', [TransactionController::class, 'index'])
                    ->name('transactions.index');
                Route::get('transactions/{id}', [TransactionController::class, 'show'])
                    ->whereNumber('id')
                    ->name('transactions.show');

                // Laporan parkir dan ekspor CSV
                Route::get('reports', [SuperAdminReportController::class, 'index'])
                    ->middleware('throttle:60,1,reports')
                    ->name('reports.index');
                Route::get('reports/export', [SuperAdminReportController::class, 'export'])
                    ->middleware('throttle:10,1,exports')
                    ->name('reports.export');

                // Manajemen pengguna
                Route::get('users', [SuperAdminUserController::class, 'index'])->name('users.index');
                Route::get('users/{id}', [SuperAdminUserController::class, 'show'])
                    ->whereNumber('id')
                    ->name('users.show');

                Route::middleware('throttle:60,1,users')->group(function () {
                    Route::patch('users/{id}', [SuperAdminUserController::class, 'update'])
                        ->whereNumber('id')->name('users.update');
                    Route::post('users/{id}/approve', [SuperAdminUserController::class, 'approve'])
                        ->whereNumber('id')->name('users.approve');
                    Route::post('users/{id}/reject', [SuperAdminUserController::class, 'reject'])
                        ->whereNumber('id')->name('users.reject');
                    Route::post('users/{id}/activate', [SuperAdminUserController::class, 'activate'])
                        ->whereNumber('id')->name('users.activate');
                    Route::post('users/{id}/deactivate', [SuperAdminUserController::class, 'deactivate'])
                        ->whereNumber('id')->name('users.deactivate');
                    Route::put('users/{id}/transaction-access', [SuperAdminUserController::class, 'transactionAccess'])
                        ->whereNumber('id')->name('users.transaction-access');
                    Route::post('users/{id}/reset-password', [SuperAdminUserController::class, 'resetPassword'])
                        ->whereNumber('id')->name('users.reset-password');
                });

                // Log aktivitas
                Route::get('activities', [SuperAdminActivityController::class, 'index'])->name('activities.index');

                // Pengaturan website (konten beranda, merek, logo, favicon)
                Route::get('website-settings', [SuperAdminWebsiteSettingController::class, 'show'])
                    ->name('website.show');
                Route::put('website-settings', [SuperAdminWebsiteSettingController::class, 'update'])
                    ->middleware('throttle:30,1,website')
                    ->name('website.update');
                Route::post('website-settings/images/{kind}', [SuperAdminWebsiteSettingController::class, 'uploadImage'])
                    ->whereIn('kind', ['logo', 'favicon'])
                    ->middleware('throttle:20,1,website')
                    ->name('website.image.store');
                Route::delete('website-settings/images/{kind}', [SuperAdminWebsiteSettingController::class, 'removeImage'])
                    ->whereIn('kind', ['logo', 'favicon'])
                    ->middleware('throttle:20,1,website')
                    ->name('website.image.destroy');
            });

        // Khusus karyawan
        Route::prefix('employee')
            ->name('api.employee.')
            ->middleware('role:employee')
            ->group(function () {
                Route::get('summary', EmployeeSummaryController::class)->name('summary');
                Route::get('dashboard', EmployeeDashboardController::class)->name('dashboard');

                // Format nomor karcis (berlaku global untuk semua karyawan)
                Route::get('ticket-format', [EmployeeTicketFormatController::class, 'show'])
                    ->name('ticket-format.show');
                Route::put('ticket-format', [EmployeeTicketFormatController::class, 'update'])
                    ->name('ticket-format.update');

                // Kendaraan masuk dan penerbitan karcis
                Route::get('entry-options', [EmployeeEntryController::class, 'options'])
                    ->name('entries.options');
                Route::post('entries', [EmployeeEntryController::class, 'store'])
                    ->middleware('throttle:30,1,entries')
                    ->name('entries.store');

                // Tarif parkir (versi tarif, jadwal, riwayat)
                Route::get('rates', [EmployeeRateController::class, 'index'])
                    ->name('rates.index');
                Route::get('rates/history', [EmployeeRateController::class, 'history'])
                    ->name('rates.history');
                Route::put('rates/{vehicleType}', [EmployeeRateController::class, 'update'])
                    ->middleware('throttle:20,1,rates')
                    ->name('rates.update');
                Route::delete('rates/{vehicleType}/pending', [EmployeeRateController::class, 'cancelPending'])
                    ->middleware('throttle:20,1,rates')
                    ->name('rates.pending.cancel');

                // Perhitungan biaya
                Route::post('fee-simulation', [EmployeeFeeController::class, 'simulate'])
                    ->middleware('throttle:60,1,fees')
                    ->name('fees.simulate');

                // Kendaraan keluar: pemeriksaan karcis (QR atau pilihan daftar) dan pembayaran
                Route::post('checkout/scan', [EmployeeCheckoutController::class, 'scan'])
                    ->middleware('throttle:60,1,checkout')
                    ->name('checkout.scan');
                Route::get('checkout/tickets/{id}', [EmployeeCheckoutController::class, 'ticket'])
                    ->whereNumber('id')
                    ->middleware('throttle:60,1,checkout')
                    ->name('checkout.ticket');
                Route::post('payments', [EmployeePaymentController::class, 'store'])
                    ->middleware('throttle:30,1,payments')
                    ->name('payments.store');
                Route::get('payments/{id}', [EmployeePaymentController::class, 'show'])
                    ->whereNumber('id')
                    ->name('payments.show');

                // Cetak karcis dan struk (pengaturan bawaan dan pencatatan cetak)
                Route::get('print-settings', [EmployeePrintController::class, 'settings'])
                    ->name('print.settings');
                Route::post('prints', [EmployeePrintController::class, 'store'])
                    ->middleware('throttle:60,1,prints')
                    ->name('prints.store');

                // Riwayat transaksi (milik sendiri; semua karyawan jika diberi hak khusus)
                Route::get('transactions', [TransactionController::class, 'index'])
                    ->name('transactions.index');
                Route::get('transactions/{id}', [TransactionController::class, 'show'])
                    ->whereNumber('id')
                    ->name('transactions.show');

                // Karcis milik karyawan yang sedang login
                Route::get('tickets', [EmployeeTicketController::class, 'index'])
                    ->name('tickets.index');
                Route::get('tickets/{id}', [EmployeeTicketController::class, 'show'])
                    ->whereNumber('id')
                    ->name('tickets.show');
                Route::get('tickets/{id}/fee', [EmployeeFeeController::class, 'ticket'])
                    ->whereNumber('id')
                    ->name('tickets.fee');
            });
    });

/*
|--------------------------------------------------------------------------
| SPA
|--------------------------------------------------------------------------
| Route bernama "login" dibutuhkan oleh middleware auth Laravel; tampilannya
| tetap dirender oleh Vue Router. Halaman HTML-nya membawa data merek.
*/
Route::get('/login', SpaController::class)->name('login');

// Semua URL non-API dirender oleh shell Vue (resources/views/app.blade.php).
Route::get('/{any?}', SpaController::class)
    ->where('any', '^(?!api|storage|up|build|sanctum).*$')
    ->name('spa');
