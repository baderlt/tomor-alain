@extends('layouts.admin')
@section('title', __('admin.banners'))
@section('content')
<div class="page-actions"><a class="btn" href="{{ route('admin.banners.create') }}">+ {{ __('admin.create') }}</a></div>
<section class="admin-card">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>{{ __('admin.preview') }}</th>
                    <th>{{ __('admin.title') }}</th>
                    <th>{{ __('admin.position') }}</th>
                    <th>{{ __('admin.planning') }}</th>
                    <th>{{ __('admin.status') }}</th>
                    <th>{{ __('admin.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($banners as $banner)
                    <tr>
                        <td><img class="banner-preview" src="{{ app(\App\Services\ImageService::class)->url($banner->desktop_image, 640) }}" alt="" loading="lazy" decoding="async" width="120" height="55"></td>
                        <td>{{ $banner->localized('title') }}</td>
                        <td>{{ $banner->position }} #{{ $banner->sort_order }}</td>
                        <td>{{ $banner->starts_at?->format('d/m/Y') ?? __('admin.now') }} → {{ $banner->ends_at?->format('d/m/Y') ?? '∞' }}</td>
                        <td><span class="status {{ $banner->is_active ? 'status-active' : 'status-inactive' }}">{{ $banner->is_active ? __('admin.active') : __('admin.inactive') }}</span></td>
                        <td class="actions">
                            <a href="{{ route('admin.banners.edit', $banner) }}">{{ __('admin.edit') }}</a>
                            <form method="POST" action="{{ route('admin.banners.destroy', $banner) }}" onsubmit="return confirm('{{ __('admin.confirm_delete') }}')">
                                @csrf @method('DELETE')
                                <button>{{ __('admin.delete') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    {{ $banners->onEachSide(1)->links('admin.partials.pagination') }}
</section>
@endsection
