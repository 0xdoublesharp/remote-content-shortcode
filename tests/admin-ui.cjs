/* Run against a disposable WordPress site with Free activated and Playwright on NODE_PATH.
 * RCS_UI_URL, RCS_UI_USER and RCS_UI_PASSWORD identify the test administrator.
 * RCS_UI_BROWSERS defaults to chromium; RCS_UI_REPORT_DIR must be on Scratch.
 * RCS_UI_TEST_MATCH optionally selects test names; RCS_UI_EXECUTABLE_PATH selects an installed browser.
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const playwright = require('playwright');

const base = process.env.RCS_UI_URL || 'http://127.0.0.1:8896';
const output = path.resolve(process.env.RCS_UI_REPORT_DIR || '');
const roots = ['/Volumes/Scratch/remote-content-shortcode/'];
if (process.env.GITHUB_ACTIONS === 'true' && process.env.RUNNER_TEMP) {
    roots.push(path.resolve(process.env.RUNNER_TEMP) + path.sep);
}
assert(roots.some(root => output.startsWith(root)), 'Browser evidence must stay on project Scratch or RUNNER_TEMP.');
assert(process.env.RCS_UI_USER && process.env.RCS_UI_PASSWORD, 'Set disposable test administrator credentials.');
fs.mkdirSync(output, { recursive: true });

(async () => {
    let failures = 0;
    for (const engine of (process.env.RCS_UI_BROWSERS || 'chromium').split(',')) {
        assert(['chromium', 'firefox', 'webkit'].includes(engine), 'Unsupported browser engine.');
        const browser = await playwright[engine].launch(process.env.RCS_UI_EXECUTABLE_PATH ? { executablePath: process.env.RCS_UI_EXECUTABLE_PATH } : {});
        try {
            const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
            const page = await context.newPage();
            page.setDefaultTimeout(8000);
            const results = [], errors = [];
            page.on('pageerror', error => errors.push({ message: error.message, url: page.url(), stack: error.stack }));
            async function check(name, run) {
                if (process.env.RCS_UI_TEST_MATCH && !new RegExp(process.env.RCS_UI_TEST_MATCH).test(name)) { return; }
                try {
                    await run();
                    results.push({ name, status: 'PASS' });
                    console.log('PASS', engine, name);
                } catch (error) {
                    ++failures;
                    results.push({ name, status: 'FAIL', error: error.message });
                    console.error('FAIL', engine, name, error.message);
                    await page.screenshot({ path: path.join(output, engine + '-failure-' + results.length + '.png'), fullPage: true }).catch(() => {});
                }
            }
            async function tab(name = 'builder') {
                await page.goto(base + '/wp-admin/tools.php?page=remote-content-shortcode&tab=' + name);
            }
            function isBuilderResponse(response) {
                const url = new URL(response.url()), current = new URL(page.url());
                return response.request().method() === 'POST' && url.origin === current.origin &&
                    url.pathname === current.pathname && url.searchParams.get('page') === 'remote-content-shortcode';
            }
            async function waitForEditor() {
                await page.waitForFunction(() => document.querySelector('.rcs-workspace')?.getAttribute('aria-busy') === 'false');
            }
            async function submit(name) {
                const button = page.getByRole('button', { name, exact: true });
                if (await page.locator('.rcs-workspace').count() && await button.evaluate(element => !!element.closest('form.rcs-builder'))) {
                    await Promise.all([page.waitForResponse(isBuilderResponse), button.click()]);
                    await waitForEditor();
                } else {
                    await Promise.all([page.waitForNavigation(), button.click()]);
                }
            }
            const field = name => page.getByLabel(name, { exact: true });
            async function reveal(name) {
                const section = field(name).locator('xpath=ancestor::details');
                if (await section.count() && await section.getAttribute('open') === null) {
                    await section.locator('summary').click();
                }
            }
            await page.goto(base + '/wp-login.php');
            await field('Username or Email Address').fill(process.env.RCS_UI_USER);
            await field('Password').fill(process.env.RCS_UI_PASSWORD);
            await Promise.all([page.waitForURL('**/wp-admin/**'), page.getByRole('button', { name: 'Log In', exact: true }).click()]);

            await check('preview contains fixed CSS and preserves usable admin controls', async () => {
                await tab();
                await field('Source URL').fill('http://127.0.0.1/private');
                await reveal('Fallback HTML');
                await field('Fallback HTML').fill('<main><div id="rcs-ui-overlay" style="position:fixed;top:0;left:0;width:100vw;height:100vh;z-index:2147483647;background:white">Contained preview</div></main>');
                await submit('Test content');
                const frame = page.getByTitle('Remote content preview', { exact: true });
                assert.equal(await frame.getAttribute('sandbox'), '');
                await page.frameLocator('iframe[title="Remote content preview"]').getByText('Contained preview', { exact: true }).waitFor();
                assert.equal(await page.locator('#rcs-ui-overlay, .wrap main').count(), 0);
                await page.getByRole('button', { name: 'Generate shortcode', exact: true }).click({ trial: true });
                await field('Source URL').click();
                await page.screenshot({ path: path.join(output, engine + '-contained-preview.png'), fullPage: true });
            });
            await check('sanitized HTML is keyboard accessible by name', async () => {
                await page.locator('summary').filter({ hasText: 'Sanitized HTML' }).click();
                await field('Sanitized HTML').focus();
                assert(await field('Sanitized HTML').evaluate(element => document.activeElement === element));
            });
            await check('builder retains settings and supports 30-second shortcode generation', async () => {
                await tab();
                await field('Source URL').fill('https://example.com/article?language=en');
                await field('CSS selector').fill('main');
                await reveal('Remove selector');
                await field('Remove selector').fill('aside');
                await reveal('HTTP method');
                await field('HTTP method').selectOption('POST');
                await field('POST body').fill('q=hello&limit=5');
                await reveal('Cache lifetime (seconds)');
                await field('Cache lifetime (seconds)').fill('300');
                await field('Timeout (seconds)').fill('30');
                await field('Rewrite relative URLs').selectOption('true');
                await submit('Generate shortcode');
                assert.equal(await field('Source URL').inputValue(), 'https://example.com/article?language=en');
                assert.equal(await field('CSS selector').inputValue(), 'main');
                assert.equal(await field('Remove selector').inputValue(), 'aside');
                assert.equal(await field('HTTP method').inputValue(), 'POST');
                assert.equal(await field('POST body').inputValue(), 'q=hello&limit=5');
                assert.equal(await field('Cache lifetime (seconds)').inputValue(), '300');
                assert.equal(await field('Timeout (seconds)').inputValue(), '30');
                assert.equal(await field('Rewrite relative URLs').inputValue(), 'true');
                assert((await field('Generated shortcode').inputValue()).includes(' timeout="30"'));
                assert((await page.locator('.wrap').innerText()).includes('five seconds'));
            });
            await check('builder retains public values after a validation error', async () => {
                await field('POST body').fill('[remote_content url="https://example.com"]');
                await submit('Generate shortcode');
                assert((await page.locator('.notice-error').innerText()).includes('invalid_builder_body'));
                assert.equal(await field('CSS selector').inputValue(), 'main');
                assert.equal(await field('POST body').inputValue(), '[remote_content url="https://example.com"]');
            });
            await check('builder invalid URL has one recovery notice for Test and Generate', async () => {
                await tab();
                await field('Source URL').fill('ftp://example.com/');
                await field('CSS selector').fill('h1');
                for (const action of ['Test content', 'Generate shortcode']) {
                    await submit(action);
                    assert.equal(await page.locator('.rcs-workspace .notice').count(), 1);
                    assert.equal(await page.locator('.rcs-url-notice').count(), 1);
                    assert(!(await page.locator('.rcs-workspace').innerText()).includes('Request failed.'));
                    assert.equal(await field('Source URL').getAttribute('aria-invalid'), 'true');
                    assert.equal(await field('CSS selector').inputValue(), 'h1');
                    await page.getByRole('link', { name: 'Correct the Source URL', exact: true }).click();
                    assert(await field('Source URL').evaluate(element => document.activeElement === element));
                }
                await field('Source URL').fill('https://example.com/articles');
                await submit('Generate shortcode');
                assert.equal(await page.locator('.rcs-workspace .notice').count(), 0);
                assert.equal(await field('Source URL').getAttribute('aria-invalid'), null);
                assert((await field('Generated shortcode').inputValue()).includes('https://example.com/articles'));
            });
            await check('mobile validation focuses the source above the error guidance', async () => {
                await page.setViewportSize({ width: 390, height: 844 });
                try {
                    await tab();
                    await field('Source URL').fill('ftp://example.com/');
                    await submit('Generate shortcode');
                    assert(await field('Source URL').evaluate(input => document.activeElement === input));
                    const error = await page.locator('#rcs-error-url').boundingBox();
                    assert(error.y > 0 && error.y + error.height < 844);
                } finally {
                    await page.setViewportSize({ width: 1440, height: 1000 });
                }
            });
            await check('persistent editor keeps preview and shortcode aligned without navigation', async () => {
                await tab();
                let navigations = 0;
                const recordNavigation = frame => { if (frame === page.mainFrame()) ++navigations; };
                page.on('framenavigated', recordNavigation);
                try {
                    await page.evaluate(() => {
                        window.__rcsEditorSession = 'persistent-editor';
                        window.addEventListener('copy', event => { window.__rcsCopiedShortcode = event.clipboardData.getData('text/plain'); });
                    });
                    const previewStatus = page.locator('#rcs-preview-status');
                    const codeStatus = page.locator('#rcs-shortcode-status');
                    const codePanel = page.locator('#rcs-shortcode-panel');
                    const code = field('Generated shortcode');
                    const copy = page.locator('[data-rcs-copy]');
                    const frame = page.getByTitle('Remote content preview', { exact: true });
                    assert.equal(await previewStatus.getAttribute('role'), 'status');
                    assert.equal(await codeStatus.getAttribute('role'), 'status');
                    await field('Source URL').fill('http://127.0.0.1/private');
                    await field('CSS selector').fill('main');
                    await reveal('Fallback HTML');
                    await field('Fallback HTML').fill('<main><article>Persistent editor preview</article></main>');

                    await submit('Generate shortcode');
                    const firstCode = await code.inputValue();
                    assert(firstCode.includes('selector="&quot;main&quot;"'));
                    assert.equal(await page.locator('#rcs-preview-content iframe').count(), 0);
                    assert.equal(await codePanel.getAttribute('data-state'), 'unverified');
                    assert.equal(await copy.isDisabled(), false);
                    await copy.click();
                    assert.equal(await page.evaluate(() => window.__rcsCopiedShortcode), firstCode);

                    await submit('Test content');
                    assert.equal(await code.inputValue(), firstCode, 'Test must generate the exact shortcode for the submitted settings.');
                    assert.equal(await codePanel.getAttribute('data-state'), 'unverified', 'A fallback preview does not verify the source.');
                    assert.equal(await frame.getAttribute('sandbox'), '');
                    assert.equal(await frame.getAttribute('data-stale-preview'), null);
                    await page.frameLocator('iframe[title="Remote content preview"]').getByText('Persistent editor preview', { exact: true }).waitFor();
                    await frame.evaluate(element => { element.dataset.rcsTestIdentity = 'first-preview'; });
                    const firstPreview = await frame.getAttribute('srcdoc');

                    await reveal('Cache lifetime (seconds)');
                    await field('Cache lifetime (seconds)').fill('300');
                    assert.equal(await previewStatus.innerText(), 'Fallback preview');
                    assert.equal(await copy.isDisabled(), true);
                    await field('Cache lifetime (seconds)').fill('3600');
                    assert.equal(await copy.isDisabled(), false);
                    assert.equal(await codePanel.getAttribute('data-state'), 'unverified');
                    await field('CSS selector').fill('section');
                    assert.equal(await frame.getAttribute('data-stale-preview'), 'true');
                    await field('CSS selector').fill('main');
                    assert.equal(await frame.getAttribute('data-stale-preview'), null);
                    assert.equal(await previewStatus.innerText(), 'Fallback preview');
                    assert.equal(await codeStatus.innerText(), 'Generated · preview not verified');
                    assert.equal(await copy.isDisabled(), false);

                    await field('CSS selector').fill('article');
                    assert.equal((await previewStatus.innerText()).trim(), 'Needs refresh');
                    assert.equal((await codeStatus.innerText()).trim(), 'Settings changed');
                    assert.equal(await copy.isDisabled(), true);
                    await submit('Generate shortcode');
                    const updatedCode = await code.inputValue();
                    assert.notEqual(updatedCode, firstCode);
                    assert(updatedCode.includes('selector="&quot;article&quot;"'));
                    assert.equal(await frame.getAttribute('data-rcs-test-identity'), 'first-preview', 'Generate must retain the existing iframe element.');
                    assert.equal(await frame.getAttribute('srcdoc'), firstPreview);
                    assert.equal((await previewStatus.innerText()).trim(), 'Needs refresh');
                    assert.equal(await copy.isDisabled(), false);
                    await submit('Test content');
                    assert.equal(await code.inputValue(), updatedCode);
                    await copy.click();
                    assert.equal(await page.evaluate(() => window.__rcsCopiedShortcode), updatedCode);

                    await frame.evaluate(element => { element.dataset.rcsTestIdentity = 'before-delayed-response'; });
                    let releaseResponse, markResponseCaptured, captureTimer;
                    const responseGate = new Promise(resolve => { releaseResponse = resolve; });
                    const responseCaptured = new Promise(resolve => { markResponseCaptured = resolve; });
                    const builderUrl = page.url();
                    const holdResponse = async route => {
                        if (route.request().method() !== 'POST') return route.continue();
                        // Forward the original request once, then hold only its response.
                        const response = await route.fetch();
                        markResponseCaptured();
                        await responseGate;
                        await route.fulfill({ response });
                    };
                    await page.route(builderUrl, holdResponse);
                    try {
                        await page.getByRole('button', { name: 'Test content', exact: true }).click();
                        await Promise.race([
                            responseCaptured,
                            new Promise((resolve, reject) => { captureTimer = setTimeout(() => reject(new Error('Builder POST response was not captured.')), 8000); }),
                        ]);
                        clearTimeout(captureTimer);
                        assert.equal(await page.locator('.rcs-workspace').getAttribute('aria-busy'), 'true');
                        await field('CSS selector').fill('section');
                        assert.equal((await previewStatus.innerText()).trim(), 'Needs refresh');
                        assert.equal((await codeStatus.innerText()).trim(), 'Settings changed');
                        assert.equal(await copy.isDisabled(), true);
                        const responseSettled = page.waitForResponse(isBuilderResponse);
                        releaseResponse();
                        await responseSettled;
                        await waitForEditor();
                        assert.equal(await field('CSS selector').inputValue(), 'section');
                        assert.equal(await code.inputValue(), updatedCode, 'An outdated response must not replace the displayed shortcode.');
                        assert.equal(await frame.getAttribute('data-rcs-test-identity'), 'before-delayed-response', 'An outdated response must not replace the preview.');
                        assert.equal((await previewStatus.innerText()).trim(), 'Needs refresh');
                        assert.equal((await codeStatus.innerText()).trim(), 'Settings changed');
                        assert.equal(await copy.isDisabled(), true);
                    } finally {
                        clearTimeout(captureTimer);
                        releaseResponse();
                        await page.unroute(builderUrl, holdResponse);
                    }

                    await submit('Test content');
                    assert((await code.inputValue()).includes('selector="&quot;section&quot;"'));
                    assert.equal(await copy.isDisabled(), false);
                    await copy.click();
                    assert.equal(await page.evaluate(() => window.__rcsCopiedShortcode), await code.inputValue());
                    await frame.evaluate(element => { window.__rcsRetainedPreview = element; });
                    const retainedPreview = await frame.getAttribute('srcdoc');
                    await field('Fallback HTML').fill('');
                    await submit('Test content');
                    assert(await frame.evaluate(element => element === window.__rcsRetainedPreview), 'A failed retest must retain the same iframe element.');
                    assert.equal(await frame.getAttribute('srcdoc'), retainedPreview);
                    assert.equal(await frame.getAttribute('data-stale-preview'), 'true');
                    assert.equal((await previewStatus.innerText()).trim(), 'Needs refresh');
                    assert.equal(await codePanel.getAttribute('data-state'), 'unverified');
                    assert.equal((await codeStatus.innerText()).trim(), 'Generated · preview not verified');
                    assert.equal(await copy.isDisabled(), false);
                    await copy.click();
                    assert.equal(await page.evaluate(() => window.__rcsCopiedShortcode), await code.inputValue());
                    const feedback = (await page.locator('#rcs-editor-feedback').innerText()).trim();
                    assert(/preview|content|source|request/i.test(feedback), 'A failed retest must explain the problem.');
                    assert(!/WP_Error|Stack trace|Fatal error|TypeError/.test(feedback), 'Failure feedback must use plain language.');
                    assert.equal(navigations, 0, 'Editor actions must not navigate the main page.');
                    assert.equal(await page.evaluate(() => window.__rcsEditorSession), 'persistent-editor');
                } finally {
                    page.off('framenavigated', recordNavigation);
                }
            });
            await check('a copied shortcode can be pasted straight into a post', async () => {
                await tab();
                await field('Source URL').fill('https://example.com/news?a=1&b=2');
                await field('CSS selector').fill('main > p');
                await submit('Generate shortcode');
                const shortcode = await field('Generated shortcode').inputValue();
                await page.getByRole('button', { name: 'Copy shortcode', exact: true }).click();
                await page.getByText('Shortcode copied.', { exact: true }).waitFor();
                try {
                    await page.goto(base + '/wp-admin/post-new.php');
                    await page.waitForFunction(() => wp.data.select('core/editor')?.getCurrentPostId());
                    await page.evaluate(() => {
                        wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
                        wp.data.dispatch('core/block-editor').insertDefaultBlock();
                    });
                    const canvas = await page.locator('iframe[name="editor-canvas"]').count() ? page.frameLocator('iframe[name="editor-canvas"]') : page;
                    await canvas.locator('[data-type="core/paragraph"]').first().click();
                    await page.keyboard.press('ControlOrMeta+V');
                    await page.waitForFunction(() => wp.data.select('core/block-editor').getBlocks().some(block => block.name === 'core/shortcode'));
                    const blocks = await page.evaluate(() => wp.data.select('core/block-editor').getBlocks().map(block => [block.name, block.attributes.text]));
                    assert.deepEqual(blocks, [['core/shortcode', shortcode]]);
                } finally {
                    page.once('dialog', dialog => dialog.accept());
                    await page.goto(base + '/wp-admin/');
                }
            });
            await check('a refused number opens its settings group', async () => {
                await tab();
                await field('Source URL').fill('http://127.0.0.1/private');
                await reveal('Cache lifetime (seconds)');
                await field('Cache lifetime (seconds)').fill('604800');
                const group = page.locator('details').filter({ has: field('Cache lifetime (seconds)') });
                await group.locator('summary').click();
                assert.equal(await group.getAttribute('open'), null);
                await page.getByRole('button', { name: 'Generate shortcode', exact: true }).click();
                assert.equal(await group.getAttribute('open'), '');
                assert(await field('Cache lifetime (seconds)').evaluate(element => document.activeElement === element), 'The number to correct does not have focus.');
                assert((await group.innerText()).includes('86400'), 'The limit is not stated.');
            });
            await check('correcting a refused address makes the earlier result usable again', async () => {
                await tab();
                await field('Source URL').fill('http://127.0.0.1/private');
                await submit('Generate shortcode');
                const copy = page.locator('[data-rcs-copy]'), status = page.locator('#rcs-shortcode-status');
                await field('Source URL').fill('ftp://example.com/');
                await submit('Generate shortcode');
                assert.equal((await status.innerText()).trim(), 'Fix the error before copying');
                assert.equal(await copy.isDisabled(), true);
                await field('Source URL').fill('http://127.0.0.1/private');
                assert.equal(await field('Source URL').getAttribute('aria-invalid'), null);
                assert.equal(await field('Source URL').getAttribute('aria-describedby'), 'rcs-help-url');
                assert.equal(await page.locator('.rcs-url-notice, #rcs-error-url').count(), 0);
                assert.equal((await status.innerText()).trim(), 'Generated · preview not verified');
                assert.equal(await copy.isDisabled(), false);
            });
            await check('failed and refused tests never pass off the earlier preview as the new one', async () => {
                await tab();
                await field('Source URL').fill('http://127.0.0.1/private');
                await reveal('Fallback HTML');
                await field('Fallback HTML').fill('<p>Earlier preview</p><a href="' + base + '/?rcs-preview-link">Imported link</a>');
                await submit('Test content');
                const preview = page.locator('#rcs-preview-content'), status = page.locator('#rcs-preview-status');
                const frame = page.frameLocator('iframe[title="Remote content preview"]');
                const visits = [];
                const watch = request => { if (request.url().includes('rcs-preview-link')) visits.push(request.url()); };
                page.on('request', watch);
                await frame.getByText('Imported link', { exact: true }).click();
                await page.waitForTimeout(500);
                page.off('request', watch);
                assert.deepEqual(visits, [], 'A link left the preview.');
                assert(await frame.getByText('Earlier preview', { exact: true }).isVisible());
                await reveal('Connection');
                await field('Connection').fill('two words');
                await submit('Test content');
                assert.equal((await status.innerText()).trim(), 'Needs refresh');
                assert.equal(await preview.locator('.rcs-preview-empty').count(), 0, 'The first-run prompt appeared below an earlier preview.');
                assert((await page.locator('#rcs-editor-feedback .notice-error').innerText()).includes('An alias has no spaces.'));
                await field('Connection').fill('');
                await field('Fallback HTML').fill('');
                await submit('Test content');
                assert((await preview.innerText()).startsWith('Previous preview. The latest test failed.'));
                assert(await frame.getByText('Earlier preview', { exact: true }).isVisible());
                assert.equal((await status.innerText()).trim(), 'Needs refresh');
            });
            await check('the preview displays literal markup in code examples', async () => {
                await tab();
                await field('Source URL').fill('http://127.0.0.1/private');
                await reveal('Fallback HTML');
                await field('Fallback HTML').fill('<code>&lt;strong&gt;Example&lt;/strong&gt;</code>');
                await submit('Test content');
                const example = page.frameLocator('iframe[title="Remote content preview"]').locator('code');
                assert.equal(await example.innerText(), '<strong>Example</strong>');
            });
            await check('clearing the cache keeps the tested result on screen', async () => {
                await tab();
                await field('Source URL').fill('http://127.0.0.1/private');
                await reveal('Fallback HTML');
                await field('Fallback HTML').fill('<p>Kept preview</p>');
                await submit('Test content');
                const code = await field('Generated shortcode').inputValue();
                await reveal('Cache lifetime (seconds)');
                await submit('Clear cache');
                assert((await page.locator('#rcs-clear-status').innerText()).includes('No matching cache entries.'));
                assert(await page.getByRole('button', { name: 'Clear cache', exact: true }).evaluate(element => document.activeElement === element), 'Clearing the cache moved focus.');
                assert.equal((await page.locator('#rcs-preview-status').innerText()).trim(), 'Fallback preview');
                assert.equal(await field('Generated shortcode').inputValue(), code);
                assert.equal(await page.locator('[data-rcs-copy]').isDisabled(), false);
                await field('CSS selector').fill('main');
                assert.equal((await page.locator('#rcs-clear-status').innerText()).trim(), '', 'An old clearing result stayed after a change.');
            });
            await check('a late cache response cannot mark the replacement URL invalid', async () => {
                await tab();
                await field('Source URL').fill('unfinished address');
                await reveal('Cache lifetime (seconds)');
                const target = page.url();
                await page.route(target, async route => {
                    const response = await route.fetch();
                    await field('Source URL').fill('https://example.org/updated');
                    await route.fulfill({ response });
                }, { times: 1 });
                await submit('Clear cache');
                assert.equal(await field('Source URL').inputValue(), 'https://example.org/updated');
                assert.equal(await field('Source URL').getAttribute('aria-invalid'), null);
                assert.equal((await page.locator('#rcs-clear-status').textContent()).trim(), '');
            });
            await check('a lost connection looks like an error and keeps the settings', async () => {
                await tab();
                await field('Source URL').fill('http://127.0.0.1/private');
                await reveal('Cache lifetime (seconds)');
                const lose = route => route.request().method() === 'POST' ? route.abort() : route.continue();
                await page.route(page.url(), lose);
                try {
                    for (const [name, region] of [['Test content', '#rcs-editor-feedback'], ['Clear cache', '#rcs-clear-status']]) {
                        await page.getByRole('button', { name, exact: true }).click();
                        assert((await page.locator(region + ' .notice-error').innerText()).includes('could not be completed'));
                        await waitForEditor();
                    }
                } finally { await page.unroute(page.url(), lose); }
                assert.equal(await field('Source URL').inputValue(), 'http://127.0.0.1/private');
                await submit('Generate shortcode');
                assert.equal((await page.locator('#rcs-editor-feedback').textContent()).trim(), 'Shortcode updated.', 'A preview was mentioned although there is none.');
            });
            await check('testing and generating from the keyboard keeps focus on the button', async () => {
                await tab();
                await field('Source URL').fill('http://127.0.0.1/private');
                for (const name of ['Test content', 'Generate shortcode']) {
                    const button = page.getByRole('button', { name, exact: true });
                    await button.focus();
                    await Promise.all([page.waitForResponse(isBuilderResponse), page.keyboard.press('Enter')]);
                    await waitForEditor();
                    assert(await button.evaluate(element => document.activeElement === element), name + ' lost keyboard focus.');
                    assert.equal(await button.getAttribute('aria-disabled'), null);
                }
            });
            await check('editor remains usable without JavaScript', async () => {
                const plain = await browser.newContext({ javaScriptEnabled: false, reducedMotion: 'reduce', storageState: await context.storageState(), viewport: { width: 390, height: 844 } });
                try {
                    const nojs = await plain.newPage();
                    await nojs.goto(base + '/wp-admin/tools.php?page=remote-content-shortcode&tab=builder');
                    await nojs.getByLabel('Source URL', { exact: true }).fill('http://127.0.0.1/private');
                    await nojs.getByLabel('CSS selector', { exact: true }).fill('h1');
                    await nojs.locator('details').filter({ has: nojs.getByLabel('Fallback HTML', { exact: true }) }).locator('summary').click();
                    await nojs.getByLabel('Fallback HTML', { exact: true }).fill('<h1>Without scripts</h1>');
                    await Promise.all([nojs.waitForNavigation(), nojs.getByRole('button', { name: 'Test content', exact: true }).click()]);
                    assert.equal(await nojs.getByTitle('Remote content preview', { exact: true }).getAttribute('sandbox'), '');
                    assert.equal(await nojs.locator('#rcs-shortcode-panel').getAttribute('data-state'), 'unverified');
                    await nojs.getByText('Inspect shortcode', { exact: true }).click();
                    assert(await nojs.getByLabel('Generated shortcode', { exact: true }).isVisible());
                    const shortcode = await nojs.getByLabel('Generated shortcode', { exact: true }).inputValue();
                    assert(shortcode.includes('decode_atts="true"'));
                    assert(shortcode.includes('selector="&quot;h1&quot;"'));
                    assert(!/\s(?:method|timeout|cache)=/.test(shortcode), 'Unchanged defaults are omitted from the shortcode.');
                    assert.equal(await nojs.locator('[data-rcs-copy]').isVisible(), false);
                } finally { await plain.close(); }
            });
            const alias = 'ui_' + engine;
            const savedConnection = () => page.locator('details.rcs-connection').filter({ has: page.locator('input[name="alias"][value="' + alias + '"]') });
            const newConnection = () => page.locator('form').filter({ has: page.locator('input[name="new_connection"]') });
            await check('invalid connection creation retains public scope and clears its secret', async () => {
                await tab('connections');
                const form = page.locator('form').filter({ has: page.locator('input[name="alias"][value=""]') });
                await form.getByLabel('Alias', { exact: true }).fill(alias);
                await form.getByLabel('HTTPS origin', { exact: true }).fill('http://example.com');
                await form.getByLabel('Exact endpoint path', { exact: true }).fill('/endpoint');
                await form.getByLabel('Secret', { exact: true }).fill('ui-disposable-token');
                await Promise.all([page.waitForNavigation(), form.getByRole('button', { name: 'Save connection', exact: true }).click()]);
                const retained = page.locator('form').filter({ has: page.locator('input[name="alias"][value="' + alias + '"]') });
                assert.equal(await retained.getByLabel('HTTPS origin', { exact: true }).inputValue(), 'http://example.com');
                assert.equal(await retained.getByLabel('Exact endpoint path', { exact: true }).inputValue(), '/endpoint');
                assert.equal(await retained.getByLabel('Secret', { exact: true }).inputValue(), '');
                assert(!(await page.content()).includes('ui-disposable-token'));
                await retained.getByLabel('HTTPS origin', { exact: true }).fill('https://example.com');
                await retained.getByLabel('Secret', { exact: true }).fill('ui-disposable-token');
                await Promise.all([page.waitForNavigation(), retained.getByRole('button', { name: 'Save connection', exact: true }).click()]);
                await page.locator('.notice-success').waitFor();
            });
            await check('adding a connection never replaces a saved one', async () => {
                await tab('connections');
                await newConnection().getByLabel('Alias', { exact: true }).fill(alias);
                await newConnection().getByLabel('HTTPS origin', { exact: true }).fill('https://other.example.com');
                await newConnection().getByLabel('Exact endpoint path', { exact: true }).fill('/other');
                await newConnection().getByLabel('Secret', { exact: true }).fill('ui-other-token');
                await Promise.all([page.waitForNavigation(), newConnection().getByRole('button', { name: 'Save connection', exact: true }).click()]);
                const input = newConnection().getByLabel('Alias', { exact: true });
                assert.equal(await input.getAttribute('aria-invalid'), 'true');
                assert(await input.evaluate(element => document.activeElement === element), 'The field to correct does not have focus.');
                assert((await newConnection().locator('.rcs-field-error').innerText()).includes('already uses this alias'));
                assert.equal(await newConnection().getByLabel('HTTPS origin', { exact: true }).inputValue(), 'https://other.example.com');
                assert.equal(await savedConnection().getAttribute('open'), null);
                await savedConnection().locator('summary').click();
                assert.equal(await savedConnection().getByLabel('HTTPS origin', { exact: true }).inputValue(), 'https://example.com');
            });
            await check('invalid connection edit retains unchecked methods without populating another form', async () => {
                await tab('connections');
                await savedConnection().locator('summary').click();
                const form = page.locator('form').filter({ has: page.locator('input[name="alias"][value="' + alias + '"]') });
                await form.getByLabel('HTTPS origin', { exact: true }).fill('http://edited.example.com');
                await form.getByLabel('GET', { exact: true }).uncheck();
                await Promise.all([page.waitForNavigation(), form.getByRole('button', { name: 'Save connection', exact: true }).click()]);
                const retained = page.locator('form').filter({ has: page.locator('input[name="alias"][value="' + alias + '"]') });
                assert.equal(await retained.getByLabel('HTTPS origin', { exact: true }).inputValue(), 'http://edited.example.com');
                assert.equal(await retained.getByLabel('GET', { exact: true }).isChecked(), false);
                assert.equal(await page.locator('form').filter({ has: page.locator('input[name="alias"][value=""]') }).getByLabel('HTTPS origin', { exact: true }).inputValue(), '');
            });
            await check('deleting a connection asks first', async () => {
                await tab('connections');
                await savedConnection().locator('summary').click();
                const remove = savedConnection().getByRole('button', { name: 'Delete connection', exact: true });
                let question = '';
                page.once('dialog', async dialog => { question = dialog.message(); await dialog.dismiss(); });
                await remove.click();
                assert(question.includes(alias), 'The confirmation does not name the connection.');
                assert(await remove.isVisible(), 'Cancelling left the page.');
                page.once('dialog', dialog => dialog.accept());
                await Promise.all([page.waitForNavigation(), remove.click()]);
                assert.equal((await page.locator('.notice-success').innerText()).trim(), 'Connection deleted.');
                assert.equal(await savedConnection().count(), 0);
            });
            await check('connection fields have WordPress text-input styling', async () => {
                await tab('connections');
                const input = page.locator('.wrap input.regular-text').first();
                assert.equal(await input.getAttribute('type'), 'text');
                assert((await input.boundingBox()).height >= 30);
                assert.equal(await input.evaluate(element => getComputedStyle(element).borderTopStyle), 'solid');
            });
            await check('the API key header is muted for other authentication types and still submits', async () => {
                await tab('connections');
                const form = page.locator('form').filter({ has: page.locator('input[name="alias"][value=""]') });
                const auth = form.getByLabel('Authentication', { exact: true });
                const header = form.getByLabel('API key header', { exact: true });
                const muted = () => header.evaluate(element => element.closest('tr').classList.contains('rcs-field-inactive'));
                assert.equal(await auth.inputValue(), 'bearer');
                assert.equal(await muted(), true);
                await auth.selectOption('api_key');
                assert.equal(await muted(), false);
                await header.fill('X-Custom-Key');
                await auth.selectOption('basic');
                assert.equal(await muted(), true);
                assert.equal(await header.isDisabled(), false);
                assert.equal(await form.evaluate(element => new FormData(element).get('header')), 'X-Custom-Key');
            });
            await check('the support summary can be copied from Help', async () => {
                await tab('help');
                await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async value => { window.__rcsCopiedSummary = value; } } }));
                await page.getByRole('button', { name: 'Copy support summary', exact: true }).click();
                await page.getByText('Support summary copied.', { exact: true }).waitFor();
                assert.equal(await page.evaluate(() => window.__rcsCopiedSummary), await field('Support summary').inputValue());
            });
            await check('the block asks for its source in place and loads it once', async () => {
                const previews = [];
                let reply = { rendered: '<p>Block preview</p><a href="' + base + '/?rcs-block-link">Imported link</a>' };
                const renderer = url => url.href.includes('block-renderer');
                await page.route(renderer, route => {
                    previews.push(route.request().postDataJSON().attributes);
                    return route.fulfill({ contentType: 'application/json', body: JSON.stringify(reply) });
                });
                try {
                    await page.goto(base + '/wp-admin/post-new.php');
                    await page.waitForFunction(() => window.wp?.blocks?.getBlockType('remote-content-shortcode/remote-content') && wp.data.select('core/editor')?.getCurrentPostId());
                    const id = await page.evaluate(() => {
                        wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
                        const block = wp.blocks.createBlock('remote-content-shortcode/remote-content');
                        wp.data.dispatch('core/block-editor').insertBlock(block);
                        return block.clientId;
                    });
                    const attributes = () => page.evaluate(id => wp.data.select('core/block-editor').getBlockAttributes(id), id);
                    const canvas = await page.locator('iframe[name="editor-canvas"]').count() ? page.frameLocator('iframe[name="editor-canvas"]') : page;
                    const block = canvas.locator('[data-block="' + id + '"]');
                    const source = block.getByLabel('Source URL', { exact: true });
                    const focused = locator => locator.evaluate(element => element.ownerDocument.activeElement === element);
                    await source.pressSequentially('https://example.com');
                    await page.waitForTimeout(1000);
                    assert.equal(previews.length, 0, 'Typing an address started an import.');
                    assert.equal((await attributes()).url, '', 'Typing an address changed the post.');
                    await source.fill('example.com/news');
                    await source.press('Enter');
                    assert.equal(await source.getAttribute('aria-invalid'), 'true');
                    assert(await focused(source), 'The address to correct does not have focus.');
                    await source.fill(' https://example.com/news ');
                    await block.getByLabel('CSS selector (optional)', { exact: true }).fill('main');
                    await block.getByRole('button', { name: 'Show content', exact: true }).click();
                    await block.getByText('Block preview', { exact: true }).waitFor();
                    assert.deepEqual(previews.map(({ url, selector }) => [url, selector]), [['https://example.com/news', 'main']]);
                    assert(await focused(block), 'Keyboard focus left the block when its preview replaced the form.');
                    await page.evaluate(() => wp.data.dispatch('core/editor').undo());
                    const { url, selector } = await attributes();
                    assert.deepEqual([url, selector], ['', ''], 'One undo must revert the setup.');
                    await page.evaluate(() => wp.data.dispatch('core/editor').redo());
                    await block.getByText('Block preview', { exact: true }).waitFor();
                    const link = await block.getByText('Imported link', { exact: true }).boundingBox();
                    assert(await block.getByText('Imported link', { exact: true }).evaluate(el => !!el.closest('[inert]')), 'Rendered preview HTML is not inert.');
                    await page.mouse.click(link.x + link.width / 2, link.y + link.height / 2);
                    await page.waitForTimeout(500);
                    assert(await block.getByText('Block preview', { exact: true }).isVisible(), 'A link in the preview replaced the editor.');
                    assert.equal(await page.evaluate(() => wp.data.select('core/block-editor').getSelectedBlockClientId()), id, 'Clicking the preview did not select the block.');

                    await page.evaluate(() => wp.data.dispatch('core/edit-post').openGeneralSidebar('edit-post/block'));
                    const refreshBox = await page.getByRole('button', { name: 'Refresh preview', exact: true }).boundingBox();
                    const toolsBox = await page.getByRole('link', { name: /Test sources in Tools/ }).boundingBox();
                    assert(toolsBox && refreshBox && toolsBox.y - (refreshBox.y + refreshBox.height) >= 8, 'Tools link crowds Refresh preview in the block sidebar.');
                    const loaded = previews.length;
                    const panel = page.getByRole('button', { name: 'Caching & request', exact: true });
                    await panel.click();
                    await field('Cache lifetime (seconds)').fill('300');
                    assert.equal((await attributes()).cacheTtl, 300, 'A number is lost when the post is saved from its field.');
                    await page.evaluate(id => wp.data.dispatch('core/block-editor').updateBlockAttributes(id, { className: 'news', metadata: { name: 'News' } }), id);
                    await page.waitForTimeout(1000);
                    assert.equal(previews.length, loaded, 'A setting that cannot change the import fetched it again.');

                    reply = { rendered: '', rcs_code: 'selector_no_matches', rcs_message: 'No matching content.' };
                    await field('CSS selector').fill('.missing');
                    await block.getByText('No matching content.', { exact: true }).waitFor();
                    assert(await block.getByText('No matching content.', { exact: true }).evaluate(el => !el.closest('[inert]') && !!el.closest('[role="status"]')), 'Error message is inert or missing role=status.');
                    assert.equal(previews.length, loaded + 1);
                    assert(!('className' in previews[loaded]) && !('metadata' in previews[loaded]), 'The preview repeats the class that the editor already adds.');
                    await page.evaluate(id => wp.data.dispatch('core/block-editor').updateBlockAttributes(id, { url: '', selector: '' }), id);
                    await source.fill('https://example.com/news');
                    await source.press('Enter');
                    await block.getByText('No matching content.', { exact: true }).waitFor();
                    // Verify initial loading status is accessible (not inside inert).
                    let releaseSlow;
                    const slowWait = new Promise(resolve => { releaseSlow = resolve; });
                    await page.unroute(renderer);
                    await page.route(renderer, async route => {
                        await slowWait;
                        return route.fulfill({ contentType: 'application/json', body: JSON.stringify(reply) });
                    });
                    await page.evaluate(id => wp.data.dispatch('core/block-editor').updateBlockAttributes(id, { url: '', selector: '' }), id);
                    await source.fill('https://example.com/slow');
                    await source.press('Enter');
                    await block.getByText('Loading the preview…', { exact: true }).waitFor();
                    assert(await block.getByText('Loading the preview…', { exact: true }).evaluate(el => !el.closest('[inert]') && !!el.closest('[role="status"]')), 'Loading status is inert or missing role=status.');
                    releaseSlow();
                    await block.getByText('No matching content.', { exact: true }).waitFor();
                } finally {
                    await page.unroute(renderer);
                    page.once('dialog', dialog => dialog.accept());
                    await page.goto(base + '/wp-admin/');
                }
            });
            await check('all admin tabs fit desktop tablet and mobile widths', async () => {
                for (const width of [1440, 768, 390, 320]) {
                    await page.setViewportSize({ width, height: 900 });
                    for (const name of ['builder', 'connections', 'cache', 'usage', 'help']) {
                        await tab(name);
                        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), name + ' overflows at ' + width);
                        if (name === 'builder') {
                            assert.equal(await page.locator('.rcs-tabs').isVisible(), width > 1100);
                            assert.equal(await page.locator('.rcs-section-switcher').isVisible(), width <= 1100);
                        }
                    }
                }
                await page.screenshot({ path: path.join(output, engine + '-320-help.png'), fullPage: true });
            });
            if (errors.length) ++failures;
            fs.writeFileSync(path.join(output, engine + '-regressions.json'), JSON.stringify({ engine, version: browser.version(), results, errors }, null, 2));
        } finally {
            await browser.close();
        }
    }
    process.exitCode = failures ? 1 : 0;
})().catch(error => { console.error(error); process.exitCode = 1; });
