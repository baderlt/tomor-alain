<?php

// Run via Run-MarketOrderConcurrency.ps1 only. All test identities/data are synthetic.
use App\Models\Country;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\MarketPaymentAttempt as Attempt;
use App\Services\Storefront\{MarketPaymentProfiles,MarketPaymentLifecycle,MarketPayments};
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
    && realpath(sys_get_temp_dir()) === dirname($tmp) && preg_match('/^tomor-phase9-mysql-[a-f0-9]{32}$/D', basename($tmp))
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
    'storefront_country.checkout_preview'=>true,'storefront_country.order_preview'=>true,'storefront_country.payment_preview'=>true,'storefront_country.geoip_source'=>'off',
    'cache.default'=>'array','session.driver'=>'array','queue.default'=>'sync','mail.default'=>'array','logging.default'=>'null']);
Http::preventStrayRequests(); Queue::fake(); Notification::fake();

$identity = DB::selectOne('SELECT @@datadir AS dir, @@port AS p, DATABASE() AS db, CURRENT_USER() AS who, CONNECTION_ID() AS conn');
must(realpath($identity->dir) === $expected && (int)$identity->p === $port
    && $identity->db === 'isolated_cart' && $identity->who === 'cartsmoke@127.0.0.1','Wrong server. No mutation attempted.');
DB::statement('SET SESSION innodb_lock_wait_timeout=18');


function operate(string $action,int $id): array
{
    try {
        $p=app(MarketPayments::class); $l=app(MarketPaymentLifecycle::class);
        return match ($action) {
            'start'=>['attempt'=>$p->start(Order::findOrFail($id))->id],
            'retry'=>['attempt'=>$p->retry(Attempt::findOrFail($id))->id],
            'reconcile'=>$l->reconcile(Attempt::findOrFail($id)),
            default=>throw new RuntimeException('Unknown synthetic worker action'),
        };
    } catch (DomainException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
        return ['refused'=>true];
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

function fixture(string $code): Order
{
    $profile=MarketPaymentProfiles::profile(Country::findOrFail($code));
    $money=$code==='OM'?'9.230':'15.20';
    $gateway=['method'=>'myfatoorah','environment'=>'test','region'=>$profile['region'],
        'account_fingerprint'=>$profile['account_fingerprint']];
    return Order::create(['number'=>'STG-'.Str::upper(Str::random(14)),'customer_name'=>'Synthetic','phone'=>'fixture',
        'city'=>'Fixture','address'=>'Synthetic','payment_method'=>'myfatoorah','payment_status'=>'pending','status'=>'pending',
        'total'=>$money,'subtotal'=>$money,'delivery_country_code'=>$code,'currency'=>$profile['currency'],
        'public_token'=>bin2hex(random_bytes(32)),'market_order_snapshot'=>['version'=>1,'phase'=>9,'scope'=>'staging_payment',
            'owner'=>str_repeat('d',64),'intent'=>str_repeat('e',64), 'delivery_country'=>$code,'currency'=>$profile['currency'],
            'amounts'=>['total'=>$money,'currency'=>$profile['currency']], 'gateway'=>$gateway]]);
}

try {
    must((int)DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE()')->n===0,
        'Disposable database must be empty before migrations.');
    $migrations=glob($repo.'/database/migrations/*.php'); sort($migrations);
    $p9=null;
    foreach($migrations as $f) {
        $m=require $f;
        if(str_contains($f,'create_market_payment_attempts')){$p9=$m;} else {$m->up();}
    }
    $historic=DB::table('orders')->insertGetId(['number'=>'fixture-history','customer_name'=>'Fixture','phone'=>'fixture',
        'address'=>'Synthetic','city'=>'Fixture','total'=>'1.200','subtotal'=>'1.200','currency'=>'AED','public_token'=>bin2hex(random_bytes(32))]);
    $before=(array) DB::table('orders')->find($historic);
    must($p9!==null,'New table migration missing.'); $p9->up();
    must((array)DB::table('orders')->find($historic)===$before && Attempt::count()===0,'Historical order changed.');
    foreach(['AE','QA','OM'] as $c){
        Country::findOrFail($c)->forceFill(['is_active'=>true,'shipping_fee'=>'1.000','checkout_settings'=>[
            'myfatoorah_enabled'=>true,'myfatoorah_environment'=>'test','credentials'=>[
                'test_api_key'=>'stage-fixture-temp-api-'.$c,'test_webhook_secret'=>'stage-fixture-temp-hook-'.$c]]])->save();
    }
    $o=fixture('OM');
    $r=pair('start-twice',['start',$o->id],['start',$o->id],$o->id);
    must(isset($r[0]['attempt'],$r[1]['attempt']) && $r[0]['attempt']===$r[1]['attempt'] && Attempt::count()===1,
        'Parallel same-order issuers did not return one attempt');
    $a=Attempt::findOrFail($r[0]['attempt']);
    must($a->amount==='9.230' && $a->currency==='OMR' && $a->country_code==='OM','Lost exact original order economics');
    $a->update(['simulated_state'=>'failed']); operate('reconcile',$a->id);
    must($a->fresh()->status==='failed','Original synthetic failure missing');
    $r=pair('retry-twice',['retry',$a->id],['retry',$a->id],$o->id);
    must(isset($r[0]['attempt'],$r[1]['attempt']) && $r[0]['attempt']===$r[1]['attempt'] && $r[0]['attempt']!==$a->id
        && Attempt::count()===2,'Parallel retries created more than one successor');
    $b=Attempt::findOrFail($r[0]['attempt']);
    must($a->fresh()->active_slot===null && $b->active_slot===1 && $b->attempt_number===2,'Current attempt slot invalid');
    $b->update(['simulated_state'=>'paid']);
    $r=pair('two-callbacks',['reconcile',$b->id],['reconcile',$b->id],$o->id);
    must(count(array_filter($r,fn($x)=>($x['applied']??false)===true))===1 && $o->fresh()->payment_status==='paid' &&
        $b->fresh()->status==='paid' && Attempt::where('order_id',$o->id)->where('status','paid')->count()===1,
        'Duplicate callback did not produce exactly one successful transition');
    $settled=(array)DB::table('orders')->find($o->id);
    $a->update(['simulated_state'=>'paid']);
    operate('reconcile',$a->id);
    must($a->fresh()->reconciliation_required && $a->fresh()->status==='needs_review' &&
        (array)DB::table('orders')->find($o->id)===$settled && $b->fresh()->status==='paid','Late payment regressed original settlement');
    echo "start x2 -> 1 attempt; retry x2 -> 1 successor; callbacks x2 -> 1 paid transition; late older paid -> manual review, unchanged paid order\n";

    $other=fixture('QA');$failed=app(MarketPayments::class)->start($other);
    $failed->update(['simulated_state'=>'failed']); operate('reconcile',$failed->id);
    $failed->update(['simulated_state'=>'paid']);
    $r=pair('retry-callback',['retry',$failed->id],['reconcile',$failed->id],$other->id);
    $latest=$failed->fresh();
    must(in_array($latest->status,['paid','needs_review'],true),'Late settled observation not recorded');
    must($latest->status==='paid' || $latest->reconciliation_required,'Manual reconciliation not latched');
    must(Attempt::where('order_id',$other->id)->count()<=2
        && Attempt::where('order_id',$other->id)->where('status','paid')->count()<=1
        && Attempt::where('order_id',$other->id)->where('active_slot',1)->count()<=1,'Competing retry/callback violated ledger');
    echo "retry vs paid observation: serialized, no second current attempt or double settlement\n";

    $o2=fixture('AE');$b2=app(MarketPayments::class)->start($o2);$b2->update(['simulated_state'=>'paid']);
    $started=(array)DB::table('market_payment_attempts')->find($b2->id);$unpaid=(array)DB::table('orders')->find($o2->id);
    $trigger=false;
    DB::listen(function($e) use (&$trigger) {
        if(!$trigger && preg_match('/^\s*update\s+[\x60"]?orders\b.*\bpayment_status\b/i',$e->sql)){
            $trigger=true;throw new RuntimeException('fixture interruption after confirmed update');
        }
    });
    try {operate('reconcile',$b2->id);throw new RuntimeException('Rollback test did not interrupt');}
    catch(RuntimeException $e){must($e->getMessage()==='fixture interruption after confirmed update','Wrong rollback outcome: '.$e->getMessage());}
    must($trigger && (array)DB::table('orders')->find($o2->id)===$unpaid &&
        (array)DB::table('market_payment_attempts')->find($b2->id)===$started,'Partial settlement after rollback');
    $again=operate('reconcile',$b2->id);
    must(($again['applied']??null)===true && $o2->fresh()->payment_status==='paid','Rolled back transition could not resume');
    must((array)DB::table('orders')->find($historic)===$before,'Historic order altered');
    try {$p9->down(); throw new RuntimeException('Missing migration guard');}
    catch(RuntimeException $e){must(str_contains($e->getMessage(),'history exists'),'Unprotected identity history');}
    Http::assertNothingSent(); Notification::assertNothingSent(); Queue::assertNothingPushed();
    echo "injected SQL failure -> attempt/order atomically rolled back; replay paid once; historic records unchanged; no provider traffic\n";
    file_put_contents($tmp.'/verified.ok',"PASS\n");
} finally {
    DB::statement('SHUTDOWN');
}
