<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentException;
use App\Http\Requests\CheckoutRequest;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Services\AdminOrderNotificationDispatcher;
use App\Services\Storefront\MarketCart;
use App\Services\Storefront\MarketPreview;
use App\Services\Storefront\MarketCheckout;
use App\Services\CartService;
use App\Services\MetaEventData;
use App\Services\MetaTracking;
use App\Services\OrderService;
use App\Services\PaymentManager;
use App\Services\Payments\MyFatoorahService;
use App\Services\Payments\PaymentMethodFee;
use App\Services\Payments\TabbyService;
use App\Services\Payments\TamaraService;
use App\Services\ShippingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CartService $cart,
        private readonly AdminOrderNotificationDispatcher $notifications,
    ) {}

    public function create(ShippingService $shipping): View|RedirectResponse
    {
        if (MarketPreview::publicCatalogEnabled()) {
            return view('store.ordering-unavailable', MarketPreview::viewData(request()));
        }
        if (MarketCart::enabled() && app(MarketCart::class)->raw(request()) === []) {
            return redirect(\App\Support\MarketLinks::route('cart.index'))->withErrors(['cart' => __('store.empty_cart')]);
        }
        if (MarketCheckout::enabled()) {
            return view('store.market-delivery-checkout', app(MarketCheckout::class)->data(request()));
        }
        if (MarketCart::enabled()) {
            $cart = app(MarketCart::class);
            $snapshot = $cart->state(request(), true);
            if (request()->attributes->has('market_city_estimate') || ! MarketPreview::current(request())['can_buy']
                || ! $cart->legacyCodMatches(request(), $snapshot)) {
                return view('store.market-checkout-summary', MarketPreview::viewData(request()));
            }
        } else {
            $snapshot = $this->cart->snapshot(old('city'));
        }
        if ($snapshot['items']->isEmpty()) {
            return redirect()->route('cart.index')->withErrors(['cart' => __('store.empty_cart')]);
        }

        $preview = request()->attributes->has('market_preview_context');
        $paymentMethods = PaymentMethod::activeCheckoutMethods();
        if ($preview) {
            $paymentMethods = $paymentMethods->where('code', 'cod')->values();
        }
        $currencyCode = Setting::currencyCode();
        $orderTotal = $snapshot['subtotal'] + $snapshot['shipping']['fee'];
        $paymentFeePercentages = [];
        $paymentFees = [];
        foreach (['tabby', 'tamara'] as $provider) {
            $paymentFeePercentages[$provider] = PaymentMethodFee::percentage($paymentMethods->firstWhere('code', $provider));
            $paymentFees[$provider] = PaymentMethodFee::amount($snapshot['subtotal'], $paymentFeePercentages[$provider]);
        }
        $myFatoorahAvailability = app(MyFatoorahService::class)->availabilityFor(
            $currencyCode,
            $paymentMethods->firstWhere('code', 'myfatoorah'),
        );
        $paymentAvailability = [
            'cod' => ['available' => true, 'reason' => null],
            'myfatoorah' => $myFatoorahAvailability,
            'tabby' => app(TabbyService::class)->availabilityFor($currencyCode, $paymentMethods->firstWhere('code', 'tabby'), $orderTotal + $paymentFees['tabby']),
            'tamara' => app(TamaraService::class)->availabilityFor($currencyCode, $paymentMethods->firstWhere('code', 'tamara'), $orderTotal + $paymentFees['tamara']),
        ];
        $paymentMethods = $paymentMethods->filter(fn ($method) => ! in_array($method->code, ['tabby', 'tamara'], true)
            || ($paymentAvailability[$method->code]['available'] ?? false)
            || ($paymentAvailability[$method->code]['reason'] ?? null) === 'below_minimum');
        $defaultPaymentMethod = $paymentMethods->contains('code', 'cod')
            ? 'cod'
            : $paymentMethods->first(fn ($method) => $paymentAvailability[$method->code]['available'] ?? false)?->code;
        $selectedPaymentMethod = old('payment_method', $defaultPaymentMethod);

        if (! $preview) {
            app(MetaTracking::class)->record('InitiateCheckout', fn () => app(MetaEventData::class)->cart($snapshot));
        }

        return view('store.checkout', [
            'items' => $snapshot['items'],
            'subtotal' => $snapshot['subtotal'],
            'paymentFeePercentages' => $paymentFeePercentages,
            'paymentFees' => $paymentFees,
            'shipping' => $snapshot['shipping'],
            'paymentMethods' => $paymentMethods,
            'paymentAvailability' => $paymentAvailability,
            'defaultPaymentMethod' => $defaultPaymentMethod,
            'selectedPaymentMethod' => $selectedPaymentMethod,
            'checkoutCustomerName' => $this->checkoutCustomerName(),
            'idempotencyKey' => session()->get('checkout.idempotency_key', function () {
                $key = (string) Str::uuid();
                session(['checkout.idempotency_key' => $key]);

                return $key;
            }),
        ]);
    }

    public function store(CheckoutRequest $request, OrderService $orders, PaymentManager $payments): RedirectResponse
    {
        if (MarketCart::enabled()) {
            $cart = app(MarketCart::class);
            $reviewed = $cart->state($request);
            abort_unless($cart->legacyCodMatches($request, $reviewed), 409, __('store-market.cart_changed'));
        }
        $preview = $request->attributes->has('market_preview_context');
        // A staging comparison must not charge a card or send a live provider request.
        abort_if($preview && $request->validated('payment_method') !== 'cod', 409, __('store.payment_unavailable'));
        $customer = $request->safe()->only(['phone', 'email', 'city', 'address', 'postal_code', 'note', 'payment_method', 'customer_name']);
        $customer['customer_name'] = in_array($customer['payment_method'], ['tabby', 'tamara'], true)
            ? trim($customer['customer_name']) : $this->checkoutCustomerName();
        $key = $request->validated('idempotency_key');
        $order = MarketCart::enabled()
            ? $cart->createMatchingTestOrder($request, $reviewed, $orders, $customer, $key)
            : $orders->create($customer, $key);
        if (MarketCart::enabled()) {
            $request->session()->increment('storefront.cart_version');
            $request->session()->forget(['storefront.cart_city','storefront.cart_seen','storefront.delivery_has_draft','storefront.delivery_review']);
            // The form request and the outer middleware hold different attribute bags.
            $request->attributes->remove('market_cart_quote');
            request()->attributes->remove('market_cart_quote');
        }
        if ($preview) {
            abort_unless($order->payment_method === 'cod', 409, __('store.payment_unavailable'));
            session()->forget(['checkout.idempotency_key', 'checkout.customer_name']);

            return redirect()->route('home')->with('success', __('store-market.test_order_saved'));
        }
        if ($order->payment_method === 'tabby') {
            if ($order->payment_status === 'paid') {
                $this->cart->raw();

                return redirect()->route('order.success', $order->public_token);
            }
            if ($order->payment_status === 'failed' || $order->status === 'cancelled') {
                return redirect()->route('checkout.create')->with('tabby_checkout_message', __('store.tabby_rejected_general'));
            }
            $this->cart->rememberTabbyOrder($order);
        }

        app(MetaTracking::class)->checkout($order);

        if ($order->wasRecentlyCreated && $order->payment_method === 'cod') {
            $this->notifications->dispatch($order);
        }

        try {
            $payment = $payments->gateway($order->payment_method)->initiate($order);
        } catch (PaymentException $exception) {
            Log::warning('Checkout payment initiation failed.', [
                'order_id' => $order->id,
                'payment_method' => $order->payment_method,
                'code' => $exception->errorCode,
            ]);
            session()->forget(['checkout.idempotency_key', 'checkout.customer_name']);
            if ($order->payment_method === 'tabby') {
                $orders->releaseFailedTabbyOrder($order);

                return redirect()->route('checkout.create')->with('tabby_checkout_message',
                    $exception->errorCode === 'tabby_session_rejected' ? $exception->getMessage() : __('store.payment_unavailable'));
            }

            if (in_array($order->payment_method, ['myfatoorah', 'tabby', 'tamara'], true)) {
                $route = $order->payment_method === 'myfatoorah' ? 'payments.myfatoorah.failed' : 'payments.bnpl.failed';
                $parameters = $order->payment_method === 'myfatoorah'
                    ? $order->public_token : [$order->payment_method, $order->public_token];

                return redirect()->route($route, $parameters)
                    ->withErrors(['payment' => $exception->getMessage()]);
            }

            throw $exception;
        }

        session()->forget(['checkout.idempotency_key', 'checkout.customer_name']);

        return redirect()->to($payment['redirect_url']);
    }

    public function success(string $token): View
    {
        $order = Order::where('public_token', $token)->with(['items.product.primaryImage', 'items.variant'])->firstOrFail();

        // A public legacy receipt must not expose a staging order or queue purchase tracking.
        if ($order->getRawOriginal('market_order_snapshot') !== null) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                response('Not Found', 404, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'])
            );
        }
        app(MetaTracking::class)->claimOrderBrowserEvents($order);

        return view('store.order-success', compact('order'));
    }

    private function checkoutCustomerName(): string
    {
        $existing = session('checkout.customer_name');
        if (is_string($existing) && preg_match('/^client_[0-9]{9}$/', $existing)) {
            return $existing;
        }

        $name = 'client_'.random_int(100_000_000, 999_999_999);
        session(['checkout.customer_name' => $name]);

        return $name;
    }
}
