const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'resources/js/front/cart/settings-cache.js'), 'utf8');
const context = { Promise, Date };
vm.createContext(context);
vm.runInContext(source.replace('export function', 'function'), context);

async function main() {
    let calls = 0;
    let now = 0;
    const data = { 'currency.list': [{ main: true, value: 1 }] };
    const load = context.createSettingsLoader(async () => { calls++; return data; }, () => now);
    const first = load();
    assert.strictEqual(first, load(), 'Concurrent components must share the same request');
    assert.strictEqual(await first, data);
    await load();
    assert.strictEqual(calls, 1);
    now = 60001;
    await load();
    assert.strictEqual(calls, 2, 'Expired settings must refresh');

    let attempts = 0;
    const retry = context.createSettingsLoader(async () => {
        if (++attempts === 1) throw new Error('network');
        return data;
    });
    await assert.rejects(retry(), /network/);
    assert.strictEqual(await retry(), data, 'Failed loads must be retried');
    let invalidCalls = 0;
    const invalid = context.createSettingsLoader(async () => { invalidCalls++; return {}; });
    await invalid();
    await invalid();
    assert.strictEqual(invalidCalls, 2, 'Malformed responses must not poison the cache');

    const componentFile = fs.readFileSync(path.join(root, 'resources/js/front/cart/components/CartNavIcon/CartNavIcon.vue'), 'utf8');
    let componentCode = componentFile.match(/<script>([\s\S]*?)<\/script>/)[1];
    componentCode = componentCode.replace(/^import .*;\s*$/mg, '').replace('export default', 'component =');
    const events = new Map();
    const removed = [];
    let timerMs;
    let cleared;
    const ui = {
        document: {
            visibilityState: 'hidden',
            addEventListener: (name, fn) => events.set(name, fn),
            removeEventListener: (name, fn) => { removed.push(name); assert.strictEqual(events.get(name), fn); }
        },
        window: {
            location: { origin: 'https://shop.test', pathname: '/pregled' }, innerWidth: 1000,
            setInterval: (fn, ms) => { timerMs = ms; return 123; },
            clearInterval: id => { cleared = id; },
            addEventListener: () => {}, removeEventListener: () => {}
        }
    };
    vm.createContext(ui);
    vm.runInContext(componentCode, ui);
    const component = ui.component;
    let checked = 0;
    const instance = Object.assign(component.data(), {
        checkCart: () => { checked++; }, updateMobileState: () => {}, handleKeydown: () => {},
        $store: { dispatch: () => {} }
    });
    instance.refreshVisibleCart = component.methods.refreshVisibleCart.bind(instance);
    component.mounted.call(instance);
    assert.strictEqual(timerMs, 60000);
    checked = 0;
    instance.refreshVisibleCart();
    assert.strictEqual(checked, 0, 'Background tabs must not poll');
    ui.document.visibilityState = 'visible';
    events.get('visibilitychange')();
    assert.strictEqual(checked, 1, 'Returning to checkout must refresh the cart');
    component.beforeDestroy.call(instance);
    assert.strictEqual(cleared, 123);
    assert(removed.includes('visibilitychange'));
    console.log('PASS: shared settings loads, TTL, retries, hidden-tab polling and cleanup');
}
main().catch(error => { console.error(error); process.exitCode = 1; });
