/**
 * Re-run <script> elements that arrived via innerHTML, strictly in order.
 *
 * External scripts are awaited before the next one starts; inline scripts run
 * synchronously. Order matters because a modal's own script is emitted before
 * modal_footer.php's http.js / autocomplete.js / app.js, and depends on them.
 */
function runScriptsInOrder(scripts) {
    return scripts.reduce(function (chain, old) {
        return chain.then(function () {
            return new Promise(function (resolve) {
                const s = document.createElement('script');
                for (const attr of old.attributes) {
                    s.setAttribute(attr.name, attr.value);
                }
                if (old.src) {
                    s.async = false;
                    s.onload = resolve;
                    s.onerror = function () {
                        console.error('ajax-modal: failed to load', old.src);
                        resolve();
                    };
                    old.replaceWith(s);
                } else {
                    s.textContent = old.textContent;
                    old.replaceWith(s);
                    resolve();
                }
            });
        });
    }, Promise.resolve());
}

// Ajax Modal Load Script
document.addEventListener('click', function (e) {
    const trigger = e.target.closest('.ajax-modal');
    if (!trigger) {
        return;
    }
    e.preventDefault();

    // Prefer data-modal-url, fallback to href
    const modalUrl = trigger.dataset.modalUrl || trigger.getAttribute('href') || '#';
    const modalSize = trigger.dataset.modalSize || 'md';
    const modalId = 'ajaxModal_' + Date.now();

    // If no usable URL, bail
    if (!modalUrl || modalUrl === '#') {
        console.warn('ajax-modal: No modal URL found on trigger:', trigger);
        return;
    }

    // Only ever our own pages: what comes back is put in the page and its scripts run, so a link in
    // an email or a document that carries this class must not fetch - and run - another site's
    let sameOrigin = false;
    try {
        sameOrigin = new URL(modalUrl, window.location.href).origin === window.location.origin;
    } catch (err) {
        sameOrigin = false;
    }
    if (!sameOrigin) {
        console.warn('ajax-modal: refused a URL on another site:', modalUrl);
        return;
    }

    const host = document.querySelector('.app-main') || document.body;

    // Show loading spinner while fetching content
    const spinner = document.createElement('div');
    spinner.id = 'modal-loading-spinner';
    spinner.className = 'text-center p-5';
    spinner.innerHTML = '<i class="fas fa-spinner fa-spin fa-2x text-body-secondary"></i>';
    host.appendChild(spinner);

    function clearSpinner() {
        const el = document.getElementById('modal-loading-spinner');
        if (el) {
            el.remove();
        }
    }

    // A bulk window's ticked rows (js/bulk_actions.js) are posted - too many for its address
    const ticked = trigger.dataset.modalPost || '';
    fetch(modalUrl, {
        method: ticked ? 'POST' : 'GET',
        headers: { 'Accept': 'application/json' },
        credentials: 'same-origin',
        body: ticked ? new URLSearchParams(ticked) : undefined
    })
        .then(function (res) {
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            return res.json();
        })
        .then(function (response) {
            clearSpinner();

            // A window that can't open says why in a window like the rest - a title (Not Available
            // unless it sends its own, as Switched Off and Not for Your Role do), the reason, and Close
            let size = modalSize;
            if (response.error) {
                const plain = document.createElement('textarea');
                plain.innerHTML = response.error;    // what was sent escaped reads as it was meant
                const text = function (value) {
                    const holder = document.createElement('div');
                    holder.textContent = value;
                    return holder.innerHTML;
                };
                response = {content:
                    '<div class="modal-header bg-dark"><h5 class="modal-title"><i class="fas fa-fw ' + text(response.icon || 'fa-info-circle') + ' me-2"></i>' + text(response.title || 'Not Available') + '</h5>' +
                    '<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>' +
                    '<div class="modal-body"><p class="mb-0">' + text(plain.value) + '</p></div>' +
                    '<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button></div>'};
                size = 'md';
            }

            const wrapper = document.createElement('div');
            wrapper.className = 'modal fade';
            wrapper.id = modalId;
            wrapper.tabIndex = -1;
            // What it was opened with, so it can load again in place (js/link_picker.js)
            wrapper.dataset.modalUrl = modalUrl;
            wrapper.innerHTML =
                '<div class="modal-dialog modal-' + size + '">' +
                    '<div class="modal-content border-dark">' +
                        response.content +
                    '</div>' +
                '</div>';
            host.appendChild(wrapper);

            // innerHTML does not execute <script> tags, so they have to be
            // re-injected. They must also run IN ORDER: a modal payload loads
            // its own script first and modal_footer.php's http.js / app.js
            // after, and the modal script depends on helpers those define.
            // A dynamically created <script src> is async by default and would
            // run in completion order instead - jQuery's .append() loaded them
            // sequentially, which is the behaviour reproduced here.
            runScriptsInOrder(Array.from(wrapper.querySelectorAll('script')))
                .then(function () {
                    bootstrap.Modal.getOrCreateInstance(wrapper).show();
                });

            wrapper.addEventListener('hidden.bs.modal', function () {
                // TinyMCE keeps its own registry of editors, and dropping the
                // modal's DOM does not take them out of it - it only purges an
                // editor whose container was itself detached, not one whose
                // whole modal went. The dead editor then made tinymce.init skip
                // the next textarea with the same id (New Ticket's #detailsInput
                // came back bare until a refresh) and tinymce.get() kept handing
                // it out. Remove them before the modal goes.
                if (window.tinymce) {
                    tinymce.get().forEach(function (editor) {
                        if (wrapper.contains(editor.getElement())) {
                            editor.remove();
                        }
                    });
                }
                wrapper.remove();
            });
        })
        .catch(function (error) {
            clearSpinner();
            if (typeof itflowToast === 'function') {
                itflowToast('That window could not be opened - try again.', 'error');
            } else {
                alert('That window could not be opened - try again.');
            }
            console.error('Modal AJAX Error:', error);
        });
});
