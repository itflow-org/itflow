// bulk_actions.js
// Shared bulk helper: selection count, and the ticked rows handed to a bulk window

// --- Helpers ---
function getBulkCheckboxes() {
    // Always query fresh in case rows are re-rendered
    return Array.from(document.querySelectorAll('input[type="checkbox"].bulk-select'));
}

function getSelectedCount() {
    return getBulkCheckboxes().filter(cb => cb.checked).length;
}

function updateSelectedCount() {
    const count = getSelectedCount();

    const selectedCountEl = document.getElementById('selectedCount');
    if (selectedCountEl) {
        selectedCountEl.textContent = count;
    }

    const bulkBtn = document.getElementById('bulkActionButton');
    if (bulkBtn) {
        bulkBtn.hidden = count === 0;
    }
}

// --- Select All Handling ---
function checkAll(source) {
    getBulkCheckboxes().forEach(cb => {
        cb.checked = source.checked;
    });
    updateSelectedCount();
}

// --- Wire up once DOM is ready ---
document.addEventListener('DOMContentLoaded', function () {

    // Initialize count
    updateSelectedCount();

    // Wire select-all checkbox if present
    const selectAllCheckbox = document.getElementById('selectAllCheckbox');
    if (selectAllCheckbox) {
        selectAllCheckbox.addEventListener('click', function () {
            checkAll(this);
        });
    }

    // Per-row checkbox handling. Shift-click ticks (or unticks) every box between this one and the
    // last one clicked, as the clicked one now is.
    let lastClicked = null;
    document.addEventListener('click', function (e) {
        const cb = e.target.closest('input[type="checkbox"].bulk-select');
        if (!cb) return;
        if (e.shiftKey && lastClicked && lastClicked !== cb && lastClicked.isConnected && lastClicked.form === cb.form) {
            const boxes = getBulkCheckboxes().filter(box => box.form === cb.form);
            const from = boxes.indexOf(lastClicked);
            const to = boxes.indexOf(cb);
            if (from !== -1 && to !== -1) {
                boxes.slice(Math.min(from, to), Math.max(from, to) + 1).forEach(box => {
                    if (box.checked !== cb.checked) {
                        box.checked = cb.checked;
                        box.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
                // Shift-click also selects the text between the two clicks
                const selection = window.getSelection ? window.getSelection() : null;
                if (selection) {
                    selection.removeAllRanges();
                }
            }
        }
        lastClicked = cb;
        updateSelectedCount();
    });

    // A bulk window - any element with data-bulk="true" (an ajax-modal): the ticked boxes go with it as
    // each one's name=value (file_ids[]=12, client_ids[]=3...), for js/ajax_modal.js to post - in the
    // window's address a few hundred passed the 8 KB a web server takes, and the window didn't open.
    // Captured, so it is set before the window is opened.
    document.addEventListener('click', function (e) {
        const trigger = e.target.closest('[data-bulk="true"]');
        if (!trigger) return;

        const ticked = new URLSearchParams();
        getBulkCheckboxes().forEach(cb => {
            if (cb.checked && cb.name) {
                ticked.append(cb.name, cb.value);
            }
        });
        trigger.dataset.modalPost = ticked.toString();
    }, true);
});

// An Edit window's Clear switch (functions/bulk_edit.php): while it is on, the box
// beside it is emptied and greyed - the field is emptied on each one ticked
document.addEventListener('change', function (e) {
    const clear = e.target.closest('[data-bulk-clear]');
    if (!clear) return;
    const group = clear.closest('.input-group');
    const box = group ? group.querySelector('[data-bulk-clear-box]') : null;
    if (!box) return;
    box.disabled = clear.checked;
    if (clear.checked) {
        box.value = '';
    }
});
