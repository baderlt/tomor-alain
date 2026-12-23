<?php

namespace Tests\Unit;

use App\Http\Middleware\GuardMarketPurchase;
use App\Services\CartService;
use App\Services\Storefront\MarketPreview;
use App\Services\Storefront\StoreCountryContext;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class GuardMarketPurchaseTest extends TestCase
{
    private const AED = ['can_buy' => true, 'code' => 'AE', 'currency' => 'AED', 'source' => 'saved'];

    private function market(bool $enabled, array $context): void
    {
        $this->app->instance(MarketPreview::class, new class($enabled, $context) {
            public function __construct(private bool $on, private array $context) {}

            public function enabled(): bool
            {
                return $this->on;
            }

            public function current(Request $request): array
            {
                if (! $this->on) {
                    throw new \LogicException('Disabled preview must not query a market.');
                }

                return $this->context;
            }
        });
    }

    private function req(string $method, string $uri, mixed $saved, array $fields = [], bool $json = false): Request
    {
        $session = new Store('guard', new ArraySessionHandler(60));
        $session->start();
        if ($saved !== null) {
            $session->put(StoreCountryContext::SESSION_KEY, $saved);
        }
        $session->put('cart.items', [['quantity' => 3]]);
        $session->put('checkout.tabby_pending_order', 123);
        $server = ['HTTP_ACCEPT' => 'application/json'];
        $request = $json
            ? Request::create($uri, $method, [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], json_encode($fields))
            : Request::create($uri, $method, $fields, [], [], $server);
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        return $request;
    }

    #[DataProvider('blocked')]
    public function test_unentitled_requests_are_rejected_before_cart_or_order_side_effects(
        string $method, string $uri, mixed $saved, array $context, array $fields, bool $json
    ): void {
        $this->market(true, $context + self::AED);
        $request = $this->req($method, $uri, $saved, $fields, $json);
        $before = $request->session()->all();

        $result = (new GuardMarketPurchase)->handle($request, fn () => $this->fail('Guard forwarded blocked purchase'));

        $this->assertSame(409, $result->getStatusCode());
        $this->assertSame('market_purchase_unavailable', json_decode($result->getContent(), true)['code']);
        $this->assertStringContainsString('no-store', (string) $result->headers->get('Cache-Control'));
        $this->assertSame($before, $request->session()->all());
    }

    public static function blocked(): iterable
    {
        $ae = ['storefront_market' => 'AE'];
        yield 'inferred UAE only' => ['POST', '/checkout', null, ['source' => 'ip'], $ae, true];
        yield 'stale previous active market became disabled' => ['POST', '/checkout', 'QA', ['source' => 'default'], $ae, false];
        yield 'wrong-market tab with new AE session' => ['PATCH', '/cart/item', 'AE', [], ['storefront_market' => 'OM'], true];
        yield 'old form with no marker' => ['POST', '/checkout', 'AE', [], [], false];
        yield 'query is not purchase proof' => ['POST', '/checkout?storefront_market=AE', 'AE', [], [], true];
        yield 'nested marker invalid' => ['DELETE', '/cart/item', 'AE', [], ['storefront_market' => ['AE']], false];
        yield 'unsupported actual quote currency' => ['POST', '/checkout', 'AE', ['currency' => 'OMR'], $ae, true];
        yield 'unavailable current quote' => ['POST', '/cart/1', 'AE', ['can_buy' => false], $ae, false];
        yield 'foreign explicit session' => ['GET', '/checkout', 'QA', ['code' => 'QA', 'currency' => 'QAR'], [], false];
        yield 'saved value is not canonical' => ['POST', '/checkout', 'ae', [], $ae, false];
    }

    public function test_blocked_html_never_reads_cart_totals_or_pending_order_and_returns_a_passive_page(): void
    {
        $this->market(true, ['can_buy' => false, 'code' => 'OM', 'currency' => 'OMR', 'source' => 'saved']);
        $this->app->instance(CartService::class, new class {
            public function snapshot(): never
            {
                throw new \LogicException('Blocked HTML must not touch snapshots or pending orders.');
            }
        });
        foreach (['GET' => 200, 'POST' => 409] as $method => $status) {
            $request = $this->req($method, '/checkout', 'OM');
            $request->headers->set('Accept', 'text/html');
            $before = $request->session()->all();
            $response = (new GuardMarketPurchase)->handle($request, fn () => $this->fail('Wrong market'));
            $this->assertSame($status, $response->getStatusCode());
            $this->assertNotEmpty(trim((string) $response->getContent()));
            $this->assertSame($before, $request->session()->all());
        }
    }

    public function test_only_explicit_aed_can_read_and_only_matching_body_can_write_in_preview(): void
    {
        $this->market(true, self::AED);
        foreach ([['GET', [], false], ['POST', ['storefront_market' => 'AE'], false],
            ['PATCH', ['storefront_market' => 'AE'], true], ['DELETE', ['storefront_market' => 'AE'], true]] as [$method, $fields, $json]) {
            $response = (new GuardMarketPurchase)->handle($this->req($method, '/cart', 'AE', $fields, $json), fn () => new Response('passed'));
            $this->assertSame('passed', $response->getContent());
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_legacy_passes_through_without_requiring_any_session_marker_or_market_lookup(): void
    {
        $this->market(false, []);
        $expected = new Response('legacy');
        $request = Request::create('/checkout', 'POST');
        $this->assertSame($expected, (new GuardMarketPurchase)->handle($request, fn () => $expected));
    }
}
