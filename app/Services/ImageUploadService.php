<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

class ImageUploadService
{
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public const MAX_BASE64_LENGTH = 7_000_000;

    /**
     * Mengunggah gambar (dari UploadedFile atau Base64 Data URL) dan mengompresnya menjadi format .webp valid.
     * Jika input sudah berupa path/URL biasa (misal: "/images/32.webp"), dikembalikan apa adanya.
     */
    public function uploadAndConvertToWebp(
        UploadedFile|string|null $input,
        string $folder = 'uploads',
        int $maxWidth = 1600,
        int $quality = 90
    ): ?string {
        if ($input === null || $input === '') {
            return null;
        }

        if ($input instanceof UploadedFile) {
            if ($input->getSize() !== false && $input->getSize() > self::MAX_IMAGE_BYTES) {
                throw new InvalidArgumentException('Ukuran gambar maksimal 5 MB.');
            }
            $rawBytes = (string) file_get_contents($input->getRealPath());
        } elseif ($this->isBase64Image($input)) {
            $rawBytes = $this->decodeBase64Image($input);
        } else {
            // Sudah berupa URL atau path statis (misal: /images/32.webp atau https://...)
            return trim($input);
        }

        $webpBytes = $this->convertBytesToWebp($rawBytes, $maxWidth, $quality);

        $cleanFolder = trim($folder, '/');
        $filename = Str::uuid()->toString().'.webp';
        $relativePath = "{$cleanFolder}/{$filename}";

        if (! Storage::disk('public')->put($relativePath, $webpBytes)) {
            throw new RuntimeException('Gambar belum dapat disimpan.');
        }

        return '/storage/'.$relativePath;
    }

    /**
     * Menghapus file gambar .webp lama dari storage publik jika bukan aset statis bawaan (/images/...).
     */
    public function deleteStoredImage(?string $path): void
    {
        if (empty($path) || ! str_starts_with($path, '/storage/')) {
            return;
        }

        $relativePath = ltrim(substr($path, strlen('/storage/')), '/');

        if ($relativePath !== '' && Storage::disk('public')->exists($relativePath)) {
            Storage::disk('public')->delete($relativePath);
        }
    }

    public function deleteStoredImageWhenUnused(?string $path): void
    {
        if ($path === null || ! str_starts_with($path, '/storage/')) {
            return;
        }

        DB::afterCommit(function () use ($path): void {
            $references = [
                'school_profile' => 'logo_url',
                'programs' => 'image_url',
                'extracurriculars' => 'image_url',
                'spmb' => 'brochure_url',
                'news' => 'image_url',
                'gallery' => 'image_url',
                'teachers' => 'image',
            ];

            foreach ($references as $table => $column) {
                if (DB::table($table)->where($column, $path)->exists()) {
                    return;
                }
            }

            if (DB::table('site_content')->pluck('value')->contains(
                fn (string $json) => str_contains($json, $path) || str_contains($json, rawurlencode($path)),
            )) {
                return;
            }

            $this->deleteStoredImage($path);
        });
    }

    /**
     * Memeriksa apakah string merupakan Data URL gambar Base64 (seperti dari FileReader.readAsDataURL di frontend).
     */
    public function isBase64Image(string $value): bool
    {
        return (bool) preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,/i', trim($value));
    }

    /**
     * Memeriksa apakah byte sudah merupakan file WebP valid (header RIFF....WEBP).
     */
    public function isValidWebpBytes(string $bytes): bool
    {
        return strlen($bytes) >= 12
            && substr($bytes, 0, 4) === 'RIFF'
            && substr($bytes, 8, 4) === 'WEBP';
    }

    /**
     * Mendekode Data URL Base64 menjadi binary gambar mentah.
     *
     * @throws InvalidArgumentException
     */
    protected function decodeBase64Image(string $dataUrl): string
    {
        $trimmed = trim($dataUrl);

        if (strlen($trimmed) > self::MAX_BASE64_LENGTH) {
            throw new InvalidArgumentException('Ukuran gambar maksimal 5 MB.');
        }

        $parts = explode(',', $trimmed, 2);

        if (count($parts) !== 2) {
            throw new InvalidArgumentException('Format gambar Base64 tidak valid.');
        }

        $decoded = base64_decode($parts[1], true);

        if ($decoded === false || $decoded === '') {
            throw new InvalidArgumentException('Gagal mendekode data gambar Base64.');
        }

        if (strlen($decoded) > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('Ukuran gambar maksimal 5 MB.');
        }

        return $decoded;
    }

    /**
     * Mengonversi dan mengompres byte gambar menjadi format WebP asli yang valid.
     * Urutan engine: PHP GD, lalu Python Pillow. Gambar WebP yang valid dapat disimpan apa adanya.
     */
    protected function convertBytesToWebp(string $rawBytes, int $maxWidth, int $quality): string
    {
        // 1. Coba PHP GD native jika imagewebp tersedia (hosting produksi / PHP penuh)
        $gdResult = $this->convertWithNativeGd($rawBytes, $maxWidth, $quality);
        if ($gdResult !== null && $this->isValidWebpBytes($gdResult)) {
            return $gdResult;
        }

        // 2. Fallback Python Pillow (mendukung EXIF orientation, alpha quality 100, method 6)
        $pillowResult = $this->convertWithPythonPillow($rawBytes, $maxWidth, $quality);
        if ($pillowResult !== null && $this->isValidWebpBytes($pillowResult)) {
            return $pillowResult;
        }

        // 3. Fallback jika input memang sudah WebP valid
        if ($this->isValidWebpBytes($rawBytes)) {
            return $rawBytes;
        }

        throw new InvalidArgumentException('Gambar tidak dapat dibaca atau dikonversi ke WebP.');
    }

    /**
     * Konversi menggunakan ekstensi GD bawaan PHP.
     */
    protected function convertWithNativeGd(string $rawBytes, int $maxWidth, int $quality): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            return null;
        }

        $image = @imagecreatefromstring($rawBytes);

        if ($image === false) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);

        if ($maxWidth > 0 && $width > $maxWidth) {
            $newHeight = (int) round(($height * $maxWidth) / $width);
            $scaled = imagescale($image, $maxWidth, max(1, $newHeight));
            if ($scaled !== false) {
                imagedestroy($image);
                $image = $scaled;
            }
        }

        if (function_exists('imagepalettetotruecolor')) {
            @imagepalettetotruecolor($image);
        }
        @imagealphablending($image, true);
        @imagesavealpha($image, true);

        ob_start();
        $success = @imagewebp($image, null, $quality);
        $webpData = (string) ob_get_clean();

        imagedestroy($image);

        return ($success && $webpData !== '') ? $webpData : null;
    }

    /**
     * Konversi menggunakan Python Pillow saat PHP CLI lokal (misal herd-lite) tidak memiliki libwebp.
     */
    protected function convertWithPythonPillow(string $rawBytes, int $maxWidth, int $quality): ?string
    {
        $tmpDir = sys_get_temp_dir();
        $baseName = 'wd_webp_'.Str::uuid()->toString();
        $srcPath = $tmpDir.DIRECTORY_SEPARATOR.$baseName.'.src';
        $dstPath = $tmpDir.DIRECTORY_SEPARATOR.$baseName.'.webp';

        if (@file_put_contents($srcPath, $rawBytes) === false) {
            return null;
        }

        $script = <<<'PY'
import sys
from PIL import Image, ImageOps

src, dst, max_w, quality = sys.argv[1], sys.argv[2], int(sys.argv[3]), int(sys.argv[4])
img = Image.open(src)
img = ImageOps.exif_transpose(img)
if max_w > 0 and img.width > max_w:
    new_h = max(1, round(img.height * max_w / img.width))
    img = img.resize((max_w, new_h), Image.Resampling.LANCZOS)
if img.mode not in ("RGB", "RGBA"):
    img = img.convert("RGBA" if "A" in img.getbands() or "transparency" in img.info else "RGB")
img.save(dst, "WEBP", quality=quality, method=6)
PY;

        try {
            $process = new Process(['python', '-c', $script, $srcPath, $dstPath, (string) $maxWidth, (string) $quality]);
            $process->setTimeout(15);
            $process->run();

            if ($process->isSuccessful() && is_file($dstPath)) {
                $webpData = file_get_contents($dstPath);

                return $webpData !== false ? $webpData : null;
            }
        } catch (\Throwable) {
            // Abaikan jika python tidak tersedia di environment
        } finally {
            @unlink($srcPath);
            @unlink($dstPath);
        }

        return null;
    }
}
