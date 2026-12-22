<?php

namespace App\Http\Controllers\Payment;

use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\MetaTracking;
use App\Services\OrderWhatsAppService;
use App\Services\PaymentManager;
use App\Services\Payments\MyFatoorahService;
use App\Services\Payments\PaymentStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class MyFatoorahController extends Controller
{
    public function callback(
        Request $request,
        string $token,
        MyFatoorahService $myFatoorah,
        PaymentStatusService $payments,
    ): RedirectResponse {
        $paymentId = $request->validate([
            'paymentId' => ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9_-]+$/'],
        ])['paymentId'];
        $order = $this->order($token);

        try {
            $status = $myFatoorah->getPaymentStatus($paymentId, order: $order);
            $order = $payments->applyMyFatoorahStatus($order, $status);
        } catch (PaymentException $exception) {
            $this->reportSafely($exception, $order);

            return redirect()->route('payments.myfatoorah.failed', $order->public_token)
                ->withErrors(['payment' => $exception->getMessage()]);
        }

        if ($order->payment_status === 'paid') {
            return redirect()->route('order.success', $order->public_token);
        }

        return redirect()->route('payments.myfatoorah.failed', $order->public_token)
            ->withErrors(['payment' => __('store.payment_not_completed')]);
    }

    public function webhook(
        Request $request,
        MyFatoorahService $myFatoorah,
        PaymentStatusService $payments,
    ): JsonResponse {
        $payload = $request->json()->all();
        if (! $myFatoorah->verifyWebhookSignature($payload, $request->header('myfatoorah-signature'))) {
            Log::warning('Rejected MyFatoorah webhook with invalid signature.', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        if ((int) data_get($payload, 'Event.Code') !== 1
            || data_get($payload, 'Event.Name') !== 'PAYMENT_STATUS_CHANGED') {
            return response()->json(['message' => 'Event ignored.']);
        }

        $invoiceId = (string) data_get($payload, 'Data.Invoice.Id', '');
        $paymentId = (string) data_get($payload, 'Data.Transaction.PaymentId', '');
        $order = \App\Services\Payments\LegacyPaymentBoundary::orders()
            ->where('payment_method', 'myfatoorah')
            ->where('payment_provider_reference', $invoiceId)
            ->first();

        if (! $order) {
            Log::notice('MyFatoorah webhook invoice was not found.', ['invoice_id' => $invoiceId]);

            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        try {
            $status = $myFatoorah->getPaymentStatus(
                $paymentId !== '' ? $paymentId : $invoiceId,
                $paymentId !== '' ? 'PaymentId' : 'InvoiceId',
                $order,
            );
            $payments->applyMyFatoorahStatus($order, $status);
        } catch (PaymentException $exception) {
            $this->reportSafely($exception, $order);

            return response()->json(['message' => 'Verification failed.'], 422);
        }

        return response()->json(['message' => 'Webhook processed.']);
    }

    public function failed(
        Request $request,
        string $token,
        MyFatoorahService $myFatoorah,
        PaymentStatusService $payments,
        OrderWhatsAppService $whatsApp,
    ): View|RedirectResponse {
        $order = $this->order($token);
        $paymentError = null;
        $paymentId = $request->query('paymentId');

        if (is_string($paymentId) && preg_match('/^[A-Za-z0-9_-]{1,190}$/', $paymentId) === 1) {
            try {
                $status = $myFatoorah->getPaymentStatus($paymentId, order: $order);
                $order = $payments->applyMyFatoorahStatus($order, $status);

                if ($order->payment_status === 'paid') {
                    return redirect()->route('order.success', $order->public_token);
                }

                $paymentError = strtoupper($status['error'] ?? '') === 'AUTHENTICATION_UNSUCCESSFUL'
                    ? __('store.payment_authentication_failed')
                    : __('store.payment_declined');
            } catch (PaymentException $exception) {
                $this->reportSafely($exception, $order);
                $paymentError = $exception->getMessage();
            }
        }

        $whatsappUrl = $whatsApp->paymentFallbackUrl($order);

        app(MetaTracking::class)->claimOrderBrowserEvents($order);

        return view('store.payment-failed', compact('order', 'paymentError', 'whatsappUrl'));
    }

    public function retry(string $token, PaymentManager $payments): RedirectResponse
    {
        $order = $this->order($token);
        if ($order->payment_status === 'paid') {
            return redirect()->route('order.success', $order->public_token);
        }

        try {
            $payment = $payments->gateway('myfatoorah')->initiate($order);

            return redirect()->away($payment['redirect_url']);
        } catch (PaymentException $exception) {
            $this->reportSafely($exception, $order);

            return back()->withErrors(['payment' => $exception->getMessage()]);
        }
    }

    private function order(string $token): Order
    {
        return \App\Services\Payments\LegacyPaymentBoundary::orders()
            ->where('public_token', $token)
            ->where('payment_method', 'myfatoorah')
            ->firstOrFail();
    }

    private function reportSafely(PaymentException $exception, Order $order): void
    {
        if ($exception->reportable) {
            Log::warning('MyFatoorah payment verification failed.', [
                'order_id' => $order->id,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
