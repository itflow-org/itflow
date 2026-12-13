<?php

/*
 * Move - a file or a document from its own menu or quick look, or the ticked
 * ones from Bulk Action (js/bulk_actions.js adds them to this window's URL):
 * ?file_ids[]= and ?document_ids[]=, all to one of the client's folders. Posts
 * bulk_move_files (agent/post/file.php), as dragging onto a folder does.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$file_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['file_ids'] ?? [])))));
$document_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['document_ids'] ?? [])))));
$total = count($file_ids) + count($document_ids);

if (!$total) {
    echo json_encode(['error' => 'Tick the files or documents to move first.']);
    exit;
}

// The client and the folder they are in - from the list, or from the one item moved
$one = null;
if ($total === 1) {
    $one = $file_ids
        ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT file_name AS name, file_client_id AS client_id, file_folder_id AS folder_id FROM files WHERE file_id = " . $file_ids[0]))
        : mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT document_name AS name, document_client_id AS client_id, document_folder_id AS folder_id FROM documents WHERE document_id = " . $document_ids[0]));
    if (!$one) {
        echo json_encode(['error' => 'That ' . ($file_ids ? 'file' : 'document') . ' no longer exists.']);
        exit;
    }
}
$client_id = $one ? intval($one['client_id']) : intval($_GET['client_id'] ?? 0);
enforceClientAccess();

$current_folder_id = folderOwnedId($one ? $one['folder_id'] : ($_GET['current_folder_id'] ?? 0), $client_id);

$summary = $one ? escapeHtml($one['name']) : implode(' and ', array_filter([
    $document_ids ? count($document_ids) . ' document' . (count($document_ids) === 1 ? '' : 's') : '',
    $file_ids ? count($file_ids) . ' file' . (count($file_ids) === 1 ? '' : 's') : '',
]));

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-folder-open me-2"></i>Move <span class="fw-normal text-white-50 ms-1"><?= $summary ?><?= $one ? '' : ' ticked' ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($file_ids as $id) { ?>
        <input type="hidden" name="file_ids[]" value="<?= $id ?>">
    <?php } ?>
    <?php foreach ($document_ids as $id) { ?>
        <input type="hidden" name="document_ids[]" value="<?= $id ?>">
    <?php } ?>

    <div class="modal-body">
        <label class="form-label">To folder</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-folder"></i></span>
            <select class="form-select select2" name="bulk_folder_id">
                <?= folderOptionsHtml($client_id, $current_folder_id) ?>
            </select>
        </div>
    </div>

    <div class="modal-footer">
        <button type="submit" name="bulk_move_files" class="btn btn-primary fw-bold"><i class="fas fa-folder-open me-2"></i>Move</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
