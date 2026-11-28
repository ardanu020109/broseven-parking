<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parking_transactions', function (Blueprint $table) {
            $table->id();

            // Identitas karcis
            $table->string('ticket_number', 32)->unique();
            $table->string('qr_token', 64)->unique();

            // Relasi
            $table->foreignId('location_id')->nullable()
                ->constrained('parking_locations')->restrictOnDelete();
            $table->foreignId('employee_id')
                ->constrained('users')->restrictOnDelete();

            // Data kendaraan
            $table->string('plate_number', 20);
            $table->string('plate_number_normalized', 20)->index();
            $table->string('vehicle_type', 20);
            $table->string('vehicle_note')->nullable();

            // Waktu
            $table->dateTime('entry_at');
            $table->dateTime('exit_at')->nullable();

            // Status
            $table->string('ticket_status', 20)->default('active');
            $table->string('payment_status', 20)->default('unpaid');

            // Snapshot tarif saat kendaraan masuk
            $table->foreignId('parking_rate_id')->nullable()
                ->constrained('parking_rates')->nullOnDelete();
            $table->unsignedInteger('rate_per_hour');
            $table->unsignedInteger('minimum_fee')->default(0);
            $table->unsignedSmallInteger('grace_period_minutes')->default(0);
            $table->unsignedSmallInteger('rounding_minutes')->default(60);

            // Hasil perhitungan saat kendaraan keluar
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->unsignedInteger('total_fee')->nullable();

            // Pembatalan
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();

            $table->timestamps();

            // Satu nomor polisi tidak boleh punya dua karcis aktif sekaligus.
            // Kolom virtual bernilai NULL jika karcis tidak aktif, dan MySQL
            // mengizinkan banyak NULL pada unique index.
            $table->string('active_plate_key', 20)->nullable()
                ->virtualAs("CASE WHEN ticket_status = 'active' THEN plate_number_normalized ELSE NULL END")
                ->unique();

            $table->index(['employee_id', 'entry_at']);
            $table->index(['ticket_status', 'payment_status']);
            $table->index('entry_at');
            $table->index('exit_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parking_transactions');
    }
};
