@extends('layouts.admin')
@section('title', __('admin.pages'))
@section('content')
<section class="admin-card">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>{{ __('admin.page') }}</th>
                    <th>{{ __('admin.slug') }}</th>
                    <th>{{ __('admin.status') }}</th>
                    <th>{{ __('admin.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($pages as $page)
                    <tr>
                        <td>{{ $page->localized('title') }}</td>
                        <td>/pages/{{ $page->slug }}</td>
                        <td><span class="status {{ $page->is_active ? 'status-active' : 'status-inactive' }}">{{ $page->is_active ? __('admin.active') : __('admin.inactive') }}</span></td>
                        <td><a href="{{ route('admin.pages.edit', $page) }}">{{ __('admin.edit') }}</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
@endsection
