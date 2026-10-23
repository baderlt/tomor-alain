@extends('layouts.admin')

@section('title', $banner->exists ? __('admin.edit').' '.__('admin.banner') : __('admin.create').' '.__('admin.banner'))

@section('content')
<form class="admin-form" method="POST" enctype="multipart/form-data" action="{{ $banner->exists ? route('admin.banners.update', $banner) : route('admin.banners.store') }}">
    @csrf
    @if($banner->exists) @method('PUT') @endif

    <section class="admin-card">
        <h2>{{ __('admin.banner_content') }}</h2>
        <div class="lang-grid">
            @foreach(['ar' => __('admin.arabic_label'), 'en' => __('admin.english_label')] as $code => $label)
                <fieldset dir="{{ $code === 'ar' ? 'rtl' : 'ltr' }}">
                    <legend>{{ $label }}</legend>
                    <label>{{ __('admin.title') }} <input name="title_{{ $code }}" value="{{ old('title_'.$code, $banner->{'title_'.$code}) }}"></label>
                    <label>{{ __('admin.subtitle') }} <textarea name="subtitle_{{ $code }}">{{ old('subtitle_'.$code, $banner->{'subtitle_'.$code}) }}</textarea></label>
                    <label>{{ __('admin.button_text') }} <input name="button_text_{{ $code }}" value="{{ old('button_text_'.$code, $banner->{'button_text_'.$code}) }}"></label>
                </fieldset>
            @endforeach
        </div>
    </section>

    <section class="admin-card">
        <h2>{{ __('admin.display') }}</h2>
        <p>{{ __('admin.image_upload_help') }}</p>
        <div class="form-grid">
            <label>
                {{ __('admin.desktop_image') }} {{ $banner->exists ? '' : '*' }}
                <input type="file" name="desktop_image" accept="image/png,image/jpeg,image/webp" @required(! $banner->exists)>
                @if($banner->desktop_image)<img class="form-preview wide" src="{{ asset('storage/'.$banner->desktop_image) }}" alt="">@endif
            </label>
            <label>
                {{ __('admin.mobile_image') }}
                <input type="file" name="mobile_image" accept="image/png,image/jpeg,image/webp">
                @if($banner->mobile_image)<img class="form-preview" src="{{ asset('storage/'.$banner->mobile_image) }}" alt="">@endif
            </label>
            <label>{{ __('admin.button_link') }} <input name="button_link" value="{{ old('button_link', $banner->button_link) }}" placeholder="/products"></label>
            <label>
                {{ __('admin.position') }}
                <select name="position">
                    <option value="home_hero" @selected(old('position', $banner->position) === 'home_hero')>{{ __('admin.home_hero') }}</option>
                    <option value="home_middle" @selected(old('position', $banner->position) === 'home_middle')>{{ __('admin.home_middle') }}</option>
                </select>
            </label>
            <label>{{ __('admin.display_order') }} <input type="number" name="sort_order" min="0" value="{{ old('sort_order', $banner->sort_order ?? 0) }}"></label>
            <label>{{ __('admin.start') }} <input type="datetime-local" name="starts_at" value="{{ old('starts_at', $banner->starts_at?->format('Y-m-d\TH:i')) }}"></label>
            <label>{{ __('admin.end') }} <input type="datetime-local" name="ends_at" value="{{ old('ends_at', $banner->ends_at?->format('Y-m-d\TH:i')) }}"></label>
            <label class="checkbox"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $banner->exists ? $banner->is_active : true))> {{ __('admin.active') }}</label>
        </div>
    </section>

    <div class="sticky-save"><button class="btn">{{ __('admin.save') }}</button></div>
</form>
@endsection
