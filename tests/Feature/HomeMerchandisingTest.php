<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeMerchandisingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.locale' => 'en', 'app.fallback_locale' => 'en']);
        app()->setLocale('en');
        $this->seed(DatabaseSeeder::class);
    }

    public function test_active_admin_middle_banner_is_rendered_on_homepage(): void
    {
        $banner = Banner::create([
            'title_ar' => 'عرض منتصف الصفحة',
            'title_en' => 'Managed middle promotion',
            'subtitle_en' => 'Created from the admin banner manager.',
            'button_text_en' => 'Shop promotion',
            'button_link' => '/products',
            'desktop_image' => 'demo/banner-desktop.svg',
            'mobile_image' => 'demo/banner-mobile.svg',
            'position' => 'home_middle',
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertSee('Managed middle promotion')
            ->assertSee('Created from the admin banner manager.')
            ->assertSee('editorial-banner-managed', false)
            ->assertSee($banner->desktop_image, false)
            ->assertSee($banner->mobile_image, false);
        $this->assertTrue($response->viewData('middleBanners')->contains($banner));
    }

    public function test_admin_can_feature_more_than_eight_products_and_homepage_shows_all_of_them(): void
    {
        Product::query()->update(['is_featured' => false]);
        $category = Category::firstOrFail();
        $admin = User::where('is_admin', true)->firstOrFail();

        $this->actingAs($admin)->post(route('admin.products.store'), [
            'category_id' => $category->id,
            'name_ar' => 'منتج مميز من الإدارة',
            'name_en' => 'Admin featured product',
            'sku' => 'ADMIN-FEATURED',
            'price' => 100,
            'stock' => 10,
            'is_featured' => 1,
            'is_active' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $adminProduct = Product::where('sku', 'ADMIN-FEATURED')->firstOrFail();
        $this->assertTrue($adminProduct->is_featured);

        foreach (range(1, 10) as $index) {
            Product::create([
                'category_id' => $category->id,
                'name_ar' => "منتج مميز {$index}",
                'name_fr' => "Featured product {$index}",
                'name_en' => "Featured product {$index}",
                'slug' => "featured-product-{$index}",
                'sku' => "FEATURED-{$index}",
                'price' => 50 + $index,
                'stock' => 10,
                'has_variants' => false,
                'is_featured' => true,
                'is_active' => true,
            ]);
        }

        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertSee('Admin featured product')
            ->assertSee('Featured product 1')
            ->assertSee('Featured product 10');
        $this->assertCount(11, $response->viewData('featuredProducts'));
    }
}
