<?php

namespace App\Http\Controllers;

use App\Models\Setting;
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
