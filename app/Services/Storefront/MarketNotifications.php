<?php

namespace App\Services\Storefront;

use App\Jobs\SimulateMarketAdminNotice;
use App\Models\Country;
use App\Models\MarketNotificationOutbox;
use App\Models\Order;
use App\Services\Notifications\MarketWhatsAppPayload;
use App\Services\Notifications\StagingTwilioTransport;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** New market notifications only. No gateway, recipient fallback, SMTP audience or legacy jobs here. */
final class MarketNotifications
{
    public const CHANNEL='twilio_whatsapp';
    public const EVENTS=['order_confirmed','myfatoorah_pending_review','payment_failed','payment_cancelled','payment_needs_review'];

    public static function enabled(): bool
    {
        return MarketOrderWriter::enabled() && config('storefront_country.notification_preview') === true;
    }

    public static function accepts(Order $o): bool
    {
        if (! self::enabled() || !($o->payment_method==='cod' || ($o->payment_method==='myfatoorah' && MarketPayments::enabled()))) {return false;}
        try {return MarketWhatsAppPayload::destination($o)!==null;} catch (\DomainException) {return false;}
    }

    /** Called inside the originating order/payment DB transaction; outbox row commits with that commercial fact. */
    public static function record(Order $input,string $event): ?MarketNotificationOutbox
    {
        if (!self::enabled() || !in_array($event,self::EVENTS,true) || !$input->exists) {return null;}
        return DB::transaction(function() use($input,$event){
            $o=Order::whereKey($input->id)->lockForUpdate()->first();
            if (!$o || !self::accepts($o)) {return null;}
            $code=MarketWhatsAppPayload::destination($o);
            $records=MarketNotificationOutbox::where('order_id',$o->id)->where('channel',self::CHANNEL);
            $existing=(clone $records)->where('event_key',$event)->lockForUpdate()->first();
            if ($existing) {return $existing;}
            $initial=$o->payment_method==='cod' ? 'order_confirmed' : 'myfatoorah_pending_review';
            if (!self::eventExists($o,$event)) {return null;}
            $country=Country::whereKey($code)->sharedLock()->first(['code','currency','checkout_settings','is_active']);
            $base=$event===$initial ? null : (clone $records)->where('event_key',$initial)->lockForUpdate()->first();
            $transport = $base?->transport;
            if ($event === $initial && StagingTwilioTransport::selected()
                && (filled(config('market_twilio.recipients.'.$code))
                    || ($country && MarketWhatsAppPayload::recipient($country, StagingTwilioTransport::MODE) !== null))) {
                $transport = StagingTwilioTransport::MODE;
            }
            $number=$country && $country->currency===$o->currency ? MarketWhatsAppPayload::recipient($country, $transport) : null;
            $finger=$number===null ? null : MarketWhatsAppPayload::recipientFingerprint($code,$number);
            $reason=null;
            if ($event===$initial) {
                if ($finger===null) {$reason='recipient_missing';}
            } else {
                $current=$finger;
                $finger=$base?->recipient_fingerprint;
                if (!$base || !$finger || $current===null) {$reason='recipient_missing';}
                elseif (!hash_equals($finger,$current)) {$reason='recipient_changed';}
            }
            $notice=MarketNotificationOutbox::create(['order_id'=>$o->id,'event_key'=>$event,'event_type'=>$event,'channel'=>self::CHANNEL,
                'country_code'=>$code,'currency'=>$o->currency,'recipient_fingerprint'=>$finger,'status'=>$reason===null?'pending':'blocked',
                'transport'=>$transport,'attempts'=>0,'available_at'=>$reason===null?now():null,'last_error_code'=>$reason]);
            if ($reason===null) {
                $id=(int)$notice->id;
                // If the broker is down the committed intent is still picked up by the due-row sweep.
                DB::afterCommit(static fn()=>self::enqueue($id));
            }
            return $notice;
        },3);
    }

    private static function eventExists(Order $o,string $event): bool
    {
        if ($o->payment_method==='cod') {return $event==='order_confirmed' && $o->status!=='cancelled';}
        $attempts=\App\Models\MarketPaymentAttempt::where('order_id',$o->id);
        return match ($event) {
            'order_confirmed'=>$o->payment_status==='paid' && $o->paid_at!==null,
            'myfatoorah_pending_review'=>$o->payment_status==='pending' && $attempts->where('attempt_number',1)->exists(),
            'payment_failed'=>$attempts->where('status','failed')->exists(),
            'payment_cancelled'=>$attempts->where('status','cancelled')->exists(),
            'payment_needs_review'=>$attempts->where('reconciliation_required',true)->exists(),
            default=>false,
        };
    }

    public static function enqueue(int $id): bool
    {
        if (!self::enabled()) {return false;}
        try {Bus::dispatch(new SimulateMarketAdminNotice($id));return true;}
        catch (\Throwable) {Log::warning('Staged admin notice remains in outbox.',['outbox_id'=>$id]);return false;}
    }

    /** Safe presentation only. Do not compose a Twilio message or show contacts/address/maps on this screen. */
    public static function preview(Order $o): array
    {
        abort_unless(self::accepts($o),404);
        $code=MarketWhatsAppPayload::destination($o);
        $rows=MarketNotificationOutbox::where('order_id',$o->id)->where('channel',self::CHANNEL)->orderBy('id')->get();
        $country=Country::whereKey($code)->first(['code','currency','checkout_settings','is_active']);
        $anchor=$rows->firstWhere('event_key',$o->payment_method==='cod'?'order_confirmed':'myfatoorah_pending_review');
        $number=$country && $country->currency===$o->currency ? MarketWhatsAppPayload::recipient($country, $anchor?->transport) : null;
        $masked=null;
        if ($number && $anchor?->recipient_fingerprint && hash_equals($anchor->recipient_fingerprint,MarketWhatsAppPayload::recipientFingerprint($code,$number))) {
            $masked=substr($number,0,4).' •••• '.substr($number,-2);
        }
        $status=['pending','processing','retryable','simulated','blocked','uncertain','suppressed','accepted','delivered','not_delivered'];
        // Never pass raw/unrecognized reason data through to admins, public responses, or translators.
        $safe=MarketNotificationOutbox::REASONS;
        return ['number'=>$o->number,'country'=>$code,'currency'=>$o->currency,'amount'=>(string)$o->total,
            'recipient_masked'=>$masked,'simulation'=>!$rows->contains('transport', \App\Services\Notifications\StagingTwilioTransport::MODE),'events'=>$rows->map(static fn($r)=>[
                'event'=>in_array($r->event_type,self::EVENTS,true)?$r->event_type:'unknown',
                'status'=>in_array($r->status,$status,true)?$r->status:'blocked','attempts'=>(int)$r->attempts,
                'reason'=>$r->last_error_code===null?null:(in_array($r->last_error_code,$safe,true)?$r->last_error_code:'unavailable')
            ])->values()->all()];
    }
}
