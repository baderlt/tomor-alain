<?php

// Run via Run-MarketOrderConcurrency.ps1 only. All test identities/data are synthetic.
use App\Models\Country;
use App\Models\Order;
use App\Models\MarketNotificationOutbox as Notice;
use App\Services\Storefront\{DeliveryDetails,MarketCartQuote,MarketOrderAmounts,MarketOrderWriter,MarketNoticeDelivery,MarketNotifications};
use App\Services\Notifications\MarketWhatsAppOfflineSink;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function must(bool $ok, string $label): void { if (! $ok) { throw new RuntimeException($label); } }
function waitFor(callable $fn, string $label, float $seconds = 15): void {
    $end = microtime(true) + $seconds;
    do { if ($fn()) { return; } usleep(10000); } while (microtime(true) < $end);
    throw new RuntimeException($label);
}

$tmp = realpath((string) getenv('SMOKE_DIR'));
$expected = realpath((string) getenv('EXPECTED_DATA'));
$port = (int) getenv('DB_PORT');
must(PHP_SAPI === 'cli' && $tmp && $expected && dirname($expected) === $tmp
    && realpath(sys_get_temp_dir()) === dirname($tmp) && preg_match('/^tomor-phase10-mysql-[a-f0-9]{32}$/D', basename($tmp))
    && $port > 1024 && ! in_array($port, [3306, 33060], true) && getenv('DB_HOST') === '127.0.0.1'
    && getenv('DB_DATABASE') === 'isolated_cart' && getenv('DB_USERNAME') === 'cartsmoke'
    && preg_match('/^[0-9a-f]{32}$/D', (string)getenv('DB_PASSWORD')) && getenv('APP_ENV') === 'testing',
    'Disposable launcher required.');
$repo = dirname(__DIR__, 2);
require $repo.'/vendor/autoload.php';
foreach (['APP_CONFIG_CACHE','APP_ROUTES_CACHE','APP_EVENTS_CACHE'] as $var) {
    putenv($var.'='.$tmp.'/absent-'.$var.'.php');
}
$app = require $repo.'/bootstrap/app.php';
$app->useEnvironmentPath($tmp); // No real project .env or credentials are read.
$app->make(Kernel::class)->bootstrap();
config(['app.multi_country'=>true,'storefront_country.catalog_preview'=>true,'storefront_country.cart_preview'=>true,
    'storefront_country.checkout_preview'=>true,'storefront_country.order_preview'=>true,'storefront_country.payment_preview'=>true,'storefront_country.notification_preview'=>true,'storefront_country.geoip_source'=>'off',
    'cache.default'=>'array','session.driver'=>'array','queue.default'=>'sync','mail.default'=>'array','logging.default'=>'null']);
Http::preventStrayRequests(); Queue::fake(); Notification::fake(); Mail::fake();

$identity = DB::selectOne('SELECT @@datadir AS dir, @@port AS p, DATABASE() AS db, CURRENT_USER() AS who, CONNECTION_ID() AS conn');
must(realpath($identity->dir) === $expected && (int)$identity->p === $port
    && $identity->db === 'isolated_cart' && $identity->who === 'cartsmoke@127.0.0.1','Wrong server. No mutation attempted.');
DB::statement('SET SESSION innodb_lock_wait_timeout=18');


function operate(string $action, int $id): array
{
    return match ($action) {
        'record'=>['id'=>app(MarketNotifications::class)->record(Order::findOrFail($id),'order_confirmed')?->id],
        'process'=>['status'=>app(MarketNoticeDelivery::class)->process($id)],
        'retryable','uncertain'=>['status'=>(new MarketNoticeDelivery(new MarketWhatsAppOfflineSink($action)))->process($id)],
        default=>throw new RuntimeException('Unknown synthetic worker action'),
    };
}
if (($argv[1] ?? '') === 'worker') {
    $tag = $argv[2] ?? '';
    must((bool)preg_match('/^[a-z0-9-]{1,40}$/D',$tag),'Invalid fixture case.');
    $prefix = $tmp.'/'.$tag;
    $args = json_decode(file_get_contents($prefix.'.args'), true, 32, JSON_THROW_ON_ERROR);
    file_put_contents($prefix.'.ready',(string)$identity->conn);
    waitFor(fn () => file_exists($prefix.'.go'),'Barrier expired');
    DB::connection()->beforeExecuting(function (string $sql) use ($prefix) {
        if (preg_match('/\b(?:for\s+update|lock\s+in\s+share\s+mode|for\s+share)\b/i',$sql)) {
            file_put_contents($prefix.'.locking','1');
        }
    });
    try { $r = operate(...$args); }
    catch (Throwable $e) { $r=['unexpected'=>get_class($e),'message'=>$e->getMessage()]; }
    file_put_contents($prefix.'.result',json_encode($r, JSON_THROW_ON_ERROR));
    exit(isset($r['unexpected']) ? 1 : 0);
}

function pair(string $name, array $a, array $b, int $order): array {
    global $tmp, $repo;
    $procs=[]; $pipes=[];
    DB::beginTransaction();
    try {
        DB::table('orders')->where('id',$order)->lockForUpdate()->first();
        foreach ([$a,$b] as $k=>$args) {
            $tag=$name.'-'.$k; $p=$tmp.'/'.$tag;
            file_put_contents($p.'.args',json_encode($args, JSON_THROW_ON_ERROR));
            $cmd=[PHP_BINARY,'-d','post_max_size=64M',__FILE__,'worker',$tag];
            $procs[] = proc_open($cmd,[0=>['pipe','r'],1=>['file',$p.'.out','w'],2=>['file',$p.'.err','w']],$pipes,$repo,
                null,['bypass_shell'=>true,'create_new_console'=>false]);
            fclose($pipes[0]);
        }
        foreach ([0,1] as $k) { waitFor(fn () => file_exists($tmp.'/'.$name.'-'.$k.'.ready'),'Worker not ready '.$name); }
        must(file_get_contents($tmp.'/'.$name.'-0.ready') !== file_get_contents($tmp.'/'.$name.'-1.ready'),'Must be independent MySQL sessions');
        foreach ([0,1] as $k) { touch($tmp.'/'.$name.'-'.$k.'.go'); }
        // Both workers have entered a real SQL lock-acquisition path before we release the shared target order.
        foreach ([0,1] as $k) { waitFor(fn () => file_exists($tmp.'/'.$name.'-'.$k.'.locking'),'Worker not locking '.$name); }
        must(!file_exists($tmp.'/'.$name.'-0.result') && !file_exists($tmp.'/'.$name.'-1.result'),'Barrier did not overlap both writers');
        DB::commit();
        $out=[];
        foreach ([0,1] as $k) {
            $file=$tmp.'/'.$name.'-'.$k.'.result'; waitFor(fn () => file_exists($file) && filesize($file) > 0,'No result '.$name, 25);
            $r = json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
            if (isset($r['unexpected'])) { throw new RuntimeException('Worker error '.$r['unexpected'].': '.$r['message']); }
            $out[]=$r;
        }
        return $out;
    } finally {
        if(DB::transactionLevel()) { DB::rollBack(); }
        foreach($procs as $proc) { if(is_resource($proc)){ if(proc_get_status($proc)['running']) { proc_terminate($proc); } proc_close($proc); } }
    }
}

function makeOrder(int $product, bool $automatic=false): Order
{
    $country = Country::findOrFail('OM');
    $raw = [$product.':base'=>['product_id'=>$product,'variant_id'=>null,'quantity'=>1]];
    $delivery=app(DeliveryDetails::class)->normalize(['contact_country'=>'QA','phone'=>'55123456','city'=>'Fixture',
        'address'=>'Synthetic building'], $country->code); // Deliberately not the order market / admin destination.
    $q=app(MarketCartQuote::class)->quote($raw,$country,'Fixture',$country->code);
    $money=app(MarketOrderAmounts::class);
    $hash=$money->fingerprint($money->calculate($q,$country->code,$country->currency,'cod'));
    config(['storefront_country.notification_preview'=>$automatic]);
    try {
        return app(MarketOrderWriter::class)->place($raw,$country->code,$delivery,$hash,
            (string)Str::uuid(),hash('sha256','owner'),hash('sha256',(string)Str::uuid()));
    } finally { config(['storefront_country.notification_preview'=>true]); }
}

try {
    must((int)DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE()')->n===0,
        'Disposable database must be empty before migrations.');
    $migrations=glob($repo.'/database/migrations/*.php'); sort($migrations);
    $p10=null;
    foreach ($migrations as $f) {
        $migration=require $f;
        if (str_contains($f,'create_market_notification_outbox')) { $p10=$migration; } else { $migration->up(); }
    }
    $old=DB::table('orders')->insertGetId(['number'=>'fixture-old','customer_name'=>'Synthetic','phone'=>'fixture',
        'city'=>'Fixture', 'address'=>'Synthetic', 'subtotal'=>'1.20','total'=>'1.20','public_token'=>str_repeat('1',64),'currency'=>'AED']);
    $delivery=DB::table('order_notification_deliveries')->insertGetId(['order_id'=>$old,'channel'=>'twilio_whatsapp',
        'event'=>'order_confirmed','status'=>'sent','external_id'=>'test-previous','sent_at'=>now()]);
    $historical=(array)DB::table('orders')->find($old);
    $historicalDelivery=(array)DB::table('order_notification_deliveries')->find($delivery);
    must($p10!==null,'No new migration'); $p10->up();
    must(Notice::count()===0 && (array)DB::table('order_notification_deliveries')->find($delivery)===$historicalDelivery,
        'Migration changed delivery history');
    foreach(['currency'=>'AED','currency_code'=>'AED'] as $k=>$v) {
        DB::table('settings')->updateOrInsert(['key'=>$k],['value'=>$v,'group'=>'general']);
    }
    Country::findOrFail('OM')->forceFill(['is_active'=>true,'exchange_rate'=>'1.00','shipping_fee'=>'0.000',
        'free_shipping_threshold'=>null,'free_shipping_cities'=>[],'checkout_settings'=>['cod_enabled'=>true,'twilio_to'=>'+96892000001']])->save();
    $cat=DB::table('categories')->insertGetId(['name_ar'=>'f','name_fr'=>'f','name_en'=>'f','slug'=>'fixture']);
    $item=DB::table('products')->insertGetId(['category_id'=>$cat,'name_ar'=>'fixture','name_en'=>'fixture','name_fr'=>'fixture',
        'slug'=>'fixture','sku'=>'sample','stock'=>30,'price'=>'15.00','has_variants'=>false,'is_active'=>true]);
    $o=makeOrder($item); must(Notice::count()===0,'Flag-off recorded staged notice');
    $rr=pair('concurrent-events',['record',$o->id],['record',$o->id],$o->id);
    must(isset($rr[0]['id'],$rr[1]['id']) && $rr[0]['id']===$rr[1]['id'] && Notice::count()===1,'Repeated event created duplicate notices');
    $n=Notice::findOrFail($rr[0]['id']);
    must($n->country_code==='OM' && $n->currency==='OMR' && $n->status==='pending','Expected authoritative market and pending event: '.$n->status);
    pair('concurrent-workers',['process',$n->id],['process',$n->id],$o->id);
    $n->refresh();
    must($n->status==='simulated' && $n->attempts===1 && $n->accepted_at!==null,'Both queue workers did not produce a single accepted simulation');
    operate('process',$n->id);
    must($n->fresh()->attempts===1 && $n->fresh()->accepted_at==$n->accepted_at,'A terminal notice was processed twice');
    echo "same event x2 -> one persisted row; competing workers -> one accepted simulation; repeated job suppressed\n";

    $retryOrder=makeOrder($item); $id=operate('record',$retryOrder->id)['id']; must(is_int($id),'No second notice');
    operate('retryable',$id); $retry=Notice::findOrFail($id);
    must($retry->attempts===1 && $retry->accepted_at===null && $retry->available_at?->isFuture(),'Definitive nonaccept did not back off');
    operate('process',$id); must($retry->fresh()->attempts===1,'Early retry was executed');
    $retry->update(['available_at'=>now()->subMinute()]);
    pair('parallel-safe-retry',['process',$id],['process',$id],$retryOrder->id);
    $retry->refresh();
    must($retry->status==='simulated' && $retry->attempts===2 && $retry->accepted_at!==null,'Provable pre-accept failure did not retry exactly once');
    echo "known pre-accept refusal -> backoff, early delivery suppressed; two due retries -> one acceptance\n";

    $uncertainOrder=makeOrder($item); $id=operate('record',$uncertainOrder->id)['id'];
    operate('uncertain',$id); pair('ambiguous-replay',['process',$id],['process',$id],$uncertainOrder->id);
    $uncertain=Notice::findOrFail($id);
    must($uncertain->status==='uncertain' && $uncertain->attempts===1 && $uncertain->accepted_at===null,'An ambiguous outcome was automatically retried');
    $crashOrder=makeOrder($item); $id=operate('record',$crashOrder->id)['id'];
    Notice::whereKey($id)->update(['status'=>'processing','attempts'=>1,'lease_token'=>(string) Str::uuid(),
        'lease_expires_at'=>now()->subMinute()]);
    pair('abandoned-lease',['process',$id],['process',$id],$crashOrder->id);
    $crash=Notice::findOrFail($id);
    must($crash->status==='uncertain' && $crash->attempts===1 && $crash->accepted_at===null,'Expired processing lease automatically redelivered');
    echo "ambiguous response / worker disappearance after claim -> manual reconciliation, zero further attempts\n";

    $count=Notice::count(); $orders=Order::count(); $stock=DB::table('products')->where('id',$item)->value('stock');
    $inTransaction=false;
    try {
        DB::transaction(function () use ($item,$count,&$inTransaction) {
            makeOrder($item,true);
            must(Notice::count()===$count+1,'Outbox not created atomically with business event');
            $inTransaction=true;
            throw new RuntimeException('synthetic rollback');
        });
    } catch (RuntimeException $e) {must($e->getMessage()==='synthetic rollback','Wrong rollback failure: '.$e->getMessage());}
    must($inTransaction && Notice::count()===$count && Order::count()===$orders
        && DB::table('products')->where('id',$item)->value('stock')===$stock,'Outbox/order/stock failed to roll back together');
    must((array)DB::table('orders')->find($old)===$historical &&
        (array)DB::table('order_notification_deliveries')->find($delivery)===$historicalDelivery,'Historical order or delivery was rewritten');
    try {$p10->down(); throw new RuntimeException('Missing migration guard');}
    catch(RuntimeException $e){must(str_contains($e->getMessage(),'history exists'),'Unprotected ledger');}
    Http::assertNothingSent(); Mail::assertNothingSent(); Notification::assertNothingSent();
    echo "synthetic rollback -> no outbox, order or stock change; original historical notification unchanged; no external transport\n";
    file_put_contents($tmp.'/verified.ok',"PASS\n");
} finally { DB::statement('SHUTDOWN'); }
