<?php

namespace App\Http\Controllers;

use App\Models\Banner;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\Product;
use App\Services\Storefront\MarketPreview;
use App\Support\StorefrontCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function __invoke(): View
    {
        if ($market = request()->attributes->get('market_preview_context')) {
            $country = $market['code'];
            $candidates = fn () => Product::active()->availableIn($country)->featured()->latest()->pluck('id')->all();
            $ids = $market['code'] ? Cache::remember(
                StorefrontCache::previewKey('featured', $market['code'], app()->getLocale()), now()->addMinutes(15), $candidates
            ) : $candidates();
            $payload = [
                'banners' => Banner::visible()->where('position', 'home_hero')->orderBy('sort_order')->get(),
                'middleBanners' => Banner::visible()->where('position', 'home_middle')->orderBy('sort_order')->get(),
                'categories' => Category::active()->whereNull('parent_id')->withCount(['products' => fn ($q) => $q->active()->availableIn($country)])->orderBy('sort_order')->take(8)->get(),
                'sections' => HomepageSection::where('is_active', true)->orderBy('sort_order')->get(),
                'featuredProducts' => Product::active()->availableIn($country)->featured()->forCards()->whereKey($ids)->latest()->get(),
            ];
            MarketPreview::offers($payload['featuredProducts']);

            return view('store.home', $payload + MarketPreview::viewData(request()));
        }
        $payload = Cache::remember(StorefrontCache::HOME_KEY, now()->addMinutes(15), fn () => [
            'banners' => Banner::visible()->where('position', 'home_hero')->orderBy('sort_order')->get(),
            'middleBanners' => Banner::visible()->where('position', 'home_middle')->orderBy('sort_order')->get(),
            'categories' => Category::active()->whereNull('parent_id')->withCount(['products' => fn ($q) => $q->active()])->orderBy('sort_order')->take(8)->get(),
            'featuredProducts' => Product::active()->featured()->forCards()->latest()->get(),
            // Temporarily hidden with the New Arrivals section in store.home.
            // 'latestProducts' => Product::active()->forCards()->latest()->take(8)->get(),
            'sections' => HomepageSection::where('is_active', true)->orderBy('sort_order')->get(),
        ]);

        return view('store.home', $payload);
    }
}
