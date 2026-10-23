<div class="store-payment-modal" data-payment-info-modal hidden>
    <button class="store-payment-modal-overlay" type="button" data-payment-info-close aria-label="{{ __('store.close') }}"></button>
    <section class="store-payment-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="store-payment-modal-title" tabindex="-1">
        <button class="store-payment-modal-close" type="button" data-payment-info-close aria-label="{{ __('store.close') }}"><x-store-icon name="close" size="21"/></button>
        <div class="store-payment-modal-header">
            <span class="store-payment-modal-logo" data-payment-info-logo></span>
            <span class="store-payment-modal-kicker">{{ __('store.payment_info_guide') }}</span>
            <h2 id="store-payment-modal-title" data-payment-info-title></h2>
            <p data-payment-info-description></p>
        </div>
        <div class="store-payment-modal-body">
            <p class="store-payment-modal-intro" data-payment-info-flow></p>
            <h3>{{ __('store.payment_info_how') }}</h3>
            <ol class="store-payment-modal-steps">
                @foreach(range(0, 2) as $step)
                    <li><span class="store-payment-modal-step-icon"><x-store-icon name="check" size="16"/></span><span data-payment-info-step="{{ $step }}"></span></li>
                @endforeach
            </ol>
            <div class="store-payment-modal-note"><x-store-icon name="shield" size="19"/><div><strong>{{ __('store.payment_info_note') }}</strong><p data-payment-info-note></p></div></div>
        </div>
        <div class="store-payment-modal-footer"><button class="btn" type="button" data-payment-info-close>{{ __('store.payment_info_done') }}</button></div>
    </section>
</div>
