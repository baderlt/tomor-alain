<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Phase 8 COD only. No session, provider, notifications or browser tracking in this writer. */
final class MarketOrderWriter
{
    public function __construct(private readonly MarketCartQuote $quotes, private readonly MarketOrderAmounts $money) {}

    public static function enabled(): bool
    {
        return MarketPreview::previewEnabled() && MarketCheckout::enabled()
            && config('storefront_country.order_preview') === true;
    }

    public function canOfferCod(Country $country): bool
    {
        return self::enabled() && $country->is_active && $this->cod($country, false);
    }

    private function cod(Country $country,bool $locked): bool
    {
        try { $policy=$country->checkout_settings; } catch (DecryptException) { return false; }
        if ($policy !== null) { return is_array($policy) && ($policy['cod_enabled'] ?? false) === true; }
        if ($country->code !== 'AE') { return false; }
        $q=PaymentMethod::where('code','cod');
        return (bool)($locked ? $q->sharedLock() : $q)->value('is_active');
    }

    private function require(bool $ok): void
    {
        if (! $ok) { throw new DomainException('Market order unavailable or changed.'); }
    }

    public function existing(string $key,string $ownerHash,string $intentHash, bool $locked = false): ?Order
    {
        $q = Order::where('idempotency_key',$key);
        $found = ($locked ? $q->lockForUpdate() : $q)->first(['id','market_order_snapshot']);
        if (! $found) { return null; }
        try { $proof=$found->market_order_snapshot; } catch (DecryptException) { throw new DomainException('Market order unavailable or changed.'); }
        $this->require(is_array($proof) && ((($proof['phase'] ?? null) === 8 && ($proof['scope'] ?? null) === 'staging_cod')
                || (MarketPayments::enabled() && ($proof['phase'] ?? null) === 9 && ($proof['scope'] ?? null) === 'staging_payment'))
            && is_string($proof['owner'] ?? null) && hash_equals($proof['owner'],$ownerHash)
            && is_string($proof['intent'] ?? null) && hash_equals($proof['intent'],$intentHash));
        // Do not read or expose any historical order fields before the stage/owner/intent check.
        return Order::with('items')->findOrFail($found->getKey());
    }

    public function place(array $raw,string $code,array $details,string $reviewedQuoteHash,string $key,string $ownerHash,string $intentHash,string $method='cod',?string $expectedAccount=null): Order
    {
        $online=$method==='myfatoorah' && MarketPayments::enabled();
        $this->require(($method==='cod' || $online) && self::enabled() && isset(Country::PAYMENT_REGIONS[$code]) && Str::isUuid($key));
        foreach ([$reviewedQuoteHash,$ownerHash,$intentHash] as $hash) { $this->require((bool)preg_match('/^[a-f0-9]{64}$/D',$hash)); }
        if ($existing=$this->existing($key,$ownerHash,$intentHash)) { return $existing; }
        $this->require($raw !== []);
        $pids=[]; $vids=[];
        $positive=static fn ($v,$max) => (is_int($v) || (is_string($v) && strlen($v)<=19 && preg_match('/^[1-9][0-9]*$/D',$v)))
            ? filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>$max]]) : false;
        foreach($raw as $lineKey=>$line) {
            $this->require(is_array($line) && array_key_exists('variant_id',$line));
            $id=$positive($line['product_id']??null,PHP_INT_MAX); $qty=$positive($line['quantity']??null,4294967295);
            $vid=$line['variant_id']===null ? null : $positive($line['variant_id'],PHP_INT_MAX);
            $this->require($id!==false && $qty!==false && $vid!==false && $lineKey===$id.':'.($vid??'base'));
            $raw[$lineKey]=$line=['product_id'=>$id,'variant_id'=>$vid,'quantity'=>$qty];
            $pids[$line['product_id']]=$line['product_id'];
            if($line['variant_id']!==null){$vids[$line['variant_id']]=$line['variant_id'];}
        }
        sort($pids,SORT_NUMERIC); sort($vids,SORT_NUMERIC);
        // Normalize on the server even for internal callers: no arbitrary links or PII outside the allowlist.
        $delivery=app(DeliveryDetails::class)->normalize($details,$code);
        try {
            return DB::transaction(function () use ($pids,$vids,$code,$raw,$delivery,$reviewedQuoteHash,$key,$ownerHash,$intentHash,$method,$online,$expectedAccount) {
                // Locking reads first: no older consistent-read snapshot before acquiring product/variant locks.
                $country=Country::whereKey($code)->sharedLock()->first(['code','currency','is_active','shipping_fee','free_shipping_threshold',
                    'free_shipping_cities','exchange_rate','checkout_settings']);
                $this->require($country && $country->is_active);
                $profile=$online ? MarketPaymentProfiles::profile($country) : null;
                $this->require($online ? is_string($expectedAccount) && hash_equals($profile['account_fingerprint'],$expectedAccount) : $this->cod($country,true));
                $settings=Setting::whereIn('key',['currency','currency_code','shipping_fee','free_shipping_threshold','free_shipping_cities'])
                    ->orderBy('key')->sharedLock()->pluck('value','key')->all();
                $this->require(Setting::currencyCodeFrom($settings)==='AED');
                $products=Product::whereIntegerInRaw('id',$pids)->orderBy('id')->lockForUpdate()
                    ->get(['id','stock',Product::MARKET_AVAILABILITY[$code]])->keyBy('id');
                $variants=$vids ? ProductVariant::whereIntegerInRaw('id',$vids)->orderBy('id')->lockForUpdate()->get(['id','product_id','stock'])->keyBy('id') : collect();
                if ($existing=$this->existing($key,$ownerHash,$intentHash,true)) {return $existing;}
                foreach ($pids as $id) {
                    $this->require($products->get($id)?->isAvailableIn($code) === true);
                }
                if($code!=='AE'){
                    foreach ([['product_country_prices','product_id',$pids],['product_variant_country_prices','product_variant_id',$vids]] as [$table,$col,$ids]) {
                        if($ids){DB::table($table)->where('country_code',$code)->whereIntegerInRaw($col,$ids)->orderBy($col)->sharedLock()->get([$col]);}
                    }
                }
                $quote=$this->quotes->quote($raw,$country,$delivery['city'],$code,$settings);
                $amounts=$this->money->calculate($quote,$code,$country->currency,$method);
                $this->require(hash_equals($reviewedQuoteHash,$this->money->fingerprint($amounts)));

                $money=Arr::except($amounts,['lines']);
                $gateway=['method'=>'cod','environment'=>'staging','status'=>'pending','region'=>Country::PAYMENT_REGIONS[$code]];
                if ($online) {
                    $gateway=['method'=>'myfatoorah','provider'=>'myfatoorah','environment'=>'test','status'=>'pending',
                        'region'=>$profile['region'],'account_fingerprint'=>$profile['account_fingerprint']];
                }
                $snapshot=['version'=>1,'phase'=>$online?9:8,'scope'=>$online?'staging_payment':'staging_cod','owner'=>$ownerHash,'intent'=>$intentHash,
                    'delivery_country'=>$code, 'currency'=>$country->currency, 'delivery'=>$delivery,'gateway'=>$gateway,'amounts'=>$money];
                $order=Order::create(['number'=>'STG-'.now()->format('Ymd').'-'.Str::upper(Str::random(12)),
                    'locale'=>app()->getLocale(),'phone'=>$delivery['phone'],'city'=>$delivery['city'],'address'=>$delivery['address'],
                    'note'=>$delivery['note'],'postal_code'=>$delivery['postal_code']??null,'customer_name'=>'Staging customer',
                    'delivery_country_code'=>$code,'currency'=>$country->currency,'status'=>'pending','payment_method'=>$method,
                    'payment_status'=>'pending','subtotal'=>$money['subtotal'],'discount_total'=>$money['discount_total'],
                    'shipping_total'=>$money['shipping_total'],'payment_fee_percentage'=>'0.00','payment_fee_amount'=>$money['payment_fee_amount'],
                    'total'=>$money['total'],'idempotency_key'=>$key,'public_token'=>bin2hex(random_bytes(32)), 'market_order_snapshot'=>$snapshot]);
                foreach($amounts['lines'] as $lineKey=>$line) {
                    $cartLine=$quote['items']->get($lineKey); $product=$cartLine['product']; $variant=$cartLine['variant'];
                    $sku=$variant?->sku ?? $product->sku;
                    $order->items()->create(['product_id'=>$product->getKey(),'product_variant_id'=>$variant?->getKey(),
                        'product_name'=>$product->localized('name'),'variant_name'=>$variant?->localized('name'),'sku'=>$sku,
                        'image'=>$variant?->image ?: $product->primaryImage?->path,'quantity'=>$line['quantity'],
                        'unit_price'=>$line['unit_price'],'line_total'=>$line['line_total'],
                        'product_snapshot'=>['name_ar'=>$product->name_ar,'name_fr'=>$product->name_fr,'name_en'=>$product->name_en,
                            'variant_ar'=>$variant?->name_ar,'variant_fr'=>$variant?->name_fr,'variant_en'=>$variant?->name_en,
                            'image'=>$variant?->image ?: $product->primaryImage?->path],
                        'market_price_snapshot'=>$line+['sku'=>$sku,'version'=>1]]);
                    // Canonical cart keys prohibit duplicate SKU targets; match exact owner and recheck remaining stock.
                    $inventory=$variant ? $variants->get($variant->id) : $products->get($product->id);
                    $this->require($inventory && $inventory->stock >= $line['quantity']
                        && (! $variant || (int)$inventory->product_id === (int)$product->id));
                    $this->require($inventory->decrement('stock',$line['quantity'])===1);
                }
                // In this phase the transport is exclusively an in-process simulator: no network or external effect in SQL.
                if ($online) {app(MarketPayments::class)->start($order);}
                if (MarketNotifications::enabled()) {
                    MarketNotifications::record($order,$online?'myfatoorah_pending_review':'order_confirmed');
                }
                return $order->load('items');
            },3);
        } catch (UniqueConstraintViolationException $e) {
            // Across workers, a duplicate winner must match the original session AND request; never return an unrelated order.
            if ($existing=$this->existing($key,$ownerHash,$intentHash)) { return $existing; }
            throw $e;
        }
    }
}
