<?php

namespace App\Support;

use App\Models\User;

class AccountBlock
{
    /**
     * Isi respons 403 untuk akun yang tidak boleh login.
     *
     * @return array{message: string, code: string, reason: ?string}
     */
    public static function payload(User $user): array
    {
        [$code, $message] = match ($user->status) {
            User::STATUS_PENDING => [
                'account_pending',
                'Akun Anda sedang menunggu persetujuan super admin. Anda dapat login setelah akun disetujui.',
            ],
            User::STATUS_REJECTED => [
                'account_rejected',
                'Pendaftaran akun Anda ditolak.',
            ],
            default => [
                'account_inactive',
                'Akun Anda dinonaktifkan. Hubungi super admin untuk mengaktifkannya kembali.',
            ],
        };

        return [
            'message' => $message,
            'code' => $code,
            'reason' => $user->isRejected() ? $user->rejection_reason : null,
        ];
    }
}
