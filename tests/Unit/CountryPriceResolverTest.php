<?php

namespace Tests\Unit;

use App\Models\Country;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\CountryPriceResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Pivot;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CountryPriceResolverTest extends TestCase
{
    private function country(string $code, mixed $rate = null, bool $active = true): Country
    {
        return (new Country)->setRawAttributes(['code' => $code, 'currency' => [
            'AE' => 'AED', 'QA' => 'QAR', 'OM' => 'OMR',
        ][$code] ?? 'UNKNOWN', 'exchange_rate' => $rate, 'is_active' => $active]);
    }

    private function item(mixed $price, mixed $promo = null, bool $variant = false): Product|ProductVariant
    {
        $item = $variant ? new ProductVariant : new Product;
        return $item->setRawAttributes(['price' => $price, 'promo_price' => $promo, 'stock' => 17])
            ->setRelation('countryPrices', new Collection);
    }

    private function local(Product|ProductVariant $item, Country $country, mixed $price, mixed $promo = null): void
    {
        $row = clone $country;
        $row->setRelation('pivot', (new Pivot)->setRawAttributes(['price' => $price, 'promo_price' => $promo]));
        $item->getRelation('countryPrices')->push($row);
    }

    public function test_base_and_local_offers_are_independent_for_parent_and_variant(): void
    {
        $resolver = new CountryPriceResolver;
        $ae = $this->country('AE', '100');
        $qa = $this->country('QA', '2');
        $om = $this->country('OM', null, false);
        $parent = $this->item('120.00', '110.00');
        $variant = $this->item('50.00', '45.00', true)->setRelation('product', $parent);
        $this->local($parent, $ae, '0.001');
        $this->local($parent, $qa, '130.500'); // Intentional lack of a local promotion.
        $this->local($parent, $om, '16.001', '15.750');
        $this->local($variant, $om, '7.500', '7.000');
        $original = $parent->getAttributes();

        $this->assertFalse(config('app.multi_country'));
        $this->assertSame(['available' => true, 'currency' => 'AED', 'price' => '120.00',
            'promo_price' => '110.00', 'source' => 'base'], $resolver->resolve($parent, $ae));
        $this->assertSame(['available' => true, 'currency' => 'QAR', 'price' => '130.50',
            'promo_price' => null, 'source' => 'local'], $resolver->resolve($parent, $qa));
        $this->assertSame(['available' => true, 'currency' => 'OMR', 'price' => '16.001',
            'promo_price' => '15.750', 'source' => 'local'], $resolver->resolve($parent, $om));
        $this->assertSame('7.000', $resolver->resolve($variant, $om)['promo_price']);
        $this->assertSame(['available' => true, 'currency' => 'QAR', 'price' => '100.00',
            'promo_price' => '90.00', 'source' => 'converted'], $resolver->resolve($variant, $qa));
        $this->assertSame('45.00', $variant->current_price);
        $this->assertSame($original, $parent->getAttributes());
        $this->assertSame(17, $variant->stock);
    }

    public function test_missing_from_scoped_eager_load_checks_storage_before_using_fallback(): void
    {
        $resolver = new CountryPriceResolver;
        $target = $this->country('QA', '2.0');
        $row = clone $target;
        $row->setRelation('pivot', (new Pivot)->setRawAttributes(['price' => '21.50', 'promo_price' => '0.00']));
        $relation = \Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);
        $relation->shouldReceive('wherePivot')->once()->with('country_code', 'QA')->andReturnSelf();
        $relation->shouldReceive('first')->once()->andReturn($row);
        $item = new class extends Product {
            public \Illuminate\Database\Eloquent\Relations\BelongsToMany $fixture;

            public function countryPrices(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
            {
                return $this->fixture;
            }
        };
        $item->fixture = $relation;
        $item->exists = true;
        $item->setRawAttributes(['price' => '20.00', 'promo_price' => '0.00']);
        $item->setRelation('countryPrices', new Collection([$this->country('OM')]));
        $this->assertSame(['available' => true, 'currency' => 'QAR', 'price' => '21.50',
            'promo_price' => '0.00', 'source' => 'local'], $resolver->resolve($item, $target));
        $this->assertSame($item->current_price, $resolver->resolve($item, $this->country('AE'))['promo_price']);
    }

    #[DataProvider('conversionCases')]
    public function test_conversion_has_exact_currency_rounding(string $code, mixed $rate, string $base, ?string $promo,
        ?string $expectedPrice, ?string $expectedPromo): void
    {
        $resolved = (new CountryPriceResolver)->resolve($this->item($base, $promo), $this->country($code, $rate));
        $this->assertSame($expectedPrice !== null, $resolved['available']);
        $this->assertSame($expectedPrice === null ? 'unavailable' : 'converted', $resolved['source']);
        $this->assertSame($expectedPrice, $resolved['price']);
        $this->assertSame($expectedPromo, $resolved['promo_price']);
    }

    public static function conversionCases(): iterable
    {
        yield 'qatari exact half' => ['QA', '1.00500000', '3.00', '1.00', '3.02', '1.01'];
        yield 'omani exact half' => ['OM', '0.11250000', '1.00', '0.50', '0.113', '0.056'];
        yield 'rounded equal loses discount' => ['QA', '0.1', '10.00', '9.99', '1.00', null];
        yield 'free item explicitly allowed' => ['OM', '0.1', '0.00', null, '0.000', null];
        yield 'free promotion explicitly allowed' => ['QA', '1.00', '10.00', '0.00', '10.00', '0.00'];
        yield 'minimum valid rate' => ['QA', 1e-8, '1000000.00', null, '0.01', null];
        yield 'positive price cannot round to free' => ['OM', '0.00000001', '1.00', null, null, null];
        yield 'positive promotion cannot round to free' => ['QA', '0.1', '2.00', '0.01', null, null];
        yield 'exact maximum amount' => ['QA', '1.0', '9999999999.99', null, '9999999999.99', null];
        yield 'overflow after rounding' => ['QA', '1.00000001', '9999999999.99', null, null, null];
        foreach ([null, '', '0', '-1.0', 'NaN', '0.123456789', '100000000.00000000'] as $i => $invalid) {
            yield "missing or invalid rate $i" => ['QA', $invalid, '100.00', null, null, null];
        }
    }

    public function test_invalid_local_rows_do_not_covertly_use_aed_or_other_countries(): void
    {
        $resolver = new CountryPriceResolver;
        $target = $this->country('QA', '2');
        foreach ([['10.001', null], ['-1', null], [null, '3.00'], ['4.00', '4.00'],
            ['4.00', '5'], ['4.00', '-1.0'], ['10000000000', null]] as [$regular, $promo]) {
            $item = $this->item('20.00', '10.00');
            $this->local($item, $target, $regular, $promo);
            $this->assertSame(['available' => false, 'currency' => 'QAR', 'price' => null,
                'promo_price' => null, 'source' => 'unavailable'], $resolver->resolve($item, $target));
        }
        $this->assertFalse($resolver->resolve($this->item('5', '2'), $this->country('SA'))['available']);
        $target->currency = 'AED';
        $this->assertFalse($resolver->resolve($this->item('5', '2'), $target)['available']);
    }
}