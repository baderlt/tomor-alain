<?php

namespace Tests\Feature;

use App\Models\MarketPaymentAttempt;
use App\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketPaymentAttemptSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function order(): Order
    {
        return Order::create(['number'=>'fixture-'.Str::uuid(),'customer_name'=>'Fixture','phone'=>'fixture',
            'address'=>'Fixture','city'=>'Fixture','subtotal'=>'7.230','total'=>'7.230','currency'=>'OMR',
            'payment_method'=>'myfatoorah','public_token'=>bin2hex(random_bytes(32))]);
    }

    private function data(int $orderId, array $changes=[]): array
    {
        return $changes + ['order_id'=>$orderId,'public_id'=>(string)Str::uuid(),'attempt_number'=>1,
            'idempotency_key'=>(string)Str::uuid(),'country_code'=>'OM','currency'=>'OMR','amount'=>'7.230',
            'provider'=>'myfatoorah','mode'=>'test','region'=>'OMN','account_id'=>str_repeat('a',64),
            'provider_reference'=>'Ref-Case','provider_payment_id'=>'Pay-Case','active_slot'=>1,'status'=>'pending'];
    }

    public function test_new_table_never_rewrites_legacy_orders_and_ledger_is_guarded(): void
    {
        $old = $this->order();
        $before = (array) DB::table('orders')->find($old->id);
        $m = require database_path('migrations/2026_12_22_000500_create_market_payment_attempts.php');
        $m->down(); $this->assertFalse(Schema::hasTable('market_payment_attempts')); $m->up();
        $this->assertSame(0, MarketPaymentAttempt::count());
        $this->assertEquals($before, (array) DB::table('orders')->find($old->id));
        $a=MarketPaymentAttempt::create($this->data($old->id))->fresh();
        $this->assertSame('7.230',$a->amount);
        $this->assertFalse($a->reconciliation_required);
        $this->assertSame('pending',$a->simulated_state);
        $this->assertArrayNotHasKey('account_id',$a->toArray());
        $this->assertArrayNotHasKey('idempotency_key',$a->toArray());
        foreach (['currency'=>'QAR','country_code'=>'QA','amount'=>'999.999','region'=>'QAT','account_id'=>str_repeat('b',64),
            'provider_reference'=>'New','provider_payment_id'=>null,'order_id'=>$old->id+1] as $key=>$value) {
            try { $a->fresh()->update([$key=>$value]); $this->fail('Mutable attempt identity: '.$key); }
            catch (\LogicException $expected) { $this->assertNotEmpty($expected->getMessage()); }
        }
        try { $m->down(); $this->fail('Dropped nonempty ledger.'); }
        catch (\RuntimeException $expected) { $this->assertStringContainsString('history',$expected->getMessage()); }
        try { DB::table('orders')->where('id',$old->id)->delete(); $this->fail('Cascaded attempt records.'); }
        catch (QueryException $expected) { $this->assertSame(1,MarketPaymentAttempt::count()); }
    }

    public function test_provider_identifiers_are_account_scoped_and_only_one_current_attempt_per_order(): void
    {
        $o=$this->order(); $a=MarketPaymentAttempt::create($this->data($o->id));
        $other=$this->order();
        foreach ([
            ['provider_reference'=>'Ref-Case','provider_payment_id'=>'other'],
            ['provider_reference'=>'other','provider_payment_id'=>'Pay-Case'],
        ] as $changes) {
            try { MarketPaymentAttempt::create($this->data($other->id,$changes)); $this->fail('Duplicate provider key.'); }
            catch(QueryException $expected) { $this->assertSame(1,MarketPaymentAttempt::count()); }
        }
        $different=MarketPaymentAttempt::create($this->data($other->id,['account_id'=>str_repeat('b',64)]));
        $this->assertNotSame($a->id,$different->id);
        $next=$this->data($o->id,['attempt_number'=>2,'provider_reference'=>null,'provider_payment_id'=>null]);
        try { MarketPaymentAttempt::create($next); $this->fail('Two current attempts.'); }
        catch(QueryException $expected) { $this->assertSame(2,MarketPaymentAttempt::count()); }
        $a->update(['active_slot'=>null,'status'=>'failed']);
        $b=MarketPaymentAttempt::create($next);
        $b->update(['provider_reference'=>'ref-lower','provider_payment_id'=>'payment-lower']);
        $this->assertSame(1,MarketPaymentAttempt::where('order_id',$o->id)->where('active_slot',1)->count());
        try { MarketPaymentAttempt::create($this->data($o->id,['attempt_number'=>3,'idempotency_key'=>$a->idempotency_key,
            'provider_reference'=>null,'provider_payment_id'=>null,'active_slot'=>null])); $this->fail('Repeated order idempotency key.'); }
        catch(QueryException $expected) { $this->assertSame(3,MarketPaymentAttempt::count()); }
    }
}
