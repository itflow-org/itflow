/**
 * Drop-in replacements for itflowGet() and itflowPost().
 *
 * These keep jQuery's exact call shape - itflowGet(url, data, success, error) -
 * so the ~28 existing call sites did not have to be restructured when jQuery
 * was removed. Every one of them uses the plain callback form; none chained
 * .done()/.fail() or passed a dataType, so nothing else is reproduced here.
 *
 * The success callback receives the raw response TEXT, matching jQuery's
 * behaviour when the server does not send a JSON content type. Several call
 * sites do their own JSON.parse(), so returning a parsed object here would
 * break them.
 */

/*
 * What is written, sent as a file. A web application firewall in front of ITFlow - ModSecurity,
 * Cloudflare's, CrowdSec's with the OWASP Core Rule Set - reads every posted field for an attack,
 * and takes what people write for one: a rich-text editor's <img>, a pasted picture's data:
 * address or a colour (style=), a subject that starts with "schedule" (a Linux command to it), or
 * SQL pasted into a task or a note. Any of them blocks the post, and a few soon ban whoever sent
 * them. So what a post to ITFlow carries goes as one JSON file beside it - itflow_fields[0],
 * [1]..., which a firewall doesn't read as fields - and functions/request_fields.php puts it back
 * before anything reads the post:
 *
 * - A form posted to ITFlow - submitted, or by form.submit(): every value, on its formdata event
 * - A form read with new FormData(form) for a script: its editors' fields, as before - the
 *   script may read the rest, so they go when it's sent
 * - fetch() and navigator.sendBeacon() posting FormData or a URL-encoded form to ITFlow, and
 *   itflowPost(): every value
 * - itflowFields.pack(formData, names) / itflowFields.body(data, names): a post built by hand
 *
 * A file's value stays a file. Within what the server takes - this script's data-max-files and
 * data-max-bytes (php.ini's max_file_uploads, and upload_max_filesize within post_max_size):
 * what won't fit goes as fields, as before. Only posts to this site - nothing elsewhere knows to
 * put the file back - and a JSON body goes as it is (itflowJsonPost() packs one with HTML in it).
 */
var itflowFields = window.itflowFields || (function () {
    'use strict';

    var script = document.currentScript;
    var attr = function (name, fallback) {
        var value = script ? parseInt(script.getAttribute(name) || '', 10) : NaN;
        return isNaN(value) ? fallback : value;
    };
    var maxFiles = attr('data-max-files', 20);
    var maxBytes = attr('data-max-bytes', 2 * 1024 * 1024);
    var FIELD = 'itflow_fields';

    // What a firewall takes for HTML or script - a tag, a data: or javascript: address
    var LOOKS_RICH = /<[a-z!\/?]|data:[a-z]|javascript:/i;

    function rich(value) {
        return typeof value === 'string' && LOOKS_RICH.test(value);
    }

    /*
     * What each file holds so far - [name, value] pairs - so packing again adds to it. Known by
     * the number in its parts' names (fields-3-0.json), which every copy of the FormData keeps.
     */
    var packedFields = {};
    var packedCount = 0;
    function packedKey(formData) {
        var first = formData.get(FIELD + '[0]');
        var match = first && typeof first === 'object' ? /^fields-(\d+)-\d+\.json$/.exec(first.name || '') : null;
        return match ? match[1] : '';
    }

    /*
     * names' values taken out of formData into the JSON file - every value each has, in order -
     * true when they were. A name with a file among its values stays, and so does everything
     * when it won't fit. Packed again, the file is made again with what it had and the new ones.
     */
    function pack(formData, names) {
        if (!formData || typeof TextEncoder !== 'function' || typeof Blob !== 'function' || maxFiles < 1) {
            return false;
        }
        var oldKey = packedKey(formData);
        var had = oldKey && packedFields[oldKey] ? packedFields[oldKey] : [];
        var oldParts = [];
        formData.forEach(function (value, name) {
            if (name.indexOf(FIELD + '[') === 0) {
                oldParts.push(name);
            }
        });
        if (oldParts.length && !had.length) {
            return false;   // a file made elsewhere - not known what it holds, so left as it is
        }
        var fields = had.slice();
        var moving = [];
        names.forEach(function (name) {
            if (!name || name.indexOf(FIELD + '[') === 0 || moving.indexOf(name) !== -1 || !formData.has(name)) {
                return;
            }
            var values = formData.getAll(name);
            if (values.some(function (value) { return typeof value !== 'string'; })) {
                return;
            }
            moving.push(name);
            values.forEach(function (value) {
                fields.push([name, value]);
            });
        });
        if (!moving.length) {
            return false;
        }

        var bytes = new TextEncoder().encode(JSON.stringify({ v: 1, fields: fields }));
        var size = Math.max(16 * 1024, maxBytes - 8 * 1024);   // room for each part's headers
        var parts = Math.ceil(bytes.length / size);
        var files = 0;
        formData.forEach(function (value, name) {
            if (typeof value !== 'string' && value.name && name.indexOf(FIELD + '[') !== 0) {
                files++;   // a file input left empty doesn't count against max_file_uploads
            }
        });
        if (files + parts > maxFiles || maxBytes < 16 * 1024) {
            return false;
        }

        moving.concat(oldParts).forEach(function (name) {
            formData.delete(name);
        });
        var key = String(++packedCount);
        for (var i = 0; i < parts; i++) {
            formData.append(FIELD + '[' + i + ']', new Blob([bytes.subarray(i * size, (i + 1) * size)], { type: 'application/json' }), 'fields-' + key + '-' + i + '.json');
        }
        delete packedFields[oldKey];
        packedFields[key] = fields;
        return true;
    }

    // Every name in formData whose values are all text - all of a post's fields - into the file
    function packAll(formData) {
        var names = [];
        formData.forEach(function (value, name) {
            if (names.indexOf(name) === -1) {
                names.push(name);
            }
        });
        return pack(formData, names);
    }

    // An address on this site, where the file is put back - relative, or this site's own
    function ownSite(url) {
        try {
            return new URL(url === undefined || url === null ? '' : String(url), location.href).origin === location.origin;
        } catch (e) {
            return false;
        }
    }

    /*
     * A body to post: FormData with every value in the file, or a URL-encoded string when it
     * won't fit. data is an object, as itflowSerialize() takes, or URLSearchParams; names is
     * kept for callers that name what to move - everything moves now.
     */
    function body(data, names) {
        var params = data instanceof URLSearchParams ? data : new URLSearchParams(itflowSerialize(data));
        var formData = formDataOf(params);
        return formData && packAll(formData) ? formData : params.toString();
    }

    // URL-encoded fields as FormData - null where there is no FormData
    function formDataOf(params) {
        if (typeof FormData !== 'function') {
            return null;
        }
        var formData = new FormData();
        params.forEach(function (value, name) {
            formData.append(name, value);
        });
        return formData;
    }

    // A form's editors - the fields of its rich-text editors and Markdown boxes - when it posts
    function editorNames(form) {
        var names = [];
        if (form && form.tagName === 'FORM' && (form.getAttribute('method') || '').toLowerCase() === 'post') {
            form.querySelectorAll('textarea[name]').forEach(function (field) {
                if (field.hasAttribute('data-markdown-input') || /(^|\s)tinymce/.test(field.className)
                    || (window.tinymce && field.id && window.tinymce.get(field.id))) {
                    names.push(field.name);
                }
            });
        }
        return names;
    }

    /*
     * A form with an editor posts as multipart/form-data, so the file can go with it - set as it
     * is sent, before the browser reads how (and by js/tinymce_defaults.js as each editor starts,
     * for a form a script sends with submit())
     */
    function multipart(form) {
        if (editorNames(form).length) {
            form.enctype = 'multipart/form-data';
        }
    }
    document.addEventListener('submit', function (e) {
        var form = e.target;
        // A button that sends it as GET puts its fields in the address - nothing goes in a file
        var by = e.submitter && typeof e.submitter.hasAttribute === 'function' && e.submitter.hasAttribute('formmethod') ? e.submitter : null;
        if (form && form.tagName === 'FORM' && ((by ? by.getAttribute('formmethod') : form.getAttribute('method')) || 'get').toLowerCase() !== 'post') {
            form.itflowAsGet = true;
            setTimeout(function () {
                form.itflowAsGet = false;
            }, 0);
            return;
        }
        multipart(form);
    }, true);

    /*
     * Whether a form posts here as itself - POST to this site, as the button pressed says if it
     * says. One whose button picks its own encoding is left to it.
     */
    function postsHere(form, submitter) {
        if (!form || form.tagName !== 'FORM') {
            return false;
        }
        var by = submitter && typeof submitter.hasAttribute === 'function' ? submitter : null;
        var method = by && by.hasAttribute('formmethod') ? by.getAttribute('formmethod') : form.getAttribute('method');
        var action = by && by.hasAttribute('formaction') ? by.getAttribute('formaction') : form.getAttribute('action');
        return (method || '').toLowerCase() === 'post' && ownSite(action || '') && !(by && by.hasAttribute('formenctype'));
    }

    /*
     * A form about to post here - its every value goes in the file as its entry list is made.
     * Multipart, so the file can go; marked until the post is on its way.
     */
    function packOnPost(form) {
        form.setAttribute('enctype', 'multipart/form-data');
        form.itflowPackAll = true;
        setTimeout(function () {
            form.itflowPackAll = false;
        }, 0);
    }

    // Submitted, and nothing stopped it - last, after the page's own handlers (window, bubbling)
    window.addEventListener('submit', function (e) {
        if (!e.defaultPrevented && postsHere(e.target, e.submitter)) {
            packOnPost(e.target);
        }
    });

    // Sent by a script with form.submit(), which has no submit event
    if (typeof HTMLFormElement === 'function' && HTMLFormElement.prototype.submit) {
        var submitForm = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function () {
            if (postsHere(this, null)) {
                packOnPost(this);
            }
            try {
                return submitForm.apply(this, arguments);
            } finally {
                this.itflowPackAll = false;
            }
        };
    }

    /*
     * As its entry list is made: a form posting here - every value; one read with new
     * FormData(form) by a script - its editors' fields, the rest going when the script sends it
     */
    document.addEventListener('formdata', function (e) {
        var form = e.target;
        if (form && form.itflowAsGet) {
            form.itflowAsGet = false;
            return;
        }
        if (form && form.itflowPackAll && (form.getAttribute('enctype') || '').toLowerCase() === 'multipart/form-data') {
            form.itflowPackAll = false;
            packAll(e.formData);
            return;
        }
        var names = editorNames(form);
        if (names.length) {
            pack(e.formData, names);
        }
    }, true);

    // A URL-encoded body - URLSearchParams, or a string sent as application/x-www-form-urlencoded
    function urlEncoded(body, headers) {
        if (typeof URLSearchParams === 'function' && body instanceof URLSearchParams) {
            return true;
        }
        if (typeof body !== 'string' || !headers) {
            return false;
        }
        var type = '';
        try {
            type = new Headers(headers).get('Content-Type') || '';
        } catch (e) {
            return false;
        }
        return type.toLowerCase().indexOf('application/x-www-form-urlencoded') === 0;
    }

    /*
     * A post's body with every value in the file - FormData packed as it is, a URL-encoded one
     * made FormData - and its headers without the Content-Type the browser now sets. Null when
     * it goes as it is.
     */
    function packBody(body, headers) {
        if (typeof FormData === 'function' && body instanceof FormData) {
            packAll(body);
            return null;
        }
        if (!urlEncoded(body, headers)) {
            return null;
        }
        var formData = formDataOf(new URLSearchParams(body));
        if (!formData || !packAll(formData)) {
            return null;
        }
        var kept = null;
        if (headers) {
            kept = new Headers(headers);
            kept.delete('Content-Type');
        }
        return { body: formData, headers: kept };
    }

    // fetch() posting a form here
    if (typeof window.fetch === 'function') {
        var fetchFirst = window.fetch;
        window.fetch = function (input, init) {
            try {
                var url = typeof input === 'string' || input instanceof URL ? String(input) : (input && input.url) || '';
                var method = String((init && init.method) || (input && typeof input === 'object' && input.method) || 'GET').toUpperCase();
                if (init && init.body && method === 'POST' && ownSite(url)) {
                    var packed = packBody(init.body, init.headers);
                    if (packed) {
                        init = Object.assign({}, init, { body: packed.body });
                        if (packed.headers) {
                            init.headers = packed.headers;
                        } else {
                            delete init.headers;
                        }
                    }
                }
            } catch (e) {
                // Sent as it was
            }
            return fetchFirst.call(this, input, init);
        };
    }

    // navigator.sendBeacon() posting a form here - a draft as the page is left
    if (typeof Navigator === 'function' && Navigator.prototype.sendBeacon) {
        var beaconFirst = Navigator.prototype.sendBeacon;
        Navigator.prototype.sendBeacon = function (url, data) {
            try {
                if (data && ownSite(url)) {
                    var packed = packBody(data, null);
                    if (packed) {
                        data = packed.body;
                    }
                }
            } catch (e) {
                // Sent as it was
            }
            return beaconFirst.call(this, url, data);
        };
    }

    return { pack: pack, packAll: packAll, body: body, rich: rich, multipart: multipart };
})();
window.itflowFields = itflowFields;

/** Serialise to PHP-style bracket params, the way jQuery did. */
function itflowSerialize(data) {
    const params = new URLSearchParams();

    (function add(prefix, value) {
        if (Array.isArray(value)) {
            value.forEach(function (v, i) {
                add(prefix + '[' + i + ']', v);
            });
        } else if (value !== null && typeof value === 'object') {
            Object.keys(value).forEach(function (k) {
                add(prefix ? prefix + '[' + k + ']' : k, value[k]);
            });
        } else {
            params.append(prefix, value === true ? 'true' : String(value));
        }
    })('', data || {});

    return params.toString();
}

function itflowGet(url, data, success, error) {
    const query = itflowSerialize(data);
    const sep = url.indexOf('?') === -1 ? '?' : '&';

    return fetch(query ? url + sep + query : url, {
        method: 'GET',
        credentials: 'same-origin'
    })
        .then(function (res) {
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            return res.text();
        })
        .then(function (text) {
            if (typeof success === 'function') {
                success(text);
            }
            return text;
        })
        .catch(function (err) {
            if (typeof error === 'function') {
                error(err);
            } else {
                console.error('itflowGet ' + url + ':', err);
            }
        });
}

function itflowPost(url, data, success, error) {
    // Sent as a file, past a web application firewall (itflowFields above)
    const body = itflowFields.body(data);
    return fetch(url, {
        method: 'POST',
        headers: typeof body === 'string' ? { 'Content-Type': 'application/x-www-form-urlencoded' } : {},
        credentials: 'same-origin',
        body: body
    })
        .then(function (res) {
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            return res.text();
        })
        .then(function (text) {
            if (typeof success === 'function') {
                success(text);
            }
            return text;
        })
        .catch(function (err) {
            if (typeof error === 'function') {
                error(err);
            } else {
                console.error('itflowPost ' + url + ':', err);
            }
        });
}

/*
 * fetch() options posting payload as JSON, to an endpoint that reads it with requestJson()
 * (functions/request_fields.php) - in itflowFields' file when it holds HTML, so a web
 * application firewall doesn't read it, else as the JSON body it always was.
 */
function itflowJsonPost(payload) {
    const json = JSON.stringify(payload);
    if (itflowFields.rich(json) && typeof FormData === 'function') {
        const formData = new FormData();
        formData.append('itflow_json', json);
        if (itflowFields.pack(formData, ['itflow_json'])) {
            return { method: 'POST', credentials: 'same-origin', body: formData };
        }
    }
    return { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: json };
}

/** Kept for the kanban and invoice item-order callers, which use this name. */
function itflowPostForm(url, data) {
    return itflowPost(url, data);
}

/*
 * Libraries a page loads the first time it has a use for them - the editor (TinyMCE) and phone
 * fields (intl-tel-input) - where every page used to load and start them: includes/footer.php names
 * their files in window.itflowLibraries. itflowLibrary(name) loads them once, in order, and resolves
 * when they are in; itflowLibraryLoaded(name, fn) runs fn then, without asking for them - for what
 * hooks into one as it arrives (js/document_markdown.js). This file comes again with each window
 * opened, so what is loading is kept on window.
 */
function itflowLibrary(name) {
    window.itflowLibraryLoads = window.itflowLibraryLoads || {};
    if (!window.itflowLibraryLoads[name]) {
        window.itflowLibraryLoads[name] = ((window.itflowLibraries || {})[name] || []).reduce(function (chain, src) {
            return chain.then(function () {
                return new Promise(function (resolve, reject) {
                    const style = /\.css(\?|$)/.test(src);
                    const tag = document.createElement(style ? 'link' : 'script');
                    if (style) {
                        tag.rel = 'stylesheet';
                        tag.href = src;
                    } else {
                        tag.src = src;
                        tag.referrerPolicy = 'origin';
                    }
                    tag.onload = resolve;
                    tag.onerror = reject;
                    document.head.appendChild(tag);
                });
            });
        }, Promise.resolve()).then(function () {
            document.dispatchEvent(new CustomEvent('itflow:library', { detail: name }));
        }, function (error) {
            delete window.itflowLibraryLoads[name]; // Asked for again by the next window that has a use for it
            throw error;
        });
    }
    return window.itflowLibraryLoads[name];
}

function itflowLibraryLoaded(name, fn) {
    document.addEventListener('itflow:library', function (e) {
        if (e.detail === name) {
            fn();
        }
    });
}
