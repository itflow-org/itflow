<?php
/*
 * The ticket page's picture previewer - a picture attached to the ticket or a reply, full size,
 * with the arrows paging through the ticket's pictures in the order the page lists them. Driven
 * by agent/js/ticket_attachment_preview.js from each attachment's data-preview-* attributes
 * (ticketAttachmentRowHtml(), functions/ticket_attachment_files.php). Laid out like the Files
 * previewer (agent/modals/file/file_view.php).
 */
?>
<div class="modal" id="ticketAttachmentPreview" tabindex="-1" aria-labelledby="ticketAttachmentPreviewTitle">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content bg-dark text-white" data-bs-theme="dark">
            <div class="modal-header">
                <div class="min-w-0">
                    <h6 class="modal-title text-truncate" id="ticketAttachmentPreviewTitle" data-preview-title></h6>
                    <div class="small text-body-secondary" data-preview-meta></div>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="position-relative text-center">
                <button type="button" class="btn btn-dark position-absolute top-50 start-0 translate-middle-y ms-2 itflow-preview-nav" title="Previous (left arrow)" data-preview-step="-1">
                    <i class="fas fa-chevron-left"></i>
                </button>

                <img class="img-fluid my-3" alt="" style="max-height: 75vh;" data-preview-image>

                <div class="my-5 d-none" data-preview-fallback>
                    <i class="fas fa-file-image fa-4x text-secondary"></i>
                    <p class="mt-3 mb-0">This picture can't be shown here - download it to open it.</p>
                </div>

                <button type="button" class="btn btn-dark position-absolute top-50 end-0 translate-middle-y me-2 itflow-preview-nav" title="Next (right arrow)" data-preview-step="1">
                    <i class="fas fa-chevron-right"></i>
                </button>
            </div>

            <div class="modal-footer">
                <span class="text-body-secondary small me-auto" data-preview-position></span>
                <button type="button" class="btn btn-outline-light d-none" data-preview-save-button><i class="fas fa-fw fa-folder-plus me-2"></i>Save to Files</button>
                <button type="button" class="btn btn-outline-success d-none" data-preview-saved-button><i class="fas fa-fw fa-check me-2"></i>In Files</button>
                <a class="btn btn-outline-light" href="#" target="_blank" rel="noopener" data-preview-open><i class="fas fa-fw fa-external-link-alt me-2"></i>Open</a>
                <a class="btn btn-primary" href="#" data-preview-download><i class="fas fa-fw fa-download me-2"></i>Download</a>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-fw fa-times me-2"></i>Close</button>
            </div>
        </div>
    </div>
</div>
