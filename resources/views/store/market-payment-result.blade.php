@extends('layouts.store', ['privateOrderResult' => true, 'title' => __('store-payment-preview.status')])

@push('head')
    @include('store.partials.transaction-page-styles')
    @vite('resources/js/market-payment.js')
@endpush

@section('content')
@php
    $status = $payment['needs_review'] ? 'needs_review' : $payment['status'];
    $failed = in_array($status, ['failed', 'cancelled'], true);
@endphp
<x-store-order-result data-market-payment-result :data-payment-status="$status" :data-attempt="$payment['id']">
    <span class="section-kicker">{{ __('store.order_number') }} <bdi data-payment-order>{{ $payment['order_number'] }}</bdi></span>
    <h1>{{ $failed ? __('store.payment_not_completed_title') : __('store-payment-preview.'.$status) }}</h1>
    <p role="status">{{ __('store-payment-preview.'.$status.'_detail') }}</p>
    <div class="order-receipt">
        <div><span>{{ __('store.total') }}</span><strong><bdi data-payment-total>{{ $payment['amount'] }} {{ $payment['currency'] }}</bdi></strong></div>
    </div>
    <div class="payment-failed-actions" data-payment-actions data-busy-text="{{ __('store-payment-preview.trying') }}">
        @if($failed && $payment['can_retry'])
            <form method="post" action="{{ route('checkout.market.payment.retry', ['attempt' => $payment['id']], false) }}">
                @csrf
                <button type="submit" class="btn" data-payment-retry>{{ __('store.retry_payment') }}</button>
            </form>
        @endif
        <a class="btn {{ $failed && $payment['can_retry'] ? 'btn-light' : '' }}" href="{{ route('products.index', [], false) }}">{{ __('store.continue_shopping') }} <x-store-icon name="arrow" size="18"/></a>
        <span role="status" aria-live="polite" data-payment-action-status></span>
    </div>
</x-store-order-result>
@endsection
