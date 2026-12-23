<?php

// Standalone, test-only worker: a shared temporary Laravel file-session + file lock.
use App\Http\Middleware\StartMarketSession;
use App\Services\Storefront\MarketCart;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

if (PHP_SAPI !== 'cli' || count($argv) !== 3) {
    exit(64);
}
[, $dir, $role] = $argv;
if (! in_array($role, ['first', 'second', 'timedout'], true)
    || realpath(dirname($dir)) !== realpath(sys_get_temp_dir())
    || ! preg_match('/^tomor-market-lock-[a-f0-9]{20}$/D', basename($dir)) || ! is_dir($dir)) {
    exit(64);
}
$root = dirname(__DIR__, 2);
foreach (['APP_BASE_PATH' => $root, 'APP_ENV' => 'testing', 'CACHE_STORE' => 'file', 'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'SESSION_DRIVER' => 'file', 'MAIL_MAILER' => 'array',
    'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null', 'APP_CONFIG_CACHE' => $dir.'/no-config.php'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($dir); // Empty test-only directory, never user's .env.
$app->make(Kernel::class)->bootstrap();
config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true, 'storefront_country.cart_preview' => true,
    'cache.default' => 'file', 'cache.stores.file.driver' => 'file', 'cache.stores.file.path' => $dir.'/locks',
    'cache.stores.file.lock_path' => $dir.'/locks', 'session.driver' => 'file', 'session.cookie' => 'market_fixture',
    'session.files' => $dir.'/sessions', 'session.block_store' => 'file', 'session.lottery' => [0, 100]]);
$request = Request::create($role === 'first' ? '/cart/item' : '/products', $role === 'first' ? 'PATCH' : 'GET',
    [], ['market_fixture' => str_repeat('a', 40)], [], ['HTTP_ACCEPT' => 'application/json']);
$route = new Route([$request->getMethod()], $request->path(), fn () => null);
$route->name($role === 'first' ? 'cart.update' : 'products.index');
$request->setRouteResolver(fn () => $route);
$app->instance('request', $request);
$middleware = $app->make(StartSession::class);
if (! $middleware instanceof StartMarketSession || ! MarketCart::enabled()) {
    exit(65);
}
file_put_contents($dir.'/'.$role.'.waiting', '1');
$res = $middleware->handle($request, function (Request $r) use ($dir, $role) {
    $version = (int) $r->session()->get('storefront.cart_version', 0);
    file_put_contents($dir.'/'.$role.'.entered', (string) $version);
    if ($role === 'first') {
        $deadline = microtime(true) + 14;
        while (! file_exists($dir.'/release')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Test barrier timed out');
            }
            usleep(25000);
        }
        $r->session()->put('cart.items', ['fixture' => ['product_id' => 7, 'quantity' => 2]]);
        $r->session()->put('storefront.cart_version', $version + 1);
    }

    return new Response((string) $version);
});
echo json_encode(['status' => $res->getStatusCode(), 'body' => $res->getContent()]);
