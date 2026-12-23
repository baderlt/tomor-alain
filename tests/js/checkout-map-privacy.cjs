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
                if(u.hostname==='nominatim.openstreetmap.org'){ calls.reverse++; return route.fulfill({contentType:'application/json',headers:{'access-control-allow-origin':'*'},body:JSON.stringify({address:{road:'Synthetic Street'}})}); }
                return route.abort(); // no real external request, even after affirmative consent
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
        await page.goto(base+'/checkout');
        await page.locator('[data-location-map-canvas].leaflet-container').waitFor();
        assert.equal(JSON.parse(await page.locator('[data-location-picker]').getAttribute('data-map-config')).code,'OM');
        const canvas=page.locator('[data-location-map-canvas]');
        await canvas.click({position:{x:110,y:90}}); await page.waitForTimeout(600);
        assert(calls.tiles>0,'the overview is visible on load');
        assert.equal(calls.detailed,0,'the overview does not load detailed tiles');
        assert.equal(calls.reverse,0,'pin does not contact the geocoder');
        let consent=false;
        page.on('dialog',dialog=>consent?dialog.accept():dialog.dismiss());
        await page.locator('[data-map-streets]').click();
        await page.locator('[data-map-resolve]').click();
        await page.waitForTimeout(600); assert.equal(calls.detailed,0); assert.equal(calls.reverse,0);
        consent=true;
        await Promise.all([page.waitForResponse(r=>new URL(r.url()).hostname==='tile.openstreetmap.org'),page.locator('[data-map-streets]').click()]);
        assert(calls.detailed>0); assert.equal(calls.reverse,0,'street consent is not geocoder consent');
        await Promise.all([page.waitForResponse(r=>new URL(r.url()).hostname==='nominatim.openstreetmap.org'),page.locator('[data-map-resolve]').click()]);
        assert.equal(calls.reverse,1);
        await page.locator('[data-use-manual-address]').click();
        assert.equal(await page.locator('input[name="area"]:visible').count(),0);
        assert.equal(await page.locator('textarea[name="address"]:visible').count(),1);
        console.log('Map checks PASS (pin, refusals, independent opt-in tiles / exact lookup).');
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
        await page.goto(base+'/checkout');
        await page.locator('[data-market-picker] summary:visible').first().click();
        await Promise.all([page.waitForNavigation(),page.locator('[data-market-picker] button[value="QA"]:visible').first().click()]);
        await page.locator('#checkout-order-form [name=phone]').fill('55123456');
        await page.locator('[data-use-current-location]').click();
        const dialog=page.locator('[data-map-country-dialog]');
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
        console.log('PASS: country change cancel/confirm, server recalculation, pin retained, and manual address without extra district.');
    } finally { await browser.close(); }
})().catch(e=>{console.error(e.stack); process.exitCode=1;});
