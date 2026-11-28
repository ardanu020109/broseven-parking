<?php

namespace App\Providers;

use App\Models\ParkingPayment;
use App\Models\ParkingRate;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Models\WebsiteSetting;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Nama pendek untuk relasi polymorphic (activity_logs, notifications),
        // sehingga database tidak menyimpan nama class PHP lengkap.
        Relation::enforceMorphMap([
            'user' => User::class,
            'parking_transaction' => ParkingTransaction::class,
            'parking_payment' => ParkingPayment::class,
            'parking_rate' => ParkingRate::class,
            'website_setting' => WebsiteSetting::class,
        ]);
    }
}
