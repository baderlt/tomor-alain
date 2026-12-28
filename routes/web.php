<?php

use App\Http\Controllers\Admin\AccountController as AdminAccountController;
use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\BannerController as AdminBannerController;
use App\Http\Controllers\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Admin\ContactMessageController as AdminContactMessageController;
use App\Http\Controllers\Admin\CountrySettingsController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PageController as AdminPageController;
use App\Http\Controllers\Admin\PasswordResetController as AdminPasswordResetController;
use App\Http\Controllers\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\MarketDeliveryController;
use App\Http\Middleware\GuardDeliveryPreview;
use App\Http\Middleware\RequireReviewedDelivery;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MetaProductViewController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\Payment\MyFatoorahController;
use App\Http\Controllers\Payment\BnplController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\StoreCountrySelectionController;
use App\Http\Middleware\ResolveStoreCountry;
use App\Http\Middleware\PrepareStoreMarketPreview;
use App\Http\Middleware\GuardMarketPurchase;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->middleware(ResolveStoreCountry::class)->name('home');
Route::get('/products', [CatalogController::class, 'index'])->middleware(ResolveStoreCountry::class)->name('products.index');
Route::get('/search', [CatalogController::class, 'search'])->middleware('throttle:search')->middleware(ResolveStoreCountry::class)->name('search.index');
Route::get('/search/suggestions', [SearchController::class, 'suggestions'])->middleware(['throttle:search', PrepareStoreMarketPreview::class])->name('search.suggestions');
Route::get('/categories/{category}', [CatalogController::class, 'category'])->middleware(ResolveStoreCountry::class)->name('categories.show');
Route::get('/products/{product}/quick-view', [CatalogController::class, 'quickView'])->middleware(ResolveStoreCountry::class)->name('products.quick-view');
Route::get('/products/{product}', [CatalogController::class, 'show'])->middleware(ResolveStoreCountry::class)->name('products.show');
Route::post('/meta/products/{product}/view', MetaProductViewController::class)
    ->middleware('throttle:60,1')->name('meta.product-view');

Route::get('/cart', [CartController::class, 'index'])->middleware([PrepareStoreMarketPreview::class, GuardMarketPurchase::class])->name('cart.index');
Route::post('/cart/estimate', [CartController::class, 'estimate'])->middleware([PrepareStoreMarketPreview::class, GuardMarketPurchase::class])->name('cart.estimate');
Route::post('/cart/{product}', [CartController::class, 'store'])->middleware([PrepareStoreMarketPreview::class, GuardMarketPurchase::class])->name('cart.store');
Route::patch('/cart/{key}', [CartController::class, 'update'])->middleware([PrepareStoreMarketPreview::class, GuardMarketPurchase::class])->name('cart.update');
Route::delete('/cart/{key}', [CartController::class, 'destroy'])->middleware([PrepareStoreMarketPreview::class, GuardMarketPurchase::class])->name('cart.destroy');

// Browser return triggers an independent inquiry; it cannot approve a payment.
Route::get('/payments/market/myfatoorah/return/{attempt}', \App\Http\Controllers\HostedMarketReturnController::class)
    ->whereUuid('attempt')->middleware('throttle:30,1')->name('market.hosted.return');

// Every simulator write, including the signed webhook exercise, uses normal web CSRF.
Route::prefix('/checkout/market/payment/{attempt}')->whereUuid('attempt')->name('checkout.market.payment.')->group(function () {
    Route::get('', \App\Http\Controllers\MarketPaymentController::class)->name('show');
    foreach (['simulate','retry','callback','webhook'] as $action) {
        Route::post('/'.$action, \App\Http\Controllers\MarketPaymentController::class)->name($action);
    }
});
Route::post('/checkout/market/order', \App\Http\Controllers\MarketOrderController::class)->middleware(PrepareStoreMarketPreview::class)->name('checkout.market.order');
Route::post('/checkout/delivery/country', [MarketDeliveryController::class, 'country'])->middleware([PrepareStoreMarketPreview::class, GuardDeliveryPreview::class])->name('checkout.delivery.country');
Route::post('/checkout/delivery/review', [MarketDeliveryController::class, 'review'])->middleware([PrepareStoreMarketPreview::class, GuardDeliveryPreview::class])->name('checkout.delivery.review');
Route::post('/checkout/delivery/refresh', [MarketDeliveryController::class, 'refresh'])->middleware(PrepareStoreMarketPreview::class)->name('checkout.delivery.refresh');
Route::get('/checkout/delivery/{step}', [MarketDeliveryController::class, 'resume'])->whereIn('step', ['country', 'review']);
Route::post('/checkout/delivery/location', [MarketDeliveryController::class, 'location'])->middleware('throttle:60,1,checkout-location:')->name('checkout.delivery.location');
Route::get('/checkout', [CheckoutController::class, 'create'])->middleware([PrepareStoreMarketPreview::class, GuardMarketPurchase::class])->name('checkout.create');
Route::post('/checkout', [CheckoutController::class, 'store'])->middleware('throttle:checkout')->middleware([PrepareStoreMarketPreview::class, GuardMarketPurchase::class, RequireReviewedDelivery::class])->name('checkout.store');
Route::get('/order/success/{token}', [CheckoutController::class, 'success'])->name('order.success');
Route::get('/payments/myfatoorah/callback/{token}', [MyFatoorahController::class, 'callback'])->name('payments.myfatoorah.callback');
Route::post('/payments/myfatoorah/webhook', [MyFatoorahController::class, 'webhook'])->middleware('throttle:120,1')->name('payments.myfatoorah.webhook');
Route::get('/payments/myfatoorah/failed/{token}', [MyFatoorahController::class, 'failed'])->name('payments.myfatoorah.failed');
Route::post('/payments/myfatoorah/retry/{token}', [MyFatoorahController::class, 'retry'])->middleware('throttle:checkout')->name('payments.myfatoorah.retry');
Route::get('/payments/{provider}/return/{token}', [BnplController::class, 'returned'])->whereIn('provider', ['tabby', 'tamara'])->name('payments.bnpl.return');
Route::get('/payments/tabby/cancel/{token}', [BnplController::class, 'tabbyCancelled'])->name('payments.tabby.cancel');
Route::get('/payments/tabby/failure/{token}', [BnplController::class, 'tabbyFailure'])->name('payments.tabby.failure');
Route::post('/payments/{provider}/webhook', [BnplController::class, 'webhook'])->whereIn('provider', ['tabby', 'tamara'])->middleware('throttle:120,1')->name('payments.bnpl.webhook');
Route::get('/payments/{provider}/failed/{token}', [BnplController::class, 'failed'])->whereIn('provider', ['tabby', 'tamara'])->name('payments.bnpl.failed');
Route::post('/payments/{provider}/retry/{token}', [BnplController::class, 'retry'])->whereIn('provider', ['tabby', 'tamara'])->middleware('throttle:checkout')->name('payments.bnpl.retry');

Route::get('/contact', [ContactController::class, 'create'])->middleware(ResolveStoreCountry::class)->name('contact.create');
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:contact')->name('contact.store');
Route::get('/pages/{page}', [PageController::class, 'show'])->middleware(ResolveStoreCountry::class)->name('pages.show');
Route::post('/storefront/country', StoreCountrySelectionController::class)->middleware(GuardMarketPurchase::class)->name('storefront.country.select');
Route::get('/language/{locale}', LocaleController::class)->name('locale');
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->middleware(ResolveStoreCountry::class)->name('sitemap');
Route::get('/robots.txt', [SeoController::class, 'robots'])->name('robots');

Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/login', [AdminAuthController::class, 'create'])->name('login');
        Route::post('/login', [AdminAuthController::class, 'store'])->middleware('throttle:admin-login')->name('login.store');
        Route::get('/forgot-password', [AdminPasswordResetController::class, 'request'])->name('password.request');
        Route::post('/forgot-password', [AdminPasswordResetController::class, 'email'])->middleware('throttle:admin-login')->name('password.email');
        Route::get('/reset-password/{token}', [AdminPasswordResetController::class, 'reset'])->name('password.reset');
        Route::post('/reset-password', [AdminPasswordResetController::class, 'update'])->middleware('throttle:admin-login')->name('password.update');
    });
    Route::middleware(['auth', 'admin'])->group(function () {
        Route::post('/logout', [AdminAuthController::class, 'destroy'])->name('logout');
        Route::get('/', AdminDashboardController::class)->name('dashboard');
        Route::get('/account', [AdminAccountController::class, 'edit'])->name('account.edit');
        Route::patch('/account', [AdminAccountController::class, 'update'])->name('account.update');
        Route::put('/account/password', [AdminAccountController::class, 'password'])->name('account.password');
        Route::resource('categories', AdminCategoryController::class)->except('show');
        Route::patch('products/{product}/toggle', [AdminProductController::class, 'toggle'])->name('products.toggle');
        Route::patch('products/{product}/country-prices', [AdminProductController::class, 'updateCountryPrices'])->name('products.country-prices.update');
        Route::resource('products', AdminProductController::class)->except('show');
        Route::resource('banners', AdminBannerController::class)->except('show');
        Route::get('market-notifications/{order}', \App\Http\Controllers\Admin\MarketNotificationPreviewController::class)
            ->whereNumber('order')->name('market-notifications.show');
        Route::get('orders/{order}/print', [AdminOrderController::class, 'print'])->name('orders.print');
        Route::resource('orders', AdminOrderController::class)->only(['index', 'show', 'update']);
        Route::get('/settings', [AdminSettingsController::class, 'edit'])->name('settings.edit');
        Route::get('/settings/countries/{code?}', [CountrySettingsController::class, 'edit'])
            ->whereIn('code', ['AE', 'QA', 'OM'])->name('countries.edit');
        Route::put('/settings/countries/{country}', [CountrySettingsController::class, 'update'])
            ->whereIn('country', ['AE', 'QA', 'OM'])->name('countries.update');
        Route::put('/settings', [AdminSettingsController::class, 'update'])->name('settings.update');
        Route::put('/settings/payments', [AdminSettingsController::class, 'payments'])->name('settings.payments');
        Route::post('/settings/tabby/webhook/{environment}', [AdminSettingsController::class, 'connectTabbyWebhook'])
            ->whereIn('environment', ['test', 'live'])->middleware('throttle:6,1')->name('settings.tabby.webhook');
        Route::put('/settings/mail', [AdminSettingsController::class, 'mail'])->name('settings.mail');
        Route::put('/settings/notifications', [AdminSettingsController::class, 'notifications'])->name('settings.notifications');
        Route::resource('pages', AdminPageController::class)->only(['index', 'edit', 'update']);
        Route::resource('messages', AdminContactMessageController::class)->only(['index', 'show', 'destroy']);
    });
});
