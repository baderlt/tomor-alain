<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class ImageService
{
    public const MAX_SOURCE_BYTES = 52_428_800;

    public const MAX_PIXELS = 40_000_000;

    private const PROFILES = [
        'products' => [160 => 25_000, 480 => 70_000, 800 => 130_000, 1200 => 220_000],
        'variants' => [160 => 25_000, 480 => 70_000, 800 => 130_000, 1200 => 220_000],
        'categories' => [160 => 25_000, 480 => 70_000, 800 => 130_000],
        // Hero images dominate mobile LCP. Keep dedicated phone candidates small
        // enough for constrained connections while retaining larger desktop files.
        'banners' => [640 => 160_000, 1200 => 300_000, 1920 => 420_000],
        'branding' => [160 => 40_000, 480 => 100_000, 1000 => 250_000],
    ];

    public function store(UploadedFile $file, string $directory): string
    {
        $directory = trim($directory, '/');
        $profile = self::PROFILES[$directory] ?? [480 => 90_000, 1200 => 300_000];
        $this->assertSafeSource($file);
        $uuid = (string) Str::uuid();
        $written = [];

        try {
            if (extension_loaded('imagick')) {
                $this->createWithImagick($file->getRealPath(), $directory, $uuid, $profile, $written);
            } else {
                $this->createWithGd($file, $directory, $uuid, $profile, $written);
            }
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($written);
            throw new RuntimeException('The uploaded image could not be optimized safely.', previous: $exception);
        }

        if ($written === []) {
            throw new RuntimeException('No responsive image derivatives were created.');
        }

        return end($written);
    }

    public function delete(?string $path): void
    {
        if ($path) {
            Storage::disk('public')->delete($this->derivativePaths($path));
        }
    }

    public function url(?string $path, int $width): ?string
    {
        if (! $path) {
            return null;
        }

        return asset('storage/'.$this->pathForWidth($path, $width));
    }

    public function srcset(?string $path, array $widths): ?string
    {
        if (! $path) {
            return null;
        }

        return collect($widths)
            ->map(fn (int $width) => $this->url($path, $width).' '.$width.'w')
            ->implode(', ');
    }

    public function pathForWidth(string $path, int $width): string
    {
        return preg_replace('/-(?:160|480|640|800|1000|1200|1920)\.webp$/', '-'.$width.'.webp', $path) ?: $path;
    }

    public function derivativePaths(string $path): array
    {
        $paths = [$path];
        foreach ([160, 480, 640, 800, 1000, 1200, 1920] as $width) {
            $paths[] = $this->pathForWidth($path, $width);
        }

        return array_values(array_unique($paths));
    }

    public function isOptimized(string $path, string $directory): bool
    {
        $widths = array_keys(self::PROFILES[$directory] ?? []);
        if ($widths === [] || ! preg_match('/-(?:'.implode('|', $widths).')\.webp$/', $path)) {
            return false;
        }

        return collect($widths)->every(fn (int $width) => Storage::disk('public')->exists($this->pathForWidth($path, $width)));
    }

    private function assertSafeSource(UploadedFile $file): void
    {
        if (! $file->isValid() || $file->getSize() > self::MAX_SOURCE_BYTES) {
            throw new RuntimeException('The source image is invalid or exceeds 50 MB.');
        }
        $info = @getimagesize($file->getRealPath());
        $mime = $info['mime'] ?? null;
        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || $width < 1 || $height < 1) {
            throw new RuntimeException('The source is not a supported decoded image.');
        }
        if ($width > 12_000 || $height > 12_000 || $width * $height > self::MAX_PIXELS) {
            throw new RuntimeException('The image dimensions exceed the safe processing limit.');
        }
    }

    private function createWithImagick(string $sourcePath, string $directory, string $uuid, array $profile, array &$written): void
    {
        $image = new \Imagick;
        $image->setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 256 * 1024 * 1024);
        $image->setResourceLimit(\Imagick::RESOURCETYPE_MAP, 512 * 1024 * 1024);
        $image->readImage($sourcePath);
        $image->setIteratorIndex(0);
        $image->autoOrient();
        $image->stripImage();
        $image->setImageColorspace(\Imagick::COLORSPACE_SRGB);
        foreach ($profile as $width => $targetBytes) {
            $copy = clone $image;
            if ($copy->getImageWidth() > $width) {
                $copy->thumbnailImage($width, 0, true, true);
            }
            $copy->setImageFormat('webp');
            $blob = $this->encodeImagick($copy, $targetBytes);
            $copy->clear();
            $this->write($directory, $uuid, $width, $blob, $written);
        }
        $image->clear();
    }

    private function encodeImagick(\Imagick $image, int $targetBytes): string
    {
        $best = '';
        foreach ([80, 74, 68, 62, 56, 50, 44, 38] as $quality) {
            $image->setImageCompressionQuality($quality);
            $image->setOption('webp:method', '5');
            $candidate = $image->getImagesBlob();
            if ($best === '' || strlen($candidate) < strlen($best)) {
                $best = $candidate;
            }
            if (strlen($candidate) <= $targetBytes) {
                break;
            }
        }

        return $best;
    }

    private function createWithGd(UploadedFile $file, string $directory, string $uuid, array $profile, array &$written): void
    {
        $contents = file_get_contents($file->getRealPath(), false, null, 0, self::MAX_SOURCE_BYTES + 1);
        $source = is_string($contents) ? @imagecreatefromstring($contents) : false;
        unset($contents);
        if (! $source) {
            throw new RuntimeException('GD could not decode the source.');
        }
        $source = $this->orientJpeg($source, $file);
        foreach ($profile as $width => $targetBytes) {
            $targetWidth = min($width, imagesx($source));
            $targetHeight = max(1, (int) round(imagesy($source) * ($targetWidth / imagesx($source))));
            $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, imagesx($source), imagesy($source));
            $blob = $this->encodeGd($canvas, $targetBytes);
            imagedestroy($canvas);
            $this->write($directory, $uuid, $width, $blob, $written);
        }
        imagedestroy($source);
    }

    private function encodeGd(\GdImage $image, int $targetBytes): string
    {
        $best = '';
        foreach ([80, 74, 68, 62, 56, 50, 44, 38] as $quality) {
            ob_start();
            $ok = imagewebp($image, null, $quality);
            $candidate = ob_get_clean();
            if ($ok && is_string($candidate) && ($best === '' || strlen($candidate) < strlen($best))) {
                $best = $candidate;
            }
            if ($ok && strlen((string) $candidate) <= $targetBytes) {
                break;
            }
        }
        if ($best === '') {
            throw new RuntimeException('GD could not encode WebP.');
        }

        return $best;
    }

    private function write(string $directory, string $uuid, int $width, string $blob, array &$written): void
    {
        $path = "{$directory}/{$uuid}-{$width}.webp";
        if (! Storage::disk('public')->put($path, $blob)) {
            throw new RuntimeException('A derivative could not be stored.');
        }
        $written[] = $path;
    }

    private function orientJpeg(\GdImage $image, UploadedFile $file): \GdImage
    {
        if ($file->getMimeType() !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }
        $orientation = (int) ((@exif_read_data($file->getRealPath()))['Orientation'] ?? 1);
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => false,
        };
        if ($rotated instanceof \GdImage) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }
}
