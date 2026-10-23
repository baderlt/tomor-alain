<?php

namespace Tests\Feature;

use App\Jobs\SendAdminOrderNotification;
use App\Jobs\SendAdminWhatsAppOrderNotification;
use App\Mail\ContactMessageAdminMail;
use App\Mail\NewOrderAdminMail;
use App\Models\Banner;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\HomepageSection;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\ImageService;
use App\Services\ShippingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StorefrontTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.locale' => 'en', 'app.fallback_locale' => 'en']);
        app()->setLocale('en');
        $this->seed(DatabaseSeeder::class);
    }

    public function test_home_catalog_product_and_seo_pages_render(): void
    {
        $product = Product::where('slug', 'atlas-pure-honey')->firstOrFail();
        $category = Category::active()->whereNull('parent_id')->orderBy('sort_order')->firstOrFail();

        $this->get('/')
            ->assertOk()
            ->assertSee('Maison Atlas')
            ->assertSee('Best Sellers')
            ->assertDontSee('latest-section', false)
            ->assertDontSee('store-page-loader', false)
            ->assertSee('data-product-fallback-image', false)
            ->assertSee('product-fallback.svg', false)
            ->assertSee('data-header-category-target="category-'.$category->slug.'"', false)
            ->assertSee('href="'.route('products.index').'#category-'.$category->slug.'"', false)
            ->assertSee('aria-label="Products: '.$category->name_en.'"', false)
            ->assertSee('aria-label="Categories: '.$product->category->name_en.'"', false)
            ->assertSee('*{box-sizing:border-box}', false)
            ->assertDontSee('resources/css/base.css', false);
        $this->get('/products')
            ->assertOk()
            ->assertSee('<body class="storefront catalog-page"', false)
            ->assertSee($product->name_en)
            ->assertSee('data-product-image-fallback', false)
            ->assertSee('desktop-category-link', false)
            ->assertSee('data-category-swiper', false)
            ->assertSee('data-catalog-section', false)
            ->assertSee('data-mobile-search-toggle', false)
            ->assertSee('data-mobile-search-panel', false)
            ->assertSee('mobile-header-search-input', false)
            ->assertSee('catalog-product-row', false)
            ->assertSee('class="catalog-row-copy" data-product-quick-view', false)
            ->assertSee('catalog-row-action-plus', false)
            ->assertDontSee('Complete collection')
            ->assertDontSee('modern-filters', false)
            ->assertSee('compact-catalog', false)
            ->assertDontSee('modern-page-header', false);
        $this->get(route('products.show', $product))
            ->assertOk()
            ->assertSee($product->sku)
            ->assertSee('data-main-image', false)
            ->assertSee('data-product-image-fallback', false)
            ->assertSee('application/ld+json', false);
        $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml')->assertSee($product->slug);
        $this->get('/robots.txt')->assertOk()->assertSee("Disallow: /\n")->assertDontSee('Sitemap:');

        config(['app.allow_indexing' => true]);
        $this->get('/robots.txt')->assertOk()->assertSee('Sitemap:')->assertSee('Disallow: /admin');
    }

    public function test_snap_pixel_tracks_page_views_on_storefront_pages(): void
    {
        foreach ([route('home'), route('products.index'), route('cart.index'), route('contact.create')] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee("r.src=n", false)
                ->assertSee("'https://sc-static.net/scevent.min.js'", false)
                ->assertSee("snaptr('init', 'bf9b9ab1-6782-4764-844f-1202ec0847ec', {});", false)
                ->assertSee("snaptr('track', 'PAGE_VIEW');", false);
        }
    }

    public function test_critical_images_use_matching_responsive_candidates(): void
    {
        Setting::updateOrCreate(['key' => 'logo'], [
            'group' => 'branding',
            'value' => 'branding/example-1000.webp',
            'type' => 'text',
        ]);
        $heroBanner = Banner::visible()->where('position', 'home_hero')->firstOrFail();
        $heroBanner->update([
            'desktop_image' => 'banners/desktop-1920.webp',
            'mobile_image' => 'banners/mobile-1200.webp',
        ]);
        $heroBanner->replicate()->fill([
            'desktop_image' => 'banners/second-desktop-1920.webp',
            'mobile_image' => null,
            'sort_order' => 1,
        ])->save();
        $home = $this->get(route('home'));

        $home->assertOk()
            ->assertSee('rel="preload" as="image"', false)
            ->assertSee('imagesrcset=', false)
            ->assertSee('imagesizes="100vw"', false)
            ->assertSee('mobile-640.webp 640w', false)
            ->assertDontSee('mobile-1200.webp 1200w', false)
            ->assertSee('loading="eager" fetchpriority="high"', false)
            ->assertSee('data-src="'.asset('storage/banners/second-desktop-1920.webp').'"', false)
            ->assertSee('data-srcset="'.asset('storage/banners/second-desktop-640.webp').' 640w"', false)
            ->assertSee('media="print" fetchpriority="low"', false)
            ->assertSee('src="'.asset('storage/branding/example-160.webp').'" alt="" width="120" height="48"', false)
            ->assertSee('aria-pressed="true"', false)
            ->assertDontSee('class="slider-dots" role="tablist"', false);
        $this->assertMatchesRegularExpression('/aria-hidden="true"\s+inert/', $home->getContent());
        $this->assertDoesNotMatchRegularExpression(
            '/(?<!data-)src="'.preg_quote(asset('storage/banners/second-desktop-1920.webp'), '/').'"/',
            $home->getContent(),
        );

        $preloadPosition = strpos($home->getContent(), 'rel="preload"');
        $stylesheetPosition = strpos($home->getContent(), 'rel="stylesheet"');
        $this->assertNotFalse($preloadPosition);
        $this->assertNotFalse($stylesheetPosition);
        $this->assertLessThan($stylesheetPosition, $preloadPosition);

        $markup = Blade::render(
            '<x-responsive-image path="products/example-1200.webp" alt="Example" :width="92" :height="92" :widths="[160]" />'
        );

        $this->assertStringContainsString('products/example-160.webp', $markup);
        $this->assertStringNotContainsString('products/example-92.webp', $markup);
    }

    public function test_catalog_uses_real_non_cancelled_sales_for_best_sellers_and_marks_the_active_category(): void
    {
        $bestSeller = Product::where('slug', 'amber-candle')->firstOrFail();
        $cancelledProduct = Product::where('slug', 'saffron-taliouine')->firstOrFail();
        $variantProduct = Product::where('has_variants', true)->with('quickAddVariant')->firstOrFail();

        $pendingOrder = $this->catalogOrder('pending', 'BEST-SELLER-PENDING');
        $cancelledOrder = $this->catalogOrder('cancelled', 'BEST-SELLER-CANCELLED');

        $pendingOrder->items()->create($this->catalogOrderItem($bestSeller, 4));
        $cancelledOrder->items()->create($this->catalogOrderItem($cancelledProduct, 20));

        $response = $this->get(route('products.index'));
        $response->assertOk()
            ->assertSee('catalog-best-sellers', false)
            ->assertSee('Best Sellers')
            ->assertSee('Best Sellers 🔥')
            ->assertSee($bestSeller->description_en)
            ->assertSee('name="variant_id" value="'.$variantProduct->quickAddVariant->id.'"', false)
            ->assertSee('data-cart-product-count="'.$variantProduct->id.'"', false)
            ->assertSee('aria-current="location"', false);

        $bestSellers = $response->viewData('bestSellers');
        $this->assertSame([$bestSeller->id], $bestSellers->pluck('id')->all());
        $this->assertSame(4, (int) $bestSellers->first()->sold_quantity);

        $categoryResponse = $this->get(route('categories.show', $bestSeller->category));
        $categoryResponse->assertOk()
            ->assertSee('catalog-product-row', false)
            ->assertSee('aria-current="location"', false)
            ->assertSee($bestSeller->category->name_en);
    }

    public function test_product_quick_view_renders_cart_options_and_preserves_full_product_page(): void
    {
        $product = Product::where('has_variants', true)->with('activeVariants')->firstOrFail();
        Setting::updateOrCreate(['key' => 'currency'], ['group' => 'general', 'value' => 'AED']);
        Setting::updateOrCreate(['key' => 'currency_code'], ['group' => 'general', 'value' => 'AED']);

        $this->get(route('products.quick-view', $product))
            ->assertOk()
            ->assertSee($product->name_en)
            ->assertSee(route('cart.store', $product), false)
            ->assertSee(route('products.show', $product), false)
            ->assertSee('name="quantity"', false)
            ->assertSee('name="variant_id"', false)
            ->assertSee('data-product-interactions', false)
            ->assertSee('AED')
            ->assertDontSee('<!DOCTYPE html>', false);

        $this->get(route('products.show', $product))
            ->assertOk()
            ->assertSee('application/ld+json', false)
            ->assertSee('"@context":"https://schema.org"', false)
            ->assertSee('"@type":"BreadcrumbList"', false)
            ->assertSee('"priceCurrency":"AED"', false)
            ->assertSee('loading="eager"', false)
            ->assertDontSee('__contextArgs', false)
            ->assertSee($product->name_en);

        $product->update(['is_active' => false]);
        $this->get(route('products.quick-view', $product))->assertNotFound();
    }

    private function catalogOrder(string $status, string $number): Order
    {
        return Order::create([
            'number' => $number,
            'customer_name' => 'Catalog customer',
            'phone' => '0600000000',
            'city' => 'Casablanca',
            'address' => 'Catalog test address',
            'locale' => 'en',
            'status' => $status,
            'payment_method' => 'cod',
            'payment_status' => $status === 'confirmed' ? 'paid' : 'pending',
            'subtotal' => 100,
            'shipping_total' => 0,
            'discount_total' => 0,
            'total' => 100,
            'currency' => 'MAD',
            'public_token' => hash('sha256', $number),
        ]);
    }

    private function catalogOrderItem(Product $product, int $quantity): array
    {
        return [
            'product_id' => $product->id,
            'product_name' => $product->name_en,
            'sku' => $product->sku,
            'quantity' => $quantity,
            'unit_price' => $product->current_price,
            'line_total' => (float) $product->current_price * $quantity,
        ];
    }

    public function test_variant_is_required_and_checkout_creates_snapshot_order_and_reduces_stock(): void
    {
        $product = Product::where('slug', 'atlas-pure-honey')->with('variants')->firstOrFail();
        $variant = $product->variants->first();
        $variant->update(['promo_price' => 69]);
        $startingStock = $variant->stock;

        $this->post(route('cart.store', $product), ['quantity' => 1])
            ->assertSessionHasErrors('variant_id');

        $this->post(route('cart.store', $product), ['variant_id' => $variant->id, 'quantity' => 2])
            ->assertSessionHasNoErrors();

        $this->get(route('cart.index'))->assertOk()->assertSee($variant->name_en);
        $this->get(route('products.show', $product))
            ->assertOk()
            ->assertSee('data-original-price="79.00 MAD"', false)
            ->assertSee('data-has-promo="1"', false)
            ->assertSee('69.00 MAD', false);

        $response = $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Test Customer',
            'phone' => '+971501234567',
            'email' => 'customer@example.com',
            'city' => 'Casablanca',
            'address' => '10 Test Street',
            'note' => 'Call first',
            'payment_method' => 'cod',
        ]);

        $order = Order::with('items')->latest('id')->firstOrFail();
        $response->assertRedirect(route('order.success', $order->public_token));
        $this->assertSame($variant->id, $order->items->first()->product_variant_id);
        $this->assertSame($variant->name_en, $order->items->first()->variant_name);
        $this->assertSame($startingStock - 2, $variant->fresh()->stock);
        $this->get(route('order.success', $order->public_token))->assertOk()->assertSee($order->number);
    }

    public function test_checkout_creates_order_for_simple_product(): void
    {
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $startingStock = $product->stock;

        $this->post(route('cart.store', $product), ['quantity' => 1])
            ->assertSessionHasNoErrors();

        $checkoutPage = $this->get(route('checkout.create'));
        $checkoutPage->assertOk()
            ->assertSee('.storefront .checkout-layout{grid-template-columns:minmax(0,1fr) 400px', false)
            ->assertSee('.storefront .checkout-layout{padding-block:18px}', false)
            ->assertSee('.storefront .checkout-form{padding:6px 18px}', false)
            ->assertSee('class="checkout-sidebar"', false)
            ->assertSee('class="payment-methods-grid"', false)
            ->assertSee('name="customer_name"', false)
            ->assertSee('class="checkout-phone-input" name="phone" type="tel"', false)
            ->assertSee('autocomplete="tel-national" dir="ltr"', false)
            ->assertSee('class="checkout-phone-prefix"', false)
            ->assertSee('United Arab Emirates +971', false)
            ->assertSee('placeholder="50 123 4567"', false)
            ->assertDontSee('<label class="full"><span>'.__('store.customer_name').' *', false)
            ->assertSee('<select name="city"', false)
            ->assertSee('value="أبوظبي"', false)
            ->assertSee('drawer-delivery-timing', false)
            ->assertSee('data-location-picker', false)
            ->assertSee('data-location-map-canvas', false)
            ->assertSee('data-delivery-address', false)
            ->assertSee('data-initial-mode="map"', false)
            ->assertSee('data-use-current-location', false)
            ->assertSee('Example: Call me before delivery')
            ->assertSee('class="checkout-submit-bar"', false)
            ->assertSee('form="checkout-order-form"', false)
            ->assertDontSee('mobile-cart-bar', false)
            ->assertDontSee('trust-strip', false);
        $this->assertMatchesRegularExpression('/name="customer_name" value="client_[0-9]{9}"/', $checkoutPage->getContent());
        preg_match('/name="customer_name" value="(client_[0-9]{9})"/', $checkoutPage->getContent(), $customerNameMatch);
        $generatedCustomerName = $customerNameMatch[1];

        $response = $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Browser supplied name must be ignored',
            'phone' => '0501234567',
            'city' => 'Casablanca',
            'address' => 'Test address',
            'payment_method' => 'cod',
        ]);

        $order = Order::with('items')->latest('id')->firstOrFail();
        $this->assertSame($generatedCustomerName, $order->customer_name);
        $this->assertSame('+971501234567', $order->phone);
        $response->assertRedirect(route('order.success', $order->public_token));
        $this->assertNull($order->items->first()->product_variant_id);
        $this->assertSame($product->id, $order->items->first()->product_id);
        $this->assertSame($product->primaryImage->path, $order->items->first()->image);
        $this->assertSame($startingStock - 1, $product->fresh()->stock);

        $this->get(route('order.success', $order->public_token))
            ->assertOk()
            ->assertSee('summary-item-image', false)
            ->assertSee('.order-success-section .success-card{width:min(720px,100%)', false)
            ->assertSee(asset('storage/'.$product->primaryImage->path), false);
    }

    public function test_checkout_normalizes_uae_mobile_numbers(): void
    {
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $product->update(['stock' => 20]);
        $numbers = [
            '501234567' => '+971501234567',
            '0521234567' => '+971521234567',
            '+971541234567' => '+971541234567',
            '00971551234567' => '+971551234567',
            '971561234567' => '+971561234567',
            '0581234567' => '+971581234567',
            ' (050) 123-4567 ' => '+971501234567',
            '+971 50 123 4567' => '+971501234567',
            '٠٥٠١٢٣٤٥٦٧' => '+971501234567',
            '+۹۷۱۵۰۱۲۳۴۵۶۷' => '+971501234567',
        ];

        foreach ($numbers as $phone => $expected) {
            $this->post(route('cart.store', $product), ['quantity' => 1])->assertSessionHasNoErrors();
            $this->post(route('checkout.store'), [
                'idempotency_key' => (string) Str::uuid(), 'phone' => (string) $phone,
                'city' => 'Dubai', 'address' => 'Test address', 'payment_method' => 'cod',
            ])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame($expected, Order::latest('id')->firstOrFail()->phone);
        }

        $this->assertDatabaseCount('orders', count($numbers));
        $this->assertSame(20 - count($numbers), $product->fresh()->stock);
    }

    public function test_checkout_rejects_invalid_or_foreign_mobile_numbers_without_creating_orders(): void
    {
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $startingStock = $product->stock;
        $this->post(route('cart.store', $product), ['quantity' => 1]);

        foreach (['', '50123456', '5012345678', '0511234567', '0531234567', '0571234567',
            '0591234567', '+212600000001', '+966501234567', '+97141234567', '+9710501234567',
            '000501234567', '0501234567abc', '++971501234567', '0501234567/1',
            501234567, ['0501234567']] as $phone) {
            $this->from(route('checkout.create'))->post(route('checkout.store'), [
                'idempotency_key' => (string) Str::uuid(), 'phone' => $phone,
                'city' => 'Dubai', 'address' => 'Test address', 'payment_method' => 'cod',
            ])->assertSessionHasErrors('phone')->assertRedirect(route('checkout.create'));
        }

        $this->get(route('checkout.create'))->assertOk()->assertSee('aria-invalid="true"', false);
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame($startingStock, $product->fresh()->stock);
        Queue::assertNothingPushed();
    }

    public function test_admin_receives_email_notification_when_order_is_created(): void
    {
        Mail::fake();

        $product = Product::where('slug', 'amber-candle')->firstOrFail();

        $this->post(route('cart.store', $product), ['quantity' => 1])
            ->assertSessionHasNoErrors();

        $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Email Notification Customer',
            'phone' => '0501234567',
            'email' => 'client@example.com',
            'city' => 'Casablanca',
            'address' => 'Adresse email test',
            'payment_method' => 'cod',
        ])->assertRedirect();

        $order = Order::with('items')->latest('id')->firstOrFail();

        Mail::assertSent(NewOrderAdminMail::class, function (NewOrderAdminMail $mail) use ($order) {
            return $mail->order->is($order) && $mail->hasTo('admin@example.com');
        });

        $html = (new NewOrderAdminMail($order))->render();
        $this->assertStringContainsString($order->number, $html);
        $this->assertMatchesRegularExpression('/client_[0-9]{9}/', $order->customer_name);
        $this->assertStringContainsString($order->customer_name, $html);
        $this->assertStringContainsString('+971501234567', $html);
        $this->assertStringContainsString('Casablanca', $html);
        $this->assertStringContainsString('Adresse email test', $html);
        $this->assertStringContainsString($order->items->first()->product_name, $html);
        $this->assertStringContainsString(number_format((float) $order->total, 2), $html);
    }

    public function test_checkout_dispatches_notification_as_a_queued_job(): void
    {
        Queue::fake();
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $this->post(route('cart.store', $product), ['quantity' => 1]);
        $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Queued Customer',
            'phone' => '0501234567',
            'city' => 'Casablanca',
            'address' => 'Queue test address',
            'payment_method' => 'cod',
        ])->assertRedirect();

        $order = Order::latest('id')->firstOrFail();
        Queue::assertPushed(SendAdminOrderNotification::class, fn ($job) => $job->orderId === $order->id);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, fn ($job) => $job->orderId === $order->id
            && $job->event === SendAdminWhatsAppOrderNotification::EVENT_ORDER_CONFIRMED);
    }

    public function test_duplicate_checkout_submission_returns_the_same_order_without_reducing_stock_twice(): void
    {
        Queue::fake();
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $initialStock = $product->stock;
        $idempotencyKey = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $idempotencyKey,
            'customer_name' => 'Idempotent Customer',
            'phone' => '0501234567',
            'city' => 'Casablanca',
            'address' => 'Replay-safe address',
            'payment_method' => 'cod',
        ];

        $this->post(route('cart.store', $product), ['quantity' => 1])->assertSessionHasNoErrors();
        $first = $this->post(route('checkout.store'), $payload);
        $first->assertSessionHasNoErrors();
        $first->assertRedirect();
        $this->assertDatabaseCount('orders', 1);
        $order = Order::firstOrFail();
        $this->assertSame($idempotencyKey, $order->idempotency_key);
        $second = $this->post(route('checkout.store'), $payload);

        $first->assertRedirect(route('order.success', $order->public_token));
        $second->assertRedirect(route('order.success', $order->public_token));
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame($initialStock - 1, $product->fresh()->stock);
        Queue::assertPushed(SendAdminOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);
    }

    public function test_admin_receives_one_email_for_each_of_five_customer_orders(): void
    {
        Mail::fake();
        Setting::updateOrCreate(['key' => 'email'], ['group' => 'general', 'value' => 'admin@example.com']);

        $product = Product::where('slug', 'amber-candle')->firstOrFail();

        foreach (range(1, 5) as $index) {
            $this->post(route('cart.store', $product), ['quantity' => 1])
                ->assertSessionHasNoErrors();

            $this->post(route('checkout.store'), [
                'idempotency_key' => (string) Str::uuid(),
                'customer_name' => "Bulk Customer {$index}",
                'phone' => '05012345'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'city' => 'Casablanca',
                'address' => "Bulk address {$index}",
                'payment_method' => 'cod',
            ])->assertRedirect();
        }

        $orders = Order::with('items')->orderBy('id')->get();
        $this->assertCount(5, $orders);
        $this->assertTrue($orders->every(fn (Order $order) => preg_match('/^client_[0-9]{9}$/', $order->customer_name) === 1));

        Mail::assertSent(NewOrderAdminMail::class, 5);

        foreach ($orders as $order) {
            Mail::assertSent(NewOrderAdminMail::class, function (NewOrderAdminMail $mail) use ($order) {
                return $mail->order->is($order) && $mail->hasTo('admin@example.com');
            });
        }
    }

    public function test_search_results_and_live_suggestions_work(): void
    {
        $product = Product::where('slug', 'atlas-pure-honey')->firstOrFail();

        $this->get(route('search.index', ['q' => 'honey']))
            ->assertOk()
            ->assertSee(__('store.search_results'))
            ->assertSee($product->name_en);

        $this->getJson(route('search.suggestions', ['q' => 'HNY']))
            ->assertOk()
            ->assertJsonPath('items.0.url', route('products.show', $product))
            ->assertJsonStructure(['items' => [['name', 'url', 'image', 'category', 'price', 'status', 'in_stock']]]);

        $this->getJson(route('search.suggestions', ['q' => 'zz-no-product']))
            ->assertOk()
            ->assertJsonPath('items', []);
    }

    public function test_admin_is_protected_and_admin_can_log_in(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.login'));

        $this->post(route('admin.login.store'), ['email' => 'admin@example.com', 'password' => 'Admin@12345'])
            ->assertRedirect(route('admin.dashboard'));

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('admin-menu-toggle', false)
            ->assertSee('data-admin-sidebar-backdrop', false)
            ->assertSee('data-admin-close', false)
            ->assertSee('admin-nav-icon', false)
            ->assertSee('admin-sidebar-language', false)
            ->assertSee('admin-header-actions', false)
            ->assertSee('Recent orders')
            ->assertSee('Sales chart')
            ->assertSee('Order statuses')
            ->assertSee('Top-selling products');
        $this->actingAs($admin)->get(route('admin.products.index'))->assertOk()->assertSee('HNY-001');
        $this->actingAs($admin)->get(route('admin.settings.edit'))->assertOk()->assertSee('Store identity');
        $this->actingAs($admin)->get(route('admin.account.edit'))->assertOk()->assertSee('Administrator account');
    }

    public function test_dashboard_uses_the_configured_currency_without_mixing_historical_orders(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        Setting::updateOrCreate(['key' => 'currency'], ['group' => 'general', 'value' => 'AED']);
        Setting::updateOrCreate(['key' => 'currency_code'], ['group' => 'general', 'value' => 'AED']);

        $historicalOrder = $this->catalogOrder('confirmed', 'CMD-MAD-HISTORY');
        $historicalOrder->items()->create($this->catalogOrderItem(Product::firstOrFail(), 1));

        $currentOrder = $this->catalogOrder('confirmed', 'CMD-AED-CURRENT');
        $currentOrder->update([
            'subtotal' => 250,
            'total' => 250,
            'currency' => 'AED',
        ]);
        $currentOrder->items()->create([
            ...$this->catalogOrderItem(Product::firstOrFail(), 1),
            'unit_price' => 250,
            'line_total' => 250,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.dashboard'));

        $response->assertOk()
            ->assertViewHas('currency', 'AED')
            ->assertViewHas('stats', fn (array $stats) => (float) $stats['revenue'] === 250.0
                && (float) $stats['today_revenue'] === 250.0
                && (float) $stats['avg_order'] === 250.0)
            ->assertViewHas('dailySales', fn ($days) => (float) $days->sum('revenue') === 250.0)
            ->assertViewHas('topProducts', fn ($products) => $products->count() === 1
                && (float) $products->first()->revenue === 250.0)
            ->assertSee('250.00 AED');
    }

    public function test_admin_supports_arabic_rtl_and_all_language_switchers(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->withSession(['locale' => 'ar'])
            ->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('<html class="admin-document" lang="ar" dir="rtl">', false)
            ->assertSee('لوحة التحكم')
            ->assertSee('أداء المتجر')
            ->assertSee(route('locale', 'en'), false)
            ->assertSee(route('locale', 'ar'), false)
            ->assertSee(route('locale', 'fr'), false);
    }

    public function test_admin_supports_english_ltr(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->withSession(['locale' => 'en'])
            ->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('<html class="admin-document" lang="en" dir="ltr">', false)
            ->assertSee('Dashboard')
            ->assertSee('Store performance');
    }

    public function test_admin_can_localize_the_announcement_and_phone_numbers_keep_ltr_direction(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'store_name' => 'Maison Atlas',
            'currency' => 'AED',
            'currency_code' => 'AED',
            'primary_color' => '#d99a16',
            'secondary_color' => '#ffbf2f',
            'font_family' => 'Tajawal',
            'phone' => '+971502888133',
            'announcement_text_ar' => 'توصيل سريع داخل الإمارات',
            'announcement_text_en' => 'Fast delivery across the UAE',
            'announcement_text_fr' => 'Livraison rapide aux Émirats',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('settings', ['key' => 'announcement_text_ar', 'value' => 'توصيل سريع داخل الإمارات']);
        $this->actingAs($admin)->get(route('admin.settings.edit'))
            ->assertOk()
            ->assertSee('name="announcement_text_ar"', false)
            ->assertSee('name="announcement_text_en"', false)
            ->assertSee('name="announcement_text_fr"', false);

        $response = $this->withSession(['locale' => 'ar'])->get(route('home'));
        $response->assertOk()->assertSee('توصيل سريع داخل الإمارات');
        $this->assertSame(2, substr_count($response->getContent(), 'class="store-phone-link" dir="ltr"'));
        $this->assertSame(2, substr_count($response->getContent(), '<bdi dir="ltr">+971502888133</bdi>'));

        $this->withSession(['locale' => 'en'])->get(route('home'))
            ->assertOk()
            ->assertSee('Fast delivery across the UAE');
        $this->withSession(['locale' => 'fr'])->get(route('home'))
            ->assertOk()
            ->assertSee('Livraison rapide aux Émirats');
    }

    public function test_arabic_is_the_default_and_french_locale_uses_ltr(): void
    {
        config(['app.locale' => 'ar', 'app.fallback_locale' => 'ar']);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee(route('locale', 'en'), false)
            ->assertSee(route('locale', 'fr'), false);

        $this->get('/language/fr')->assertRedirect();
        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee('<html lang="fr" dir="ltr">', false)
            ->assertSee('Catégorie de produits');
    }

    public function test_admin_can_update_account_email_and_password(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->actingAs($admin)->patch(route('admin.account.update'), [
            'name' => 'Main Admin',
            'email' => 'owner@example.com',
            'current_password' => 'Admin@12345',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $admin->refresh();
        $this->assertSame('Main Admin', $admin->name);
        $this->assertSame('owner@example.com', $admin->email);

        $this->actingAs($admin)->put(route('admin.account.password'), [
            'current_password' => 'Admin@12345',
            'password' => 'NewAdmin123',
            'password_confirmation' => 'NewAdmin123',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('NewAdmin123', $admin->fresh()->password));
    }

    public function test_admin_account_shows_a_localized_error_for_an_incorrect_current_password(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->withSession(['locale' => 'ar'])
            ->actingAs($admin)
            ->patch(route('admin.account.update'), [
                'name' => 'Main Admin',
                'email' => 'owner@example.com',
                'current_password' => 'incorrect-password',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors([
                'current_password' => 'كلمة المرور الحالية غير صحيحة.',
            ]);

        $this->assertSame('admin@example.com', $admin->fresh()->email);
    }

    public function test_admin_forgot_password_sends_link_and_resets_password(): void
    {
        Notification::fake();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->get(route('admin.password.request'))
            ->assertOk()
            ->assertSee('Forgot password');

        $this->post(route('admin.password.email'), ['email' => $admin->email])
            ->assertRedirect()
            ->assertSessionHas('status');

        Notification::assertSentTo($admin, ResetPassword::class);

        $token = Password::broker()->createToken($admin);

        $this->get(route('admin.password.reset', ['token' => $token, 'email' => $admin->email]))
            ->assertOk()
            ->assertSee('New password');

        $this->post(route('admin.password.update'), [
            'token' => $token,
            'email' => $admin->email,
            'password' => 'ResetAdmin123',
            'password_confirmation' => 'ResetAdmin123',
        ])->assertRedirect(route('admin.login'))->assertSessionHas('status');

        $this->assertTrue(Hash::check('ResetAdmin123', $admin->fresh()->password));
    }

    public function test_admin_product_filters_render_management_tools(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $product = Product::where('slug', 'atlas-pure-honey')->firstOrFail();

        $this->actingAs($admin)->get(route('admin.products.index', [
            'q' => $product->sku,
            'category_id' => $product->category_id,
            'status' => 'active',
            'stock_status' => 'in_stock',
            'sort' => 'name_asc',
        ]))
            ->assertOk()
            ->assertSee('Apply')
            ->assertSee($product->sku)
            ->assertSee(route('admin.products.toggle', $product), false)
            ->assertSee(route('products.show', $product), false);
    }

    public function test_admin_can_open_contact_message_detail(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $message = ContactMessage::create([
            'name' => 'Client Test',
            'email' => 'client@example.com',
            'phone' => '0612345678',
            'subject' => 'Question commande',
            'message' => 'Bonjour, je veux plus de détails sur ma commande.',
            'is_read' => false,
        ]);

        $this->actingAs($admin)->get(route('admin.messages.index'))
            ->assertOk()
            ->assertSee('Details')
            ->assertSee(route('admin.messages.show', $message), false);

        $this->actingAs($admin)->get(route('admin.messages.show', $message))
            ->assertOk()
            ->assertSee('Question commande')
            ->assertSee('Client Test')
            ->assertSee('client@example.com')
            ->assertSee('Bonjour, je veux plus de détails');

        $this->assertTrue($message->fresh()->is_read);
    }

    public function test_footer_feedback_is_stored_and_emailed_to_the_admin(): void
    {
        Mail::fake();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('data-feedback-open', false)
            ->assertSee('data-feedback-modal', false)
            ->assertSee('data-safe-submit', false)
            ->assertSee('data-loading-label="Sending…"', false);

        $this->from(route('home'))->post(route('contact.store'), [
            'feedback_modal' => '1',
            'name' => 'Footer Customer',
            'email' => 'customer@example.com',
            'phone' => '0501234567',
            'subject' => 'Suggestion',
            'message' => 'Please add another delivery option.',
        ])->assertRedirect(route('home'))->assertSessionHas('success');

        $message = ContactMessage::where('email', 'customer@example.com')->firstOrFail();
        $this->assertSame('Please add another delivery option.', $message->message);
        Mail::assertSent(ContactMessageAdminMail::class, fn (ContactMessageAdminMail $mail) => $mail->contactMessage->is($message) && $mail->hasTo($admin->email));
    }

    public function test_admin_can_view_update_and_print_order(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $product = Product::where('slug', 'amber-candle')->firstOrFail();

        $this->post(route('cart.store', $product), ['quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Admin Order Customer',
            'phone' => '0501234567',
            'city' => 'Casablanca',
            'address' => 'Adresse test livraison',
            'payment_method' => 'cod',
        ])->assertRedirect();

        $order = Order::with('items')->latest('id')->firstOrFail();
        $this->assertMatchesRegularExpression('/^client_[0-9]{9}$/', $order->customer_name);

        $this->actingAs($admin)->get(route('admin.orders.index'))
            ->assertOk()
            ->assertSee('New orders')
            ->assertSee(route('admin.orders.show', $order), false)
            ->assertSee(route('admin.orders.print', $order), false);

        $this->actingAs($admin)->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee($order->number)
            ->assertSee('Change status')
            ->assertSee('Invoice / print')
            ->assertSee('admin-order-product-image', false)
            ->assertSee('Adresse test livraison');

        $this->actingAs($admin)->patch(route('admin.orders.update', $order), [
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('confirmed', $order->status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->confirmed_at);

        $this->actingAs($admin)->get(route('admin.orders.print', $order))
            ->assertOk()
            ->assertSee('Invoice / Delivery note')
            ->assertSee('Amount to collect')
            ->assertSee('Package label')
            ->assertSee($order->number);
    }

    public function test_admin_can_create_grouped_variants_in_english_and_arabic_with_safe_sort_order(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $categoryId = Category::firstOrFail()->id;

        $response = $this->actingAs($admin)->post(route('admin.products.store'), [
            'category_id' => $categoryId,
            'name_fr' => 'Produit combiné',
            'name_ar' => 'منتج مركب',
            'name_en' => 'Combined product',
            'sku' => 'COMBO-BASE',
            'price' => 100,
            'stock' => 0,
            'has_variants' => 1,
            'is_active' => 1,
            'variant_groups' => [
                [
                    'key' => 'weight',
                    'name_fr' => 'Poids',
                    'name_ar' => 'الوزن',
                    'name_en' => 'Weight',
                    'values' => [
                        ['key' => '500g', 'label_fr' => '500g', 'label_ar' => '500 غ', 'label_en' => '500g'],
                    ],
                ],
                [
                    'key' => 'type',
                    'name_fr' => 'Type',
                    'name_ar' => 'النوع',
                    'name_en' => 'Type',
                    'values' => [
                        ['key' => 'normal', 'label_fr' => 'Normal', 'label_ar' => 'عادي', 'label_en' => 'Normal'],
                        ['key' => 'premium', 'label_fr' => 'Premium', 'label_ar' => 'ممتاز', 'label_en' => 'Premium'],
                    ],
                ],
            ],
            'variants' => [
                1782217458263 => [
                    'name_fr' => '500g - Normal',
                    'name_ar' => '500 غ - عادي',
                    'name_en' => '500g - Normal',
                    'sku' => 'COMBO-500-N',
                    'price' => 110,
                    'stock' => 10,
                    'is_active' => 1,
                    'option_values' => ['weight' => '500g', 'type' => 'normal'],
                ],
                1782217458264 => [
                    'name_fr' => '500g - Premium',
                    'name_ar' => '500 غ - ممتاز',
                    'name_en' => '500g - Premium',
                    'sku' => 'COMBO-500-P',
                    'price' => 130,
                    'stock' => 8,
                    'is_active' => 1,
                    'option_values' => ['weight' => '500g', 'type' => 'premium'],
                ],
            ],
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();
        $product = Product::where('sku', 'COMBO-BASE')->with('variants')->firstOrFail();
        $response->assertRedirect(route('admin.products.edit', $product));
        $this->assertSame('Combined product', $product->name_en);
        $this->assertSame([0, 1], $product->variants->pluck('sort_order')->all());
        $this->assertSame(['weight' => '500g', 'type' => 'normal'], $product->variants->first()->option_values);
        $this->get(route('products.show', $product))
            ->assertOk()
            ->assertSee('data-grouped-variant-picker', false)
            ->assertSee('variant-option-buttons', false)
            ->assertSee('value="'.$product->variants->first()->id.'"', false)
            ->assertDontSee('<select data-product-option', false);
    }

    public function test_product_and_banner_images_are_compressed_to_webp(): void
    {
        Storage::fake('public');
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $categoryId = Category::firstOrFail()->id;

        $productImage = UploadedFile::fake()->image('large-product.jpg', 2200, 1800)->size(50_000);
        $primaryProductImage = UploadedFile::fake()->image('primary-product.jpg', 1800, 1800)->size(3000);
        $productResponse = $this->actingAs($admin)->post(route('admin.products.store'), [
            'category_id' => $categoryId,
            'name_fr' => 'Produit image',
            'name_ar' => 'منتج بصورة',
            'sku' => 'IMAGE-PRODUCT',
            'price' => 100,
            'stock' => 5,
            'is_active' => 1,
            'primary_image_choice' => 'new:1',
            'images' => [$productImage, $primaryProductImage],
        ]);

        $productResponse->assertSessionHasNoErrors();
        $product = Product::where('sku', 'IMAGE-PRODUCT')->with('images')->firstOrFail();
        $this->assertCount(2, $product->images);
        $this->assertFalse($product->images[0]->is_primary);
        $this->assertTrue($product->images[1]->is_primary);
        $this->assertTrue($product->primaryImage->is($product->images[1]));
        $productPath = $product->images->firstOrFail()->path;
        Storage::disk('public')->assertExists($productPath);
        $this->assertStringEndsWith('.webp', $productPath);
        $this->assertLessThan(5000 * 1024, Storage::disk('public')->size($productPath));
        $this->assertLessThanOrEqual(220_000, Storage::disk('public')->size($productPath));
        foreach ([160, 480, 800, 1200] as $width) {
            Storage::disk('public')->assertExists(app(ImageService::class)->pathForWidth($productPath, $width));
        }
        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee('-480.webp', false)
            ->assertDontSee('store-page-loader', false);

        $bannerImage = UploadedFile::fake()->image('large-banner.png', 2400, 1200)->size(5000);
        $bannerResponse = $this->actingAs($admin)->post(route('admin.banners.store'), [
            'title_fr' => 'Bannière test',
            'desktop_image' => $bannerImage,
            'position' => 'home_hero',
            'sort_order' => 0,
            'is_active' => 1,
        ]);

        $bannerResponse->assertSessionHasNoErrors()->assertRedirect(route('admin.banners.index'));
        $banner = Banner::where('title_fr', 'Bannière test')->firstOrFail();
        Storage::disk('public')->assertExists($banner->desktop_image);
        $this->assertStringEndsWith('.webp', $banner->desktop_image);
        $this->assertLessThan(5000 * 1024, Storage::disk('public')->size($banner->desktop_image));
        foreach ([640, 1200, 1920] as $width) {
            Storage::disk('public')->assertExists(app(ImageService::class)->pathForWidth($banner->desktop_image, $width));
        }
        $this->assertLessThanOrEqual(
            160_000,
            Storage::disk('public')->size(app(ImageService::class)->pathForWidth($banner->desktop_image, 640)),
        );
    }

    public function test_minimal_product_form_normalizes_variant_keys_and_optional_fields(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.products.store'), [
            'category_id' => Category::firstOrFail()->id,
            'name_fr' => 'Huile facile',
            'price' => 120,
            'promo_price' => 120,
            'has_variants' => 1,
            'is_active' => 1,
            'variant_groups' => [
                [
                    'key' => 'Poids net',
                    'name_fr' => 'Poids net',
                    'values' => [
                        ['key' => '500 g', 'label_fr' => '500 g'],
                    ],
                ],
                [
                    'key' => 'Type',
                    'name_fr' => 'Type',
                    'values' => [
                        ['key' => 'Huile sèche', 'label_fr' => 'Huile sèche'],
                    ],
                ],
            ],
            'variants' => [
                [
                    'promo_price' => 120,
                    'is_active' => 1,
                    'option_values' => [
                        'Poids net' => '500 g',
                        'Type' => 'Huile sèche',
                    ],
                ],
            ],
        ]);

        $response->assertSessionHasNoErrors();
        $product = Product::where('name_fr', 'Huile facile')->with('variants')->firstOrFail();
        $response->assertRedirect(route('admin.products.edit', $product));

        $this->assertSame('Huile facile', $product->name_ar);
        $this->assertNotEmpty($product->sku);
        $this->assertNull($product->promo_price);
        $this->assertSame('poids-net', $product->variant_groups[0]['key']);
        $this->assertSame('huile-seche', $product->variant_groups[1]['values'][0]['key']);

        $variant = $product->variants->firstOrFail();
        $this->assertSame('500 g - Huile sèche', $variant->name_fr);
        $this->assertSame('500 g - Huile sèche', $variant->name_ar);
        $this->assertNotEmpty($variant->sku);
        $this->assertSame(120.0, (float) $variant->price);
        $this->assertNull($variant->promo_price);
        $this->assertSame(['poids-net' => '500-g', 'type' => 'huile-seche'], $variant->option_values);
    }

    public function test_automatic_product_slug_is_suffixed_when_the_name_already_exists(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $category = Category::firstOrFail();

        Product::create([
            'category_id' => $category->id,
            'name_ar' => 'جلابة مغربية',
            'name_fr' => 'Djellaba marocaine',
            'name_en' => 'Djellaba marocaine',
            'slug' => 'djellaba-marocaine',
            'sku' => 'DJELLABA-1',
            'price' => 500,
            'stock' => 0,
            'has_variants' => false,
            'is_featured' => false,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.products.store'), [
            'category_id' => $category->id,
            'name_fr' => 'Djellaba marocaine',
            'name_ar' => 'جلابة مغربية',
            'price' => 500,
            'promo_price' => 450,
            'is_active' => 1,
        ]);

        $response->assertSessionHasNoErrors();
        $createdProduct = Product::where('slug', 'djellaba-marocaine-2')->firstOrFail();
        $response->assertRedirect(route('admin.products.edit', $createdProduct));
    }

    public function test_explicit_duplicate_product_slug_is_rejected_by_validation(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $existingProduct = Product::firstOrFail();

        $response = $this->actingAs($admin)
            ->from(route('admin.products.create'))
            ->post(route('admin.products.store'), [
                'category_id' => Category::firstOrFail()->id,
                'name_fr' => 'Another product',
                'name_ar' => 'منتج آخر',
                'slug' => $existingProduct->slug,
                'price' => 100,
                'is_active' => 1,
            ]);

        $response->assertRedirect(route('admin.products.create'));
        $response->assertSessionHasErrors('slug');
        $this->assertDatabaseMissing('products', ['name_en' => 'Another product']);
    }

    public function test_invalid_image_content_is_rejected_even_with_a_jpg_extension(): void
    {
        Storage::fake('public');
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $invalid = UploadedFile::fake()->createWithContent('not-really-an-image.jpg', 'plain text');

        $this->actingAs($admin)->post(route('admin.products.store'), [
            'category_id' => Category::firstOrFail()->id,
            'name_fr' => 'Image invalide',
            'name_ar' => 'صورة غير صالحة',
            'sku' => 'INVALID-IMAGE',
            'price' => 10,
            'stock' => 1,
            'is_active' => 1,
            'images' => [$invalid],
        ])->assertSessionHasErrors('images.0');

        $this->assertDatabaseMissing('products', ['sku' => 'INVALID-IMAGE']);
    }

    public function test_invalid_promo_price_is_ignored_instead_of_blocking_product_creation(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $response = $this->actingAs($admin)->post(route('admin.products.store'), [
            'category_id' => Category::firstOrFail()->id,
            'name_fr' => 'Prix invalide',
            'name_ar' => 'سعر غير صالح',
            'sku' => 'INVALID-PROMO',
            'price' => 100,
            'promo_price' => 100,
            'stock' => 5,
            'is_active' => 1,
        ]);

        $response->assertSessionHasNoErrors();
        $product = Product::where('sku', 'INVALID-PROMO')->firstOrFail();
        $response->assertRedirect(route('admin.products.edit', $product));
        $this->assertNull($product->promo_price);
    }

    public function test_cart_drawer_markup_and_json_mutations_work(): void
    {
        $product = Product::where('slug', 'amber-candle')->firstOrFail();

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('data-cart-drawer', false)
            ->assertSee('data-cart-open', false)
            ->assertSee('data-mobile-cart-label', false)
            ->assertSee('data-cart-product-count="'.$product->id.'"', false)
            ->assertSee('data-default-label="'.__('store.view_cart').'"', false);

        $add = $this->postJson(route('cart.store', $product), ['quantity' => 1]);
        $add->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('product_counts.'.$product->id, 1)
            ->assertJsonStructure(['message', 'count', 'subtotal', 'formatted_subtotal', 'product_counts', 'html']);
        $this->assertStringContainsString($product->name_en, $add->json('html'));
        $homeAfterAdd = $this->get(route('home'));
        $homeAfterAdd->assertOk()->assertSee('data-cart-product-count="'.$product->id.'"', false);
        $this->assertMatchesRegularExpression(
            '/data-cart-product-count="'.$product->id.'"[^>]*>1<\/span>/',
            $homeAfterAdd->getContent()
        );

        $key = $product->id.':base';
        $update = $this->patchJson(route('cart.update', $key), ['quantity' => 2]);
        $update->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('product_counts.'.$product->id, 2);

        $remove = $this->deleteJson(route('cart.destroy', $key));
        $remove->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('product_counts', []);
        $this->assertStringContainsString(__('store.empty_cart'), $remove->json('html'));
    }

    public function test_admin_shipping_settings_and_free_delivery_rules_work(): void
    {
        foreach ([
            'shipping_fee' => '50',
            'free_shipping_threshold' => '1000',
            'free_shipping_cities' => "Rabat\nMarrakech",
        ] as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['group' => 'shipping', 'value' => $value]);
        }

        $shipping = app(ShippingService::class);
        $this->assertSame(50.0, $shipping->quote(200, 'Casablanca')['fee']);
        $this->assertSame('standard', $shipping->quote(200, 'Casablanca')['reason']);
        $this->assertSame(0.0, $shipping->quote(1000, 'Casablanca')['fee']);
        $this->assertSame('threshold', $shipping->quote(1000, 'Casablanca')['reason']);
        $this->assertSame(0.0, $shipping->quote(200, 'RABAT')['fee']);
        $this->assertSame('city', $shipping->quote(200, 'RABAT')['reason']);

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->actingAs($admin)->get(route('admin.settings.edit'))
            ->assertOk()
            ->assertSee('free_shipping_threshold', false)
            ->assertSee('free_shipping_cities', false);

        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $this->get(route('products.show', $product))
            ->assertOk()
            ->assertSee(__('store.free_shipping_from', ['amount' => '1,000.00 MAD']))
            ->assertSee('data-buy-now', false);

        $this->post(route('cart.store', $product), ['quantity' => 1])->assertRedirect();
        $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Standard Delivery',
            'phone' => '0501234567',
            'city' => 'Casablanca',
            'address' => 'Centre ville',
            'payment_method' => 'cod',
        ])->assertRedirect();

        $standardOrder = Order::latest('id')->firstOrFail();
        $this->assertSame(50.0, (float) $standardOrder->shipping_total);
        $this->assertSame((float) $standardOrder->subtotal + 50.0, (float) $standardOrder->total);

        $this->post(route('cart.store', $product), ['quantity' => 1])->assertRedirect();
        $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Free City Delivery',
            'phone' => '0501234567',
            'city' => 'Rabat',
            'address' => 'Agdal',
            'payment_method' => 'cod',
        ])->assertRedirect();

        $freeOrder = Order::latest('id')->firstOrFail();
        $this->assertSame(0.0, (float) $freeOrder->shipping_total);
        $this->assertSame((float) $freeOrder->subtotal, (float) $freeOrder->total);
    }

    public function test_delivery_price_changed_in_admin_is_immediately_used_by_storefront(): void
    {
        Setting::updateOrCreate(['key' => 'shipping_fee'], [
            'group' => 'shipping',
            'value' => '20',
        ]);

        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $this->post(route('cart.store', $product), ['quantity' => 1])->assertRedirect();
        $this->get(route('cart.index'))
            ->assertOk()
            ->assertSee('20.00 MAD');
        $this->get(route('checkout.create'))
            ->assertOk()
            ->assertSee('20.00 MAD')
            ->assertDontSee(__('store.shipping_standard'));

        $settings = Setting::query()->pluck('value', 'key')->all();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'store_name' => $settings['store_name'],
            'currency' => $settings['currency'],
            'currency_code' => $settings['currency_code'],
            'primary_color' => $settings['primary_color'],
            'secondary_color' => $settings['secondary_color'],
            'font_family' => $settings['font_family'],
            'shipping_fee' => '75',
            'homepage_sections' => HomepageSection::query()->pluck('key')->all(),
        ])->assertRedirect();

        $this->assertDatabaseHas('settings', [
            'key' => 'shipping_fee',
            'value' => '75',
        ]);
        $this->get(route('cart.index'))
            ->assertOk()
            ->assertSee('75.00 MAD')
            ->assertDontSee('20.00 MAD');
    }

    public function test_arabic_storefront_uses_rtl_direction(): void
    {
        $this->withSession(['locale' => 'ar'])
            ->get(route('home'))
            ->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('mobile-language-switcher', false)
            ->assertSee(route('locale', 'en'), false)
            ->assertSee(route('locale', 'fr'), false)
            ->assertSee('توصيل في جميع انحاء الإمارات')
            ->assertSee('data-cart-drawer', false);
    }
}
