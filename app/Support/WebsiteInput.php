<?php

namespace App\Support;

/** Perapian teks isian pengaturan website. Hasil kosong menjadi null. */
final class WebsiteInput
{
    /** Satu baris: karakter kontrol dan lipatan spasi dibuang. */
    public static function line(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $value));

        return $value === '' ? null : $value;
    }

    /** Beberapa baris: baris baru dipertahankan (maksimal satu baris kosong berturutan). */
    public static function block(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $value);
        $value = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/', '', $value);
        $value = (string) preg_replace('/ {2,}/', ' ', $value);
        $value = (string) preg_replace('/ *\n */', "\n", $value);
        $value = (string) preg_replace('/\n{3,}/', "\n\n", $value);
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
