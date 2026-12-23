<?php

namespace App\Services\Notifications;

use App\Models\Country;
use DomainException;
use SensitiveParameter;

/**
 * Pure Twilio Messages/Content descriptor; only the explicitly approved staging adapter performs HTTP.
 * An HX SID alone says nothing about its placeholders or WhatsApp approval; this requires an explicitly reviewed manifest.
 * The legacy 9-slot confirmation/8-slot failure templates are not interchangeable with this market contract.
 * https://www.twilio.com/docs/content/send-templates-created-with-the-content-template-builder
 * https://www.twilio.com/docs/content/using-variables-with-content-api
 */
final class TwilioContentWire
{
    public const SCHEMA='market_notice_v1';
    public const SLOTS=['country','order_number','payment_method','payment_status','amount_currency','customer_name',
        'customer_phone','city','address','maps_url'];

    private readonly string $accountSid;
    private readonly string $token;
    private readonly string $from;
    private readonly string $contentSid;

    public function __construct(string $accountSid,#[SensitiveParameter] string $fixtureToken,#[SensitiveParameter] string $sender,
        array $manifest)
    {
        self::check(preg_match('/^AC[0-9a-fA-F]{32}$/D',$accountSid)===1
            && preg_match('/^(?:stage-fixture-[A-Za-z0-9_.:-]{1,128}|[0-9a-fA-F]{32})$/D',$fixtureToken)===1
            && preg_match('/^\+[1-9][0-9]{7,14}$/D',$sender)===1);
        self::check(($manifest['schema']??null)===self::SCHEMA && ($manifest['slots']??null)===self::SLOTS
            && ($manifest['reviewed']??null)===true && is_string($manifest['content_sid']??null)
            && preg_match('/^HX[0-9a-fA-F]{32}$/D',$manifest['content_sid'])===1);
        $this->accountSid=$accountSid; $this->token=$fixtureToken; $this->from='whatsapp:'.$sender; $this->contentSid=$manifest['content_sid'];
    }

    /** Routing derives from the saved market only. The protected route fingerprint must still match the queued binding. */
    public function request(#[SensitiveParameter] Country $market,#[SensitiveParameter] array $message,string $routeFingerprint): array
    {
        $code=$market->code;
        $recipient=MarketWhatsAppPayload::recipient($market);
        self::check(is_string($code) && $recipient!==null && ($message['country']??null)===$code
            && hash_equals(MarketWhatsAppPayload::recipientFingerprint($code,$recipient),$routeFingerprint));
        $cc=['AE'=>['AED',2],'QA'=>['QAR',2],'OM'=>['OMR',3]][$code];
        $amount=$message['amount']??null;
        $method=$message['payment_method']??null; $status=$message['payment_status']??null;
        self::check(($message['currency']??null)===$cc[0] && is_string($amount)
            && preg_match('/^(?:0|[1-9][0-9]{0,9})\.[0-9]{'.$cc[1].'}$/D',$amount)===1
            && (($method==='cod' && $status==='pay_on_delivery') || ($method==='myfatoorah' &&
                in_array($status,['pending','paid','attempt_failed','attempt_cancelled','needs_review'],true))));
        $map=$message['maps_url']??null;
        self::check($map===null || (is_string($map)
            && preg_match('~^https://www\.google\.com/maps/search/\?api=1&query=(-?(?:0|[1-9][0-9]{0,2})\.[0-9]{6})%2C(-?(?:0|[1-9][0-9]{0,2})\.[0-9]{6})$~D',$map,$coord)===1
            && \Brick\Math\BigDecimal::of($coord[1])->abs()->isLessThanOrEqualTo(90)
            && \Brick\Math\BigDecimal::of($coord[2])->abs()->isLessThanOrEqualTo(180)));
        self::check(is_string($message['customer_phone']??null)
            && preg_match('/^\+[1-9][0-9]{7,14}$/D',$message['customer_phone'])===1);
        // No order public token, admin URL, account identifiers, note, email or unrelated item/recipient data.
        $values=[$code,$message['order_number']??null,$method==='cod'?'Cash on delivery':'MyFatoorah',
            ['pay_on_delivery'=>'Collect on delivery','pending'=>'Pending','paid'=>'Paid','attempt_failed'=>'Payment attempt failed',
                'attempt_cancelled'=>'Payment attempt cancelled','needs_review'=>'Review required'][$status],
            $amount.' '.$cc[0],$message['customer_name']??'-',$message['customer_phone'],$message['city']??null,
            $message['address']??null,$map??'-'];
        $vars=[];
        foreach ($values as $i=>$v) {
            self::check(is_string($v) && trim($v)!=='' && mb_check_encoding($v,'UTF-8') && mb_strlen($v)<=1300
                && !preg_match('/[\x00-\x1f\x7f-\x9f\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',$v));
            $vars[(string)($i+1)]=$v;
        }
        return ['method'=>'POST','url'=>'https://api.twilio.com/2010-04-01/Accounts/'.$this->accountSid.'/Messages.json',
            'headers'=>['Accept'=>'application/json','Authorization'=>'Basic '.base64_encode($this->accountSid.':'.$this->token)],
            'options'=>['allow_redirects'=>false,'verify'=>true,'connect_timeout'=>3,'timeout'=>8],
            'form'=>['To'=>'whatsapp:'.$recipient,'From'=>$this->from,'ContentSid'=>$this->contentSid,
                'ContentVariables'=>json_encode((object)$vars,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]];
    }

    /** A successful Twilio submission is NOT a WhatsApp handset delivery/read receipt. */
    public function readAccepted(int $httpStatus,#[SensitiveParameter] array $data,#[SensitiveParameter] array $request): array
    {
        $sid=$data['sid']??null;
        self::check($httpStatus===201 && is_string($sid) && preg_match('/^SM[0-9a-fA-F]{32}$/D',$sid)===1
            && ($data['account_sid']??null)===$this->accountSid && ($data['from']??null)===$this->from
            && is_string($request['form']['To']??null) && ($data['to']??null)===$request['form']['To']
            && in_array($data['status']??null,['accepted','queued','sending','sent'],true));
        return ['message_sid'=>$sid,'submission_status'=>$data['status']]; // No PII/provider body persisted.
    }

    public function __debugInfo(): array { return ['schema'=>self::SCHEMA]; }
    public function __serialize(): array { throw new \LogicException('Do not persist Twilio profiles.'); }

    private static function check(bool $value): void
    {
        if (!$value) { throw new DomainException('Invalid staging notification template or routing.'); }
    }
}
