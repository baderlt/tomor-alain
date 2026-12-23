<?php

namespace Tests\Unit;

use App\Http\Middleware\GuardMarketPurchase;
use App\Http\Middleware\StartMarketSession;
use App\Services\Storefront\MarketCart;
use App\Services\Storefront\StoreCountryContext;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MarketCartGuardTest extends TestCase
{
    private const REV = 'synthetic-revision';

    private const Q = ['revision' => self::REV, 'available' => true, 'count' => 1, 'total' => '3.210'];

    private const B = ['storefront_market' => 'OM', 'cart_revision' => self::REV];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true, 'storefront_country.cart_preview' => true]);
    }

    private function runGuard(string $route, string $method, mixed $saved, array $market, array $body, array $q = [], array $raw = [1], string $query = '', int $version = 0): array
    {
        $session = new Store('guard', new ArraySessionHandler(30));
        $session->start();
        if ($saved !== null) {
            $session->put(StoreCountryContext::SESSION_KEY, $saved);
        }
        $session->put('cart.items', $raw);
        $session->put('storefront.cart_version', $version);
        $request = Request::create('/example'.$query, $method, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body));
        $request->setLaravelSession($session);
        $r = (new Route([$method], 'example', fn () => null))->name($route);
        $request->setRouteResolver(fn () => $r);
        $request->attributes->set('market_preview_context', $market + ['code' => 'OM', 'currency' => 'OMR', 'source' => 'saved', 'can_buy' => false, 'base_aed' => true]);
        $this->app->instance(MarketCart::class, new class($q + self::Q)
        {
            public function __construct(private array $quote) {}

            public function state(Request $request, bool $acknowledge = false): array
            {
                if ($acknowledge) {
                    throw new \LogicException('Checking must not acknowledge a quote change');
                }

                return $this->quote;
            }
        });
        $before = $session->all();
        $response = (new GuardMarketPurchase)->handle($request, fn () => new Response('called'));

        return [$response, $before === $session->all()];
    }

    #[DataProvider('deny')]
    public function test_rejects_unconfirmed_or_tampered_writes_before_any_mutation(string $route, mixed $saved, array $market, array $body, array $q = [], string $query = ''): void
    {
        [$response, $unchanged] = $this->runGuard($route, 'POST', $saved, $market, $body, $q, [1], $query);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('market_cart_changed', json_decode($response->getContent(), true)['code']);
        $this->assertTrue($unchanged);
    }

    public static function deny(): iterable
    {
        $b = self::B;
        $ae = ['code' => 'AE', 'currency' => 'AED', 'can_buy' => true];
        $checkout = ['storefront_market' => 'AE', 'cart_revision' => self::REV, 'payment_method' => 'cod'];
        yield 'stale tab' => ['cart.store', 'OM', [], ['cart_revision' => 'old'] + $b];
        yield 'wrong displayed country' => ['cart.update', 'OM', [], ['storefront_market' => 'QA'] + $b];
        yield 'URL cannot authorize' => ['cart.store', null, ['source' => 'url'], $b];
        yield 'duplicate/array marker' => ['cart.destroy', 'OM', [], ['cart_revision' => ['x']] + $b];
        yield 'client price' => ['cart.store', 'OM', [], ['price' => '0.001'] + $b];
        yield 'city estimate for another market' => ['cart.estimate', 'OM', [], $b + ['city_country' => 'QA', 'city' => 'Doha']];
        yield 'city via query cannot persist' => ['cart.estimate', 'OM', [], $b + ['city_country' => 'OM'], [], '?city=Muscat'];
        yield 'client currency' => ['cart.store', 'OM', [], ['currency' => 'AED'] + $b];
        yield 'query quantity' => ['cart.store', 'OM', [], $b, [], '?quantity=2'];
        yield 'market unavailable' => ['cart.store', 'OM', ['code' => null], $b];
        yield 'country is not configured currency' => ['cart.store', 'OM', ['currency' => 'USD'], $b];
        yield 'non-AE placement never allowed' => ['checkout.store', 'OM', [], $b + ['payment_method' => 'cod']];
        yield 'foreign gateway' => ['checkout.store', 'AE', $ae, ['payment_method' => 'tabby'] + $checkout];
        yield 'unquoted item' => ['checkout.store', 'AE', $ae, $checkout, ['available' => false]];
        yield 'empty cart' => ['checkout.store', 'AE', $ae, $checkout, ['count' => 0]];
        yield 'unknown total' => ['checkout.store', 'AE', $ae, $checkout, ['total' => null]];
        yield 'nonempty switch without markers' => ['storefront.country.select', 'OM', [], ['country' => 'QA']];
    }

    public function test_genuine_reads_mutations_and_passive_checkout(): void
    {
        foreach ([['cart.index', 'GET', null, ['source' => 'ip'], []], ['checkout.create', 'GET', 'OM', [], []],
            ['cart.store', 'POST', 'OM', [], self::B + ['quantity' => 2]], ['cart.update', 'PATCH', 'OM', [], self::B + ['quantity' => 1]],
            ['cart.destroy', 'DELETE', 'OM', [], self::B],
            ['cart.estimate', 'POST', 'OM', [], self::B + ['city_country' => 'OM', 'city' => 'Muscat']],
            ['storefront.country.select', 'POST', null, ['source' => 'ip'], self::B + ['country' => 'QA']],
            ['checkout.store', 'POST', 'AE', ['code' => 'AE', 'currency' => 'AED', 'can_buy' => true], ['storefront_market' => 'AE', 'cart_revision' => self::REV, 'payment_method' => 'cod']],
        ] as [$route, $method, $saved, $market, $body]) {
            [$res, $unchanged] = $this->runGuard($route, $method, $saved, $market, $body);
            $this->assertSame('called', $res->getContent());
            $this->assertTrue($unchanged);
        }
        [$initial] = $this->runGuard('storefront.country.select', 'POST', null, ['source' => 'ip'], ['country' => 'QA'], [], []);
        $this->assertSame('called', $initial->getContent());
        [$replay] = $this->runGuard('storefront.country.select', 'POST', null, ['source' => 'ip'], ['country' => 'QA'], [], [], '', 2);
        $this->assertSame(409, $replay->getStatusCode());
    }

    public function test_unsupported_session_backend_fails_closed_before_callback(): void
    {
        config(['session.driver' => 'cookie', 'session.cookie' => 'fixture_session']);
        $request = Request::create('/products', 'GET', [], ['fixture_session' => str_repeat('a', 40)], [], ['HTTP_ACCEPT' => 'application/json']);
        $mw = app(StartSession::class);
        $this->assertInstanceOf(StartMarketSession::class, $mw);
        $res = $mw->handle($request, fn () => $this->fail('Unlocked fallback'));
        $this->assertSame(503, $res->getStatusCode());
        $this->assertSame('market_cart_unavailable', json_decode($res->getContent(), true)['code']);
    }

    public function test_real_processes_lock_before_session_read_and_hold_until_save(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tomor-market-lock-'.bin2hex(random_bytes(10));
        mkdir($dir, 0700);
        mkdir($dir.'/locks', 0700);
        mkdir($dir.'/sessions', 0700);
        $children = [];
        $worker = function (string $role) use ($dir, &$children): Process {
            $p = new Process([PHP_BINARY, '-d', 'post_max_size=8M', '-d', 'xdebug.mode=off', __DIR__.'/market_session_worker.php', $dir, $role],
                base_path(), ['APP_ENV' => 'testing', 'XDEBUG_MODE' => 'off'], null, 18);
            $children[] = $p;
            $p->start();

            return $p;
        };
        $barrier = function (string $path, Process $p): void {
            $deadline = microtime(true) + 8;
            while (! is_file($path) && microtime(true) < $deadline && $p->isRunning()) {
                usleep(20000);
            }
            $this->assertFileExists($path, $p->getErrorOutput().' '.$p->getOutput());
        };
        try {
            $first = $worker('first');
            $barrier($dir.'/first.entered', $first);
            $blocked = $worker('timedout');
            $blocked->wait();
            $this->assertSame(0, $blocked->getExitCode(), $blocked->getErrorOutput());
            $this->assertSame(409, json_decode($blocked->getOutput(), true)['status']);
            $this->assertFileDoesNotExist($dir.'/timedout.entered');
            $second = $worker('second');
            $barrier($dir.'/second.waiting', $second);
            usleep(150000);
            $this->assertFileDoesNotExist($dir.'/second.entered');
            file_put_contents($dir.'/release', '1');
            $first->wait();
            $second->wait();
            $this->assertSame(0, $first->getExitCode(), $first->getErrorOutput());
            $this->assertSame(0, $second->getExitCode(), $second->getErrorOutput());
            $this->assertSame('1', file_get_contents($dir.'/second.entered'));
        } finally {
            file_put_contents($dir.'/release', '1');
            foreach ($children as $child) {
                if ($child->isRunning()) {
                    $child->stop(1);
                }
            }
            if (realpath(dirname($dir)) === realpath(sys_get_temp_dir()) && preg_match('/^tomor-market-lock-[0-9a-f]{20}$/D', basename($dir))) {
                (new Filesystem)->deleteDirectory($dir);
            }
        }
    }
}
