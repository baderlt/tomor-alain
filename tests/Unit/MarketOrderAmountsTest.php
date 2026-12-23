<?php

namespace Tests\Unit;

use App\Models\Country;
use App\Models\Setting;
use App\Services\Storefront\MarketCartQuote;
use App\Services\Storefront\MarketOrderAmounts;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MarketOrderAmountsTest extends TestCase
{
    use RefreshDatabase; // TestCase refuses any database except sqlite :memory:.

    private function order(array $q, string $cc = 'OM', string $currency = 'OMR', string $method = 'cod'): array
    {
        return app(MarketOrderAmounts::class)->calculate($q, $cc, $currency, $method);
    }

    private function fingerprint(array $a): string
    {
        return app(MarketOrderAmounts::class)->fingerprint($a);
    }

    private function shaped(): array
    {
        return ['available' => true,'lines_available' => true,'code' => 'OM','currency' => 'OMR','count' => 3,
            'items' => ['3:6' => ['product_id' => 3, 'variant_id' => 6, 'quantity' => 3, 'available' => true,
                'regular_price'=>'13.890','promo_price'=>'12.345','price'=>'12.345','total'=>'37.035','price_source'=>'local']],
            'shipping'=>['fee'=>'0.035','threshold'=>'38.000','remaining'=>'0.965','free'=>false,'is_free'=>false,
                'city_free'=>false,'reason'=>'standard'], 'subtotal'=>'37.035','total'=>'37.070'];
    }

    public function test_runtime_snapshot_from_real_market_cart_quote_rechecks_stock_and_promotions(): void
    {
        DB::table('settings')->updateOrInsert(['key'=>'currency_code'], ['value'=>'AED']);
        Setting::clearCache();
        $cat=DB::table('categories')->insertGetId(['slug'=>'snapshot','name_ar'=>'Demo','name_en'=>'Demo','name_fr'=>'Demo']);
        $owner = fn ($sku, $variable) => DB::table('products')->insertGetId(['category_id'=>$cat,'name_ar'=>$sku,'name_en'=>$sku,
            'name_fr'=>$sku,'slug'=>$sku,'sku'=>$sku,'price'=>'8.00','stock'=>10,'has_variants'=>$variable,'is_active'=>true]);
        $p=$owner('simple',false);
        $v=$owner('multi',true);
        $variant=DB::table('product_variants')->insertGetId(['product_id'=>$v,'name_ar'=>'Demo','name_fr'=>'Demo',
            'name_en'=>'Demo','sku'=>'sku-v','price'=>'100.00','stock'=>20,'is_active'=>true]);
        DB::table('product_variant_country_prices')->insert(['product_variant_id'=>$variant,'country_code'=>'OM',
            'price'=>'13.890','promo_price'=>'12.345']);
        $m=Country::findOrFail('OM');
        $m->is_active = true;
        $m->shipping_fee = '0.035';
        $m->free_shipping_threshold = '40.000';
        $m->exchange_rate = '0.10'; // Simple product's OMR unit comes from AED, variant gets local override.
        $raw = ["$p:base"=>['product_id'=>$p,'variant_id'=>null,'quantity'=>2],
            "$v:$variant"=>['product_id'=>$v,'variant_id'=>$variant,'quantity'=>3]];
        $quote = fn ($r) => app(MarketCartQuote::class)->quote($r,$m,'Example', 'OM');
        $before = $this->order($quote($raw));
        $this->assertSame('OMR',$before['currency']);
        $this->assertSame('43.270',$before['regular_subtotal']);
        $this->assertSame('38.635',$before['subtotal']);
        $this->assertSame('4.635',$before['discount_total']);
        $this->assertSame('0.035',$before['shipping_total']);
        $this->assertSame('0.000',$before['payment_fee_amount']);
        $this->assertSame('38.670',$before['total']);
        $this->assertSame(38670,$before['minor_units']['total']);
        $line=$before['lines']["$v:$variant"];
        $this->assertSame('OMR',$line['currency']);
        $this->assertSame($variant,$line['stock_target_id']);
        $this->assertSame('variant',$line['stock_target']);
        $this->assertSame('product',$before['lines']["$p:base"]['stock_target']);
        $this->assertSame('converted',$before['lines']["$p:base"]['price_source']);
        $this->assertSame('local',$line['price_source']);
        $this->assertSame('0.10000000',$before['lines']["$p:base"]['exchange_rate']);
        $this->assertSame('AED',$before['lines']["$p:base"]['base_currency']);
        $this->assertArrayNotHasKey('exchange_rate',$line);
        $this->assertArrayNotHasKey('base_currency',$line);
        $localOnly = ["$v:$variant"=>$raw["$v:$variant"]];
        $localFingerprint=$this->fingerprint($this->order($quote($localOnly)));
        $m->exchange_rate='0.10000001';
        $newRate=$this->order($quote($raw));
        $this->assertSame($before['total'],$newRate['total']);
        $this->assertSame('0.10000001',$newRate['lines']["$p:base"]['exchange_rate']);
        $this->assertNotSame($this->fingerprint($before),$this->fingerprint($newRate));
        $this->assertSame($localFingerprint,$this->fingerprint($this->order($quote($localOnly))));
        $m->exchange_rate='0.10000000';
        $this->assertSame('12.345',$line['unit_price']);
        $this->assertSame('1.545',$line['unit_discount']);
        $this->assertSame('4.635',$line['line_discount']);
        $this->assertSame(37035,$line['minor_units']['line_total']);
        $this->assertSame($this->fingerprint($before),$this->fingerprint($this->order($quote(array_reverse($raw,true)))));
        DB::table('product_variant_country_prices')->where('product_variant_id',$variant)->update(['price'=>'20.00']);
        $after=$this->order($quote($raw));
        $this->assertSame($before['total'],$after['total']); // Visibly different discount, same amount charged.
        $this->assertNotSame($this->fingerprint($before),$this->fingerprint($after));
        DB::table('product_variants')->where('id',$variant)->update(['stock'=>2]);
        $this->expectException(DomainException::class);
        $this->order($quote($raw));
    }

    public function test_free_promo_stays_zero_and_fee_is_not_deducted_or_discount_applied_twice(): void
    {
        foreach ([['AE','AED','base'],['QA','QAR','local']] as [$cc,$currency,$source]) {
            $q = ['available'=>true,'lines_available'=>true,'code'=>$cc,'currency'=>$currency,'count'=>3,
                'items'=>['2:base'=>['product_id'=>2,'variant_id'=>null,'quantity'=>3,'available'=>true,
                    'regular_price'=>'1.20','promo_price'=>'0.00','price'=>'0.00','total'=>'0.00','price_source'=>$source]],
                'shipping'=>['fee'=>'9.02','reason'=>'standard','is_free'=>false,'free'=>false,'city_free'=>false,
                    'threshold'=>null,'remaining'=>null], 'subtotal'=>'0.00','total'=>'9.02'];
            $o=$this->order($q,$cc,$currency);
            $this->assertSame('3.60',$o['discount_total']);
            $this->assertSame('0.00',$o['subtotal']);
            $this->assertSame('9.02',$o['total']);
            $this->assertSame(0,$o['lines']['2:base']['minor_units']['promo_price']);
            $this->assertSame(902,$o['minor_units']['total']);
        }
    }

    public function test_review_fingerprint_changes_for_source_owner_quantity_and_shipping_policy_even_when_total_same(): void
    {
        $q=$this->shaped();
        $expected=$this->fingerprint($this->order($q));
        $changed=$q;
        $changed['items']['3:6']['price_source']='converted';
        $changed['items']['3:6']['exchange_rate']='0.10000000';
        $changed['items']['3:6']['base_currency']='AED';
        $this->assertNotSame($expected,$this->fingerprint($this->order($changed)));
        $changed=$q;
        $changed['items']['3:7']=$changed['items']['3:6'];
        unset($changed['items']['3:6']);
        $changed['items']['3:7']['variant_id']=7;
        $this->assertNotSame($expected,$this->fingerprint($this->order($changed)));
        $changed=$q;
        $changed['shipping']['threshold']='40.035';
        $changed['shipping']['remaining']='3.000';
        $this->assertNotSame($expected,$this->fingerprint($this->order($changed)));
        $changed=$q;
        $changed['shipping']['fee']='0.040';
        $changed['total']='37.075';
        $this->assertNotSame($expected,$this->fingerprint($this->order($changed)));
        $changed=$q;
        $changed['items']['3:6']['quantity']=1;
        $changed['count']=1;
        $changed['items']['3:6']['total']=$changed['subtotal']='12.345';
        $changed['total']='12.380';
        $changed['shipping']['remaining']='25.655';
        $this->assertNotSame($expected,$this->fingerprint($this->order($changed)));
    }

    public function test_malformed_imprecise_or_repurposed_quotes_are_never_accepted(): void
    {
        foreach ([
            ['available',false], ['code','QA'], ['currency','QAR'], ['count',1], ['total','37.071'],
            ['subtotal','37.0350'], ['items.3:6.total','37.034'], ['items.3:6.price',12.345],
            ['items.3:6.promo_price','13.890'], ['items.3:6.regular_price','012.345'],
            ['items.3:6.price_source','base'], ['items.3:6.quantity','3'], ['items.3:6.variant_id',9],
            ['shipping.remaining','0.964'], ['shipping.reason','threshold'], ['shipping.is_free',true],
        ] as [$path,$bad]) {
            $q=$this->shaped();
            data_set($q,$path,$bad);
            try {
                $this->order($q);
                $this->fail('Invalid quote should be rejected for '.$path);
            } catch (DomainException $e) {
                $this->assertStringNotContainsString('customer',$e->getMessage());
            }
        }
        $this->expectException(DomainException::class);
        $this->order($this->shaped(),'OM','OMR','myfatoorah');
    }

    public function test_converted_snapshot_requires_the_original_canonical_positive_aed_rate(): void
    {
        foreach ([[null,'AED'],['0.00000000','AED'],['-1.00000000','AED'],[1.0,'AED'],
            ['0.1','AED'],['1.000000000','AED'],['1.00000000','QAR'],['100000000.00000000','AED']] as [$rate,$base]) {
            $q=$this->shaped();
            $q['items']['3:6']['price_source']='converted';
            $q['items']['3:6']['exchange_rate']=$rate;
            $q['items']['3:6']['base_currency']=$base;
            try {
                $this->order($q);
                $this->fail('Invalid conversion audit trail should be rejected.');
            } catch (DomainException $e) {
                $this->assertSame('The selected market order amounts are no longer available.',$e->getMessage());
            }
        }
    }

    public function test_upper_bound_and_overflow_on_gross_even_if_current_total_would_fit(): void
    {
        $q=$this->shaped();
        $q['count']=$q['items']['3:6']['quantity']=1;
        $q['items']['3:6']['regular_price']='9999999999.999';
        $q['items']['3:6']['promo_price']=$q['items']['3:6']['price']='0.000';
        $q['items']['3:6']['total']=$q['subtotal']='0.000';
        $q['total']='0.035';
        $q['shipping']['remaining']='38.000';
        $order=$this->order($q);
        $this->assertSame(9999999999999,$order['minor_units']['discount_total']);
        $q['count']=$q['items']['3:6']['quantity']=2;
        $this->expectException(DomainException::class);
        $this->order($q);
    }
}
