<?php

namespace App\Http\Controllers\Admin;

use App\Models\Order;
use App\Services\Storefront\MarketNotifications;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MarketNotificationPreviewController
{
    public function __invoke(Request $r,string $order): Response
    {
        $headers=['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow'];
        if (!MarketNotifications::enabled() || $r->query->count()!==0) {return response('Not Found',404,$headers);}
        $o=Order::whereKey($order)->first(['id','number','delivery_country_code','currency','total','payment_method','market_order_snapshot']);
        if (!$o || !MarketNotifications::accepts($o)) {return response('Not Found',404,$headers);}
        $noticePreview=MarketNotifications::preview($o);
        return $r->expectsJson()?response()->json(compact('noticePreview'),200,$headers):
            response()->view('admin.market-notifications.preview',compact('noticePreview'),200,$headers);
    }
}
