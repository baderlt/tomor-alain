<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Product;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoreCountryContextTest extends TestCase
{
    use RefreshDatabase;

    private const CHOICE = 'storefront.country_choice';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country' => true, 'storefront_country.cloudflare_edges' => ['192.0.2.0/24']]);
        Country::whereIn('code', ['QA', 'OM'])->update(['is_active' => true]);
    }

    private function assertContext(?string $code, string $source): void
    {
        $attrs = $this->app['request']->attributes;
        $this->assertSame($code, $attrs->get('storefront_country'));
        $this->assertSame($source, $attrs->get('storefront_country_source'));
    }

    private function assertNoContext(): void
    {
        $attrs = $this->app['request']->attributes;
        $this->assertFalse($attrs->has('storefront_country'));
        $this->assertFalse($attrs->has('storefront_country_source'));
    }

    private function edge(string $code, string $peer = '192.0.2.17', bool $verified = true): array
    {
        return [
            'REMOTE_ADDR' => $peer,
            'STORE_CF_ORIGIN_VERIFIED' => $verified ? '1' : '0',
            'HTTP_CF_IPCOUNTRY' => $code,
        ];
    }

    private function selectCountry(string $code)
    {
        return $this->post(route('storefront.country.select'), ['country' => $code], ['Accept' => 'application/json']);
    }

    public function test_flag_off_preserves_legacy_route_locale_session_and_read_budget(): void
    {
        config(['app.multi_country' => false]);
        $reads = [];
        DB::listen(function (QueryExecuted $q) use (&$reads) {
            if (preg_match('/\b(?:from|join)\s+["\x60\[]?countries\b/i', $q->sql)) {
                $reads[] = $q->sql;
            }
        });

        $this->withServerVariables($this->edge('QA'))->withSession(['locale' => 'fr', self::CHOICE => 'OM'])
            ->get('/?country=QA')->assertOk()->assertSee('<html lang="fr" dir="ltr">', false)
            ->assertSessionHas(self::CHOICE, 'OM');
        $this->assertNoContext();
        $this->get('/language/en')->assertRedirect();
        $this->get('/products?country=QA')->assertOk()->assertSee('<html lang="en" dir="ltr">', false);
        $this->assertNoContext();
        $this->selectCountry('QA')->assertNotFound()->assertSessionHas(self::CHOICE, 'OM');
        $this->assertSame([], $reads);
        Http::assertNothingSent();
    }

    public function test_resolution_priority_and_inference_never_persists_a_choice(): void
    {
        $this->get('/?country=OM')->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('OM', 'url');
        $this->get('/')->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('AE', 'default');
        $this->withServerVariables($this->edge('QA'))->get('/?country=OM')->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('QA', 'ip');
        $this->selectCountry('AE')->assertNoContent()->assertSessionHas(self::CHOICE, 'AE');
        $this->get('/?country=OM')->assertOk()->assertSessionHas(self::CHOICE, 'AE');
        $this->assertContext('AE', 'saved');
        Http::assertNothingSent();
    }

    public function test_only_verified_allowlisted_edge_metadata_can_supply_a_location_hint(): void
    {
        $weakOrigins = [
            $this->edge('QA', '198.51.100.17'),
            $this->edge('QA', '192.0.2.17', false),
            ['REMOTE_ADDR' => '192.0.2.17', 'HTTP_CF_IPCOUNTRY' => 'QA', 'HTTP_STORE_CF_ORIGIN_VERIFIED' => '1'],
            ['REMOTE_ADDR' => '198.51.100.17', 'HTTP_X_FORWARDED_FOR' => '192.0.2.17', 'HTTP_CF_IPCOUNTRY' => 'QA'],
            $this->edge('XX'), $this->edge('QA,OM'), [],
        ];
        foreach ($weakOrigins as $server) {
            $this->withServerVariables($server)->get('/?country=OM')->assertOk()->assertSessionMissing(self::CHOICE);
            $this->assertContext('OM', 'url');
        }
        config(['storefront_country.cloudflare_edges' => []]);
        $this->withServerVariables($this->edge('QA'))->get('/')->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('AE', 'default');
        Http::assertNothingSent();
    }

    public function test_disabled_stale_or_missing_markets_do_not_override_the_next_eligible_source(): void
    {
        $this->selectCountry('QA')->assertNoContent();
        Country::whereKey('QA')->update(['is_active' => false]);
        $this->withServerVariables($this->edge('QA'))->get('/?country=OM')->assertOk();
        $this->assertContext('OM', 'url');
        $this->withServerVariables($this->edge('OM'))->get('/?country=QA')->assertOk();
        $this->assertContext('OM', 'ip');
        foreach (['?country=QA', '?country=DE', '?country%5B%5D=OM', ''] as $query) {
            $this->withServerVariables([])->get('/'.$query)->assertOk();
            $this->assertContext('AE', 'default');
        }
        Country::whereKey('AE')->update(['is_active' => false]);
        $this->get('/')->assertOk();
        $this->assertContext(null, 'unavailable'); // OM is active but is not an implicit fallback.
        Http::assertNothingSent();
    }

    public function test_selection_is_explicit_post_only_active_and_keeps_locale_and_database_unchanged(): void
    {
        $this->withSession(['locale' => 'fr']);
        Country::whereKey('QA')->update(['is_active' => false]);
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $this->from('/products')->post(route('storefront.country.select'), ['country' => 'OM'])
            ->assertRedirect(route('home'))->assertSessionHas(self::CHOICE, 'OM')->assertSessionHas('locale', 'fr');
        foreach (['QA', 'XX', ['QA']] as $bad) {
            $this->postJson(route('storefront.country.select'), ['country' => $bad])
                ->assertUnprocessable()->assertSessionHas(self::CHOICE, 'OM');
        }
        $this->postJson('/storefront/country?country=AE', [])->assertUnprocessable()->assertSessionHas(self::CHOICE, 'OM');
        $this->get('/storefront/country?country=AE')->assertStatus(405)->assertSessionHas(self::CHOICE, 'OM');
        $this->get('/language/en')->assertRedirect()->assertSessionHas(self::CHOICE, 'OM');
        $this->get('/?country=AE')->assertOk()->assertSee('<html lang="en" dir="ltr">', false);
        $this->assertContext('OM', 'saved');
        $this->assertSame([], $writes);
        Http::assertNothingSent();
    }

    public function test_selection_requires_standard_csrf_and_accepts_a_matching_token(): void
    {
        // Laravel normally skips the CSRF middleware's check in PHPUnit; exercise its real checks here.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make('encrypter')) extends PreventRequestForgery {
            protected function runningUnitTests() { return false; }
        });
        $page = $this->get('/')->assertOk();
        $name = config('session.cookie');
        $id = $page->getCookie($name)->getValue();
        $token = $this->app['session']->token();
        $this->withCookie($name, $id)->selectCountry('QA')->assertStatus(419)->assertSessionMissing(self::CHOICE);
        $this->post(route('storefront.country.select'), [
            '_token' => $token, 'country' => 'QA',
        ], ['Accept' => 'application/json'])->assertNoContent()->assertSessionHas(self::CHOICE, 'QA');
    }

    public function test_two_visitors_with_distinct_session_cookies_keep_separate_choice_and_language(): void
    {
        $a = Str::random(40);
        $b = Str::random(40);
        $name = config('session.cookie');
        $visit = function (string $id) use ($name): void {
            // The in-memory session handler survives. Reset just the reused test worker's attribute bag.
            $this->app['session']->driver()->flush();
            $this->withCookie($name, $id);
        };
        $visit($a);
        $this->get('/language/fr')->assertRedirect();
        $visit($a);
        $this->selectCountry('QA')->assertNoContent();
        $visit($b);
        $this->get('/language/en')->assertRedirect();
        $visit($b);
        $this->get('/')->assertOk()->assertSessionMissing(self::CHOICE)->assertSee('<html lang="en" dir="ltr">', false);
        $this->assertContext('AE', 'default');
        $visit($b);
        $this->selectCountry('OM')->assertNoContent();
        $visit($a);
        $this->get('/?country=OM')->assertOk()->assertSee('<html lang="fr" dir="ltr">', false);
        $this->assertContext('QA', 'saved');
        $visit($b);
        $this->get('/?country=QA')->assertOk()->assertSee('<html lang="en" dir="ltr">', false);
        $this->assertContext('OM', 'saved');
        Http::assertNothingSent();
    }

    public function test_explicit_selection_and_verified_cloudflare_each_skip_the_optional_local_lookup(): void
    {
        config(['storefront_country.geoip_source' => 'direct', 'storefront_country.geoip_database' => __FILE__]);
        $lookup = $this->mock(\App\Services\Storefront\LocalGeoIpCountryHint::class);
        $lookup->shouldNotReceive('detect');
        config(['app.multi_country' => false]);
        $this->get('/?country=OM')->assertOk();
        $this->assertNoContext();
        config(['app.multi_country' => true]);
        $this->withServerVariables($this->edge('QA'))->get('/?country=OM')->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('QA', 'ip');
        $this->selectCountry('OM')->assertNoContent();
        $this->get('/?country=AE')->assertOk()->assertSessionHas(self::CHOICE, 'OM');
        $this->assertContext('OM', 'saved');
        Http::assertNothingSent();
    }

    public function test_local_lookup_is_optional_per_request_private_and_only_accepts_supported_active_markets(): void
    {
        // The fake maps reserved TEST-NET fixture peers locally. No database file or network is consulted.
        config(['storefront_country.geoip_source' => 'direct', 'storefront_country.geoip_database' => __FILE__]);
        $results = ['198.51.100.1' => 'QA', '198.51.100.2' => 'OM', '198.51.100.3' => 'MA'];
        $lookup = $this->mock(\App\Services\Storefront\LocalGeoIpCountryHint::class);
        $lookup->shouldReceive('detect')->times(5)->andReturnUsing(
            fn ($request) => $results[$request->server('REMOTE_ADDR')] ?? null
        );
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])->get('/?country=OM')
            ->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('QA', 'geoip');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.2'])->get('/?country=QA')
            ->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('OM', 'geoip');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])->get('/?country=OM')
            ->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('OM', 'url');
        Country::whereKey('QA')->update(['is_active' => false]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])->get('/?country=OM')
            ->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('OM', 'url');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.4'])->get('/')->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('AE', 'default');
        Http::assertNothingSent();
    }

    public function test_an_inactive_cloudflare_hint_can_fall_through_to_an_active_local_hint(): void
    {
        Country::whereKey('QA')->update(['is_active' => false]);
        config(['storefront_country.geoip_source' => 'ingress', 'storefront_country.geoip_database' => __FILE__]);
        $this->mock(\App\Services\Storefront\LocalGeoIpCountryHint::class)
            ->shouldReceive('detect')->once()->andReturn('OM');
        $this->withServerVariables($this->edge('QA'))->get('/?country=AE')->assertOk()->assertSessionMissing(self::CHOICE);
        $this->assertContext('OM', 'geoip');
        Http::assertNothingSent();
    }

    public function test_real_local_provider_is_safe_when_switched_off_missing_or_not_a_database(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
        $absent = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tomor-missing-'.Str::uuid().'.mmdb';
        foreach ([['off', __FILE__], ['direct', ''], ['direct', $absent], ['direct', __FILE__]] as [$source, $path]) {
            config(['storefront_country.geoip_source' => $source, 'storefront_country.geoip_database' => $path]);
            $this->get('/?country=OM')->assertOk()->assertSessionMissing(self::CHOICE);
            $this->assertContext('OM', 'url');
            $this->get('/')->assertOk()->assertSessionMissing(self::CHOICE);
            $this->assertContext('AE', 'default');
        }
        Http::assertNothingSent();
    }

    public function test_contextual_reads_are_private_and_bounded_no_country_data_is_attached_to_other_routes(): void
    {
        $reads = 0;
        DB::listen(function (QueryExecuted $q) use (&$reads) {
            if (preg_match('/\b(?:from|join)\s+["\x60\[]?countries\b/i', $q->sql)) { $reads++; }
        });
        $slug = Product::where('slug', 'amber-candle')->firstOrFail()->slug;
        $category = route('categories.show', \App\Models\Category::active()->firstOrFail(), false);
        foreach (['/', '/products', $category, '/search?q=amber', "/products/$slug", "/products/$slug/quick-view", '/contact', '/pages/about'] as $uri) {
            $before = $reads;
            $r = $this->get($uri.(str_contains($uri, '?') ? '&' : '?').'country=QA')->assertOk()->assertSessionMissing(self::CHOICE);
            $this->assertContext('QA', 'url');
            $this->assertLessThanOrEqual(1, $reads - $before, $uri);
            $this->assertTrue($r->headers->hasCacheControlDirective('private'), $uri);
            $this->assertTrue($r->headers->hasCacheControlDirective('no-store'), $uri);
        }
        $before = $reads;
        foreach (['/cart', '/checkout', '/search/suggestions?q=amber', '/admin/login', '/language/fr', '/robots.txt', '/sitemap.xml', '/up'] as $uri) {
            $r = $this->get($uri.(str_contains($uri, '?') ? '&' : '?').'country=OM');
            $this->assertLessThan(400, $r->getStatusCode(), $uri);
            $this->assertNoContext();
        }
        $this->assertSame($before, $reads);
        // Inspect route composition without ever running a real callback, order or payment mutation.
        $middleware = fn ($route) => app('router')->gatherRouteMiddleware(Route::getRoutes()->getByName($route));
        $countryOnly = array_diff($middleware('home'), $middleware('robots'));
        $this->assertNotEmpty($countryOnly);
        foreach (['cart.store', 'checkout.store', 'order.success', 'payments.myfatoorah.callback', 'payments.myfatoorah.webhook',
            'payments.bnpl.webhook', 'payments.bnpl.return', 'admin.password.request', 'meta.product-view'] as $route) {
            $this->assertSame([], array_values(array_intersect($countryOnly, $middleware($route))), $route);
        }
        Http::assertNothingSent();
    }
}
