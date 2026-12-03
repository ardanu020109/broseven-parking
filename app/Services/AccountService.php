<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountService
{
    public const AVATAR_DISK = 'public';

    public const AVATAR_DIR = 'avatars';

    public const AVATAR_SIZE = 256;

    /**
     * Mengubah profil sendiri. Hanya nama, email, dan telepon; kolom lain
     * (role, status, hak akses) tidak pernah tersentuh.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateProfile(User $user, array $data): User
    {
        $user->fill(Arr::only($data, ['name', 'email', 'phone']));

        $changes = [];

        foreach ($user->getDirty() as $key => $new) {
            $changes[$key] = [$user->getOriginal($key), $new];
        }

        if ($changes === []) {
            return $user;
        }

        try {
            $user->save();
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'email')) {
                throw ValidationException::withMessages(['email' => 'Email sudah digunakan.']);
            }

            throw $e;
        }

        ActivityLog::record(
            'account.profile_updated',
            'Profil akun diperbarui (' . implode(', ', array_keys($changes)) . ')',
            $user,
            ['changed' => $changes],
            $user
        );

        return $user;
    }

    /**
     * Mengganti password. Sesi di perangkat lain dan token "ingat saya"
     * diakhiri; sesi yang sedang dipakai dipertahankan.
     */
    public function changePassword(User $user, string $password, string $currentSessionId): void
    {
        $user->forceFill(['password' => $password, 'must_change_password' => false]);
        $user->setRememberToken(Str::random(60));
        $user->save();

        DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $currentSessionId)
            ->delete();

        ActivityLog::record('account.password_changed', 'Password diubah', $user, [], $user);
    }

    /**
     * Menyimpan foto profil. File diolah ulang: dipotong persegi dari tengah,
     * diubah menjadi JPEG 256x256, dan diberi nama acak. Metadata dan muatan
     * tersembunyi dari file asli tidak ikut tersimpan.
     */
    public function storeAvatar(User $user, UploadedFile $file): User
    {
        if (! extension_loaded('gd')) {
            throw ValidationException::withMessages([
                'avatar' => 'Server belum mendukung pengolahan gambar (ekstensi GD belum aktif).',
            ]);
        }

        $source = @imagecreatefromstring((string) $file->get());

        if ($source === false) {
            throw ValidationException::withMessages(['avatar' => 'Gambar tidak dapat diproses. Gunakan file JPG, PNG, atau WebP lain.']);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $size = self::AVATAR_SIZE;

        $canvas = imagecreatetruecolor($size, $size);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $size, $size, $side, $side);

        ob_start();
        imagejpeg($canvas, null, 85);
        $jpeg = (string) ob_get_clean();

        imagedestroy($source);
        imagedestroy($canvas);

        $path = self::AVATAR_DIR . '/' . Str::random(40) . '.jpg';
        $previous = $user->avatar_path;

        Storage::disk(self::AVATAR_DISK)->put($path, $jpeg);

        $user->fill(['avatar_path' => $path])->save();

        if ($previous) {
            Storage::disk(self::AVATAR_DISK)->delete($previous);
        }

        ActivityLog::record('account.avatar_updated', 'Foto profil diperbarui', $user, [], $user);

        return $user;
    }

    public function removeAvatar(User $user): User
    {
        $previous = $user->avatar_path;

        if (! $previous) {
            return $user;
        }

        $user->fill(['avatar_path' => null])->save();

        Storage::disk(self::AVATAR_DISK)->delete($previous);

        ActivityLog::record('account.avatar_removed', 'Foto profil dihapus', $user, [], $user);

        return $user;
    }
}
