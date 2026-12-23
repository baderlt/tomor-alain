@extends('layouts.store-payment-preview')
@section('title', __('store-payment-preview.unavailable'))
@section('payment')
<header class="delivery-heading" data-market-payment-conflict>
    <span class="section-kicker">{{ __('store-payment-preview.kicker') }}</span>
    <h1>{{ __('store-payment-preview.unavailable') }}</h1>
    <p role="alert">{{ __('store-payment-preview.check_attempt') }}</p>
</header>
@if(!empty($attempt))
<a class="btn" href="{{ route('checkout.market.payment.show', ['attempt'=>$attempt], false) }}">{{ __('store-payment-preview.view_attempt') }}</a>
@endif
@endsection
