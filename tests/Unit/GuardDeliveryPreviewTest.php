<?php

namespace Tests\Unit;

use App\Http\Middleware\GuardDeliveryPreview;
use App\Services\Storefront\MarketCart;
use App\Services\Storefront\StoreCountryContext;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class GuardDeliveryPreviewTest extends TestCase
{
    private const REVIEW = 'checkout.delivery.review';

    private const SWITCH = 'checkout.delivery.country';

    private const REVISION = 'fixture-revision-3';

    private const MARKERS = ['storefront_market' => 'QA', 'cart_revision' => self::REVISION];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true, 'storefront_country.cart_preview' => true,
            'storefront_country.checkout_preview' => true]);
    }

    private function runGuard(string $route, array $body, array $session = [], array $market = [], array $quote = [], string $query = '', string $method = 'POST'): Response
    {
        $s = new Store('fixture', new ArraySessionHandler(30));
        $s->start();
        $s->put($session + [StoreCountryContext::SESSION_KEY => 'QA', 'storefront.delivery_confirmed' => 'QA']);
        $r = Request::create('/fixture'.$query, $method, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body));
        $r->setLaravelSession($s);
        $r->setRouteResolver(fn () => (new Route([$method], 'fixture', fn () => null))->name($route));
        $r->attributes->set('market_preview_context', $market + [
            'code' => 'QA', 'currency' => 'QAR', 'source' => 'saved', 'base_aed' => true,
            'choices' => [['code' => 'QA', 'currency' => 'QAR'], ['code' => 'AE', 'currency' => 'AED'], ['code' => 'OM', 'currency' => 'OMR']],
        ]);
        $this->app->instance(MarketCart::class, new class($quote + ['code' => 'QA', 'currency' => 'QAR', 'revision' => self::REVISION, 'lines_available' => true, 'count' => 2])
        {
            public function __construct(private array $quote) {}

            public function state(Request $r, bool $acknowledge): array
            {
                if ($acknowledge) {
                    throw new \LogicException('A precondition check must not acknowledge a price');
                }

                return $this->quote;
            }
        });
        $before = $s->all();
        $response = (new GuardDeliveryPreview)->handle($r, fn () => response('passed-guard'));
        $this->assertSame($before, $s->all());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));

        return $response;
    }

    #[DataProvider('conflicts')]
    public function test_inconsistent_submissions_stop_before_any_effect(string $route, array $body, array $session = [], array $market = [], array $quote = [], string $query = '', string $method = 'POST'): void
    {
        $r = $this->runGuard($route, $body, $session, $market, $quote, $query, $method);
        $this->assertSame(409, $r->getStatusCode());
        $this->assertNotSame('passed-guard', $r->getContent());
        $this->assertStringNotContainsString('private-street-example', $r->getContent());
    }

    public static function conflicts(): iterable
    {
        $review = self::MARKERS + ['delivery_country' => 'QA', 'contact_country' => 'AE'];
        $change = self::MARKERS + ['country' => 'OM'];
        yield 'missing base revision' => [self::REVIEW, ['storefront_market' => 'QA', 'delivery_country' => 'QA']];
        yield 'stale tab' => [self::REVIEW, ['cart_revision' => 'old'] + $review];
        yield 'old displayed market' => [self::SWITCH, ['storefront_market' => 'OM'] + $change];
        yield 'foreign destination' => [self::REVIEW, ['delivery_country' => 'OM'] + $review];
        yield 'only browse was saved' => [self::REVIEW, $review, ['storefront.delivery_confirmed' => null]];
        yield 'old confirmed country' => [self::REVIEW, $review, ['storefront.delivery_confirmed' => 'OM']];
        yield 'invalid stored choice' => [self::REVIEW, $review, [StoreCountryContext::SESSION_KEY => 'OM']];
        yield 'IP is not consent' => [self::REVIEW, $review, [], ['source' => 'ip']];
        yield 'wrong base' => [self::REVIEW, $review, [], ['base_aed' => false]];
        yield 'market currency mismatch' => [self::REVIEW, $review, [], ['currency' => 'AED']];
        yield 'quote for a different country' => [self::REVIEW, $review, [], [], ['code' => 'OM']];
        yield 'quote for a different currency' => [self::REVIEW, $review, [], [], ['currency' => 'OMR']];
        yield 'unavailable merchandise' => [self::REVIEW, $review, [], [], ['lines_available' => false]];
        yield 'empty cart' => [self::REVIEW, $review, [], [], ['count' => 0]];
        yield 'caller-supplied money' => [self::REVIEW, $review + ['total' => '0.001']];
        yield 'caller-supplied currency' => [self::REVIEW, $review + ['currency' => 'QAR']];
        yield 'caller-supplied maps URL' => [self::REVIEW, $review + ['maps_url' => 'example.invalid']];
        yield 'caller-supplied order id' => [self::REVIEW, $review + ['order_id' => 2]];
        yield 'structured input' => [self::REVIEW, $review + ['address' => ['private-street-example']]];
        yield 'PII sent in query' => [self::REVIEW, $review, [], [], [], '?address=private-street-example'];
        yield 'noncountry query hint' => [self::REVIEW, $review, [], [], [], '?country=private-street-example'];
        yield 'query-only destination' => [self::SWITCH, self::MARKERS, [], [], [], '?country=OM'];
        yield 'disabled change target' => [self::SWITCH, $change, [], ['choices' => [['code' => 'QA', 'currency' => 'QAR']]]];
        yield 'invalid target currency' => [self::SWITCH, $change, [], ['choices' => [['code' => 'OM', 'currency' => 'QAR']]]];
        yield 'prior successful review without change acknowledgment' => [self::SWITCH, $change, ['storefront.delivery_has_draft' => true]];
        yield 'saved original estimate without acknowledgment' => [self::SWITCH, $change, ['storefront.cart_city' => ['code' => 'QA', 'name' => 'Doha']]];
        yield 'unsaved area alone requires acknowledgment' => [self::SWITCH, $change + ['area' => 'West Bay']];
        yield 'unsaved filled street without acknowledgment' => [self::SWITCH, $change + ['address' => 'private-street-example']];
        yield 'ambiguous confirmation is not affirmative' => [self::SWITCH, $change + ['city' => 'Doha', 'confirm_change' => 'false']];
        yield 'coordinates not forwarded on switch' => [self::SWITCH, $change + ['latitude' => '25.3']];
        yield 'GET cannot authorize change' => [self::SWITCH, $change, [], [], [], '', 'GET'];
        yield 'unrecognized route' => ['order.success', $review];
    }

    public function test_changed_destination_with_address_returns_actionable_consent_error(): void
    {
        $r = $this->runGuard(self::SWITCH, self::MARKERS + ['country' => 'OM', 'address' => 'private-street-example']);
        $this->assertSame('delivery_country_confirmation_required', json_decode($r->getContent(), true)['code']);
        $this->assertStringNotContainsString('private-street-example', $r->getContent());
    }

    public function test_review_keeps_contact_independent_and_may_requote_new_city(): void
    {
        $r = $this->runGuard(self::REVIEW, self::MARKERS + ['delivery_country' => 'QA', 'contact_country' => 'AE',
            'phone' => 'synthetic', 'city' => 'Doha', 'area' => 'West Bay', 'address' => 'private-street-example', 'latitude' => '25.3', 'longitude' => '51.5',
            'location_country' => 'QA', 'location_confirmed' => true], [], [], ['total' => null, 'available' => false]);
        $this->assertSame('passed-guard', $r->getContent()); // Details and fresh city quote are checked by the service.
    }

    public function test_switch_from_inference_initial_market_or_confirmed_draft(): void
    {
        $r = $this->runGuard(self::SWITCH, self::MARKERS + ['country' => 'OM'], [StoreCountryContext::SESSION_KEY => null,
            'storefront.delivery_confirmed' => null], ['source' => 'ip']);
        $this->assertSame('passed-guard', $r->getContent());
        $r = $this->runGuard(self::SWITCH, ['storefront_market' => 'none', 'cart_revision' => self::REVISION, 'country' => 'AE'],
            [StoreCountryContext::SESSION_KEY => null, 'storefront.delivery_confirmed' => null], ['code' => null, 'currency' => null, 'source' => 'unavailable'],
            ['code' => null, 'currency' => null, 'count' => 0]);
        $this->assertSame('passed-guard', $r->getContent());
        $r = $this->runGuard(self::SWITCH, self::MARKERS + ['country' => 'OM', 'confirm_change' => '1', 'phone' => 'synthetic',
            'contact_country' => 'QA', 'area' => 'West Bay', 'address' => 'private-street-example'], ['storefront.delivery_has_draft' => true]);
        $this->assertSame('passed-guard', $r->getContent());
        $r = $this->runGuard(self::SWITCH, self::MARKERS + ['country' => 'QA'], ['storefront.delivery_has_draft' => true]);
        $this->assertSame('passed-guard', $r->getContent());
    }

    public function test_preview_routes_hidden_when_disabled_and_in_production(): void
    {
        config(['storefront_country.checkout_preview' => false]);
        $r = $this->runGuard(self::SWITCH, self::MARKERS + ['country' => 'QA']);
        $this->assertSame(404, $r->getStatusCode());
        config(['storefront_country.checkout_preview' => true]);
        $this->app->detectEnvironment(fn () => 'production');
        $r = $this->runGuard(self::SWITCH, self::MARKERS + ['country' => 'QA']);
        $this->assertSame(404, $r->getStatusCode());
    }
}
