@extends('layouts.admin')
@section('title', __('admin.categories'))
@section('content')
<div class="page-actions"><a class="btn" href="{{ route('admin.categories.create') }}">+ {{ __('admin.create') }}</a></div>
<section class="admin-card">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>{{ __('admin.image') }}</th>
                    <th>{{ __('admin.name') }}</th>
                    <th>{{ __('admin.slug') }}</th>
                    <th>{{ __('admin.parent') }}</th>
                    <th>{{ __('admin.status') }}</th>
                    <th>{{ __('admin.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($categories as $category)
                    <tr>
                        <td>@if($category->image)<img class="table-image" src="{{ app(\App\Services\ImageService::class)->url($category->image, 160) }}" alt="" loading="lazy" decoding="async" width="48" height="48">@else — @endif</td>
                        <td>{{ $category->localized('name') }}</td>
                        <td>{{ $category->slug }}</td>
                        <td>{{ $category->parent?->localized('name') ?? '—' }}</td>
                        <td><span class="status {{ $category->is_active ? 'status-active' : 'status-inactive' }}">{{ $category->is_active ? __('admin.active') : __('admin.inactive') }}</span></td>
                        <td class="actions">
                            <a href="{{ route('admin.categories.edit', $category) }}">{{ __('admin.edit') }}</a>
                            <form method="POST" action="{{ route('admin.categories.destroy', $category) }}" onsubmit="return confirm('{{ __('admin.confirm_delete') }}')">
                                @csrf @method('DELETE')
                                <button>{{ __('admin.delete') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    {{ $categories->onEachSide(1)->links('admin.partials.pagination') }}
</section>
@endsection
