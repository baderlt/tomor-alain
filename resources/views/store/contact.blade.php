@extends('layouts.store')

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('content')
<header class="modern-page-header"><div class="container"><span class="section-kicker">{{ __('store.customer_support') }}</span><h1>{{ __('store.contact') }}</h1><p>{{ __('store.customer_support_text') }}</p></div></header>
<section class="section container contact-layout">
    <div class="contact-card">
        <span class="section-kicker">{{ __('store.help') }}</span>
        <h2>{{ __('store.contact') }}</h2>
        <p>{{ $storeSettings['address'] ?? '' }}</p>
        @if(! empty($storeSettings['phone']))<a class="store-phone-link" dir="ltr" href="tel:{{ $storeSettings['phone'] }}"><x-store-icon name="headset" size="18"/> <bdi dir="ltr">{{ $storeSettings['phone'] }}</bdi></a>@endif
        @if(! empty($storeSettings['email']))<a href="mailto:{{ $storeSettings['email'] }}">{{ $storeSettings['email'] }}</a>@endif
    </div>
    <form class="checkout-form" method="POST" action="{{ route('contact.store') }}">
        @csrf
        <div class="form-grid">
            <label><span>{{ __('store.customer_name') }} *</span><input name="name" value="{{ old('name') }}" autocomplete="name" required></label>
            <label><span>{{ __('store.phone') }}</span><input name="phone" value="{{ old('phone') }}" autocomplete="tel"></label>
            <label><span>{{ __('store.email') }}</span><input type="email" name="email" value="{{ old('email') }}" autocomplete="email"></label>
            <label><span>{{ __('store.subject') }}</span><input name="subject" value="{{ old('subject') }}"></label>
            <label class="full"><span>{{ __('store.message') }} *</span><textarea name="message" required>{{ old('message') }}</textarea></label>
        </div>
        <button class="btn">{{ __('store.send') }} <x-store-icon name="arrow" size="18"/></button>
    </form>
</section>
@endsection
