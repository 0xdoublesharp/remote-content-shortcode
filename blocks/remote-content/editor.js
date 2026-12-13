(function (wp, metadata) {
    'use strict';
    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var useLayoutEffect = wp.element.useLayoutEffect;
    var useContext = wp.element.useContext;
    var useRef = wp.element.useRef;
    var __ = wp.i18n.__;
    var c = wp.components;
    var ServerSideRender = wp.serverSideRender.ServerSideRender || wp.serverSideRender.default || wp.serverSideRender;
    var PreviewNoticeContext = wp.element.createContext ? wp.element.createContext(null) : null;
    var name = 'remote-content-shortcode/remote-content';
    // These settings never change what an import contains, so they need no new preview.
    var unrelated = ['cache', 'cacheTtl', 'staleTtl', 'className', 'style', 'metadata', 'lock'];
    var aliases = Array.isArray(metadata.aliases) ? metadata.aliases : [];

    // WordPress mounts all previews together. The server only admits one fetch
    // per source and four per site. Leave a slot available for other requests.
    var active = new Set();
    var pending = [];
    function runPreviews() {
        while (active.size < 3) {
            var index = pending.findIndex(function (job) { return !active.has(job.source); });
            if (index === -1) { return; }
            var job = pending.splice(index, 1)[0];
            active.add(job.source);
            job.run();
        }
    }

    wp.apiFetch.use(function (options, next) {
        if (options.method !== 'POST' || (options.path || '').split('?')[0] !== '/wp/v2/block-renderer/' + name) {
            return next(options);
        }
        var source;
        try {
            var data = options.data || JSON.parse(options.body);
            source = new URL(data.attributes.url).href;
        } catch (error) {
            return next(options);
        }
        var signal = options.signal;
        if (signal && signal.aborted) {
            return Promise.reject(new DOMException('Aborted', 'AbortError'));
        }
        // PHP keeps fetching after the browser gives up and still holds the source, so a running request must finish.
        var request = Object.assign({}, options, { signal: undefined });
        return new Promise(function (resolve, reject) {
            function abort() { reject(new DOMException('Aborted', 'AbortError')); }
            if (signal) { signal.addEventListener('abort', abort, { once: true }); }
            var job = {
                source: source,
                run: async function () {
                    try {
                        if (signal && signal.aborted) { return; }
                        var response = await next(request);
                        // Saving a post fetches the same source. Wait for that instead of showing an empty preview.
                        for (var tries = 0; tries < 8 && response && response.rcs_code === 'request_busy' && !(signal && signal.aborted); tries++) {
                            await new Promise(function (wait) { setTimeout(wait, 1000); });
                            if (signal && signal.aborted) { return; }
                            response = await next(request);
                        }
                        // The underlying request may finish after its preview has been replaced.
                        if (signal && signal.aborted) { return; }
                        if (response && response.rcs_message && !response.rendered) { throw new Error(response.rcs_message); }
                        if (response && response.rcs_message && response.rendered && wp.a11y && wp.a11y.speak) {
                            wp.a11y.speak(__('This is your fallback content.', 'remote-content-shortcode') + ' ' + response.rcs_message, 'polite');
                        }
                        resolve(response);
                    } catch (error) {
                        // WordPress 7 prints a plain object as "[object Object]".
                        reject(error instanceof Error ? error : Object.assign(new Error(error && error.message || ''), error));
                    } finally {
                        if (signal) { signal.removeEventListener('abort', abort); }
                        active.delete(source);
                        runPreviews();
                    }
                }
            };
            pending.push(job);
            runPreviews();
        });
    });

    function isPreviewUrl(value) {
        var url = typeof value === 'string' ? value.trim() : '';
        if (!/^https?:\/\/[^/\s]+/i.test(url)) {
            return false;
        }
        try {
            var parsed = new URL(url);
            // A public source needs a complete hostname, including when the author is still typing it.
            return !parsed.username && !parsed.password && /^[^.]+(?:\.[^.]+)+\.?$/.test(parsed.hostname);
        } catch (error) {
            return false;
        }
    }

    var help = {
        url: __('Public page or API endpoint that starts with https:// or http://.', 'remote-content-shortcode'),
        selector: __('Content to keep, such as main, .news or #summary. Leave blank for the whole page.', 'remote-content-shortcode'),
        remove: __('Elements to leave out, such as aside or .advertisement.', 'remote-content-shortcode'),
        userpwd: __('Enter the alias of a saved connection if the source needs credentials. Never enter a password here.', 'remote-content-shortcode'),
        params: __('Visitor query parameters to pass on, separated by commas. Use language=en to set a default.', 'remote-content-shortcode'),
        find: __('Optional regular expression with delimiters, such as /old text/i.', 'remote-content-shortcode'),
        replace: __('Leave blank to remove the matches.', 'remote-content-shortcode'),
        fallback: __('Shown when the import fails and no saved response can be used.', 'remote-content-shortcode'),
        rewriteUrls: __('Point relative links and images to the original website.', 'remote-content-shortcode'),
        stripTags: __('Show plain text only.', 'remote-content-shortcode'),
        htmlentities: __('Display the tags instead of rendering them.', 'remote-content-shortcode'),
        cache: __('Save the response and show the saved copy to everyone who views the page.', 'remote-content-shortcode'),
        cacheTtl: __('How long a saved response stays fresh. 3600 is one hour. The maximum is 86400, one day.', 'remote-content-shortcode'),
        staleTtl: __('0 turns this off. The maximum is 86400, one day.', 'remote-content-shortcode'),
        timeout: __('Longest wait for the source, from 1 to 30.', 'remote-content-shortcode')
    };

    function previewAttributes(attributes) {
        var needed = {};
        Object.keys(attributes).sort().forEach(function (key) {
            if (unrelated.indexOf(key) === -1) { needed[key] = attributes[key]; }
        });
        return needed;
    }

    function previewSignature(attributes) {
        return JSON.stringify(previewAttributes(attributes));
    }

    function DraftNumberControl(props) {
        var value = props.value == null ? '' : String(props.value);
        var draftState = useState(value);
        var draft = draftState[0];
        var setDraft = draftState[1];

        useEffect(function () {
            setDraft(value);
        }, [value]);

        // Saving with the keyboard does not leave the field, so a valid number is stored while typing.
        function change(next) {
            var number = Number(next);
            setDraft(next);
            if (/^-?\d+$/.test(next) && number >= props.min && number <= props.max && number !== props.value) {
                props.onCommit(number);
            }
        }

        function commit() {
            if (!/^-?\d+$/.test(draft)) {
                setDraft(value);
                return;
            }
            var number = Math.max(props.min, Math.min(props.max, Number(draft)));
            setDraft(String(number));
            if (number !== props.value) {
                props.onCommit(number);
            }
        }

        return el(c.TextControl, {
            label: props.label,
            help: props.help,
            type: 'number',
            min: props.min,
            max: props.max,
            step: 1,
            value: draft,
            onChange: change,
            onBlur: commit
        });
    }

    // Nothing is saved or fetched until the form is submitted, so a half-typed address never starts an import.
    function SourceSetup(props) {
        var urlState = useState(props.url);
        var url = urlState[0];
        var setUrl = urlState[1];
        var selectorState = useState(props.selector);
        var selector = selectorState[0];
        var setSelector = selectorState[1];
        var invalidState = useState(false);
        var invalid = invalidState[0];
        var setInvalid = invalidState[1];

        // The block settings show the same two values. Follow changes made there.
        useEffect(function () { setUrl(props.url); }, [props.url]);
        useEffect(function () { setSelector(props.selector); }, [props.selector]);

        function submit(event) {
            var form = event.currentTarget;
            event.preventDefault();
            if (!isPreviewUrl(url)) {
                setInvalid(true);
                form.querySelector('input').focus();
                return;
            }
            // The preview replaces this form, so keep keyboard focus on the block.
            var block = form.closest('[data-block]');
            if (block) { block.focus(); }
            props.onSubmit({ url: url.trim(), selector: selector.trim() });
        }

        return el(c.Placeholder, {
            icon: 'download',
            label: __('Remote content', 'remote-content-shortcode'),
            instructions: __('Show part of a public web page. More options are in the block settings.', 'remote-content-shortcode'),
            isColumnLayout: true
        }, el('form', { onSubmit: submit, noValidate: true },
            el(c.TextControl, {
                label: __('Source URL', 'remote-content-shortcode'),
                type: 'url',
                value: url,
                placeholder: 'https://example.com/news',
                'aria-invalid': invalid,
                help: invalid ? el('strong', { role: 'alert', style: { color: '#cc1818' } },
                    __('Enter a complete public address that starts with https:// or http://. Leave out any username and password.', 'remote-content-shortcode')) : undefined,
                onChange: function (value) {
                    setUrl(value);
                    setInvalid(false);
                }
            }),
            el(c.TextControl, {
                label: __('CSS selector (optional)', 'remote-content-shortcode'),
                value: selector,
                help: help.selector,
                onChange: setSelector
            }),
            el('div', null, el(c.Button, { variant: 'primary', type: 'submit' }, __('Show content', 'remote-content-shortcode')))));
    }

    function usePreviewNotice() {
        var setNoticeCount = PreviewNoticeContext ? useContext(PreviewNoticeContext) : null;
        useLayoutEffect(function () {
            if (!setNoticeCount) { return; }
            setNoticeCount(function (count) { return count + 1; });
            return function () {
                setNoticeCount(function (count) { return Math.max(0, count - 1); });
            };
        }, [setNoticeCount]);
    }

    function PreviewMessage(props) {
        usePreviewNotice();
        // WordPress 7 passes the message itself, earlier versions pass the failed response.
        var message = props.message || (props.response && props.response.errorMsg) ||
            __('No content was returned for this preview. Check the source URL and CSS selector.', 'remote-content-shortcode');
        return el(c.Placeholder, { icon: 'download', label: __('Remote content', 'remote-content-shortcode') }, el('div', { role: 'status' }, message));
    }

    function LoadingPreview(props) {
        usePreviewNotice();
        // Keep the previous preview inert while refreshing, but keep the loading status outside Disabled so screen readers announce it.
        return props.children
            ? el('div', null,
                el('span', { className: 'screen-reader-text', role: 'status' }, __('Loading the preview…', 'remote-content-shortcode')),
                el(c.Disabled, null, el('div', { 'aria-busy': true, style: { opacity: 0.5 } }, props.children)))
            : el(c.Placeholder, { icon: 'download', label: __('Remote content', 'remote-content-shortcode') },
                el('div', { role: 'status' }, el(c.Spinner), __('Loading the preview…', 'remote-content-shortcode')));
    }

    wp.blocks.registerBlockType(name, {
        edit: function (props) {
            var a = props.attributes;
            var canPreview = isPreviewUrl(a.url);
            var aliasList = 'rcs-aliases-' + props.clientId;
            var signature = canPreview ? previewSignature(a) : null;
            var latestAttributes = useRef(a);
            var previewState = useState(function () {
                return { attributes: previewAttributes(a), signature: signature, revision: 0 };
            });
            var preview = previewState[0];
            var setPreview = previewState[1];
            var noticeState = useState(0);
            var noticeCount = noticeState[0];
            var setNoticeCount = noticeState[1];

            useEffect(function () {
                latestAttributes.current = a;
            }, [a]);

            useEffect(function () {
                if (signature === preview.signature) {
                    return;
                }
                if (signature === null) {
                    setPreview(function (previous) {
                        return { attributes: null, signature: null, revision: previous.revision };
                    });
                    return;
                }
                var timer = setTimeout(function () {
                    setPreview(function (previous) {
                        return { attributes: previewAttributes(latestAttributes.current), signature: signature, revision: previous.revision };
                    });
                }, 800);
                return function () { clearTimeout(timer); };
            }, [signature, preview.signature]);

            function showPreview(attributes) {
                setPreview(function (previous) {
                    return { attributes: previewAttributes(attributes), signature: previewSignature(attributes), revision: previous.revision + 1 };
                });
            }

            function setUp(source) {
                props.setAttributes(source);
                showPreview(Object.assign({}, a, source));
            }

            function setAttribute(key) {
                return function (value) {
                    var next = {};
                    next[key] = value;
                    props.setAttributes(next);
                };
            }

            function text(key, label, extra) {
                return el(c.TextControl, Object.assign({ label: label, help: help[key], value: a[key], onChange: setAttribute(key) }, extra));
            }

            function number(key, label, min, max) {
                return el(DraftNumberControl, { key: key, label: label, help: help[key], value: a[key], min: min, max: max, onCommit: setAttribute(key) });
            }

            function toggle(key, label) {
                return el(c.ToggleControl, { label: label, help: help[key], checked: a[key], onChange: setAttribute(key) });
            }

            function setAlias(value) {
                if (/^[A-Za-z0-9_.-]{0,64}$/.test(value)) {
                    setAttribute('userpwd')(value);
                }
            }

            return el('div', wp.blockEditor.useBlockProps(),
                el(wp.blockEditor.InspectorControls, null,
                    el(c.PanelBody, { title: __('Source & selection', 'remote-content-shortcode'), initialOpen: true },
                        text('url', __('Source URL', 'remote-content-shortcode'), { type: 'url' }),
                        text('selector', __('CSS selector', 'remote-content-shortcode')),
                        text('remove', __('Remove selector', 'remote-content-shortcode')),
                        text('userpwd', __('Connection', 'remote-content-shortcode'), {
                            list: aliasList,
                            maxLength: 64,
                            onChange: setAlias
                        }),
                        el('datalist', { id: aliasList }, aliases.map(function (alias) {
                            return el('option', { key: alias, value: alias });
                        })),
                        el(c.Button, { variant: 'secondary', disabled: !canPreview, onClick: function () { showPreview(a); } },
                            __('Refresh preview', 'remote-content-shortcode')),
                        metadata.toolsUrl ? el('p', { style: { margin: '12px 0 0' } }, el(c.ExternalLink, { href: metadata.toolsUrl },
                            __('Test sources in Tools → Remote content', 'remote-content-shortcode'))) : null),
                    el(c.PanelBody, { title: __('Content & transforms', 'remote-content-shortcode'), initialOpen: false },
                        text('params', __('Forward query parameters', 'remote-content-shortcode')),
                        text('find', __('Find pattern', 'remote-content-shortcode')),
                        text('replace', __('Replacement', 'remote-content-shortcode')),
                        el(c.TextareaControl, { label: __('Fallback HTML', 'remote-content-shortcode'), help: help.fallback, value: a.fallback, onChange: setAttribute('fallback') }),
                        toggle('rewriteUrls', __('Rewrite relative URLs', 'remote-content-shortcode')),
                        toggle('stripTags', __('Strip HTML tags', 'remote-content-shortcode')),
                        toggle('htmlentities', __('Show HTML source as text', 'remote-content-shortcode'))),
                    el(c.PanelBody, { title: __('Caching & request', 'remote-content-shortcode'), initialOpen: false },
                        toggle('cache', __('Cache for visitors', 'remote-content-shortcode')),
                        number('cacheTtl', __('Cache lifetime (seconds)', 'remote-content-shortcode'), 1, 86400),
                        number('staleTtl', __('Keep old content if a refresh fails (seconds)', 'remote-content-shortcode'), 0, 86400),
                        number('timeout', __('Timeout (seconds)', 'remote-content-shortcode'), 1, 30)),
                    metadata.showProHint && metadata.proUrl ? el(c.PanelBody, null,
                        el('p', { className: 'components-base-control__help' },
                            __('Need reusable saved sources, JSON templates, or scheduled refreshes?', 'remote-content-shortcode'), ' ',
                            el(c.ExternalLink, { href: metadata.proUrl }, __('Learn about Pro', 'remote-content-shortcode')))) : null),
                // Disable only the rendered HTML so clicking a link cannot navigate the editor, while loading and error messages stay accessible.
                canPreview && preview.signature !== null
                    ? el(PreviewNoticeContext.Provider, { value: setNoticeCount },
                        el(c.Disabled, { isDisabled: noticeCount === 0 }, el(ServerSideRender, {
                            key: preview.revision,
                            block: name,
                            attributes: preview.attributes,
                            httpMethod: 'POST',
                            EmptyResponsePlaceholder: PreviewMessage,
                            ErrorResponsePlaceholder: PreviewMessage,
                            LoadingResponsePlaceholder: LoadingPreview
                        })))
                    : el(SourceSetup, { url: a.url, selector: a.selector, onSubmit: setUp }));
        },
        save: function () { return null; }
    });
}(window.wp, window.rcsBlockEditor || {}));
