<style>
    .storefront .checkout-layout,.storefront .contact-layout{display:grid;align-items:start;gap:30px;padding-block:65px}
    .storefront .checkout-layout{grid-template-columns:minmax(0,1fr) 400px;gap:24px;max-width:1220px}
    .storefront .contact-layout{grid-template-columns:minmax(280px,.7fr) minmax(0,1.3fr)}
    .storefront .checkout-form{min-width:0;padding:36px;border:1px solid #e5ded2;border-radius:24px;background:#fff;box-shadow:0 20px 60px rgba(42,32,16,.075)}
    .storefront .checkout-form h1{margin-bottom:28px;font-size:clamp(1.8rem,3vw,2.7rem)}.storefront .checkout-form h3{display:flex;align-items:center;gap:10px;margin:32px 0 15px;font-size:1.18rem}.storefront .checkout-form h3::after{height:1px;flex:1;background:#eee7dc;content:""}
    .storefront .checkout-payment-notice{margin:0 0 20px;padding:14px 16px;border:1px solid #e9d6a8;border-radius:14px;background:#fff9ec;color:#704c13;font-weight:700;line-height:1.6}
    .storefront [data-delivery-refresh]:not([hidden]){display:block;width:fit-content;margin-top:6px;text-decoration:underline;text-underline-offset:3px}
    .storefront .checkout-submit-bar .btn[aria-busy="true"]::before{content:"";width:1em;height:1em;border:2px solid currentColor;border-inline-end-color:transparent;border-radius:50%;animation:store-spin .75s linear infinite}
    .storefront .tabby-checkout-details{grid-column:1/-1;min-width:0;padding:18px;border:1px solid #bde9ca;border-radius:16px;background:#f5fff7}
    .storefront .tabby-checkout-details[hidden]{display:none}
    .storefront .tabby-checkout-details h4{margin:0 0 5px;color:#164b2c;font-size:1rem}
    .storefront .tabby-checkout-details>p{margin:0;color:#41604d;font-size:.83rem;line-height:1.5}
    .storefront .tabby-checkout-details .tabby-checkout-fallback{margin-top:12px;padding:10px 12px;border-radius:10px;background:#e7f7ec}
    .storefront .tabby-checkout-snippet{min-height:120px;padding:12px 0 0}
    .storefront .payment-choice-tabby .payment-choice-title,.storefront .payment-choice-tamara .payment-choice-title{flex-wrap:wrap;white-space:normal}
    @media(max-width:560px){.storefront .checkout-form .payment-choice-tabby,.storefront .checkout-form .payment-choice-tamara{height:auto;min-height:72px}.storefront .payment-choice-tabby .payment-choice-title,.storefront .payment-choice-tamara .payment-choice-title{white-space:normal;overflow:visible}}
    .storefront .form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:17px}.storefront .form-grid .full{grid-column:1/-1}
    .storefront .checkout-form label{display:grid;gap:7px;color:var(--store-ink);font-weight:700}
    .storefront .checkout-form input,.storefront .checkout-form select,.storefront .checkout-form textarea{width:100%;border:1px solid var(--store-line);border-radius:11px;padding:12px 13px;background:#fbfaf8;color:var(--store-ink);outline:0}
    .storefront .checkout-form textarea{min-height:112px;resize:vertical}
    .storefront .checkout-form input:focus,.storefront .checkout-form select:focus,.storefront .checkout-form textarea:focus{border-color:var(--primary);background:#fff;box-shadow:0 0 0 4px color-mix(in srgb,var(--primary) 13%,transparent)}
    .storefront .checkout-phone-field{display:flex;align-items:stretch;min-width:0;border:1px solid var(--store-line);border-radius:11px;background:#fbfaf8;overflow:hidden}
    .storefront .checkout-phone-prefix{display:flex;align-items:center;gap:9px;flex-shrink:0;padding:0 12px;border-right:1px solid var(--store-line);white-space:nowrap}
    .storefront .checkout-phone-prefix svg{flex-shrink:0;border:1px solid #e5e7eb;border-radius:2px}
    .storefront .checkout-form .checkout-phone-input{min-width:0;flex:1;border:0;border-radius:0;direction:ltr;text-align:left}
    .storefront .checkout-phone-field:focus-within{border-color:var(--primary);box-shadow:0 0 0 4px color-mix(in srgb,var(--primary) 13%,transparent)}
    .storefront .checkout-form .checkout-phone-input:focus{box-shadow:none}
    .storefront .payment-methods-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.storefront .checkout-form .payment-choice{position:relative;display:grid;grid-template-columns:auto minmax(0,1fr);align-items:center;gap:11px;min-height:68px;margin:0;padding:12px 15px;border:1px solid #e3e7ed;border-radius:17px;background:#fff;box-shadow:0 8px 24px rgba(15,23,42,.035);cursor:pointer;transition:border-color .2s,box-shadow .2s,transform .2s,background .2s}
    .storefront .checkout-form .payment-choice:hover{border-color:#bdc9da;box-shadow:0 12px 28px rgba(15,23,42,.07);transform:translateY(-1px)}
    .storefront .checkout-form .payment-choice>input{width:20px;height:20px;margin:0;accent-color:#1468d8}
    .storefront .payment-choice-copy{min-width:0;display:grid;gap:3px}.storefront .payment-choice-copy strong{display:flex;align-items:center;gap:7px;color:#111827;font-size:1rem}.storefront .payment-choice-copy strong .store-icon{flex:0 0 auto}.storefront .payment-choice-copy small{color:#667085;font-weight:400;line-height:1.5}.storefront .payment-choice-cod .store-icon{color:#9a6a12}.storefront .payment-choice-myfatoorah .store-icon{color:#1468d8}.storefront .checkout-form .payment-choice-cod{border-color:#ccba8a}
    .storefront .checkout-form .payment-choice-myfatoorah:has(input:checked){border-color:#1468d8;background:linear-gradient(135deg,#f8fbff,#eef6ff);box-shadow:0 0 0 2px rgba(20,104,216,.12),0 16px 34px rgba(16,77,159,.12)}.storefront .checkout-form .payment-choice-myfatoorah:has(input:checked) .payment-choice-copy strong{color:#0b4d9f}
    .storefront .checkout-form .payment-choice-cod:has(input:checked){border-color:var(--primary);background:#fffbf2;box-shadow:0 0 0 2px color-mix(in srgb,var(--primary) 14%,transparent)}
    .storefront .checkout-form .payment-choice-disabled{cursor:not-allowed;opacity:.72;transform:none;box-shadow:none}.storefront .checkout-form .payment-choice-disabled>em{position:absolute;top:7px;inset-inline-end:7px;padding:3px 7px;border-radius:999px;background:#fee2e2;color:#991b1b;font-size:.66rem;font-style:normal;font-weight:800}
    .storefront .payment-provider-logo{display:block;max-width:112px;max-height:35px;width:auto;height:auto;object-fit:contain;flex:0 0 auto}
    .storefront .checkout-form .payment-choice-tabby{border-color:#a8ecc0;background:#eaffef}.storefront .checkout-form .payment-choice-tamara{border-color:#edc6df;background:linear-gradient(115deg,#fff0dc,#fce7ee 58%,#f3e9fb)}
    .storefront .checkout-form .payment-choice-tabby:has(input:checked){border-color:#2dc766;background:#d9ffe4;box-shadow:0 0 0 2px rgba(45,199,102,.13)}.storefront .checkout-form .payment-choice-tamara:has(input:checked){border-color:#bd80b8;background:linear-gradient(115deg,#ffe8ca,#fbd8e8 58%,#eadcf8);box-shadow:0 0 0 2px rgba(189,128,184,.14)}
    .storefront .checkout-form .payment-choice-minimum{border-style:solid}.storefront .payment-minimum-caption{color:#8c4c20;font-size:.76rem;font-weight:700}.storefront .payment-minimum-caption[hidden]{display:none}
    body.checkout-details-open{overflow:hidden}.storefront .checkout-details-modal{position:fixed;z-index:140;inset:0;display:grid;place-items:center;padding:20px;opacity:0;pointer-events:none;transition:opacity .2s ease}.storefront .checkout-details-modal[hidden],.storefront .checkout-details-fields>[hidden]{display:none}.storefront .checkout-details-modal.visible{opacity:1;pointer-events:auto}
    .storefront .checkout-details-overlay{position:absolute;inset:0;width:100%;height:100%;border:0;background:rgba(18,15,10,.58);backdrop-filter:blur(5px)}.storefront .checkout-details-dialog{position:relative;width:min(450px,100%);max-height:calc(100dvh - 40px);overflow-y:auto;padding:28px;border:1px solid var(--store-line);border-radius:22px;background:#fff;box-shadow:0 28px 80px rgba(0,0,0,.25);outline:0;transform:translateY(14px);transition:transform .22s ease}.storefront .checkout-details-modal.visible .checkout-details-dialog{transform:translateY(0)}
    .storefront .checkout-details-close{position:absolute;top:14px;inset-inline-end:14px;width:38px;height:38px;display:grid;place-items:center;border:1px solid var(--store-line);border-radius:50%;background:#fff;color:var(--store-ink)}.storefront .checkout-details-dialog h2{margin:0 0 8px;padding-inline-end:44px;font-size:1.55rem}.storefront .checkout-details-dialog>p{margin:0 0 20px;color:var(--store-muted);font-size:.9rem;line-height:1.6}.storefront .checkout-details-fields{display:grid;gap:14px}.storefront .checkout-details-continue{width:100%;min-height:48px;margin-top:22px}.storefront .checkout-details-noscript{display:grid;gap:14px;margin-top:14px}
    .storefront .checkout-minimum-dialog{width:min(480px,100%)}.storefront .checkout-minimum-symbol{width:58px;height:58px;display:grid;place-items:center;margin-bottom:16px;border-radius:19px;background:linear-gradient(135deg,#e2ffe9,#ffe3e9);color:#256c3e}.storefront .checkout-minimum-kicker{display:block;margin-bottom:7px;color:#9a6120;font-size:.72rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase}.storefront .checkout-minimum-dialog h2{font-size:1.6rem;line-height:1.3}.storefront .checkout-minimum-amounts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:20px 0 12px}.storefront .checkout-minimum-amounts>div{display:grid;gap:5px;padding:15px;border:1px solid #ece7df;border-radius:14px;background:#fbfaf8}.storefront .checkout-minimum-amounts small{color:var(--store-muted);font-size:.76rem}.storefront .checkout-minimum-amounts strong{color:var(--store-ink);font-size:1.05rem;overflow-wrap:anywhere}.storefront .checkout-minimum-amounts>div:last-child{border-color:#eac994;background:#fff8eb}.storefront .checkout-minimum-dialog>.checkout-minimum-remaining{margin:0 0 18px;color:#86521e;font-size:.88rem;font-weight:700}.storefront .checkout-minimum-shop{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;min-height:48px}.storefront .checkout-minimum-back{display:block;width:100%;margin-top:10px;padding:10px;border:0;background:transparent;color:var(--store-muted);font:inherit;font-size:.85rem;font-weight:700;cursor:pointer}.storefront .checkout-minimum-back:hover{text-decoration:underline}
    @media(prefers-reduced-motion:reduce){.storefront .checkout-details-modal,.storefront .checkout-details-dialog{transition:none}}
    .storefront .checkout-location-picker{display:grid;gap:8px;padding:12px;border:1px solid color-mix(in srgb,var(--primary) 28%,var(--store-line));border-radius:14px;background:color-mix(in srgb,var(--primary) 4%,#fff)}
    .storefront .checkout-location-picker>div{display:grid;gap:2px}.storefront .checkout-location-picker small{color:var(--store-muted);font-weight:500}.storefront .checkout-location-heading{padding-inline:2px}.storefront .checkout-location-heading strong{font-size:.95rem}.storefront .checkout-location-heading small{font-size:.75rem}
    .storefront .checkout-map-panel{display:grid;gap:7px}.storefront .checkout-map-panel[hidden],.storefront .checkout-manual-fields[hidden]{display:none}
    .storefront .checkout-location-map{height:250px;overflow:hidden;border:1px solid var(--store-line);border-radius:11px;background:#e8eee8;direction:ltr;z-index:0}.storefront .checkout-location-map .leaflet-control-attribution{font-size:8px}
    .storefront .delivery-country-dialog{position:fixed;inset:0;width:min(450px,calc(100% - 24px));height:fit-content;margin:auto;transform:none;color:var(--store-ink)}
    .storefront .delivery-country-dialog::backdrop{background:rgba(18,15,10,.55)}
    .storefront .delivery-country-dialog h2{padding-inline-end:0}
    .storefront .delivery-country-actions{display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:12px}
    .storefront .checkout-phone-dialog {
        width:min(30rem,calc(100% - 24px)); max-height:calc(100dvh - 24px); margin:auto; overflow:auto;
        padding:clamp(16px,5vw,30px); border:1px solid var(--store-line); border-radius:22px;
        background:#fffdf8; color:var(--store-ink); box-shadow:0 24px 70px rgb(28 19 7 / 28%);
    }
    .storefront .checkout-phone-dialog::backdrop{background:rgb(28 22 13 / 62%);backdrop-filter:blur(6px)}
    .storefront .checkout-phone-review-heading{display:flex;align-items:center;justify-content:space-between;gap:12px}
    .storefront .checkout-phone-review-heading h2{margin:0;font-size:clamp(1.22rem,4.7vw,1.7rem);line-height:1.25}
    .storefront .checkout-phone-review-close {
        display:grid; place-items:center; flex:0 0 44px; height:44px; padding:0;
        border:1px solid var(--store-line); border-radius:50%; background:#fff; color:inherit;
    }
    .storefront .checkout-phone-dialog>p{margin:10px 0 20px;color:var(--store-muted);font-size:.94rem;line-height:1.6}
    .storefront .checkout-phone-review-field {
        display:grid; grid-template-columns:minmax(0,1fr) auto; gap:8px 12px; align-items:center; padding:12px;
        border:1px solid var(--store-line); border-inline-start:3px solid var(--primary); border-radius:12px; background:#f7f2e9;
    }
    .storefront .checkout-phone-review-label{display:block;color:var(--store-muted);font-size:.78rem}
    .storefront .checkout-phone-review-number {
        display:block; color:var(--store-ink); font-size:clamp(.98rem,4.4vw,1.25rem); font-weight:800;
        font-variant-numeric:tabular-nums; text-align:left; white-space:nowrap;
    }
    [dir=rtl] .checkout-phone-review-field .checkout-phone-review-number{text-align:right}
    .storefront .checkout-phone-review-edit {
        min-height:44px; padding:4px; border:0; color:inherit; background:transparent; font-weight:700;
        font-size:.84rem; text-decoration:underline; text-underline-offset:4px;
    }
    .storefront .checkout-phone-review-confirm{width:100%;min-height:50px;margin-top:20px;justify-content:center}
    .storefront .checkout-phone-review-heading button:focus-visible,.storefront .checkout-phone-review-field button:focus-visible {
        outline:2px solid #87560a; outline-offset:2px;
    }
    .storefront .checkout-map-marker{border:0;background:transparent}.storefront .checkout-map-marker>span{position:relative;width:34px;height:34px;display:block;border:3px solid #fff;border-radius:50% 50% 50% 0;background:var(--primary);box-shadow:0 5px 14px rgba(0,0,0,.32);transform:rotate(-45deg)}.storefront .checkout-map-marker>span::after{position:absolute;inset:8px;border-radius:50%;background:#fff;content:""}
    .storefront .map-selection-hint{display:block;text-align:center;font-size:.73rem}.storefront .checkout-manual-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:17px;padding:18px;border:1px solid color-mix(in srgb,var(--primary) 28%,var(--store-line));border-radius:14px;background:#fff}.storefront .checkout-manual-fields .location-mode-button{grid-column:1/-1}
    .storefront .location-picker-button{min-height:42px;display:flex;align-items:center;justify-content:center;gap:7px;border:1px solid var(--primary);border-radius:10px;background:#fff;color:var(--store-ink);font-size:.85rem;font-weight:800}
    .storefront .location-picker-button:hover{background:color-mix(in srgb,var(--primary) 10%,#fff)}.storefront .location-picker-button:disabled{cursor:wait;opacity:.65}
    .storefront .location-picker-primary{min-height:46px;background:var(--primary);margin-block:3px 6px}.storefront .location-picker-primary:hover{background:color-mix(in srgb,var(--primary) 82%,#fff)}
    .storefront .location-picker-status{min-height:1.4em;margin:0;color:var(--primary);font-size:.78rem;font-weight:800}.storefront .location-map-link{width:fit-content;color:var(--primary);font-size:.8rem;font-weight:800;text-decoration:underline;text-underline-offset:3px}
    .storefront [data-delivery-root] .location-picker-status:empty{margin:0;min-height:0}
    .storefront .location-mode-button{min-height:42px;border:0;background:transparent;color:var(--store-muted);font-size:.8rem;font-weight:800;text-decoration:underline;text-underline-offset:4px}
    .storefront .location-choice-divider{display:flex;align-items:center;gap:10px;color:var(--store-muted);font-size:.75rem;font-weight:700}.storefront .location-choice-divider::before,.storefront .location-choice-divider::after{height:1px;flex:1;background:var(--store-line);content:""}
    .storefront .field-error{color:var(--store-danger);font-size:.75rem}.storefront .btn-wide{width:100%}
    .storefront .checkout-sidebar{position:sticky;top:154px;display:grid;gap:12px;min-width:0}.storefront .order-box{position:relative;min-width:0;overflow:hidden;padding:28px;border:1px solid #e4dccf;border-radius:24px;background:#fff;box-shadow:0 20px 60px rgba(42,32,16,.075)}.storefront .order-box::before{position:absolute;inset:0 0 auto;height:4px;background:linear-gradient(90deg,var(--primary),var(--secondary));content:""}
    .storefront .order-box h2{margin-bottom:18px;font-size:1.45rem}.storefront .order-box>div,.storefront .order-receipt>div{display:flex;justify-content:space-between;gap:15px;padding:14px 0;border-bottom:1px solid var(--store-line)}
    .storefront .order-box>[data-payment-fee-row][hidden]{display:none}
    .storefront .order-total{margin-bottom:16px;font-size:1.18rem}.storefront .order-total strong{font-size:1.28rem}
    .storefront .checkout-submit-bar{display:grid;grid-template-columns:auto minmax(0,1fr);align-items:center;gap:16px;padding:14px;border:1px solid #e4dccf;border-radius:18px;background:#fff;box-shadow:0 14px 36px rgba(42,32,16,.08)}
    .storefront .checkout-submit-bar>span{display:grid;min-width:100px}.storefront .checkout-submit-bar small{color:var(--store-muted);font-weight:700}.storefront .checkout-submit-bar strong{font-size:1rem;white-space:nowrap}.storefront .checkout-submit-bar .btn{width:100%;min-width:0;min-height:50px}
    .contact-card{padding:34px;border-radius:var(--store-radius);background:radial-gradient(circle at 80% 15%,rgba(255,194,54,.25),transparent 28%),var(--store-dark);color:#fff;box-shadow:var(--store-shadow)}
    .contact-card h2{font-size:clamp(2rem,4vw,3.2rem)}.contact-card p{color:#c7bdaf}.contact-card>a{width:fit-content;display:flex;align-items:center;gap:8px;margin-top:11px;color:#fff}
    .order-success-section{min-height:65vh;display:grid;place-items:center;padding:75px 0;background:linear-gradient(145deg,#fbf8f1,#f1eadc)}
    .order-success-section .success-card{width:min(720px,100%);margin-inline:auto;padding:50px;border:1px solid var(--store-line);border-radius:25px;background:#fff;text-align:center;box-shadow:var(--store-shadow)}
    .order-success-section .success-icon{width:70px;height:70px;display:grid;place-items:center;margin:0 auto 18px;border-radius:50%;background:#e4f7e9;color:var(--store-success)}
    .payment-failed-actions{display:flex;align-items:center;justify-content:center;gap:12px;margin-top:22px;flex-wrap:wrap}.payment-failed-actions form{margin:0}.storefront .payment-whatsapp-button{background:#20b958;color:#fff;box-shadow:0 12px 28px rgba(32,185,88,.22)}.storefront .payment-whatsapp-button:hover{background:#179c49;color:#fff;box-shadow:0 17px 35px rgba(32,185,88,.3)}
    .payment-failed-actions [data-payment-action-status]:empty{display:none}
    .order-success-section .order-receipt{margin:25px 0;text-align:start}
    .checkout-summary-item,.receipt-item{display:grid!important;grid-template-columns:58px minmax(0,1fr) auto;align-items:center;gap:12px}
    .summary-item-image{width:58px;height:58px;display:grid;place-items:center;overflow:hidden;border-radius:14px;background:var(--store-soft);color:var(--primary);font-weight:900}.summary-item-image img{width:100%;height:100%;object-fit:cover}.summary-item-copy{min-width:0;text-align:start}
    @media(max-width:1000px) and (min-width:801px){.storefront .checkout-layout{grid-template-columns:minmax(0,1fr) 340px}.storefront .payment-methods-grid{grid-template-columns:1fr}}
    @media(max-width:800px){.storefront .checkout-layout,.storefront .contact-layout{grid-template-columns:1fr}.storefront .checkout-layout{padding-block:18px}.storefront .contact-layout{padding-block:42px}.storefront .checkout-sidebar{position:static}.storefront .payment-methods-grid{grid-template-columns:1fr}.storefront .checkout-form{padding:30px 24px}.storefront .order-box{position:static}}
    @media(max-width:560px){.checkout-page{padding-bottom:88px}.storefront .checkout-form{padding:6px 18px}.order-success-section .success-card{padding:25px 18px}.storefront .form-grid,.storefront .checkout-manual-fields{grid-template-columns:1fr}.checkout-page .checkout-form label.full>textarea[name="note"]{height:86px;min-height:86px}.storefront .checkout-location-picker{padding:10px}.storefront .checkout-location-heading small{display:none}.storefront .checkout-location-map{height:210px}.storefront .map-selection-hint{display:none}.storefront .location-mode-button{min-height:34px}.storefront .checkout-form .payment-choice{gap:8px;height:62px;min-height:62px;padding:9px 11px}.storefront .payment-choice-copy{gap:2px}.storefront .payment-choice-copy strong,.storefront .payment-choice-copy small{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.storefront .payment-choice-copy strong{font-size:.88rem;line-height:1.3}.storefront .payment-choice-copy small{font-size:.72rem;line-height:1.3}.checkout-summary-item,.receipt-item{grid-template-columns:50px minmax(0,1fr)}.checkout-summary-item>strong,.receipt-item>strong{grid-column:2}.summary-item-image{width:50px;height:50px}.storefront .checkout-submit-bar{position:fixed;z-index:55;inset-inline:12px;bottom:12px;display:flex;padding:8px 10px;border-color:color-mix(in srgb,var(--primary) 38%,var(--store-line));border-radius:15px}.storefront .checkout-submit-bar>span{min-width:0}.storefront .checkout-submit-bar small{font-size:.65rem}.storefront .checkout-submit-bar strong{font-size:.86rem;white-space:nowrap}.storefront .checkout-submit-bar .btn{min-width:0;flex:1;padding-inline:14px}.checkout-page .whatsapp-button{bottom:88px}}
    @media(max-width:560px){.payment-failed-actions,.payment-failed-actions form,.payment-failed-actions .btn{width:100%}}
    @media(max-width:560px){.storefront .checkout-details-modal{padding:12px}.storefront .checkout-details-dialog{width:100%;max-height:calc(100dvh - 24px);padding:24px 20px}.storefront .payment-provider-logo{max-width:96px;max-height:30px}}
    @media(max-width:560px){.storefront .checkout-form .payment-choice-minimum{height:auto;min-height:66px}}
    .storefront .payment-choice [data-payment-fee-notice]{color:#344054;font-size:.75rem;font-weight:600;line-height:1.4;white-space:normal;overflow:visible;text-overflow:clip}
    @media(max-width:560px){.checkout-page .checkout-form .payment-choice:has([data-payment-fee-notice]:not([hidden])){height:auto;min-height:62px}}
</style>
