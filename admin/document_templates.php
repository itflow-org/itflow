<?php

/*
 * Admin > Document Templates - documents ready to start a client's from: a
 * runbook, a build sheet, a plan. Each row shows what it is for, how many
 * documents have been made from it and for how many clients, when it was
 * last used and last changed. A template can be changed, copied as the start
 * of another, archived - not offered for new documents, while the documents
 * made from it stay - or deleted. One that every client, or the clients with
 * a tag, should have shows how many of them do, and one whose documents are
 * reviewed shows how many are due; Required, beside the search, lists those
 * it is required of, and the Archived button the archived ones. They can be
 * exported to a file and imported from one, and the report shows how they are
 * used. The work is in functions/document_template.php; the handlers are
 * admin/post/document_template.php.
 */

// Default Column Sortby Filter
$sort = "document_template_name";
$order = "ASC";

require_once "includes/inc_all_admin.php";

// All of them, or 'required' - the ones someone should have - in the archive state shown: archived ones
// by the Archived button (?archived=1; ?show=archived, from before, is the same)
$show_archived = !empty($_GET['archived']) || ($_GET['show'] ?? '') === 'archived';
$show = ($_GET['show'] ?? '') === 'required' ? 'required' : '';
$archived_where = 'document_template_archived_at IS ' . ($show_archived ? 'NOT NULL' : 'NULL');
$show_where = $archived_where . ($show === 'required' ? ' AND document_template_required > 0' : '');

// Only these sort - an unknown column would take the page down
$sortable_columns = [
    'document_template_name' => "document_template_name $order",
    'used_count' => "used_count $order, document_template_name ASC",
    'last_used' => "last_used IS NULL, last_used $order, document_template_name ASC",
    'changed_at' => "changed_at $order, document_template_name ASC",
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'document_template_name';
}

$search = "(document_template_name LIKE '%$q%' OR document_template_description LIKE '%$q%' OR document_template_content LIKE '%$q%')";

// Its use is the documents made from it that are not archived - as documentTemplateUsage() counts them
$sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS document_templates.document_template_id, document_template_name, document_template_description, document_template_content,
        document_template_required, document_template_review_months, document_template_created_at, document_template_updated_at, document_template_archived_at, COALESCE(document_template_updated_at, document_template_created_at) AS changed_at,
        COALESCE(updater.user_name, creator.user_name) AS changed_by,
        COALESCE(used.used_count, 0) AS used_count, COALESCE(used.client_count, 0) AS client_count, used.last_used
    FROM document_templates
    LEFT JOIN users creator ON creator.user_id = document_template_created_by AND document_template_created_by > 0
    LEFT JOIN users updater ON updater.user_id = document_template_updated_by AND document_template_updated_by > 0
    LEFT JOIN (
        SELECT document_template_id AS used_template_id, COUNT(*) AS used_count, COUNT(DISTINCT document_client_id) AS client_count, MAX(document_created_at) AS last_used
        FROM documents WHERE document_template_id > 0 AND document_archived_at IS NULL GROUP BY document_template_id
    ) used ON used.used_template_id = document_templates.document_template_id
    WHERE $search AND $show_where
    ORDER BY {$sortable_columns[$sort]}, document_templates.document_template_id ASC
    LIMIT $record_from, $record_to");

$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));

$rows = [];
while ($row = mysqli_fetch_assoc($sql)) {
    $rows[intval($row['document_template_id'])] = $row;
}

// Who should have them and how many do, and the documents due a review - for the ones on show
$required_tags = documentTemplateRequiredTags(array_keys($rows));
$due_counts = documentTemplateDueCounts(array_keys($rows));
$coverage = [];
foreach ($rows as $template_id => $row) {
    if (intval($row['document_template_required']) && !$row['document_template_archived_at']) {
        $coverage[$template_id] = documentTemplateCoverage($template_id, $row['document_template_required'], array_keys($required_tags[$template_id]));
    }
}

$counts = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(SUM($archived_where), 0), COALESCE(SUM($archived_where AND document_template_required > 0), 0)
    FROM document_templates WHERE $search"));

// Each view's link - the search, view and archive state kept unless changed
$view_url = function (array $changes) use ($show, $show_archived) {
    return '?' . http_build_query(array_filter($changes + ['q' => $_GET['q'] ?? '', 'show' => $show, 'archived' => $show_archived ? 1 : '']));
};

$add_url = 'modals/document_template/document_template_add.php';
$csrf = $_SESSION['csrf_token'];

?>

<?= adminNavGroupTabsHtml('templates') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-file-alt me-2"></i>Document Templates</h3>
        <div class="card-tools">
            <div class="btn-group">
                <button type="button" class="btn btn-primary ajax-modal" data-modal-size="xl" data-modal-url="<?= $add_url ?>"><i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New Document Template</span></button>
                <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-label="More actions"></button>
                <div class="dropdown-menu dropdown-menu-end">
                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/document_template/document_template_import.php">
                        <i class="fas fa-fw fa-upload text-secondary me-2"></i>Import
                    </a>
                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/document_template/document_template_export.php">
                        <i class="fas fa-fw fa-download text-secondary me-2"></i>Export
                    </a>
                    <div class="dropdown-divider"></div>
                    <a class="dropdown-item" href="/agent/reports/document_templates.php">
                        <i class="fas fa-fw fa-chart-bar text-secondary me-2"></i>How They Are Used
                    </a>
                    <a class="dropdown-item" href="starter_content.php">
                        <i class="fas fa-fw fa-seedling text-secondary me-2"></i>Starter Document Templates
                    </a>
                </div>
            </div>
        </div>
    </div>
    <div class="card-header py-3">
        <form autocomplete="off">
            <?php if ($show !== '') { ?><input type="hidden" name="show" value="<?= $show ?>"><?php } ?>
            <?php if ($show_archived) { ?><input type="hidden" name="archived" value="1"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(escapeHtml($q)); } ?>" placeholder="Search document templates..." title="Name, summary or what it says">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <div class="col-lg-8 col-md-6">
                    <div class="d-flex justify-content-end gap-2">
                        <!-- All, or the required ones - in the archive state being shown -->
                        <div class="btn-group text-nowrap" role="group" aria-label="All or required">
                            <a href="<?= escapeHtml($view_url(['show' => ''])) ?>" class="btn <?= $show === '' ? 'btn-dark' : 'btn-outline-dark' ?>" title="All of them">
                                <i class="fas fa-fw fa-file-alt"></i><span class="d-none d-sm-inline ms-1">All</span>
                                <span class="badge rounded-pill <?= $show === '' ? 'bg-white' : 'bg-secondary' ?> bg-opacity-25 text-reset ms-1"><?= number_format(intval($counts[0])) ?></span>
                            </a>
                            <a href="<?= escapeHtml($view_url(['show' => 'required'])) ?>" class="btn <?= $show === 'required' ? 'btn-dark' : 'btn-outline-dark' ?>" title="Every client, or the clients with a tag, should have one">
                                <i class="fas fa-fw fa-clipboard-check"></i><span class="d-none d-sm-inline ms-1">Required</span>
                                <span class="badge rounded-pill <?= $show === 'required' ? 'bg-white' : 'bg-secondary' ?> bg-opacity-25 text-reset ms-1"><?= number_format(intval($counts[1])) ?></span>
                            </a>
                        </div>
                        <a href="<?= escapeHtml($view_url(['archived' => $show_archived ? '' : 1])) ?>" class="btn <?= $show_archived ? 'btn-dark' : 'btn-outline-dark' ?>" title="<?= $show_archived ? 'Back to active document templates' : 'Show archived document templates' ?>">
                            <i class="fas fa-fw fa-archive"></i><span class="d-lg-none ms-2">Archived</span>
                        </a>
                    </div>
                </div>
            </div>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light text-nowrap <?php if ($num_rows[0] == 0) { echo "d-none"; } ?>">
            <tr>
                <th class="ps-3"><?= sortLink('document_template_name', 'Template') ?></th>
                <th class="d-none d-md-table-cell"><?= sortLink('used_count', 'Used') ?></th>
                <th class="d-none d-md-table-cell"><?= sortLink('last_used', 'Last used') ?></th>
                <th class="d-none d-lg-table-cell"><?= sortLink('changed_at', 'Changed') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $template_id => $row) {
                $name = escapeHtml($row['document_template_name']);
                $used_count = intval($row['used_count']);
                $client_count = intval($row['client_count']);
                $summary = trim((string) $row['document_template_description']) !== '' ? $row['document_template_description'] : documentTemplatePreview($row['document_template_content'], 140);
                $used_text = $used_count . ' document' . ($used_count === 1 ? '' : 's') . ($client_count > 1 ? ' · ' . $client_count . ' clients' : '');
                $edit_url = "modals/document_template/document_template_edit.php?id=$template_id";
                ?>
                <tr data-document-template-id="<?= $template_id ?>">
                    <td class="ps-3">
                        <div class="d-flex align-items-center gap-3">
                            <span class="itflow-asset-icon itflow-asset-tone-other d-none d-sm-inline-flex" aria-hidden="true"><i class="fas fa-fw fa-file-alt"></i></span>
                            <div class="min-w-0">
                                <a class="fw-semibold text-body" href="document_template.php?document_template_id=<?= $template_id ?>"><?= $name ?></a>
                                <?php if ($summary !== '') { ?>
                                    <div class="small text-body-secondary"><?= escapeHtml($summary) ?></div>
                                <?php } ?>
                                <?php if ($row['document_template_archived_at']) { ?>
                                    <div class="small text-body-secondary"><i class="fas fa-fw fa-archive me-1"></i>Archived <?= date('M j, Y', strtotime($row['document_template_archived_at'])) ?></div>
                                <?php } ?>
                                <?php if (isset($coverage[$template_id]) || ($row['document_template_review_months'] && !$row['document_template_archived_at'])) {
                                    $reach = $coverage[$template_id] ?? null;
                                    $due_count = $due_counts[$template_id] ?? 0;
                                    ?>
                                    <div class="d-flex flex-wrap gap-1 mt-1 itflow-document-template-reach">
                                        <?php if ($reach) { ?>
                                            <a class="badge rounded-pill fw-normal text-decoration-none <?= $reach['missing'] ? 'bg-warning-subtle text-warning-emphasis border border-warning-subtle' : 'bg-success-subtle text-success-emphasis border border-success-subtle' ?>"
                                                href="document_template.php?document_template_id=<?= $template_id ?>#documentTemplateCoverage" title="<?= escapeHtml(documentTemplateScopeText($row['document_template_required'], $required_tags[$template_id])) ?>">
                                                <i class="fas fa-clipboard-check me-1"></i><?= $reach['covered'] ?> of <?= $reach['clients'] ?> clients
                                            </a>
                                        <?php } ?>
                                        <?php if ($row['document_template_review_months'] && !$row['document_template_archived_at']) { ?>
                                            <a class="badge rounded-pill fw-normal text-decoration-none <?= $due_count ? 'bg-warning-subtle text-warning-emphasis border border-warning-subtle' : 'bg-body-tertiary text-body border' ?>"
                                                href="document_template.php?document_template_id=<?= $template_id ?>#documentTemplateCoverage" title="Reviewed <?= lcfirst(DOCUMENT_TEMPLATE_REVIEW_MONTHS[intval($row['document_template_review_months'])] ?? '') ?>">
                                                <i class="fas fa-calendar-check me-1"></i><?= $due_count ? $due_count . ' due a review' : 'Reviews up to date' ?>
                                            </a>
                                        <?php } ?>
                                    </div>
                                <?php } ?>
                                <!-- On smaller screens its use comes along under the name -->
                                <div class="d-md-none small text-body-secondary mt-1"><?= $used_count ? $used_text . ' · last <span title="' . formatDateTime($row['last_used']) . '">' . timeAgo($row['last_used']) . '</span>' : 'Not used yet' ?></div>
                            </div>
                        </div>
                    </td>
                    <td class="d-none d-md-table-cell small text-nowrap"><?= $used_count ? escapeHtml($used_text) : '<span class="text-body-secondary">Not yet</span>' ?></td>
                    <td class="d-none d-md-table-cell small text-body-secondary text-nowrap"<?= $row['last_used'] ? ' title="' . escapeHtml($row['last_used']) . '"' : '' ?>><?= $row['last_used'] ? timeAgo($row['last_used']) : '-' ?></td>
                    <td class="d-none d-lg-table-cell small text-body-secondary text-nowrap" title="<?= formatDateTime($row['changed_at']) ?>">
                        <?= timeAgo($row['changed_at']) ?>
                        <?php if ($row['changed_by'] !== null) { ?><div><?= escapeHtml($row['changed_by']) ?></div><?php } ?>
                    </td>
                    <td class="text-end">
                        <div class="dropdown dropstart">
                            <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item ajax-modal" href="#" data-modal-size="xl" data-modal-url="<?= $edit_url ?>">
                                    <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                </a>
                                <?php if (!$row['document_template_archived_at']) { ?>
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/document_template/document_template_use.php?id=<?= $template_id ?>">
                                        <i class="fas fa-fw fa-plus text-secondary me-2"></i>New Document for a Client
                                    </a>
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/document_template/document_template_use_several.php?id=<?= $template_id ?>">
                                        <i class="far fa-fw fa-copy text-secondary me-2"></i>For Several Clients
                                    </a>
                                <?php } ?>
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/document_template/document_template_required.php?id=<?= $template_id ?>">
                                    <i class="fas fa-fw fa-clipboard-check text-secondary me-2"></i>Who Should Have One
                                </a>
                                <a class="dropdown-item" href="post.php?copy_document_template=<?= $template_id ?>&csrf_token=<?= $csrf ?>" title="A new template starting from this one">
                                    <i class="far fa-fw fa-copy text-secondary me-2"></i>Copy
                                </a>
                                <div class="dropdown-divider"></div>
                                <?php if ($row['document_template_archived_at']) { ?>
                                    <a class="dropdown-item" href="post.php?restore_document_template=<?= $template_id ?>&csrf_token=<?= $csrf ?>">
                                        <i class="fas fa-fw fa-redo text-secondary me-2"></i>Restore
                                    </a>
                                <?php } else { ?>
                                    <a class="dropdown-item text-danger" href="post.php?archive_document_template=<?= $template_id ?>&csrf_token=<?= $csrf ?>" title="Not offered for new documents - the documents made from it stay">
                                        <i class="fas fa-fw fa-archive me-2"></i>Archive
                                    </a>
                                <?php } ?>
                                <a class="dropdown-item text-danger fw-bold confirm-link" href="post.php?delete_document_template=<?= $template_id ?>&csrf_token=<?= $csrf ?>"
                                    data-confirm-title="Delete <?= $name ?>?" data-confirm-text="Its images go with it. Documents made from it stay as they are." data-confirm-button="Delete">
                                    <i class="fas fa-fw fa-trash me-2"></i>Delete
                                </a>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <?php
    $empty_state = [
        'thing' => 'document templates',
        'icon' => 'fa-file-alt',
        'filtered' => $q !== '',
        'archived' => $show_archived,
        'views' => ['show'],
        'view' => $show === 'required' ? ['title' => 'No required templates', 'text' => 'Set one up from its page - <strong>Who should have one</strong> - to see which clients are missing a document from it.'] : null,
        'text' => 'A document ready to start a client\'s from - a runbook, a build sheet, a plan. Agents start one from <strong>New Document</strong> in a client\'s Files - its template picker. Maintenance > Starter Content has a set for an MSP.',
        'actions' => [['label' => 'New Document Template', 'modal' => $add_url, 'size' => 'xl']],
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<?php
require_once "../includes/footer.php";
