const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const {runInNewContext} = require('node:vm');

function loadPage(dataset) {
    const source = readFileSync(join(__dirname, '../public/assets/inventories.js'), 'utf8');
    const end = source.lastIndexOf('\n}');
    const calls = [];
    class Element {}
    const slot = {innerHTML: '', querySelector: () => null};
    const line = {dataset, querySelector: () => slot};
    const button = {disabled: false};
    const form = Object.assign(new Element(), {
        dataset: {},
        classList: {contains: (name) => name === 'inventory-jettison-form'},
        closest: (selector) => selector === '.inventory-container-line' ? line : slot,
        querySelector: () => button,
        reportValidity: () => true,
        quantity: 1,
    });
    const document = {
        addEventListener() {},
        querySelectorAll: () => [slot],
        querySelector: () => slot.innerHTML ? form : null,
        getElementById: () => null,
        activeElement: null,
    };
    const window = {VNG: {
        t: (_i18n, _key, fallback) => fallback,
        escapeHtml: String,
        probeApiPath: (path) => '/api/probe/42' + path,
        apiJson: async (path, options) => { calls.push({path, ...options}); return {}; },
    }};
    runInNewContext(source.slice(0, end) + '\nwindow.testPage = {renderJettisonForm, jettisonInventoryLine, handleInventoryClick, handleInventorySubmit, shouldPreserveInventoryLineForm}; refreshInventoryPage = async () => {};' + source.slice(end), {
        window, document, Element,
        FormData: class { constructor(target) { this.target = target; } get() { return String(this.target.quantity); } },
    });
    return {...window.testPage, window, calls, line, slot, form, button, Element};
}

for (const [dataset, expected, step] of [
    [{lineKind: 'item', itemIds: 'relay-1,relay-2,relay-3'}, 1, 1],
    [{lineKind: 'manny', itemIds: 'manny-1'}, 1, 1],
    [{lineKind: 'resource', maxAmount: '12.5'}, 0.1, 0.0001],
    [{lineKind: 'resource', maxAmount: '0.1'}, 0.1, 0.0001],
    [{lineKind: 'resource', maxAmount: '0.0345'}, 0.0345, 0.0001],
    [{lineKind: 'resource', maxAmount: '0.0001'}, 0.0001, 0.0001],
]) {
    test('confirmation defaults for ' + JSON.stringify(dataset), () => {
        const page = loadPage(dataset);
        page.renderJettisonForm(page.line);
        assert.match(page.slot.innerHTML, new RegExp('value="' + expected + '"'));
        assert.match(page.slot.innerHTML, new RegExp('step="' + step + '"'));
        assert.match(page.slot.innerHTML, /Confirm jettison/);
        assert.match(page.slot.innerHTML, /Cancel/);
        assert.equal(page.calls.length, 0);
        assert.equal(page.shouldPreserveInventoryLineForm(), true);
    });
}

test('submitting a selected quantity ejects only that many individual objects', async () => {
    const page = loadPage({lineKind: 'item', itemIds: 'relay-1,relay-2,relay-3'});
    page.renderJettisonForm(page.line);
    page.form.quantity = 2;
    await page.handleInventorySubmit({target: page.form, preventDefault() {}});
    assert.deepEqual(page.calls.map((call) => call.path), [
        '/api/probe/42/inventory/relay-1/jettison', '/api/probe/42/inventory/relay-2/jettison',
    ]);
    assert.equal(page.slot.innerHTML, '');
});

test('raw materials send the edited ECE quantity and source container', async () => {
    const page = loadPage({lineKind: 'resource', maxAmount: '2', stockId: 'stock-metals', containerId: 'container-1'});
    page.form.quantity = 0.2345;
    await page.handleInventorySubmit({target: page.form, preventDefault() {}});
    assert.equal(page.calls.length, 1);
    assert.deepEqual(JSON.parse(page.calls[0].body), {amount: 0.2345, containerId: 'container-1'});
});

test('invalid quantities never send an ejection request', async () => {
    const page = loadPage({lineKind: 'item', itemIds: 'relay-1,relay-2'});
    for (const quantity of [0, -1, NaN, Infinity, 1.5, 3]) {
        await assert.rejects(page.jettisonInventoryLine(page.line, quantity));
    }
    assert.equal(page.calls.length, 0);
});

test('cancelling closes the confirmation without ejecting anything', async () => {
    const page = loadPage({lineKind: 'item', itemIds: 'relay-1'});
    page.renderJettisonForm(page.line);
    const target = Object.assign(new page.Element(), {
        closest: (selector) => selector === '.inventory-jettison-cancel' ? target : page.form,
    });
    await page.handleInventoryClick({target});
    assert.equal(page.slot.innerHTML, '');
    assert.equal(page.calls.length, 0);
});

test('double submission cannot eject the requested resource quantity twice', async () => {
    const page = loadPage({lineKind: 'resource', maxAmount: '2', stockId: 'stock-metals'});
    let finish;
    page.window.VNG.apiJson = () => {
        page.calls.push({});
        return new Promise((resolve) => { finish = resolve; });
    };
    const event = {target: page.form, preventDefault() {}};
    const pending = page.handleInventorySubmit(event);
    assert.equal(page.button.disabled, true);
    await page.handleInventorySubmit(event);
    assert.equal(page.calls.length, 1);
    finish({});
    await pending;
    assert.equal(page.button.disabled, false);
});
