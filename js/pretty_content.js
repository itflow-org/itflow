/**
 * Bootstrap-styles user-authored HTML inside div.prettyContent (documents,
 * ticket replies, templates, queued mail): tables get .table, images get
 * .img-fluid so they stay inside their container - and one shrunk by that
 * opens full size when clicked - and in dark mode, text in a colour of its own
 * that can't be read on the dark page is made lighter (prettyContentColors()).
 * Idempotent - safe to run again over content it has already touched.
 */
function prettyContent() {
    // Add class to tables
    document.querySelectorAll('div.prettyContent table').forEach(function (el) {
        el.classList.add('table');
    });

    // Add img-fluid class to img tags - and one shrunk to fit opens full size when clicked
    document.querySelectorAll('div.prettyContent img').forEach(function (el) {
        el.classList.add('img-fluid');
        prettyContentZoomable(el);
    });

    document.querySelectorAll('div.prettyContent').forEach(prettyContentColors);
}

/*
 * Email keeps its own text colours - Outlook writes every line black (style="color: black",
 * <font color="#000000">) - and in dark mode that is black on the dark card. Text whose colour
 * reads at less than 3:1 on what is behind it is given one that does: the page's own text colour
 * (a link's, in a link) for black and greys, and a lighter shade of the same colour for the rest,
 * so red stays red. Text on a background the email set itself - a white signature block - is left
 * as it is, and every colour is put back when the page is light again. Only where the content
 * set a colour, and not inside what is drawn light on purpose (data-bs-theme="light").
 */
function prettyContentColors(box) {
    box.querySelectorAll('[data-dark-color]').forEach(function (el) {
        el.style.removeProperty('color');
        if (el.dataset.darkColor) {
            el.style.setProperty('color', el.dataset.darkColor);
        }
        delete el.dataset.darkColor;
    });
    const theme = box.closest('[data-bs-theme]');
    if (!theme || theme.getAttribute('data-bs-theme') !== 'dark' || !box.querySelector('[style*="color"], font[color]')) {
        return;
    }
    const rgb = function (color) {
        const m = /rgba?\(\s*([\d.]+)[ ,]+([\d.]+)[ ,]+([\d.]+)(?:\s*[,\/]\s*([\d.]+)(%?))?/.exec(color || '');
        return m ? [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4] / (m[5] ? 100 : 1)] : null;
    };
    const contrast = function (a, b) {
        const lum = function (c) {
            const v = c.slice(0, 3).map(function (x) {
                x /= 255;
                return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4);
            });
            return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
        };
        const l1 = lum(a), l2 = lum(b);
        return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
    };
    // A colour's own hue, lighter until it reads at 4.5:1 - null for black and greys
    const lighter = function (fg, bg) {
        const [r, g, b] = fg.slice(0, 3).map(function (x) { return x / 255; });
        const max = Math.max(r, g, b), min = Math.min(r, g, b), d = max - min;
        if (d < 0.15) {
            return null;
        }
        const h = (max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4) * 60;
        const l0 = (max + min) / 2;
        const s = d / (1 - Math.abs(2 * l0 - 1));
        for (let l = l0; l <= 0.95; l += 0.05) {
            const k = function (n) { return (n + h / 30) % 12; };
            const a = s * Math.min(l, 1 - l);
            const c = [0, 8, 4].map(function (n) { return Math.round(255 * (l - a * Math.max(-1, Math.min(k(n) - 3, 9 - k(n), 1)))); });
            if (contrast(c, bg) >= 4.5) {
                return 'rgb(' + c.join(', ') + ')';
            }
        }
        return null;
    };
    // Each element with text of its own - parents first, so what inherits a colour put right is left alone
    box.querySelectorAll('*').forEach(function (el) {
        if (!Array.prototype.some.call(el.childNodes, function (n) { return n.nodeType === 3 && n.textContent.trim(); })) {
            return;
        }
        const fg = rgb(getComputedStyle(el).color);
        let bg = null, own = false;
        for (let n = el; n && !bg; n = n.parentElement) {
            const c = rgb(getComputedStyle(n).backgroundColor);
            if (c && c[3] > 0.5) {
                bg = c;
                own = box.contains(n) && n !== box;
            }
        }
        bg = bg || [33, 37, 41];
        if (!fg || own || contrast(fg, bg) >= 3 || el.closest('[data-bs-theme="light"]') !== box.closest('[data-bs-theme="light"]')) {
            return;
        }
        el.dataset.darkColor = el.style.getPropertyValue('color');
        el.style.setProperty('color', lighter(fg, bg) || (el.closest('a') ? 'var(--bs-link-color)' : 'var(--bs-body-color)'), 'important');
    });
}

/** Marks a picture shown smaller than it is - not one in a link, which goes where the link does. */
function prettyContentZoomable(img) {
    if (img.closest('a')) {
        return;
    }
    const check = function () {
        if (img.naturalWidth > img.clientWidth + 8 || img.naturalHeight > img.clientHeight + 8) {
            img.classList.add('itflow-zoomable');
            img.style.cursor = 'zoom-in';
            img.title = img.title || 'Click to see it full size';
        }
    };
    if (img.complete) {
        check();
    } else {
        img.addEventListener('load', check, { once: true });
    }
}

/*
 * A picture marked above opens over the page at full size, as far as the window allows, on a
 * dark shade. A click anywhere or Escape closes it - Escape without closing a window under it.
 */
if (!window.itflowImageZoom) {
    window.itflowImageZoom = true;
    document.addEventListener('click', function (e) {
        const img = e.target.closest ? e.target.closest('div.prettyContent img.itflow-zoomable') : null;
        if (!img) {
            return;
        }
        e.preventDefault();
        const layer = document.createElement('div');
        layer.setAttribute('role', 'dialog');
        layer.setAttribute('aria-label', 'Picture, full size');
        layer.style.cssText = 'position:fixed;inset:0;z-index:2100;display:flex;align-items:center;justify-content:center;'
            + 'padding:1rem;background:rgba(0,0,0,.85);cursor:zoom-out;overflow:auto';
        const big = document.createElement('img');
        big.src = img.currentSrc || img.src;
        big.alt = img.alt || '';
        big.style.cssText = 'max-width:100%;max-height:100%;object-fit:contain;background:#fff;box-shadow:0 .5rem 2rem rgba(0,0,0,.5)';
        layer.appendChild(big);
        const onKey = function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close();
            }
        };
        const close = function () {
            layer.remove();
            document.removeEventListener('keydown', onKey, true);
        };
        layer.addEventListener('click', close);
        document.addEventListener('keydown', onKey, true);
        document.body.appendChild(layer);
    });
}

// The page turned light or dark without loading again - the client portal follows the device
if (!window.itflowDarkColors && window.MutationObserver) {
    window.itflowDarkColors = true;
    new MutationObserver(function () {
        document.querySelectorAll('div.prettyContent').forEach(prettyContentColors);
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
}

/*
 * Not a bare DOMContentLoaded listener: ajax modal payloads (document_view,
 * document_version_view, mail_queue_message_view) load this file long after
 * DOMContentLoaded has fired, so the listener never ran there. Not
 * itflowReady() either - full pages load this before app.js, and the client
 * and guest portals never load app.js at all.
 */
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', prettyContent);
} else {
    prettyContent();
}
