<?php

/*
 * A file's quick look - what it is, a preview where the browser can show one,
 * where it lives, who uploaded it, and everything it is linked to - opened
 * from the files list, the grid's previewer, and anywhere a linked file is
 * listed (a document, an asset, a contact).
 *
 * Readable by anyone who can open the file itself (agent/file.php asks for
 * client access, not support), changed by support write access.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_client');

$file_id = intval($_GET['id'] ?? 0);

$row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT file_id, file_name, file_description, file_reference_name, file_ext, file_size,
        file_mime_type, file_created_at, file_updated_at, file_archived_at, file_folder_id, file_client_id, user_name
    FROM files LEFT JOIN users ON file_created_by = user_id
    WHERE file_id = $file_id LIMIT 1"));
if (!$row) {
    echo json_encode(['error' => 'That file no longer exists.']);
    exit;
}

$client_id = intval($row['file_client_id']);
enforceClientAccess();

$can_edit = lookupUserPermission('module_support') >= 2;
$file_name = escapeHtml($row['file_name']);
$file_archived = !empty($row['file_archived_at']);
$file_info = fileTypeInfo($row['file_ext']);
$file_mime = $row['file_mime_type'];

$file_is_markdown = in_array(strtolower((string) $row['file_ext']), markdownUploadExtensions(), true);

// What the preview can show - the same rule agent/file.php serves inline by; a .md as it reads
if ($file_is_markdown && strpos((string) $file_mime, 'text/') === 0) {
    $preview_kind = 'markdown';
} elseif (!in_array($file_mime, getInlineViewableMimeTypes(), true)) {
    $preview_kind = '';
} elseif ($file_mime === 'application/pdf') {
    $preview_kind = 'pdf';
} elseif ($file_mime === 'text/plain' || $file_mime === 'application/json') {
    $preview_kind = 'text';
} else {
    $preview_kind = 'image';
}

$folder_tree = folderTree($client_id);
$folder_id = isset($folder_tree[intval($row['file_folder_id'])]) ? intval($row['file_folder_id']) : 0;
$folder_label = $folder_id ? implode(' / ', array_column(folderPath($folder_tree, $folder_id), 'folder_name')) : 'Top level';

// The ticket it was saved from (Save to Files on a ticket's attachment - functions/ticket_attachment_files.php)
$from_ticket = null;
if (ticketAttachmentFilesReady()) {
    // The attachment's ticket now - a merge or split takes it along - or the one it was saved from
    $from_ticket = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject FROM files
        LEFT JOIN ticket_attachments ON ticket_attachment_id = file_ticket_attachment_id AND file_ticket_attachment_id > 0
        JOIN tickets ON ticket_id = COALESCE(ticket_attachment_ticket_id, file_ticket_id) AND ticket_client_id = file_client_id
        WHERE file_id = $file_id AND file_ticket_id > 0 LIMIT 1"));
}

$share = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT item_recipient, item_expire_at FROM shared_items
    WHERE item_client_id = $client_id AND item_type = 'File' AND item_related_id = $file_id AND " . shareOpenSql() . "
    ORDER BY item_expire_at DESC LIMIT 1"));

ob_start();

?>

<div class="modal-header bg-dark" data-bs-theme="dark">
    <div class="d-flex align-items-center gap-3 min-w-0">
        <?= fileTypeTile($row['file_ext'], 'lg') ?>
        <div class="min-w-0">
            <h5 class="modal-title d-flex flex-wrap align-items-center column-gap-2">
                <span class="fw-semibold text-break"><?= $file_name ?></span>
                <?php if ($file_archived) { ?><span class="badge rounded-pill text-bg-secondary fw-normal fs-6">Archived</span><?php } ?>
            </h5>
            <div class="small text-body-secondary mt-1"><?= escapeHtml($file_info['label']) ?> &middot; <?= formatBytes(intval($row['file_size'])) ?></div>
        </div>
    </div>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<div class="modal-body">

    <!-- Preview -->
    <div class="itflow-file-preview mb-3">
        <?php if ($preview_kind === 'image') { ?>
            <a href="file.php?file_id=<?= $file_id ?>&action=view" target="_blank" rel="noopener" title="Open full size"><img src="file.php?file_id=<?= $file_id ?>&thumb=1" alt="<?= $file_name ?>"></a>
        <?php } elseif ($preview_kind === 'pdf') { ?>
            <iframe src="file.php?file_id=<?= $file_id ?>&action=view#view=FitH" title="<?= $file_name ?>"></iframe>
        <?php } elseif ($preview_kind === 'markdown') { ?>
            <?php /* markdownToHtml() output - purified, as the document page renders */ ?>
            <div class="itflow-file-preview-markdown prettyContent"><?= fileMarkdownPreviewHtml($file_id) ?: '<p class="text-body-secondary mb-0">There is nothing in this file.</p>' ?></div>
        <?php } elseif ($preview_kind === 'text') { ?>
            <pre><?= escapeHtml(getFileTextExcerpt($client_id, $row['file_reference_name'], 2000)) ?></pre>
        <?php } else { ?>
            <div class="itflow-asset-empty py-4">
                <?= fileTypeTile($row['file_ext'], 'lg') ?>
                <div class="mt-2">No preview for this kind of file - download it to open it.</div>
            </div>
        <?php } ?>
    </div>

    <!-- At a glance -->
    <div class="row g-2 itflow-asset-glance">
        <div class="col-sm-6">
            <div class="itflow-glance-item" title="Folder">
                <i class="fas fa-fw fa-folder"></i>
                <a class="text-truncate" href="files.php?client_id=<?= $client_id ?>&folder_id=<?= $folder_id ?>"><?= escapeHtml($folder_label) ?></a>
            </div>
            <div class="itflow-glance-item" title="Uploaded">
                <i class="fas fa-fw fa-cloud-upload-alt"></i>
                <span><span title="<?= formatDateTime($row['file_created_at']) ?>"><?= timeAgo($row['file_created_at']) ?></span><?php if ($row['user_name']) { ?> <span class="text-body-secondary">by <?= escapeHtml($row['user_name']) ?></span><?php } ?></span>
            </div>
            <?php if ($from_ticket) { ?>
                <div class="itflow-glance-item" title="Saved from a ticket's attachments" data-file-from-ticket>
                    <i class="fas fa-fw fa-life-ring"></i>
                    <span class="text-truncate">From
                        <?php if (lookupUserPermission('module_support') >= 1) { ?>
                            <a href="ticket.php?client_id=<?= $client_id ?>&amp;ticket_id=<?= intval($from_ticket['ticket_id']) ?>"><?= escapeHtml(ticketReference($from_ticket)) ?></a>
                        <?php } else { ?>
                            <?= escapeHtml(ticketReference($from_ticket)) ?>
                        <?php } ?>
                        <span class="text-body-secondary"><?= escapeHtml($from_ticket['ticket_subject']) ?></span>
                    </span>
                </div>
            <?php } ?>
        </div>
        <div class="col-sm-6">
            <?php if ($row['file_description']) { ?>
                <div class="itflow-glance-item" title="Description">
                    <i class="fas fa-fw fa-align-left"></i>
                    <span><?= escapeHtml($row['file_description']) ?></span>
                </div>
            <?php } ?>
            <?php if ($share) { ?>
                <div class="itflow-glance-item" title="Shared">
                    <i class="fas fa-fw fa-link"></i>
                    <span>Shared<?= $share['item_recipient'] ? ' with ' . escapeHtml($share['item_recipient']) : '' ?> <span class="text-body-secondary">&middot; link expires <span title="<?= formatDateTime($share['item_expire_at']) ?>"><?= timeAgo($share['item_expire_at']) ?></span></span></span>
                </div>
            <?php } ?>
        </div>
    </div>

    <!-- What it is linked to -->
    <div class="mt-3">
        <div class="small fw-semibold text-uppercase text-body-secondary mb-2">Linked</div>
        <?= linkGroupsHtml('file', $file_id, $client_id, $file_archived) ?>
    </div>

    <!-- Its history, from the audit log -->
    <?= auditLogHistorySection(auditLogHistory('File', $file_id, 10), ['client_id' => $client_id]) ?>

</div>

<div class="modal-footer">
    <a class="btn btn-primary fw-bold" href="file.php?file_id=<?= $file_id ?>"><i class="fas fa-download me-2"></i>Download</a>
    <?php if (!$file_archived && shareCanMake('File')) { ?>
        <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/share/share_add.php?type=File&amp;id=<?= $file_id ?>"><i class="fas fa-share-alt me-2"></i>Share</button>
    <?php } ?>
    <?php if ($can_edit && !$file_archived) { ?>
        <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/file/file_rename.php?id=<?= $file_id ?>"><i class="fas fa-pen me-2"></i>Rename</button>
        <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/file/file_move.php?file_ids[]=<?= $file_id ?>"><i class="fas fa-folder-open me-2"></i>Move</button>
        <?php if ($file_is_markdown && documentMarkdownReady()) { ?>
            <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/file/file_make_document.php?id=<?= $file_id ?>"><i class="fab fa-markdown me-2"></i>Make It a Document</button>
        <?php } ?>
    <?php } ?>
    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button>
</div>

<?php
require_once '../../../includes/modal_footer.php';
