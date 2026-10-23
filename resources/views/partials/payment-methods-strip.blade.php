@if($methods->isNotEmpty())
<div class="store-payment-strip store-payment-strip-{{ $context }}" data-payment-strip="{{ $context }}">
    @if($context !== 'footer')
        <div class="store-payment-heading"><h2>{{ __('store.available_payment_methods') }}</h2><p>{{ __('store.available_payment_methods_hint') }}</p></div>
    @else
        <h2>{{ __('store.footer_payment_methods') }}</h2>
    @endif
    <div class="store-payment-row">
        @foreach($methods as $method)
            <button type="button" class="store-payment-card store-payment-card-{{ $method['code'] }}" data-payment-info-open data-payment-code="{{ $method['code'] }}"
                data-payment-name="{{ $method['title'] }}" data-payment-description="{{ $method['description'] }}"
                data-payment-flow="{{ $method['flow'] }}" data-payment-note="{{ $method['note'] }}"
                data-payment-step-one="{{ $method['steps'][0] }}" data-payment-step-two="{{ $method['steps'][1] }}" data-payment-step-three="{{ $method['steps'][2] }}"
                aria-haspopup="dialog" aria-label="{{ __('store.payment_info_about', ['method' => $method['title']]) }}">
                @if($context !== 'footer')<span class="store-payment-card-main">@endif
                    @if($method['logo'])<span class="store-payment-logo"><img src="{{ $context === 'footer' && $method['footer_logo'] ? $method['footer_logo'] : $method['logo'] }}" alt="" loading="lazy" width="{{ $context === 'footer' && $method['footer_logo'] ? 62 : $method['logo_size'][0] }}" height="{{ $context === 'footer' && $method['footer_logo'] ? 40 : $method['logo_size'][1] }}"></span>
                    @else<span class="store-payment-logo store-payment-cod-icon"><x-store-icon name="truck" size="26"/></span>@endif
                    @if($context !== 'footer')
                        <span class="store-payment-copy"><strong>{{ $method['title'] }}</strong><small>{{ $method['description'] }}</small></span>
                        <span class="store-payment-action" aria-hidden="true"><x-store-icon :name="app()->getLocale() === 'ar' ? 'chevron-left' : 'chevron-right'" size="19"/></span>
                    @endif
                @if($context !== 'footer')
                    </span>
                    <span class="store-payment-card-benefits">
                        @foreach($method['benefits'] as $benefit)
                            <span class="store-payment-benefit"><span class="store-payment-benefit-icon"><x-store-icon :name="$benefit['icon']" size="16"/></span><span>{{ $benefit['text'] }}</span></span>
                        @endforeach
                    </span>
                @endif
            </button>
        @endforeach
    </div>
</div>
@endif
