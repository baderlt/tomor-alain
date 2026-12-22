@php
    $unit = $amounts['currency'];
@endphp
<dl class="stage-order-facts">
    @foreach(['regular_subtotal'=>'gross','discount_total'=>'discount','subtotal'=>'net','shipping_total'=>'shipping','payment_fee_amount'=>'fee','total'=>'total'] as $field => $label)
    <div @if($field === 'total')class="stage-order-total"@endif><dt>{{ __('store-order-preview.'.$label) }}</dt><dd><bdi data-order-amount="{{ $field }}">{{ ($amounts[$field] ?? null) === null ? __('store-order-preview.no_amount') : $amounts[$field].' '.$unit }}</bdi></dd></div>
    @endforeach
</dl>
