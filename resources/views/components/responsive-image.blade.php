@props([
    'path',
    'alt' => '',
    'width' => 480,
    'height' => 480,
    'widths' => [160, 480, 800, 1200],
    'sizes' => '100vw',
    'loading' => 'lazy',
    'fetchpriority' => null,
    'class' => null,
])
@php
    $imageService = app(\App\Services\ImageService::class);
    $availableWidths = collect($widths)
        ->map(fn ($candidate) => (int) $candidate)
        ->filter(fn (int $candidate) => $candidate > 0)
        ->unique()
        ->sort()
        ->values();
    $sourceWidth = $availableWidths->first(fn (int $candidate) => $candidate >= (int) $width)
        ?? $availableWidths->last()
        ?? (int) $width;
@endphp
<img
    src="{{ $imageService->url($path, $sourceWidth) }}"
    srcset="{{ $imageService->srcset($path, $availableWidths->all()) }}"
    sizes="{{ $sizes }}"
    alt="{{ $alt }}"
    width="{{ $width }}"
    height="{{ $height }}"
    decoding="async"
    @if($loading) loading="{{ $loading }}" @endif
    @if($fetchpriority) fetchpriority="{{ $fetchpriority }}" @endif
    @if($class) class="{{ $class }}" @endif
    {{ $attributes->except(['path', 'alt', 'width', 'height', 'widths', 'sizes', 'loading', 'fetchpriority', 'class']) }}
>
