/*
 * Light or dark, for the client portal and the public help center. Loaded in
 * the page's head (not deferred), so the first paint is already the right
 * colour - and from a file, as their Content-Security-Policy turns inline
 * scripts off.
 *
 *  - Someone who picked one has it in the itflow_portal_theme cookie, which the
 *    page's header reads and draws with. Nothing to do here then.
 *  - Otherwise the page follows the device's own setting, and changes with it.
 *  - [data-portal-theme-toggle] switches to the other one. Picking the one the
 *    device is set to forgets the choice, so the page follows the device again.
 *    What the toggle says is in .itflow-theme-light-only / .itflow-theme-dark-only,
 *    shown by the page's colour (css/itflow_custom.css).
 *
 * A page with the editor on it is loaded again after a switch, as the editor
 * draws its own chrome and content in the colour it started with.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var device = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function picked() {
        var m = document.cookie.match(/(?:^|;\s*)itflow_portal_theme=(dark|light)(?:;|$)/);
        return m ? m[1] : null;
    }

    function deviceTheme() {
        return device && device.matches ? 'dark' : 'light';
    }

    function apply(theme) {
        root.setAttribute('data-bs-theme', theme);
        var meta = document.querySelector('meta[name="color-scheme"]');
        if (meta) {
            meta.setAttribute('content', theme);
        }
    }

    if (!picked()) {
        apply(deviceTheme());
    }
    if (device) {
        var follow = function () {
            if (!picked()) {
                apply(deviceTheme());
            }
        };
        if (device.addEventListener) {
            device.addEventListener('change', follow);
        } else if (device.addListener) {
            device.addListener(follow);
        }
    }

    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('[data-portal-theme-toggle]');
        if (!toggle) {
            return;
        }
        e.preventDefault();
        var theme = root.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
        document.cookie = theme === deviceTheme()
            ? 'itflow_portal_theme=; path=/; max-age=0; SameSite=Lax'
            : 'itflow_portal_theme=' + theme + '; path=/; max-age=31536000; SameSite=Lax';
        apply(theme);
        if (document.querySelector('textarea.tinymce, textarea.tinymce-document, .tox-tinymce')) {
            window.location.reload();
        }
    });
})();
