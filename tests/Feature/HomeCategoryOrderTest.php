<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use App\Support\StorefrontCache;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HomeCategoryOrderTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const REQUESTED_ORDER = [
        'ملة كبيره',
        'مله صغيره',
        'علبه',
        'بوكس',
        'حلوي بينونه',
        'اخري',
    ];

    /** @var list<string> */
    private const PRODUCTION_SPELLINGS = [
        'ملة كبيرة',
        'ملة صغيرة',
        'علبة',
        'بوكس',
        'حلوى بينونه',
        'اخرى',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        foreach (array_reverse(self::PRODUCTION_SPELLINGS) as $index => $name) {
            Category::create([
                'name_ar' => $name,
                'name_fr' => "Category {$index}",
                'name_en' => "Category {$index}",
                'slug' => "requested-category-{$index}",
                'is_active' => true,
                'sort_order' => $index,
            ]);
        }
    }

    public function test_command_applies_requested_order_without_changing_creation_dates(): void
    {
        $originalCreationDates = Category::pluck('created_at', 'id');
        Cache::put('store.nav_categories', 'cached');
        Cache::put(StorefrontCache::HOME_KEY, 'cached');

        $this->artisan('categories:order-home')
            ->expectsOutput('Homepage category order updated successfully. Creation dates were not changed.')
            ->assertSuccessful();

        $orderedNames = Category::query()
            ->active()
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('name_ar');

        $this->assertSame(self::PRODUCTION_SPELLINGS, $orderedNames->take(6)->all());
        Category::each(function (Category $category) use ($originalCreationDates): void {
            $this->assertTrue($category->created_at->equalTo($originalCreationDates[$category->id]));
        });
        $this->assertFalse(Cache::has('store.nav_categories'));
        $this->assertFalse(Cache::has(StorefrontCache::HOME_KEY));

        $firstCategory = Category::query()->where('name_ar', self::PRODUCTION_SPELLINGS[0])->firstOrFail();
        $firstCategory->update(['name_ar' => 'اسم جديد للملة الكبيرة']);
        $this->assertSame(0, $firstCategory->fresh()->sort_order);
        $this->assertSame($firstCategory->id, Category::query()->orderBy('sort_order')->orderBy('id')->value('id'));
    }

    public function test_dry_run_does_not_change_sort_order(): void
    {
        $before = Category::pluck('sort_order', 'id')->all();

        $this->artisan('categories:order-home', ['--dry-run' => true])
            ->expectsOutput('Dry run complete. No category was changed.')
            ->assertSuccessful();

        $this->assertSame($before, Category::pluck('sort_order', 'id')->all());
    }

    public function test_new_admin_category_is_appended_when_sort_order_is_not_submitted(): void
    {
        $maximumBefore = (int) Category::max('sort_order');
        $admin = User::where('is_admin', true)->firstOrFail();

        $this->actingAs($admin)->post(route('admin.categories.store'), [
            'name_ar' => 'تصنيف جديد',
            'name_en' => 'New category',
            'is_active' => '1',
        ])->assertRedirect(route('admin.categories.index'));

        $category = Category::where('name_ar', 'تصنيف جديد')->firstOrFail();
        $this->assertSame($maximumBefore + 10, $category->sort_order);
    }
}
