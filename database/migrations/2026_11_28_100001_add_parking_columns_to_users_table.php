<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->after('email');
            $table->string('role', 20)->default('employee')->after('phone');
            $table->string('status', 20)->default('pending')->after('role');
            $table->boolean('can_view_all_transactions')->default(false)->after('status');
            $table->text('rejection_reason')->nullable()->after('can_view_all_transactions');
            $table->foreignId('approved_by')->nullable()->after('rejection_reason')
                ->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable()->after('approved_by');
            $table->string('avatar_path')->nullable()->after('approved_at');
            $table->dateTime('last_login_at')->nullable()->after('avatar_path');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');

            $table->index(['role', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['approved_by']);
            $table->dropIndex(['role', 'status']);
            $table->dropIndex(['status']);
            $table->dropColumn([
                'phone',
                'role',
                'status',
                'can_view_all_transactions',
                'rejection_reason',
                'approved_by',
                'approved_at',
                'avatar_path',
                'last_login_at',
                'last_login_ip',
            ]);
        });
    }
};
