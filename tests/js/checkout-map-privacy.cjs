// Isolated, loopback-only acceptance check. Requires a disposable seeded preview, never submits an order.
const assert = require('node:assert/strict');
const { chromium } = require(process.env.TOMOR_PLAYWRIGHT || 'playwright-core');
const base = process.env.TOMOR_DEMO_URL || 'http://127.0.0.1:8040';
if (!/^http:\/\/(?:localhost|127\.0\.0\.1):[0-9]+$/.test(base)) throw Error('Loopback preview only');
const img = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==','base64');
(async () => {
    const browser = await chromium.launch({headless:true});
    try {
        const prepare = async (options) => {
            const ctx = await browser.newContext({...options, viewport:{width:390,height:870}, reducedMotion:'reduce'});
            const calls={tiles:0, detailed:0, reverse:0};
            await ctx.route('**/*', route => {
                const q=route.request(), u=new URL(q.url());
                if(u.origin===base) {
                    if(q.method()!=='GET' && !/^\/(cart\/phase12-dates|storefront\/country|checkout\/delivery\/(country|review|location|refresh))$/.test(u.pathname))
                        return route.abort();
                    return route.continue();
                }
                if(u.hostname==='tile.openstreetmap.org'){
                    calls.tiles++;
                    if(Number(u.pathname.split('/')[1])>11) calls.detailed++;
                    return route.fulfill({contentType:'image/png',body:img});
                }
                if(u.hostname==='nominatim.openstreetmap.org') calls.reverse++;
                return route.abort(); // no real external request
            });
            const page=await ctx.newPage(); page.setDefaultTimeout(12000);
            return {ctx,page,calls};
        };
        const {ctx,page,calls}=await prepare({permissions:['geolocation'], geolocation:{latitude:25.2048,longitude:55.2708}});
        const lookup = () => page.waitForResponse(r => new URL(r.url()).pathname === '/checkout/delivery/location' && r.ok());
        const useGps = async () => {
            const button = page.locator('[data-use-current-location]');
            if (!await button.isVisible()) await page.locator('[data-use-map-location]').click();
            await button.click();
        };
        const city = page.locator('#checkout-order-form [name=city]');
        const address = page.locator('#checkout-order-form [name=address]');
        await page.goto(base+'/products/phase12-dates?country=OM');
        await page.locator('[data-market-picker] summary:visible').first().click();
        await Promise.all([page.waitForNavigation(),page.locator('[data-market-picker] button[value="OM"]:visible').first().click()]);
        await page.goto(base+'/products/phase12-dates');
        await Promise.all([page.waitForResponse(r=>new URL(r.url()).pathname==='/cart/phase12-dates' && r.ok()),page.locator('[data-add-cart-button]:visible').first().click()]);
        // Put the map at an inland Omani locality to exercise an actual map tap deterministically.
        const centerMapAt = (lat, lng) => page.route(base+'/checkout', async (route) => {
            const response = await route.fetch();
            const body = (await response.text()).replace(
                /data-map-config="[^"]+"/,
                (attribute) => attribute.replace(/&quot;center&quot;:\[[^\]]+]/, `&quot;center&quot;:[${lat},${lng}]`),
            );
            await route.fulfill({response, body});
        }, {times:1});
        const tapCenter = async () => {
            const canvas = page.locator('[data-location-map-canvas].leaflet-container');
            const {width,height} = await canvas.boundingBox();
            await canvas.click({position:{x:Math.floor(width / 2),y:Math.floor(height / 2)}});
        };
        await centerMapAt(23.59,58.41);
        await page.goto(base+'/checkout');
        await page.locator('[data-location-map-canvas].leaflet-container').waitFor();
        assert.equal(JSON.parse(await page.locator('[data-location-picker]').getAttribute('data-map-config')).code,'OM');
        assert.equal(await page.locator('[data-map-streets], [data-map-resolve], [data-map-private]').count(),0);
        assert(await page.locator('[data-use-current-location]').isVisible());
        await Promise.all([lookup(), tapCenter()]);
        await page.waitForFunction(() => /(?:مسقط|Muscat)/.test(document.querySelector('textarea[name="address"]').value));
        assert.match(await page.locator('textarea[name="address"]').inputValue(), /(?:مسقط|Muscat)[\s\S]*google\.com\/maps\?q=/);
        assert(calls.tiles>0,'the overview is visible on load');
        assert.equal(calls.detailed,0,'the overview does not load detailed tiles');
        assert.equal(calls.reverse,0,'pin does not contact the geocoder');
        await page.locator('[data-use-manual-address]').click();
        assert.equal(await page.locator('input[name="area"]:visible').count(),0);
        assert.equal(await page.locator('textarea[name="address"]:visible').count(),1);
        assert.equal(await page.locator('[name="latitude"]').inputValue(),'');
        console.log('PASS: map tap fills location and editable address without external geocoding or detailed tiles.');
        const nojs=await prepare({javaScriptEnabled:false,storageState:await ctx.storageState()});
        const n=nojs.page;
        await n.goto(base+'/checkout');
        const form=n.locator('noscript form[action*="/checkout/delivery/country"]');
        if(await form.count()) await Promise.all([n.waitForNavigation(),form.locator('button[type=submit]').click()]);
        const manual=n.locator('form[data-manual-delivery-review]');
        await manual.waitFor({state:'visible'});
        await manual.locator('[name=contact_country]').selectOption('QA');
        await manual.locator('[name=phone]').fill('55123456');
        await manual.locator('[name=city]').fill('Muscat');
        assert.equal(await manual.locator('[name=area]').count(),0);
        await manual.locator('[name=address]').fill('Demo District, House 12');
        const [review]=await Promise.all([n.waitForNavigation(),manual.locator('button[type=submit]').click()]);
        assert.equal(review.status(),200);
        assert.equal(await n.locator('form[data-manual-delivery-review] [name=address]').inputValue(),'Demo District, House 12');
        assert.equal(await n.locator('noscript [role=status]').count(),1,'manual address review must be confirmed by server');
        assert.deepEqual(nojs.calls,{tiles:0,detailed:0,reverse:0});
        await centerMapAt(24.94,55.26);
        await page.goto(base+'/checkout');
        await page.locator('[data-location-map-canvas].leaflet-container').waitFor();
        await tapCenter();
        const dialog=page.locator('[data-map-country-dialog]');
        await dialog.waitFor({state:'visible'});
        assert.match(await dialog.locator('[data-map-country-message]').innerText(), /(?:الإمارات|United Arab Emirates)/);
        assert.match(await dialog.locator('[data-map-country-message]').innerText(), /(?:أسعار المنتجات ورسوم التوصيل|product prices and delivery fees)/);
        await dialog.locator('[data-map-country-cancel]').click();
        assert.equal(await page.locator('body').getAttribute('data-market-code'),'OM');
        assert.equal(await page.locator('[name="latitude"]').inputValue(),'');
        await tapCenter();
        await dialog.waitFor({state:'visible'});
        const [mapSwitch]=await Promise.all([page.waitForNavigation(),dialog.locator('[data-map-country-apply]').click()]);
        assert(mapSwitch.ok());
        assert.equal(await page.locator('body').getAttribute('data-market-code'),'AE');
        assert.match(await page.locator('.checkout-submit-bar').innerText(),/AED/);
        assert(Math.abs(Number(await page.locator('[name="latitude"]').inputValue())-24.94)<0.1);
        await page.waitForFunction(() => document.querySelector('#checkout-order-form [name=city]').value === 'دبي');
        await page.goto(base+'/checkout');
        await page.locator('[data-market-picker] summary:visible').first().click();
        await Promise.all([page.waitForNavigation(),page.locator('[data-market-picker] button[value="QA"]:visible').first().click()]);
        await page.locator('#checkout-order-form [name=contact_country]').selectOption('QA');
        await page.locator('#checkout-order-form [name=phone]').fill('55123456');
        await page.locator('[data-use-current-location]').click();
        await dialog.waitFor({state:'visible'});
        await dialog.locator('[data-map-country-cancel]').click();
        assert.equal(await page.locator('body').getAttribute('data-market-code'),'QA');
        assert.match(await page.locator('.checkout-submit-bar').innerText(),/QAR/);
        await page.locator('[data-use-current-location]').click();
        await dialog.waitFor({state:'visible'});
        const [switched]=await Promise.all([page.waitForNavigation(),dialog.locator('[data-map-country-apply]').click()]);
        assert(switched.ok());
        assert.equal(new URL(page.url()).pathname,'/checkout');
        assert.equal(await page.locator('body').getAttribute('data-market-code'),'AE');
        assert.match(await page.locator('.checkout-submit-bar').innerText(),/AED/);
        assert.equal(await page.locator('#checkout-order-form [name=phone]').inputValue(),'55123456');
        assert.equal(await page.locator('#checkout-order-form [name=contact_country]').inputValue(),'QA');
        assert.equal(await page.locator('#checkout-order-form [name=latitude]').inputValue(),'25.204800');
        await ctx.setGeolocation({latitude:25.32354,longitude:55.38774});
        await Promise.all([lookup(), useGps()]);
        await page.waitForFunction(() => document.querySelector('#checkout-order-form [name=city]').value === 'الشارقة');
        assert.match(await address.inputValue(), /(?:المجاز|Al Majaz)[\s\S]*google\.com\/maps\?q=25\.323540,55\.387740/);

        // Updating the pin must keep a manually edited address.
        await address.fill('Fixture building, Al Majaz');
        await ctx.setGeolocation({latitude:25.322,longitude:55.48});
        await Promise.all([lookup(), useGps()]);
        await page.waitForFunction(() => document.querySelector('#checkout-order-form [name=city]').value === 'الشارقة');
        assert.equal(await address.inputValue(), 'Fixture building, Al Majaz');

        await ctx.setGeolocation({latitude:25.44,longitude:53.65});
        await Promise.all([lookup(), useGps()]);
        await page.getByText(/تم حفظ النقطة|Your pin is saved/).waitFor();
        assert.equal(await city.inputValue(), '');
        assert.equal(await address.inputValue(), 'Fixture building, Al Majaz');

        page.on('dialog', dialog => dialog.accept());
        for (const example of [
            { code:'QA', pin:{latitude:25.17151,longitude:51.60337}, city:/الوكرة|Al Wakrah/ },
            { code:'OM', pin:{latitude:23.60136,longitude:58.43111}, city:/مسقط|Muscat/, area:/الخوير|Al Khuwayr/i },
        ]) {
            await page.locator('[data-market-picker] summary:visible').first().click();
            await Promise.all([page.waitForNavigation(),page.locator(`[data-market-picker] button[value="${example.code}"]:visible`).first().click()]);
            await page.goto(base+'/checkout');
            await ctx.setGeolocation(example.pin);
            await Promise.all([lookup(), useGps()]);
            await page.waitForFunction(() => Boolean(document.querySelector('#checkout-order-form [name=city]').value));
            assert.match(await city.inputValue(), example.city);
            if (example.area) assert.match(await address.inputValue(), example.area);
        }

        const chooseFromHeader = async (code) => {
            const picker = page.locator('[data-market-picker]:visible').first();
            await picker.locator('summary').click();
            const [navigation] = await Promise.all([page.waitForNavigation(), picker.locator(`button[value="${code}"]`).click()]);
            assert(navigation.ok());
            assert.equal(new URL(page.url()).pathname, '/checkout');
            assert.equal(await page.locator('body').getAttribute('data-market-code'), code);
        };
        const acceptForeignPin = async (code, currency) => {
            await dialog.waitFor({state:'visible'});
            const [response] = await Promise.all([page.waitForNavigation(), dialog.locator('[data-map-country-apply]').click()]);
            assert(response.ok());
            await page.waitForURL(base+'/checkout');
            assert.equal(await page.locator('body').getAttribute('data-market-code'), code);
            assert.match(await page.locator('.checkout-submit-bar').innerText(), new RegExp(currency));
        };
        await chooseFromHeader('AE');
        await ctx.setGeolocation({latitude:25.32354,longitude:55.38774});
        await Promise.all([lookup(), useGps()]);
        await page.waitForFunction(() => document.querySelector('#checkout-order-form [name=city]').value === 'الشارقة');
        await page.locator('[data-use-manual-address]').click();
        assert.equal(await page.locator('[name=latitude]').inputValue(), '');
        await page.locator('#checkout-order-form [name=phone]').fill('55123456');
        await chooseFromHeader('QA');
        assert.equal(await page.locator('#checkout-order-form [name=phone]').inputValue(), '55123456');
        await useGps();
        await acceptForeignPin('AE', 'AED');
        await ctx.setGeolocation({latitude:25.17151,longitude:51.60337});
        await useGps();
        await acceptForeignPin('QA', 'QAR');
        const reloadedAfterMap = await page.reload();
        assert(reloadedAfterMap.ok());
        assert.equal(reloadedAfterMap.request().method(), 'GET');
        assert.equal(await page.locator('body').getAttribute('data-market-code'), 'QA');
        await chooseFromHeader('AE');
        const refreshed = await page.reload();
        assert(refreshed.ok());
        assert.equal(await page.locator('body').getAttribute('data-market-code'), 'AE');
        const recovered = await page.goto(base+'/checkout/delivery/country');
        assert(recovered.ok());
        assert.equal(new URL(page.url()).pathname, '/checkout');

        // Another request can change the session while this checkout still shows AE.
        const staleMarker = await page.locator('#checkout-order-form').evaluate(form => ({
            _token: form.elements._token.value, storefront_market: form.elements.storefront_market.value,
            cart_revision: form.elements.cart_revision.value,
        }));
        const otherSwitch = await ctx.request.post(base+'/storefront/country', {
            form: {...staleMarker, country:'QA', confirm_change:'1'}, headers:{Accept:'application/json'},
        });
        assert.equal(otherSwitch.status(), 204);
        assert.equal(await page.locator('body').getAttribute('data-market-code'), 'AE');
        await useGps();
        await acceptForeignPin('QA', 'QAR');
        await page.locator('[data-delivery-country-conflict]').waitFor();
        assert.equal(await page.locator('[name=latitude]').inputValue(), '');
        await chooseFromHeader('AE');
        console.log('PASS: repeated UAE/Qatar switches, location cleared, stale map POST recovered to checkout, and dropdown still works.');
        assert.equal(calls.reverse,0);
        assert.equal(calls.detailed,0);
        console.log('PASS: country-change confirmation, Sharjah GPS with district, Qatar and Oman GPS, unknown location fallback, and manual address preservation.');
    } finally { await browser.close(); }
})().catch(e=>{console.error(e.stack); process.exitCode=1;});
