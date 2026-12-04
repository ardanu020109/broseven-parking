<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\AccountInput;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class CreateAdmin extends Command
{
    protected $signature = 'broseven:create-admin
                            {--name= : Nama lengkap}
                            {--email= : Alamat email (dipakai untuk login)}
                            {--phone= : Nomor telepon (opsional)}';

    protected $description = 'Membuat akun super admin aktif. Password diminta lewat prompt tersembunyi.';

    /** Password yang dikenal dari lingkungan pengembangan dan tidak boleh dipakai. */
    private const BLOCKED_PASSWORDS = ['BroSeven@2026', 'Demo12345', 'Rahasia123', 'password'];

    private const DEV_ADMIN_EMAIL = 'admin@broseven.test';

    public function handle(): int
    {
        $input = AccountInput::clean([
            'name' => $this->option('name') ?: $this->ask('Nama lengkap'),
            'email' => $this->option('email') ?: $this->ask('Email'),
            'phone' => $this->option('phone') ?? $this->ask('Nomor telepon (opsional, Enter untuk melewati)'),
        ]);

        $identity = Validator::make($input, [
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'regex:' . AccountInput::PHONE_PATTERN],
        ], [
            'email.unique' => 'Email sudah digunakan. Untuk akun yang sudah ada, pakai menu Pengguna lalu Reset Password.',
            'phone.regex' => 'Format nomor telepon tidak valid. Contoh: 081234567890.',
        ]);

        if ($identity->fails()) {
            return $this->reject($identity->errors()->all());
        }

        $this->line('Password minimal 12 karakter berisi huruf besar, huruf kecil, angka, dan simbol.');

        $password = (string) $this->secret('Password');
        $confirmation = (string) $this->secret('Ulangi password');

        $passwordCheck = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirmation],
            ['password' => [
                'required',
                'confirmed',
                Password::min(12)->letters()->mixedCase()->numbers()->symbols(),
                Rule::notIn(self::BLOCKED_PASSWORDS),
            ]],
            ['password.not_in' => 'Password ini termasuk password bawaan pengembangan dan tidak boleh dipakai.'],
            ['password' => 'password']
        );

        if ($passwordCheck->fails()) {
            return $this->reject($passwordCheck->errors()->all());
        }

        $user = new User();
        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            'phone' => $input['phone'] ?? null,
            'password' => $password,
            'role' => 'super_admin',
            'status' => 'active',
            'approved_at' => now(),
        ])->save();

        ActivityLog::record('user.created', "Akun super admin {$user->name} dibuat lewat konsol server", $user, [], null);

        $this->info("Super admin dibuat: {$user->name} <{$user->email}>");

        $this->retireDevelopmentAdmin($user);

        return self::SUCCESS;
    }

    private function retireDevelopmentAdmin(User $newAdmin): void
    {
        $dev = User::query()
            ->where('email', self::DEV_ADMIN_EMAIL)
            ->where('status', 'active')
            ->where('id', '!=', $newAdmin->id)
            ->first();

        if (! $dev) {
            return;
        }

        if (! $this->confirm('Nonaktifkan akun pengembangan ' . self::DEV_ADMIN_EMAIL . ' sekarang?', true)) {
            $this->warn('Akun pengembangan masih aktif. Nonaktifkan lewat menu Pengguna sebelum aplikasi dipakai.');

            return;
        }

        $dev->forceFill(['status' => 'inactive']);
        $dev->setRememberToken(Str::random(60));
        $dev->save();

        DB::table('sessions')->where('user_id', $dev->id)->delete();

        ActivityLog::record('user.deactivated', "Akun {$dev->name} dinonaktifkan", $dev, [], $newAdmin);

        $this->info('Akun pengembangan dinonaktifkan.');
    }

    /** @param  array<int, string>  $messages */
    private function reject(array $messages): int
    {
        foreach ($messages as $message) {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
