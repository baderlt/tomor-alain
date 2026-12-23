<?php

namespace Tests\Feature;

use App\Services\ImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ImageServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public static function images(): iterable
    {
        foreach (['Gd', 'Imagick'] as $engine) {
            foreach ([
                'jpeg' => ['jpg', 1500, 750, false],
                'png' => ['png', 1500, 750, false],
                'webp' => ['webp', 1500, 750, false],
                'small logo' => ['png', 96, 40, true],
                'transparent logo' => ['png', 600, 200, true],
                'transparent webp' => ['webp', 600, 200, true],
                'favicon' => ['png', 32, 32, true],
                'webp favicon' => ['webp', 32, 32, true],
                'portrait' => ['png', 320, 640, false],
                'thin image' => ['png', 1200, 1, true],
            ] as $name => $image) {
                yield "$engine $name" => [$engine, ...$image];
            }
        }
    }

    #[DataProvider('images')]
    public function test_engines_create_proportional_webp_without_upscaling(string $engine, string $format, int $width, int $height, bool $transparent): void
    {
        if ($engine === 'Imagick' && ! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }
        $file = $this->image($format, $width, $height, $transparent);
        $written = [];
        $service = new ImageService;
        $method = new \ReflectionMethod($service, 'createWith'.$engine);
        $source = $engine === 'Imagick' ? $file->getRealPath() : $file;
        $method->invokeArgs($service, [$source, 'branding', 'fixture', [160 => 40_000, 480 => 100_000, 1000 => 250_000], &$written]);

        $this->assertCount(3, $written);
        foreach ([160, 480, 1000] as $candidate) {
            $blob = Storage::disk('public')->get("branding/fixture-$candidate.webp");
            $info = getimagesizefromstring($blob);
            $targetWidth = min($candidate, $width);
            $this->assertSame('image/webp', $info['mime']);
            $this->assertSame($targetWidth, $info[0]);
            $this->assertSame(max(1, (int) round($height * $targetWidth / $width)), $info[1]);
            $decoded = imagecreatefromstring($blob);
            $this->assertInstanceOf(\GdImage::class, $decoded);
            if ($transparent) {
                $this->assertSame(127, imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0))['alpha']);
            }
            imagedestroy($decoded);
        }
    }

    public static function profiles(): array
    {
        return [
            ['products', [160, 480, 800, 1200]],
            ['variants', [160, 480, 800, 1200]],
            ['categories', [160, 480, 800]],
            ['banners', [640, 1200, 1920]],
            ['branding', [160, 480, 1000]],
        ];
    }

    #[DataProvider('profiles')]
    public function test_existing_responsive_profiles_and_deletion_are_preserved(string $directory, array $widths): void
    {
        $service = new ImageService;
        $path = $service->store($this->image('png', 200, 100), $directory);
        $this->assertStringEndsWith('-'.end($widths).'.webp', $path);
        $this->assertTrue($service->isOptimized($path, $directory));
        $this->assertCount(count($widths), Storage::disk('public')->allFiles());
        foreach ($widths as $width) {
            Storage::disk('public')->assertExists($service->pathForWidth($path, $width));
        }
        $service->delete($path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public static function fallbackFormats(): array
    {
        return [['jpg', false], ['png', true], ['webp', true]];
    }

    #[DataProvider('fallbackFormats')]
    public function test_imagick_failure_discards_derivatives_before_gd_retries(string $format, bool $transparent): void
    {
        $service = $this->failingImagick();
        $service->shouldReceive('createWithGd')->once()->passthru();
        $path = $service->store($this->image($format, 600, 200, $transparent), 'branding');
        $this->assertCount(3, Storage::disk('public')->allFiles());
        foreach ([160, 480, 1000] as $width) {
            $blob = Storage::disk('public')->get($service->pathForWidth($path, $width));
            $this->assertSame(min($width, 600), getimagesizefromstring($blob)[0]);
            $decoded = imagecreatefromstring($blob);
            $this->assertSame($transparent ? 127 : 0, imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0))['alpha']);
            imagedestroy($decoded);
        }
    }

    public function test_both_engines_failing_removes_all_attempted_files(): void
    {
        $service = $this->failingImagick();
        $service->shouldReceive('createWithGd')->once()->andReturnUsing(function ($file, $directory, $uuid, $profile, array &$written): void {
            $written[] = "$directory/$uuid-480.webp";
            Storage::disk('public')->put(end($written), 'partial GD output');
            throw new RuntimeException('GD failed');
        });
        $this->assertStoreFailsCleanly($service, $this->image('png', 600, 200));
    }

    public function test_gd_is_not_started_if_imagick_derivatives_cannot_be_removed(): void
    {
        $service = $this->failingImagick();
        $service->shouldNotReceive('createWithGd');
        $disk = Storage::disk('public');
        $failingDisk = Mockery::mock($disk)->makePartial();
        $deletes = 0;
        $failingDisk->shouldReceive('delete')->twice()->andReturnUsing(function ($paths) use ($disk, &$deletes): bool {
            return ++$deletes === 1 ? false : $disk->delete($paths);
        });
        Storage::shouldReceive('disk')->with('public')->andReturn($failingDisk);
        $this->assertStoreFailsCleanly($service, $this->image('png', 600, 200));
    }

    public function test_storage_failure_removes_partial_files_without_retrying_gd(): void
    {
        $disk = Storage::disk('public');
        $failingDisk = Mockery::mock($disk)->makePartial();
        $writes = 0;
        $failingDisk->shouldReceive('put')->andReturnUsing(function ($path, $blob) use ($disk, &$writes): bool {
            $disk->put($path, ++$writes === 2 ? 'partial' : $blob);

            return $writes !== 2;
        });
        Storage::shouldReceive('disk')->with('public')->andReturn($failingDisk);
        $this->assertStoreFailsCleanly(new ImageService, $this->image('png', 600, 200));
        $this->assertSame(2, $writes);
    }

    public function test_corrupt_encoded_output_is_never_written(): void
    {
        $service = new ImageService;
        $written = [];
        try {
            (new \ReflectionMethod($service, 'write'))->invokeArgs($service, ['branding', 'bad', 160, '', &$written]);
            $this->fail('Empty output was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid WebP', $exception->getMessage());
        }
        $this->assertSame([], $written);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_invalid_and_oversized_sources_never_reach_an_engine(): void
    {
        $service = Mockery::mock(ImageService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldNotReceive('createWithImagick');
        $service->shouldNotReceive('createWithGd');
        $files = [
            UploadedFile::fake()->createWithContent('fake.png', 'not an image'),
            UploadedFile::fake()->image('large.png', 10, 10)->size(51_201),
            UploadedFile::fake()->createWithContent('dimensions.png', $this->pngHeader(8000, 5001)),
            UploadedFile::fake()->createWithContent('wide.png', $this->pngHeader(12001, 1)),
        ];
        foreach ($files as $file) {
            $this->assertStoreFailsCleanly($service, $file);
        }
        $this->assertSame(52_428_800, ImageService::MAX_SOURCE_BYTES);
        $this->assertSame(40_000_000, ImageService::MAX_PIXELS);
    }

    public function test_header_only_image_is_rejected_by_decoders_without_orphans(): void
    {
        $file = UploadedFile::fake()->createWithContent('truncated.png', $this->pngHeader(32, 32));
        $this->assertStoreFailsCleanly(new ImageService, $file);
    }

    public function test_source_limits_still_allow_exactly_50_mb_and_40_megapixels(): void
    {
        $file = UploadedFile::fake()->createWithContent('boundary.png', $this->pngHeader(8000, 5000))->size(51_200);
        (new \ReflectionMethod(ImageService::class, 'assertSafeSource'))->invoke(new ImageService, $file);
        $this->assertSame(ImageService::MAX_SOURCE_BYTES, $file->getSize());
    }

    public function test_gd_refuses_a_source_that_cannot_fit_in_the_available_memory(): void
    {
        $file = UploadedFile::fake()->createWithContent('large.png', $this->pngHeader(8000, 5000));
        // Test the actual estimate against a fixed remaining budget; do not change global PHP
        // memory limits. The running test process may already occupy more than 256 MiB.
        $service = Mockery::mock(ImageService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('remainingGdMemory')->once()->andReturn(256 * 1024 * 1024);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Insufficient memory');
        (new \ReflectionMethod(ImageService::class, 'assertGdMemoryBudget'))->invoke($service, $file, [1000 => 250_000]);
    }

    private function failingImagick(): ImageService
    {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }
        $service = Mockery::mock(ImageService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('createWithImagick')->once()->andReturnUsing(function ($source, $directory, $uuid, $profile, array &$written): void {
            $written[] = "$directory/$uuid-160.webp";
            Storage::disk('public')->put(end($written), 'partial Imagick output');
            throw new \ImagickException('Unable to resize and fill image');
        });

        return $service;
    }

    private function assertStoreFailsCleanly(ImageService $service, UploadedFile $file): void
    {
        try {
            $service->store($file, 'branding');
            $this->fail('The invalid upload succeeded.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    private function image(string $format, int $width, int $height, bool $transparent = false): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 30, 120, 200, $transparent ? 127 : 0));
        imagefilledrectangle($image, (int) ($width / 3), (int) ($height / 3), (int) ($width * 2 / 3), (int) ($height * 2 / 3), imagecolorallocatealpha($image, 200, 40, 80, 0));
        ob_start();
        match ($format) {
            'jpg' => imagejpeg($image),
            'png' => imagepng($image),
            'webp' => imagewebp($image),
        };
        $blob = ob_get_clean();
        imagedestroy($image);

        return UploadedFile::fake()->createWithContent('fixture.'.$format, $blob);
    }

    private function pngHeader(int $width, int $height): string
    {
        $data = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n".pack('N', 13).$data.pack('N', crc32($data));
    }
}
