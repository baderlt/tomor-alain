// Loopback-only acceptance test with a seeded preview. Final order requests are intercepted.
const assert = require('node:assert/strict');
const { chromium } = require(process.env.TOMOR_PLAYWRIGHT || 'playwright-core');
const base = process.env.TOMOR_DEMO_URL || 'http://127.0.0.1:8040';
if (!/^http:\/\/(?:localhost|127\.0\.0\.1):[0-9]+$/.test(base)) throw Error('Loopback preview only');

async function verifyMarket(browser, { country, locale, width, method, phone, corrected, normalized, displayed }) {
    const context = await browser.newContext({ viewport: { width, height: 850 }, reducedMotion: 'reduce' });
    let orderRequests = 0;
    try {
        await context.route('**/*', (route) => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.origin !== base) return route.abort();
            if (request.method() === 'GET') return route.continue();
            if (url.pathname === '/checkout/market/order' || url.pathname === '/checkout') {
                orderRequests++;
                return new Promise(resolve => setTimeout(resolve, 900)).then(() =>
                    route.fulfill({ status: 200, body: 'Order request intercepted' }));
            }
            if (url.pathname === '/checkout/delivery/review') {
                return new Promise(resolve => setTimeout(resolve, 330)).then(() => route.continue());
            }
            if (/^\/(cart\/phase12-dates|storefront\/country|checkout\/delivery\/(country|review))$/.test(url.pathname)) {
                return route.continue();
            }
            return route.abort();
        });
        const page = await context.newPage();
        page.setDefaultTimeout(10000);
        const loading = page.locator('.storefront-progress-cover');
        await page.goto(base + '/language/' + locale);
        await page.goto(base + '/products/phase12-dates');
        if (country === 'AE') {
            await page.locator('#storefront-intro').waitFor({state:'hidden'});
            await page.route(base+'/products', async route => {
                await new Promise(resolve => setTimeout(resolve, 1400));
                await route.continue();
            }, {times:1});
            await page.locator('[data-market-picker] summary:visible').first().waitFor();
            await page.evaluate(() => {
                const link = document.createElement('a');
                link.href = '/products';
                link.textContent = 'Open catalog';
                document.querySelector('main').prepend(link);
            });
            const navigationObserved = page.waitForNavigation();
            const progressObserved = page.evaluate(() => new Promise(resolve => {
                const track = document.querySelector('[data-storefront-progress] > .storefront-progress-track');
                const observer = new MutationObserver(() => {
                    if (!track.hidden) {
                        observer.disconnect();
                        resolve(true);
                    }
                });
                observer.observe(track, {attributes:true,attributeFilter:['hidden']});
                document.querySelector('main > a[href="/products"]').click();
                window.setTimeout(() => resolve(false), 950);
            }));
            const [navigation, progressShown] = await Promise.all([navigationObserved, progressObserved]);
            assert.equal(progressShown, false, 'ordinary navigation must not start a loading indicator');
            assert(navigation.ok());
            await page.locator('[data-storefront-progress] > .storefront-progress-track').waitFor({state:'hidden'});
            await page.goto(base + '/products/phase12-dates');
        }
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
        const [invalid] = await Promise.all([review(), submit.click(), loading.waitFor({state:'visible'})]);
        assert.equal(invalid.status(), 422);
        await page.locator('[data-delivery-error]').waitFor({ state: 'visible' });
        await loading.waitFor({state:'hidden'});
        assert.equal(await page.locator('main').evaluate(element => element.inert), false);
        assert.equal(await dialog.isVisible(), false);
        assert.equal(orderRequests, 0);

        await field.fill(phone);
        const [first] = await Promise.all([review(), submit.click()]);
        assert.equal(first.status(), 200);
        await dialog.waitFor({ state: 'visible' });
        await loading.waitFor({state:'hidden'});
        assert.equal((await number.innerText()).replaceAll(' ', ''), (await first.json()).normalized_phone);
        assert.equal(await number.getAttribute('dir'), 'ltr');
        assert.equal(await page.locator('html').getAttribute('dir'), locale === 'ar' ? 'rtl' : 'ltr');
        const fieldBox = await dialog.locator('.checkout-phone-review-field').boundingBox();
        const dialogBox = await dialog.boundingBox();
        const buttonBox = await dialog.locator('[data-phone-review-confirm]').boundingBox();
        assert(dialogBox.x >= 0 && dialogBox.x + dialogBox.width <= width);
        assert(Math.abs(fieldBox.width - buttonBox.width) <= 1);
        assert((await dialog.locator('[data-phone-review-close] svg path').count()) > 0);
        await dialog.locator('[data-phone-review-edit]').click();
        await dialog.waitFor({ state: 'hidden' });
        await page.waitForFunction(() => document.activeElement === document.querySelector('#checkout-order-form [name="phone"]'));
        assert.equal(orderRequests, 0);

        await field.fill(corrected);
        await submit.click();
        await dialog.waitFor({ state: 'visible' });
        assert.equal(await number.innerText(), displayed);
        if (country === 'QA') await page.keyboard.press('Escape');
        else await dialog.locator('[data-phone-review-close]').click();
        await dialog.waitFor({ state: 'hidden' });
        await page.waitForFunction(() => document.activeElement === document.querySelector('button[form="checkout-order-form"][type="submit"]'));
        assert.equal(orderRequests, 0);

        const [reviewed] = await Promise.all([review(), submit.click()]);
        const data = await reviewed.json();
        await dialog.waitFor({ state: 'visible' });
        assert.equal(await number.innerText(), displayed);
        assert.equal(data.normalized_phone, normalized);
        const [order] = await Promise.all([
            page.waitForRequest(request => new URL(request.url()).pathname === '/checkout/market/order' && request.method() === 'POST'),
            page.evaluate(() => new Promise((resolve, reject) => {
                const cover = document.querySelector('.storefront-progress-cover');
                const observer = new MutationObserver(() => {
                    if (!cover.hidden) {
                        observer.disconnect();
                        const bounds = cover.getBoundingClientRect();
                        const background = getComputedStyle(cover).backgroundColor;
                        resolve(bounds.x === 0 && bounds.y === 0 && bounds.width === innerWidth && bounds.height === innerHeight
                            && background === 'rgb(33, 24, 15)' && document.querySelector('main').inert);
                    }
                });
                observer.observe(cover, {attributes:true,attributeFilter:['hidden']});
                document.querySelector('[data-phone-review-confirm]').click();
                window.setTimeout(() => reject(new Error('No checkout overlay before order navigation')), 750);
            })),
        ]).then(([request, fullScreen]) => {
            assert(fullScreen, 'loading must cover and lock the entire store viewport');
            return [request];
        });
        await page.waitForURL(base + '/checkout/market/order');
        assert.equal(orderRequests, 1);
        const payload = new URLSearchParams(order.postData());
        assert.equal(payload.get('payment_method'), method);
        assert.equal(payload.get('order_review'), data.deliveryPaymentChoices[method].token);
        assert.equal(payload.get('cart_revision'), data.revision);
        console.log(`${country} ${locale} ${width}px: phone dialog and full-screen checkout loading verified`);
    } finally {
        await context.close();
    }
}

(async () => {
    const browser = await chromium.launch();
    try {
        await verifyMarket(browser, { country: 'AE', locale:'ar', width:320, method: 'cod', phone: '٠٥٠١٢٣٤٥٦٧', corrected: '0509876543', normalized: '+971509876543', displayed:'+971 50 987 6543' });
        await verifyMarket(browser, { country: 'QA', locale:'fr', width:390, method: 'myfatoorah', phone: '55123456', corrected: '00974 3312 3456', normalized: '+97433123456', displayed:'+974 3312 3456' });
        await verifyMarket(browser, { country: 'OM', locale:'en', width:1366, method: 'cod', phone: '92123456', corrected: '96871123456', normalized: '+96871123456', displayed:'+968 7112 3456' });
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
