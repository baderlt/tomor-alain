<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\Product;
use App\Services\Storefront\MarketPreview;
use App\Support\MarketLinks;
use App\Support\StorefrontCache;
use App\Services\ImageService;
use App\Services\ProductSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SearchController extends Controller
{
    public function suggestions(Request $request, ProductSearchService $search): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $normalized = Str::lower(Str::squish($validated['q']));
        if ($market = $request->attributes->get('market_preview_context')) {
            $rank = fn () => $search->suggestionQuery($normalized)->availableIn($market['code'])->reorder()
                ->orderByRaw('CASE WHEN sku = ? THEN 0 WHEN sku LIKE ? THEN 1 ELSE 2 END', [$normalized, $normalized.'%'])
                ->orderBy('id')->limit(8)->pluck('products.id')->all();
            $ids = $market['code'] ? Cache::remember(StorefrontCache::previewKey('suggestions', $market['code'], app()->getLocale(), $normalized),
                now()->addMinutes(2), $rank) : $rank();
            $products = Product::active()->availableIn($market['code'])->forCards()->whereKey($ids)->get()->keyBy('id');
            $offers = MarketPreview::offers($products);
            $items = collect($ids)->map(fn ($id) => $products->get($id))->filter()->map(function ($product) use ($offers) {
                $offer = $offers[$product->id] ?? [];
                $available = (bool) ($offer['available'] ?? false);
                $inStock = $available && $offer['in_stock'];

                return [
                    'name' => $product->localized('name'), 'url' => MarketLinks::route('products.show', $product),
                    'image' => $product->primaryImage ? app(ImageService::class)->url($product->primaryImage->path, 160) : null,
                    'category' => $product->category?->localized('name'),
                    'price' => $available ? (($offer['from'] ? __('store-market.from').' ' : '').$offer['current_price'].' '.$offer['currency'])
                        : __('store-market.unavailable'),
                    'status' => ! $available ? __('store-market.unavailable') : ($inStock ? __('store.in_stock') : __('store.out_of_stock')),
                    'in_stock' => $inStock,
                ];
            })->values()->all();

            return response()->json(['items' => $items]);
        }
        $items = Cache::remember('store.search.'.app()->getLocale().'.'.hash('sha256', $normalized), now()->addMinutes(2), function () use ($search, $normalized) {
            return $search->suggestionQuery($normalized)->limit(8)->get()->map(fn ($product) => [
                'name' => $product->localized('name'),
                'url' => route('products.show', $product),
                'image' => $product->primaryImage ? app(ImageService::class)->url($product->primaryImage->path, 160) : null,
                'category' => $product->category?->localized('name'),
                'price' => number_format((float) $product->current_price, 2).' '.(Setting::valueOf('currency', 'MAD')),
                'status' => $product->in_stock ? __('store.in_stock') : __('store.out_of_stock'),
                'in_stock' => $product->in_stock,
            ])->values()->all();
        });

        return response()->json(['items' => $items]);
    }
}
