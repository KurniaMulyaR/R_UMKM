<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Penyimpanan gambar toko (logo, sampul, galeri, foto produk) di disk privat; disajikan lewat controller. */
class SiteImages
{
    public static function store(string $tenantId, UploadedFile $file, string $kind, int $maxWidth): string
    {
        $dir = 'site/'.$tenantId;
        $name = $kind.'-'.Str::lower(Str::random(10));
        if (function_exists('imagewebp') && function_exists('imagecreatefromstring')) {
            $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
            if ($image !== false) {
                if (imagesx($image) > $maxWidth) {
                    $image = imagescale($image, $maxWidth) ?: $image;
                }
                imagepalettetotruecolor($image);
                imagealphablending($image, true);
                imagesavealpha($image, true);
                ob_start();
                imagewebp($image, null, 82);
                $binary = (string) ob_get_clean();
                if ($binary !== '') {
                    Storage::disk('local')->put($dir.'/'.$name.'.webp', $binary);

                    return $dir.'/'.$name.'.webp';
                }
            }
        }
        $extension = $file->guessExtension() ?: 'jpg';
        Storage::disk('local')->putFileAs($dir, $file, $name.'.'.$extension);

        return $dir.'/'.$name.'.'.$extension;
    }

    /** Hanya berkas di folder toko itu sendiri yang boleh dihapus. */
    public static function delete(string $tenantId, ?string $path): void
    {
        if ($path && str_starts_with($path, 'site/'.$tenantId.'/')) {
            Storage::disk('local')->delete($path);
        }
    }
}
