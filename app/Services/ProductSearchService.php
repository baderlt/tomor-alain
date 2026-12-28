<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Country;
use App\Services\Storefront\CatalogOffers;
use Brick\Math\BigDecimal;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ProductSearchService
{
    public function storefrontQuery(array $filters = []): Builder
    {
        return $this->baseQuery($filters)
            ->active()
            ->forCards();
    }

    public function adminQuery(array $filters = []): Builder
    {
        return $this->baseQuery($filters)
            ->with(['category', 'primaryImage'])
            ->withCount('variants');
    }

    public function suggestionQuery(string $term): Builder
    {
        $term = trim(Str::squish($term));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        return Product::query()
            ->active()
            ->where(fn (Builder $query) => $query
                ->where('sku', 'like', $like)
                ->orWhere('name_ar', 'like', $like)
                ->orWhere('name_fr', 'like', $like)
                ->orWhere('name_en', 'like', $like))
            ->orderByRaw('CASE WHEN sku = ? THEN 0 WHEN sku LIKE ? THEN 1 ELSE 2 END', [$term, $term.'%'])
            ->forCards();
    }

    private function baseQuery(array $filters): Builder
    {
        return Product::query()
            ->when($this->filled($filters, 'q'), fn (Builder $query) => $this->applySearch($query, (string) $filters['q']))
            ->when($this->filled($filters, 'category'), function (Builder $query) use ($filters) {
                $category = $filters['category'];
                $query->whereHas('category', fn (Builder $categoryQuery) => $categoryQuery
                    ->where('slug', $category)
                    ->orWhereKey($category));
            })
            ->when($this->filled($filters, 'category_id'), fn (Builder $query) => $query->where('category_id', $filters['category_id']))
            ->when($this->filled($filters, 'status'), fn (Builder $query) => $query->where('is_active', $filters['status'] === 'active'))
            ->when($this->filled($filters, 'featured'), fn (Builder $query) => $query->where('is_featured', $filters['featured'] === 'featured'))
            ->when($this->filled($filters, 'stock_status'), fn (Builder $query) => $this->applyStockFilter($query, (string) $filters['stock_status']))
            ->when($this->filled($filters, 'price_min'), fn (Builder $query) => $query->where('price', '>=', (float) $filters['price_min']))
            ->when($this->filled($filters, 'price_max'), fn (Builder $query) => $query->where('price', '<=', (float) $filters['price_max']));
    }

    public function applySort(Builder $query, ?string $sort): Builder
    {
        return match ($sort) {
            'oldest' => $query->oldest(),
            'price_asc' => $query->orderBy('price')->orderByDesc('id'),
            'price_desc' => $query->orderByDesc('price')->orderByDesc('id'),
            'stock_asc' => $query->orderBy('stock')->orderByDesc('id'),
            'stock_desc' => $query->orderByDesc('stock')->orderByDesc('id'),
            'name_asc' => $query->orderBy('name_en')->orderByDesc('id'),
            'name_desc' => $query->orderByDesc('name_en')->orderByDesc('id'),
            default => $query->latest(),
        };
    }

    /**
     * Usual browsing paginates in SQL. Price-dependent queries inspect only the narrowed search's
     * scalar columns in bounded batches; no binary-float SQL conversion or page-local sorting.
     * Keep only the best (page * pageSize) IDs, then hydrate full cards for the visible page.
     */
    public function marketSearch(array $filters, Country $country): LengthAwarePaginator
    {
        $base = $this->baseQuery(Arr::only($filters, ['q', 'category']))->active()->availableIn($country->code);
        $perPage = 12;
        $page = filter_var($filters['page'] ?? Paginator::resolveCurrentPage(), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $perPage)]]) ?: 1;
        $sort = $filters['sort'] ?? 'newest';
        $scale = $country->currency === 'OMR' ? 3 : 2;
        $bound = static function (mixed $value, string $key) use ($scale): ?BigDecimal {
            if ($value === null || $value === '') {
                return null;
            }
            if ((! is_string($value) && ! is_int($value))
                || ! preg_match('/^\d{1,10}(?:\.\d{1,'.$scale.'})?$/D', (string) $value)) {
                throw ValidationException::withMessages([$key => __('validation.numeric', ['attribute' => $key])]);
            }

            return BigDecimal::of((string) $value);
        };
        $min = $bound($filters['price_min'] ?? null, 'price_min');
        $max = $bound($filters['price_max'] ?? null, 'price_max');
        if ($min !== null && $max !== null && $min->isGreaterThan($max)) {
            throw ValidationException::withMessages(['price_max' => __('validation.gte.numeric',
                ['attribute' => 'price_max', 'value' => (string) $min])]);
        }
        $fullCards = static fn (Builder $query) => $query->forCards()->addSelect([
            'products.description_ar', 'products.description_fr', 'products.description_en',
        ]);
        if (! in_array($sort, ['price_asc', 'price_desc'], true) && $min === null && $max === null) {
            return $fullCards($base)->latest()->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page)->withQueryString();
        }

        $offers = app(CatalogOffers::class);
        $maxKeep = $page * $perPage;
        $count = 0;
        $heap = new class($sort) extends \SplPriorityQueue {
            public function __construct(private readonly string $sort) {}

            // Positive means "worse": our max-heap always discards the worst remaining candidate.
            public function compare(mixed $a, mixed $b): int
            {
                $unavailable = $a[0] <=> $b[0];
                $key = strcmp($a[1], $b[1]);

                return $unavailable ?: (($this->sort === 'price_asc' ? $key : -$key) ?: ($b[2] <=> $a[2]));
            }
        };
        $base->select(['id', 'price', 'promo_price', 'is_active', 'stock', 'has_variants', 'created_at'])
            ->chunkById(240, function ($chunk) use ($offers, $country, $min, $max, $sort, $heap, $maxKeep, &$count) {
                $market = $offers->forProducts($chunk, $country);
                foreach ($chunk as $item) {
                    $price = $market[$item->id]['current_price'];
                    if ($min !== null || $max !== null) {
                        if ($price === null || ($min !== null && $min->isGreaterThan($price))
                            || ($max !== null && $max->isLessThan($price))) {
                            continue;
                        }
                    }
                    $count++;
                    $priceSort = in_array($sort, ['price_asc', 'price_desc'], true);
                    // All prices in this market have one fixed scale; strcmp on padded minor units is exact.
                    $key = $priceSort ? str_pad(str_replace('.', '', $price ?? ''), 14, '0', STR_PAD_LEFT)
                        : (string) $item->getRawOriginal('created_at');
                    $heap->insert((int) $item->id, [(int) ($priceSort && $price === null), $key, (int) $item->id]);
                    if ($heap->count() > $maxKeep) {
                        $heap->extract();
                    }
                }
            });
        $offset = ($page - 1) * $perPage;
        $ids = [];
        while ($heap->count() > $offset) {
            $ids[] = $heap->extract();
        }
        $ids = array_reverse($ids);
        $cards = $ids ? $fullCards(Product::query()->active()->availableIn($country->code)->whereIntegerInRaw('id', $ids))->get()->keyBy('id') : collect();

        return (new LengthAwarePaginator(collect($ids)->map(fn ($id) => $cards->get($id))->filter()->values(),
            $count, $perPage, $page, ['path' => Paginator::resolveCurrentPath()]))->withQueryString();
    }

    private function applySearch(Builder $query, string $term): Builder
    {
        $term = trim(Str::squish($term));
        if ($term === '') {
            return $query;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        return $query->where(function (Builder $query) use ($like) {
            $query
                ->where('name_ar', 'like', $like)
                ->orWhere('name_fr', 'like', $like)
                ->orWhere('name_en', 'like', $like)
                ->orWhere('description_ar', 'like', $like)
                ->orWhere('description_fr', 'like', $like)
                ->orWhere('description_en', 'like', $like)
                ->orWhere('sku', 'like', $like)
                ->orWhereHas('category', function (Builder $categoryQuery) use ($like) {
                    $categoryQuery
                        ->where('name_ar', 'like', $like)
                        ->orWhere('name_fr', 'like', $like)
                        ->orWhere('name_en', 'like', $like)
                        ->orWhere('slug', 'like', $like);
                });
        });
    }

    private function applyStockFilter(Builder $query, string $status): Builder
    {
        return match ($status) {
            'in_stock' => $query->where(function (Builder $query) {
                $query->where(fn (Builder $base) => $base->where('has_variants', false)->where('stock', '>', 0))
                    ->orWhere(fn (Builder $variants) => $variants->where('has_variants', true)->whereHas('activeVariants', fn (Builder $variant) => $variant->where('stock', '>', 0)));
            }),
            'low_stock' => $query->where(function (Builder $query) {
                $query->where(fn (Builder $base) => $base->where('has_variants', false)->whereBetween('stock', [1, 5]))
                    ->orWhere(fn (Builder $variants) => $variants->where('has_variants', true)->whereHas('activeVariants', fn (Builder $variant) => $variant->whereBetween('stock', [1, 5])));
            }),
            'out_of_stock' => $query->where(function (Builder $query) {
                $query->where(fn (Builder $base) => $base->where('has_variants', false)->where('stock', '<=', 0))
                    ->orWhere(fn (Builder $variants) => $variants->where('has_variants', true)->whereDoesntHave('activeVariants', fn (Builder $variant) => $variant->where('stock', '>', 0)));
            }),
            default => $query,
        };
    }

    private function filled(array $filters, string $key): bool
    {
        return array_key_exists($key, $filters) && $filters[$key] !== null && $filters[$key] !== '';
    }
}
