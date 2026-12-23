<?php

namespace Tests\Feature;

use Tests\TestCase;

class StorefrontMarketPreflightTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'app.multi_country' => true, 'storefront_country.geoip_source' => 'off', 'storefront_country.cloudflare_edges' => []]);
    }

    public function test_safe_defaults_are_allowed_unless_an_operator_requires_a_feature(): void
    {
        $this->artisan('storefront:market-preflight')->expectsOutputToContain('NOT configured to use Redis')->assertSuccessful();
        $this->artisan('storefront:market-preflight --require-redis')->assertFailed();
        $this->artisan('storefront:market-preflight --require-auto-country')->assertFailed();
    }

    public function test_configured_edge_is_not_reported_as_verified_ingress(): void
    {
        config(['storefront_country.cloudflare_edges' => ['1.1.1.0/24']]);
        $this->artisan('storefront:market-preflight --require-auto-country')->expectsOutputToContain('origin authentication NOT verified')->assertSuccessful();
        config(['app.multi_country' => false]);
        $this->artisan('storefront:market-preflight --require-auto-country')->assertFailed();
    }

    public function test_missing_or_invalid_local_database_and_invalid_edges_fail_even_without_strict_options(): void
    {
        config(['storefront_country.geoip_source' => 'direct', 'storefront_country.geoip_database' => null]);
        $this->artisan('storefront:market-preflight')->expectsOutputToContain('missing, invalid')->assertFailed();
        config(['storefront_country.geoip_source' => 'off', 'storefront_country.cloudflare_edges' => ['127.0.0.1']]);
        $this->artisan('storefront:market-preflight')->expectsOutputToContain('invalid edge list')->assertFailed();
    }

    public function test_misconfigured_redis_is_identified_without_connecting_to_it(): void
    {
        config(['cache.default' => 'redis', 'database.redis.client' => 'unknown']);
        $this->artisan('storefront:market-preflight --require-redis')->expectsOutputToContain('client or connection configuration is missing')->assertFailed();
    }
}
