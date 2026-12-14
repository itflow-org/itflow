<?php

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_sales');

// Pre-filled from the quotes page's current filters. Everything here is editable -
// the export runs whatever this form posts, not whatever the page happened to show.
$client_id = intval($_GET['client_id'] ?? 0);
if ($client_id) {
    enforceClientAccess();
}

// Search Filter
$q_filter = $_GET['q'] ?? '';

// Category Filter
$category_filter = intval($_GET['category'] ?? 0);

// Date Filter - the all-time sentinels from filter_header.php leave the fields blank
$date_from_filter = (!empty($_GET['dtf']) && $_GET['dtf'] !== '1970-01-01') ? escapeHtml($_GET['dtf']) : '';
$date_to_filter = (!empty($_GET['dtt']) && $_GET['dtt'] !== '2099-12-31') ? escapeHtml($_GET['dtt']) : '';

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-download me-2"></i>Export Quotes</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<?php exportTabsNav(); ?>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="client_id" value="<?= $client_id ?>">

    <div class="modal-body">

        <?php exportTabsFiltersOpen(); ?>

        <div class="mb-3">
            <label class="form-label">Search</label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-search"></i></span>
                <input type="text" class="form-control" name="q" value="<?= stripslashes(escapeHtml($q_filter)) ?>" placeholder="Number, scope, client, amount">
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Category</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                <select class="form-select select2" name="category">
                    <option value="">- Any category -</option>
                    <?= categoryFilterOptionsHtml('Income', $category_filter, "SELECT DISTINCT quote_category_id FROM quotes") ?>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Dated from</label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-calendar"></i></span>
                <input type="date" class="form-control" name="dtf" value="<?= $date_from_filter ?>" max="2999-12-31">
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Dated to</label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-calendar"></i></span>
                <input type="date" class="form-control" name="dtt" value="<?= $date_to_filter ?>" max="2999-12-31">
            </div>
        </div>

        <?php exportTabsColumns('quotes'); ?>

    </div>
    <div class="modal-footer">
        <?php renderExportButtons('export_quotes'); ?>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
