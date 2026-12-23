@extends('layouts.store-payment-preview')
@section('title', __('store-payment-preview.status'))
@section('payment')
@php($status = ($payment['needs_review'] ?? false) ? 'needs_review' : (in_array($payment['status'] ?? null,['pending','paid','failed','cancelled','needs_review'],true) ? $payment['status'] : null))
<header class="delivery-heading"><span class="section-kicker">{{ __('store-payment-preview.kicker') }}</span>
    <h1>{{ $status ? __('store-payment-preview.'.$status) : __('store-payment-preview.status') }}</h1>
    <p role="status">{{ $status ? __('store-payment-preview.'.$status.'_detail') : __('store-payment-preview.no_real_payment') }}</p>
</header>
<section class="delivery-box" data-market-payment-result data-payment-status="{{ $status }}" data-attempt="{{ $payment['id'] }}" aria-label="{{ __('store-payment-preview.server_status') }}">
    @include('partials.market-payment-facts')
    @if(($payment['can_retry'] ?? false) && in_array($status,['failed','cancelled'],true))
    <div class="stage-payment-actions" data-payment-actions data-busy-text="{{ __('store-payment-preview.trying') }}">
        <form method="post" action="{{ route('checkout.market.payment.retry',['attempt'=>$payment['id']],false) }}">@csrf
            <button type="submit" class="btn" data-payment-retry>{{ __('store-payment-preview.retry') }}</button>
        </form><span role="status" aria-live="polite" data-payment-action-status></span>
    </div>
    @endif
</section>
@endsection
