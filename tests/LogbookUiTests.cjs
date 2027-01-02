// From the project root, with Chromium available at $CHROMIUM or /usr/bin/chromium
// tools=$(mktemp -d)
// npm install --prefix "$tools" --no-audit --no-fund playwright-core@1.66.1
// NODE_PATH="$tools/node_modules" node --test tests/LogbookUiTests.cjs

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {createInterface} = require('node:readline');
const {mkdtempSync, rmSync} = require('node:fs');
const {join} = require('node:path');
const {tmpdir} = require('node:os');
const {chromium} = require('playwright-core');

async function game(t, lang, width) {
    const root = mkdtempSync(join(tmpdir(), 'vng-logbook-'));
    const php = spawn('php', [join(__dirname, 'Support/LogbookUiFixture.php'), root], {stdio: ['pipe', 'pipe', 'inherit']});
    const pending = [];
    createInterface({input: php.stdout}).on('line', line => pending.shift().resolve(JSON.parse(line)));
    php.on('exit', () => pending.forEach(p => p.reject(new Error('Fixture stopped'))));
    const send = request => new Promise((resolve, reject) => {
        pending.push({resolve, reject});
        php.stdin.write(JSON.stringify({lang, ...request}) + '\n');
    });
    t.after(() => {
        php.stdin.end();
        rmSync(root, {recursive: true, force: true});
    });
    const {ids, messages} = await send({action: 'init'});
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM || '/usr/bin/chromium'});
    t.after(() => browser.close());
    const context = await browser.newContext({viewport: {width, height: 850}});
    const errors = [], writes = [];
    const user = lang === 'fr' ? 'Alice' : 'Chloe';
    const id = lang === 'fr' ? ids.drone : ids.Chloe;
    const path = lang === 'fr' ? '/' + id : '/';
    const api = (path, method = 'GET', body = null, account = user, headers = {}) =>
        send({action: 'api', path, method, body, user: account, headers});
    await context.route('**/*', async route => {
        const req = route.request();
        const url = new URL(req.url());
        if (['/assets/main.js', '/assets/probe.js', '/assets/app.css'].includes(url.pathname)) {
            return route.fulfill({path: join(__dirname, '../public', url.pathname)});
        }
        if (url.pathname === '/i18n') return route.fulfill({json: messages});
        if (url.pathname.startsWith('/api/')) {
            const result = await api(url.pathname + url.search, req.method(), req.postData(), user, req.headers());
            if (req.method() !== 'GET') writes.push({path: url.pathname, data: req.postDataJSON(), headers: req.headers(), status: result.status});
            return route.fulfill({status: result.status, headers: result.headers, json: result.body});
        }
        if (url.pathname === path) return route.fulfill({contentType: 'text/html', body: await send({action: 'page', path})});
        await route.abort();
    });
    async function tab() {
        const page = await context.newPage();
        page.setDefaultTimeout(4000);
        page.on('pageerror', e => errors.push(e.message));
        await page.goto('http://game.test' + path);
        await page.waitForSelector('#probe-logbook-add:enabled');
        return page;
    }
    t.after(() => assert.deepEqual(errors, []));
    return {tab, send, writes, api, id, ids, messages};
}

const node = (page, name) => page.locator('#probe-logbook-' + name);
const input = (page, name) => node(page, 'form').locator('[name=' + name + ']');
const click = (page, name) => node(page, name).click();
const save = page => node(page, 'form').locator('[type=submit]').click();
const wait = (page, name, value) => page.waitForFunction(([id, value]) =>
    document.getElementById('probe-logbook-' + id).textContent.includes(value), [name, value]);

for (const lang of ['fr', 'en']) for (const width of [1280, 360]) {
    test('logbook author ' + lang + ' ' + width, async t => {
        const {tab, api, id, messages: m, writes} = await game(t, lang, width);
        const page = await tab();
        const title = '<img src=x onerror=alert(1)>', text = 'Line 1\n<b>Line 2</b>';
        await wait(page, 'content', m.logbookEmptyContent);
        assert.equal(await node(page, 'suspend').isChecked(), true);
        await click(page, 'suspend');
        await wait(page, 'warning', m.logbookDisableWarning);
        await page.keyboard.press('Escape');
        await page.waitForSelector('#probe-logbook-suspend:enabled');
        assert.equal(writes.length, 0);
        await click(page, 'suspend');
        await click(page, 'confirm');
        await wait(page, 'status', m.logbookSettingSaved);
        assert.deepEqual(writes.at(-1).data, {suspendLogbookSharingOnContactLoss: false});
        await page.reload();
        await page.waitForSelector('#probe-logbook-add:enabled');
        assert.equal(await node(page, 'suspend').isChecked(), false);
        await click(page, 'suspend');
        await wait(page, 'status', m.logbookSettingSaved);
        assert.deepEqual(writes.at(-1).data, {suspendLogbookSharingOnContactLoss: true});
        await click(page, 'add');
        await input(page, 'title').fill(title);
        await input(page, 'content').fill(text);
        await wait(page, 'visibility', m.logbookPrivate);
        assert.equal(await node(page, 'share').isVisible(), false);
        await save(page);
        await wait(page, 'status', m.logbookCreated);
        assert.deepEqual(writes.at(-1).data, {title, content: text});
        assert.equal(writes.at(-1).path, '/api/probe/' + id + '/logbook-page');
        assert.equal(await node(page, 'title').textContent(), title);
        assert.equal(await page.locator('.probe-logbook-page-content').innerText(), text);
        assert.equal(await page.locator('#probe-logbook img, #probe-logbook-content b').count(), 0);
        assert.match(await node(page, 'list').innerText(), new RegExp(m.logbookPrivate));
        await click(page, 'share');
        await wait(page, 'warning', m.logbookPublishAudience);
        await wait(page, 'warning', m.logbookPublishChanges);
        await page.keyboard.press('Escape');
        await page.waitForSelector('#probe-logbook-share:enabled');
        assert.equal(writes.length, 3);
        await node(page, 'share').press('Enter');
        await node(page, 'confirm').press('Enter');
        await wait(page, 'status', m.logbookPublished);
        assert.deepEqual(writes.at(-1).data, {public: true});
        assert.match(writes.at(-1).headers['if-match'], /^".+"$/);
        await wait(page, 'scope', lang === 'fr' ? m.logbookNetwork : m.logbookLocal);
        await wait(page, 'list', m.logbookPublic);
        const detail = writes.at(-1).path;
        const read = () => api(detail, 'GET', null, lang === 'fr' ? 'Bob' : 'David');
        assert.equal((await read()).body.page.content, text);
        await click(page, 'edit');
        await input(page, 'content').fill('Correction');
        await wait(page, 'visibility', m.logbookPublic);
        assert.equal((await read()).body.page.content, text);
        await save(page);
        await wait(page, 'status', m.logbookUpdated);
        assert.deepEqual(writes.at(-1).data, {content: 'Correction'});
        assert.equal((await read()).body.page.content, 'Correction');
        await click(page, 'edit');
        await input(page, 'title').fill('Draft');
        await input(page, 'content').fill('Secret');
        await node(page, 'share').evaluate(button => {button.click(); button.click();});
        await wait(page, 'status', m.logbookWithdrawn);
        assert.deepEqual(writes.at(-1).data, {public: false});
        assert.equal(writes.length, 6);
        assert.equal((await read()).status, 404);
        assert.equal((await api(detail)).body.page.content, 'Correction');
        assert.equal(await input(page, 'content').inputValue(), 'Secret');
        assert.equal(await input(page, 'title').inputValue(), 'Draft');
        assert.equal(await node(page, 'share').isDisabled(), true);
        await wait(page, 'scope', m.logbookSaveFirst);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
        await save(page);
        await wait(page, 'status', m.logbookUpdated);
        await wait(page, 'visibility', m.logbookPrivate);
        if (process.env.SHOTS) await page.locator('#probe-logbook').screenshot({path: join(process.env.SHOTS, lang + width + '.png')});
    });
}

test('two tabs must review a new version before publishing, with drafts preserved', async t => {
    const {tab, api, id, writes, messages: m} = await game(t, 'fr', 1280);
    const path = '/api/probe/' + id + '/logbook-page';
    const result = await api(path, 'POST', JSON.stringify({title: 'Private', content: 'First'}));
    const a = await tab(), b = await tab();
    await click(a, 'share');
    await click(b, 'edit');
    await input(b, 'title').fill('Revised');
    await save(b);
    await wait(b, 'status', m.logbookUpdated);
    assert.deepEqual(writes.at(-1).data, {title: 'Revised'});
    await click(a, 'confirm');
    await wait(a, 'status', m.logbookConflict);
    assert.equal(writes.at(-1).status, 412);
    assert.equal(writes.at(-1).headers['if-match'], result.headers.ETag);
    assert.equal(await node(a, 'share').isDisabled(), true);
    await wait(a, 'title', 'Private');
    await click(a, 'review');
    await wait(a, 'title', 'Revised');
    await click(a, 'share');
    await click(a, 'confirm');
    await wait(a, 'status', m.logbookPublished);
    assert.equal(writes.at(-1).status, 200);
    await click(b, 'edit');
    await input(b, 'content').fill('Not for publication');
    await save(b);
    await wait(b, 'status', m.logbookConflict);
    assert.equal(await input(b, 'content').inputValue(), 'Not for publication');
    await click(b, 'review');
    await wait(b, 'visibility', m.logbookPublic);
    assert.equal(await input(b, 'content').inputValue(), 'Not for publication');
    assert.equal((await api(path + '/' + result.body.page.id)).body.page.content, 'First');
    await click(a, 'share');
    await wait(a, 'visibility', m.logbookPrivate);
    assert.deepEqual(writes.at(-1).data, {public: false});
});

test('loss of control rejects withdrawal and retains the draft until contact resumes', async t => {
    const {tab, api, id, send, writes, messages: m} = await game(t, 'fr', 360);
    const path = '/api/probe/' + id + '/logbook-page';
    await api(path, 'POST', JSON.stringify({title: 'Original', content: 'First', public: true}));
    const page = await tab();
    await click(page, 'edit');
    await input(page, 'content').fill('New notes');
    await send({action: 'contact', active: false});
    await click(page, 'share');
    await wait(page, 'status', m.logbookNoContact);
    assert.equal(writes.at(-1).status, 422);
    assert.equal(await input(page, 'content').inputValue(), 'New notes');
    assert.equal(await node(page, 'visibility').textContent(), m.logbookPublic);
    assert.equal(await node(page, 'suspend').isDisabled(), true);
    await send({action: 'contact', active: true});
    await page.locator('[data-refresh=probe]').click();
    await click(page, 'share');
    await wait(page, 'status', m.logbookWithdrawn);
    assert.equal(await input(page, 'content').inputValue(), 'New notes');
    await page.route('**/logbook-page/*', route => route.fulfill({status: 503, json: {error: {code: 'storage_busy'}}}));
    await save(page);
    await wait(page, 'status', m.logbookFailed);
    assert.equal(await input(page, 'content').inputValue(), 'New notes');
});

test('late response after switching probe does not replace the new journal', async t => {
    const {tab, api, id, ids, messages: m} = await game(t, 'fr', 1280);
    await api('/api/probe/' + id + '/logbook-page', 'POST', JSON.stringify({title: 'Old', content: 'Old text', public: true}));
    await api('/api/probe/' + ids.Alice + '/logbook-page', 'POST', JSON.stringify({title: 'Other', content: 'Other text'}));
    const page = await tab();
    const held = Promise.withResolvers(), release = Promise.withResolvers();
    await page.route('**/logbook-page/*', async route => {
        if (route.request().method() !== 'PATCH') return route.fallback();
        held.resolve();
        await release.promise;
        return route.fallback();
    });
    await click(page, 'share');
    await held.promise;
    assert.equal(await node(page, 'visibility').textContent(), m.logbookPublic);
    await page.evaluate(id => { document.body.dataset.selectedProbeId = String(id); }, ids.Alice);
    await page.locator('[data-refresh=probe]').click();
    await wait(page, 'title', 'Other');
    const done = page.waitForResponse(r => r.request().method() === 'PATCH');
    release.resolve();
    await done;
    await wait(page, 'content', 'Other text');
    assert.equal(await node(page, 'title').textContent(), 'Other');
    assert.equal(await node(page, 'visibility').textContent(), m.logbookPrivate);
});

test('page selector follows the latest page and crosses summary blocks', async t => {
    const {tab, api, id, messages: m} = await game(t, 'en', 360);
    for (let i = 1; i <= 11; i++) {
        await api('/api/probe/' + id + '/logbook-page', 'POST', JSON.stringify({title: 'Page ' + i, content: 'Text ' + i, public: i === 2}));
    }
    const page = await tab();
    await wait(page, 'title', 'Page 11');
    await click(page, 'prev');
    await wait(page, 'title', 'Page 10');
    await node(page, 'list').selectOption('1');
    await wait(page, 'title', 'Page 2');
    await wait(page, 'visibility', m.logbookPublic);
    await click(page, 'next');
    await wait(page, 'visibility', m.logbookPrivate);
});

test('withdrawal reconciles another tab’s edits without sending local text', async t => {
    const {tab, api, id, messages: m, writes} = await game(t, 'en', 360);
    const path = '/api/probe/' + id + '/logbook-page';
    await api(path, 'POST', JSON.stringify({title: 'Initial', content: 'Shared', public: true}));
    const a = await tab(), b = await tab();
    await click(a, 'edit');
    await input(a, 'content').fill('Local notes');
    await click(b, 'edit');
    await input(b, 'title').fill('Revised title');
    await save(b);
    await wait(b, 'status', m.logbookUpdated);
    await click(a, 'share');
    await wait(a, 'status', m.logbookCompare);
    assert.deepEqual(writes.at(-1).data, {public: false});
    assert.equal(await input(a, 'content').inputValue(), 'Local notes');
    assert.equal(await input(a, 'title').inputValue(), 'Revised title');
    assert.equal(await node(a, 'share').isDisabled(), true);
    await save(a);
    await wait(a, 'status', m.logbookUpdated);
    assert.deepEqual(writes.at(-1).data, {content: 'Local notes'});
    await wait(a, 'title', 'Revised title');
    await wait(a, 'visibility', m.logbookPrivate);
});

test('refused suspension change never updates the checkbox optimistically', async t => {
    const {tab, send, writes, messages: m} = await game(t, 'fr', 1280);
    const page = await tab();
    await click(page, 'suspend');
    await wait(page, 'warning', m.logbookDisableWarning);
    assert.equal(await node(page, 'suspend').isChecked(), true);
    await send({action: 'contact', active: false});
    await click(page, 'confirm');
    await wait(page, 'status', m.logbookNoContact);
    assert.equal(writes.at(-1).status, 422);
    assert.equal(await node(page, 'suspend').isChecked(), true);
});
