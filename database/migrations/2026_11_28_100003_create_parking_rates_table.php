<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parking_rates', function (Blueprint $table) {
            $table->id();
            $table->string('vehicle_type', 20);
            $table->unsignedInteger('rate_per_hour');
            $table->unsignedInteger('minimum_fee')->default(0);
            $table->unsignedSmallInteger('grace_period_minutes')->default(0);
            // Pembulatan durasi ke atas per N menit. 60 = per jam.
            $table->unsignedSmallInteger('rounding_minutes')->default(60);
            $table->dateTime('effective_from');
            $table->dateTime('ended_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vehicle_type', 'is_active', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parking_rates');
    }
};
