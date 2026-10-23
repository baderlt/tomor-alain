@extends('layouts.admin')

@section('title', $category->exists ? __('admin.edit').' '.$category->localized('name') : __('admin.create').' '.__('admin.categories'))

@section('content')
<form class="admin-form" method="POST" enctype="multipart/form-data" action="{{ $category->exists ? route('admin.categories.update', $category) : route('admin.categories.store') }}">
    @csrf
    @if($category->exists) @method('PUT') @endif

    <section class="admin-card">
        <h2>{{ __('admin.content') }}</h2>
        <div class="lang-grid">
            @foreach(['ar' => __('admin.arabic_label'), 'en' => __('admin.english_label')] as $code => $label)
                <fieldset dir="{{ $code === 'ar' ? 'rtl' : 'ltr' }}">
                    <legend>{{ $label }}</legend>
                    <label>{{ __('admin.name') }} *<input name="name_{{ $code }}" value="{{ old('name_'.$code, $category->{'name_'.$code}) }}" required>@error('name_'.$code)<small class="field-error">{{ $message }}</small>@enderror</label>
                    <label>{{ __('admin.description') }}<textarea name="description_{{ $code }}">{{ old('description_'.$code, $category->{'description_'.$code}) }}</textarea>@error('description_'.$code)<small class="field-error">{{ $message }}</small>@enderror</label>
                    <label>{{ __('admin.seo_title') }}<input name="seo_title_{{ $code }}" value="{{ old('seo_title_'.$code, $category->{'seo_title_'.$code}) }}">@error('seo_title_'.$code)<small class="field-error">{{ $message }}</small>@enderror</label>
                    <label>{{ __('admin.seo_description') }}<textarea name="seo_description_{{ $code }}">{{ old('seo_description_'.$code, $category->{'seo_description_'.$code}) }}</textarea>@error('seo_description_'.$code)<small class="field-error">{{ $message }}</small>@enderror</label>
                </fieldset>
            @endforeach
        </div>
    </section>

    <section class="admin-card">
        <h2>{{ __('admin.category_settings') }}</h2>
        <div class="form-grid">
            <label>{{ __('admin.slug') }}<input name="slug" value="{{ old('slug', $category->slug) }}" placeholder="{{ __('admin.generated_automatically') }}">@error('slug')<small class="field-error">{{ $message }}</small>@enderror</label>
            <label>{{ __('admin.parent') }}<select name="parent_id"><option value="">{{ __('admin.none') }}</option>@foreach($parents as $parent)<option value="{{ $parent->id }}" @selected(old('parent_id', $category->parent_id) == $parent->id)>{{ $parent->localized('name') }}</option>@endforeach</select>@error('parent_id')<small class="field-error">{{ $message }}</small>@enderror</label>
            <label>{{ __('admin.display_order') }}<input type="number" min="0" name="sort_order" value="{{ old('sort_order', $category->sort_order ?? 0) }}">@error('sort_order')<small class="field-error">{{ $message }}</small>@enderror</label>
            <label>
                {{ __('admin.image') }}
                <input type="file" name="image" accept="image/png,image/jpeg,image/webp">
                @if($category->image)<img class="form-preview" src="{{ asset('storage/'.$category->image) }}" alt="{{ $category->localized('name') }}">@endif
                @error('image')<small class="field-error">{{ $message }}</small>@enderror
            </label>
            <label class="checkbox"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $category->exists ? $category->is_active : true))> {{ __('admin.active') }}</label>
        </div>
    </section>

    <div class="sticky-save"><button class="btn" type="submit">{{ __('admin.save') }}</button></div>
</form>
@endsection
