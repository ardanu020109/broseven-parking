<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_sequences', function (Blueprint $table) {
            $table->id();
            // 'ticket' untuk nomor karcis, 'payment' untuk nomor pembayaran
            $table->string('name', 30)->unique();
            $table->string('prefix', 10);
            $table->unsignedTinyInteger('digits')->default(5);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_sequences');
    }
};
