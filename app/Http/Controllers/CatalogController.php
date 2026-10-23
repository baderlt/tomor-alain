<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Services\MetaEventData;
use App\Services\MetaTracking;
use App\Services\ProductSearchService;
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
        $catalogProducts = $this->withListingDescriptions(Product::query()->active()->forCards()->with('quickAddVariant'))
            ->latest()
            ->get();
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
            'bestSellers' => $this->bestSellers(),
        ]);
    }

    public function search(Request $request, ProductSearchService $search): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', 'string', 'max:190'],
            'sort' => ['nullable', 'in:price_asc,price_desc,newest'],
        ]);

        $products = $search->applySort(
            $this->withListingDescriptions($search->storefrontQuery($validated)->with('quickAddVariant')),
            $validated['sort'] ?? null
        )->paginate(12)->withQueryString();

        return view('store.products.index', [
            'products' => $products,
            'categories' => Category::active()->orderBy('sort_order')->get(),
            'category' => null,
            'isSearchPage' => true,
            'bestSellers' => collect(),
            'categorySections' => collect(),
        ]);
    }

    public function category(Request $request, Category $category): View
    {
        abort_unless($category->is_active, 404);
        $products = $this->withListingDescriptions($category->products()->active()->forCards()->with('quickAddVariant'))
            ->latest()
            ->paginate(12)
            ->withQueryString();

        return view('store.products.index', [
            'products' => $products,
            'categories' => Category::active()->orderBy('sort_order')->get(),
            'category' => $category,
            'isSearchPage' => false,
            'bestSellers' => $this->bestSellers(),
            'categorySections' => collect(),
        ]);
    }

    public function show(Product $product): View
    {
        abort_unless($product->is_active, 404);
        $product->load(['category', 'images', 'activeVariants']);
        $related = Product::active()->where('category_id', $product->category_id)->whereKeyNot($product->id)
            ->forCards()->take(4)->get();

        app(MetaTracking::class)->record('ViewContent', fn () => app(MetaEventData::class)->displayedProduct($product));

        return view('store.products.show', compact('product', 'related'));
    }

    public function quickView(Product $product): View
    {
        abort_unless($product->is_active, 404);
        $product->load(['category', 'images', 'activeVariants']);
        $currency = Setting::valueOf('currency', 'MAD');

        return view('partials.product-quick-view-content', compact('product', 'currency') + [
            'storefrontPaymentMethods' => app(\App\Services\StorefrontPaymentMethods::class)->quickPopup(),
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
