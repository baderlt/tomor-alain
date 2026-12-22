<?php

namespace App\Http\Middleware;

use App\Services\Storefront\MarketPreview;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PrepareStoreMarketPreview
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! MarketPreview::enabled()) {
            return $next($request);
        }
        $market = MarketPreview::current($request);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Storefront-Market', $market['code'] ?? 'none');

        return $response;
    }
}
