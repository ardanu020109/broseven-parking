<?php

namespace App\Support;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Mengolah ulang gambar unggahan menjadi PNG baru. Dengan begitu metadata dan
 * muatan tersembunyi dari file asli tidak pernah ikut tersimpan.
 */
final class ImageProcessor
{
    /** Muat dalam kotak $max x $max (tidak dibesarkan), transparansi dipertahankan. */
    public static function fitPng(UploadedFile $file, int $max, string $field = 'image'): string
    {
        $source = self::load($file, $field);
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $max / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $canvas = self::canvas($newWidth, $newHeight);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return self::encode($canvas);
    }

    /** Dipotong persegi dari tengah, lalu diubah ke ukuran $size x $size. */
    public static function squarePng(UploadedFile $file, int $size, string $field = 'image'): string
    {
        $source = self::load($file, $field);
        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);

        $canvas = self::canvas($size, $size);
        imagecopyresampled($canvas, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $size, $size, $side, $side);

        return self::encode($canvas);
    }

    private static function load(UploadedFile $file, string $field): GdImage
    {
        if (! extension_loaded('gd')) {
            throw ValidationException::withMessages([
                $field => 'Server belum mendukung pengolahan gambar (ekstensi GD belum aktif).',
            ]);
        }

        $image = @imagecreatefromstring((string) $file->get());

        if ($image === false) {
            throw ValidationException::withMessages([
                $field => 'Gambar tidak dapat diproses. Gunakan file PNG, JPG, atau WebP lain.',
            ]);
        }

        return $image;
    }

    private static function canvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 255, 255, 255, 127));

        return $canvas;
    }

    private static function encode(GdImage $canvas): string
    {
        ob_start();
        imagepng($canvas, null, 6);

        return (string) ob_get_clean();
    }
}
