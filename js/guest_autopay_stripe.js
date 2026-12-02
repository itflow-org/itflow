/*
 * Setting up autopay from an invoice's link (guest/guest_autopay.php), or
 * adding a new card in place of one running out (guest/guest_card_update.php,
 * whose form names its own address in data-checkout-url). Their name, email
 * and agreement go to guest_ajax.php (guest_autopay_checkout or
 * guest_card_update_checkout), which answers with a Checkout Session's client
 * secret; Stripe's card form
 * then takes the place of the form, and sends them on to the return address
 * once the card is added. Anything that stops it is said on the page.
 */
(function () {
    'use strict';

    var form = document.querySelector('form[data-autopay-form]');
    if (!form) {
        return;
    }
    var holder = document.querySelector('[data-autopay-checkout]');
    var errorBox = form.querySelector('[data-autopay-error]');
    var submit = form.querySelector('[data-autopay-submit]');
    var started = false;

    function show(el, on) {
        if (el) {
            el.hidden = !on;
        }
    }

    function busy(on) {
        submit.disabled = on;
        show(form.querySelector('[data-autopay-busy]'), on);
        show(form.querySelector('[data-autopay-idle]'), !on);
    }

    function fail(message) {
        errorBox.textContent = message;
        show(errorBox, true);
        busy(false);
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        show(errorBox, false);
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            if (!form.querySelector('[name="agree"]').checked) {
                fail('Tick the box to agree to autopay first.');
            }
            return;
        }
        if (started) {
            return;
        }
        if (typeof window.Stripe !== 'function') {
            show(document.querySelector('[data-autopay-unavailable]'), true);
            return;
        }
        busy(true);
        var problem = '';
        var stripe = window.Stripe(form.getAttribute('data-stripe-key'));
        stripe.initEmbeddedCheckout({
            fetchClientSecret: function () {
                return fetch(form.getAttribute('data-checkout-url') || 'guest_ajax.php?guest_autopay_checkout=1', {method: 'POST', body: new FormData(form), credentials: 'same-origin'})
                    .then(function (response) {
                        return response.json().catch(function () {
                            return {};
                        });
                    })
                    .then(function (data) {
                        if (!data.clientSecret) {
                            problem = data.error || '';
                            throw new Error(problem || 'No checkout');
                        }
                        return data.clientSecret;
                    });
            }
        }).then(function (checkout) {
            started = true;
            show(form, false);
            show(holder, true);
            checkout.mount('#autopay-checkout');
        }).catch(function () {
            fail(problem || "The card form couldn't start - try again in a minute, or get in touch.");
        });
    });
})();
