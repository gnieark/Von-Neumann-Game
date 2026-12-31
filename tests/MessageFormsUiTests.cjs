const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const {runInNewContext} = require('node:vm');

function page() {
    const nodes = new Map(['messages-list', 'messages-empty', 'messages-load-more', 'message-status'].map(id => [id, {
        innerHTML: '', textContent: '', setAttribute() {},
    }]));
    const source = readFileSync(join(__dirname, '../public/assets/messaging.js'), 'utf8');
    const end = source.lastIndexOf('\n}');
    const calls = [];
    const escapeHtml = value => String(value).replace(/[&<>"']/g, char => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]));
    const window = {VNG: {
        t: (_i18n, _key, fallback) => fallback, escapeHtml,
        coordinate: () => '0,0,0', syncNavigationWarnings() {}, setNavigationWarning() {},
        probeApiPath: path => '/api/probe/42' + path,
        apiJson: async (path, options) => { calls.push({path, ...options}); return {}; },
    }};
    const document = {
        documentElement: {lang: 'fr'}, addEventListener() {}, querySelectorAll: () => [],
        getElementById: id => nodes.get(id),
    };
    runInNewContext(source.slice(0, end) + '\nwindow.page = {state, renderMessages, replyToExpectedAnswers, loadDeliveries, abandonDelivery};' + source.slice(end), {window, document, URLSearchParams});
    const form = {id: 7, body: 'Question', recipient: {type: 'probe', id: 42, probeId: 42}, expectedAnswers: [
        {value: 'accept', label: '<Oui>'}, {value: 'later', label: 'Plus tard'},
    ]};
    window.page.state.currentProbeId = '42';
    window.page.state.receivedMessages = [form];
    return {...window.page, window, nodes, calls, form};
}

test('only received messages render choices, safely escaped', () => {
    const p = page();
    p.renderMessages();
    assert.match(p.nodes.get('messages-list').innerHTML, /&lt;Oui&gt;/);
    assert.equal((p.nodes.get('messages-list').innerHTML.match(/data-message-answer-id/g) || []).length, 2);
    p.state.currentMessageFolder = 'sent';
    p.state.sentMessages = [p.form];
    p.renderMessages();
    assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
});

test('default inbox replies to a planet using the recipient probe before sector data arrives', async () => {
    const p = page();
    p.window.VNG.probeApiPath = path => '/api/probe' + path;
    p.state.currentProbeId = null;
    p.form.sender = {type: 'planet', name: 'Asteria'};
    p.nodes.set('active-deliveries', {});
    const answered = {...p.form, expectedAnswers: []};
    p.window.VNG.apiJson = async (path, options) => {
        p.calls.push({path, ...options});
        if (options.method === 'POST') {
            p.state.currentProbeId = '42';
            return {sourceMessage: answered};
        }
        return path === '/api/probe/missions' ? {missions: []} : {messages: [answered]};
    };
    await p.replyToExpectedAnswers('7', 'accept');
    assert.equal(p.calls[0].path, '/api/probe/42/messages/7/reply-to-expected-answers');
    assert.deepEqual(JSON.parse(p.calls[0].body), {answer: 'accept'});
    assert.ok(p.calls.some(call => call.path === '/api/probe/missions'));
    assert.ok(p.calls.some(call => call.path.startsWith('/api/probe/messages?')));
    assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
});

test('double click sends one request, disables all choices, and closes on success', async () => {
    const p = page();
    let complete;
    p.window.VNG.apiJson = (path, options) => {
        p.calls.push({path, ...options});
        return new Promise(resolve => { complete = resolve; });
    };
    const pending = p.replyToExpectedAnswers('7', 'later');
    assert.equal((p.nodes.get('messages-list').innerHTML.match(/ disabled/g) || []).length, 2);
    await p.replyToExpectedAnswers('7', 'accept');
    assert.equal(p.calls.length, 1);
    assert.equal(p.calls[0].path, '/api/probe/42/messages/7/reply-to-expected-answers');
    assert.deepEqual(JSON.parse(p.calls[0].body), {answer: 'later'});
    complete({sourceMessage: {...p.form, expectedAnswers: []}, message: {id: 8}});
    await pending;
    assert.doesNotMatch(p.nodes.get('messages-list').innerHTML, /data-message-answer-id/);
    assert.equal(p.nodes.get('message-status').textContent, 'Message transmitted.');
});

test('failed send preserves choices and displays error; conflict refresh removes stale choices', async () => {
    for (const closed of [false, true]) {
        const p = page();
        p.window.VNG.apiJson = async (_path, options) => {
            if (options.method === 'POST') throw Error(closed ? 'Already answered' : 'Out of range');
            return {messages: [{...p.form, expectedAnswers: closed ? [] : p.form.expectedAnswers}]};
        };
        await p.replyToExpectedAnswers('7', 'accept');
        const html = p.nodes.get('messages-list').innerHTML;
        assert.equal(html.includes('data-message-answer-id'), !closed);
        assert.doesNotMatch(html, / disabled/);
        assert.equal(p.nodes.get('message-status').textContent, closed ? 'Already answered' : 'Out of range');
    }
});

test('deliveries show only the player’s relative destination and abandonment requires confirmation', async () => {
    const p = page();
    const panel = {};
    p.nodes.set('active-deliveries', panel);
    const mission = {id: 'ms_1', type: 'first_contact.ancestral_reliquary', title: '<Reliquary>',
        metadata: {destinationSector: {relative: {x: 4, y: 0, z: -2}}}};
    p.window.VNG.coordinate = value => [value.x, value.y, value.z].join(':');
    let active = true;
    p.window.VNG.apiJson = async (path, options) => {
        p.calls.push({path, ...options});
        if (options.method === 'POST') active = false;
        return {missions: active ? [mission, {type: 'first_contact.oracle'}] : []};
    };
    await p.loadDeliveries();
    assert.match(panel.innerHTML, /&lt;Reliquary&gt;/);
    assert.match(panel.innerHTML, /4:0:-2/);
    const button = {dataset: {abandonDelivery: mission.id}, closest: () => ({remove() {}})};
    p.window.confirm = () => false;
    await p.abandonDelivery(button);
    assert.equal(p.calls.length, 1);
    p.window.confirm = () => true;
    await p.abandonDelivery(button);
    assert.equal(p.calls[1].path, '/api/probe/missions/ms_1/abandon');
    assert.equal(panel.innerHTML, '');
});
