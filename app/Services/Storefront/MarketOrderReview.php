<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\Order;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

final class MarketOrderReview
{
    private const PENDING='storefront.stage_order_pending';
    private const LAST='storefront.stage_order_receipt';
    private const COLUMNS=['regular_subtotal','subtotal','discount_total','shipping_total','payment_fee_amount','total','currency'];

    public function __construct(private readonly MarketOrderWriter $writer,private readonly MarketOrderAmounts $money,private readonly MarketCart $cart) {}

    private function require(bool $value): void
    {
        if (! $value) {throw new DomainException('Review the current delivery and cart.');}
    }

    private function mac(string $value): string
    {
        return hash_hmac('sha256',$value,(string)config('app.key'));
    }

    private function owner(Request $r): string
    {
        return $this->mac('market-order-session:'.$r->session()->getId());
    }

    /** Only method names leave this service. Account fingerprints stay in the encrypted review. */
    public function availableMethods(string $code, ?string $total = null): array
    {
        return array_keys($this->methods($code, $total));
    }

    private function methods(string $code, ?string $total): array
    {
        if (! MarketOrderWriter::enabled() || ! isset(Country::PAYMENT_REGIONS[$code])) {
            return [];
        }
        $country = Country::whereKey($code)->first(['code', 'currency', 'is_active', 'checkout_settings']);
        if (! $country || ! $country->is_active) {
            return [];
        }
        $methods = $this->writer->canOfferCod($country) ? ['cod' => null] : [];
        if (MarketPayments::enabled() && ($total === null || preg_match('/[1-9]/', $total) === 1)) {
            try {
                $methods['myfatoorah'] = MarketPaymentProfiles::profile($country)['account_fingerprint'];
            } catch (DomainException) {
                // Never substitute a different country's merchant account.
            }
        }

        return $methods;
    }

    public function offer(Request $r,array $details,array $q): array
    {
        $s=$r->session(); $s->forget(self::PENDING);
        $p9=MarketPayments::enabled();
        $data=['marketOrderPreview'=>true,'marketPaymentPreview'=>$p9,'deliveryPaymentChoices'=>[],
            'deliveryCanStageOrder'=>false,'deliveryStageKey'=>null,'deliveryStageToken'=>null,'deliveryStageAmounts'=>null];
        if (! MarketOrderWriter::enabled() || $s->has('checkout.tabby_pending_order') || ! $q['available']
            || $s->get('storefront.delivery_confirmed')!==$q['code']) {return $data;}
        $methods = $this->methods($q['code'], $q['total']);
        $key=(string)Str::uuid(); $intents=[];
        // All payment choices share one idempotency key, but each envelope binds one reviewed method and account.
        foreach($methods as $method=>$account) {
            try { $amounts=$this->money->calculate($q,$q['code'],$q['currency'],$method); } catch(DomainException){continue;}
            $payload=['v'=>1,'owner'=>$this->owner($r),'key'=>$key,'code'=>$q['code'],'revision'=>$q['revision'],'details'=>$details,
                'method'=>$method,'account'=>$account,'quote'=>$this->money->fingerprint($amounts),'raw'=>$this->mac(serialize($this->cart->raw($r))),
                'cart_version'=>(int)$s->get('storefront.cart_version',0),'until'=>now()->addMinutes(10)->timestamp];
            $token=Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR));
            $intents[$method]=$this->mac($token);
            $choice=['key'=>$key,'token'=>$token,'amounts'=>Arr::only($amounts,self::COLUMNS)];
            if ($p9) {$data['deliveryPaymentChoices'][$method]=$choice;}
            if (!$data['deliveryCanStageOrder']) {
                $data=array_replace($data,['deliveryCanStageOrder'=>true,'deliveryStageKey'=>$key,'deliveryStageToken'=>$token,
                    'deliveryStageAmounts'=>$choice['amounts']]);
            }
        }
        if($intents) {$s->put(self::PENDING,['key'=>$key,'intents'=>$intents]);}
        return $data;
    }

    public function submit(Request $r): array
    {
        $s=$r->session();
        $b=$r->isJson() ? $r->json()->all() : $r->request->all();
        $query=$r->query->all();
        $this->require(MarketOrderWriter::enabled() && ! array_diff(array_keys($b),['_token','storefront_market','cart_revision','idempotency_key','order_review','payment_method'])
            && $r->allFiles()===[] && ! array_diff(array_keys($query),['country'])
            && (! array_key_exists('country',$query) || (is_string($query['country']) && in_array($query['country'],['AE','QA','OM'],true)))
            && (($b['payment_method']??null)==='cod' || (MarketPayments::enabled() && ($b['payment_method']??null)==='myfatoorah')) && is_string($b['order_review']??null) && strlen($b['order_review'])<=40000
            && is_string($b['idempotency_key']??null) && Str::isUuid($b['idempotency_key']));
        $token=$b['order_review']; $key=$b['idempotency_key']; $owner=$this->owner($r); $intent=$this->mac($token);
        $pending=$s->get(self::PENDING,[]); $last=$s->get(self::LAST,[]);
        $method=$b['payment_method'];
        $active=($pending['key']??null)===$key && ($pending['intents'][$method]??($method==='cod'?($pending['intent']??null):null))===$intent;
        $completed=($last['key']??null)===$key && ($last['intent']??null)===$intent && now()->timestamp<($last['until']??0);
        $this->require($active || $completed);
        // Verify the session-issued envelope before attempting any decryption or order lookup.
        try {$p=json_decode(Crypt::decryptString($token),true,32,JSON_THROW_ON_ERROR);} catch(DecryptException|\JsonException){throw new DomainException('Review unavailable.');}
        $this->require(is_array($p) && ($p['v']??null)===1 && ($p['key']??null)===$key && ($p['owner']??null)===$owner
            && ($p['method']??'cod')===$method && is_string($p['code']??null) && ($b['storefront_market']??null)===$p['code']
            && ($b['cart_revision']??null)===$p['revision'] && ($completed || now()->timestamp<$p['until']));

        // Recovery after a lost HTTP response checks the committed row before stock and the cleared cart.
        $order=$this->writer->existing($key,$owner,$intent);
        if (! $order) {
            $m=MarketPreview::current($r);
            $this->require($active && ! $s->has('checkout.tabby_pending_order') && $m['base_aed'] && $m['source']==='saved'
                && $m['code']===$p['code'] && $s->get('storefront.delivery_confirmed')===$p['code']
                && (int)$s->get('storefront.cart_version',0)===$p['cart_version']);
            $raw=$this->cart->raw($r);
            $this->require(hash_equals($p['raw'],$this->mac(serialize($raw))) && $this->cart->state($r)['revision']===$p['revision']);
            $order=$this->writer->place($raw,$p['code'],$p['details'],$p['quote'],$key,$owner,$intent,$method,$p['account']??null);
        }
        $new=$order->wasRecentlyCreated;
        // No cart/session or external side effects occur inside the database transaction or a DB retry.
        if ($active && (int)$s->get('storefront.cart_version',0)===$p['cart_version']
            && hash_equals($p['raw'],$this->mac(serialize($this->cart->raw($r))))) {
            $s->forget(['cart.items','storefront.cart_city','storefront.cart_seen','storefront.delivery_has_draft','storefront.delivery_review']);
            $s->increment('storefront.cart_version');
            $r->attributes->remove('market_cart_quote');
        }
        if ($active) {$s->forget(self::PENDING);}
        if (! $completed) { $s->put(self::LAST,['key'=>$key,'intent'=>$intent,'until'=>now()->addMinutes(30)->timestamp]); }
        if ($method==='myfatoorah') {
            $a=\App\Models\MarketPaymentAttempt::where('order_id',$order->id)->orderByDesc('attempt_number')->firstOrFail();
            if ($a->mode===\App\Services\Payments\HostedMarketGateway::MODE) {
                app(\App\Services\Payments\HostedMarketGateway::class)->issue($a);
                $a->refresh();
            }
            return ['replayed'=>!$new,'payment'=>app(MarketPayments::class)->present($a)];
        }
        return $this->receipt($order, !$new, includeImages: ! $r->expectsJson());
    }

    /** Restore an authenticated, uncommitted draft after the final submission detects a stale review. */
    public function recoverDraft(Request $r): ?array
    {
        $body = $r->request->all();
        $token = $body['order_review'] ?? null;
        $key = $body['idempotency_key'] ?? null;
        if (! is_string($token) || strlen($token) > 40000 || ! is_string($key) || ! Str::isUuid($key)
            || $r->getQueryString() !== null || $r->allFiles() !== []
            || array_diff(array_keys($body), ['_token', 'storefront_market', 'cart_revision', 'idempotency_key', 'order_review', 'payment_method'])) {
            return null;
        }
        try {
            $review = json_decode(Crypt::decryptString($token), true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($review) || ($review['v'] ?? null) !== 1 || ($review['owner'] ?? null) !== $this->owner($r)
                || ($review['key'] ?? null) !== $key || ($review['code'] ?? null) !== ($body['storefront_market'] ?? null)
                || ($review['method'] ?? null) !== ($body['payment_method'] ?? null)
                || ($review['revision'] ?? null) !== ($body['cart_revision'] ?? null)
                || ! is_array($review['details'] ?? null) || now()->timestamp >= ($review['until'] ?? 0)
                || $this->writer->existing($key, $this->owner($r), $this->mac($token))) {
                return null;
            }
        } catch (DecryptException|\JsonException|DomainException) {
            return null;
        }

        return $review['details'] + ['delivery_country' => $review['code'], 'payment_method' => $review['method']];
    }

    public function receipt(Order $order, bool $replayed = false, bool $includeImages = false): array
    {
        $s=$order->market_order_snapshot;
        $result=Arr::only($s['amounts'],self::COLUMNS);
        $result['number']=$order->number; $result['country']=$order->delivery_country_code;
        $result['method']=$order->payment_method; $result['replayed']=$replayed;
        $result['items']=$order->items->map(static function($row) use ($includeImages){
            return ['name'=>$row->product_name,'variant_name'=>$row->variant_name,'sku'=>$row->sku,'quantity'=>(int)$row->quantity]
                + ($includeImages ? ['image' => $row->image] : [])
                +Arr::only($row->market_price_snapshot,['regular_price','unit_price','line_discount','line_total']);
        })->values()->all();
        return $result;
    }
}
