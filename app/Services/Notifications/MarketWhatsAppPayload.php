<?php

namespace App\Services\Notifications;

use App\Models\Country;
use App\Models\Order;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use SensitiveParameter;

/** Reads only a caller-supplied country or a frozen order. No transport, settings fallback, request or logging. */
final class MarketWhatsAppPayload
{
    private const MARKETS = [
        'AE'=>['AED',2,'/^\+971[1-9][0-9]{7,8}$/D'],
        'QA'=>['QAR',2,'/^\+974[1-9][0-9]{7}$/D'],
        'OM'=>['OMR',3,'/^\+968[1-9][0-9]{7}$/D'],
    ];

    /** Null only for a truly unstamped historic order. A damaged/partial/foreign stamp is NOT legacy. */
    public static function destination(#[SensitiveParameter] Order $order): ?string
    {
        return self::facts($order)['delivery_country'] ?? null;
    }

    /** Resolve the administrator for the event's frozen transport and country. */
    public static function recipient(#[SensitiveParameter] Country $country, ?string $transport = null): ?string
    {
        $cc=$country->code;
        if (!is_string($cc) || !isset(self::MARKETS[$cc]) || !array_key_exists('checkout_settings',$country->getAttributes())) {
            return null;
        }
        try { $settings=$country->checkout_settings; } catch (DecryptException) { return null; }
        if (($settings !== null && ! is_array($settings))
            || (is_array($settings) && array_key_exists('twilio_enabled', $settings) && $settings['twilio_enabled'] !== true)) {
            return null;
        }
        if ($transport === StagingTwilioTransport::MODE) {
            return StagingTwilioTransport::approvedRecipient($cc, $settings ?? []);
        }
        $recipient=$settings['twilio_to'] ?? null;
        return self::validRecipient($cc,$recipient) ? $recipient : null;
    }

    /** Bind routing before queueing; a key or recipient change must block an already prepared notification. */
    public static function recipientFingerprint(string $country,#[SensitiveParameter] string $recipient): string
    {
        self::check(self::validRecipient($country,$recipient));
        return hash_hmac('sha256',"market-notice-recipient:v1\0".$country."\0".$recipient,app('encrypter')->getKey());
    }

    public static function validRecipient(string $country,#[SensitiveParameter] mixed $number): bool
    {
        return isset(self::MARKETS[$country]) && is_string($number) && preg_match(self::MARKETS[$country][2],$number) === 1;
    }

    /** The lifecycle, not the browser, determines the event and checks the verified attempt before calling. */
    public static function compose(#[SensitiveParameter] Order $order,string $event): array
    {
        $s=self::facts($order);
        self::check($s!==null);
        $cc=$s['delivery_country'];
        [$currency,$scale]=self::MARKETS[$cc];
        $amounts=$s['amounts'] ?? null;
        $d=$s['delivery'] ?? null;
        $method=$order->payment_method;
        self::check(is_array($amounts) && is_array($d) && ($amounts['country']??null)===$cc
            && ($amounts['currency']??null)===$currency && ($amounts['payment_method']??null)===$method);
        $amount=$amounts['total']??null;
        self::check(is_string($amount) && preg_match('/^(?:0|[1-9][0-9]{0,9})\.[0-9]{'.$scale.'}$/D',$amount)===1
            && self::storedMatches($order->getAttributes()['total']??null,$amount) && is_string($order->number) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$/D',$order->number)===1);
        $status=match(true) {
            $event==='order_confirmed' && $method==='cod' => 'pay_on_delivery',
            $event==='order_confirmed' && $method==='myfatoorah' && $order->payment_status==='paid' => 'paid',
            $event==='myfatoorah_pending_review' && $method==='myfatoorah' => 'pending',
            $event==='payment_failed' && $method==='myfatoorah' => 'attempt_failed',
            $event==='payment_cancelled' && $method==='myfatoorah' => 'attempt_cancelled',
            $event==='payment_needs_review' && $method==='myfatoorah' => 'needs_review',
            default => throw new DomainException('Unsupported market notice event.'),
        };
        $phone=$d['phone']??null;
        $contact=$d['contact_country']??null;
        self::check(is_string($contact) && self::validRecipient($contact,$phone) && $order->phone===$phone
            && ($d['city']??null)===$order->city && ($d['address']??null)===$order->address
            && ($d['postal_code']??null)===$order->postal_code);
        $city=self::text($d['city'],120);
        $map=self::maps($d);
        $address=self::address($d, $city, $map !== null);
        $parts=[];
        if (($d['area']??null)!==null) { $parts[]=self::text($d['area'],160); }
        $parts[]=$address;
        if (($d['postal_code']??null)!==null) { $parts[]=self::text($d['postal_code'],32); }
        $name=$order->customer_name;
        $name=$name===null || $name==='' || $name==='Staging customer' ? null : self::text($name,180);
        return ['country'=>$cc,'order_number'=>$order->number,'currency'=>$currency,'amount'=>$amount,
            'payment_method'=>$method,'payment_status'=>$status,'customer_name'=>$name,'customer_phone'=>$phone,
            'city'=>$city,'address'=>implode(', ',$parts),'maps_url'=>$map];
    }

    private static function facts(#[SensitiveParameter] Order $o): ?array
    {
        $raw=$o->getAttributes();
        if (!array_key_exists('market_order_snapshot',$raw)) {
            // An existing partially selected model cannot prove a NULL stamp.
            self::check(!$o->exists && ($o->delivery_country_code===null || $o->delivery_country_code==='AE'));
            return null;
        }
        if ($raw['market_order_snapshot']===null) {
            self::check($o->delivery_country_code===null || $o->delivery_country_code==='AE');
            return null;
        }
        try { $s=$o->market_order_snapshot; } catch(DecryptException) { throw new DomainException('Unreadable market notice snapshot.'); }
        $cc=$o->delivery_country_code;
        self::check(is_array($s) && is_string($cc) && isset(self::MARKETS[$cc]) && ($s['delivery_country']??null)===$cc
            && $o->currency===self::MARKETS[$cc][0] && ($s['currency']??null)===$o->currency
            && ($s['gateway']['method']??null)===$o->payment_method
            && ((($s['phase']??null)===8 && ($s['scope']??null)==='staging_cod' && $o->payment_method==='cod')
                || (($s['phase']??null)===9 && ($s['scope']??null)==='staging_payment' && $o->payment_method==='myfatoorah')));
        return $s;
    }

    /** Compare raw DECIMAL storage without OrderAmount's presentation rounding or binary-float arithmetic. */
    private static function storedMatches(mixed $raw,string $expected): bool
    {
        if (is_float($raw) && is_finite($raw)) {
            $raw=json_encode($raw,JSON_PRESERVE_ZERO_FRACTION); // SQLite numeric affinity.
        }
        if ((!is_int($raw) && !is_string($raw)) || preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,3})?$/D',(string)$raw)!==1) {
            return false;
        }
        return BigDecimal::of((string)$raw)->isEqualTo($expected);
    }

    private static function maps(#[SensitiveParameter] array $delivery): ?string
    {
        $lat=$delivery['latitude']??null;
        $lon=$delivery['longitude']??null;
        if ($lat===null && $lon===null) {
            self::check(($delivery['maps_url']??null)===null);
            return null;
        }
        foreach ([[$lat,90],[$lon,180]] as [$n,$max]) {
            self::check(is_string($n) && preg_match('/^-?(?:0|[1-9][0-9]{0,2})\.[0-9]{6}$/D',$n)===1
                && BigDecimal::of($n)->abs()->isLessThanOrEqualTo($max));
        }
        // Rebuild a single known URL from the frozen coordinates. Never extract a URL from the address.
        $url='https://www.google.com/maps/search/?api=1&query='.rawurlencode($lat.','.$lon);
        self::check(!isset($delivery['maps_url']) || $delivery['maps_url']===$url);
        return $url;
    }

    private static function address(#[SensitiveParameter] array $delivery, string $city, bool $hasMap): string
    {
        $address=$delivery['address'] ?? null;
        if (! $hasMap || ! is_string($address)) {
            return self::text($address,1000);
        }

        // Ignore only the checkout's redundant map line. The template link comes from the validated pin.
        $link='https://www.google.com/maps?q='.$delivery['latitude'].','.$delivery['longitude'];
        $mapLines=[$link];
        foreach (['ar','en','fr'] as $locale) {
            $mapLines[]=__('store.map_location', [], $locale).': '.$link;
        }
        $lines=explode("\n",str_replace("\r\n","\n",$address));
        $remaining=array_filter($lines, static fn (string $line) => ! in_array(trim($line, ' '), $mapLines, true));
        $text=implode("\n", $remaining);
        if (count($remaining) < count($lines) && preg_match('/^\s*$/uD', $text) === 1) {
            return $city;
        }

        return self::text($text,1000);
    }

    private static function text(#[SensitiveParameter] mixed $value,int $max): string
    {
        self::check(is_string($value) && strlen($value)<=$max*4 && mb_check_encoding($value,'UTF-8')
            && mb_strlen($value)<=$max && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}<>]/u',$value)
            && !preg_match('~(?:[a-z][a-z0-9+.-]*://|www\.)~i',$value));
        $value=trim(preg_replace('/\s+/u',' ',$value));
        self::check($value!=='');
        return $value;
    }

    private static function check(bool $value): void
    {
        if (!$value) { throw new DomainException('Market notice routing or saved details are invalid.'); }
    }
}
