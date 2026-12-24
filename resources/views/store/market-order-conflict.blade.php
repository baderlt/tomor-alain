@extends('layouts.store', ['privateOrderResult' => true, 'title' => __('store-order-preview.stale')])

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('content')
<x-store-order-result data-market-order-conflict aria-labelledby="conflict-title">
    <h1 id="conflict-title">{{ __('store-order-preview.stale') }}</h1>
    <p role="alert">{{ __('store-order-preview.stale_note') }}</p>
    <nav class="payment-failed-actions">
        <a class="btn" href="{{ \App\Support\MarketLinks::route('checkout.create') }}">{{ __('store-order-preview.stale_link') }}</a>
        <a class="btn btn-light" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store-order-preview.cart_link') }}</a>
    </nav>
</x-store-order-result>
@endsection
