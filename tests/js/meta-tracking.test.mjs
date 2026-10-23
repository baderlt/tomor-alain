import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/meta-tracking.js', import.meta.url), 'utf8')
    .replaceAll('export function', 'function');
const event = { event_name: 'Purchase', event_id: 'one-order', custom_data: { value: 125, currency: 'AED' } };

function setup(config = { pixelId: '1402377402105823', events: [event] }, fbq) {
    const scripts = [];
    const context = vm.createContext({
        window: { storeMetaConfig: config, fbq },
        document: { createElement: () => ({}), head: { append: (script) => scripts.push(script) } },
    });
    vm.runInContext(source, context);
    return { context, scripts };
}

test('loads asynchronously once and shares exact ID and data', () => {
    const { context, scripts } = setup();
    assert.equal(scripts.length, 1);
    assert.equal(scripts[0].async, true);
    const calls = context.window.fbq.queue;
    assert.equal(calls.filter((call) => call[0] === 'init').length, 1);
    const purchase = calls.find((call) => call[0] === 'trackSingle');
    assert.equal(purchase[1], '1402377402105823');
    assert.equal(purchase[2], 'Purchase');
    assert.equal(purchase[3].value, 125);
    assert.equal(purchase[4].eventID, 'one-order');
    vm.runInContext('trackMetaEvent(window.storeMetaConfig.events[0])', context);
    assert.equal(calls.filter((call) => call[0] === 'trackSingle').length, 1);
});

test('does not replace an existing Pixel loader', () => {
    const calls = [];
    const { scripts } = setup(undefined, (...args) => calls.push(args));
    assert.equal(scripts.length, 0);
    assert.equal(calls.filter((call) => call[0] === 'init').length, 1);
});

test('missing configuration does not load a script', () => {
    const { scripts } = setup(null);
    assert.equal(scripts.length, 0);
});

test('a blocked or throwing Pixel cannot break caller', () => {
    const { context } = setup(undefined, () => { throw new Error('blocked'); });
    assert.doesNotThrow(() => vm.runInContext('trackMetaEvent(window.storeMetaConfig.events[0])', context));
});
