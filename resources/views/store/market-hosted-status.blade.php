@extends('layouts.store', ['privateOrderResult' => true, 'title' => $status === 'paid' ? __('store.order_success') : __('store.payment_not_completed_title')])

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('content')
<x-store-order-result data-market-hosted-status>
    @if($status === 'paid')
        <div class="success-icon"><x-store-icon name="check" size="34"/></div>
        <h1>{{ __('store.order_success') }}</h1>
    @else
        <h1>{{ __('store.payment_not_completed_title') }}</h1>
        <p role="status">{{ __('store-payment-preview.hosted_checking') }}</p>
    @endif
    <div class="payment-failed-actions">
        <a class="btn" href="{{ route('products.index', [], false) }}">{{ __('store.continue_shopping') }} <x-store-icon name="arrow" size="18"/></a>
    </div>
</x-store-order-result>
@endsection
