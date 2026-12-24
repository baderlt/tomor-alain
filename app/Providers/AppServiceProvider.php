<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\Setting;
use App\Services\CartService;
use App\Services\Storefront\MarketPreview;
use App\Services\Storefront\MarketCart;
use App\Http\Middleware\StartMarketSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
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
        $this->app->singleton(StartSession::class, static fn ($app) => new StartMarketSession(
            $app->make(SessionManager::class), static fn () => $app->make(CacheFactory::class)
        ));
        $this->app->bind(\App\Services\Payments\MarketMyFatoorahTransport::class, \App\Services\Storefront\MarketPaymentSimulator::class);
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
            if (in_array($view->name(), ['store.market-order-receipt','store.market-order-conflict','store.market-payment-gateway','store.market-payment-result','store.market-payment-conflict','store.market-hosted-status'], true)) { return; }

            if ($view->name() === 'layouts.store' && ($view->getData()['privateOrderResult'] ?? false)) {
                $settings = Setting::allCached();
                $view->with([
                    'storeSettings' => $settings,
                    'announcementText' => trim((string) ($settings['announcement_text_'.app()->getLocale()] ?? '')) ?: __('store.delivery_message'),
                    'navCategories' => Category::cachedNavigation(),
                    'storefrontPaymentMethods' => collect(),
                ]);

                return;
            }

            $market = MarketPreview::viewData($request);
            $view->with($market);
            if (($market['marketCartPreview'] ?? false) && $request->isMethod('GET')
                && ! $request->expectsJson() && ! $request->routeIs('products.quick-view','search.suggestions')) {
                app(MarketCart::class)->state($request, true);
            }
            if (in_array($view->name(), ['store.market-unavailable','store.market-checkout-summary','store.market-delivery-checkout'], true)) {
                return; // Never reconcile, convert or clear an existing cart on a blocked-market screen.
            }
            if (! $request->attributes->has('storefront_data')) {
                $restricted = $market !== [] && ! $market['marketCanBuy'];
                $snapshot = $market['marketCartQuote'] ?? ($restricted ? ['items' => collect(), 'count' => 0, 'subtotal' => 0, 'shipping' => []]
                    : app(CartService::class)->snapshot());
                $settings = Setting::allCached();
                $locale = in_array(app()->getLocale(), ['ar', 'en', 'fr'], true) ? app()->getLocale() : 'en';
                $announcement = trim((string) ($settings['announcement_text_'.$locale] ?? ''));
                $paymentInfo = app(StorefrontPaymentMethods::class);
                $activePaymentMethods = $market === [] ? $paymentInfo->active() : $paymentInfo->market($market);
                $request->attributes->set('storefront_data', [
                    'storeSettings' => $settings,
                    'announcementText' => $announcement !== '' ? $announcement : __('store.delivery_message'),
                    'navCategories' => Category::cachedNavigation(),
                    'cartItems' => $snapshot['items'],
                    'cartSubtotal' => $snapshot['subtotal'],
                    'cartCount' => $snapshot['count'],
                    'shippingQuote' => $snapshot['shipping'],
                    'tabbySnippet' => $market === [] && Setting::currencyCode() === 'AED' ? app(TabbyService::class)->snippetConfiguration() : null,
                    'storefrontPaymentMethods' => $activePaymentMethods,
                    'storefrontHomePaymentMethods' => $request->routeIs('home') ? $paymentInfo->home($activePaymentMethods) : collect(),
                ]);
            }

            $view->with($request->attributes->get('storefront_data'));
        });
    }
}
