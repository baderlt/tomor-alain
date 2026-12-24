// Loopback-only acceptance test with a seeded preview. Final order requests are intercepted.
const assert = require('node:assert/strict');
const { chromium } = require(process.env.TOMOR_PLAYWRIGHT || 'playwright-core');
const base = process.env.TOMOR_DEMO_URL || 'http://127.0.0.1:8040';
if (!/^http:\/\/(?:localhost|127\.0\.0\.1):[0-9]+$/.test(base)) throw Error('Loopback preview only');

async function verifyMarket(browser, { country, method, phone, corrected, normalized }) {
    const context = await browser.newContext({ viewport: { width: 390, height: 850 }, reducedMotion: 'reduce' });
    let orderRequests = 0;
    try {
        await context.route('**/*', (route) => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.origin !== base) return route.abort();
            if (request.method() === 'GET') return route.continue();
            if (url.pathname === '/checkout/market/order' || url.pathname === '/checkout') {
                orderRequests++;
                return route.fulfill({ status: 200, body: 'Order request intercepted' });
            }
            if (/^\/(cart\/phase12-dates|storefront\/country|checkout\/delivery\/(country|review))$/.test(url.pathname)) {
                return route.continue();
            }
            return route.abort();
        });
        const page = await context.newPage();
        page.setDefaultTimeout(10000);
        await page.goto(base + '/products/phase12-dates');
        await page.locator('[data-market-picker] summary:visible').first().click();
        await Promise.all([page.waitForNavigation(), page.locator(`[data-market-picker] button[value="${country}"]:visible`).first().click()]);
        await page.goto(base + '/products/phase12-dates');
        await Promise.all([
            page.waitForResponse(response => new URL(response.url()).pathname === '/cart/phase12-dates' && response.ok()),
            page.locator('[data-add-cart-button]:visible').first().click(),
        ]);
        await page.goto(base + '/checkout');
        await page.locator('[data-use-manual-address]').click();
        const city = page.locator('#checkout-order-form [name="city"]');
        if (country === 'AE') await city.selectOption('دبي');
        else await city.fill(country === 'QA' ? 'Doha' : 'Muscat');
        await page.locator('#checkout-order-form [name="address"]').fill('Fixture Street, Building 12');
        await page.locator(`#checkout-order-form [name="payment_method"][value="${method}"]`).check();

        const field = page.locator('#checkout-order-form [name="phone"]');
        const dialog = page.locator('[data-phone-review]');
        const number = dialog.locator('[data-phone-review-number]');
        const submit = page.locator('button[form="checkout-order-form"][type="submit"]');
        const review = () => page.waitForResponse(response => new URL(response.url()).pathname === '/checkout/delivery/review');
        await field.fill('123');
        const [invalid] = await Promise.all([review(), submit.click()]);
        assert.equal(invalid.status(), 422);
        await page.locator('[data-delivery-error]').waitFor({ state: 'visible' });
        assert.equal(await dialog.isVisible(), false);
        assert.equal(orderRequests, 0);

        await field.fill(phone);
        const [first] = await Promise.all([review(), submit.click()]);
        assert.equal(first.status(), 200);
        await dialog.waitFor({ state: 'visible' });
        assert.equal(await number.innerText(), (await first.json()).normalized_phone);
        assert.equal(await number.getAttribute('dir'), 'ltr');
        await dialog.locator('[data-phone-review-edit]').click();
        await dialog.waitFor({ state: 'hidden' });
        assert(await field.evaluate(element => document.activeElement === element));
        assert.equal(orderRequests, 0);

        await field.fill(corrected);
        await submit.click();
        await dialog.waitFor({ state: 'visible' });
        assert.equal(await number.innerText(), normalized);
        await page.keyboard.press('Escape');
        await dialog.waitFor({ state: 'hidden' });
        assert.equal(orderRequests, 0);

        const [reviewed] = await Promise.all([review(), submit.click()]);
        const data = await reviewed.json();
        await dialog.waitFor({ state: 'visible' });
        assert.equal(await number.innerText(), normalized);
        const [order] = await Promise.all([
            page.waitForRequest(request => new URL(request.url()).pathname === '/checkout/market/order' && request.method() === 'POST'),
            dialog.locator('[data-phone-review-confirm]').click(),
        ]);
        await page.waitForURL(base + '/checkout/market/order');
        assert.equal(orderRequests, 1);
        const payload = new URLSearchParams(order.postData());
        assert.equal(payload.get('payment_method'), method);
        assert.equal(payload.get('order_review'), data.deliveryPaymentChoices[method].token);
        assert.equal(payload.get('cart_revision'), data.revision);
        console.log(`${country} ${method}: invalid number, edit, cancel and confirmation verified`);
    } finally {
        await context.close();
    }
}

(async () => {
    const browser = await chromium.launch();
    try {
        await verifyMarket(browser, { country: 'AE', method: 'cod', phone: '٠٥٠١٢٣٤٥٦٧', corrected: '0509876543', normalized: '+971509876543' });
        await verifyMarket(browser, { country: 'QA', method: 'myfatoorah', phone: '55123456', corrected: '00974 3312 3456', normalized: '+97433123456' });
        await verifyMarket(browser, { country: 'OM', method: 'cod', phone: '92123456', corrected: '96871123456', normalized: '+96871123456' });
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
