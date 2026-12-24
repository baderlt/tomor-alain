@extends('layouts.store', ['privateOrderResult' => true, 'title' => __('store.order_success')])

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('content')
@php
    $currency = $receipt['currency'];
    $money = static fn ($amount) => $amount !== null ? $amount.' '.$currency : __('store-order-preview.no_amount');
@endphp
<x-store-order-result data-market-order-receipt :data-market-payment-result="isset($payment)" :data-payment-status="$payment['status'] ?? null" :data-attempt="$payment['id'] ?? null">
    <div class="success-icon"><x-store-icon name="check" size="34"/></div>
    <span class="section-kicker">{{ __('store.order_number') }} <bdi data-order-number>{{ $receipt['number'] }}</bdi></span>
    <h1>{{ __('store.order_success') }}</h1>
    @if($simulatedPayment ?? false)
        <p role="status">{{ __('store-payment-preview.paid_detail') }}</p>
    @endif
    <div class="order-receipt">
        @foreach($receipt['items'] as $item)
            <x-store-receipt-item :name="$item['name']" :variant="$item['variant_name']" :quantity="$item['quantity']"
                :image="$item['image'] ?? null" :total="$money($item['line_total'])" data-order-line />
        @endforeach
        @if((float) $receipt['payment_fee_amount'] > 0)
            <div><span>{{ __('store.subtotal') }}</span><strong>{{ $money($receipt['subtotal']) }}</strong></div>
            <div><span>{{ __('store.shipping') }}</span><strong>{{ $money($receipt['shipping_total']) }}</strong></div>
            <div><span>{{ __('store-payment-preview.fee') }}</span><strong>{{ $money($receipt['payment_fee_amount']) }}</strong></div>
        @endif
        <div><span>{{ __('store.total') }}</span><strong data-order-amount="total">{{ $money($receipt['total']) }}</strong></div>
    </div>
    <a class="btn" href="{{ route('products.index', [], false) }}">{{ __('store.continue_shopping') }} <x-store-icon name="arrow" size="18"/></a>
</x-store-order-result>
@endsection
