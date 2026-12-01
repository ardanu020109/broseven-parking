<?php

namespace App\Support;

use Illuminate\Support\Str;

final class AccountInput
{
    /** 08xxxxxxxxxx, 628xxxxxxxxxx, atau +628xxxxxxxxxx. */
    public const PHONE_PATTERN = '/^(\+62|62|0)8[1-9][0-9]{6,11}$/';

    /**
     * Merapikan nama, email, dan nomor telepon dari input mentah.
     * Hanya kunci yang ada di input yang diproses.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function clean(array $input): array
    {
        $clean = [];

        if (isset($input['name']) && is_string($input['name'])) {
            $clean['name'] = trim((string) preg_replace('/\s+/', ' ', $input['name']));
        }

        if (isset($input['email']) && is_string($input['email'])) {
            $clean['email'] = Str::lower(trim($input['email']));
        }

        if (array_key_exists('phone', $input) && is_string($input['phone'])) {
            $phone = (string) preg_replace('/[\s\-\.\(\)]/', '', $input['phone']);
            $clean['phone'] = $phone === '' ? null : $phone;
        }

        return $clean;
    }
}
