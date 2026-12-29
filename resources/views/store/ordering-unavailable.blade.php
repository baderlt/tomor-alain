@extends('layouts.store')

@section('content')
    <section class="cart-page-section" aria-labelledby="ordering-unavailable-title">
        <div class="container">
            <div class="modern-empty-state">
                <h1 id="ordering-unavailable-title">{{ __('store.checkout') }}</h1>
                <p>{{ __('store-market.ordering_unavailable') }}</p>
                <a class="btn" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store.view_cart') }}</a>
            </div>
        </div>
    </section>
@endsection
