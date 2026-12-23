<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\CountryPriceEdits;
use App\Support\StorefrontCache;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CountryPreviewCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'session.driver' => 'array']);
        $this->seed(DatabaseSeeder::class);
    }

    private function key(string $market = 'QA', string $locale = 'en', string $input = 'term', string $kind = 'suggestions'): string
    {
        return StorefrontCache::previewKey($kind, $market, $locale, $input);
    }

    public function test_neutral_ids_are_isolated_and_a_late_producer_cannot_revive_a_stale_namespace(): void
    {
        $product = Product::firstOrFail();
        $old = $this->key();
        $oman = $this->key('OM');
        $this->assertCount(4, array_unique([$old, $oman, $this->key('QA', 'ar'), $this->key('QA', 'en', 'another')]));
        Cache::put($old, [10], 120);
        Cache::put($oman, [20], 120);

        $apply = static function () use ($product) {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            app(CountryPriceEdits::class)->apply($locked, ['QA' => ['price' => '15.20']], 'country_prices');
        };
        DB::beginTransaction();
        try {
            $apply();
            $this->assertSame($old, $this->key());
        } finally {
            DB::rollBack();
        }
        $this->assertSame($old, $this->key());
        DB::transaction($apply);
        $now = $this->key();
        $this->assertNotSame($old, $now);
        Cache::put($old, ['late'], 120);
        $this->assertNull(Cache::get($now));
        $this->assertSame([20], Cache::get($this->key('OM')));
        $this->assertSame($oman, $this->key('OM'));
    }

    public function test_catalog_market_and_ranking_generation_changes_are_independent(): void
    {
        $qatar = $this->key();
        $oman = $this->key('OM');
        Country::findOrFail('OM')->update(['exchange_rate' => '0.101', 'is_active' => true]);
        $this->assertSame($qatar, $this->key());
        $this->assertNotSame($oman, $this->key('OM'));

        $rank = $this->key('QA', 'en', '', 'best-sellers');
        StorefrontCache::previewRankingChanged();
        $this->assertNotSame($rank, $this->key('QA', 'en', '', 'best-sellers'));
        $this->assertSame($qatar, $this->key());

        ProductVariant::firstOrFail()->increment('stock');
        $this->assertNotSame($qatar, $this->key());
        $beforeTitle = $this->key();
        Product::firstOrFail()->update(['name_en' => 'Revised synthetic title']);
        $this->assertNotSame($beforeTitle, $this->key());
    }
}
