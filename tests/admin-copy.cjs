/* Clipboard contract tests; real browser behavior is checked in the local WP lab. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const script = fs.readFileSync(path.join(__dirname, '../inc/admin.js'), 'utf8');
const shortcode = '[remote_content decode_atts="true" url="&quot;https://example.com/?a=1&amp;b=2&quot;"]q=hello&limit=5[/remote_content]';

function view(clipboard, { value = shortcode, rich = true, copyCommand } = {}) {
    const attributes = { 'aria-controls': 'generated', 'data-status': 'status', 'data-success': 'Copied', 'data-fallback': 'Selected; use Copy' };
    if (rich) { attributes['data-rcs-shortcode'] = ''; }
    const listeners = new Set();
    const status = { textContent: '' }, actions = { hidden: true };
    const field = { value, focused: false, selected: false,
        focus() { this.focused = true; }, select() { this.selected = true; } };
    let click;
    const button = {
        getAttribute: name => attributes[name],
        hasAttribute: name => name in attributes,
        setAttribute: (name, value) => { attributes[name] = value; },
        removeAttribute: name => { delete attributes[name]; },
        closest: () => actions,
        addEventListener: (event, run) => { assert.equal(event, 'click'); click = run; }
    };
    vm.runInNewContext(script, { document: {
        readyState: 'complete', querySelectorAll: selector => selector === '[data-rcs-copy]' ? [button] : [],
        addEventListener: (event, run) => { if (event === 'copy') listeners.add(run); },
        removeEventListener: (event, run) => { listeners.delete(run); },
        execCommand: copyCommand && (command => { assert.equal(command, 'copy'); return copyCommand(listeners); }),
        getElementById: id => ({ generated: field, status })[id]
    }, navigator: { clipboard } });
    assert.equal(actions.hidden, false);
    return { field, status, attributes, listeners, click: () => click() };
}

(async () => {
    let data, prevented;
    const copyEvent = listeners => {
        data = {}; prevented = 0;
        listeners.forEach(run => run({ clipboardData: { setData: (type, text) => { data[type] = text; } }, preventDefault: () => { ++prevented; } }));
        return true;
    };
    const denied = { writeText: () => assert.fail('The plain copy replaced the Shortcode block.') };
    const block = view(denied, { copyCommand: copyEvent });
    await block.click();
    assert.deepEqual(data, { 'text/plain': shortcode, 'text/html': '<!-- wp:shortcode -->\n' + shortcode + '\n<!-- /wp:shortcode -->' });
    assert.equal(prevented, 1);
    assert.equal(block.listeners.size, 0, 'The handler still changes other copies on this page.');
    assert.equal(block.status.textContent, 'Copied');
    assert.equal(block.field.focused, false);
    console.log('PASS copying a shortcode also copies it as a Shortcode block');

    const plain = [];
    const text = { writeText: async value => { plain.push(value); } };
    const comment = shortcode.replace('limit=5', 'limit=5<!-- /wp:shortcode -->');
    await view(text, { rich: false, copyCommand: () => assert.fail('A support summary became a shortcode.') }).click();
    await view(text, { value: comment, copyCommand: () => assert.fail('A comment could close the block early.') }).click();
    await view(text, { copyCommand: () => false }).click();
    await view(text, { copyCommand: () => true }).click();
    await view(text, { copyCommand: () => { throw new Error('Not supported'); } }).click();
    assert.deepEqual(plain, [shortcode, comment, shortcode, shortcode, shortcode]);
    console.log('PASS other text, comments and unsupported browsers use the plain copy');

    const writes = [];
    const copied = view({ writeText: async value => { writes.push(value); } });
    await copied.click();
    assert.deepEqual(writes, [shortcode]);
    assert.equal(copied.field.value, shortcode);
    assert.equal(copied.status.textContent, 'Copied');
    assert.equal(copied.field.focused, false);
    console.log('PASS copy preserves the complete encoded shortcode and keeps focus');

    for (const clipboard of [undefined, { writeText: async () => { throw new Error('Permission denied'); } }]) {
        const fallback = view(clipboard);
        await fallback.click();
        assert.equal(fallback.status.textContent, 'Selected; use Copy');
        assert.equal(fallback.field.focused, true);
        assert.equal(fallback.field.selected, true);
        assert.equal(fallback.attributes['aria-busy'], undefined);
    }
    console.log('PASS unavailable and denied clipboard access select the full field without false success');

    let finish, calls = 0;
    const waiting = view({ writeText: () => { ++calls; return new Promise(resolve => { finish = resolve; }); } });
    const first = waiting.click();
    assert.equal(waiting.attributes['aria-busy'], 'true');
    assert.equal(waiting.status.textContent, '');
    await waiting.click();
    assert.equal(calls, 1);
    finish(); await first;
    assert.equal(waiting.status.textContent, 'Copied');
    assert.equal(waiting.attributes['aria-busy'], undefined);
    console.log('PASS pending copy does not duplicate writes or announce early success');

    let change;
    const classes = new Set();
    const row = { classList: { toggle(name, enabled) { if (enabled) classes.add(name); else classes.delete(name); } } };
    const header = { value: 'X-Custom-Key', disabled: false, closest: selector => selector === 'tr' ? row : null };
    const auth = {
        value: 'bearer',
        form: { querySelector: selector => selector === 'input[name="header"]' ? header : null },
        addEventListener(event, run) { assert.equal(event, 'change'); change = run; }
    };
    vm.runInNewContext(script, { document: {
        readyState: 'complete', querySelectorAll: selector => selector === 'select[name="auth"]' ? [auth] : [],
        addEventListener: () => {}
    } });
    assert(classes.has('rcs-field-inactive'));
    auth.value = 'api_key';
    change();
    assert(!classes.has('rcs-field-inactive'));
    auth.value = 'basic';
    change();
    assert(classes.has('rcs-field-inactive'));
    assert.equal(header.value, 'X-Custom-Key');
    assert.equal(header.disabled, false);
    console.log('PASS changing authentication only dims the header row and preserves the header value');

    let press;
    const questions = [];
    const remove = {
        getAttribute: name => name === 'data-rcs-confirm' ? 'Delete the connection “news”?' : null,
        addEventListener(event, run) { assert.equal(event, 'click'); press = run; }
    };
    let answer = false;
    vm.runInNewContext(script, { document: {
        readyState: 'complete', querySelectorAll: selector => selector === '[data-rcs-confirm]' ? [remove] : [],
        addEventListener: () => {}
    }, window: { confirm: text => { questions.push(text); return answer; } } });
    let stopped = 0;
    const event = { preventDefault: () => { ++stopped; } };
    press(event);
    assert.equal(stopped, 1);
    answer = true;
    press(event);
    assert.equal(stopped, 1);
    assert.deepEqual(questions, ['Delete the connection “news”?', 'Delete the connection “news”?']);
    console.log('PASS deleting a connection waits for confirmation');
})().catch(error => { console.error(error); process.exitCode = 1; });
