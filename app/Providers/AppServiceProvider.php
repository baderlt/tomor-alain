<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\Setting;
use App\Services\CartService;
use App\Services\MetaTracking;
use App\Services\Payments\TabbyService;
use App\Services\StorefrontPaymentMethods;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CartService::class);
        $this->app->scoped(MetaTracking::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ResetPassword::createUrlUsing(fn ($notifiable, string $token) => route('admin.password.reset', [
            'token' => $token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]));

        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('contact', fn (Request $request) => Limit::perMinute(3)->by($request->ip()));
        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(5)->by($request->ip().'|'.$request->input('email')));

        View::composer(['layouts.store', 'store.*', 'partials.cart-drawer-content'], function ($view) {
            $request = request();

            if (! $request->attributes->has('storefront_data')) {
                $cart = app(CartService::class);
                $snapshot = $cart->snapshot();
                $settings = Setting::allCached();
                $locale = in_array(app()->getLocale(), ['ar', 'en', 'fr'], true) ? app()->getLocale() : 'en';
                $announcement = trim((string) ($settings['announcement_text_'.$locale] ?? ''));
                $paymentInfo = app(StorefrontPaymentMethods::class);
                $activePaymentMethods = $paymentInfo->active();
                $request->attributes->set('storefront_data', [
                    'storeSettings' => $settings,
                    'announcementText' => $announcement !== '' ? $announcement : __('store.delivery_message'),
                    'navCategories' => Category::cachedNavigation(),
                    'cartItems' => $snapshot['items'],
                    'cartSubtotal' => $snapshot['subtotal'],
                    'cartCount' => $snapshot['count'],
                    'shippingQuote' => $snapshot['shipping'],
                    'tabbySnippet' => Setting::currencyCode() === 'AED' ? app(TabbyService::class)->snippetConfiguration() : null,
                    'storefrontPaymentMethods' => $activePaymentMethods,
                    'storefrontHomePaymentMethods' => $request->routeIs('home') ? $paymentInfo->home($activePaymentMethods) : collect(),
                ]);
            }

            $view->with($request->attributes->get('storefront_data'));
        });
    }
}
