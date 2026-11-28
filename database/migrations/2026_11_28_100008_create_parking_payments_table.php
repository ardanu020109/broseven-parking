<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parking_payments', function (Blueprint $table) {
            $table->id();
            $table->string('payment_number', 32)->unique();

            // unique: satu transaksi hanya boleh dibayar satu kali
            $table->foreignId('parking_transaction_id')->unique()
                ->constrained('parking_transactions')->restrictOnDelete();
            $table->foreignId('employee_id')
                ->constrained('users')->restrictOnDelete();

            $table->string('method', 20); // cash, qris, debit, other
            $table->unsignedInteger('amount');
            $table->unsignedInteger('amount_received')->nullable();
            $table->unsignedInteger('change_amount')->default(0);
            $table->string('reference_note')->nullable();
            $table->unsignedInteger('duration_minutes');
            $table->dateTime('paid_at');
            $table->timestamps();

            $table->index('method');
            $table->index('paid_at');
            $table->index(['employee_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parking_payments');
    }
};
