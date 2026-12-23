@extends('layouts.store-payment-preview')
@section('title', __('store-payment-preview.gateway'))
@section('payment')
<header class="delivery-heading"><span class="section-kicker">{{ __('store-payment-preview.kicker') }}</span>
    <h1>{{ __('store-payment-preview.gateway') }}</h1>
    <p>{{ __('store-payment-preview.no_details') }}</p>
</header>
<section class="delivery-box" data-market-payment-gateway data-attempt="{{ $payment['id'] }}" aria-labelledby="simulate-title">
    @include('partials.market-payment-facts')
    <h2 id="simulate-title">{{ __('store-payment-preview.pending') }}</h2>
    <p id="simulate-help">{{ __('store-payment-preview.outcome_note') }}</p>
    <div class="stage-payment-actions" data-payment-actions data-busy-text="{{ __('store-payment-preview.busy') }}">
        @foreach(['paid','failed','cancelled'] as $outcome)
        <form method="post" action="{{ route('checkout.market.payment.simulate', ['attempt'=>$payment['id']], false) }}">
            @csrf <input type="hidden" name="outcome" value="{{ $outcome }}">
            <button class="{{ $outcome==='paid' ? 'btn' : '' }}" type="submit" aria-describedby="simulate-help" data-simulate="{{ $outcome }}">{{ __('store-payment-preview.mark_'.$outcome) }}</button>
        </form>
        @endforeach
        <span role="status" aria-live="polite" data-payment-action-status></span>
    </div>
</section>
@endsection
