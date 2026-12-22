<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Subida de imágenes (producto/logo): acepta fotos grandes de celular,
 * las convierte a WebP redimensionadas y guarda solo el WebP en el disco
 * público. Sin GD/WebP disponible, guarda el original tal cual.
 */
class ImageUploadService
{
    /**
     * Guarda la imagen en $folder del disco público y devuelve la ruta
     * relativa (ej. "products/abc.webp" o solo el nombre si $nameOnly).
     */
    public function store(UploadedFile $file, string $folder, int $maxDimension = 1600): string
    {
        $folder = trim($folder, '/');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');

        // SVG es vector: se guarda tal cual, no se rasteriza.
        if ($extension === 'svg' || ! function_exists('imagewebp')) {
            $name = Str::random(40).'.'.$extension;
            Storage::disk('public')->putFileAs($folder, $file, $name);

            return $folder.'/'.$name;
        }

        $image = @imagecreatefromstring(file_get_contents($file->getRealPath()));
        if ($image === false) {
            $name = Str::random(40).'.'.$extension;
            Storage::disk('public')->putFileAs($folder, $file, $name);

            return $folder.'/'.$name;
        }

        // Respeta orientación EXIF de fotos de celular.
        if (in_array($extension, ['jpg', 'jpeg'], true) && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file->getRealPath());
            $orientation = $exif['Orientation'] ?? 1;
            $angle = match ((int) $orientation) {
                3 => 180,
                6 => -90,
                8 => 90,
                default => 0,
            };
            if ($angle !== 0) {
                $rotated = imagerotate($image, $angle, 0);
                if ($rotated !== false) {
                    imagedestroy($image);
                    $image = $rotated;
                }
            }
        }

        $width = imagesx($image);
        $height = imagesy($image);
        if (max($width, $height) > $maxDimension) {
            $scale = $maxDimension / max($width, $height);
            $resized = imagescale($image, (int) round($width * $scale), (int) round($height * $scale));
            if ($resized !== false) {
                imagedestroy($image);
                $image = $resized;
            }
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();
        imagewebp($image, null, 82);
        $webp = ob_get_clean();
        imagedestroy($image);

        $name = Str::random(40).'.webp';
        Storage::disk('public')->put($folder.'/'.$name, $webp);

        return $folder.'/'.$name;
    }

    /**
     * Igual que store() pero desde bytes descargados (import CSV por URL).
     * Devuelve null si el contenido no es una imagen raster válida.
     */
    public function storeContents(string $contents, string $folder, int $maxDimension = 1600): ?string
    {
        if (! function_exists('imagewebp')) {
            return null;
        }
        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            return null;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        if (max($width, $height) > $maxDimension) {
            $scale = $maxDimension / max($width, $height);
            $resized = imagescale($image, (int) round($width * $scale), (int) round($height * $scale));
            if ($resized !== false) {
                imagedestroy($image);
                $image = $resized;
            }
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        imagewebp($image, null, 82);
        $webp = ob_get_clean();
        imagedestroy($image);
        if ($webp === false || $webp === '') {
            return null;
        }
        $name = Str::random(40).'.webp';
        Storage::disk('public')->put(trim($folder, '/').'/'.$name, $webp);

        return trim($folder, '/').'/'.$name;
    }
}
