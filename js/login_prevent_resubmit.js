// Reloading the sign-in page asks for it afresh instead of sending the last form again
if (window.history.replaceState) {
    window.history.replaceState(null, null, window.location.href);
}

// Each form on the sign-in page goes once. The code boxes send the code on its sixth digit, so Enter
// pressed out of habit - or a password manager or phone keyboard submitting too, or a double click -
// sent it a second time before the first answer was back, and that copy came back "expired"
// (signInMovedSession() in functions/sign_in.php). Free again when the page comes back from the
// browser's history, or after a while in case the first was stopped
(function () {
    'use strict';

    document.addEventListener('submit', function (e) {
        if (e.target.dataset.sending) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

    window.addEventListener('submit', function (e) {
        const form = e.target;
        if (e.defaultPrevented || !(form instanceof HTMLFormElement)) {
            return;
        }
        form.dataset.sending = '1';
        setTimeout(function () {
            delete form.dataset.sending;
        }, 10000);
    });

    window.addEventListener('pageshow', function (e) {
        if (e.persisted) {
            document.querySelectorAll('form[data-sending]').forEach(function (form) {
                delete form.dataset.sending;
            });
        }
    });
})();
