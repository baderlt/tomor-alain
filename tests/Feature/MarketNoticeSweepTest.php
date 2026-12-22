<?php

namespace Tests\Feature;

use App\Jobs\SimulateMarketAdminNotice;
use App\Models\MarketNotificationOutbox;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MarketNoticeSweepTest extends TestCase
{
    use RefreshDatabase;
    private function notice(string $status, bool $future=false,string $method='cod'): MarketNotificationOutbox
    {
        $o=Order::create(['number'=>'FIX-'.Str::uuid(),'customer_name'=>'Fixture','phone'=>'fixture',
            'address'=>'Fixture','city'=>'Fixture','subtotal'=>'2.00','total'=>'2.00','currency'=>'AED',
            'payment_method'=>$method,'public_token'=>bin2hex(random_bytes(32))]);
        return MarketNotificationOutbox::create(['order_id'=>$o->id,'event_type'=>'order_confirmed','event_key'=>'order_confirmed',
            'channel'=>'twilio_whatsapp','country_code'=>'AE','currency'=>'AED','recipient_fingerprint'=>str_repeat('a',64),
            'status'=>$status,'available_at'=>$future ? now()->addMinute() : now()->subMinute(),
            'lease_expires_at'=>$status==='processing'?($future?now()->addMinute():now()->subMinute()):null]);
    }
    public function test_sweep_only_queues_due_permitted_rows_and_expired_claims_not_terminal_or_future(): void
    {
        Queue::fake();
        config(['app.multi_country'=>true]);
        foreach(['catalog_preview','cart_preview','checkout_preview','order_preview','notification_preview'] as $flag) {
            config(['storefront_country.'.$flag=>true]);
        }
        config(['storefront_country.payment_preview'=>false]);
        $due=[$this->notice('pending')->id,$this->notice('retryable')->id,$this->notice('processing')->id];
        foreach(['blocked','simulated','uncertain','suppressed'] as $terminal) {$this->notice($terminal);}
        $this->notice('retryable',true);$this->notice('processing',true);$this->notice('pending',false,'myfatoorah');
        $this->artisan('market-notices:queue-due',['--limit'=>0])->assertExitCode(2);
        $this->artisan('market-notices:queue-due',['--limit'=>2])->expectsOutput('Queued private simulations: 2.')->assertSuccessful();
        $this->assertSame(array_slice($due,0,2),Queue::pushed(SimulateMarketAdminNotice::class)->pluck('outboxId')->values()->all());
        Queue::fake();
        $this->artisan('market-notices:queue-due')->expectsOutput('Queued private simulations: 3.')->assertSuccessful();
        $this->assertSame($due,Queue::pushed(SimulateMarketAdminNotice::class)->pluck('outboxId')->values()->all());
        config(['storefront_country.notification_preview'=>false]);Queue::fake();
        $this->artisan('market-notices:queue-due')->expectsOutput('Private notification preview is off.')->assertSuccessful();
        Queue::assertNothingPushed();
    }
}
