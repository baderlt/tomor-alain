<?php

namespace App\Console\Commands;

use App\Models\MetaEvent;
use App\Models\Order;
use App\Services\MetaConversionsApiService;
use App\Services\MetaTracking;
use Illuminate\Console\Command;

class DeliverMetaEvents extends Command
{
    protected $signature = 'meta:deliver';

    protected $description = 'Recover recent Meta purchases and deliver pending events with bounded retries';

    public function handle(MetaTracking $tracking, MetaConversionsApiService $api): int
    {
        if (! $tracking->enabled()) {
            return self::SUCCESS;
        }
        // Recover a crash between committed payment verification and event recording.
        Order::whereIn('id', MetaEvent::select('order_id')->where('event_name', 'AddPaymentInfo'))
            ->whereNotIn('id', MetaEvent::select('order_id')->where('event_name', 'Purchase')->whereNotNull('order_id'))
            ->where('created_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->where('payment_method', 'cod')->orWhere('payment_status', 'paid'))
            ->limit(100)->get()->each(fn (Order $order) => $tracking->purchase($order));

        MetaEvent::where('capi_enabled', true)->whereNull('sent_at')->where('attempts', '<', 8)
            ->where('available_at', '<=', now())->where('created_at', '>=', now()->subDay())
            ->orderBy('id')->limit(100)->pluck('id')->each(fn ($id) => $api->deliver($id));

        return self::SUCCESS;
    }
}
