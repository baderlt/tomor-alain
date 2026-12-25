<?php

namespace App\Services\Notifications;

use App\Models\Country;
use App\Models\Order;
use DomainException;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Pure Twilio Messages/Content descriptor; only the explicitly approved staging adapter performs HTTP.
 * An HX SID alone says nothing about its placeholders or WhatsApp approval; this requires an explicitly reviewed manifest.
 * Each approved template schema has a separate, explicit mapping.
 * https://www.twilio.com/docs/content/send-templates-created-with-the-content-template-builder
 * https://www.twilio.com/docs/content/using-variables-with-content-api
 */
final class TwilioContentWire
{
    public const SCHEMA='market_notice_v1';
    public const STORE_TEMPLATES = 'store_order_templates_v1';
    private const CONFIRMATION_SLOTS = ['order_number','payment','amount_currency','customer_name','customer_phone','address','maps_url','items','order_url'];
    private const FAILURE_SLOTS = ['order_number','amount_currency','customer_name','customer_phone','address','maps_url','items','order_url'];
    public const SLOTS=['country','order_number','payment_method','payment_status','amount_currency','customer_name',
        'customer_phone','city','address','maps_url'];

    private readonly string $accountSid;
    private readonly string $token;
    private readonly string $from;
    private readonly string $contentSid;
    private readonly string $schema;

    public function __construct(string $accountSid,#[SensitiveParameter] string $fixtureToken,#[SensitiveParameter] string $sender,
        array $manifest, private readonly bool $failure = false)
    {
        self::check(preg_match('/^AC[0-9a-fA-F]{32}$/D',$accountSid)===1
            && preg_match('/^(?:stage-fixture-[A-Za-z0-9_.:-]{1,128}|[0-9a-fA-F]{32})$/D',$fixtureToken)===1
            && preg_match('/^\+[1-9][0-9]{7,14}$/D',$sender)===1);
        $schema=$manifest['schema']??null;
        self::check(in_array($schema, [self::SCHEMA, self::STORE_TEMPLATES], true)
            && ($manifest['slots']??null)===self::slots($schema, $failure)
            && ($manifest['reviewed']??null)===true && is_string($manifest['content_sid']??null)
            && preg_match('/^HX[0-9a-fA-F]{32}$/D',$manifest['content_sid'])===1);
        $this->accountSid=$accountSid; $this->token=$fixtureToken; $this->from='whatsapp:'.$sender; $this->contentSid=$manifest['content_sid'];
        $this->schema=$schema;
    }

    public static function slots(string $schema, bool $failure): array
    {
        return $schema === self::STORE_TEMPLATES ? ($failure ? self::FAILURE_SLOTS : self::CONFIRMATION_SLOTS) : self::SLOTS;
    }

    /** Routing derives from the saved market only. The protected route fingerprint must still match the queued binding. */
    public function request(#[SensitiveParameter] Country $market,#[SensitiveParameter] array $message,string $routeFingerprint, #[SensitiveParameter] ?Order $order = null, ?string $transport = null): array
    {
        $code=$market->code;
        $recipient=MarketWhatsAppPayload::recipient($market, $transport);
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
        // The regional ten-slot format carries no admin link or line items.
        $values=[$code,$message['order_number']??null,$method==='cod'?'Cash on delivery':'MyFatoorah',
            ['pay_on_delivery'=>'Collect on delivery','pending'=>'Pending','paid'=>'Paid','attempt_failed'=>'Payment attempt failed',
                'attempt_cancelled'=>'Payment attempt cancelled','needs_review'=>'Review required'][$status],
            $amount.' '.$cc[0],$message['customer_name']??'-',$message['customer_phone'],$message['city']??null,
            $message['address']??null,$map??'-'];
        if ($this->schema === self::STORE_TEMPLATES) {
            self::check($order !== null && $order->exists && $order->number === $message['order_number']
                && $this->failure === in_array($status, ['attempt_failed', 'attempt_cancelled'], true));
            $values=$this->storeTemplateValues($order, $message, $amount.' '.$cc[0]);
        }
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

    private function storeTemplateValues(#[SensitiveParameter] Order $order, #[SensitiveParameter] array $message, string $total): array
    {
        $city=$message['city'];
        $address=$message['address'];
        $delivery=$city === $address ? $city : $city.'، '.$address;
        $items=$order->items()->orderBy('id')->limit(9)->get(['product_name','quantity']);
        $products=$items->take(8)->map(fn ($item) => $item->quantity.' × '.Str::limit(Str::squish($item->product_name), 55))->implode('، ');
        if ($items->count() > 8) {
            $products .= '، …';
        }
        $details=[$total,$message['customer_name']??'-',$message['customer_phone'],$delivery,$message['maps_url']??'-',
            $products !== '' ? $products : '-',route('admin.orders.show',$order)];
        if ($this->failure) {
            return [$message['order_number'],...$details];
        }
        $payment=match ($message['payment_status']) {
            'pay_on_delivery' => __('store.payment_methods.cod.name', [], 'ar'),
            'paid' => 'MyFatoorah — '.__('admin.status_labels.paid', [], 'ar'),
            'needs_review' => 'MyFatoorah — يلزم التحقق من حالة الدفع',
            default => 'MyFatoorah — '.__('admin.status_labels.pending', [], 'ar'),
        };
        return [$message['order_number'],$payment,...$details];
    }

    /** A successful Twilio submission is NOT a WhatsApp handset delivery/read receipt. */
    public function readAccepted(int $httpStatus,#[SensitiveParameter] array $data,#[SensitiveParameter] array $request): array
    {
        $sid=$data['sid']??null;
        self::check($httpStatus===201 && self::validMessageSid($sid)
            && ($data['account_sid']??null)===$this->accountSid && ($data['from']??null)===$this->from
            && is_string($request['form']['To']??null) && ($data['to']??null)===$request['form']['To']
            && in_array($data['status']??null,['accepted','queued','sending','sent'],true));
        return ['message_sid'=>$sid,'submission_status'=>$data['status']]; // No PII/provider body persisted.
    }

    public static function validMessageSid(mixed $sid): bool
    {
        return is_string($sid) && preg_match('/^(?:SM|MM)[0-9a-fA-F]{32}$/D',$sid) === 1;
    }

    public function __debugInfo(): array { return ['schema'=>self::SCHEMA]; }
    public function __serialize(): array { throw new \LogicException('Do not persist Twilio profiles.'); }

    private static function check(bool $value): void
    {
        if (!$value) { throw new DomainException('Invalid staging notification template or routing.'); }
    }
}
