<?php

namespace App\Services\Storefront;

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

    public function offer(Request $r,array $details,array $q): array
    {
        $s=$r->session(); $s->forget(self::PENDING);
        $data=['marketOrderPreview'=>true,'deliveryCanStageOrder'=>false,'deliveryStageKey'=>null,
            'deliveryStageToken'=>null,'deliveryStageAmounts'=>null];
        if (! MarketOrderWriter::enabled() || $s->has('checkout.tabby_pending_order') || ! $q['available']
            || $s->get('storefront.delivery_confirmed')!==$q['code'] || ! $this->writer->canOffer($q['code'])) { return $data; }
        try { $amounts=$this->money->calculate($q,$q['code'],$q['currency'],'cod'); } catch (DomainException) { return $data; }
        $key=(string)Str::uuid();
        $payload=['v'=>1,'owner'=>$this->owner($r),'key'=>$key,'code'=>$q['code'],'revision'=>$q['revision'],'details'=>$details,
            'quote'=>$this->money->fingerprint($amounts),'raw'=>$this->mac(serialize($this->cart->raw($r))),
            'cart_version'=>(int)$s->get('storefront.cart_version',0),'until'=>now()->addMinutes(10)->timestamp];
        // The private delivery draft travels only in an authenticated encrypted envelope, not in session, query or logs.
        $token=Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR));
        $s->put(self::PENDING,['key'=>$key,'intent'=>$this->mac($token)]);
        return array_replace($data,['deliveryCanStageOrder'=>true,'deliveryStageKey'=>$key,'deliveryStageToken'=>$token,
            'deliveryStageAmounts'=>Arr::only($amounts,self::COLUMNS)]);
    }

    public function submit(Request $r): array
    {
        $s=$r->session();
        $b=$r->isJson() ? $r->json()->all() : $r->request->all();
        $query=$r->query->all();
        $this->require(MarketOrderWriter::enabled() && ! array_diff(array_keys($b),['_token','storefront_market','cart_revision','idempotency_key','order_review','payment_method'])
            && $r->allFiles()===[] && ! array_diff(array_keys($query),['country'])
            && (! array_key_exists('country',$query) || (is_string($query['country']) && in_array($query['country'],['AE','QA','OM'],true)))
            && ($b['payment_method']??null)==='cod' && is_string($b['order_review']??null) && strlen($b['order_review'])<=40000
            && is_string($b['idempotency_key']??null) && Str::isUuid($b['idempotency_key']));
        $token=$b['order_review']; $key=$b['idempotency_key']; $owner=$this->owner($r); $intent=$this->mac($token);
        $pending=$s->get(self::PENDING,[]); $last=$s->get(self::LAST,[]);
        $active=($pending['key']??null)===$key && ($pending['intent']??null)===$intent;
        $completed=($last['key']??null)===$key && ($last['intent']??null)===$intent && now()->timestamp<($last['until']??0);
        $this->require($active || $completed);
        // Verify the session-issued envelope before attempting any decryption or order lookup.
        try {$p=json_decode(Crypt::decryptString($token),true,32,JSON_THROW_ON_ERROR);} catch(DecryptException|\JsonException){throw new DomainException('Review unavailable.');}
        $this->require(is_array($p) && ($p['v']??null)===1 && ($p['key']??null)===$key && ($p['owner']??null)===$owner
            && is_string($p['code']??null) && ($b['storefront_market']??null)===$p['code']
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
            $order=$this->writer->place($raw,$p['code'],$p['details'],$p['quote'],$key,$owner,$intent);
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
        return $this->receipt($order,!$new);
    }

    private function receipt(Order $order,bool $replayed): array
    {
        $s=$order->market_order_snapshot;
        $result=Arr::only($s['amounts'],self::COLUMNS);
        $result['number']=$order->number; $result['country']=$order->delivery_country_code;
        $result['method']='cod'; $result['replayed']=$replayed;
        $result['items']=$order->items->map(static function($row){
            return ['name'=>$row->product_name,'variant_name'=>$row->variant_name,'sku'=>$row->sku,'quantity'=>(int)$row->quantity]
                +Arr::only($row->market_price_snapshot,['regular_price','unit_price','line_discount','line_total']);
        })->values()->all();
        return $result;
    }
}
