@extends('layouts.store')

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('content')
<section class="order-success-section">
    <div class="container">
        <div class="success-card">
            <div class="success-icon"><x-store-icon name="check" size="34"/></div>
            <span class="section-kicker">{{ __('store.order_number') }} {{ $order->number }}</span>
            <h1>{{ __('store.order_success') }}</h1>
            <div class="order-receipt">
                @foreach($order->items as $item)
                    @php($imagePath = $item->imagePath())
                    <div class="receipt-item">
                        <span class="summary-item-image">
                            @if($imagePath)
                                <img src="{{ app(\App\Services\ImageService::class)->url($imagePath, 160) }}" alt="{{ $item->product_name }}" loading="lazy" decoding="async" width="58" height="58" data-product-image-fallback>
                            @else
                                <span>{{ mb_substr($item->product_name, 0, 1) }}</span>
                            @endif
                        </span>
                        <span class="summary-item-copy">{{ $item->product_name }} @if($item->variant_name) — {{ $item->variant_name }} @endif × {{ $item->quantity }}</span>
                        <strong>{{ \App\Support\AdminOrderDisplay::amount($item->line_total, $order->currency ?? '') }} {{ $order->currency }}</strong>
                    </div>
                @endforeach
                @if((float) $order->payment_fee_amount > 0)
                    <div><span>{{ __('store.subtotal') }}</span><strong>{{ \App\Support\AdminOrderDisplay::amount($order->subtotal, $order->currency ?? '') }} {{ $order->currency }}</strong></div>
                    <div><span>{{ __('store.shipping') }}</span><strong>{{ \App\Support\AdminOrderDisplay::amount($order->shipping_total, $order->currency ?? '') }} {{ $order->currency }}</strong></div>
                    <div><span>{{ __('store.payment_fee_label', ['provider' => __('store.payment_methods.'.$order->payment_method.'.name'), 'percentage' => number_format((float) $order->payment_fee_percentage, 2)]) }}</span><strong>{{ \App\Support\AdminOrderDisplay::amount($order->payment_fee_amount, $order->currency ?? '') }} {{ $order->currency }}</strong></div>
                @endif
                <div><span>{{ __('store.total') }}</span><strong>{{ \App\Support\AdminOrderDisplay::amount($order->total, $order->currency ?? '') }} {{ $order->currency }}</strong></div>
            </div>
            <a class="btn" href="{{ route('products.index') }}">{{ __('store.continue_shopping') }} <x-store-icon name="arrow" size="18"/></a>
        </div>
    </div>
</section>
@endsection
