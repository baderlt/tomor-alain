@props(['name', 'variant', 'quantity', 'image', 'total'])

<div {{ $attributes->class('receipt-item') }}>
    <span class="summary-item-image">
        @if($image)
            <img src="{{ app(\App\Services\ImageService::class)->url($image, 160) }}" alt="{{ $name }}" loading="lazy" decoding="async" width="58" height="58" data-product-image-fallback>
        @else
            <span>{{ mb_substr($name, 0, 1) }}</span>
        @endif
    </span>
    <span class="summary-item-copy">{{ $name }} @if($variant) — {{ $variant }} @endif × {{ $quantity }}</span>
    <strong>{{ $total }}</strong>
</div>
