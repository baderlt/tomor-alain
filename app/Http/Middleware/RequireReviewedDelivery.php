<?php

namespace App\Http\Middleware;

use App\Services\Storefront\MarketCheckout;
use Closure;
use Illuminate\Http\Request;

final class RequireReviewedDelivery
{
    public function handle(Request $request, Closure $next)
    {
        if (MarketCheckout::enabled() && ! app(MarketCheckout::class)->allowsTestOrder($request)) {
            return response()->json(['code'=>'delivery_review_required','message'=>__('store-market.cart_changed')],409,
                ['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow']);
        }
        return $next($request);
    }
}
