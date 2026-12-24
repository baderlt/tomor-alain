<div class="storefront-progress" data-storefront-progress data-loading-text="{{ __('store.loading_page') }}"
    data-order-text="{{ __('store.processing_order') }}" role="status" aria-live="polite" aria-atomic="true">
    <span class="sr-only" data-progress-announcement></span>
    <span class="storefront-progress-track" aria-hidden="true" hidden></span>
    <section class="storefront-progress-cover" aria-hidden="true" hidden>
        <div class="storefront-progress-content">
            <img src="{{ !empty($storeSettings['logo']) ? app(\App\Services\ImageService::class)->url($storeSettings['logo'], 160) : asset('images/tomor-alain-logo.webp') }}"
                alt="" width="96" height="96" decoding="async" loading="lazy">
            <strong>{{ __('store.processing_order') }}</strong>
            <span class="storefront-progress-track"></span>
        </div>
    </section>
</div>
