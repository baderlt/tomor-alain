<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\MarketPaymentAttempt;
use App\Models\Order;
use App\Services\Payments\MarketMyFatoorahProvider;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Staging only. No gateway, notification, fulfillment, or stock side effect in the ledger transaction. */
final class MarketPaymentLifecycle
{
    public function __construct(private readonly MarketPaymentProfiles $profiles, private readonly MarketMyFatoorahProvider $provider) {}

    public function reconcile(MarketPaymentAttempt $attempt): array
    {
        return $this->process($attempt, null, null);
    }

    public function webhook(MarketPaymentAttempt $attempt, array $payload, string $signature): array
    {
        return $this->process($attempt, $payload, $signature);
    }

    private function process(MarketPaymentAttempt $argument, ?array $event, ?string $signature): array
    {
        $this->require(MarketPayments::enabled() && $argument->exists);
        $attempt = MarketPaymentAttempt::find($argument->getKey());
        $this->require($attempt !== null);
        $order = Order::find($attempt->order_id);
        $this->require($order !== null);
        $this->identity($order, $attempt);
        $profile = $this->profiles->forOrder($order);
        $this->require(is_array($profile) && ($profile['account_fingerprint'] ?? null) === $attempt->account_id
            && ($profile['country'] ?? null) === $attempt->country_code && ($profile['region'] ?? null) === $attempt->region
            && ($profile['environment'] ?? null) === 'test' && ($profile['currency'] ?? null) === $attempt->currency);
        if ($event !== null) {
            $this->authenticateSignal($event, $signature, $profile, $order, $attempt);
        }
        // Both IDs and the merchant account come only from the stored attempt. The signed message is a wake-up, not payment proof.
        $observation = $this->provider->verify($profile, $this->profiles->economic($order, $attempt), $attempt->provider_reference, $attempt->provider_payment_id);
        $this->matchObservation($observation, $order, $attempt);
        return DB::transaction(function () use ($attempt, $observation) {
            // Issuance and reconciliation both acquire this order lock before touching attempts.
            $order = Order::whereKey($attempt->order_id)->lockForUpdate()->first();
            $row = MarketPaymentAttempt::whereKey($attempt->getKey())->lockForUpdate()->first();
            $this->require($order !== null && $row !== null);
            $this->identity($order, $row);
            $this->matchObservation($observation, $order, $row);
            $status = $observation['observation'];
            // Read sibling evidence under a locking read as well, including on REPEATABLE READ.
            if ($row->status === 'paid' || $row->status === 'needs_review' || $row->reconciliation_required) {
                return $this->result($row, false);
            }
            if ($status === 'paid') {
                $otherMoney = MarketPaymentAttempt::where('order_id', $order->getKey())
                    ->where('id', '<>', $row->getKey())->where(function ($q) {
                        $q->where('status', 'paid')->orWhereNotNull('paid_at')->orWhere('reconciliation_required', true);
                    })->orderBy('id')->lockForUpdate()->first(['id']) !== null;
                if ($row->active_slot !== 1 || $otherMoney || $order->payment_status !== 'pending'
                    || $order->status !== 'pending' || $order->paid_at !== null) {
                    // Upstream funds on a superseded/cancelled/ambiguous order are evidence, NOT another sale or refund.
                    $row->forceFill(['status' => 'needs_review', 'reconciliation_required' => true, 'paid_at' => now()])->save();
                    if (MarketNotifications::enabled()) {MarketNotifications::record($order,'payment_needs_review');}
                    return $this->result($row, true);
                }
                $at = now();
                $row->forceFill(['status' => 'paid', 'paid_at' => $at])->save();
                $order->forceFill(['payment_status' => 'paid', 'status' => 'confirmed',
                    'paid_at' => $at, 'confirmed_at' => $order->confirmed_at ?? $at])->save();
                if (MarketNotifications::enabled()) {MarketNotifications::record($order,'order_confirmed');}
                return $this->result($row, true);
            }
            // An unsuccessful individual transaction does not mean the invoice/order can never be paid.
            // Out-of-order pending messages must not reopen filled, failed or superseded attempts.
            if ($row->status === 'pending' && in_array($status, ['failed', 'canceled'], true)) {
                $row->forceFill(['status' => $status === 'canceled' ? 'cancelled' : 'failed'])->save();
                if (MarketNotifications::enabled()) {MarketNotifications::record($order,$status==='canceled'?'payment_cancelled':'payment_failed');}
                return $this->result($row, true);
            }
            return $this->result($row, false);
        }, 3);
    }

    private function identity(Order $o, MarketPaymentAttempt $a): void
    {
        $s = $o->market_order_snapshot;
        $gateway = is_array($s) ? ($s['gateway'] ?? null) : null;
        $this->require(is_array($s) && ($s['phase'] ?? null) === 9 && ($s['scope'] ?? null) === 'staging_payment'
            && in_array($a->status, ['pending','failed','cancelled','paid','needs_review'], true)
            && $a->order_id === (int) $o->getKey() && $a->provider === 'myfatoorah' && $o->payment_method === 'myfatoorah'
            && $a->mode === 'test' && $a->country_code === $o->delivery_country_code && $a->currency === $o->currency
            && $a->region === (Country::PAYMENT_REGIONS[$a->country_code] ?? null)
            && $a->currency === (['AE' => 'AED', 'QA' => 'QAR', 'OM' => 'OMR'][$a->country_code] ?? null)
            && $a->amount === $o->total && is_array($gateway)
            && ($gateway['method'] ?? null) === 'myfatoorah' && ($gateway['environment'] ?? null) === 'test'
            && ($gateway['region'] ?? null) === $a->region && ($gateway['account_fingerprint'] ?? null) === $a->account_id
            && is_string($a->provider_reference) && $a->provider_reference !== ''
            && is_string($a->provider_payment_id) && $a->provider_payment_id !== '');
    }

    private function matchObservation(array $v, Order $o, MarketPaymentAttempt $a): void
    {
        $observation = $v['observation'] ?? null;
        $this->require(($v['invoice_id'] ?? null) === $a->provider_reference && ($v['payment_id'] ?? null) === $a->provider_payment_id
            && ($v['merchant_reference'] ?? null) === $o->number && ($v['amount'] ?? null) === $a->amount
            && ($v['currency'] ?? null) === $a->currency && ($v['country'] ?? null) === $a->country_code
            && ($v['environment'] ?? null) === $a->mode && ($v['region'] ?? null) === $a->region
            && ($v['account_fingerprint'] ?? null) === $a->account_id && in_array($observation, ['paid', 'pending', 'failed', 'canceled'], true)
            && ($v['status'] ?? null) === ($observation === 'paid' ? 'paid' : 'pending'));
    }

    private function authenticateSignal(#[\SensitiveParameter] array $event, #[\SensitiveParameter] ?string $signature, #[\SensitiveParameter] array $profile, Order $o, MarketPaymentAttempt $a): void
    {
        // MyFatoorah Webhook V2 PAYMENT_STATUS_CHANGED signed fields in documented order.
        // https://docs.myfatoorah.com/docs/webhook-v2-payment-status-data-model
        $e = $event['Event'] ?? null;
        $data = $event['Data'] ?? null;
        $i = is_array($data) ? ($data['Invoice'] ?? null) : null;
        $t = is_array($data) ? ($data['Transaction'] ?? null) : null;
        $this->require(is_array($e) && ($e['Code'] ?? null) === 1 && ($e['Name'] ?? null) === 'PAYMENT_STATUS_CHANGED'
            && ($e['CountryIsoCode'] ?? null) === $a->region && is_array($i) && is_array($t)
            && (is_string($i['Id'] ?? null) || is_int($i['Id'] ?? null)) && (string)$i['Id'] === $a->provider_reference
            && ($i['ExternalIdentifier'] ?? null) === $o->number && ($t['PaymentId'] ?? null) === $a->provider_payment_id
            && in_array($i['Status'] ?? null, ['PAID','PENDING'], true)
            && in_array($t['Status'] ?? null, ['SUCCESS','FAILED','CANCELED','INPROGRESS','AUTHORIZE'], true)
            && is_string($profile['webhook_secret'] ?? null) && $profile['webhook_secret'] !== ''
            && is_string($signature) && strlen($signature) === 44);
        $signed = 'Invoice.Id='.$i['Id'].',Invoice.Status='.$i['Status'].',Transaction.Status='.$t['Status']
            .',Transaction.PaymentId='.$t['PaymentId'].',Invoice.ExternalIdentifier='.$i['ExternalIdentifier'];
        $expected = base64_encode(hash_hmac('sha256', $signed, $profile['webhook_secret'], true));
        $this->require(hash_equals($expected, $signature));
    }

    private function require(bool $valid): void
    {
        if (! $valid) {
            throw new DomainException('The staged payment could not be verified.');
        }
    }

    private function result(MarketPaymentAttempt $row, bool $applied): array
    {
        return ['status' => $row->status, 'applied' => $applied, 'reconciliation_required' => (bool)$row->reconciliation_required];
    }
}
