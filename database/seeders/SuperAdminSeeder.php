<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $name = config('broseven.super_admin.name');
        $email = config('broseven.super_admin.email');
        $phone = config('broseven.super_admin.phone');
        $password = config('broseven.super_admin.password');

        if (! $email || ! $password) {
            $this->command?->warn('SUPERADMIN_EMAIL / SUPERADMIN_PASSWORD belum diisi di .env. Super admin tidak dibuat.');

            return;
        }

        // Tidak menimpa akun yang sudah ada, sehingga seeder aman dijalankan ulang.
        if (User::query()->where('email', $email)->exists()) {
            $this->command?->info("Akun {$email} sudah ada. Dilewati.");

            return;
        }

        $user = new User([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password' => $password, // di-hash otomatis oleh cast "hashed"
        ]);

        $user->forceFill([
            'role' => User::ROLE_SUPER_ADMIN,
            'status' => User::STATUS_ACTIVE,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ])->save();

        $this->command?->info("Super admin dibuat: {$email}");
    }
}
