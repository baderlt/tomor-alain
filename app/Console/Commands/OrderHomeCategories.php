<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Support\StorefrontCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class OrderHomeCategories extends Command
{
    /** @var list<string> */
    private const DESIRED_NAMES = [
        'ملة كبيره',
        'مله صغيره',
        'علبه',
        'بوكس',
        'حلوي بينونه',
        'اخري',
    ];

    protected $signature = 'categories:order-home
        {--dry-run : Show the planned category order without changing the database}';

    protected $description = 'Apply the requested Arabic category display order without changing creation dates';

    public function handle(): int
    {
        $categories = Category::query()
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $categoriesByName = $categories->groupBy(fn (Category $category) => $this->normalize($category->name_ar));
        $missing = collect(self::DESIRED_NAMES)
            ->reject(fn (string $name) => $categoriesByName->has($this->normalize($name)))
            ->values();
        $duplicates = collect(self::DESIRED_NAMES)
            ->filter(fn (string $name) => $categoriesByName->get($this->normalize($name), collect())->count() > 1)
            ->values();

        if ($missing->isNotEmpty() || $duplicates->isNotEmpty()) {
            if ($missing->isNotEmpty()) {
                $this->error('Missing categories: '.$missing->implode('، '));
            }
            if ($duplicates->isNotEmpty()) {
                $this->error('Duplicate Arabic category names: '.$duplicates->implode('، '));
            }

            $this->warn('No category was changed. Correct the names in the admin panel, then run the command again.');

            return self::FAILURE;
        }

        $requested = collect(self::DESIRED_NAMES)
            ->map(fn (string $name) => $categoriesByName->get($this->normalize($name))->first());
        $inactive = $requested->reject(fn (Category $category) => $category->is_active);

        if ($inactive->isNotEmpty()) {
            $this->error('Inactive requested categories: '.$inactive->pluck('name_ar')->implode('، '));
            $this->warn('No category was changed. Activate them in the admin panel before applying the order.');

            return self::FAILURE;
        }

        $requestedIds = $requested->pluck('id');
        $ordered = $requested
            ->concat($categories->reject(fn (Category $category) => $requestedIds->contains($category->id)))
            ->values();

        $this->table(
            ['Position', 'Arabic name', 'Current sort order', 'New sort order'],
            $ordered->map(fn (Category $category, int $index) => [
                $index + 1,
                $category->name_ar,
                $category->sort_order,
                $index * 10,
            ])->all(),
        );

        if ($this->option('dry-run')) {
            $this->info('Dry run complete. No category was changed.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($ordered): void {
            foreach ($ordered as $index => $category) {
                Category::query()->whereKey($category->id)->update(['sort_order' => $index * 10]);
            }
        });

        Cache::forget('store.nav_categories');
        StorefrontCache::flushHome();
        $this->info('Homepage category order updated successfully. Creation dates were not changed.');

        return self::SUCCESS;
    }

    private function normalize(?string $name): string
    {
        $decoded = html_entity_decode(trim((string) $name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $withoutMarks = preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $decoded) ?? $decoded;
        $normalizedLetters = strtr($withoutMarks, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
            'ؤ' => 'و',
            'ئ' => 'ي',
        ]);

        return preg_replace('/[\s\x{00A0}]+/u', ' ', $normalizedLetters) ?? $normalizedLetters;
    }
}
