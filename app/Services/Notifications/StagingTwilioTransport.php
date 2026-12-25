<?php

namespace App\Services\Notifications;

use App\Models\Country;
use App\Models\MarketNotificationOutbox;
use App\Models\NotificationChannel;
use App\Models\Order;
use App\Services\Storefront\MarketNotifications;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Outbound only. No public webhook: delivery status is polled from the authenticated Messages API. */
final class StagingTwilioTransport
{
    public const MODE = 'twilio_staging_v1';

    public const RECIPIENT_KEY = 'twilio_approved_to';

    public static function selected(): bool
    {
        return app()->environment(['staging','testing']) && MarketNotifications::enabled()
            && config('market_twilio.enabled') === true;
    }

    public static function approvedRecipient(string $code, array $settings): ?string
    {
        $number = array_key_exists(self::RECIPIENT_KEY, $settings)
            ? $settings[self::RECIPIENT_KEY]
            : config('market_twilio.recipients.'.$code);

        return MarketWhatsAppPayload::validRecipient($code, $number) ? $number : null;
    }

    private function profile(): array
    {
        if (!self::selected()) {throw new DomainException('Regional transport disabled.');}
        $channel = NotificationChannel::configuration(NotificationChannel::TWILIO_WHATSAPP);
        $s = $channel?->settings ?? [];
        $account = $s['account_sid'] ?? null;
        $token = $s['auth_token'] ?? null;
        $sender = $s['from'] ?? null;
        if (!$channel?->is_active || !is_string($account) || !preg_match('/^AC[0-9a-fA-F]{32}$/D',$account)
            || !is_string($token) || !preg_match('/^[0-9a-fA-F]{32}$/D',$token)
            || !is_string($sender) || !preg_match('/^(?:whatsapp:)?(\+[1-9][0-9]{7,14})$/D',$sender,$m)) {
            throw new DomainException('Regional sender unavailable.');
        }
        return [$account,$token,$m[1]];
    }

    public function prepare(#[\SensitiveParameter] Country $country, #[\SensitiveParameter] array $payload, string $fingerprint, #[\SensitiveParameter] Order $order): array
    {
        $schema = config('market_twilio.schema');
        if (!in_array($schema, [TwilioContentWire::SCHEMA, TwilioContentWire::STORE_TEMPLATES], true)) {
            throw new DomainException('Regional template not approved.');
        }
        [$account,$token,$sender]=$this->profile();
        $failure = $schema === TwilioContentWire::STORE_TEMPLATES
            && in_array($payload['payment_status'], ['attempt_failed', 'attempt_cancelled'], true);
        $wire=new TwilioContentWire($account,$token,$sender,['content_sid'=>config($failure ? 'market_twilio.failure_template' : 'market_twilio.template'),
            'schema'=>$schema,'slots'=>TwilioContentWire::slots($schema, $failure),'reviewed'=>true], $failure);
        return [$wire,$wire->request($country,$payload,$fingerprint,$order,transport: self::MODE),$account];
    }

    private static function outsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {throw new DomainException('Committed claim required.');}
        if (app()->environment('testing')) {Http::preventStrayRequests();}
    }

    /** No automatic HTTP retries; acceptance is not handset delivery. Unknown responses are never resubmitted. */
    public function submit(#[\SensitiveParameter] array $prepared): ?string
    {
        self::outsideTransaction();
        if (!self::selected()) {throw new DomainException('Regional transport disabled.');}
        [$wire,$req] = $prepared;
        $r=Http::asForm()->withOptions($req['options'])->withHeaders($req['headers'])->post($req['url'],$req['form']);
        if ($r->status() === 429) {return null;} // Explicit rejection; retry policy bounds repeated requests.
        return $wire->readAccepted($r->status(),$r->json() ?? [],$req)['message_sid'];
    }

    /** Poll by saved account/SID; verify sender/destination binding; never submit or accept arbitrary callback data. */
    public function reconcile(int $id): string
    {
        self::outsideTransaction();
        if (!self::selected()) {return 'disabled';}
        $row=MarketNotificationOutbox::find($id);
        if (!$row || $row->transport!==self::MODE) {return 'missing';}
        if ($row->status!=='accepted') {return $row->status;}
        try {
            [$account,$token,$sender]=$this->profile();
            if ($account!==$row->provider_account || !TwilioContentWire::validMessageSid($row->provider_sid)) {return 'unverified';}
            $r=Http::withBasicAuth($account,$token)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)
                ->get('https://api.twilio.com/2010-04-01/Accounts/'.$account.'/Messages/'.$row->provider_sid.'.json');
            $d=$r->json();
            if ($r->status()!==200 || !is_array($d) || ($d['account_sid']??null)!==$account || ($d['sid']??null)!==$row->provider_sid
                || ($d['from']??null)!=='whatsapp:'.$sender || !is_string($d['to']??null) || !str_starts_with($d['to'],'whatsapp:')) {return 'unverified';}
            $recipient=substr($d['to'],9);
            if (!hash_equals($row->recipient_fingerprint,MarketWhatsAppPayload::recipientFingerprint($row->country_code,$recipient))) {return 'unverified';}
            $status=match ($d['status']??null) {
                'delivered','read'=>'delivered','failed','undelivered','canceled'=>'not_delivered',
                'accepted','queued','sending','sent'=>'accepted',default=>null,
            };
            if ($status===null) {return 'unverified';}
            if ($status!=='accepted') {
                MarketNotificationOutbox::whereKey($id)->where('status','accepted')->where('provider_sid',$row->provider_sid)->update(['status'=>$status]);
            }
            return $row->fresh()->status;
        } catch (\Throwable) {return 'unverified';}
    }
}
