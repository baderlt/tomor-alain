@extends('layouts.store')

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('content')
<section class="order-success-section">
    <div class="container">
        <div class="success-card">
            <span class="section-kicker">{{ __('store.order_number') }} {{ $order->number }}</span>
            <h1>{{ __('store.payment_not_completed_title') }}</h1>
            <p>{{ __('store.payment_not_completed') }}</p>
            @if($errors->has('payment'))
                <div class="flash error">{{ $errors->first('payment') }}</div>
            @elseif($paymentError)
                <div class="flash error">{{ $paymentError }}</div>
            @endif
            <div class="payment-failed-actions">
                @if($order->payment_method === 'myfatoorah' || $order->payment_status === 'pending')
                    <form method="POST" action="{{ $order->payment_method === 'myfatoorah' ? route('payments.myfatoorah.retry', $order->public_token) : route('payments.bnpl.retry', [$order->payment_method, $order->public_token]) }}">
                        @csrf
                        <button class="btn" type="submit">{{ __('store.retry_payment') }}</button>
                    </form>
                @endif
                @if($whatsappUrl)
                    <a class="btn payment-whatsapp-button" href="{{ $whatsappUrl }}" target="_blank" rel="noopener noreferrer">
                        <x-whatsapp-icon size="21"/>
                        {{ __('store.send_order_whatsapp') }}
                    </a>
                @endif
            </div>
        </div>
    </div>
</section>
@endsection
