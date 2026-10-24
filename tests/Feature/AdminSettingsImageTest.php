<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\CartService;
use App\Services\ImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminSettingsImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public static function favicons(): array
    {
        return [['png'], ['webp']];
    }

    #[DataProvider('favicons')]
    public function test_admin_can_replace_logo_and_small_favicon(string $format): void
    {
        $images = new ImageService;
        $oldPaths = $this->oldBranding();
        Setting::allCached();
        $this->put(route('admin.settings.update'), $this->payload() + [
            'logo' => UploadedFile::fake()->image('logo.png', 600, 200),
            'favicon' => $this->favicon($format),
        ])->assertRedirect()->assertSessionHasNoErrors();

        foreach (['logo' => [600, 200], 'favicon' => [32, 32]] as $field => [$width, $height]) {
            $path = Setting::where('key', $field)->value('value');
            $this->assertNotSame($oldPaths[$field], $path);
            foreach ([160, 480, 1000] as $candidate) {
                $info = getimagesizefromstring(Storage::disk('public')->get($images->pathForWidth($path, $candidate)));
                $this->assertSame('image/webp', $info['mime']);
                $this->assertSame(min($candidate, $width), $info[0]);
                $this->assertSame((int) round($height * min($candidate, $width) / $width), $info[1]);
            }
            foreach ($images->derivativePaths($oldPaths[$field]) as $oldPath) {
                Storage::disk('public')->assertMissing($oldPath);
            }
        }
        $this->assertCount(6, Storage::disk('public')->allFiles());

        $response = $this->get(route('contact.create'))->assertOk();
        $footer = (string) str($response->getContent())->after('<footer class="store-footer">')->before('</footer>');
        $logoPath = Setting::where('key', 'logo')->value('value');
        $this->assertStringContainsString('src="'.$images->url($logoPath, 160).'"', $footer);
        $this->assertStringNotContainsString($images->url($oldPaths['logo'], 160), $footer);
        $this->assertStringNotContainsString('store-brand-mark', $footer);
    }

    public function test_second_upload_failure_cleans_new_logo_and_preserves_old_settings(): void
    {
        $oldPaths = $this->oldBranding();
        $oldFiles = Storage::disk('public')->allFiles();
        $images = new ImageService;
        $this->mock(ImageService::class)->shouldReceive('store')->twice()->andReturnUsing(function ($file, $directory) use ($images): string {
            if ($file->getClientOriginalName() === 'favicon.png') {
                throw new RuntimeException('Image processing failed');
            }

            return $images->store($file, $directory);
        });
        $this->app->make(ImageService::class)->shouldReceive('delete')->once()->andReturnUsing(fn ($path) => $images->delete($path));

        $this->putJson(route('admin.settings.update'), $this->payload() + [
            'logo' => UploadedFile::fake()->image('logo.png', 600, 200),
            'favicon' => UploadedFile::fake()->image('favicon.png', 32, 32),
        ])->assertUnprocessable()->assertJsonValidationErrors('favicon');

        $this->assertSame($oldFiles, Storage::disk('public')->allFiles());
        foreach ($oldPaths as $field => $path) {
            $this->assertDatabaseHas('settings', ['key' => $field, 'value' => $path]);
        }
        $this->assertDatabaseMissing('settings', ['key' => 'store_name', 'value' => 'Updated store']);
    }

    public function test_database_failure_rolls_back_settings_and_removes_all_new_derivatives(): void
    {
        $oldPaths = $this->oldBranding();
        $oldFiles = Storage::disk('public')->allFiles();
        Setting::saving(function (Setting $setting): void {
            if ($setting->key === 'favicon') {
                throw new RuntimeException('Database write failed');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->put(route('admin.settings.update'), $this->payload() + [
                'logo' => UploadedFile::fake()->image('logo.png', 600, 200),
                'favicon' => $this->favicon('png'),
            ]);
            $this->fail('The simulated database failure was not raised.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Database write failed', $exception->getMessage());
        }
        $this->assertSame($oldFiles, Storage::disk('public')->allFiles());
        foreach ($oldPaths as $field => $path) {
            $this->assertDatabaseHas('settings', ['key' => $field, 'value' => $path]);
        }
        $this->assertDatabaseMissing('settings', ['key' => 'store_name', 'value' => 'Updated store']);
    }

    public function test_cache_failure_after_commit_does_not_delete_saved_images(): void
    {
        $oldPaths = $this->oldBranding();
        $this->mock(CartService::class)->shouldReceive('invalidate')->once()->andThrow(new RuntimeException('Cache failed'));
        $this->withoutExceptionHandling();
        try {
            $this->put(route('admin.settings.update'), $this->payload() + [
                'logo' => UploadedFile::fake()->image('logo.png', 600, 200),
            ]);
            $this->fail('The simulated cache failure was not raised.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cache failed', $exception->getMessage());
        }
        $path = Setting::where('key', 'logo')->value('value');
        $this->assertNotSame($oldPaths['logo'], $path);
        $this->assertTrue((new ImageService)->isOptimized($path, 'branding'));
        $this->assertCount(6, Storage::disk('public')->allFiles());
        Storage::disk('public')->assertMissing($oldPaths['logo']);
        Storage::disk('public')->assertExists($oldPaths['favicon']);
    }

    public function test_invalid_favicon_is_rejected_without_changing_branding(): void
    {
        $this->oldBranding();
        $files = Storage::disk('public')->allFiles();
        $this->putJson(route('admin.settings.update'), $this->payload() + [
            'favicon' => UploadedFile::fake()->image('favicon.jpg', 32, 32),
        ])->assertUnprocessable()->assertJsonValidationErrors('favicon');
        $this->assertSame($files, Storage::disk('public')->allFiles());
    }

    public function test_non_admin_cannot_upload_branding(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->put(route('admin.settings.update'), $this->payload() + [
            'logo' => UploadedFile::fake()->image('logo.png'),
        ])->assertForbidden();
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    private function oldBranding(): array
    {
        $paths = [];
        foreach (['logo', 'favicon'] as $field) {
            $paths[$field] = (new ImageService)->store($this->favicon('png'), 'branding');
            Setting::create(['key' => $field, 'group' => 'general', 'value' => $paths[$field], 'type' => 'text']);
        }

        return $paths;
    }

    private function favicon(string $format): UploadedFile
    {
        $image = imagecreatetruecolor(32, 32);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledellipse($image, 16, 16, 16, 16, imagecolorallocatealpha($image, 200, 100, 0, 0));
        ob_start();
        $format === 'png' ? imagepng($image) : imagewebp($image);
        $blob = ob_get_clean();
        imagedestroy($image);

        return UploadedFile::fake()->createWithContent('favicon.'.$format, $blob);
    }

    private function payload(): array
    {
        return [
            'store_name' => 'Updated store',
            'currency' => 'AED',
            'currency_code' => 'AED',
            'primary_color' => '#d99a16',
            'secondary_color' => '#ffbf2f',
            'font_family' => 'Tajawal',
        ];
    }
}
