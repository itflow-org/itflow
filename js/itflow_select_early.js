/*
 * ITFlow select, before it runs - loaded in the <head>, ahead of everything on the page.
 *
 * js/itflow_select.js draws every <select class="select2">, but it loads at the end of the page,
 * so the browser first paints the plain <select> it has read so far. A "nothing" choice written
 * "- Anyone -" showed with its dashes for that moment, then as "Anyone" once the picker drew it.
 * This takes the dashes off those labels as the page is read, before anything is painted, and
 * marks the option (data-none="1") so the picker still knows it is the "nothing" choice. Its
 * quieter colour comes from css/itflow_custom.css. It stops once the page has been read - a
 * select added later is drawn by the picker straight away, so it never shows the dashes.
 *
 * Each time the parser has added to the page it looks only at the options read since its last look -
 * going through every change the parser made, one by one, cost a page with long lists (company
 * settings has 1,200 options) a noticeable moment on a slow PC.
 *
 * A file rather than an inline script: the client portal's pages allow no inline scripts.
 */
(function () {
    'use strict';

    var NONE_LABEL = /^\s*-\s*(.*?)\s*-\s*$/;
    var options = document.getElementsByTagName('option');
    var seen = 0;

    function tidy(option) {
        if (!option || option.tagName !== 'OPTION' || option.dataset.none === '1' || option.hasAttribute('label')) {
            return;
        }
        var select = option.closest('select');
        if (!select || !select.classList.contains('select2')) {
            return;
        }
        var none = NONE_LABEL.exec(option.textContent || '');
        if (none && none[1] !== '') {
            option.dataset.none = '1';
            option.textContent = none[1];
        }
    }

    // As the parser adds to the page: the options read since the last look, and the last of them again,
    // as the rest of its text may still be on its way
    var watcher = new MutationObserver(function () {
        for (; seen < options.length; seen++) {
            tidy(options[seen]);
        }
        seen = Math.max(0, options.length - 1);
    });
    watcher.observe(document.documentElement, { childList: true, subtree: true, characterData: true });

    // Once the page has been read: one last look, then stop
    document.addEventListener('DOMContentLoaded', function () {
        watcher.disconnect();
        document.querySelectorAll('select.select2 option').forEach(tidy);
    });
})();
