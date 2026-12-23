<?php

namespace App\Services;

use App\Jobs\SendMetaEvent;
use App\Models\MetaEvent;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MetaTracking
{
    public function __construct(private readonly MetaCustomerData $customer, private readonly MetaEventData $data) {}

    public function enabled(): bool
    {
        return preg_match('/^[0-9]+$/D', (string) config('meta.pixel_id')) === 1;
    }

    public function record(string $name, callable $data): ?array
    {
        return $this->safely(function () use ($name, $data) {
            $event = $this->persist($name, $data(), $this->customer->fromRequest(request()));
            $browser = $event->browserEvent();
            $this->addBrowserEvent($browser);

            return $browser;
        });
    }

    public function checkout(Order $order): void
    {
        if (\App\Services\Payments\LegacyPaymentBoundary::marked($order)) {
            return;
        }

        $this->safely(function () use ($order) {
            if (! $order->wasRecentlyCreated && ! MetaEvent::where('order_id', $order->id)->where('event_name', 'AddPaymentInfo')->exists()) {
                return; // A retry of a historical checkout must not backfill conversions.
            }
            $userData = $this->customer->fromRequest(request(), $order);
            DB::afterCommit(function () use ($order, $userData) {
                $this->safely(function () use ($order, $userData) {
                    $this->persist('AddPaymentInfo', $this->data->order($order), $userData, $order);
                    session()->put('meta.orders.'.$order->id, true);
                    if ($order->payment_method === 'cod') {
                        $this->purchase($order);
                    }
                });
            });
        });
    }

    public function purchase(Order $order): void
    {
        if (\App\Services\Payments\LegacyPaymentBoundary::marked($order)) {
            return;
        }

        $this->safely(function () use ($order) {
            DB::afterCommit(function () use ($order) {
                $this->safely(function () use ($order) {
                    $order->refresh();
                    if ($order->status === 'cancelled' || ! ($order->payment_method === 'cod'
                        || ($order->payment_method === 'myfatoorah' && $order->payment_status === 'paid' && $order->paid_at))) {
                        return;
                    }
                    // Use the original checkout context, never webhook/gateway request metadata.
                    $context = MetaEvent::where('order_id', $order->id)->where('event_name', 'AddPaymentInfo')->first();
                    if (! $context) {
                        return; // Do not backfill historical/untracked orders.
                    }
                    $this->persist('Purchase', $this->data->order($order), $context->payload['user_data'], $order,
                        $context->payload['event_source_url'], $order->payment_method === 'cod' ? $order->created_at->timestamp : $order->paid_at->timestamp);
                });
            });
        });
    }

    public function claimOrderBrowserEvents(Order $order): void
    {
        if (\App\Services\Payments\LegacyPaymentBoundary::marked($order)) {
            return;
        }

        $this->safely(function () use ($order) {
            if (! session('meta.orders.'.$order->id)) {
                return;
            }
            $events = MetaEvent::where('order_id', $order->id)->where('pixel_id', config('meta.pixel_id'))->whereNull('browser_claimed_at')
                ->where('created_at', '>=', now()->subDay())->orderBy('id')->get();
            foreach ($events as $event) {
                if ($event->event_name === 'Purchase' && ($order->status === 'cancelled'
                    || ($order->payment_method !== 'cod' && $order->payment_status !== 'paid'))) {
                    continue;
                }
                if (MetaEvent::whereKey($event->id)->whereNull('browser_claimed_at')->update(['browser_claimed_at' => now()])) {
                    $this->addBrowserEvent($event->browserEvent());
                }
            }
        });
    }

    public function pageEvents(): array
    {
        if (! request()->attributes->get('meta_page_recorded')) {
            request()->attributes->set('meta_page_recorded', true);
            $this->safely(fn () => $this->customer->fromRequest(request()));
            // PageView is browser-only; business events use both transports.
            $this->addBrowserEvent(['event_name' => 'PageView', 'event_id' => (string) Str::uuid(), 'custom_data' => []]);
        }

        $events = array_merge(session()->pull('meta.flash', []), request()->attributes->get('meta_browser_events', []));

        return array_merge(array_values(array_filter($events, fn ($event) => $event['event_name'] === 'PageView')),
            array_values(array_filter($events, fn ($event) => $event['event_name'] !== 'PageView')));
    }

    private function addBrowserEvent(array $event): void
    {
        $events = request()->attributes->get('meta_browser_events', []);
        $events[] = $event;
        request()->attributes->set('meta_browser_events', $events);
    }

    private function persist(string $name, array $data, array $userData, ?Order $order = null, ?string $source = null, ?int $time = null): MetaEvent
    {
        $id = (string) Str::uuid();
        $attributes = [
            'event_id' => $id,
            'pixel_id' => (string) config('meta.pixel_id'),
            'event_name' => $name,
            'order_id' => $order?->id,
            'payload' => [
                'event_name' => $name, 'event_id' => $id, 'event_time' => $time ?? now()->timestamp,
                'action_source' => 'website',
                // Query strings and order tokens can contain private data.
                'event_source_url' => $source ?? $this->sourceUrl(),
                'user_data' => $userData, 'custom_data' => $data,
            ],
            'capi_enabled' => (bool) config('meta.capi_enabled') && filled(config('meta.access_token')),
            'available_at' => now(),
        ];
        $event = $order
            ? MetaEvent::firstOrCreate(['order_id' => $order->id, 'event_name' => $name], $attributes)
            : MetaEvent::create($attributes);
        if ($event->wasRecentlyCreated && $event->capi_enabled) {
            try {
                // Database outbox remains recoverable if queue dispatch fails. A sync
                // default must never put a Meta HTTP request in the checkout response.
                $connection = config('queue.default');
                if (in_array(config("queue.connections.{$connection}.driver"), ['sync', 'null'], true)) {
                    $connection = 'database';
                }
                SendMetaEvent::dispatch($event->id)->onConnection($connection)->afterCommit();
            } catch (Throwable) {
                Log::warning('Meta event queued for scheduled recovery.', ['event_id' => $event->event_id]);
            }
        }

        return $event;
    }

    private function sourceUrl(): string
    {
        if (request()->routeIs('order.success', 'payments.*')) {
            return route('checkout.create');
        }

        if (! request()->isMethod('GET')) {
            $referrer = (string) request()->headers->get('referer', '');
            $parts = parse_url($referrer);
            $origin = is_array($parts) ? ($parts['scheme'] ?? '').'://'.($parts['host'] ?? '')
                .(isset($parts['port']) ? ':'.$parts['port'] : '') : '';
            $path = $parts['path'] ?? '/';
            if ($origin === request()->getSchemeAndHttpHost() && ! str_starts_with($path, '/order/') && ! str_starts_with($path, '/payments/')) {
                return $origin.$path;
            }
        }

        return request()->url();
    }

    private function safely(callable $callback): mixed
    {
        if (! $this->enabled()) {
            return null;
        }
        try {
            return $callback();
        } catch (Throwable) {
            // Never log exception messages: HTTP/DB errors may contain secrets or PII.
            Log::warning('Meta tracking could not record an event. Store operation continued.');

            return null;
        }
    }
}
