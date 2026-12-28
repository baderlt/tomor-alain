<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductCountryPricesRequest;
use App\Http\Requests\ProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\CountryPriceEdits;
use App\Services\ImageService;
use App\Services\ProductSearchService;
use App\Services\Storefront\MarketPreview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function index(Request $request, ProductSearchService $search): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'status' => ['nullable', 'in:active,inactive'],
            'featured' => ['nullable', 'in:featured,not_featured'],
            'stock_status' => ['nullable', 'in:in_stock,low_stock,out_of_stock'],
            'price_min' => ['nullable', 'numeric', 'min:0'],
            'price_max' => ['nullable', 'numeric', 'min:0'],
            'sort' => ['nullable', 'in:newest,oldest,price_asc,price_desc,stock_asc,stock_desc,name_asc,name_desc'],
        ]);

        return view('admin.products.index', [
            'products' => $search->applySort($search->adminQuery($validated), $validated['sort'] ?? null)->paginate(20)->withQueryString(),
            'categories' => Category::orderBy('name_en')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.products.form', ['product' => new Product, 'categories' => Category::active()->orderBy('name_en')->get(),
            'marketAvailability' => MarketPreview::enabled()]);
    }

    public function store(ProductRequest $request, ImageService $images): RedirectResponse
    {
        $product = $this->persist($request, new Product, $images);

        return redirect()->route('admin.products.edit', $product)->with('success', __('admin.saved'));
    }

    public function edit(Product $product): View
    {
        $prices = fn ($query) => $query->select('countries.code', 'countries.currency');
        $product->load(['images', 'countryPrices' => $prices, 'variants.countryPrices' => $prices]);

        return view('admin.products.form', ['product' => $product, 'categories' => Category::orderBy('name_en')->get(),
            'marketAvailability' => MarketPreview::enabled()]);
    }

    public function update(ProductRequest $request, Product $product, ImageService $images): RedirectResponse
    {
        $this->persist($request, $product, $images);

        return back()->with('success', __('admin.saved'));
    }

    public function updateCountryPrices(ProductCountryPricesRequest $request, Product $product, CountryPriceEdits $prices): RedirectResponse|Response
    {
        $data = $request->validated();
        DB::transaction(function () use ($product, $data, $prices) {
            $current = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            $prices->apply($current, $data['country_prices'] ?? [], 'country_prices');
            $rows = $data['variants'] ?? [];
            $variants = $current->variants()->whereKey(array_column($rows, 'id'))->orderBy('id')
                ->lockForUpdate()->get()->keyBy('id');
            foreach ($rows as $index => $row) {
                if (! $variant = $variants->get($row['id'])) {
                    throw ValidationException::withMessages(["variants.{$index}.id" => __('validation.exists', ['attribute' => 'variant'])]);
                }
                $prices->apply($variant, $row['country_prices'] ?? [], "variants.{$index}.country_prices");
            }
        });

        return $request->expectsJson() ? response()->noContent()
            : redirect()->route('admin.products.edit', $product)->with('success', __('admin.saved'));
    }

    public function destroy(Product $product, ImageService $images): RedirectResponse
    {
        foreach ($product->images as $image) {
            $images->delete($image->path);
        }
        foreach ($product->variants as $variant) {
            $images->delete($variant->image);
        }
        $product->delete();

        return redirect()->route('admin.products.index')->with('success', __('admin.deleted'));
    }

    public function toggle(Product $product): RedirectResponse
    {
        $product->update(['is_active' => ! $product->is_active]);

        return back()->with('success', __('admin.saved'));
    }

    private function persist(ProductRequest $request, Product $product, ImageService $images): Product
    {
        $newProductPaths = [];
        $newVariantPaths = [];
        $obsoletePaths = [];

        try {
            foreach ($request->file('images', []) as $index => $file) {
                $newProductPaths[(int) $index] = $images->store($file, 'products');
            }
            foreach ($request->input('variants', []) as $index => $variantData) {
                if ($file = $request->file("variants.{$index}.image")) {
                    $newVariantPaths[(int) $index] = $images->store($file, 'variants');
                }
            }

            $savedProduct = DB::transaction(function () use ($request, $product, $newProductPaths, $newVariantPaths, &$obsoletePaths) {
                if ($product->exists) {
                    $product = Product::query()->lockForUpdate()->findOrFail($product->getKey());
                }
                $data = $request->safe()->except(['images', 'remove_images', 'primary_image_choice', 'variants', 'variant_groups',
                    'country_prices', 'country_price_form', 'country_price_form_complete', 'country_availability']);
                if (MarketPreview::enabled()) {
                    foreach ($request->validated('country_availability', []) as $code => $available) {
                        $data[Product::MARKET_AVAILABILITY[$code]] = (bool) $available;
                    }
                }
                $data['has_variants'] = $request->boolean('has_variants');
                $data['variant_groups'] = $data['has_variants']
                    ? $this->normalizeVariantGroups($request->input('variant_groups', []))
                    : null;
                $data['is_featured'] = $request->boolean('is_featured');
                $data['is_active'] = $request->boolean('is_active');
                $product->fill($data)->save();
                $prices = app(CountryPriceEdits::class);
                $prices->apply($product, $request->validated('country_prices', []), 'country_prices');

                $removedImageIds = array_map('intval', (array) $request->input('remove_images', []));
                foreach ($removedImageIds as $imageId) {
                    $image = $product->images()->find($imageId);
                    if ($image) {
                        $obsoletePaths[] = $image->path;
                        $image->delete();
                    }
                }

                $createdImagesByIndex = [];
                foreach ($newProductPaths as $index => $path) {
                    $createdImagesByIndex[(int) $index] = $product->images()->create([
                        'path' => $path,
                        'is_primary' => ! $product->images()->exists(),
                        'sort_order' => $product->images()->max('sort_order') + $index + 1,
                    ]);
                }

                $this->syncPrimaryImage($product, (string) $request->input('primary_image_choice', ''), $createdImagesByIndex, $removedImageIds);

                $keptVariantIds = [];
                if ($data['has_variants']) {
                    $sortOrder = 0;
                    foreach ($request->input('variants', []) as $index => $variantData) {
                        $duplicate = ProductVariant::where('sku', $variantData['sku'])
                            ->when($variantData['id'] ?? null, fn ($q, $id) => $q->whereKeyNot($id))->exists();
                        if ($duplicate) {
                            throw ValidationException::withMessages([
                                "variants.{$index}.sku" => __('admin.variant_sku_unique'),
                            ]);
                        }

                        $variant = isset($variantData['id']) ? $product->variants()->lockForUpdate()->find($variantData['id']) : $product->variants()->make();
                        if (! $variant) {
                            throw ValidationException::withMessages(["variants.{$index}.id" => __('validation.exists', ['attribute' => 'variant'])]);
                        }
                        $localPrices = $request->validated("variants.{$index}.country_prices", []);
                        unset($variantData['id'], $variantData['image'], $variantData['country_prices']);
                        $variantData['is_active'] = (bool) ($variantData['is_active'] ?? false);
                        $variantData['option_values'] = $variantData['option_values'] ?? null;
                        $variantData['sort_order'] = $sortOrder++;
                        if (isset($newVariantPaths[(int) $index])) {
                            if ($variant->image) {
                                $obsoletePaths[] = $variant->image;
                            }
                            $variantData['image'] = $newVariantPaths[(int) $index];
                        }
                        $variant->fill($variantData)->save();
                        $prices->apply($variant, $localPrices, "variants.{$index}.country_prices");
                        $keptVariantIds[] = $variant->id;
                    }
                }
                $removed = $product->variants()->when($keptVariantIds !== [], fn ($q) => $q->whereNotIn('id', $keptVariantIds))->get();
                foreach ($removed as $variant) {
                    if ($variant->image) {
                        $obsoletePaths[] = $variant->image;
                    }
                    $variant->delete();
                }

                return $product;
            });
        } catch (\Throwable $exception) {
            foreach ([...$newProductPaths, ...$newVariantPaths] as $path) {
                $images->delete($path);
            }
            throw $exception;
        }

        foreach (array_unique($obsoletePaths) as $path) {
            $images->delete($path);
        }

        return $savedProduct;
    }

    private function normalizeVariantGroups(array $groups): array
    {
        return collect($groups)->values()->map(function (array $group) {
            $group['values'] = collect($group['values'] ?? [])->values()->all();

            return $group;
        })->all();
    }

    /**
     * @param  array<int, ProductImage>  $createdImagesByIndex
     * @param  array<int, int>  $removedImageIds
     */
    private function syncPrimaryImage(Product $product, string $choice, array $createdImagesByIndex, array $removedImageIds): void
    {
        $primaryImage = null;

        if (str_starts_with($choice, 'existing:')) {
            $imageId = (int) Str::after($choice, 'existing:');
            if (! in_array($imageId, $removedImageIds, true)) {
                $primaryImage = $product->images()->find($imageId);
            }
        }

        if (str_starts_with($choice, 'new:')) {
            $primaryImage = $createdImagesByIndex[(int) Str::after($choice, 'new:')] ?? null;
        }

        if ($primaryImage) {
            $product->images()->update(['is_primary' => false]);
            $primaryImage->update(['is_primary' => true]);

            return;
        }

        if (! $product->images()->where('is_primary', true)->exists() && $fallback = $product->images()->orderBy('sort_order')->first()) {
            $fallback->update(['is_primary' => true]);
        }
    }
}
