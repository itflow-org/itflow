/**
 * Delegated listener that binds exactly once.
 *
 * modal_footer.php re-loads this file every time an ajax modal opens, which is
 * why the jQuery originals used a namespaced .off().on() - without it the
 * handlers stacked up and fired once per modal ever opened. The named flag on
 * window is the vanilla equivalent. `this` is the matched element, matching
 * jQuery's delegation contract so the handler bodies are unchanged.
 */
/**
 * Run one initialiser in isolation.
 *
 * itflowInit() sets up eight independent libraries in sequence. Without this,
 * a throw in any one of them aborts the whole function and every initialiser
 * after it silently never runs - which is exactly the kind of failure that
 * looks like "everything is broken" while the console shows one error from a
 * library you were not looking at.
 */
function itflowStep(name, fn) {
    try {
        fn();
    } catch (e) {
        console.error('itflow init [' + name + '] failed:', e);
    }
}

/* A reply box's list - canned responses, the Knowledge Base - kept clear of the screen's edges, as on a phone it is as wide as the screen */
function itflowKeepOnScreen(config) {
    (config.modifiers || []).forEach(function (modifier) {
        if (modifier.name === 'preventOverflow') {
            modifier.options = Object.assign({}, modifier.options, { padding: 8 });
        }
    });
    return config;
}

/**
 * The ticket's reply box has its tools on the editor's toolbar (agent/ticket.php marks its textarea data-reply-tools):
 * Attach Files opens the file field, Canned Response and Knowledge Base open their lists - which stay in the reply box,
 * their own buttons hidden - under the toolbar button. Knowledge Base has how many articles might help beside it. Other
 * editors with this toolbar don't have these, and the toolbar leaves out what isn't added.
 */
function itflowReplyTools(editor) {
    var element = editor.getElement ? editor.getElement() : null;
    var form = element ? element.closest('form') : null;
    if (!form || !element.hasAttribute('data-reply-tools')) {
        return;
    }
    var files = form.querySelector('[data-reply-attach]');
    var canned = form.querySelector('[data-canned-picker] [data-canned-toggle]');
    var kb = form.querySelector('[data-kb-picker] [data-kb-pick-toggle]');
    var toolbarButton = function (name) {
        var container = editor.getContainer();
        return container ? container.querySelector('[data-mce-name="' + name + '"]') : null;
    };
    // Under the toolbar button as it is now - the toolbar is drawn again as the reply box opens and resizes
    var open = function (toggle, name) {
        var current = bootstrap.Dropdown.getInstance(toggle);
        if (current && toggle.getAttribute('aria-expanded') === 'true') {
            current.hide();
            return;
        }
        if (current) {
            current.dispose();
        }
        new bootstrap.Dropdown(toggle, { reference: toolbarButton(name) || 'toggle', popperConfig: itflowKeepOnScreen }).show();
    };
    // Escape gives the focus to the list's own button, which is hidden here - back to the reply instead
    [canned, kb].forEach(function (toggle) {
        if (toggle) {
            toggle.addEventListener('hidden.bs.dropdown', function () {
                setTimeout(function () {
                    if (document.activeElement === toggle) {
                        editor.focus();
                    }
                });
            });
        }
    });
    if (files) {
        editor.ui.registry.addButton('replyattach', {
            icon: 'attachment',
            tooltip: 'Attach Files - or drop them on the reply',
            onAction: function () {
                files.click();
            }
        });
    }
    if (canned) {
        editor.ui.registry.addButton('replycanned', {
            icon: 'comment',
            tooltip: 'Canned Response - or type / in the reply',
            onAction: function () {
                open(canned, 'replycanned');
            }
        });
    }
    if (kb) {
        editor.ui.registry.addIcon('itflow-book', '<svg width="24" height="24" viewBox="0 0 24 24"><path d="M7 3h11a1 1 0 0 1 1 1v15a1 1 0 0 1-1 1H7a3 3 0 0 1-3-3V6a3 3 0 0 1 3-3zm0 2a1 1 0 0 0-1 1v9.17A3 3 0 0 1 7 15h10V5H7zm0 12a1 1 0 0 0 0 2h10v-2H7zm2-9h6v2H9V8z" fill-rule="nonzero"/></svg>');
        // How many articles might help, beside the book
        var count = kb.querySelector('.badge');
        editor.ui.registry.addButton('replykb', {
            icon: 'itflow-book',
            text: count ? count.textContent.trim() : '',
            tooltip: 'Knowledge Base - ' + (kb.getAttribute('title') || 'articles to link or put in the reply'),
            onAction: function () {
                open(kb, 'replykb');
            }
        });
    }
}

/**
 * Typing / in a reply box opens the canned response list of the picker above it
 * (agent/includes/inc_canned_response_picker.php) - the list Canned Response
 * opens, at the cursor, ready to search. Its textarea names the picker in
 * data-canned-picker. Only a / that starts a word - not the one in and/or or
 * 1/2. agent/js/canned_response_picker.js puts the response in place of the /,
 * or, closed without one, leaves the / and what was searched for in the reply.
 * Called from the reply editors' setup.
 */
function itflowCannedSlash(editor) {
    var element = editor.getElement ? editor.getElement() : null;
    var pickerId = element && element.dataset ? element.dataset.cannedPicker : '';
    if (!pickerId) {
        return;
    }
    editor.on('input', function (e) {
        if (e.data !== '/' || !window.bootstrap) {
            return;
        }
        var picker = document.getElementById(pickerId);
        var toggle = picker ? picker.querySelector('[data-canned-toggle]') : null;
        var rng = editor.selection.getRng();
        var node = rng.startContainer;
        var offset = rng.startOffset;
        if (!toggle || !rng.collapsed || node.nodeType !== 3 || node.nodeValue.charAt(offset - 1) !== '/'
            || (offset > 1 && !/\s/.test(node.nodeValue.charAt(offset - 2)))) {
            return;
        }
        var slash = editor.dom.createRng();
        slash.setStart(node, offset - 1);
        slash.setEnd(node, offset);
        picker.itflowSlash = { editor: editor, range: slash };
        // Under the / - the editor's text is in an iframe, so its place on the page is the iframe's plus its own
        var frame = editor.iframeElement;
        var at = {
            getBoundingClientRect: function () {
                var r = slash.getBoundingClientRect();
                var f = frame ? frame.getBoundingClientRect() : { left: 0, top: 0 };
                return new DOMRect(f.left + r.left, f.top + r.top, r.width, r.height);
            }
        };
        var current = bootstrap.Dropdown.getInstance(toggle);
        if (current) {
            current.dispose();
        }
        new bootstrap.Dropdown(toggle, { reference: at, popperConfig: itflowKeepOnScreen }).show();
    });
}

/**
 * @ in an internal note offers the agents who can open the ticket - its
 * textarea carries them in data-mention-agents (ticketMentionAgentsAttr(),
 * functions/ticket_mention.php). The list narrows as you type a name or role
 * after the @; picking one puts in a mention the editor treats as one piece,
 * and saving the note tells them. Only while the note is internal - the form's
 * reply type says which - and a public reply holding mentions says they are
 * plain text there. Called from the reply editors' setup.
 */
function itflowMentionAutocompleter(editor) {
    var element = editor.getElement ? editor.getElement() : null;
    var raw = element && element.dataset ? element.dataset.mentionAgents : '';
    if (!raw) {
        return;
    }
    var agents = [];
    try {
        agents = JSON.parse(raw) || [];
    } catch (e) {
        return;
    }
    var form = element.form || element.closest('form');

    // Internal: the composer's Internal note, or the edit window's Internal - or no choice on the form at all
    function internal() {
        var picked = form ? form.querySelector('input[name="public_reply_type"]:checked, input[name="ticket_reply_type"]:checked') : null;
        return !picked || picked.value === '0' || picked.value === 'Internal';
    }

    // The hint while it is internal; the warning when a public one holds mentions
    function showState() {
        if (!form) {
            return;
        }
        var body = editor.getBody ? editor.getBody() : null;
        var has = !!(body && body.querySelector('.itflow-mention'));
        var hint = form.querySelector('[data-mention-hint]');
        var warn = form.querySelector('[data-mention-public]');
        if (hint) {
            hint.hidden = !internal();
        }
        if (warn) {
            warn.hidden = internal() || !has;
        }
    }

    editor.ui.registry.addAutocompleter('itflowMention', {
        trigger: '@',
        minChars: 0,
        columns: 1,
        highlightOn: ['mention_name'],
        fetch: function (pattern) {
            if (!internal()) {
                return Promise.resolve([]);
            }
            var words = String(pattern || '').toLowerCase().split(/\s+/).filter(Boolean);
            return Promise.resolve(agents.filter(function (agent) {
                var text = (agent.name + ' ' + (agent.role || '')).toLowerCase();
                return words.every(function (word) {
                    return text.indexOf(word) !== -1;
                });
            }).slice(0, 8).map(function (agent) {
                return {
                    type: 'cardmenuitem',
                    value: String(agent.id),
                    label: agent.name,
                    items: [{
                        type: 'cardcontainer',
                        direction: 'horizontal',
                        align: 'left',
                        valign: 'middle',
                        items: [
                            agent.avatar
                                ? { type: 'cardimage', src: agent.avatar, alt: '', classes: ['itflow-mention-ac-avatar'] }
                                : { type: 'cardtext', text: agent.initials || '?', classes: ['itflow-mention-ac-initials'] },
                            {
                                type: 'cardcontainer',
                                direction: 'vertical',
                                items: [
                                    { type: 'cardtext', text: agent.name, name: 'mention_name', classes: ['itflow-mention-ac-name'] },
                                    { type: 'cardtext', text: agent.role || '', classes: ['itflow-mention-ac-role'] }
                                ]
                            }
                        ]
                    }]
                };
            }));
        },
        onAction: function (api, range, value) {
            api.hide();
            var agent = agents.filter(function (a) {
                return String(a.id) === String(value);
            })[0];
            if (!agent) {
                return;
            }
            editor.selection.setRng(range);
            editor.insertContent('<span class="itflow-mention itflow-mention-u' + parseInt(agent.id, 10) + '" data-mention="' + parseInt(agent.id, 10)
                + '" contenteditable="false">@' + editor.dom.encode(agent.name) + '</span>&nbsp;');
            showState();
        }
    });

    editor.on('init SetContent NodeChange input', showState);
    if (form && !form.dataset.mentionWatch) {
        form.dataset.mentionWatch = '1';
        form.addEventListener('change', function (e) {
            if (e.target && (e.target.name === 'public_reply_type' || e.target.name === 'ticket_reply_type')) {
                showState();
            }
        });
    }
}

/*
 * Reword with AI - on an editor only when AI is set up for it and the agent's
 * role may use it: window.itflowAi, printed by includes/footer.php from
 * aiClientConfig() (functions/ai.php). The ticket editor asks the Tickets
 * model. The button rewords; its menu has the other tones (shorter, more
 * formal, friendlier, plain English, organized, just spelling and grammar)
 * and Translate, which asks which language - the last one picked comes first
 * next time. The answer replaces the text in one step, so Undo puts it back.
 * A textarea's data-ai-client-id says the client it is for, for AI Usage.
 */
function itflowAiOn(ticket) {
    var ai = window.itflowAi || null;
    return !!(ai && (ticket ? ai.rewordTicket : ai.reword));
}

function itflowAiReword(editor, ticket) {
    if (!itflowAiOn(ticket)) {
        return;
    }
    var ai = window.itflowAi;
    var buttonApi = null;
    var say = function (text, type) {
        editor.notificationManager.open({ text: text, type: type, timeout: type === 'success' ? 4000 : 8000 });
    };
    var done = {
        reword: 'Reworded', shorter: 'Shortened', formal: 'Made more formal', friendly: 'Made friendlier', plain: 'Put in plain English',
        structure: 'Organized', proofread: 'Spelling and grammar fixed', translate: 'Translated'
    };

    function run(tone, language) {
        if (editor.getContent({ format: 'text' }).trim() === '') {
            say('Write something first - Reword works on what is there', 'info');
            return;
        }
        var element = editor.getElement();
        var clientId = element ? parseInt(element.getAttribute('data-ai-client-id') || '0', 10) : 0;
        buttonApi.setEnabled(false);
        editor.setProgressState(true);
        fetch(ai.endpoint + '?ai_reword' + (ticket ? '&use_case=Tickets' : ''), itflowJsonPost({ text: editor.getContent(), client_id: clientId || 0, tone: tone, language: language || '' }))
            .then(function (response) {
                return response.json().catch(function () {
                    throw new Error('HTTP ' + response.status);
                });
            })
            .then(function (data) {
                // Leave the user's text alone if it failed
                if (data.error || !data.rewordedText) {
                    say(data.error || 'Could not reword the text.', 'error');
                    return;
                }
                editor.undoManager.add();
                editor.undoManager.transact(function () {
                    editor.setContent(data.rewordedText);
                });
                say((done[tone] || 'Reworded') + (tone === 'translate' ? ' into ' + language : '') + ' - Undo puts your words back.', 'success');
            })
            .catch(function () {
                say('Could not reach ITFlow to reword it - try again', 'error');
            })
            .finally(function () {
                editor.setProgressState(false);
                buttonApi.setEnabled(true);
            });
    }

    function translate() {
        var languages = ai.languages || ['English'];
        var last = '';
        try {
            last = localStorage.getItem('itflowAiLanguage') || '';
        } catch (e) {
            last = '';
        }
        editor.windowManager.open({
            title: 'Translate with AI',
            body: {
                type: 'panel',
                items: [{ type: 'selectbox', name: 'language', label: 'Into', items: languages.map(function (language) { return { text: language, value: language }; }) }]
            },
            initialData: { language: languages.indexOf(last) >= 0 ? last : languages[0] },
            buttons: [{ type: 'cancel', text: 'Cancel' }, { type: 'submit', text: 'Translate', primary: true }],
            onSubmit: function (dialog) {
                var language = dialog.getData().language;
                dialog.close();
                try {
                    localStorage.setItem('itflowAiLanguage', language);
                } catch (e) {
                    // Remembering it is only a convenience
                }
                run('translate', language);
            }
        });
    }

    editor.ui.registry.addSplitButton('reword', {
        icon: 'ai',
        tooltip: 'Reword with AI',
        onAction: function () {
            run('reword');
        },
        onItemAction: function (api, value) {
            if (value === 'translate') {
                translate();
            } else {
                run(value);
            }
        },
        fetch: function (callback) {
            var tones = ai.tones || { reword: 'Reword' };
            callback(Object.keys(tones).map(function (tone) {
                return { type: 'choiceitem', text: tones[tone], value: tone };
            }));
        },
        onSetup: function (api) {
            buttonApi = api;
            return function () {};
        }
    });

    // Draft a reply - on the ticket reply editor, whose textarea says the ticket
    var element = editor.getElement();
    var ticketId = element ? parseInt(element.getAttribute('data-ai-ticket-id') || '0', 10) : 0;
    if (ticket && ticketId && ai.draft) {
        itflowAiDraft(editor, ticketId, say);
    }
}

/*
 * Draft with AI - the next reply on the ticket, from what the agent has typed
 * so far (notes, a line or nothing), for who will read it: the reply type
 * picked in its form - an internal note, a public note or an email. It
 * replaces the editor's text in one step, so Undo puts it back.
 */
function itflowAiDraft(editor, ticketId, say) {
    var buttonApi = null;
    var types = { '0': 'internal', '1': 'public', '2': 'email', '3': 'text' };
    editor.ui.registry.addButton('aidraft', {
        icon: 'ai-prompt',
        text: 'Draft',
        tooltip: 'Draft the reply with AI - from your notes, if you have typed some',
        onAction: function () {
            var form = editor.getElement().closest('form');
            var picked = form ? form.querySelector('input[name="public_reply_type"]:checked') : null;
            var notes = editor.getContent({ format: 'text' }).trim() === '' ? '' : editor.getContent();
            buttonApi.setEnabled(false);
            editor.setProgressState(true);
            fetch(window.itflowAi.endpoint + '?ai_ticket_draft', itflowJsonPost({ ticket_id: ticketId, notes: notes, type: types[picked ? picked.value : '2'] || 'email' }))
                .then(function (response) {
                    return response.json().catch(function () {
                        throw new Error('HTTP ' + response.status);
                    });
                })
                .then(function (data) {
                    if (data.error || !data.html) {
                        say(data.error || 'Could not draft it.', 'error');
                        return;
                    }
                    editor.undoManager.add();
                    editor.undoManager.transact(function () {
                        editor.setContent(data.html);
                    });
                    say('Drafted - read it through before it goes. Undo puts back what was there.', 'success');
                })
                .catch(function () {
                    say('Could not reach ITFlow to draft it - try again', 'error');
                })
                .finally(function () {
                    editor.setProgressState(false);
                    buttonApi.setEnabled(true);
                });
        },
        onSetup: function (api) {
            buttonApi = api;
            return function () {};
        }
    });
}

/**
 * TinyMCE skin options for the current colour mode.
 *
 * TinyMCE renders its chrome in its own DOM and its content inside an iframe,
 * so it inherits nothing from the page - a dark page still got a white editor.
 * Both the oxide-dark UI skin and the dark content stylesheet are already
 * vendored under libs/tinymce/skins, so this only has to point at them.
 */
function itflowTinyMceSkin() {
    var dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    var root = getComputedStyle(document.documentElement);
    var body = getComputedStyle(document.body);

    function v(name, fallback) {
        var value = root.getPropertyValue(name).trim();
        return value || fallback;
    }
    // The theme colour as links show it on the page - set on <body>, not the root, and
    // lighter in dark mode (--itflow-accent-fg, itflow_custom.css)
    var accent = body.getPropertyValue('--itflow-accent-fg').trim() || body.getPropertyValue('--itflow-accent').trim() || '#007bff';

    // The editing surface lives in an iframe, so no page CSS reaches it and
    // custom properties do not cross the boundary either - the values have to
    // be read here and passed through as literal text. Without this the editor
    // keeps TinyMCE's own blue-slate dark (#222f3e) next to the app's neutral
    // grey (#212529), which is close enough to look like a mistake.
    var contentStyle =
        'body{' +
            'background-color:' + v('--bs-body-bg', '#fff') + ';' +
            'color:' + v('--bs-body-color', '#212529') + ';' +
            'font-family:' + body.fontFamily + ';' +
            'font-size:' + body.fontSize + ';' +
        '}' +
        'a{color:' + accent + ';}' +
        // The empty editor's hint - the dark skin's own is as dark as its background
        '.mce-content-body[data-mce-placeholder]:not(.mce-visualblocks)::before{color:' + v('--bs-secondary-color', 'rgba(33,37,41,.75)') + ';}' +
        'table td,table th{border-color:' + v('--bs-border-color', '#dee2e6') + ';}' +
        // An @mention (functions/ticket_mention.php) - as it shows on the ticket
        '.itflow-mention{color:' + accent + ';background-color:color-mix(in srgb,' + accent + ' 12%,transparent);' +
            'border-radius:.25rem;padding:0 .25em;font-weight:500;white-space:nowrap;}';

    return {
        skin: dark ? 'oxide-dark' : 'oxide',
        content_css: dark ? 'dark' : 'default',
        content_style: contentStyle
    };
}

/**
 * Chart.js defaults for the current colour mode.
 *
 * Charts are drawn to a <canvas>, so no CSS reaches them - every colour has to
 * be handed to Chart.js as a literal. The pages used to hardcode
 * Chart.defaults.color = '#292b2c', which was fine while the cards were
 * effectively light but is invisible on a real dark background.
 *
 * Returns the axis/grid colour too, since the charts set that per-scale.
 */
function itflowChartDefaults() {
    var root = getComputedStyle(document.documentElement);
    var body = getComputedStyle(document.body);

    function v(name, fallback) {
        return (root.getPropertyValue(name) || '').trim() || fallback;
    }

    var text = v('--bs-body-color', '#292b2c');
    var grid = v('--bs-border-color', 'rgba(0, 0, 0, .125)');

    if (window.Chart) {
        Chart.defaults.font.family = body.fontFamily;
        Chart.defaults.color = text;
        Chart.defaults.borderColor = grid;
    }

    return { text: text, grid: grid };
}

/*
 * A chart drawn once the page has shown and its canvas is on screen - Chart.js comes then too
 * (window.itflowLibraries.chart, js/http.js), so neither holds up the page, and a chart further down
 * or on a tab not open yet waits until it is looked at. make() draws it; the promise has what it
 * returned - the chart - or null. Chart.js is fetched anyway once the page is idle, so printing and a
 * report's PDF can draw the ones still waiting there and then (itflowChartsDrawAll()).
 */
function itflowChartWhenShown(canvas, make) {
    return new Promise(function (resolve) {
        let observer = null;
        let drawn = false;
        const now = function () {
            if (drawn || !window.Chart) {
                return;
            }
            drawn = true;
            if (observer) {
                observer.disconnect();
            }
            itflowChartDefaults();
            resolve(make());
        };
        const soon = function () {
            itflowLibrary('chart').then(now, function () {
                resolve(null);
            });
        };
        window.itflowChartsWaiting = (window.itflowChartsWaiting || []).concat(now);
        if (window.IntersectionObserver) {
            observer = new IntersectionObserver(function (entries) {
                if (entries.some(function (entry) { return entry.isIntersecting; })) {
                    soon();
                }
            }, { rootMargin: '200px' });
            observer.observe(canvas);
        } else {
            soon();
        }
        (window.requestIdleCallback || setTimeout)(function () {
            itflowLibrary('chart').catch(function () {});
        });
        window.addEventListener('beforeprint', itflowChartsDrawAll);
    });
}

/* Every chart still waiting to be on screen, drawn now - for printing, and a report's PDF (js/reports.js) */
function itflowChartsDrawAll() {
    (window.itflowChartsWaiting || []).forEach(function (now) {
        now();
    });
}

function itflowBindOnce(name, type, selector, handler) {
    window.itflowBound = window.itflowBound || {};
    if (window.itflowBound[name]) {
        return;
    }
    window.itflowBound[name] = true;
    document.addEventListener(type, function (e) {
        const match = e.target.closest(selector);
        if (match) {
            handler.call(match, e);
        }
    });
}

/**
 * Run fn once the DOM is ready, the way jQuery's .ready() did.
 *
 * js/ajax_modal.js injects a modal payload's <script> tags long after
 * DOMContentLoaded has fired, so a bare
 * document.addEventListener('DOMContentLoaded', ...) inside one of them
 * registers for an event that will never come again and the body silently
 * never runs. jQuery's .ready() invoked the callback immediately when the
 * document was already parsed, which is why that pattern worked before the
 * vanilla conversion. Modal payload scripts must use this instead.
 */
function itflowReady(fn) {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', fn);
    } else {
        fn();
    }
}

function itflowInit() {
    // Prevents resubmit on forms
    if (window.history.replaceState) {
        window.history.replaceState(null, null, window.location.href);
    }

    // Fade the legacy #alert box out after 5s, then collapse it
    (function () {
        const alertEl = document.getElementById('alert');
        if (!alertEl) {
            return;
        }
        setTimeout(function () {
            alertEl.style.transition = 'opacity .5s linear';
            alertEl.style.opacity = '0';
            setTimeout(function () {
                alertEl.style.overflow = 'hidden';
                alertEl.style.transition = 'height .5s ease, margin .5s ease, padding .5s ease';
                alertEl.style.height = alertEl.offsetHeight + 'px';
                void alertEl.offsetHeight;
                alertEl.style.height = '0px';
                alertEl.style.marginTop = '0';
                alertEl.style.marginBottom = '0';
                alertEl.style.paddingTop = '0';
                alertEl.style.paddingBottom = '0';
                setTimeout(function () {
                    alertEl.style.display = 'none';
                }, 500);
            }, 500);
        }, 5000);
    })();

    // Any select2 field not picked up yet. js/itflow_select.js has normally
    // done them all already and enhances new ones as they arrive, so this is
    // a belt-and-braces pass that finds nothing to do.
    itflowStep('select', function () {
        itflowSelectAll(document);
    });

    /*
     * The way back to a list across every client (navFromCrumb(), functions/agent_nav.php). Such a list - a page
     * with no client_id - keeps where it is for the browser tab: its view, filters and page, less a window it
     * opened on arrival (open, new_from_template). A record's crumb back to it, and the client sidebar's arrow,
     * then go back there, not to the list's first view.
     */
    itflowStep('nav-back', function () {
        try {
            var here = new URLSearchParams(location.search);
            if (!here.has('client_id')) {
                here.delete('open');
                here.delete('new_from_template');
                sessionStorage.setItem('itflow-list:' + location.pathname, here.toString());
            }
            document.querySelectorAll('a[data-nav-back]').forEach(function (link) {
                var path = new URL(link.getAttribute('href'), location.href).pathname;
                var search = sessionStorage.getItem('itflow-list:' + path);
                if (search) {
                    link.setAttribute('href', path + '?' + search);
                }
            });
        } catch (e) {
            // No storage for the page (a private window, say) - the link goes to the list's first view
        }
    });

    // The editor isn't loaded everywhere this file is - setup/index.php has none -
    // and a bare tinymce there threw before the password eyes and copy buttons below
    // were wired up. Where it is absent the inits have nothing to do. The agent side
    // loads it the first time a page or a window has one (itflowLibrary(), js/http.js),
    // and this runs again once it is in.
    if (typeof tinymce === 'undefined' && window.itflowLibraries && typeof itflowLibrary === 'function'
        && document.querySelector('.tinymce-simple, .tinymce, .tinymce-document, .tinymce-page, .tinymceTicket, .tinymceRedact')) {
        itflowLibrary('editor').then(itflowInit);
    }
    const itflowTinyMce = typeof tinymce !== 'undefined' ? tinymce : { init: function () {} };

    // Initialize TinyMCE
    itflowTinyMce.init({
        ...itflowTinyMceSkin(),
        selector: '.tinymce-simple',
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 300,
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: [
            { name: 'styles', items: ['styles'] },
            { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
            { name: 'link', items: ['link'] },
            { name: 'lists', items: ['bullist', 'numlist'] },
            { name: 'alignment', items: ['alignleft', 'aligncenter', 'alignright', 'alignjustify'] },
            { name: 'indentation', items: ['outdent', 'indent'] },
            { name: 'table', items: ['table'] },
            { name: 'extra', items: ['code', 'fullscreen'] }
        ],
        mobile: {
            menubar: false,
            plugins: 'autosave lists autolink',
            toolbar: 'bold italic styles'
        },
        convert_urls: false,
        plugins: 'link image lists table code codesample fullscreen autoresize',
        setup: function (editor) {
            editor.on('init', function() {
                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }
            });
        },
        license_key: 'gpl'
    });

    // Initialize TinyMCE with AI
    // Documents, articles and the like - in a window, and on a page of their own below
    const itflowDocumentEditor = {
        ...itflowTinyMceSkin(),
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 300,
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        // Reword first, where it is there - in a narrow editor the end of the toolbar folds away
        toolbar: [
            ...(itflowAiOn(false) ? [{ name: 'ai', items: ['reword'] }] : []),
            { name: 'styles', items: ['styles'] },
            { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
            { name: 'link', items: ['link'] },
            { name: 'lists', items: ['bullist', 'numlist'] },
            { name: 'alignment', items: ['alignleft', 'aligncenter', 'alignright', 'alignjustify'] },
            { name: 'indentation', items: ['outdent', 'indent'] },
            { name: 'table', items: ['table'] },
            { name: 'extra', items: ['code', 'fullscreen'] },
            { name: 'history', items: ['undo', 'redo'] }
        ],
        mobile: {
            menubar: false,
            plugins: 'autosave lists autolink',
            toolbar: 'bold italic styles'
        },
        convert_urls: false,
        plugins: 'link image lists table code codesample fullscreen autoresize',
        license_key: 'gpl',
        setup: function(editor) {
            itflowCannedSlash(editor);
            itflowMentionAutocompleter(editor);
            editor.on('init', function() {
                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }
            });

            itflowAiReword(editor, false);
        }
    };
    itflowTinyMce.init({ ...itflowDocumentEditor, selector: '.tinymce' });

    // A document itself (agent/modals/document/document_form.php) - written as it will read on its
    // page, and with what a document is made of on the toolbar, as the Markdown box has
    const itflowDocumentWriter = {
        ...itflowDocumentEditor,
        // js/tinymce_defaults.js - not on the few pages without the editor (Getting Started)
        content_style: itflowDocumentEditor.content_style + (typeof itflowProseContentStyle === 'function' ? itflowProseContentStyle() : ''),
        block_formats: 'Normal text=p; Heading 1=h1; Heading 2=h2; Heading 3=h3; Heading 4=h4',
        toolbar: [
            ...(itflowAiOn(false) ? [{ name: 'ai', items: ['reword'] }] : []),
            { name: 'styles', items: ['blocks'] },
            { name: 'formatting', items: ['bold', 'italic', 'strikethrough', 'forecolor'] },
            { name: 'link', items: ['link'] },
            { name: 'lists', items: ['bullist', 'numlist'] },
            { name: 'blocks', items: ['blockquote', 'codesample', 'table', 'hr'] },
            { name: 'alignment', items: ['alignleft', 'aligncenter', 'alignright'] },
            { name: 'indentation', items: ['outdent', 'indent'] },
            { name: 'extra', items: ['code', 'fullscreen'] },
            { name: 'history', items: ['undo', 'redo'] }
        ]
    };

    // ...in a window (New Document): room to write in, growing with what it says
    itflowTinyMce.init({ ...itflowDocumentWriter, selector: '.tinymce-document', min_height: 420, max_height: Math.max(480, Math.round(window.innerHeight * 0.6)) });

    // ...and on a page of its own (agent/document_edit.php): the editor fills the window below
    // the fields and scrolls inside itself, so the toolbar never scrolls away. Ctrl+S saves.
    itflowTinyMce.init({
        ...itflowDocumentWriter,
        selector: '.tinymce-page',
        plugins: 'link image lists table code codesample fullscreen',
        min_height: 420,
        max_height: undefined,
        resize: false,
        setup: function (editor) {
            itflowDocumentEditor.setup(editor);
            function fit() {
                const box = editor.getContainer();
                if (box && !editor.plugins.fullscreen?.isFullscreen()) {
                    box.style.height = Math.max(420, window.innerHeight - box.getBoundingClientRect().top - 24) + 'px';
                }
            }
            editor.on('init', fit);
            window.addEventListener('resize', fit);
            editor.addShortcut('meta+s', 'Save', function () {
                const form = editor.getElement().closest('form');
                const save = form ? form.querySelector('button[type="submit"][name]') : null;
                if (save) {
                    form.requestSubmit(save);
                }
            });
        }
    });

    // Initialize TinyMCE AI for Tickets
    itflowTinyMce.init({
        ...itflowTinyMceSkin(),
        selector: '.tinymceTicket',
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 200,
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: [
            ...(itflowAiOn(true) ? [{ name: 'ai', items: ['aidraft', 'reword'] }] : []),
            // The reply box's own first (itflowReplyTools), so a narrow toolbar still shows them
            { name: 'reply', items: ['replyattach', 'replycanned', 'replykb'] },
            { name: 'styles', items: ['styles'] },
            { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
            { name: 'link', items: ['link'] },
            { name: 'lists', items: ['bullist', 'numlist'] },
            { name: 'custom', items: ['redactButton'] },
            { name: 'code', items: ['code'] },
        ],
        mobile: {
            menubar: false,
            toolbar: [
                ...(itflowAiOn(true) ? [{ name: 'ai', items: ['aidraft', 'reword'] }] : []),
                { name: 'reply', items: ['replyattach', 'replycanned', 'replykb'] },
                { name: 'styles', items: ['styles'] },
                { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
                { name: 'link', items: ['link'] },
                { name: 'lists', items: ['bullist', 'numlist'] },
                { name: 'custom', items: ['redactButton'] },
                { name: 'code', items: ['code'] },
            ],
        },
        convert_urls: false,
        plugins: 'link image lists table code codesample fullscreen autoresize code',
        license_key: 'gpl',
        setup: function(editor) {
            itflowCannedSlash(editor);
            itflowMentionAutocompleter(editor);
            itflowReplyTools(editor);
            editor.on('init', function() {
                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }
            });

            itflowAiReword(editor, true);

            editor.ui.registry.addButton('redactButton', {
                icon: 'permanent-pen',
                tooltip: 'Redact Text',
                onAction: function() {
                    // Text, or a picture on its own - a saved one's file goes when the reply is saved (functions/ticket_pictures.php)
                    var selectedText = editor.selection.getContent({ format: 'text' });
                    if (selectedText.trim() || /<img\b/i.test(editor.selection.getContent())) {
                        var newContent = '<span style="font-weight: bold; color: red;">[REDACTED]</span>';
                        editor.selection.setContent(newContent);
                    } else {
                        itflowToast('Select the text or picture to redact first', 'warning');
                    }
                }
            });
        }
    });

    // Initialize TinyMCE Redact-only
    itflowTinyMce.init({
        ...itflowTinyMceSkin(),
        selector: '.tinymceRedact',
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 300,
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: 'redactButton',
        mobile: {
            menubar: false,
            plugins: 'autosave lists autolink',
            toolbar: 'redactButton'
        },
        convert_urls: false,
        plugins: 'link image lists table code fullscreen autoresize',
        license_key: 'gpl',
        setup: function(editor) {

            editor.on('init', function() {
                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }
            });

            editor.on('keydown', function(e) {
                e.preventDefault();
            });

            editor.ui.registry.addButton('redactButton', {
                icon: 'permanent-pen',
                tooltip: 'Redact',
                text: 'REDACT',
                onAction: function() {
                    // Text, or a picture on its own - a saved one's file goes when the reply is saved (functions/ticket_pictures.php)
                    var selectedText = editor.selection.getContent({ format: 'text' });
                    if (selectedText.trim() || /<img\b/i.test(editor.selection.getContent())) {
                        var newContent = '<span style="font-weight: bold; color: red;">[REDACTED]</span>';
                        editor.selection.setContent(newContent);
                    } else {
                        itflowToast('Select the text or picture to redact first', 'warning');
                    }
                }
            });
        }
    });

    // DateTime
    document.querySelectorAll('.datetimepicker').forEach(function (el) {
        if (el._flatpickr) {
            return;
        }
        flatpickr(el, {
            enableTime: true,
            time_24hr: true,
            dateFormat: 'Y-m-d H:i',
            allowInput: true
        });
    });

    // Data Input Mask - the IP and MAC fields on the asset form
    // (data-inputmask="'alias': 'ip'" / 'mac', with data-mask). ITFlow's own
    // code, itflowInputMask() further down, in place of IMask.
    itflowStep('input-masks', function () {
        document.querySelectorAll('[data-mask]').forEach(itflowInputMask);
    });

    // Password reveal. Replaces Show-Hide-Passwords-Bootstrap-4, which has no Bootstrap 5
    // release. The data-toggle="password" contract stays on the INPUT, which is where all
    // 15 call sites write it and where the old plugin expected it - but the plugin built
    // its own toggle button, and the click has to land on the eye SPAN beside the field.
    // Binding it to the input instead meant the eye did nothing at all, and clicking into
    // the field to type your password switched it to type="text" while you typed it.
    itflowStep('password-reveal', function () {
        document.querySelectorAll('input[data-toggle="password"]').forEach(function (input) {
            var group = input.closest('.input-group');
            var icon = group && group.querySelector('.fa-eye, .fa-eye-slash');
            var toggle = icon && icon.closest('span, button, a');

            // includes/modal_footer.php re-executes this file on every ajax modal open, so
            // without a marker anything already on the page collects a second handler and
            // the next click toggles twice, which looks exactly like nothing happening.
            if (!toggle || toggle.dataset.itflowPasswordToggle) {
                return;
            }
            toggle.dataset.itflowPasswordToggle = '1';

            // The eye is a plain <span>, so it needs the role to get a pointer cursor and
            // the tabindex to be reachable at all without a mouse.
            toggle.setAttribute('role', 'button');
            toggle.setAttribute('tabindex', '0');
            toggle.setAttribute('aria-pressed', 'false');
            toggle.setAttribute('aria-label', 'Show password');

            function toggleReveal() {
                var hidden = input.type === 'password';
                input.type = hidden ? 'text' : 'password';
                icon.classList.toggle('fa-eye', !hidden);
                icon.classList.toggle('fa-eye-slash', hidden);
                toggle.setAttribute('aria-pressed', hidden ? 'true' : 'false');
                toggle.setAttribute('aria-label', hidden ? 'Hide password' : 'Show password');
            }

            toggle.addEventListener('click', toggleReveal);
            toggle.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    toggleReveal();
                }
            });
        });
    });

    // Copy buttons: any element with class="clipboardjs" and its text in
    // data-clipboard-text, or the field to copy from in data-clipboard-target.
    // That is ClipboardJS's markup contract, kept so none of the call sites
    // change - the library itself is no longer used here. Beside a value they
    // are the small .itflow-copy icon that shows when its row is pointed at
    // (css/itflow_custom.css); beside an input, an input-group button.
    //
    // ClipboardJS copies by selecting a hidden textarea. Under Bootstrap 5 that
    // textarea has to be inside the open modal or the focus trap pulls focus
    // back out before the copy runs, so e5d1fe2 pinned ClipboardJS's `container`
    // to the last .modal on the page. A container is fixed for the life of the
    // instance, though, and the last .modal was usually the wrong one: a HIDDEN
    // modal on any page that includes one up front (invoice, credentials, asset,
    // contact), and a DETACHED one everywhere else once any ajax modal had been
    // opened and closed - the notifications bell included. A hidden or detached
    // textarea holds no selection, so nothing was copied, and since ClipboardJS
    // reports success from the text rather than from the copy itself, all of
    // those clicks still flashed "Copied!".
    //
    // So this resolves everything at click time. Bound once on document, as this
    // file re-runs on every ajax modal open.
    itflowStep('clipboard', function () {
        itflowBindOnce('itflowCopy', 'click', '.clipboardjs', function (e) {
            // Copy Guest URL (invoice, quote) is an <a href="#"> - without this
            // every copy also jumped the page back to the top.
            e.preventDefault();

            const trigger = this;
            const target = itflowCopyFeedbackTarget(trigger);
            // data-clipboard-target="input[name=uri]" copies what is in that
            // field now - in its own input group first - rather than the value
            // the page was drawn with, so an edited field copies the edit
            const source = trigger.getAttribute('data-clipboard-target');
            const field = source ? ((trigger.closest('.input-group') || document).querySelector(source) || document.querySelector(source)) : null;
            const text = field ? (field.value || '') : (trigger.getAttribute('data-clipboard-text') || '');

            // An empty field would otherwise wipe whatever is on the clipboard
            if (text === '') {
                flashTooltip(target, 'Nothing to copy');
                return;
            }

            itflowCopyText(text, trigger).then(
                function () { flashTooltip(target, 'Copied!'); },
                function () { flashTooltip(target, 'Failed!'); }
            );
        });
    });

    // Enable Popovers
    itflowStep('popovers', function () {
        document.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) {
            bootstrap.Popover.getOrCreateInstance(el);
        });
    });

    // Phone inputs
    // js/phone_inputs.js is only loaded where phone fields exist - the agent
    // footer and the portal profile page. Referencing the bare identifier here
    // would throw a ReferenceError anywhere it is absent (setup/index.php loads
    // app.js on its own), and that throw happens while evaluating the argument,
    // before itflowStep's try/catch can contain it - taking every step after
    // this one down with it.
    itflowStep('phone-inputs', function () {
        if (typeof initPhoneInputs === 'function') {
            initPhoneInputs();
        }
    });
}

// modal_footer.php re-loads this file on every ajax modal open, so run now if
// the document is already parsed, otherwise wait for it.
itflowReady(itflowInit);

/*
 * Pictures from other sites in a ticket's text are held back (functions/ticket_pictures.php) - the note above it says so
 * when there are any, and Show pictures puts them back, in the page or the window it is in.
 */
function itflowRemoteImagesNotes(root) {
    (root || document).querySelectorAll('[data-remote-images-note]').forEach(function (note) {
        const scope = note.closest('.modal') || document;
        note.classList.toggle('d-none', !scope.querySelector('[data-remote-src], [data-remote-style]'));
    });
}
itflowReady(function () {
    itflowRemoteImagesNotes(document);
});
itflowBindOnce('itflowRemoteImagesModal', 'shown.bs.modal', '.modal', function () {
    itflowRemoteImagesNotes(this);
});
itflowBindOnce('itflowRemoteImagesShow', 'click', '[data-show-remote-images]', function () {
    const scope = this.closest('.modal') || document;
    scope.querySelectorAll('[data-remote-src]').forEach(function (img) {
        img.src = img.getAttribute('data-remote-src');
        img.removeAttribute('data-remote-src');
        img.classList.remove('itflow-remote-image');
    });
    scope.querySelectorAll('[data-remote-style]').forEach(function (el) {
        el.setAttribute('style', el.getAttribute('data-remote-style'));
        el.removeAttribute('data-remote-style');
    });
    scope.querySelectorAll('[data-remote-images-note]').forEach(function (note) {
        note.classList.add('d-none');
    });
});

/*
 * Calendar event modals - the All day switch shows or hides the time row.
 *
 * The form uses four separate fields (date from / date to / time from / time to),
 * so nothing here rewrites a value or changes an input type. An earlier version
 * flipped a single datetime-local input to type="date", which a browser answers by
 * silently discarding a value it now considers invalid - a fragile arrangement that
 * left the fields empty whenever this handler had not run.
 *
 * required tracks visibility: a hidden required field blocks form submission with an
 * unfocusable-element error that the user cannot act on.
 *
 * Delegated on document because the edit event modal is injected by ajax. The
 * namespaced .off() keeps this to a single handler - modal_footer.php re-loads this
 * file on every ajax modal open.
 */
/**
 * Initial focus for modals with no autofocus target.
 *
 * Bootstrap's focus trap sends focus to the FIRST focusable child whenever it
 * lands outside the trap, and in ITFlow's modals that is the header close
 * button - so opening any of the ~230 modals without an autofocus field parked
 * a focus ring on the X. Putting focus on the dialog itself is what Bootstrap
 * intends, keeps the trap and Escape working, and leaves screen readers
 * announcing the dialog rather than "Close".
 *
 * Deliberately does NOT auto-focus the first input: that would pop the
 * keyboard on mobile for every modal, which is a bigger change than the bug.
 */
itflowBindOnce('itflowModalFocus', 'shown.bs.modal', '.modal', function () {
    if (this.querySelector('[autofocus]')) {
        return;
    }
    const modal = this;
    modal.focus();
    // AdminLTE's own shown handler runs after this one and puts focus on the first
    // button - the X - so take it back once the handlers are done
    setTimeout(function () {
        if (document.activeElement && document.activeElement.matches('.btn-close') && modal.contains(document.activeElement)) {
            modal.focus();
        }
    }, 0);
});

/**
 * The icon pickers of the tag, category, link and asset type windows show
 * three rows and scroll - the icon picked is scrolled into the box as the
 * window, or the tab it is on, opens.
 */
function itflowShowPickedIcon(root) {
    root.querySelectorAll('.itflow-tag-icons').forEach(function (grid) {
        const picked = grid.querySelector('.active');
        if (picked && grid.offsetParent !== null) {
            grid.scrollTop = Math.max(0, picked.offsetTop - (grid.clientHeight - picked.offsetHeight) / 2);
        }
    });
}
itflowBindOnce('itflowIconPickerModal', 'shown.bs.modal', '.modal', function () {
    itflowShowPickedIcon(this);
});
itflowBindOnce('itflowIconPickerTab', 'shown.bs.tab', '[data-bs-toggle]', function () {
    const pane = document.querySelector(this.getAttribute('href') || this.getAttribute('data-bs-target') || '#none');
    if (pane) {
        itflowShowPickedIcon(pane);
    }
});

/**
 * A window opened over another - the + beside a category picker opens the
 * category window over the form - goes above it with its backdrop, so the
 * form underneath is dimmed rather than drawn over the new window's shade.
 * Bootstrap gives every modal the same z-index. Closing the top one takes the
 * page's modal-open class off, so it is put back while one is still open.
 */
itflowBindOnce('itflowModalStack', 'show.bs.modal', '.modal', function () {
    const below = document.querySelectorAll('.modal.show').length;
    if (!below) {
        return;
    }
    const z = 1055 + 20 * below;
    this.style.zIndex = z;
    // Bootstrap adds the backdrop straight after this event
    setTimeout(function () {
        const backdrops = document.querySelectorAll('.modal-backdrop');
        if (backdrops.length) {
            backdrops[backdrops.length - 1].style.zIndex = z - 5;
        }
    });
});
itflowBindOnce('itflowModalStackHidden', 'hidden.bs.modal', '.modal', function () {
    if (document.querySelector('.modal.show')) {
        document.body.classList.add('modal-open');
    }
});

/**
 * A window with something typed in it asks before it closes on a click outside it, Escape, its X
 * or Cancel - what was typed would be gone. Only text typed into a form that saves (method post)
 * counts, and only if it differs from what the field held when it was first clicked into, or an
 * editor in the window has changes. Saving, and a script closing the window after a save, never
 * ask: the question is only put when the person asked for the window to close.
 */
if (!window.itflowWindowGuard) {
    window.itflowWindowGuard = true;

    const itflowGuardFields = new WeakMap(); // window -> the fields typed in
    const itflowGuardBefore = new WeakMap(); // field -> its value when first clicked into
    let itflowCloseAsked = null;              // the window the person last asked to close, and when

    const itflowGuardTyped = function (el) {
        return !!(el && el.matches && el.matches('input, textarea')
            && !el.matches('[type=hidden], [type=checkbox], [type=radio], [type=search], [type=file], [type=button], [type=submit], [type=reset], [readonly], [data-no-guard]')
            && el.form && (el.form.getAttribute('method') || '').toLowerCase() === 'post'
            && !el.closest('.itflow-select'));
    };

    document.addEventListener('focusin', function (e) {
        const el = e.target;
        const modal = el.closest ? el.closest('.modal') : null;
        if (!modal || !itflowGuardTyped(el) || itflowGuardBefore.has(el)) {
            return;
        }
        itflowGuardBefore.set(el, el.value);
        if (!itflowGuardFields.has(modal)) {
            itflowGuardFields.set(modal, new Set());
        }
        itflowGuardFields.get(modal).add(el);
    });

    const itflowGuardChanged = function (modal) {
        const fields = itflowGuardFields.get(modal);
        if (fields) {
            for (const el of fields) {
                if (el.isConnected && modal.contains(el) && el.value !== itflowGuardBefore.get(el)) {
                    return true;
                }
            }
        }
        if (window.tinymce) {
            return tinymce.get().some(function (editor) {
                const el = editor.getElement();
                return el && modal.contains(el) && el.form && (el.form.getAttribute('method') || '').toLowerCase() === 'post' && editor.isDirty();
            });
        }
        return false;
    };

    const itflowAskedToClose = function (modal) {
        if (modal) {
            itflowCloseAsked = { modal: modal, at: Date.now() };
        }
    };
    // A click on the shade around the window, its X or Cancel, or Escape
    document.addEventListener('mousedown', function (e) {
        if (e.target.classList && e.target.classList.contains('modal')) {
            itflowAskedToClose(e.target);
        }
    }, true);
    document.addEventListener('click', function (e) {
        const dismiss = e.target.closest ? e.target.closest('[data-bs-dismiss="modal"]') : null;
        if (dismiss) {
            itflowAskedToClose(dismiss.closest('.modal'));
        }
    }, true);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            const open = document.querySelectorAll('.modal.show');
            itflowAskedToClose(open[open.length - 1]);
        }
    }, true);

    document.addEventListener('hide.bs.modal', function (e) {
        const modal = e.target;
        if (!modal.classList || !modal.classList.contains('modal')) {
            return;
        }
        if (modal.dataset.itflowDiscard === '1') {
            delete modal.dataset.itflowDiscard;
            return;
        }
        const asked = itflowCloseAsked;
        itflowCloseAsked = null;
        if (!asked || asked.modal !== modal || Date.now() - asked.at > 1500) {
            return;
        }
        // Escape on the question itself closes the question, not the window under it
        if (typeof Swal !== 'undefined' && Swal.isVisible()) {
            e.preventDefault();
            return;
        }
        if (!itflowGuardChanged(modal)) {
            return;
        }
        e.preventDefault();
        const discard = function () {
            modal.dataset.itflowDiscard = '1';
            bootstrap.Modal.getOrCreateInstance(modal).hide();
        };
        if (typeof Swal === 'undefined') {
            if (window.confirm('Discard what you typed in this window?')) {
                discard();
            }
            return;
        }
        Swal.fire({
            theme: document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light',
            // Inside the window, so its focus trap leaves the question's buttons alone
            target: modal,
            title: 'Discard your changes?',
            text: "What you typed in this window hasn't been saved.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Discard',
            cancelButtonText: 'Keep Editing',
            reverseButtons: true,
            focusCancel: true,
            buttonsStyling: false,
            customClass: {
                confirmButton: 'btn btn-danger mx-1',
                cancelButton: 'btn btn-secondary mx-1'
            }
        }).then(function (result) {
            if (result.isConfirmed) {
                discard();
            }
        });
    });
}

/**
 * A required field left empty on a tab that isn't showing - the Ticket tab of
 * a template while Sets up is open, a fill-in on Details while Tasks is -
 * would stop the form going with nothing to see: the browser can't point at
 * a field it can't show. Its tab is opened, so the browser's message lands on
 * it. 'invalid' doesn't bubble, hence the capture.
 */
if (!window.itflowInvalidTab) {
    window.itflowInvalidTab = true;
    // Also for a window that checks with the server first and marks what is wrong itself (Admin > Integrations > Payment Providers, RMM Providers)
    window.itflowRevealTab = function (field) {
        const pane = field && field.closest ? field.closest('.tab-pane') : null;
        if (!pane || pane.classList.contains('active') || !pane.id || !window.bootstrap) {
            return;
        }
        const scope = pane.closest('form, .modal, .tab-content') || document;
        const root = scope.parentElement || document;
        const trigger = root.querySelector('[data-bs-toggle][href="#' + pane.id + '"], [data-bs-toggle][data-bs-target="#' + pane.id + '"]');
        if (trigger) {
            bootstrap.Tab.getOrCreateInstance(trigger).show();
        }
    };
    document.addEventListener('invalid', function (e) {
        window.itflowRevealTab(e.target);
    }, true);
}

/**
 * The + beside a category picker (categoryAddButtonHtml()): note which
 * picker it is beside, for js/category_form.js to put the new category in.
 */
itflowBindOnce('itflowCategoryAdd', 'click', '[data-category-add]', function () {
    const group = this.closest('.input-group') || this.parentElement;
    window.itflowCategoryTarget = group ? group.querySelector('select') : null;
});

/**
 * Warn before leaving the page with unsaved editor content.
 *
 * Each TinyMCE config used to assign window.onbeforeunload for its own editor.
 * That is a single slot, so whichever editor initialised last owned it. Opening
 * any ajax modal with an editor (Edit Ticket, Edit Reply) handed the slot to the
 * modal's editor, and once that modal closed nothing guarded the page's own
 * editor - a half-written ticket reply was lost on the next link click with no
 * prompt. One listener now checks every live editor.
 *
 * Editors inside an open modal are skipped, as before: the modal is where that
 * work gets submitted or discarded. Editors from a closed ajax modal are removed
 * by js/ajax_modal.js, so tinymce.get() no longer returns them. So is one whose
 * text is kept as a draft (data-draft-kept - the ticket reply, agent/js/ticket_reply_extras.js),
 * where leaving loses nothing.
 *
 * Flagged on window because modal_footer.php re-loads this file on every ajax
 * modal open.
 */
if (!window.itflowEditorUnloadGuard) {
    window.itflowEditorUnloadGuard = true;
    window.addEventListener('beforeunload', function (e) {
        if (typeof tinymce === 'undefined') {
            return;
        }
        const unsaved = tinymce.get().some(function (editor) {
            const inVisibleModal = editor.getContainer()?.closest('.modal.show');
            const keptAsDraft = editor.getElement()?.dataset.draftKept === '1';
            return !inVisibleModal && !keptAsDraft && editor.isDirty();
        });
        if (unsaved) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
}

/**
 * Let TinyMCE's popups take focus inside a modal.
 *
 * TinyMCE renders its "..." overflow drawer, menus, colour picker and dialogs
 * (link, source code, table) in .tox-tinymce-aux, appended to <body> - outside
 * the modal. Bootstrap 5's focus trap pulls any focus outside the open modal
 * back to its first focusable element (the header X), so the drawer closed as
 * soon as it opened and the link dialog would not take typing. Bootstrap 4 was
 * fine only because this file used to no-op _enforceFocus.
 *
 * Order matters: this is bound once at first load, and Bootstrap adds its own
 * focusin listener each time a modal opens, so this one always runs first and
 * stopImmediatePropagation keeps Bootstrap's from firing. The trap still holds
 * for everything else.
 */
itflowBindOnce('itflowTinyMceFocus', 'focusin', '.tox-tinymce-aux', function (e) {
    e.stopImmediatePropagation();
});

// A PIN or code shown as dots (.itflow-secret) - the eye beside it shows it, and again hides it
itflowBindOnce('itflowSecret', 'click', '.itflow-secret-toggle', function (e) {
    e.preventDefault();
    const secret = this.closest('.itflow-secret');
    if (!secret) {
        return;
    }
    const shown = secret.classList.toggle('is-shown');
    const icon = this.querySelector('i');
    if (icon) {
        icon.classList.toggle('fa-eye', !shown);
        icon.classList.toggle('fa-eye-slash', shown);
    }
    this.setAttribute('title', shown ? 'Hide' : 'Show');
    this.setAttribute('aria-pressed', shown ? 'true' : 'false');
});

/*
 * Keep the end date at or after the start date, without shortening a longer span
 * the user has already chosen.
 */
itflowBindOnce('itflowEventDate', 'change', '.event-start-date', function () {

    const endField = document.getElementById(this.id.replace(/_start_date$/, '_end_date'));

    if (!endField || !this.value) {
        return;
    }

    if (!endField.value || endField.value < this.value) {
        endField.value = this.value;
    }
});

/*
 * Default the end time to an hour after the start, leaving a longer span alone.
 * A start late in the evening rolls the end onto the following day rather than
 * wrapping round to an end that precedes the start.
 */
itflowBindOnce('itflowEventTime', 'change', '.event-start-time', function () {

    const prefix = this.id.replace(/_start_time$/, '');
    const endField = document.getElementById(prefix + '_end_time');

    if (!endField || !this.value) {
        return;
    }

    if (endField.value && endField.value > this.value) {
        return;
    }

    const parts = this.value.split(':');
    const end = new Date(2000, 0, 1, Number(parts[0]), Number(parts[1]));
    end.setHours(end.getHours() + 1);

    const pad = (n) => String(n).padStart(2, '0');
    endField.value = pad(end.getHours()) + ':' + pad(end.getMinutes());

    // Crossed midnight - carry the end date forward so the event still ends after
    // it starts
    if (end.getDate() !== 1) {
        const startDate = document.getElementById(prefix + '_start_date');
        const endDate = document.getElementById(prefix + '_end_date');

        if (startDate && endDate && startDate.value && endDate.value <= startDate.value) {
            const next = new Date(startDate.value + 'T00:00:00');
            next.setDate(next.getDate() + 1);
            endDate.value = next.getFullYear() + '-' + pad(next.getMonth() + 1) + '-' + pad(next.getDate());
        }
    }
});

/*
 * Bootstrap tooltips are only used for the brief "Copied!" flash on a copy
 * button. Everything else relies on the browser's own title attribute.
 *
 * This used to be `$('button').tooltip({trigger: 'click'})`, which attached a
 * click-toggled tooltip to EVERY button in the app. A click-triggered tooltip
 * is only dismissed by clicking the same button again - clicking anywhere else
 * leaves it on screen - and if the button was then removed from the DOM by a
 * modal closing or an ajax refresh, its tooltip was orphaned and stayed up
 * until the next page load.
 */
function flashTooltip(button, message) {
    const el = button instanceof Element ? button : document.querySelector(button);
    if (!el) {
        return;
    }
    bootstrap.Tooltip.getInstance(el)?.dispose();
    const tip = new bootstrap.Tooltip(el, {
        trigger: 'manual',
        placement: 'bottom',
        title: message
    });
    tip.show();

    setTimeout(function () {
        tip.dispose();
    }, 1000);
}

/**
 * Copy text to the clipboard. Resolves once it is really there and rejects
 * when it could not be written, so callers can flash "Copied!" or "Failed!"
 * honestly.
 *
 * The async Clipboard API involves no selection and no focus, so no modal's
 * focus trap can get in its way. Browsers only offer it in a secure context
 * (HTTPS or localhost), so a plain-HTTP install falls back to a textarea and
 * execCommand('copy') - placed inside the trigger's own modal, worked out now
 * rather than in advance.
 */
/**
 * The IP and MAC address masks, for an input with data-mask and
 * data-inputmask="'alias': 'ip'" or "'alias': 'mac'". Bound once per field -
 * app.js re-runs on every ajax modal open.
 *
 * IP: each keystroke or paste is kept only if the whole value is still on its
 * way to an IPv4 address - octets 0-255, leading zeros allowed, a partial value
 * like "10.0." fine - otherwise the field goes back to what it was. Tested on
 * the whole value rather than per octet, so 10.0.0.1 is typed as it reads, not
 * as 010.000.000.001. interface_ip / asset_ip are varchar(200) and hold free
 * text as well - 'DHCP' is written there by the checkbox on these same modals -
 * so a field that opens with anything but digits and dots is left alone.
 *
 * MAC: whatever is typed or pasted is cut down to its hex digits, upper-cased
 * and grouped in pairs - 001a2b3c4d5e, 00-1a-2b-3c-4d-5e and 001a.2b3c.4d5e
 * all become 00:1A:2B:3C:4D:5E. A colon appears once the next pair is started.
 * A field that opens holding something other than a MAC address (a note, say)
 * is left alone too, rather than cut down to whatever hex digits it holds.
 */
function itflowInputMask(el) {
    if (el.dataset.maskReady) {
        return;
    }
    el.dataset.maskReady = '1';
    const spec = el.getAttribute('data-inputmask') || '';

    if (spec.indexOf('ip') !== -1) {
        if (el.value && !/^[\d.]*$/.test(el.value)) {
            return;
        }
        const octet = '(25[0-5]|2[0-4]\\d|[01]?\\d\\d?)';
        const octet3 = '(' + octet + '(\\.' + octet + '?)?)?';
        const octet2 = '(' + octet + '(\\.' + octet3 + ')?)?';
        const ip = new RegExp('^(' + octet + '(\\.' + octet2 + ')?)?$');
        let good = ip.test(el.value) ? el.value : '';
        el.addEventListener('input', function () {
            if (ip.test(el.value)) {
                good = el.value;
                return;
            }
            const caret = Math.max(0, (el.selectionStart || 0) - (el.value.length - good.length));
            el.value = good;
            el.setSelectionRange(caret, caret);
        });
    } else if (spec.indexOf('mac') !== -1) {
        const format = function (value) {
            return value.replace(/[^0-9a-fA-F]/g, '').slice(0, 12).toUpperCase().replace(/(..)(?=.)/g, '$1:');
        };
        if (el.value && !/^[0-9a-fA-F:.\- ]*$/.test(el.value)) {
            return;
        }
        el.value = format(el.value);
        el.addEventListener('input', function () {
            // Keep the caret after the same number of hex digits it was after
            const before = el.value.slice(0, el.selectionStart || 0).replace(/[^0-9a-fA-F]/g, '').length;
            const value = format(el.value);
            if (value === el.value) {
                return;
            }
            el.value = value;
            let caret = 0;
            for (let seen = 0; caret < value.length && seen < before; caret++) {
                if (value[caret] !== ':') {
                    seen++;
                }
            }
            el.setSelectionRange(caret, caret);
        });
    }
}

function itflowCopyText(text, trigger) {
    if (window.isSecureContext && navigator.clipboard && navigator.clipboard.writeText) {
        return navigator.clipboard.writeText(text);
    }
    return itflowCopyTextLegacy(text, trigger)
        ? Promise.resolve()
        : Promise.reject(new Error('Copy failed'));
}

function itflowCopyTextLegacy(text, trigger) {
    // The textarea has to be rendered and focusable to hold a selection - a
    // hidden or detached one is exactly what broke - and inside the open modal,
    // or Bootstrap's focus trap takes focus back before the copy runs.
    const host = (trigger && trigger.closest('.modal')) || document.body;
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', ''); // no on-screen keyboard on touch devices
    area.style.position = 'fixed';
    area.style.top = '0';
    area.style.left = '-9999px';
    host.appendChild(area);
    area.focus({ preventScroll: true });
    area.select();
    area.setSelectionRange(0, text.length); // iOS ignores select() alone

    let copied = false;
    try {
        copied = document.execCommand('copy');
    } catch (err) {
        copied = false;
    }
    area.remove();

    // Removing the focused textarea leaves focus on <body> - hand it back.
    if (trigger && trigger.isConnected) {
        trigger.focus({ preventScroll: true });
    }
    return copied;
}

/**
 * Where to flash a copy button's "Copied!". Bootstrap closes a dropdown on the
 * same click, so a dropdown item like Copy Guest URL is hidden by the time the
 * tooltip is positioned - and a tooltip on a hidden element is drawn in the
 * top-left corner of the window. Use the dropdown's wrapper instead, which on
 * invoice and quote is shrink-wrapped around the toggle. Not the toggle itself:
 * it already holds the Dropdown instance, and Bootstrap refuses a second
 * instance on one element.
 */
function itflowCopyFeedbackTarget(trigger) {
    const menu = trigger.closest('.dropdown-menu');
    return (menu && menu.parentElement) || trigger;
}

/**
 * Show a Bootstrap toast from JavaScript.
 *
 * The PHP side renders its own toast markup in includes/inc_alert_feedback.php
 * so that user-supplied text never reaches a JS string literal. This helper is
 * for toasts raised by client-side code, where the caller controls the text.
 *
 * Replaces toastr.success() / .error() / .warning() / .info().
 */
function itflowToast(message, type) {
    var styles = {
        success: 'text-bg-success',
        info: 'text-bg-info',
        warning: 'text-bg-warning',
        alert: 'text-bg-warning',
        error: 'text-bg-danger',
        danger: 'text-bg-danger'
    };
    var style = styles[type] || styles.success;
    var darkText = type === 'warning' || type === 'alert' || type === 'info';

    var container = document.querySelector('.toast-container.itflow-toast-js');
    if (!container) {
        container = document.createElement('div');
        container.className = 'toast-container itflow-toast-js position-fixed top-0 end-0 p-3';
        container.style.zIndex = '1090';
        document.body.appendChild(container);
    }

    var toast = document.createElement('div');
    toast.className = 'toast fade align-items-center ' + style + ' border-0';
    toast.setAttribute('role', 'alert');
    toast.setAttribute('aria-live', 'assertive');
    toast.setAttribute('aria-atomic', 'true');

    var flex = document.createElement('div');
    flex.className = 'd-flex';

    // A one-sentence message has no full stop at the end - the same rule as flashAlert()
    message = String(message);
    if (/[^.]\.$/.test(message) && !/[.!?]["')]?\s+["(]?[A-Z0-9]/.test(message)) {
        message = message.slice(0, -1);
    }

    var body = document.createElement('div');
    body.className = 'toast-body';
    body.textContent = message;

    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn-close ' + (darkText ? '' : 'btn-close-white') + ' me-2 m-auto';
    close.setAttribute('data-bs-dismiss', 'toast');
    close.setAttribute('aria-label', 'Close');

    flex.appendChild(body);
    flex.appendChild(close);
    toast.appendChild(flex);
    container.appendChild(toast);

    toast.addEventListener('hidden.bs.toast', function () {
        toast.remove();
    });
    bootstrap.Toast.getOrCreateInstance(toast, {
        animation: true,
        autohide: true,
        delay: 5000
    }).show();
}

/*
 * Live IP check for the network IP add/edit modals (agent/modals/network/).
 *
 * Calls the same checkIpForNetwork() the POST handler uses, via
 * ajax.php?network_ip_check, so the field reports exactly the verdict the save
 * will reach. Advisory only - the handler re-checks on submit, and this never
 * blocks submission.
 *
 * Lives here rather than in the modal because includes/modal_footer.php
 * re-executes this file on every ajax modal open, so the function is already
 * defined by the time the modal's inline call runs.
 */
function itflowWatchNetworkIp(networkId, ipId) {

    var input = document.getElementById('networkIpAddress');
    var feedback = document.getElementById('networkIpFeedback');

    if (!input || !feedback) {
        return;
    }

    var timer = null;
    var lastChecked = null;

    function render(cls, html) {
        feedback.className = 'small mt-1 ' + cls;
        feedback.innerHTML = html;
    }

    function check() {

        var value = input.value.trim();

        if (value === '') {
            render('', '');
            input.classList.remove('is-valid', 'is-invalid');
            lastChecked = null;
            return;
        }

        if (value === lastChecked) {
            return;
        }

        lastChecked = value;

        itflowGet(
            'ajax.php',
            {network_ip_check: 'true', network_id: networkId, ip_id: ipId, ip: value},
            function (data) {

                var result;

                try {
                    result = JSON.parse(data);
                } catch (e) {
                    return;
                }

                // A slow earlier response must not paint over a newer one
                if (input.value.trim() !== lastChecked) {
                    return;
                }

                render(result.ok ? 'text-success' : 'text-danger', result.message);
                input.classList.toggle('is-valid', result.ok);
                input.classList.toggle('is-invalid', !result.ok);
            }
        );
    }

    input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(check, 350);
    });

    input.addEventListener('blur', check);

}


/*
 * A record page's buttons go under its name when the header is narrow (.itflow-record-head in
 * css/itflow_custom.css) - at the left, where a menu opening leftwards from them ends up under
 * the side menu. There their menus open to the right instead.
 */
if (!window.itflowRecordMenus) {
    window.itflowRecordMenus = true;
    document.addEventListener('show.bs.dropdown', function (event) {
        var actions = event.target.closest('.itflow-record-actions');
        var holder = event.target.parentElement;
        var menu = actions ? holder.querySelector(':scope > .dropdown-menu') : null;
        if (!menu) {
            return;
        }
        if (!('itflowLeft' in menu.dataset)) {
            menu.dataset.itflowLeft = (menu.classList.contains('dropdown-menu-end') ? 'end' : '') + (holder.classList.contains('dropstart') ? ' start' : '');
        }
        var wide = getComputedStyle(actions).flexBasis !== '100%';
        menu.classList.toggle('dropdown-menu-end', wide && menu.dataset.itflowLeft.indexOf('end') !== -1);
        holder.classList.toggle('dropstart', wide && menu.dataset.itflowLeft.indexOf('start') !== -1);
    });
}

// Print - a page with a printed sheet prints just that (functions/print_sheet.php)
document.addEventListener('click', function (event) {
    if (!event.target.closest('[data-print-page]')) {
        return;
    }
    event.preventDefault();
    if (document.activeElement) {
        document.activeElement.blur();
    }
    setTimeout(function () {
        window.print();
    }, 50);
});

// Someone else's clock - a client's, where it isn't the agent's (timezoneClockHtml()) - kept to the
// minute. Once a page, as this file comes again with each window opened
if (!window.itflowClocks) {
    window.itflowClocks = setInterval(function () {
        document.querySelectorAll('[data-itflow-clock-zone]').forEach(function (clock) {
            try {
                clock.textContent = new Intl.DateTimeFormat('en-US', {
                    timeZone: clock.dataset.itflowClockZone, weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
                }).format(new Date());
            } catch (e) {
                // A zone this browser doesn't know keeps the time the page came with
            }
        });
    }, 30000);
}
