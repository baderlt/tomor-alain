<?php

namespace App\Http\Middleware;

use App\Services\Storefront\StoreCountryContext;
use App\Services\Storefront\MarketPreview;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ResolveStoreCountry
{
    public function handle(Request $request, Closure $next): Response
    {
        // Keep the legacy hot path free of geo logic, sessions writes and country queries.
        if (! config('app.multi_country')) {
            return $next($request);
        }

        if (MarketPreview::enabled()) {
            return app(PrepareStoreMarketPreview::class)->handle($request, $next);
        }
        $context = app(StoreCountryContext::class)->resolve($request);
        $request->attributes->set('storefront_country', $context['code']);
        $request->attributes->set('storefront_country_source', $context['source']);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
