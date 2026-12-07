/*
 * The ticket page's picture previewer (agent/includes/ticket_attachment_preview.php) - a click on
 * a picture attachment's thumbnail, name or View opens it full size. The arrows, or the left and
 * right keys, go through the ticket's pictures in the order the page lists them. Save to Files and
 * In Files close it first, then open their own window, so the two never stack.
 */
(function () {
    if (window.itflowTicketAttachmentPreview) {
        return;
    }
    window.itflowTicketAttachmentPreview = true;

    var modal = document.getElementById('ticketAttachmentPreview');
    if (!modal) {
        return;
    }
    var image = modal.querySelector('[data-preview-image]');
    var fallback = modal.querySelector('[data-preview-fallback]');
    var items = [];
    var current = 0;

    function part(name) {
        return modal.querySelector('[data-preview-' + name + ']');
    }

    // The pictures as the page lists them now - one for each attachment
    function collect() {
        return Array.prototype.filter.call(document.querySelectorAll('[data-ticket-attachment][data-preview-name]'), function (row) {
            return !row.closest('#ticketAttachmentPreview');
        }).map(function (row) {
            var id = row.dataset.ticketAttachment;
            return {
                id: id,
                name: row.dataset.previewName,
                meta: row.dataset.previewMeta || '',
                save: row.dataset.previewSave || '',
                saved: row.dataset.previewSaved || '',
                savedName: row.dataset.previewSavedName || '',
                view: 'ticket_attachment.php?attachment_id=' + encodeURIComponent(id) + '&action=view',
                download: 'ticket_attachment.php?attachment_id=' + encodeURIComponent(id)
            };
        });
    }

    function draw() {
        var item = items[current];
        part('title').textContent = item.name;
        part('meta').textContent = item.meta;
        part('position').textContent = items.length > 1 ? (current + 1) + ' of ' + items.length : '';
        part('open').href = item.view;
        part('download').href = item.download;

        var save = part('save-button'), saved = part('saved-button');
        save.classList.toggle('d-none', !item.save || !!item.saved);
        save.dataset.modalUrl = item.save;
        saved.classList.toggle('d-none', !item.saved);
        saved.dataset.modalUrl = item.saved;
        saved.title = item.saved ? 'In Files as ' + item.savedName : '';

        fallback.classList.add('d-none');
        image.classList.remove('d-none');
        image.alt = item.name;
        image.src = item.view;

        modal.querySelectorAll('[data-preview-step]').forEach(function (button) {
            button.classList.toggle('d-none', items.length < 2);
        });
    }

    function step(by) {
        current = (current + by + items.length) % items.length;
        draw();
    }

    // Not a picture the browser can show after all - say so, and offer the download
    image.addEventListener('error', function () {
        if (image.getAttribute('src')) {
            image.classList.add('d-none');
            fallback.classList.remove('d-none');
        }
    });

    document.addEventListener('click', function (e) {
        var trigger = e.target.closest ? e.target.closest('[data-attachment-preview]') : null;
        if (!trigger || e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
            return; // a new tab still gets the picture itself
        }
        e.preventDefault();
        items = collect();
        current = Math.max(0, items.findIndex(function (item) {
            return item.id === trigger.dataset.attachmentPreview;
        }));
        if (!items.length) {
            return;
        }
        draw();
        bootstrap.Modal.getOrCreateInstance(modal).show();
    });

    modal.querySelectorAll('[data-preview-step]').forEach(function (button) {
        button.addEventListener('click', function () {
            step(parseInt(button.dataset.previewStep, 10));
        });
    });

    document.addEventListener('keydown', function (e) {
        if (!modal.classList.contains('show') || items.length < 2) {
            return;
        }
        if (e.key === 'ArrowRight') {
            step(1);
        } else if (e.key === 'ArrowLeft') {
            step(-1);
        }
    });

    // Close, then open Save to Files or the file's quick look
    function thenOpen(url, size) {
        modal.addEventListener('hidden.bs.modal', function open() {
            modal.removeEventListener('hidden.bs.modal', open);
            var link = document.createElement('a');
            link.className = 'ajax-modal d-none';
            link.href = '#';
            link.dataset.modalUrl = url;
            if (size) {
                link.dataset.modalSize = size;
            }
            document.body.appendChild(link);
            link.click();
            link.remove();
        });
        bootstrap.Modal.getInstance(modal).hide();
    }
    part('save-button').addEventListener('click', function () {
        thenOpen(this.dataset.modalUrl, '');
    });
    part('saved-button').addEventListener('click', function () {
        thenOpen(this.dataset.modalUrl, 'lg');
    });

    // Let go of a big picture once it's closed
    modal.addEventListener('hidden.bs.modal', function () {
        image.removeAttribute('src');
    });
})();
