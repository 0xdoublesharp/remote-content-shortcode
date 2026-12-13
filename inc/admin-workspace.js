/* Progressive enhancement: native POST remains available without this editor. */
(function () {
    'use strict';
    function setup() {
        var workspace = document.querySelector('.rcs-workspace');
        if (!workspace || !window.fetch || !window.FormData || !window.DOMParser || !window.AbortController) { return; }
        var form = workspace.querySelector('form.rcs-builder');
        var preview = document.getElementById('rcs-preview-panel');
        var output = document.getElementById('rcs-shortcode-panel');
        var feedback = document.getElementById('rcs-editor-feedback');
        var cleared = document.getElementById('rcs-clear-status');
        var revision = 0, requestId = 0;
        var messages = window.rcsEditorMessages;
        if (!form || !preview || !output || !feedback || !cleared || !messages) { return; }
        function fingerprints(data) {
            var settings = Object.fromEntries(data || new FormData(form));
            delete settings._wpnonce;
            delete settings._wp_http_referer;
            var code = JSON.stringify(settings);
            // Tests bypass the visitor cache. Cache settings only change the shortcode.
            delete settings.cache;
            delete settings.cache_ttl;
            delete settings.stale_ttl;
            return { code: code, preview: JSON.stringify(settings) };
        }
        function previewResult(panel, key) {
            return { key: key, state: panel.dataset.state, label: panel.querySelector('[role="status"]').textContent };
        }
        var initial = fingerprints();
        var tested = preview.dataset.state === 'empty' ? null : previewResult(preview, initial.preview);
        var codeKey = output.querySelector('textarea') ? initial.code : null;
        function status(panel, value, state) {
            if (panel.dataset.state === state && panel.querySelector('[role="status"]').textContent === value) { return; }
            panel.dataset.state = state;
            panel.querySelector('[role="status"]').textContent = value;
        }
        function syncResults(keys) {
            var matches = tested && tested.key === keys.preview;
            if (tested) {
                status(preview, matches ? tested.label : messages.stalePreview, matches ? tested.state : 'stale');
                var frame = preview.querySelector('iframe');
                if (frame && !matches) { frame.dataset.stalePreview = 'true'; }
                else if (frame) { delete frame.dataset.stalePreview; }
            }
            if (codeKey === keys.code) {
                var verified = matches && tested.state === 'ready';
                status(output, verified ? messages.ready : messages.unverified, verified ? 'ready' : 'unverified');
            } else if (codeKey !== null) {
                status(output, messages.staleCode, 'stale');
                var copied = output.querySelector('#rcs-copy-status');
                if (copied) { copied.textContent = ''; }
            }
            var copy = output.querySelector('[data-rcs-copy]');
            if (copy) { copy.disabled = codeKey !== keys.code; }
        }
        function changed(event) {
            revision++;
            cleared.replaceChildren();
            if (event.target.id === 'rcs-url' && event.target.hasAttribute('aria-invalid')) { clearUrlError(); }
            if (tested || codeKey !== null) { syncResults(fingerprints()); }
        }
        form.addEventListener('input', changed);
        form.addEventListener('change', changed);
        // A browser cannot show its message for a value inside a closed group, so the buttons seem dead.
        form.addEventListener('invalid', function (event) {
            var group = event.target.closest('details');
            if (group) { group.open = true; }
        }, true);
        function replaceContents(target, source) {
            target.replaceChildren.apply(target, Array.from(source.childNodes));
        }
        function fitCode() {
            var field = output.querySelector('textarea');
            if (!field || !field.getClientRects().length) { return; }
            field.style.height = 'auto';
            field.style.height = Math.min(400, Math.max(100, field.scrollHeight + 2)) + 'px';
        }
        window.addEventListener('resize', fitCode);
        output.addEventListener('toggle', fitCode, true);
        fitCode();
        function clearUrlError() {
            var field = form.querySelector('#rcs-url');
            field.removeAttribute('aria-invalid');
            field.setAttribute('aria-describedby', 'rcs-help-url');
            document.querySelectorAll('#rcs-error-url, .rcs-url-notice').forEach(function (element) { element.remove(); });
        }
        function fieldError(response) {
            var field = form.querySelector('#rcs-url');
            var incoming = response.querySelector('#rcs-url');
            clearUrlError();
            if (incoming.getAttribute('aria-invalid') === 'true') {
                field.setAttribute('aria-invalid', 'true');
                field.setAttribute('aria-describedby', incoming.getAttribute('aria-describedby'));
                var error = response.querySelector('#rcs-error-url');
                if (error) { field.insertAdjacentElement('afterend', error); }
            }
        }
        function showError(target, text) {
            var notice = document.createElement('div'), line = document.createElement('p');
            notice.className = 'notice notice-error';
            line.textContent = text;
            notice.append(line);
            target.replaceChildren(notice);
        }
        function focusResult(destination) {
            if (destination !== form.querySelector('#rcs-url')) { destination.setAttribute('tabindex', '-1'); }
            destination.focus({ preventScroll: true });
            destination.scrollIntoView({ block: 'start' });
        }
        workspace.addEventListener('click', function (event) {
            if (!event.target.closest('a[href="#rcs-url"]')) { return; }
            event.preventDefault();
            var field = form.querySelector('#rcs-url');
            field.focus(); field.select();
        });
        form.addEventListener('submit', async function (event) {
            var action = event.submitter && event.submitter.value;
            if (action !== 'test' && action !== 'generate' && action !== 'clear') { return; }
            event.preventDefault();
            if (workspace.getAttribute('aria-busy') === 'true') { return; }
            var clearing = action === 'clear', report = clearing ? cleared : feedback;
            var body = new FormData(form);
            var keys = fingerprints(body), version = revision, id = ++requestId;
            body.set('rcs_action', action);
            var controller = new AbortController();
            var deadline = window.setTimeout(function () { controller.abort(); }, 20000);
            workspace.setAttribute('aria-busy', 'true');
            var buttons = form.querySelectorAll('button[name="rcs_action"]');
            // Disabling the focused button would drop keyboard focus. The busy check blocks repeats.
            buttons.forEach(function (button) { button.setAttribute('aria-disabled', 'true'); });
            if (!clearing) { feedback.removeAttribute('data-quiet'); }
            report.textContent = clearing ? messages.clearing : (action === 'test' ? messages.testing : messages.generating);
            try {
                var response = await fetch(form.action || location.href, {
                    method: 'POST', body: body, credentials: 'same-origin', cache: 'no-store', signal: controller.signal
                });
                if (!response.ok) { throw new Error('Request failed'); }
                var page = new DOMParser().parseFromString(await response.text(), 'text/html');
                var next = page.querySelector('.rcs-workspace');
                if (!next || !next.querySelector('#rcs-preview-panel') || !next.querySelector('#rcs-shortcode-panel') || !next.querySelector('#rcs-url')) {
                    throw new Error('Editor response missing');
                }
                if (clearing) {
                    // Editing the form clears the old status. Its response belongs to the old URL too.
                    if (version !== revision) { return; }
                    fieldError(next);
                    replaceContents(cleared, next.querySelector('#rcs-editor-feedback'));
                    return;
                }
                var current = fingerprints();
                if (id !== requestId || version !== revision || keys.code !== current.code) {
                    feedback.textContent = messages.changedDuringRequest;
                    syncResults(current);
                    return;
                }
                fieldError(next);
                replaceContents(feedback, next.querySelector('#rcs-editor-feedback'));
                if (action === 'test') {
                    var incoming = next.querySelector('#rcs-preview-panel');
                    var content = preview.querySelector('#rcs-preview-content');
                    var incomingContent = incoming.querySelector('#rcs-preview-content');
                    var oldFrame = content.querySelector('iframe');
                    if (incoming.dataset.state === 'empty') {
                        // The settings were refused before a test, so the earlier result stays but is out of date.
                        if (tested) { tested.key = null; }
                    } else if (oldFrame && incoming.dataset.state !== 'ready' && !incomingContent.querySelector('iframe')) {
                        var caption = document.createElement('p');
                        caption.className = 'rcs-preview-note';
                        caption.textContent = messages.previousPreview;
                        oldFrame.remove();
                        replaceContents(content, incomingContent);
                        oldFrame.dataset.stalePreview = 'true';
                        content.prepend(caption, oldFrame);
                        status(preview, messages.stalePreview, 'stale');
                        tested = null;
                    } else {
                        replaceContents(content, incomingContent);
                        tested = previewResult(incoming, keys.preview);
                    }
                }
                var nextCode = next.querySelector('#rcs-shortcode-panel');
                var refused = !nextCode.querySelector('#rcs-generated-shortcode');
                if (!refused) {
                    replaceContents(output.querySelector('#rcs-shortcode-content'), nextCode.querySelector('#rcs-shortcode-content'));
                    codeKey = keys.code;
                    document.dispatchEvent(new Event('rcs:output'));
                    fitCode();
                } else {
                    var problem = nextCode.querySelector('.notice');
                    if (problem) { feedback.append(problem); }
                }
                syncResults(keys);
                if (refused && output.querySelector('textarea')) { status(output, messages.cannotGenerate, 'stale'); }
                if (!feedback.textContent.trim()) {
                    feedback.textContent = action === 'test' ? messages.testComplete
                        : (preview.querySelector('iframe') ? messages.generated : messages.generatedOnly);
                    feedback.setAttribute('data-quiet', 'true');
                }
                if (window.matchMedia('(max-width: 1100px)').matches) {
                    var invalid = form.querySelector('#rcs-url[aria-invalid="true"]');
                    var destination = action === 'test' ? preview : output;
                    focusResult(invalid || (feedback.querySelector('.notice-error') ? feedback : destination));
                }
            } catch (error) {
                if (clearing && version !== revision) { return; }
                showError(report, messages.networkError);
                if (clearing) { return; }
                if (action === 'test' && tested) {
                    tested.key = null;
                    syncResults(fingerprints());
                }
                if (window.matchMedia('(max-width: 1100px)').matches) { focusResult(feedback); }
            } finally {
                window.clearTimeout(deadline);
                workspace.setAttribute('aria-busy', 'false');
                buttons.forEach(function (button) { button.removeAttribute('aria-disabled'); });
            }
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', setup); }
    else { setup(); }
}());
