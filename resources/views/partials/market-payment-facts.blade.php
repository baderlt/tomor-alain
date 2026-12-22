<dl class="stage-order-facts">
    <div><dt>{{ __('store-payment-preview.test_reference') }}</dt><dd><bdi data-payment-order>{{ $payment['order_number'] }}</bdi></dd></div>
    <div><dt>{{ __('store-payment-preview.market') }}</dt><dd>{{ __('admin.countries.'.$payment['country']) }}</dd></div>
    <div><dt>{{ __('store-payment-preview.method') }}</dt><dd>{{ __('store-payment-preview.'.$payment['method']) }}</dd></div>
    @if(isset($payment['payment_fee_amount']))<div><dt>{{ __('store-payment-preview.fee') }}</dt><dd><bdi data-payment-fee>{{ $payment['payment_fee_amount'] }} {{ $payment['currency'] }}</bdi></dd></div>@endif
    <div class="stage-order-total"><dt>{{ __('store-payment-preview.amount') }}</dt><dd><bdi data-payment-total>{{ $payment['amount'] }} {{ $payment['currency'] }}</bdi></dd></div>
</dl>
