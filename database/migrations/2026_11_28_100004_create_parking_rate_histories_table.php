<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parking_rate_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parking_rate_id')->nullable()->constrained('parking_rates')->nullOnDelete();
            $table->string('vehicle_type', 20);
            $table->string('action', 20); // created, updated, deactivated
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['vehicle_type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parking_rate_histories');
    }
};
