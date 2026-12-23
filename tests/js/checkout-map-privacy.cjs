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
            const calls={tiles:0, reverse:0};
            await ctx.route('**/*', route => {
                const q=route.request(), u=new URL(q.url());
                if(u.origin===base) {
                    if(q.method()!=='GET' && !/^\/(cart\/phase12-dates|storefront\/country|checkout\/delivery\/(country|review))$/.test(u.pathname))
                        return route.abort();
                    return route.continue();
                }
                if(u.hostname==='tile.openstreetmap.org'){ calls.tiles++; return route.fulfill({contentType:'image/png',body:img}); }
                if(u.hostname==='nominatim.openstreetmap.org'){ calls.reverse++; return route.fulfill({contentType:'application/json',headers:{'access-control-allow-origin':'*'},body:JSON.stringify({address:{road:'Synthetic Street'}})}); }
                return route.abort(); // no real external request, even after affirmative consent
            });
            const page=await ctx.newPage(); page.setDefaultTimeout(12000);
            return {ctx,page,calls};
        };
        const {ctx,page,calls}=await prepare({});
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
        assert.deepEqual(calls,{tiles:0,reverse:0},'initial view and selecting a pin make no map-provider requests');
        let consent=false;
        page.on('dialog',dialog=>consent?dialog.accept():dialog.dismiss());
        await page.locator('[data-map-streets]').click();
        await page.locator('[data-map-resolve]').click();
        await page.waitForTimeout(600); assert.deepEqual(calls,{tiles:0,reverse:0},'refusal honoured');
        consent=true;
        await Promise.all([page.waitForResponse(r=>new URL(r.url()).hostname==='tile.openstreetmap.org'),page.locator('[data-map-streets]').click()]);
        assert(calls.tiles>0); assert.equal(calls.reverse,0,'street consent is not geocoder consent');
        await Promise.all([page.waitForResponse(r=>new URL(r.url()).hostname==='nominatim.openstreetmap.org'),page.locator('[data-map-resolve]').click()]);
        assert.equal(calls.reverse,1);
        await page.locator('[data-use-manual-address]').click(); await page.locator('input[name="area"]:visible').fill('Synthetic district');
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
        await manual.locator('[name=area]').fill('Demo District');
        await manual.locator('[name=address]').fill('Demo House 12');
        const [review]=await Promise.all([n.waitForNavigation(),manual.locator('button[type=submit]').click()]);
        assert.equal(review.status(),200);
        assert.equal(await n.locator('form[data-manual-delivery-review] [name=area]').inputValue(),'Demo District');
        assert.equal(await n.locator('noscript [role=status]').count(),1,'manual address review must be confirmed by server');
        assert.deepEqual(nojs.calls,{tiles:0,reverse:0});
        console.log('PASS: Oman private country map; pin + refusals 0 requests; separately opted-in tiles/geocoder intercepted only; district and no-JS confirmation/manual review with Qatar phone and Oman delivery passed. No order or real third-party calls.');
    } finally { await browser.close(); }
})().catch(e=>{console.error(e.stack); process.exitCode=1;});
