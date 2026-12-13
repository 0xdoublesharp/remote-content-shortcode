/* Administrator helpers for Remote Content Shortcode. */
(function () {
    'use strict';

    // WordPress turns plain text with an address into a link, which breaks a shortcode pasted straight into a post.
    // The HTML copy holds a Shortcode block, the same as copying one in the editor.
    function copyShortcode(text) {
        var copied = false;
        function write(event) {
            event.clipboardData.setData('text/plain', text);
            event.clipboardData.setData('text/html', '<!-- wp:shortcode -->\n' + text + '\n<!-- /wp:shortcode -->');
            event.preventDefault();
            copied = true;
        }
        document.addEventListener('copy', write, true);
        try { return document.execCommand('copy') && copied; }
        catch (error) { return false; }
        finally { document.removeEventListener('copy', write, true); }
    }

    function setupCopy() {
        document.querySelectorAll('[data-rcs-copy]').forEach(function (button) {
            if (button.getAttribute('data-rcs-ready')) { return; }
            var field = document.getElementById(button.getAttribute('aria-controls'));
            var status = document.getElementById(button.getAttribute('data-status'));
            var actions = button.closest('.rcs-copy-actions');
            if (!field || !status || !actions) { return; }
            button.setAttribute('data-rcs-ready', 'true');
            var busy = false;

            button.addEventListener('click', async function () {
                if (busy) { return; }
                busy = true;
                button.setAttribute('aria-busy', 'true');
                status.textContent = '';
                try {
                    if (!button.hasAttribute('data-rcs-shortcode') || field.value.indexOf('<!--') !== -1 || !copyShortcode(field.value)) {
                        if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
                            throw new Error('Clipboard unavailable');
                        }
                        await navigator.clipboard.writeText(field.value);
                    }
                    status.textContent = button.getAttribute('data-success');
                } catch (error) {
                    var details = field.closest && field.closest('details');
                    if (details) { details.open = true; }
                    field.focus();
                    field.select();
                    status.textContent = button.getAttribute('data-fallback');
                } finally {
                    busy = false;
                    button.removeAttribute('aria-busy');
                }
            });
            actions.hidden = false;
        });
    }

    function setup() {
        setupCopy();
        document.querySelectorAll('[data-rcs-confirm]').forEach(function (button) {
            button.addEventListener('click', function (event) {
                if (!window.confirm(button.getAttribute('data-rcs-confirm'))) { event.preventDefault(); }
            });
        });
        document.querySelectorAll('select[name="auth"]').forEach(function (auth) {
            var header = auth.form && auth.form.querySelector('input[name="header"]');
            var row = header && header.closest('tr');
            if (!row) { return; }
            function updateHeader() {
                row.classList.toggle('rcs-field-inactive', auth.value !== 'api_key');
            }
            auth.addEventListener('change', updateHeader);
            updateHeader();
        });
    }

    document.addEventListener('rcs:output', setupCopy);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setup);
    } else {
        setup();
    }
}());
