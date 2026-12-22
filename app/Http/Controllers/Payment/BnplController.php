<?php

namespace App\Http\Controllers\Payment;

use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\MetaTracking;
use App\Services\OrderWhatsAppService;
use App\Services\PaymentManager;
use App\Services\Payments\PaymentStatusService;
use App\Services\Payments\TabbyService;
use App\Services\Payments\TabbyPaymentProcessor;
use App\Services\Payments\TamaraService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\View\View;

class BnplController extends Controller
{
    public function returned(string $provider, string $token, PaymentStatusService $payments): RedirectResponse
    {
        $order = $this->order($provider, $token);
        try {
            $order = $provider === 'tabby' ? app(TabbyPaymentProcessor::class)->process($order)
                : $payments->applyBnplStatus($order, $provider, $this->verifiedStatus($order));
        } catch (PaymentException $exception) {
            Log::warning('BNPL return verification failed.', ['order_id' => $order->id, 'code' => $exception->errorCode]);

            if ($provider === 'tabby') {
                return redirect()->route('checkout.create')->with('tabby_checkout_message', __('store.payment_unavailable'));
            }

            return redirect()->route('payments.bnpl.failed', [$provider, $token])->withErrors(['payment' => $exception->getMessage()]);
        }

        if ($provider === 'tabby' && $order->payment_status !== 'paid') {
            return redirect()->route('checkout.create')->with('tabby_checkout_message', __('store.tabby_rejected_general'));
        }
        if ($provider === 'tabby' && $order->payment_status === 'paid') {
            app(\App\Services\CartService::class)->raw();
        }

        return $order->payment_status === 'paid'
            ? redirect()->route('order.success', $token)
            : redirect()->route('payments.bnpl.failed', [$provider, $token]);
    }

    public function tabbyCancelled(string $token): RedirectResponse
    {
        return $this->tabbyRedirect($token, 'tabby_cancelled', 'cancel');
    }

    public function tabbyFailure(string $token): RedirectResponse
    {
        return $this->tabbyRedirect($token, 'tabby_rejected_general', 'failure');
    }

    private function tabbyRedirect(string $token, string $message, string $type): RedirectResponse
    {
        $order = $this->order('tabby', $token);
        Log::info('Tabby '.$type.' redirect.', ['order_id' => $order->id, 'payment_provider_reference' => $order->payment_provider_reference,
            'environment' => $order->payment_environment, 'provider_status' => $order->payment_metadata['provider_status'] ?? null]);
        try {
            $order = app(TabbyPaymentProcessor::class)->process($order);
        } catch (PaymentException $exception) {
            Log::warning('Tabby redirect verification failed.', ['order_id' => $order->id,
                'payment_provider_reference' => $order->payment_provider_reference,
                'environment' => $order->payment_environment, 'code' => $exception->errorCode]);
        }
        if ($order->payment_status !== 'paid' && in_array($order->payment_metadata['provider_status'] ?? null, ['created', 'rejected', 'expired'], true)) {
            app(\App\Services\OrderService::class)->releaseFailedTabbyOrder($order);
        }

        if ($order->payment_status === 'paid') {
            app(\App\Services\CartService::class)->raw();

            return redirect()->route('order.success', $token);
        }

        return redirect()->route('checkout.create')->with('tabby_checkout_message', __('store.'.$message));
    }

    public function webhook(Request $request, string $provider, PaymentStatusService $payments): JsonResponse
    {
        $payload = $request->json()->all();
        $reference = $provider === 'tabby' ? ($payload['id'] ?? null) : ($payload['order_id'] ?? null);
        if (! is_string($reference) || $reference === '') {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }
        $order = \App\Services\Payments\LegacyPaymentBoundary::orders()->where('payment_method', $provider)->where('payment_provider_reference', $reference)->first();
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }
        if ($provider === 'tabby') {
            $authentic = app(TabbyService::class)->verifyWebhook('X-Auth-Key', $request->header('X-Auth-Key'), $order->payment_environment);
        } else {
            $header = $request->bearerToken();
            $query = $request->query('tamaraToken');
            $authentic = is_string($query) && is_string($header) && hash_equals($query, $header)
                && app(TamaraService::class)->verifyWebhook($header, $order->payment_environment);
        }
        if (! $authentic) {
            Log::warning('Rejected BNPL webhook.', ['provider' => $provider, 'order_id' => $order->id]);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }
        if ($provider === 'tabby' && ! in_array(strtolower((string) ($payload['status'] ?? '')), ['authorized', 'closed', 'rejected', 'expired'], true)) {
            return response()->json(['message' => 'Event ignored.']);
        }
        if ($provider === 'tamara' && ! in_array($payload['event_type'] ?? null, [
            'order_approved', 'order_authorised', 'order_captured', 'order_canceled',
            'order_refunded', 'order_expired', 'order_declined',
        ], true)) {
            return response()->json(['message' => 'Event ignored.']);
        }

        try {
            if ($provider === 'tabby') {
                Log::info('Tabby webhook received.', ['order_id' => $order->id, 'payment_provider_reference' => $reference,
                    'environment' => $order->payment_environment, 'provider_status' => $payload['status'] ?? null]);
                app(TabbyPaymentProcessor::class)->process($order);
            } else {
                $status = $this->verifiedStatus($order);
                $payments->applyBnplStatus($order, $provider, $status);
            }
        } catch (PaymentException $exception) {
            Log::warning('BNPL webhook verification failed.', ['order_id' => $order->id, 'code' => $exception->errorCode]);

            return response()->json(['message' => 'Verification failed.'], 422);
        }

        return response()->json(['message' => 'Processed.']);
    }

    public function failed(string $provider, string $token, OrderWhatsAppService $whatsApp): View|RedirectResponse
    {
        $order = $this->order($provider, $token);
        if ($order->payment_status === 'paid') {
            return redirect()->route('order.success', $token);
        }
        if ($provider === 'tabby') {
            return redirect()->route('checkout.create')->with('tabby_checkout_message', __('store.tabby_rejected_general'));
        }
        $paymentError = null;
        $whatsappUrl = $whatsApp->paymentFallbackUrl($order);
        app(MetaTracking::class)->claimOrderBrowserEvents($order);

        return view('store.payment-failed', compact('order', 'paymentError', 'whatsappUrl'));
    }

    public function retry(string $provider, string $token, PaymentManager $payments, PaymentStatusService $statuses): RedirectResponse
    {
        $order = $this->order($provider, $token);
        if ($order->payment_status === 'paid') {
            return redirect()->route('order.success', $token);
        }
        if ($provider === 'tabby') {
            return redirect()->route('checkout.create');
        }
        try {
            if ($order->payment_provider_reference) {
                $order = $statuses->applyBnplStatus($order, $provider, $this->verifiedStatus($order));
            }
            if ($order->payment_status === 'paid') {
                return redirect()->route('order.success', $token);
            }
            if ($order->payment_status !== 'pending' || $order->status === 'cancelled') {
                throw new PaymentException(__('store.payment_not_completed'), 'bnpl_attempt_closed');
            }
            $payment = $payments->gateway($provider)->initiate($order);

            return redirect()->away($payment['redirect_url']);
        } catch (PaymentException $exception) {
            return back()->withErrors(['payment' => $exception->getMessage()]);
        }
    }

    private function verifiedStatus(Order $order): array
    {
        if ($order->payment_method === 'tabby') {
            return app(TabbyService::class)->getPayment($order);
        }
        try {
            return Cache::lock("tamara-authorise:{$order->id}", 120)->block(5, function () use ($order) {
                $tamara = app(TamaraService::class);
                $status = $tamara->getOrder($order);
                if (($status['status'] ?? null) === 'approved') {
                    $order->refresh();
                    if (! ($order->payment_metadata['authorise_requested'] ?? false)) {
                        $metadata = $order->payment_metadata ?? [];
                        $metadata['authorise_requested'] = true;
                        $order->update(['payment_metadata' => $metadata]);
                        $tamara->operation($order, 'authorise');
                        $status = $tamara->getOrder($order);
                    }
                }

                return $status;
            });
        } catch (LockTimeoutException $exception) {
            throw new PaymentException(__('store.payment_unavailable'), 'tamara_authorise_locked', previous: $exception);
        }
    }

    private function order(string $provider, string $token): Order
    {
        return \App\Services\Payments\LegacyPaymentBoundary::orders()->where('public_token', $token)->where('payment_method', $provider)->firstOrFail();
    }
}
