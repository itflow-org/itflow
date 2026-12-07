<?php

/*
 * Save to Files - a copy of one of a ticket's attachments in the client's Files: its name, the
 * folder (the last one picked for this client to start with), a description, and the ticket's
 * contact and assets to link it to. The ticket keeps its own. (functions/ticket_attachment_files.php)
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$attachment_id = intval($_GET['id'] ?? 0);
$attachment = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_attachment_id, ticket_attachment_name, ticket_attachment_reference_name, ticket_attachment_ticket_id
    FROM ticket_attachments WHERE ticket_attachment_id = $attachment_id LIMIT 1"));
if (!$attachment) {
    echo json_encode(['error' => 'That attachment no longer exists.']);
    exit;
}
$row = ticketForModal($attachment['ticket_attachment_ticket_id'], 2);
$ticket_id = intval($row['ticket_id']);
$client_id = intval($row['ticket_client_id']);

$refusal = ticketAttachmentSaveRefusal($attachment['ticket_attachment_name'], $client_id);
$path = ticketAttachmentPath($ticket_id, $attachment['ticket_attachment_reference_name']);
if ($refusal === '' && $path === false) {
    $refusal = "The attachment's file isn't there any more.";
}
if ($refusal !== '') {
    echo json_encode(['error' => $refusal]);
    exit;
}

$name = (string) $attachment['ticket_attachment_name'];
$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
$file_info = fileTypeInfo($extension);
$saved = ticketAttachmentSavedFiles([$attachment_id], $client_id)[$attachment_id] ?? null;
$links = ticketAttachmentLinkOptions($row);
$folder_id = folderOwnedId($_SESSION['ticket_attachment_folder'][$client_id] ?? 0, $client_id);

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-folder-plus me-2"></i>Save to Files</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="attachment_id" value="<?= $attachment_id ?>">
    <div class="modal-body">

        <div class="d-flex align-items-center gap-3 mb-3" data-save-attachment>
            <?php if (ticketAttachmentIsImage($name)) { ?>
                <img class="itflow-attachment-thumb itflow-attachment-thumb-lg" src="ticket_attachment.php?attachment_id=<?= $attachment_id ?>&amp;thumb=1" alt="">
            <?php } else { ?>
                <?= fileTypeTile($extension, 'lg') ?>
            <?php } ?>
            <div class="min-w-0">
                <div class="fw-semibold text-break"><?= escapeHtml($name) ?></div>
                <div class="small text-body-secondary"><?= escapeHtml($file_info['label']) ?> &middot; <?= formatBytes(filesize($path)) ?> &middot; into <?= escapeHtml($row['client_name']) ?>'s Files</div>
            </div>
        </div>

        <?php if ($saved) { ?>
            <div class="alert alert-info small py-2" data-save-already>
                <i class="fas fa-info-circle me-1"></i>It's in Files already, as <a href="<?= escapeHtml(ticketAttachmentFileUrl($saved)) ?>"><?= escapeHtml($saved['file_name']) ?></a> - saving it again makes another copy.
            </div>
        <?php } ?>

        <div class="mb-3">
            <label class="form-label">Name <strong class="text-danger">*</strong></label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-<?= $file_info['icon'] ?>"></i></span>
                <input type="text" class="form-control" name="file_name" placeholder="File name" maxlength="200" value="<?= escapeHtml(mb_substr($name, 0, 200)) ?>" required>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Folder</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-folder"></i></span>
                <select class="form-select select2" name="folder_id">
                    <?= folderOptionsHtml($client_id, $folder_id) ?>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Description</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-align-left"></i></span>
                <input type="text" class="form-control" name="file_description" maxlength="250" placeholder="What this is">
            </div>
        </div>

        <?php if ($links['contact'] || $links['assets']) { ?>
            <div class="mb-1">
                <label class="form-label">Link it to</label>
                <?php if ($links['contact']) { ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="contact_id" value="<?= $links['contact'][0] ?>" id="saveAttachmentContact">
                        <label class="form-check-label" for="saveAttachmentContact"><i class="fas fa-fw fa-user text-body-secondary me-1"></i><?= escapeHtml($links['contact'][1]) ?></label>
                    </div>
                <?php } ?>
                <?php foreach ($links['assets'] as [$link_asset_id, $link_asset_name]) { ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="asset_ids[]" value="<?= $link_asset_id ?>" id="saveAttachmentAsset<?= $link_asset_id ?>">
                        <label class="form-check-label" for="saveAttachmentAsset<?= $link_asset_id ?>"><i class="fas fa-fw fa-desktop text-body-secondary me-1"></i><?= escapeHtml($link_asset_name) ?></label>
                    </div>
                <?php } ?>
            </div>
        <?php } ?>

        <div class="small text-body-secondary mt-3">
            <i class="fas fa-info-circle me-1"></i>A copy goes in Files - the ticket keeps its own.
        </div>

    </div>
    <div class="modal-footer">
        <button type="submit" name="save_ticket_attachment_file" class="btn btn-primary fw-bold"><i class="fas fa-folder-plus me-2"></i>Save to Files</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
