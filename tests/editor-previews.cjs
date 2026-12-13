/* Exercise the block's request queue independently of WordPress's debounce timers. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

function middleware(spoken) {
    let run;
    const wp = {
        a11y: spoken ? { speak(message, politeness) { spoken.push([message, politeness]); } } : undefined,
        apiFetch: { use(handler) { run = handler; } },
        blocks: { registerBlockType() {} },
        components: {}, element: {}, i18n: { __: text => text }, serverSideRender: {},
    };
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../blocks/remote-content/editor.js'), 'utf8'),
        { window: { wp }, URL, DOMException, setTimeout: callback => setTimeout(callback, 0) });
    return run;
}

function preview(url, selector, signal) {
    return {
        path: '/wp/v2/block-renderer/remote-content-shortcode/remote-content?context=edit',
        method: 'POST', body: JSON.stringify({ attributes: { url, selector } }), signal,
    };
}

test('same-source blocks wait, distinct sources can run and other routes bypass the queue', async () => {
    const run = middleware();
    const requests = [];
    const send = options => new Promise(resolve => {
        const { selector } = JSON.parse(options.body).attributes;
        requests.push(() => resolve(selector));
    });
    const results = ['https://example.org', 'https://EXAMPLE.org/', 'https://two.org', 'https://three.org', 'https://four.org']
        .map((url, i) => run(preview(url, 's' + i), send));
    assert.equal(requests.length, 3);
    assert.equal(run({ path: '/wp/v2/posts', method: 'POST' }, () => 'saved'), 'saved');
    requests[1]();
    assert.equal(await results[2], 's2');
    assert.equal(requests.length, 4);
    requests[0]();
    assert.equal(await results[0], 's0');
    assert.equal(requests.length, 5);
    requests.slice(2).forEach(finish => finish());
    assert.deepEqual(await Promise.all(results), ['s0', 's1', 's2', 's3', 's4']);
});

test('failure unlocks the next preview and superseded edits never fetch', async () => {
    const run = middleware();
    const url = 'https://example.org';
    const controller = new AbortController();
    let fail;
    const first = run(preview(url, 'first'), () => new Promise((_, reject) => { fail = reject; }));
    const skipped = run(preview(url, 'old', controller.signal), () => assert.fail('Sent an obsolete preview'));
    controller.abort();
    const last = run(preview(url, 'final'), async () => 'final');
    fail(new Error('Network unavailable'));
    await assert.rejects(first, /Network unavailable/);
    await assert.rejects(skipped, { name: 'AbortError' });
    assert.equal(await last, 'final');
});

test('cancelling a running preview keeps its source reserved until the server is done', async () => {
    const run = middleware();
    const url = 'https://example.org';
    const controller = new AbortController();
    let finish, started = 0;
    const cancelled = run(preview(url, 'old', controller.signal), options => new Promise(resolve => {
        assert.equal(options.signal, undefined, 'The browser must not drop a request that PHP keeps running.');
        finish = resolve;
    }));
    const next = run(preview(url, 'new'), async () => { ++started; return { rendered: 'new' }; });
    controller.abort();
    await assert.rejects(cancelled, { name: 'AbortError' });
    assert.equal(started, 0, 'The next preview started while the source was still in use.');
    finish({ rendered: 'old' });
    assert.equal((await next).rendered, 'new');
});

test('a failed import is explained and its fallback still appears', async () => {
    const spoken = [];
    const run = middleware(spoken);
    const message = 'No matching content.';
    const send = rendered => async () => ({ rendered, rcs_code: 'selector_no_matches', rcs_message: message });
    await assert.rejects(run(preview('https://example.org', 'a'), send('')), { message });
    assert.equal((await run(preview('https://example.org', 'a'), send('<p>Fallback</p>'))).rendered, '<p>Fallback</p>');
    assert.deepEqual(spoken, [['This is your fallback content. ' + message, 'polite']]);
});

test('a cancelled preview cannot announce a stale fallback after the replacement starts', async () => {
    const spoken = [];
    const run = middleware(spoken);
    const controller = new AbortController();
    let finish;
    const old = run(preview('https://example.org', 'old', controller.signal), () => new Promise(resolve => { finish = resolve; }));
    controller.abort();
    await assert.rejects(old, { name: 'AbortError' });
    const current = run(preview('https://example.org', 'new'), async () => ({ rendered: 'Current' }));
    finish({ rendered: 'Old fallback', rcs_message: 'No match.' });
    assert.equal((await current).rendered, 'Current');
    assert.deepEqual(spoken, []);
});

test('a source that is being fetched elsewhere is tried again, but not for ever', async () => {
    const run = middleware();
    const busy = { rendered: '', rcs_code: 'request_busy', rcs_message: 'Already in progress.' };
    let calls = 0;
    const result = await run(preview('https://example.org', 'a'), async () => ++calls < 3 ? busy : { rendered: 'ready' });
    assert.deepEqual([result.rendered, calls], ['ready', 3]);
    calls = 0;
    await assert.rejects(run(preview('https://example.org', 'a'), async () => { ++calls; return busy; }), { message: 'Already in progress.' });
    assert.equal(calls, 9);
    calls = 0;
    const controller = new AbortController();
    const replaced = run(preview('https://example.org', 'a', controller.signal), async () => { ++calls; controller.abort(); return busy; });
    await assert.rejects(replaced, { name: 'AbortError' });
    assert.equal(await run(preview('https://example.org', 'b'), async () => 'next'), 'next');
    assert.equal(calls, 1, 'A replaced preview kept asking for its source.');
});

test('a REST error keeps a message that people can read', async () => {
    const run = middleware();
    const reject = error => async () => { throw error; };
    const readable = run(preview('https://example.org', 'a'), reject({ code: 'block_cannot_read', message: 'Sorry, you are not allowed to read blocks of this post.' }));
    await assert.rejects(readable, error => String(error).includes('not allowed to read') && error.code === 'block_cannot_read');
    await assert.rejects(run(preview('https://example.org', 'a'), reject(undefined)), { message: '' });
});

test('pre-aborted signals reject immediately and aborts during busy backoff send no extra request', async () => {
    const run = middleware();
    const pre = new AbortController();
    pre.abort();
    await assert.rejects(run(preview('https://example.org', 'pre', pre.signal), () => assert.fail('Sent a pre-aborted preview')), { name: 'AbortError' });
    let calls = 0;
    const busy = { rendered: '', rcs_code: 'request_busy', rcs_message: 'Already in progress.' };
    const mid = new AbortController();
    const pending = run(preview('https://example.org', 'mid', mid.signal), async () => {
        ++calls;
        queueMicrotask(() => mid.abort());
        return busy;
    });
    await assert.rejects(pending, { name: 'AbortError' });
    await new Promise(resolve => setTimeout(resolve, 10));
    assert.equal(calls, 1, 'Aborted request retried after backoff.');
});
