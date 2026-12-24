<?php

namespace App\Http\Middleware;

use App\Services\Storefront\MarketCart;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

final class StartMarketSession extends StartSession
{
    public function handle($request, Closure $next)
    {
        $cookieName = (string) config('session.cookie');
        if (! MarketCart::enabled() || (! $request->cookies->has($cookieName)
            && ! $request->routeIs('cart.*', 'checkout.*', 'storefront.country.select'))) {
            return parent::handle($request, $next);
        }

        // All cookie-sharing browser requests must participate. Even an unrelated read
        // can save an older copy of the whole Laravel session when its response finishes.
        $allowed = ['file', 'redis', 'database'];
        if (app()->environment('testing')) {
            $allowed[] = 'array'; // For single-process tests ONLY; never a staging lock.
        }
        try {
            $store = $this->manager->blockDriver() ?? config('cache.default');
            if (! is_string($store) || ! in_array(config('cache.stores.'.$store.'.driver'), $allowed, true)
                || ! in_array(config('session.driver'), $allowed, true)) {
                return $this->unavailable($request);
            }
            $repo = $this->cache($store);
            if (! $repo->getStore() instanceof LockProvider) {
                return $this->unavailable($request);
            }
            $session = $this->getSession($request); // Read the cookie id, NOT the session contents.
            // Same lock namespace as Laravel's native session blocking. The hosting
            // request deadline must be shorter than this lease; do not run external I/O here.
            $lock = $repo->lock('session:'.$session->getId(), 180);
            $lock->betweenBlockedAttemptsSleepFor(50)->block(3);
        } catch (LockTimeoutException) {
            return $this->unavailable($request, true);
        } catch (\Throwable) {
            return $this->unavailable($request);
        }

        try {
            return $this->handleStatefulRequest($request, $session, $next); // Includes final save.
        } finally {
            $lock->release();
        }
    }

    protected function storeCurrentUrl(\Illuminate\Http\Request $request, $session)
    {
        if (\App\Services\Storefront\MarketCheckout::enabled() && $request->routeIs('checkout.*')) {
            // Never put address/contact/map data supplied in an unexpected query into the session or Referer.
            if ($request->isMethod('GET') && ! $request->ajax() && ! $request->prefetch()) {
                $session->setPreviousUrl(route('checkout.create'));
            }
            return;
        }
        parent::storeCurrentUrl($request,$session);
    }

    private function unavailable($request, bool $busy = false): Response
    {
        if ($busy && ! $request->expectsJson() && ! $request->isJson()
            && $request->routeIs('checkout.delivery.country')) {
            return to_route('checkout.create', status: 303)
                ->header('Cache-Control', 'private, no-store')
                ->header('Referrer-Policy', 'no-referrer');
        }

        $status = $busy ? 409 : 503;
        $message = __($busy ? 'store-market.cart_busy' : 'store-market.cart_temporarily_unavailable');
        $response = $request->expectsJson()
            ? response()->json(['code' => $busy ? 'market_cart_busy' : 'market_cart_unavailable', 'message' => $message], $status)
            : response($message, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Retry-After', '1');

        return $response;
    }
}
