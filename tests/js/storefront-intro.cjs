const assert = require('node:assert/strict');
const { chromium } = require(process.env.TOMOR_PLAYWRIGHT || 'playwright-core');

const base = process.env.TOMOR_DEMO_URL || 'http://127.0.0.1:8040';
if (!/^http:\/\/(?:localhost|127\.0\.0\.1):[0-9]+$/.test(base)) throw Error('Loopback preview only');

(async () => {
    const browser = await chromium.launch({ headless: true });
    try {
        const open = async (options = {}) => {
            const ctx = await browser.newContext({ viewport: { width: 390, height: 850 }, ...options });
            await ctx.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
            const page = await ctx.newPage();
            page.setDefaultTimeout(12000);
            return page;
        };
        const holdAsset = async (page, pattern) => {
            let release;
            const held = new Promise(resolve => { release = resolve; });
            await page.route(pattern, async route => {
                await held;
                await route.continue();
            });
            return release;
        };
        const first = await open();
        const release = await holdAsset(first, '**/build/assets/storefront-*.css');
        await first.goto(base + '/', { waitUntil: 'commit' });
        const intro = first.locator('#storefront-intro');
        await intro.waitFor({ state: 'visible' });
        await first.waitForFunction(() => document.querySelector('.storefront-intro-logo')?.naturalWidth > 0);
        assert.equal(await intro.locator('.storefront-intro-fill').evaluate(el => getComputedStyle(el).animationName), 'storefront-intro-fill');
        await first.waitForLoadState('domcontentloaded');
        await first.evaluate(async () => {
            const hero = document.querySelector('.premium-slide.active img');
            await hero?.decode?.().catch(() => {});
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        });
        assert.equal(await intro.isVisible(), true, 'HTML and hero ready while screen CSS is still pending');
        release();
        await intro.waitFor({ state: 'hidden' });
        assert.equal(await first.locator('[data-intro-stylesheet]').getAttribute('media'), 'all');
        await first.goto(base + '/products');
        assert.equal(await intro.isVisible(), false);

        const returning = await open({ storageState: await first.context().storageState() });
        await returning.addInitScript(() => localStorage.setItem('tomor-alain:storefront-visited', '1'));
        const releaseReturning = await holdAsset(returning, '**/build/assets/storefront-*.css');
        try {
            await returning.goto(base + '/', { waitUntil: 'commit' });
            await returning.waitForFunction(() => document.querySelector('.premium-hero'));
            assert.equal(await returning.locator('#storefront-intro').isVisible(), false);
            assert.equal(await returning.locator('[data-intro-stylesheet]').getAttribute('media'), 'all');
            assert.equal(await returning.evaluate(() => performance.getEntriesByName('first-contentful-paint').length), 0);
        } finally {
            releaseReturning();
        }
        await returning.waitForFunction(() => performance.getEntriesByName('first-contentful-paint').length > 0);

        const slow = await open({ reducedMotion: 'reduce' });
        const unblock = await holdAsset(slow, '**/build/assets/storefront-*.css');
        await slow.addInitScript(() => {
            new MutationObserver((_, observer) => {
                const screen = document.getElementById('storefront-intro');
                if (!screen) return;
                if (!screen.hidden) window.introStarted ??= performance.now();
                else if (window.introStarted !== undefined) {
                    window.introElapsed = performance.now() - window.introStarted;
                    observer.disconnect();
                }
            }).observe(document, { subtree: true, childList: true, attributes: true, attributeFilter: ['hidden'] });
        });
        try {
            await slow.goto(base + '/', { waitUntil: 'commit' });
            await slow.locator('#storefront-intro').waitFor({ state: 'visible' });
            assert.equal(await slow.locator('.storefront-intro-fill').evaluate(el => getComputedStyle(el).animationName), 'none');
            await slow.waitForFunction(() => window.introElapsed !== undefined);
            const elapsed = await slow.evaluate(() => window.introElapsed);
            assert(elapsed >= 2800 && elapsed < 3300, `Unexpected fallback: ${elapsed} ms`);
            assert.equal(await slow.locator('#main-content').isVisible(), true);
            console.log(`Slow load fallback passed (${Math.round(elapsed)} ms).`);
        } finally {
            unblock();
        }

        const noJs = await open({ javaScriptEnabled: false });
        await noJs.goto(base + '/products');
        assert.equal(await noJs.locator('#storefront-intro').isVisible(), false);
        assert.equal(await noJs.locator('#main-content').isVisible(), true);
        console.log('First visit, brand logo, returning visit, slow load, reduced motion and no JavaScript passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
