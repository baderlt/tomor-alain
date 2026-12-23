<?php

// Run via Run-MarketOrderConcurrency.ps1 only. All test identities/data are synthetic.
use App\Models\Country;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Storefront\DeliveryDetails;
use App\Services\Storefront\MarketCartQuote;
use App\Services\Storefront\MarketOrderAmounts;
use App\Services\Storefront\MarketOrderWriter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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
    && realpath(sys_get_temp_dir()) === dirname($tmp) && preg_match('/^tomor-phase8-mysql-[a-f0-9]{32}$/D', basename($tmp))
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
    'storefront_country.checkout_preview'=>true,'storefront_country.order_preview'=>true,'storefront_country.geoip_source'=>'off',
    'cache.default'=>'array','session.driver'=>'array','queue.default'=>'sync','mail.default'=>'array','logging.default'=>'null']);
Http::preventStrayRequests(); Queue::fake(); Notification::fake();

$identity = DB::selectOne('SELECT @@datadir AS dir, @@port AS p, DATABASE() AS db, CURRENT_USER() AS who, CONNECTION_ID() AS conn');
must(realpath($identity->dir) === $expected && (int)$identity->p === $port
    && $identity->db === 'isolated_cart' && $identity->who === 'cartsmoke@127.0.0.1','Wrong server. No mutation attempted.');
DB::statement('SET SESSION innodb_lock_wait_timeout=18');

function input(int $product, ?int $variant, string $country, string $id, string $owner): array {
    $raw = [$product.':'.($variant ?? 'base')=>['product_id'=>$product,'variant_id'=>$variant,'quantity'=>1]];
    $details = app(DeliveryDetails::class)->normalize(['contact_country'=>'QA','phone'=>'55123456','city'=>'Fixture',
        'address'=>'Synthetic building'], $country);
    $m = Country::findOrFail($country);
    $q = app(MarketCartQuote::class)->quote($raw,$m,'Fixture',$country);
    $a = app(MarketOrderAmounts::class);
    return [$raw, $country, $details, $a->fingerprint($a->calculate($q,$country,$m->currency,'cod')),
        $id,hash('sha256',$owner),hash('sha256',json_encode([$raw,$details,$country,$id]))];
}

function outcome(array $arguments): array {
    if (isset($arguments['close_fixture'])) {
        return ['closure'=>app(\App\Services\Storefront\MarketStockClosure::class)->close((int)$arguments['close_fixture'],'cancelled',true)];
    }
    try { $result = app(MarketOrderWriter::class)->place(...$arguments); return ['id'=>$result->id]; }
    catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { return ['refused'=>$e->getStatusCode()]; }
    catch (\Illuminate\Validation\ValidationException $e) { return ['refused'=>422]; }
    catch (DomainException $e) {
        if (!in_array($e->getMessage(), ['Market order unavailable or changed.', 'The selected market order amounts are no longer available.'], true)) { throw $e; }
        return ['refused'=>409];
    }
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
    try { $r = outcome($args); }
    catch (Throwable $e) { $r=['unexpected'=>get_class($e),'message'=>$e->getMessage()]; }
    file_put_contents($prefix.'.result',json_encode($r, JSON_THROW_ON_ERROR));
    exit(isset($r['unexpected']) ? 1 : 0);
}

function pair(string $name, array $a, array $b, int $product): array {
    global $tmp, $repo;
    $procs=[]; $pipes=[];
    DB::beginTransaction();
    try {
        DB::table('products')->where('id',$product)->lockForUpdate()->first();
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
        // Both workers have entered a real SQL lock-acquisition path before we release the shared product.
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

try {
    must((int) DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE()')->n===0,
        'Refusing to migrate a non-empty database');
    $migrations=glob($repo.'/database/migrations/*.php'); sort($migrations);
    $snap=null;
    foreach ($migrations as $f) {
        $migration=require $f;
        if (str_contains($f,'add_market_order_snapshots')) { $snap=$migration; } else { $migration->up(); }
    }
    must($snap!==null,'Missing snapshot migration.');
    $old=DB::table('orders')->insertGetId(['number'=>'fixture-old','customer_name'=>'Synthetic','phone'=>'test',
        'city'=>'Fixture', 'address'=>'Synthetic', 'subtotal'=>'1.20','total'=>'1.20','public_token'=>str_repeat('1',64),'currency'=>'AED']);
    $history=DB::table('orders')->find($old);
    $snap->up(); $snap->up();
    $after=DB::table('orders')->find($old); must($after->market_order_snapshot===null,'No historical backfill'); unset($after->market_order_snapshot);
    must((array)$after === (array)$history,'Historical row content/ID changed');
    $snap->down(); $snap->up();

    foreach(['currency'=>'AED','currency_code'=>'AED'] as $k=>$v) {
        DB::table('settings')->updateOrInsert(['key'=>$k],['value'=>$v,'group'=>'general']);
    }
    foreach(['AE','QA','OM'] as $code) {
        Country::findOrFail($code)->forceFill(['is_active'=>true,'exchange_rate'=>'1.00','shipping_fee'=>'0.000',
            'free_shipping_threshold'=>null,'free_shipping_cities'=>[],'checkout_settings'=>['cod_enabled'=>true]])->save();
    }
    $cat=DB::table('categories')->insertGetId(['name_ar'=>'f','name_fr'=>'f','name_en'=>'f','slug'=>'fixture']);
    $make=function(string $label,int $stock,bool $variant=false) use ($cat):int {
        return DB::table('products')->insertGetId(['category_id'=>$cat,'name_ar'=>$label,'name_en'=>$label,'name_fr'=>$label,
            'slug'=>$label,'sku'=>$label,'stock'=>$stock,'price'=>'15.00','has_variants'=>$variant,'is_active'=>true]);
    };
    $stock=fn($id)=>(int)DB::table('products')->where('id',$id)->value('stock');
    $p=$make('one',1);
    $ae=input($p,null,'AE',(string)Str::uuid(),'owner-a');
    $qa=input($p,null,'QA',(string)Str::uuid(),'owner-q');
    $rs=pair('cross-last',$ae,$qa,$p);
    must(count(array_column($rs,'id'))===1 && count(array_column($rs,'refused'))===1 && $stock($p)===0
        && Order::count()===2 && OrderItem::count()===1,'AE/QA shared last-unit invariant');
    echo "cross-market-last-unit: 1 order, 1 refused, 0 shared stock\n";

    $p=$make('retry',1);$same=input($p,null,'QA',(string)Str::uuid(),'one-owner');
    $rs=pair('same-key',$same,$same,$p);
    must(isset($rs[0]['id'],$rs[1]['id']) && $rs[0]['id']===$rs[1]['id'] && $stock($p)===0
        && Order::count()===3 && OrderItem::count()===2,'Same-key/matching-owner replay did not return one order');
    $other=$same;$other[5]=hash('sha256','different-fixture-owner');
    must(isset(outcome($other)['refused']) && $stock($p)===0 && Order::count()===3,'Foreign owner key reused');
    echo "concurrent-same-key: same order returned twice, one stock deduction; unrelated owner refused\n";

    $close=['close_fixture'=>$rs[0]['id']];
    $closures=array_column(pair('close-twice',$close,$close,$p),'closure'); sort($closures);
    must($closures===['already_released','released'] && $stock($p)===1, 'Concurrent closure restored more than one unit');
    echo "concurrent-definitive-close: one release, same reservation already closed on replay\n";

    $p=$make('twovariants',99,true);$v=[];
    foreach(['one','two'] as $label) {
        $v[]=DB::table('product_variants')->insertGetId(['product_id'=>$p,'sku'=>'sku-'.$label,'name_ar'=>$label,'name_en'=>$label,
            'name_fr'=>$label,'stock'=>1,'price'=>'18.00','is_active'=>true]);
    }
    $rs=pair('variant-pair',input($p,$v[0],'AE',(string)Str::uuid(),'a'),input($p,$v[1],'QA',(string)Str::uuid(),'q'),$p);
    must(count(array_unique(array_column($rs,'id')))===2 && $stock($p)===99 && (int)DB::table('product_variants')->whereIn('id',$v)->sum('stock')===0
        && OrderItem::count()===4,'Independent variants');
    echo "independent variants: both acquired, base stock unchanged\n";

    $p=$make('rollback',4); $rollback=input($p,null,'OM',(string)Str::uuid(),'rollback'); $thrown=false;
    DB::listen(function ($e) use (&$thrown) {
        if (!$thrown && preg_match('/^\s*update\s+[\x60"]?products\b.*\bstock\b/i',$e->sql)) {
            $thrown=true; throw new RuntimeException('intentional synthetic exception after SQL stock write');
        }
    });
    try { outcome($rollback); throw new RuntimeException('Missing rollback exception'); }
    catch(RuntimeException $e) { must($e->getMessage()==='intentional synthetic exception after SQL stock write','Unexpected rollback error: '.$e->getMessage()); }
    must($thrown && $stock($p)===4 && Order::count()===5 && OrderItem::count()===4, 'Order/stock rows not rolled back together');
    try { $snap->down(); throw new RuntimeException('Missing downgrade guard'); }
    catch(RuntimeException $e) { must(str_contains($e->getMessage(),'historical records'),'Unsafe downgrade'); }
    echo "forced rollback: unchanged stock/order/line counts; guarded migration refused; prior history unchanged\n";
    Http::assertNothingSent();
    file_put_contents($tmp.'/verified.ok', "PASS\n");
} finally {
    DB::statement('SHUTDOWN'); // The identity and scratch datadir were verified before reaching this point.
}
