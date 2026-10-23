<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Models\Category;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\ImageService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class OptimizeImages extends Command
{
    protected $signature = 'images
        {--dry-run : Report work without writing files}
        {--batch=100 : Records per database batch}
        {--only= : Limit processing to products, variants, categories, or banners}
        {--force : Regenerate derivatives that already exist}
        {--delete-originals : Delete replaced source files after a successful conversion}';

    protected $description = 'Generate missing responsive WebP derivatives for existing catalog images';

    private int $originalBytes = 0;

    private int $optimizedBytes = 0;

    private int $processed = 0;

    public function handle(ImageService $images): int
    {
        $batch = max(1, min(1000, (int) $this->option('batch')));
        $only = trim((string) $this->option('only'));
        if ($only !== '' && ! in_array($only, ['products', 'variants', 'categories', 'banners'], true)) {
            $this->error('The --only option must be products, variants, categories, or banners.');

            return self::FAILURE;
        }
        if ($only === '' || $only === 'products') {
            $this->scan(ProductImage::query(), 'path', 'products', $batch, $images);
        }
        if ($only === '' || $only === 'variants') {
            $this->scan(ProductVariant::query()->whereNotNull('image'), 'image', 'variants', $batch, $images);
        }
        if ($only === '' || $only === 'categories') {
            $this->scan(Category::query()->whereNotNull('image'), 'image', 'categories', $batch, $images);
        }
        if ($only === '' || $only === 'banners') {
            $this->scan(Banner::query(), 'desktop_image', 'banners', $batch, $images);
            $this->scan(Banner::query()->whereNotNull('mobile_image'), 'mobile_image', 'banners', $batch, $images);
        }

        $this->newLine();
        $this->info(sprintf(
            '%s %d image(s). Original: %s; optimized derivatives: %s.',
            $this->option('dry-run') ? 'Would optimize' : 'Optimized',
            $this->processed,
            $this->formatBytes($this->originalBytes),
            $this->formatBytes($this->optimizedBytes),
        ));

        return self::SUCCESS;
    }

    private function scan($query, string $field, string $directory, int $batch, ImageService $images): void
    {
        $query->select(['id', $field])->chunkById($batch, function ($records) use ($field, $directory, $images) {
            foreach ($records as $record) {
                $path = $record->{$field};
                if (! is_string($path) || $path === '' || (! $this->option('force') && $images->isOptimized($path, $directory))) {
                    continue;
                }
                $disk = Storage::disk('public');
                if (! $disk->exists($path)) {
                    $this->warn("Missing source: {$path}");

                    continue;
                }
                $bytes = (int) $disk->size($path);
                $this->originalBytes += $bytes;
                $this->processed++;
                $flag = $bytes > 5 * 1024 * 1024 ? ' [unusually large]' : '';
                $this->line("{$record->getTable()}#{$record->getKey()} {$path} ({$this->formatBytes($bytes)}){$flag}");
                if ($this->option('dry-run')) {
                    continue;
                }

                $newPath = null;
                try {
                    $absolute = $disk->path($path);
                    $upload = new UploadedFile($absolute, basename($path), mime_content_type($absolute) ?: null, null, true);
                    $newPath = $images->store($upload, $directory);
                    DB::transaction(fn () => $record->newQuery()->whereKey($record->getKey())->update([$field => $newPath]));
                    foreach ($images->derivativePaths($newPath) as $derivative) {
                        if ($disk->exists($derivative)) {
                            $this->optimizedBytes += (int) $disk->size($derivative);
                        }
                    }
                    if ($this->option('delete-originals')) {
                        $images->delete($path);
                    }
                } catch (Throwable $exception) {
                    if ($newPath) {
                        $images->delete($newPath);
                    }
                    $this->error("Failed {$path}: {$exception->getMessage()}");
                }
            }
        });
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return number_format($bytes / 1024 / 1024, 2).' MB';
    }
}
