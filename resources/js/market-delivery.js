import { hideStorefrontProgress, showOrderProgress } from './storefront-activity';

const form = document.querySelector('[data-delivery-review-form]');
if (form) {
    const root = form.closest('[data-delivery-root]');
    const prefix = form.elements.contact_country;
    const submit = document.querySelector('button[form="checkout-order-form"]');
    const notice = form.querySelector('[data-delivery-error]');
    const noticeText = notice.querySelector('[data-delivery-error-text]');
    const refreshCheckout = notice.querySelector('[data-delivery-refresh]');
    const phoneReview = form.querySelector('[data-phone-review]');
    const staleCheckout = () => Object.assign(new Error(form.dataset.changed), { staleCheckout: true });
    const setButtonBusy = (busy) => {
        if (busy) submit.setAttribute('aria-busy', 'true');
        else submit.removeAttribute('aria-busy');
    };
    const confirmPhone = (phone) => {
        phoneReview.querySelector('[data-phone-review-number]').textContent = phone
            .replace(/^(\+971)(\d{1,2})(\d{3})(\d{4})$/, '$1 $2 $3 $4')
            .replace(/^(\+(?:968|974))(\d{4})(\d{4})$/, '$1 $2 $3');
        phoneReview.returnValue = '';
        return new Promise((resolve) => {
            phoneReview.showModal();
            phoneReview.addEventListener('close', () => resolve(phoneReview.returnValue), { once: true });
        });
    };
    phoneReview.querySelector('[data-phone-review-close]').addEventListener('click', () => phoneReview.close());
    phoneReview.querySelector('[data-phone-review-edit]').addEventListener('click', () => phoneReview.close('edit'));
    phoneReview.querySelector('[data-phone-review-confirm]').addEventListener('click', () => phoneReview.close('confirmed'));
    const syncPrefix = () => {
        form.querySelectorAll('[data-prefix]').forEach((flag) => { flag.hidden = flag.dataset.prefix !== prefix.value; });
        form.elements.phone.placeholder = prefix.value === 'AE' ? form.elements.phone.dataset.uaePlaceholder : '';
    };
    prefix.addEventListener('change', syncPrefix);
    syncPrefix();

    const setRevision = (value) => {
        document.querySelectorAll('input[name="cart_revision"]').forEach((input) => { input.value = value; });
    };
    const request = async (url, fields) => {
        const response = await fetch(url, {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(fields), cache: 'no-store', credentials: 'same-origin',
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            if (data.errors?.location_confirmed && Object.keys(data.errors).length === 1 && !fields.location_confirmed &&
                window.confirm(form.dataset.confirmPoint)) {
                return request(url, { ...fields, location_confirmed: '1' });
            }
            if (response.status === 419 || ['market_cart_changed', 'market_order_changed'].includes(data.code)) {
                throw staleCheckout();
            }
            const fieldError = Object.values(data.errors || {}).flat()[0];
            const message = response.status === 409 && data.code === 'market_cart_busy' ? data.message : null;
            throw new Error(fieldError || message || form.dataset.reviewRetry);
        }
        if (data.country !== root.dataset.current || data.currency !== root.dataset.currency || !data.revision || !data.available) {
            throw staleCheckout();
        }
        setRevision(data.revision);
        return data;
    };

    const original = submit.innerHTML;
    let refreshPending = false;
    let reviewPending = false;
    let submittingOrder = false;
    const snapshot = () => Object.fromEntries(new FormData(form));
    const showNotice = (message, cartLink = false) => {
        noticeText.textContent = message;
        refreshCheckout.hidden = !cartLink;
        notice.hidden = false;
        notice.scrollIntoView({ block: 'center' });
    };
    const draftPayload = () => {
        const fields = snapshot();
        return Object.fromEntries(['delivery_country', 'contact_country', 'phone', 'note', 'city', 'address',
            'postal_code', 'latitude', 'longitude', 'payment_method'].filter(name => name in fields).map(name => [name, fields[name]]));
    };
    const replaceCheckout = (payload, token) => {
        const refresh = document.createElement('form');
        refresh.method = 'POST';
        refresh.action = form.dataset.refreshUrl;
        refresh.hidden = true;
        for (const [name, value] of Object.entries({ ...payload, _token: token })) {
            const input = document.createElement('input');
            Object.assign(input, { type: 'hidden', name, value });
            refresh.append(input);
        }
        document.body.append(refresh);
        submittingOrder = true;
        refresh.submit();
    };
    const syncCheckout = async ({ onlyIfChanged = false } = {}) => {
        const response = await fetch(form.dataset.checkoutUrl, { cache: 'no-store', credentials: 'same-origin' });
        if (!response.ok) throw new Error(form.dataset.reviewRetry);
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const freshRoot = page.querySelector('[data-delivery-root]');
        const freshForm = page.querySelector('[data-delivery-review-form]');
        const freshToken = page.querySelector('meta[name="csrf-token"]')?.content;
        if (!freshRoot || !freshForm || !freshToken || page.querySelector('[data-checkout-blocked]')) {
            showNotice(form.dataset.cartReview, true);
            return false;
        }
        if (freshRoot.dataset.current !== root.dataset.current || freshRoot.dataset.currency !== root.dataset.currency) {
            replaceCheckout(draftPayload(), freshToken);
            return false;
        }
        const revision = freshForm.querySelector('input[name="cart_revision"]')?.value;
        const freshSummary = freshRoot.querySelector('[data-delivery-summary]');
        if (!revision || !freshSummary) throw new Error(form.dataset.reviewRetry);
        const paymentChoices = element => [...element.querySelectorAll('input[name="payment_method"]:not(:disabled)')].map(input => input.value).join(',');
        if (paymentChoices(form) !== paymentChoices(freshForm)) {
            replaceCheckout(draftPayload(), freshToken);
            return false;
        }
        if (onlyIfChanged && revision === form.elements.cart_revision.value) return false;

        const previousTotal = root.dataset.currentTotal;
        form.dataset.confirmed = freshForm.dataset.confirmed;
        document.querySelectorAll('input[name="_token"]').forEach(input => { input.value = freshToken; });
        document.querySelector('meta[name="csrf-token"]').content = freshToken;
        setRevision(revision);
        for (const key of ['subtotal', 'shippingFee', 'freeThreshold', 'freeCities', 'quoteRevision']) root.dataset[key] = freshRoot.dataset[key];
        root.querySelector('[data-delivery-summary]').replaceChildren(...freshSummary.childNodes);
        for (const selector of ['[data-cart-count]', '[data-cart-count-text]', '[data-cart-subtotal]', '[data-cart-drawer-content]']) {
            const old = [...document.querySelectorAll(selector)];
            const incoming = page.querySelectorAll(selector);
            old.forEach((element, index) => {
                if (incoming[index]) element.replaceChildren(...incoming[index].childNodes);
            });
        }
        root.dispatchEvent(new Event('checkout:quote-refreshed'));
        if (previousTotal !== root.dataset.currentTotal) {
            showNotice(form.dataset.totalUpdated.replace(':total', `${root.dataset.currentTotal} ${root.dataset.currency}`));
            return false;
        }
        return true;
    };
    form.addEventListener('checkout:refresh', async (event) => {
        event.preventDefault();
        if (submittingOrder) return;
        if (reviewPending) {
            refreshPending = true;
            return;
        }
        reviewPending = true;
        submit.disabled = true;
        try {
            await syncCheckout({ onlyIfChanged: true });
        } catch {
            showNotice(form.dataset.reviewRetry);
        } finally {
            reviewPending = false;
            if (!submittingOrder) {
                submit.disabled = false;
                hideStorefrontProgress();
            }
        }
    });
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted || !submittingOrder) return;
        submittingOrder = false;
        hideStorefrontProgress();
        submit.innerHTML = original;
        setButtonBusy(false);
        form.dispatchEvent(new Event('checkout:refresh', { cancelable: true }));
    });

    // Keep the server's signed, method-specific review and idempotency key out of editable inputs.
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submit.disabled || reviewPending) return;
        reviewPending = true;
        submit.disabled = true;
        setButtonBusy(true);
        notice.hidden = true;
        submit.textContent = submit.dataset.loadingLabel;
        const details = () => {
            const { cart_revision, _token, storefront_market, payment_method, ...delivery } = snapshot();
            return { payment_method, ...delivery };
        };
        const fields = details();
        const { payment_method, ...delivery } = fields;
        const marker = () => ({
            _token: form.elements._token.value, storefront_market: form.elements.storefront_market.value,
            cart_revision: form.elements.cart_revision.value,
        });
        let focusAfterReview;
        try {
            const review = async () => {
                if (form.dataset.confirmed !== '1') {
                    const confirmed = await request(form.dataset.confirmUrl, { ...marker(), country: marker().storefront_market });
                    if (!confirmed.confirmed) throw staleCheckout();
                    form.dataset.confirmed = '1';
                }
                return request(form.action, { ...marker(), ...delivery });
            };
            let result;
            try {
                result = await review();
            } catch (error) {
                if (!error.staleCheckout) throw error;
                if (!await syncCheckout()) return;
                if (JSON.stringify(fields) !== JSON.stringify(details())) throw new Error(form.dataset.draftChanged);
                result = await review();
            }
            if (!result.reviewed) throw new Error(form.dataset.reviewRetry);
            if (JSON.stringify(fields) !== JSON.stringify(details())) throw new Error(form.dataset.draftChanged);
            if (result.total !== root.dataset.currentTotal) {
                root.dataset.currentTotal = result.total;
                const total = result.total + ' ' + result.currency;
                root.querySelectorAll('[data-checkout-total]').forEach((node) => { node.textContent = total; });
                root.querySelector('[data-shipping-amount]').textContent = result.shipping.free ? root.dataset.freeLabel : result.shipping.fee + ' ' + result.currency;
                root.querySelector('[data-shipping-message]').hidden = true;
                throw new Error(form.dataset.totalUpdated.replace(':total', total));
            }
            let order;
            if (result.deliveryCanStageOrder) {
                const choice = result.marketPaymentPreview ? result.deliveryPaymentChoices[payment_method]
                    : payment_method === 'cod' && { key: result.deliveryStageKey, token: result.deliveryStageToken, amounts: result.deliveryStageAmounts };
                if (!choice || choice.amounts.total !== result.total || choice.amounts.currency !== result.currency) throw new Error(form.dataset.unavailable);
                order = { payment_method, order_review: choice.token, idempotency_key: choice.key };
            } else if (result.deliveryCanTestCod && payment_method === 'cod') {
                order = { payment_method, idempotency_key: result.deliveryOrderKey, phone: result.normalized_phone,
                    city: delivery.city, address: delivery.address, postal_code: delivery.postal_code || '', note: delivery.note || '' };
            } else {
                throw new Error(form.dataset.unavailable);
            }
            // Confirm the exact number already validated and bound to this order review.
            hideStorefrontProgress();
            submit.innerHTML = original;
            setButtonBusy(false);
            const decision = await confirmPhone(result.normalized_phone);
            if (decision !== 'confirmed') {
                focusAfterReview = decision === 'edit' ? form.elements.phone : submit;
                return;
            }
            if (refreshPending || result.revision !== form.elements.cart_revision.value) {
                refreshPending = false;
                if (await syncCheckout({ onlyIfChanged: true })) showNotice(form.dataset.draftChanged);
                return;
            }
            if (JSON.stringify(fields) !== JSON.stringify(details())) throw new Error(form.dataset.draftChanged);
            const finalForm = document.createElement('form');
            finalForm.method = 'POST';
            finalForm.action = form.dataset.orderUrl;
            for (const [name, value] of Object.entries({ ...marker(), ...order })) {
                const input = document.createElement('input');
                Object.assign(input, { type: 'hidden', name, value });
                finalForm.append(input);
            }
            document.body.append(finalForm);
            showOrderProgress();
            finalForm.submit();
            submittingOrder = true;
        } catch (error) {
            showNotice(error instanceof TypeError || error.staleCheckout ? form.dataset.reviewRetry : error.message || form.dataset.reviewRetry);
        } finally {
            reviewPending = false;
            if (!submittingOrder) {
                hideStorefrontProgress();
                submit.disabled = false;
                setButtonBusy(false);
                submit.innerHTML = original;
                focusAfterReview?.focus();
                if (refreshPending) {
                    refreshPending = false;
                    form.dispatchEvent(new Event('checkout:refresh', { cancelable: true }));
                }
            }
        }
    });
}
