@php
    // Only supported simulations; the server authorizes each reviewed choice independently.
    $methods = array_intersect_key($deliveryPaymentChoices ?? [], array_flip(['cod','myfatoorah']));
@endphp
<section class="stage-order-confirm" data-stage-order-panel data-market-payment-choices aria-labelledby="method-title">
    <h3 id="method-title">{{ __('store-payment-preview.choose') }}</h3>
    <p>{{ __('store-order-preview.destination') }}: <strong>{{ __('admin.countries.'.$current) }} · {{ $text('city') }}</strong></p>
    @if($text('area') !== '' || $text('address') !== '')<p>{{ trim($text('area').' '.$text('address')) }}</p>@endif
    <p class="market-cart-info" id="method-help">{{ __('store-payment-preview.choices_hint') }}</p>
    @forelse($methods as $code => $choice)
        @php($s = $choice['amounts'])
        <article class="stage-method-card" data-method="{{ $code }}">
            <h4>{{ __('store-payment-preview.'.$code) }}</h4>
            <dl class="stage-order-facts">
                <div><dt>{{ __('store-payment-preview.fee') }}</dt><dd><bdi data-method-fee>{{ $s['payment_fee_amount'] }} {{ $s['currency'] }}</bdi></dd></div>
                <div><dt>{{ __('store-payment-preview.amount') }}</dt><dd><strong><bdi data-method-total>{{ $s['total'] }} {{ $s['currency'] }}</bdi></strong></dd></div>
            </dl>
            <details><summary>{{ __('store-order-preview.summary') }}</summary>@include('partials.market-order-amounts',['amounts'=>$s])</details>
            <form method="post" action="{{ route('checkout.market.order', [], false) }}" data-staged-order data-busy-text="{{ __('store-payment-preview.opening') }}">
                @csrf @include('partials.market-cart-marker')
                <input type="hidden" name="idempotency_key" value="{{ $choice['key'] }}">
                <input type="hidden" name="order_review" value="{{ $choice['token'] }}">
                <input type="hidden" name="payment_method" value="{{ $code }}">
                <button type="submit" class="btn" aria-describedby="method-help">{{ $code === 'cod' ? __('store-payment-preview.cash') : __('store-payment-preview.continue', ['method'=>__('store-payment-preview.'.$code)]) }}</button>
                <span role="status" aria-live="polite" data-stage-submit-status></span>
            </form>
        </article>
    @empty
        <p role="status">{{ __('store-payment-preview.none') }}</p>
    @endforelse
</section>
