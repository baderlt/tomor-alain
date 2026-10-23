@extends('layouts.admin')
@section('title', __('admin.edit').' '.$page->localized('title'))
@section('content')
<form class="admin-form" method="POST" action="{{ route('admin.pages.update', $page) }}">
    @csrf
    @method('PUT')
    <section class="admin-card">
        <div class="lang-grid">
            @foreach(['ar' => __('admin.arabic_label'), 'en' => __('admin.english_label')] as $code => $label)
                <fieldset dir="{{ $code === 'ar' ? 'rtl' : 'ltr' }}">
                    <legend>{{ $label }}</legend>
                    <label>{{ __('admin.title') }}<input name="title_{{ $code }}" value="{{ old('title_'.$code, $page->{'title_'.$code}) }}" required></label>
                    <label>{{ __('admin.content') }}<textarea rows="14" name="content_{{ $code }}">{{ old('content_'.$code, $page->{'content_'.$code}) }}</textarea></label>
                    <label>{{ __('admin.seo_title') }}<input name="seo_title_{{ $code }}" value="{{ old('seo_title_'.$code, $page->{'seo_title_'.$code}) }}"></label>
                    <label>{{ __('admin.seo_description') }}<textarea name="seo_description_{{ $code }}">{{ old('seo_description_'.$code, $page->{'seo_description_'.$code}) }}</textarea></label>
                </fieldset>
            @endforeach
        </div>
        <label class="checkbox"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $page->is_active))> {{ __('admin.active') }}</label>
    </section>
    <div class="sticky-save"><button class="btn">{{ __('admin.save') }}</button></div>
</form>
@endsection
