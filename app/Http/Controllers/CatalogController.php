<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Services\MetaEventData;
use App\Services\MetaTracking;
use App\Services\ProductSearchService;
use App\Services\Storefront\MarketPreview;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class CatalogController extends Controller
{
    private const BEST_SELLERS_LIMIT = 8;

    public function index(): View
    {
        $categories = Category::active()->orderBy('sort_order')->get();
        $country = request()->attributes->get('market_preview_context')['code'] ?? null;
        $catalogProducts = $this->withListingDescriptions(Product::query()->active()->availableIn($country)->forCards()->with('quickAddVariant'))
            ->latest()
            ->get();
        $bestSellers = $this->bestSellers();
        if (request()->attributes->has('market_preview_context')) {
            MarketPreview::offers($catalogProducts->concat($bestSellers)->unique('id'));
        }
        $productsByCategory = $catalogProducts->groupBy('category_id');
        $categorySections = $categories
            ->map(fn (Category $category) => [
                'category' => $category,
                'products' => $productsByCategory->get($category->id, collect()),
            ])
            ->filter(fn (array $section) => $section['products']->isNotEmpty())
            ->values();

        return view('store.products.index', [
            'products' => null,
            'categorySections' => $categorySections,
            'categories' => $categories,
            'category' => null,
            'isSearchPage' => false,
            'bestSellers' => $bestSellers,
        ] + MarketPreview::viewData(request()));
    }

    public function search(Request $request, ProductSearchService $search): View
    {
        $market = $request->attributes->get('market_preview_context');
        $scale = ($market['currency'] ?? null) === 'OMR' ? 3 : 2;
        $amountRules = ['nullable', 'numeric', 'regex:/^\\d{1,10}(?:\\.\\d{1,'.$scale.'})?$/D'];
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', 'string', 'max:190'],
            'sort' => ['nullable', 'in:price_asc,price_desc,newest'],
        ] + ($market ? ['price_min' => $amountRules, 'price_max' => $request->filled('price_min')
            ? [...$amountRules, 'gte:price_min'] : $amountRules] : []));

        if ($market && (! $market['country'] || ! $market['base_aed'])) {
            $products = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 12, options: ['path' => $request->url()]);
        } elseif ($market) {
            $products = $search->marketSearch($validated, $market['country'])->withQueryString();
        } else {
            $products = $search->applySort(
                $this->withListingDescriptions($search->storefrontQuery($validated)->with('quickAddVariant')),
                $validated['sort'] ?? null
            )->paginate(12)->withQueryString();
        }
        MarketPreview::offers($products->getCollection());

        return view('store.products.index', [
            'products' => $products,
            'categories' => Category::active()->orderBy('sort_order')->get(),
            'category' => null,
            'isSearchPage' => true,
            'bestSellers' => collect(),
            'categorySections' => collect(),
        ] + MarketPreview::viewData(request()));
    }

    public function category(Request $request, Category $category): View
    {
        abort_unless($category->is_active, 404);
        $country = $request->attributes->get('market_preview_context')['code'] ?? null;
        $products = $this->withListingDescriptions($category->products()->active()->availableIn($country)->forCards()->with('quickAddVariant'))
            ->latest()
            ->paginate(12)
            ->withQueryString();
        $bestSellers = $this->bestSellers();
        if (request()->attributes->has('market_preview_context')) {
            MarketPreview::offers($products->getCollection()->concat($bestSellers)->unique('id'));
        }

        return view('store.products.index', [
            'products' => $products,
            'categories' => Category::active()->orderBy('sort_order')->get(),
            'category' => $category,
            'isSearchPage' => false,
            'bestSellers' => $bestSellers,
            'categorySections' => collect(),
        ] + MarketPreview::viewData(request()));
    }

    public function show(Product $product): View
    {
        $country = request()->attributes->get('market_preview_context')['code'] ?? null;
        abort_unless($product->is_active && $product->isAvailableIn($country), 404);
        $product->load(['category', 'images', 'activeVariants']);
        $related = Product::active()->availableIn($country)->where('category_id', $product->category_id)->whereKeyNot($product->id)
            ->forCards()->take(4)->get();

        MarketPreview::offers(collect([$product])->concat($related));
        if (! request()->attributes->has('market_preview_context')) {
            app(MetaTracking::class)->record('ViewContent', fn () => app(MetaEventData::class)->displayedProduct($product));
        }

        return view('store.products.show', compact('product', 'related') + MarketPreview::viewData(request()));
    }

    public function quickView(Product $product): View
    {
        $country = request()->attributes->get('market_preview_context')['code'] ?? null;
        abort_unless($product->is_active && $product->isAvailableIn($country), 404);
        $product->load(['category', 'images', 'activeVariants']);
        MarketPreview::offers([$product]);
        $market = MarketPreview::viewData(request());
        $currency = $market === [] ? Setting::valueOf('currency', 'MAD') : $market['marketCurrency'];

        return view('partials.product-quick-view-content', compact('product', 'currency') + $market + [
            'storefrontPaymentMethods' => app(\App\Services\StorefrontPaymentMethods::class)->quickPopup(
                $market === [] ? null : app(\App\Services\StorefrontPaymentMethods::class)->market($market)
            ),
        ]);
    }

    private function withListingDescriptions(Builder|Relation $query): Builder|Relation
    {
        return $query->addSelect([
            'products.description_ar',
            'products.description_fr',
            'products.description_en',
        ]);
    }

    private function bestSellers(): Collection
    {
        if ($market = request()->attributes->get('market_preview_context')) {
            $country = $market['code'];
            $ranking = fn () => OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereIn('order_items.product_id', Product::active()->availableIn($country)->select('id'))
                ->where('orders.status', '!=', 'cancelled')
                ->groupBy('order_items.product_id')->orderByRaw('SUM(order_items.quantity) DESC')
                ->orderByDesc('order_items.product_id')->limit(self::BEST_SELLERS_LIMIT)->pluck('order_items.product_id')->all();
            $ids = $market['code'] ? Cache::remember(StorefrontCache::previewKey('best-sellers', $market['code'], app()->getLocale()),
                now()->addMinutes(5), $ranking) : $ranking();
            $cards = Product::query()->active()->availableIn($country)->forCards()->whereKey($ids)->get()->keyBy('id');

            return collect($ids)->map(fn ($id) => $cards->get($id))->filter()->values();
        }
        return Cache::remember(StorefrontCache::BEST_SELLERS_KEY, now()->addMinutes(5), function () {
            $sales = OrderItem::query()
                ->select('order_items.product_id')
                ->selectRaw('SUM(order_items.quantity) AS sold_quantity')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereNotNull('order_items.product_id')
                ->where('orders.status', '!=', 'cancelled')
                ->groupBy('order_items.product_id');

            return Product::query()
                ->joinSub($sales, 'product_sales', fn ($join) => $join->on('product_sales.product_id', '=', 'products.id'))
                ->active()
                ->forCards()
                ->addSelect('product_sales.sold_quantity')
                ->orderByDesc('product_sales.sold_quantity')
                ->orderByDesc('products.id')
                ->limit(self::BEST_SELLERS_LIMIT)
                ->get();
        });
    }
}
