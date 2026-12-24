<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\MarketNotificationOutbox;
use App\Models\Order;
use App\Services\Notifications\MarketWhatsAppOfflineSink;
use App\Services\Notifications\MarketWhatsAppPayload;
use App\Services\Notifications\StagingTwilioTransport;
use Illuminate\Support\Str;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Offline by default; approved staging submits only after its claim has committed. */
final class MarketNoticeDelivery
{
    private const EVENTS = [
        'order_confirmed', 'myfatoorah_pending_review', 'payment_failed',
        'payment_cancelled', 'payment_needs_review',
    ];
    private const TERMINAL = ['simulated', 'blocked', 'uncertain', 'suppressed', 'accepted', 'delivered', 'not_delivered'];
    private const DELAYS = [1 => 30, 2 => 120, 3 => 600];

    public function __construct(private readonly MarketWhatsAppOfflineSink $sink, private readonly StagingTwilioTransport $twilio = new StagingTwilioTransport) {}

    public function process(int $outboxId): string
    {
        if (!MarketNotifications::enabled() || !app()->environment(['local','testing','staging'])) {
            return 'disabled';
        }

        try {
            $orderId = MarketNotificationOutbox::whereKey($outboxId)->value('order_id');
            if ($orderId === null) {
                return 'missing';
            }

            $result = DB::transaction(function () use ($orderId, $outboxId): string|array {
                // Same lock order as the event writer and payment flow. Never send a contact in a queue job.
                $order = Order::whereKey($orderId)->lockForUpdate()->first();
                $row = MarketNotificationOutbox::whereKey($outboxId)->where('order_id', $orderId)->lockForUpdate()->first();
                if (!$order || !$row) {
                    return 'missing';
                }
                if (in_array($row->status, self::TERMINAL, true)) {
                    return $row->status;
                }
                if ($row->transport !== null && ($row->transport !== StagingTwilioTransport::MODE || !StagingTwilioTransport::selected())) {
                    return 'disabled';
                }
                if ($row->status === 'processing') {
                    // An abandoned claim cannot establish whether a provider accepted the message.
                    if ($row->lease_token && $row->lease_expires_at?->isFuture()) {
                        return 'processing';
                    }
                    return $this->finish($row, 'uncertain', 'claim_uncertain');
                }
                if (!in_array($row->status, ['pending', 'retryable'], true) || $row->accepted_at !== null
                    || $row->lease_token !== null || $row->lease_expires_at !== null) {
                    return $this->finish($row, 'uncertain', 'invalid_state');
                }
                if ($row->available_at?->isFuture()) {
                    return $row->status;
                }
                if ((int)$row->attempts >= 4) {
                    return $this->finish($row, 'blocked', 'retry_exhausted');
                }
                if ($order->payment_method !== 'cod' && !MarketPayments::enabled()) {
                    return 'disabled';
                }
                if ($row->channel !== 'twilio_whatsapp' || !in_array($row->event_type, self::EVENTS, true)
                    || $row->event_key !== $row->event_type
                    || ($order->payment_method === 'cod' && $row->event_type !== 'order_confirmed')) {
                    return $this->finish($row, 'blocked', 'invalid_event');
                }
                try {
                    $code = MarketWhatsAppPayload::destination($order);
                    if (!is_string($code) || !isset(Country::PAYMENT_REGIONS[$code]) || $code !== $row->country_code
                        || $code !== $order->delivery_country_code || $row->currency !== $order->currency) {
                        return $this->finish($row, 'blocked', 'invalid_destination');
                    }
                    // No session, IP, billing number or default-country fallback. Check the actual
                    // market's saved recipient again while its row is locked against configuration edits.
                    $country = Country::whereKey($code)->sharedLock()->first(['code','currency','checkout_settings']);
                    $recipient = $country && $country->currency === $row->currency ? MarketWhatsAppPayload::recipient($country) : null;
                    if (!$recipient || !is_string($row->recipient_fingerprint)
                        || !preg_match('/\A[a-f0-9]{64}\z/', $row->recipient_fingerprint)) {
                        return $this->finish($row, 'blocked', 'recipient_unavailable');
                    }
                    if (!hash_equals($row->recipient_fingerprint, MarketWhatsAppPayload::recipientFingerprint($code, $recipient))) {
                        return $this->finish($row, 'blocked', 'recipient_changed');
                    }
                    if (in_array($row->event_type, ['order_confirmed','myfatoorah_pending_review'], true) && $order->status === 'cancelled') {
                        return $this->finish($row, 'suppressed', 'event_obsolete');
                    }
                    if (in_array($row->event_type, ['myfatoorah_pending_review','payment_failed','payment_cancelled'], true)
                        && ($order->paid_at !== null || in_array($order->payment_status, ['paid','refunded'], true))) {
                        return $this->finish($row, 'suppressed', 'event_obsolete');
                    }
                    $payload = MarketWhatsAppPayload::compose($order, $row->event_type);
                } catch (DomainException|DecryptException) {
                    return $this->finish($row, 'blocked', 'invalid_snapshot');
                }
                if ($row->transport === StagingTwilioTransport::MODE) {
                    // Never release a real request from an outer (uncommitted) SQL transaction.
                    if (DB::transactionLevel() !== 1) {return 'deferred';}
                    try {$prepared=$this->twilio->prepare($country,$payload,$row->recipient_fingerprint,$order);}
                    catch (Throwable) {return $this->finish($row,'blocked','transport_unavailable');}
                    $claim=(string) Str::uuid();
                    $row->attempts=(int)$row->attempts+1;
                    $row->lease_token=$claim;
                    $row->lease_expires_at=now()->addMinutes(2);
                    $row->provider_account=$prepared[2];
                    $row->status='processing';
                    $row->save();
                    return [$claim,$prepared];
                }
                // The row lock is the claim. The only sink is deterministic and in-process, so no
                // accepted external effect can survive a SQL rollback or deadlock retry.
                $row->attempts = (int)$row->attempts + 1;
                try {
                    $outcome = $this->sink->simulate($recipient, $payload);
                } catch (Throwable) {
                    return $this->finish($row, 'uncertain', 'outcome_unknown');
                }
                if ($outcome === 'simulated') {
                    $row->accepted_at = now();
                    return $this->finish($row, 'simulated');
                }
                if ($outcome === 'retryable') {
                    $delay = self::DELAYS[(int)$row->attempts] ?? null;
                    if ($delay === null) {
                        return $this->finish($row, 'blocked', 'retry_exhausted');
                    }
                    $row->available_at = now()->addSeconds($delay);
                    return $this->finish($row, 'retryable', 'pre_accept_failure');
                }
                return $this->finish($row, 'uncertain', 'outcome_unknown');
            }, 3);
            if (!is_array($result)) {return $result;}
            [$claim,$prepared]=$result;
            try {
                $sid=$this->twilio->submit($prepared);
                $outcome=$sid===null ? 'retryable' : 'accepted';
            } catch (Throwable) {$outcome='uncertain';$sid=null;}
            // No request in this final transaction, even if the DB retries it.
            return DB::transaction(function () use ($outboxId,$claim,$outcome,$sid) {
                $row=MarketNotificationOutbox::whereKey($outboxId)->lockForUpdate()->first();
                if (!$row || $row->status!=='processing' || $row->lease_token!==$claim) {return 'uncertain';}
                if ($outcome==='accepted') {
                    $row->provider_sid=$sid;
                    $row->accepted_at=now();
                    return $this->finish($row,'accepted');
                }
                if ($outcome==='retryable') {
                    $delay=self::DELAYS[(int)$row->attempts]??null;
                    if ($delay===null) {return $this->finish($row,'blocked','retry_exhausted');}
                    $row->available_at=now()->addSeconds($delay);
                    return $this->finish($row,'retryable','pre_accept_failure');
                }
                return $this->finish($row,'uncertain','outcome_unknown');
            },3);
        } catch (Throwable) {
            // Never allow SQL bindings, encrypted settings, phone, address or provider payload into worker logs.
            throw new DomainException('Staged notification temporarily unavailable.');
        }
    }

    private function finish(MarketNotificationOutbox $row, string $status, ?string $reason = null): string
    {
        $row->status = $status;
        $row->last_error_code = $reason;
        $row->lease_token = null;
        $row->lease_expires_at = null;
        if ($status !== 'retryable') {
            $row->available_at = null;
        }
        $row->save();
        return $status;
    }
}
