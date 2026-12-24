@extends('layouts.store', ['privateOrderResult' => true, 'title' => __('store-payment-preview.unavailable')])

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('content')
<x-store-order-result data-market-payment-conflict>
    <h1>{{ __('store-payment-preview.unavailable') }}</h1>
    <p role="alert">{{ __('store-payment-preview.check_attempt') }}</p>
    <div class="payment-failed-actions">
        @if(!empty($attempt))
            <a class="btn" href="{{ route('checkout.market.payment.show', ['attempt'=>$attempt], false) }}">{{ __('store-payment-preview.view_attempt') }}</a>
        @endif
        <a class="btn btn-light" href="{{ route('products.index', [], false) }}">{{ __('store.continue_shopping') }} <x-store-icon name="arrow" size="18"/></a>
    </div>
</x-store-order-result>
@endsection
