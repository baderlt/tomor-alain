<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use Illuminate\Http\Response;

class SeoController extends Controller
{
    public function sitemap(): Response
    {
        $country = request()->attributes->get('market_preview_context')['code'] ?? null;

        return response()->view('seo.sitemap', [
            'products' => Product::active()->availableIn($country)->select('slug', 'updated_at')->get(),
            'categories' => Category::active()->select('slug', 'updated_at')->get(),
            'pages' => Page::where('is_active', true)->select('slug', 'updated_at')->get(),
        ])->header('Content-Type', 'application/xml');
    }

    public function robots(): Response
    {
        if (! config('app.allow_indexing')) {
            return response("User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain']);
        }

        return response("User-agent: *\nAllow: /\nDisallow: /admin\nSitemap: ".route('sitemap')."\n", 200, ['Content-Type' => 'text/plain']);
    }
}
