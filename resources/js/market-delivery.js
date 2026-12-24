import { hideStorefrontProgress, showOrderProgress } from './storefront-activity';

const form = document.querySelector('[data-delivery-review-form]');
if (form) {
    const root = form.closest('[data-delivery-root]');
    const prefix = form.elements.contact_country;
    const submit = document.querySelector('button[form="checkout-order-form"]');
    const notice = form.querySelector('[data-delivery-error]');
    const phoneReview = form.querySelector('[data-phone-review]');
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
            throw new Error(Object.values(data.errors || {}).flat()[0] || form.dataset.changed);
        }
        if (data.country !== root.dataset.current || data.currency !== root.dataset.currency || !data.revision || !data.available) {
            throw new Error(form.dataset.changed);
        }
        setRevision(data.revision);
        return data;
    };

    // Keep the server's signed, method-specific review and idempotency key out of editable inputs.
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submit.disabled) return;
        submit.disabled = true;
        showOrderProgress();
        notice.hidden = true;
        const original = submit.innerHTML;
        submit.textContent = submit.dataset.loadingLabel;
        const snapshot = () => {
            const fields = Object.fromEntries(new FormData(form));
            delete fields.cart_revision;
            return fields;
        };
        const fields = snapshot();
        const { _token, storefront_market, payment_method, ...delivery } = fields;
        const marker = () => ({ _token, storefront_market, cart_revision: form.elements.cart_revision.value });
        let submittingOrder = false;
        let focusAfterReview;
        try {
            if (form.dataset.confirmed !== '1') {
                const confirmed = await request(form.dataset.confirmUrl, { ...marker(), country: storefront_market });
                if (!confirmed.confirmed) throw new Error(form.dataset.changed);
                form.dataset.confirmed = '1';
            }
            const result = await request(form.action, { ...marker(), ...delivery });
            if (!result.reviewed || JSON.stringify(fields) !== JSON.stringify(snapshot())) throw new Error(form.dataset.changed);
            if (result.total !== root.dataset.currentTotal) {
                root.dataset.currentTotal = result.total;
                root.querySelectorAll('[data-checkout-total]').forEach((node) => { node.textContent = result.total + ' ' + result.currency; });
                root.querySelector('[data-shipping-amount]').textContent = result.shipping.free ? root.dataset.freeLabel : result.shipping.fee + ' ' + result.currency;
                throw new Error(form.dataset.changed);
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
            const decision = await confirmPhone(result.normalized_phone);
            if (decision !== 'confirmed') {
                focusAfterReview = decision === 'edit' ? form.elements.phone : submit;
                return;
            }
            if (JSON.stringify(fields) !== JSON.stringify(snapshot()) || result.revision !== form.elements.cart_revision.value) {
                throw new Error(form.dataset.changed);
            }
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
            notice.textContent = error instanceof TypeError ? form.dataset.changed : error.message;
            notice.hidden = false;
            notice.scrollIntoView({ block: 'center' });
        } finally {
            if (!submittingOrder) {
                hideStorefrontProgress();
                submit.disabled = false;
                submit.innerHTML = original;
                focusAfterReview?.focus();
            }
        }
    });
}
