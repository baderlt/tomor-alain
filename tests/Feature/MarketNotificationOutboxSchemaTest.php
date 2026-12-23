<?php

namespace Tests\Feature;

use App\Models\MarketNotificationOutbox as Notice;
use App\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketNotificationOutboxSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function order(): Order
    {
        return Order::create(['number'=>'fixture-'.Str::uuid(), 'customer_name'=>'Fixture', 'phone'=>'fixture',
            'address'=>'Fixture', 'city'=>'Fixture', 'subtotal'=>'7.230', 'total'=>'7.230', 'currency'=>'OMR',
            'payment_method'=>'myfatoorah', 'public_token'=>bin2hex(random_bytes(32))]);
    }

    private function data(Order $o): array
    {
        return ['order_id'=>$o->id, 'event_type'=>'order_confirmed', 'event_key'=>'order_confirmed',
            'channel'=>'whatsapp', 'country_code'=>'OM', 'currency'=>'OMR', 'recipient_fingerprint'=>str_repeat('a',64)];
    }

    public function test_additive_and_protected_history_does_not_disturb_existing_delivery_or_order(): void
    {
        $o=$this->order();
        $legacy=DB::table('order_notification_deliveries')->insertGetId(['order_id'=>$o->id,'channel'=>'twilio_whatsapp',
            'event'=>'order_confirmed','status'=>'sent','external_id'=>'synthetic-legacy-ref','sent_at'=>now()]);
        $before=(array)DB::table('order_notification_deliveries')->find($legacy);
        $oldOrder=(array)DB::table('orders')->find($o->id);
        $migration=require database_path('migrations/2026_12_22_000600_create_market_notification_outbox.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('market_notification_outbox'));
        $migration->up();
        $this->assertSame(0,Notice::count());
        $this->assertSame($before,(array)DB::table('order_notification_deliveries')->find($legacy));
        $this->assertSame($oldOrder,(array)DB::table('orders')->find($o->id));
        $n=Notice::create($this->data($o))->fresh();
        $this->assertSame('pending',$n->status);
        $this->assertSame(0,$n->attempts);
        $this->assertArrayNotHasKey('recipient_fingerprint',$n->toArray());
        $this->assertArrayNotHasKey('lease_token',$n->toArray());
        try { $migration->down(); $this->fail('Dropped active outbox or audit history'); }
        catch(\RuntimeException $e) { $this->assertStringContainsString('history exists',$e->getMessage()); }
        try { DB::table('orders')->where('id',$o->id)->delete(); $this->fail('Cascaded a retained notice'); }
        catch(QueryException $e) { $this->assertTrue(Notice::whereKey($n->id)->exists()); }
        $this->assertSame($before,(array)DB::table('order_notification_deliveries')->find($legacy));
        $this->assertSame($oldOrder,(array)DB::table('orders')->find($o->id));
    }

    public function test_only_one_row_per_order_business_event_channel_and_immutable_market_identity(): void
    {
        $o=$this->order();
        $attrs=$this->data($o);
        $n=Notice::create($attrs);
        foreach (['country_code'=>'QA','currency'=>'QAR','recipient_fingerprint'=>str_repeat('b',64),'event_key'=>'other',
            'event_type'=>'some_other_event','channel'=>'email','order_id'=>$o->id+1] as $key=>$value) {
            try { Notice::select('id')->findOrFail($n->id)->update([$key=>$value]); $this->fail('Reassigned '.$key); }
            catch(\LogicException $e) { $this->assertStringContainsString('immutable',$e->getMessage()); }
        }
        try { Notice::create(['country_code'=>'QA','recipient_fingerprint'=>str_repeat('b',64)] + $attrs);
            $this->fail('Changing recipient/market created duplicate event'); }
        catch(QueryException $e) { $this->assertSame(1,Notice::count()); }
        Notice::create(['channel'=>'email'] + $attrs);
        Notice::create(['event_key'=>'payment_failed','event_type'=>'payment_failed'] + $attrs);
        Notice::create($this->data($this->order()));
        $this->assertSame(4,Notice::count());
        foreach (['recipient_fingerprint'=>'synthetic plaintext contact','last_error_code'=>'raw synthetic provider failure'] as $key=>$value) {
            try { Notice::create([$key=>$value,'event_key'=>'new_event'] + $attrs); $this->fail('Plaintext persisted in '.$key); }
            catch(\LogicException $e) { $this->assertNotEmpty($e->getMessage()); }
        }
        $this->assertSame(4,Notice::count());
    }
}
