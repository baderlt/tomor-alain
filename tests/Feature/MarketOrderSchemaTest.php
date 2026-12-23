<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketOrderSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $extra = []): Order
    {
        return Order::create($extra + ['number' => 'fixture-'.bin2hex(random_bytes(5)), 'customer_name' => 'Fixture',
            'phone' => 'synthetic','city' => 'Fixture','address' => 'Fixture', 'currency' => 'AED',
            'total' => '1.20', 'subtotal' => '1.20', 'public_token' => bin2hex(random_bytes(32)), 'payment_method' => 'cod']);
    }

    public function test_existing_history_survives_downgrade_reupgrade_without_backfill(): void
    {
        $old = $this->order();
        $migration = require database_path('migrations/2026_12_22_000400_add_market_order_snapshots.php');
        $before = (array) DB::table('orders')->find($old->id);
        $this->assertNull($before['market_order_snapshot']);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('orders', 'market_order_snapshot'));
        $old->fresh()->update(['customer_name'=>'Updated via legacy model']);
        $old->fresh()->update(['customer_name'=>'Fixture']);
        $before['updated_at'] = DB::table('orders')->where('id',$old->id)->value('updated_at');
        $migration->up(); $migration->up();
        $this->assertEquals($before, (array) DB::table('orders')->find($old->id));
        $this->assertNull($old->fresh()->delivery_country_code);
    }

    public function test_snapshots_are_write_once_subtotals_remain_exact_and_no_hidden_parent_query(): void
    {
        $secret = 'synthetic private delivery detail';
        $order = $this->order(['currency'=>'OMR','market_order_snapshot'=>['phase'=>8,'detail'=>$secret]]);
        $line = $order->items()->create(['product_name'=>'Fixture','sku'=>'T','quantity'=>1,'unit_price'=>'1.230',
            'line_total'=>'1.230', 'market_price_snapshot'=>['currency'=>'OMR']]);
        $this->assertNotEmpty(DB::table('orders')->where('id',$order->id)->value('market_order_snapshot'));
        $this->assertStringNotContainsString($secret, DB::table('orders')->where('id',$order->id)->value('market_order_snapshot'));
        $this->assertArrayNotHasKey('market_order_snapshot', $order->fresh()->toArray());
        $this->assertSame($secret, $order->fresh()->market_order_snapshot['detail']);
        $line = $line->fresh();
        DB::enableQueryLog(); DB::flushQueryLog();
        try {
            $this->assertSame('1.230', $line->unit_price);
            $this->assertSame('1.230', $line->line_total);
            $this->assertSame([], DB::getQueryLog());
        } finally { DB::disableQueryLog(); }

        foreach ([[$order->fresh(),'currency','AED'], [Order::find($order->id,['id','subtotal']),'subtotal','0.01'],
            [$order->fresh(),'market_order_snapshot',null], [$line,'quantity',2],
            [OrderItem::find($line->id,['id','unit_price']),'unit_price','0.01']] as [$model,$field,$value]) {
            try { $model->update([$field=>$value]); $this->fail('Changed immutable '.$field); }
            catch (\LogicException $expected) { $this->assertStringContainsString('market', strtolower($expected->getMessage())); }
        }
        $this->assertTrue($order->fresh()->update(['status'=>'confirmed']));
        $this->assertSame('1.230',$line->fresh()->unit_price);
        $this->assertSame('OMR',$order->fresh()->currency);
        $migration = require database_path('migrations/2026_12_22_000400_add_market_order_snapshots.php');
        foreach ([false,true] as $lineOnly) {
            if ($lineOnly) {
                DB::table('orders')->where('id',$order->id)->update(['market_order_snapshot'=>null]); // Synthetic partial historical record.
            }
            try { $migration->down(); $this->fail('Dropped snapshots still in use'); }
            catch (\RuntimeException $expected) { $this->assertStringContainsString('historical records',$expected->getMessage()); }
            $this->assertTrue(Schema::hasColumn('order_items','market_price_snapshot'));
            $this->assertTrue(Schema::hasColumn('orders','market_order_snapshot'));
        }
    }
}
