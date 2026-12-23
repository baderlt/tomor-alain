<?php

namespace App\Console\Commands;

use App\Services\Storefront\LocalGeoIpCountryHint;
use Illuminate\Console\Command;

final class StorefrontMarketPreflight extends Command
{
    protected $signature = 'storefront:market-preflight
        {--require-redis : Fail unless the effective cache configuration uses a locally available Redis client}
        {--require-auto-country : Fail unless an automatic country source is configured for the enabled country feature}';

    protected $description = 'Check the effective local cache and country configuration without opening network connections or changing data.';

    public function handle(LocalGeoIpCountryHint $geo): int
    {
        $failed = false;
        $store = config('cache.default');
        $driver = is_string($store) ? config("cache.stores.{$store}.driver") : null;
        if ($driver === 'redis') {
            $client = config('database.redis.client');
            $clientReady = match ($client) {
                'phpredis' => extension_loaded('redis'),
                'predis' => class_exists(\Predis\Client::class),
                default => false,
            };
            $connection = config("cache.stores.{$store}.connection", 'default');
            $defined = is_string($connection) && $connection !== '' && (
                config()->has('database.redis.'.$connection) || config()->has('database.redis.clusters.'.$connection)
            );
            $redisReady = $clientReady && $defined;
            $this->line($redisReady ? 'Cache: Redis configured; connectivity NOT tested.' : 'Cache: Redis selected, but client or connection configuration is missing.');
            $failed = ! $redisReady;
        } else {
            $label = in_array($driver, ['file', 'database', 'array'], true) ? $driver : 'non-Redis or undefined';
            $this->line('Cache: '.$label.'; this runtime is NOT configured to use Redis.');
            $failed = (bool) $this->option('require-redis');
        }

        $mode = config('storefront_country.geoip_source', 'off');
        $geoReady = false;
        if (in_array($mode, ['direct', 'ingress'], true)) {
            $geoReady = $geo->hasUsableDatabase();
            $this->line($geoReady ? 'GeoLite: local GeoLite2-Country metadata verified; visitor IP path NOT tested.' : 'GeoLite: missing, invalid, public or unreadable Country database, or reader unavailable.');
            $failed = $failed || ! $geoReady;
        } elseif ($mode === 'off') {
            $this->line('GeoLite: off.');
        } else {
            $this->error('GeoLite: unrecognized source. Use off, direct or ingress.');
            $failed = true;
        }

        $edges = config('storefront_country.cloudflare_edges', []);
        $edgeReady = is_array($edges) && $edges !== [];
        if (! is_array($edges) || ($edgeReady && ! collect($edges)->every(fn ($item) => $this->publicEdge($item)))) {
            $edgeReady = false;
            $failed = true;
            $this->error('Cloudflare: invalid edge list.');
        } else {
            $this->line($edgeReady ? 'Cloudflare: edge list configured; ownership and origin authentication NOT verified.' : 'Cloudflare: not configured.');
        }
        $enabled = config('app.multi_country') === true;
        if (! $enabled) {
            $this->line('Country feature: disabled.');
        }
        if (! $geoReady && ! $edgeReady) {
            $this->line('No automatic IP source. Without a manual choice or eligible hint, the active UAE market is the fallback.');
        }
        if ($this->option('require-auto-country') && (! $enabled || (! $geoReady && ! $edgeReady))) {
            $failed = true;
        }
        $this->line('Configuration inspection only: no lookup for a real visitor, Redis request, or database write.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function publicEdge(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        [$ip, $bits] = array_pad(explode('/', trim($value), 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        return $bits === null || (preg_match('/^[1-9][0-9]{0,2}$/D', $bits) === 1 && (int) $bits <= (str_contains($ip, ':') ? 128 : 32));
    }
}
