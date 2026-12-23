<?php

declare(strict_types=1);

// CLI only. Operates exclusively on the scratch mysqld started by the companion launcher.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

function check(bool $condition, string $reason): void {
    if (!$condition) { throw new RuntimeException($reason); }
}
$tmp = realpath((string) getenv('SMOKE_DIR'));
$data = realpath((string) getenv('EXPECTED_DATA'));
$port = (int) getenv('DB_PORT');
check(PHP_SAPI === 'cli' && $tmp && $data && dirname($data) === $tmp && dirname($tmp) === realpath(sys_get_temp_dir())
    && preg_match('/^tomor-phase12-mysql-[0-9a-f]{32}$/D', basename($tmp)) === 1
    && getenv('APP_ENV') === 'testing' && getenv('DB_HOST') === '127.0.0.1' && $port > 1024 && !in_array($port, [3306,33060], true)
    && getenv('DB_DATABASE') === 'isolated_cart' && getenv('DB_USERNAME') === 'cartsmoke'
    && preg_match('/^[0-9a-f]{32}$/D', (string) getenv('DB_PASSWORD')) === 1, 'Refused: disposable launcher required.');
$repo = dirname(__DIR__, 2);
require $repo.'/vendor/autoload.php';
foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'] as $key) { putenv($key.'='.$tmp.'/absent-'.$key.'.php'); }
$app = require $repo.'/bootstrap/app.php';
$app->useEnvironmentPath($tmp);
$app->make(Kernel::class)->bootstrap();
config(['logging.default'=>'null', 'cache.default'=>'array', 'session.driver'=>'array', 'mail.default'=>'array', 'queue.default'=>'sync']);
Http::preventStrayRequests();

function assertDb(string $name): void {
    global $data, $port;
    $s = DB::selectOne('SELECT @@datadir AS dir, @@port AS port, DATABASE() AS db, CURRENT_USER() AS who');
    check(realpath($s->dir) === $data && (int) $s->port === $port && $s->db === $name && $s->who === 'cartsmoke@127.0.0.1', 'Wrong scratch instance; refused.');
}

// Derive comparison columns only once from the old schema. Normalize money without floats, retaining all other old fields.
function fingerprint(array $columns): array {
    $hashes=[];
    foreach ($columns as $table=>$fields) {
        $decimals = ['orders'=>['subtotal','shipping_total','payment_fee_amount','discount_total','total'], 'order_items'=>['unit_price','line_total']];
        $query=DB::table($table);
        foreach ($fields as $field) {
            check((bool) preg_match('/^[a-z][a-z0-9_]*$/D', $field), 'Unexpected column');
            in_array($field, $decimals[$table]??[], true)
                ? $query->selectRaw("CAST(\x60$field\x60 AS DECIMAL(20,3)) AS \x60$field\x60") : $query->addSelect($field);
        }
        $hash=hash_init('sha256'); $rows=0;
        foreach ($query->orderBy(in_array('id',$fields,true)?'id':'key')->cursor() as $item) {
            hash_update($hash,json_encode($item,JSON_THROW_ON_ERROR)."\n"); ++$rows;
        }
        $hashes[$table]=[$rows,hash_final($hash)];
    }
    return $hashes;
}

assertDb('isolated_cart');
check(!Schema::hasTable('migrations'), 'Scratch DB not empty.');
try {
    $old=array_values(array_filter(glob($repo.'/database/migrations/*.php'), fn ($p) => strcmp(basename($p),'2026_12_22_000100')<0));
    check(count($old)>10, 'Historical migration baseline not found.');
    check(Artisan::call('migrate',['--path'=>$old,'--realpath'=>true,'--force'=>true])===0 && !Schema::hasTable('countries'), 'Legacy schema setup failed.');
    $cat=DB::table('categories')->insertGetId(['name_ar'=>'fixture','name_en'=>'fixture','name_fr'=>'fixture','slug'=>'fixture']);
    $product=DB::table('products')->insertGetId(['category_id'=>$cat,'name_ar'=>'fixture','name_fr'=>'fixture','slug'=>'fixture','sku'=>'P1','price'=>'19.77','promo_price'=>'10.05','stock'=>97]);
    $variant=DB::table('product_variants')->insertGetId(['product_id'=>$product,'sku'=>'V1','name_ar'=>'fixture','name_fr'=>'fixture','price'=>'11.25','stock'=>11]);
    foreach (['AED','MAD'] as $i=>$currency) {
        $id=DB::table('orders')->insertGetId(['number'=>'DEMO-'.$i,'customer_name'=>'Fixture','phone'=>'000','city'=>'Fixture','address'=>'Synthetic','subtotal'=>'22.50',
          'shipping_total'=>'2.00','payment_fee_amount'=>'0.25','discount_total'=>'1.00','total'=>'23.75','currency'=>$currency,'public_token'=>str_repeat((string)($i+1),64)]);
        DB::table('order_items')->insert(['order_id'=>$id,'product_id'=>$product,'product_variant_id'=>$variant,'product_name'=>'Fixture','sku'=>'V1','quantity'=>2,'unit_price'=>'11.25','line_total'=>'22.50','product_snapshot'=>json_encode(['legacy'=>true])]);
    }
    DB::table('settings')->insert(['group'=>'synthetic','key'=>'release.fixture','value'=>'preserve-legacy','type'=>'text','is_public'=>false]);
    check(DB::table('payment_methods')->where('code','myfatoorah')->exists(), 'Legacy fixture payment method missing.');
    $fields=[];
    foreach (['orders','order_items','categories','products','product_variants','payment_methods','settings'] as $table) { $fields[$table]=Schema::getColumnListing($table); }
    $before=fingerprint($fields);
    $bin=realpath((string)getenv('SMOKE_MYSQL_BIN'));
    check($bin && is_file($bin.'/mysqld.exe') && is_file($bin.'/mysql.exe') && is_file($bin.'/mysqldump.exe'), 'MySQL client tools unavailable.');
    $cnf=$tmp.'/scratch-client.cnf';
    check(file_put_contents($cnf,"[client]\nprotocol=tcp\nhost=127.0.0.1\nport=".$port."\nuser=cartsmoke\npassword=".getenv('DB_PASSWORD')."\n")!==false, 'Scratch client configuration unavailable.');
    $dump=$tmp.'/synthetic-before.sql';
    // Never run shell redirects. The backup and disposable password stay in the private scratch location only.
    $process=new Process([$bin.'/mysqldump.exe','--defaults-file='.$cnf,'--single-transaction','--skip-lock-tables','--skip-add-drop-table','--skip-add-locks','--no-tablespaces','--set-gtid-purged=OFF','--result-file='.$dump,'isolated_cart']);
    $process->setTimeout(120); $process->run(); check($process->isSuccessful() && is_file($dump) && filesize($dump)>1000,'Synthetic backup failed.');
    check(Artisan::call('migrate',['--force'=>true])===0, 'Market migration failed.');
    check(fingerprint($fields)===$before,'Original rows/stock/old currency/amounts changed after migration.');
    check(DB::table('orders')->whereNotNull('delivery_country_code')->orWhereNotNull('market_order_snapshot')->doesntExist(),'Unexpected historical backfill.');
    check(DB::table('order_items')->whereNotNull('market_price_snapshot')->doesntExist(), 'Unexpected historical line backfill.');
    $precision=DB::table('information_schema.columns')->where('TABLE_SCHEMA','isolated_cart')->where('TABLE_NAME','orders')->where('COLUMN_NAME','total')->value('NUMERIC_SCALE');
    check((int)$precision===3, 'MySQL amount precision not migrated.');
    $restoreCfg=config('database.connections.mysql'); $restoreCfg['database']='isolated_restore'; $restoreCfg['url']=null;
    config(['database.connections.restore'=>$restoreCfg]); DB::setDefaultConnection('restore');
    assertDb('isolated_restore'); check(!Schema::hasTable('migrations'), 'Restore target must be empty.');
    $stream=fopen($dump,'rb'); check($stream!==false, 'Backup could not be opened.');
    try {
        $restore=new Process([$bin.'/mysql.exe','--defaults-file='.$cnf,'--database=isolated_restore']); $restore->setInput($stream);$restore->setTimeout(120);$restore->run();
        check($restore->isSuccessful(),'Synthetic restore failed.');
    } finally { fclose($stream); }
    check(!Schema::hasTable('countries') && fingerprint($fields)===$before,'Restored rows/schema did not match old baseline.');
    check(Artisan::call('migrate',['--database'=>'restore','--force'=>true])===0 && Schema::hasTable('countries') && fingerprint($fields)===$before,'Restored database could not be migrated intact.');
    // Guard against a data-losing rollback once a new OMR order contains a third decimal.
    DB::table('orders')->where('number','DEMO-0')->update(['total'=>'23.751']);
    $migration=require $repo.'/database/migrations/2026_12_22_000200_expand_order_amount_precision.php';
    try { $migration->down(); throw new LogicException('Unsafe rollback succeeded.'); }
    catch (RuntimeException $e) { check(str_contains($e->getMessage(),'Cannot reduce precision'),'Rollback failed for unexpected reason.'); }
    check(DB::table('orders')->where('number','DEMO-0')->value('total')==='23.751','Guard did not protect third decimal.');
    check(file_put_contents($tmp.'/verified.ok',"PASS\n")!==false,'Could not record rehearsal.');
    echo "PASS: synthetic MySQL backup + independent restore, old and restored schemas migrated, seven historical tables reconciled, no backfill, third-decimal rollback guarded. No live records.\n";
} finally {
    DB::setDefaultConnection('mysql'); assertDb('isolated_cart'); DB::statement('SHUTDOWN');
}
