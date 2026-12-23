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
                    if(q.method()!=='GET' && !/^\/(cart\/phase12-dates|storefront\/country|checkout\/delivery\/(country|review))$/.test(u.pathname))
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
        await tapCenter();
        assert.match(await page.locator('textarea[name="address"]').inputValue(), /(?:مسقط|Muscat)[\s\S]*google\.com\/maps\?q=/);
        assert(calls.tiles>0,'the overview is visible on load');
        assert.equal(calls.detailed,0,'the overview does not load detailed tiles');
        assert.equal(calls.reverse,0,'pin does not contact the geocoder');
        await page.locator('[data-use-manual-address]').click();
        assert.equal(await page.locator('input[name="area"]:visible').count(),0);
        assert.equal(await page.locator('textarea[name="address"]:visible').count(),1);
        assert.equal(await page.locator('[name="latitude"]').inputValue(),'');
        console.log('PASS: map tap fills location and editable address without requesting geocoding or detailed tiles.');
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
        await page.goto(base+'/checkout');
        await page.locator('[data-market-picker] summary:visible').first().click();
        await Promise.all([page.waitForNavigation(),page.locator('[data-market-picker] button[value="QA"]:visible').first().click()]);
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
        assert.equal(calls.reverse,0);
        assert.equal(calls.detailed,0);
        console.log('PASS: Oman → UAE via map, Qatar → UAE via GPS, cancel/confirm, server recalculation, pin retained, and manual address.');
    } finally { await browser.close(); }
})().catch(e=>{console.error(e.stack); process.exitCode=1;});
