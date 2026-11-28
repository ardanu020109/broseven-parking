<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\CurrentUserController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Middleware\EnsureAccountIsActive;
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
| SPA
|--------------------------------------------------------------------------
| Route bernama "login" dibutuhkan oleh middleware auth Laravel; tampilannya
| tetap dirender oleh Vue Router.
*/
Route::view('/login', 'app')->name('login');

// Semua URL non-API dirender oleh shell Vue (resources/views/app.blade.php).
Route::view('/{any?}', 'app')
    ->where('any', '^(?!api|storage|up|build|sanctum).*$')
    ->name('spa');
