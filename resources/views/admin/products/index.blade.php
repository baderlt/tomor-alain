@extends('layouts.admin')

@section('title', __('admin.products'))

@section('content')
@php
    $advancedFilterKeys = ['status', 'featured', 'stock_status', 'price_min', 'price_max', 'sort'];
    $advancedFiltersOpen = collect($advancedFilterKeys)->contains(fn ($key) => filled(request()->query($key)));
    $activeFilterCount = collect(['q', 'category_id', ...$advancedFilterKeys])->filter(fn ($key) => filled(request()->query($key)))->count();
@endphp

<section class="product-admin-hero">
    <div>
        <span class="admin-kicker">{{ __('admin.catalog') }}</span>
        <h2>{{ __('admin.products') }}</h2>
        <p>{{ __('admin.product_management_help') }}</p>
    </div>
    <div class="product-admin-hero-actions">
        <div class="mini-stat">
            <small>{{ __('admin.results') }}</small>
            <strong>{{ $products->total() }}</strong>
        </div>
        <div class="mini-stat">
            <small>{{ __('admin.active_filters') }}</small>
            <strong>{{ $activeFilterCount }}</strong>
        </div>
        <a class="btn" href="{{ route('admin.products.create') }}"><x-admin-icon name="plus" size="18"/> {{ __('admin.create') }}</a>
    </div>
</section>

<section class="admin-card product-filter-card">
    <form class="product-simple-filter" method="GET" action="{{ route('admin.products.index') }}">
        <div class="visible-product-filters">
            <label class="admin-search-field">
                <span><x-admin-icon name="search" size="17"/> {{ __('admin.search') }}</span>
                <input name="q" value="{{ request('q') }}" placeholder="{{ __('admin.product_search_placeholder') }}">
            </label>
            <label>
                <span><x-admin-icon name="tag" size="17"/> {{ __('admin.category') }}</span>
                <select name="category_id">
                    <option value="">{{ __('admin.all_categories') }}</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}" @selected((string) request('category_id') === (string) $category->id)>{{ $category->localized('name') }}</option>
                    @endforeach
                </select>
            </label>
            <button class="btn" type="submit"><x-admin-icon name="search" size="17"/> {{ __('admin.apply') }}</button>
            <a class="btn btn-secondary" href="{{ route('admin.products.index') }}">{{ __('admin.reset') }}</a>
        </div>

        @if($activeFilterCount > 0)
            <div class="active-filter-row">
                @if(request('q'))<span><x-admin-icon name="search" size="14"/> {{ request('q') }}</span>@endif
                @if(request('category_id'))<span><x-admin-icon name="tag" size="14"/> {{ __('admin.selected_category') }}</span>@endif
                @foreach($advancedFilterKeys as $filterKey)
                    @if(filled(request()->query($filterKey)))
                        <span><x-admin-icon name="filter" size="14"/> {{ str_replace('_', ' ', $filterKey) }}: {{ request()->query($filterKey) }}</span>
                    @endif
                @endforeach
            </div>
        @endif

        <details class="advanced-filter-panel" @if($advancedFiltersOpen) open @endif>
            <summary><x-admin-icon name="filter" size="17"/> {{ __('admin.advanced_filters') }}</summary>
            <div class="advanced-filter-grid">
                <label>
                    {{ __('admin.status') }}
                    <select name="status">
                        <option value="">{{ __('admin.all') }}</option>
                        <option value="active" @selected(request('status') === 'active')>{{ __('admin.active') }}</option>
                        <option value="inactive" @selected(request('status') === 'inactive')>{{ __('admin.inactive') }}</option>
                    </select>
                </label>
                <label>
                    {{ __('admin.featured_product') }}
                    <select name="featured">
                        <option value="">{{ __('admin.all') }}</option>
                        <option value="featured" @selected(request('featured') === 'featured')>{{ __('admin.featured') }}</option>
                        <option value="not_featured" @selected(request('featured') === 'not_featured')>{{ __('admin.not_featured') }}</option>
                    </select>
                </label>
                <label>
                    {{ __('admin.stock') }}
                    <select name="stock_status">
                        <option value="">{{ __('admin.all_stock') }}</option>
                        <option value="in_stock" @selected(request('stock_status') === 'in_stock')>{{ __('admin.in_stock') }}</option>
                        <option value="low_stock" @selected(request('stock_status') === 'low_stock')>{{ __('admin.low_stock') }}</option>
                        <option value="out_of_stock" @selected(request('stock_status') === 'out_of_stock')>{{ __('admin.out_of_stock') }}</option>
                    </select>
                </label>
                <label>
                    {{ __('admin.min_price') }}
                    <input type="number" step="0.01" min="0" name="price_min" value="{{ request('price_min') }}" placeholder="0">
                </label>
                <label>
                    {{ __('admin.max_price') }}
                    <input type="number" step="0.01" min="0" name="price_max" value="{{ request('price_max') }}" placeholder="999">
                </label>
                <label>
                    {{ __('admin.sort') }}
                    <select name="sort">
                        <option value="newest" @selected(request('sort', 'newest') === 'newest')>{{ __('admin.newest') }}</option>
                        <option value="oldest" @selected(request('sort') === 'oldest')>{{ __('admin.oldest') }}</option>
                        <option value="price_asc" @selected(request('sort') === 'price_asc')>{{ __('admin.price_asc') }}</option>
                        <option value="price_desc" @selected(request('sort') === 'price_desc')>{{ __('admin.price_desc') }}</option>
                        <option value="stock_asc" @selected(request('sort') === 'stock_asc')>{{ __('admin.stock_asc') }}</option>
                        <option value="stock_desc" @selected(request('sort') === 'stock_desc')>{{ __('admin.stock_desc') }}</option>
                        <option value="name_asc" @selected(request('sort') === 'name_asc')>{{ __('admin.name_asc') }}</option>
                        <option value="name_desc" @selected(request('sort') === 'name_desc')>{{ __('admin.name_desc') }}</option>
                    </select>
                </label>
            </div>
        </details>
    </form>
</section>

<section class="admin-card">
    @if($products->isEmpty())
        <div class="admin-empty-state">
            <strong>{{ __('admin.no_products_found') }}</strong>
            <p>{{ __('admin.no_products_help') }}</p>
            <a class="btn" href="{{ route('admin.products.create') }}"><x-admin-icon name="plus" size="18"/> {{ __('admin.create') }}</a>
        </div>
    @else
        <div class="table-wrap responsive-table">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('admin.product') }}</th>
                        <th>{{ __('admin.category') }}</th>
                        <th>{{ __('admin.sku') }}</th>
                        <th>{{ __('admin.price') }}</th>
                        <th>{{ __('admin.stock') }}</th>
                        <th>{{ __('admin.status') }}</th>
                        <th>{{ __('admin.variants') }}</th>
                        <th>{{ __('admin.created_at') }}</th>
                        <th>{{ __('admin.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($products as $product)
                        <tr>
                            <td data-label="{{ __('admin.product') }}">
                                <div class="product-cell">
                                    @if($product->primaryImage)
                                        <img class="table-image" src="{{ app(\App\Services\ImageService::class)->url($product->primaryImage->path, 160) }}" alt="{{ $product->localized('name') }}" loading="lazy" decoding="async" width="48" height="48">
                                    @else
                                        <span class="table-image placeholder">M</span>
                                    @endif
                                    <div>
                                        <strong>{{ $product->localized('name') }}</strong>
                                        <small dir="rtl">{{ $product->name_ar }}</small>
                                    </div>
                                </div>
                            </td>
                            <td data-label="{{ __('admin.category') }}">{{ $product->category?->localized('name') }}</td>
                            <td data-label="{{ __('admin.sku') }}"><code>{{ $product->sku }}</code></td>
                            <td data-label="{{ __('admin.price') }}">{{ number_format((float) $product->current_price, 2) }} MAD</td>
                            <td data-label="{{ __('admin.stock') }}">
                                @if($product->has_variants)
                                    <span class="status">{{ $product->variants_count }} {{ __('admin.variants') }}</span>
                                @else
                                    {{ $product->stock }}
                                @endif
                            </td>
                            <td data-label="{{ __('admin.status') }}"><span class="status {{ $product->is_active ? 'status-active' : 'status-inactive' }}">{{ $product->is_active ? __('admin.active') : __('admin.inactive') }}</span></td>
                            <td data-label="{{ __('admin.variants') }}">{{ $product->variants_count }}</td>
                            <td data-label="{{ __('admin.created_at') }}">{{ $product->created_at?->format('Y-m-d') }}</td>
                            <td data-label="{{ __('admin.actions') }}" class="actions action-stack">
                                <a href="{{ route('products.show', $product) }}" target="_blank" rel="noopener"><x-admin-icon name="eye" size="16"/> {{ __('admin.view') }}</a>
                                <a href="{{ route('admin.products.edit', $product) }}"><x-admin-icon name="edit" size="16"/> {{ __('admin.edit') }}</a>
                                <form method="POST" action="{{ route('admin.products.toggle', $product) }}" data-confirm="{{ $product->is_active ? __('admin.deactivate_product_confirm') : __('admin.activate_product_confirm') }}">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit"><x-admin-icon name="power" size="16"/> {{ $product->is_active ? __('admin.deactivate') : __('admin.activate') }}</button>
                                </form>
                                <form method="POST" action="{{ route('admin.products.destroy', $product) }}" data-confirm="{{ __('admin.confirm_delete') }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="danger"><x-admin-icon name="trash" size="16"/> {{ __('admin.delete') }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $products->onEachSide(1)->links('admin.partials.pagination') }}
    @endif
</section>
@endsection
