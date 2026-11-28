<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SPA Catch-All
|--------------------------------------------------------------------------
| Semua URL non-API dirender oleh shell Vue (resources/views/app.blade.php).
| Routing halaman ditangani oleh Vue Router.
*/
Route::view('/{any?}', 'app')
    ->where('any', '^(?!api|storage|up|build|sanctum).*$')
    ->name('spa');
