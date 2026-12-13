<?php

/*
 * A document - read it, edit it, share or print it, see what it is linked to,
 * every earlier version of it and who did what to it. Laid out like the asset and contact pages:
 * a header card with the actions, the content beside a column of what goes
 * with it.
 *
 * When it is reviewed every so often - set on it, or by its template - it
 * says when it is next due, or that it is due, and can be marked as reviewed;
 * how often is picked beside that. It can be linked to the template it came
 * from after the fact.
 *
 * Open to anyone with access to the client, like the files list; changing it
 * takes support write access, like the handlers behind it.
 */

require_once "includes/inc_all_client.php";

$document_id = intval($_GET['document_id'] ?? 0);

$row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT document_archived_at, document_client_visible, document_favorite, document_content, document_created_at,
    document_description, document_folder_id, document_name, document_updated_at, document_reviewed_at, document_template_id, document_template_name,
    document_template_review_months, document_template_archived_at, " . (documentReviewOwnReady() ? 'document_review_months' : 'NULL AS document_review_months') . ",
    " . (documentMarkdownReady() ? 'document_markdown IS NOT NULL' : '0') . " AS document_is_markdown,
    creator.user_name AS created_by_name, updater.user_name AS updated_by_name, reviewer.user_name AS reviewed_by_name
    FROM documents
    LEFT JOIN users creator ON document_created_by = creator.user_id
    LEFT JOIN users updater ON document_updated_by = updater.user_id
    LEFT JOIN users reviewer ON document_reviewed_by = reviewer.user_id AND document_reviewed_by > 0
    LEFT JOIN document_templates USING (document_template_id)
    WHERE document_client_id = $client_id AND document_id = $document_id
    LIMIT 1"));

if (!$row) {
    echo emptyStateHtml(['thing' => 'documents', 'title' => 'That document is gone', 'text' => "It may have been deleted, or it isn't one you can open.", 'icon' => 'fa-file-alt', 'filtered' => false,
        'actions' => [['label' => 'Back to Files', 'href' => 'files.php?client_id=' . intval($client_id), 'icon' => 'fa-arrow-left']]]);
    require_once "../includes/footer.php";
    exit();
}

$can_edit = lookupUserPermission('module_support') >= 2;
$can_delete = lookupUserPermission('module_support') >= 3;

$document_name = escapeHtml($row['document_name']);
$document_description = escapeHtml($row['document_description']);
$document_archived = !empty($row['document_archived_at']);
$document_visible = intval($row['document_client_visible']);
$document_updated_at = $row['document_updated_at'] ?: $row['document_created_at'];
$document_updated_by = escapeHtml($row['updated_by_name'] ?: $row['created_by_name']);

// Its review, when it has one - its own, or its template's - not for an archived document
$review = !$document_archived ? documentReviewState($row) : null;
$template_review_months = $row['document_template_name'] !== null && $row['document_template_archived_at'] === null ? intval($row['document_template_review_months']) : null;

$folder_tree = folderTree($client_id);
$document_folder_id = isset($folder_tree[intval($row['document_folder_id'])]) ? intval($row['document_folder_id']) : 0;
$folder_path = folderPath($folder_tree, $document_folder_id);

$versions = [];
$sql_versions = mysqli_query($mysqli, "SELECT document_version_id, document_version_name, document_version_description, document_version_created_at, user_name
    FROM document_versions LEFT JOIN users ON document_version_created_by = user_id
    WHERE document_version_document_id = $document_id
    ORDER BY document_version_created_at DESC, document_version_id DESC");
while ($version = mysqli_fetch_assoc($sql_versions)) {
    $versions[] = $version;
}

$csrf = $_SESSION['csrf_token'];
$document_tags_display = tagPills('document', $document_id, tagsForRecord('document', $document_id), "files.php?client_id=$client_id&", $can_edit && !$document_archived);

// Tab title - used raw, the header escapes it
$page_title = $row['document_name'];

?>

<ol class="breadcrumb d-print-none">
    <li class="breadcrumb-item"><a href="client_overview.php?client_id=<?= $client_id ?>"><?= $client_name ?></a></li>
    <li class="breadcrumb-item"><a href="files.php?client_id=<?= $client_id ?>">Files</a></li>
    <?php foreach ($folder_path as $crumb) { ?>
        <li class="breadcrumb-item"><a href="files.php?client_id=<?= $client_id ?>&folder_id=<?= $crumb['folder_id'] ?>"><?= escapeHtml($crumb['folder_name']) ?></a></li>
    <?php } ?>
    <li class="breadcrumb-item active"><?= $document_name ?></li>
</ol>

<!-- What it is, and what you can do with it -->
<div class="card mb-3 itflow-document-head">
    <div class="card-body itflow-record-head d-flex flex-wrap align-items-start gap-3">
        <?= documentTile('lg') ?>
        <div class="min-w-0 flex-grow-1">
            <h1 class="h4 fw-semibold mb-1 d-flex flex-wrap align-items-center column-gap-2">
                <span class="text-break"><?= $document_name ?></span>
                <?php if ($can_edit && !$document_archived) { ?>
                    <a class="text-decoration-none fs-6" href="post.php?toggle_document_favorite=<?= $document_id ?>&csrf_token=<?= $csrf ?>" title="<?= intval($row['document_favorite']) ? 'Unfavorite' : 'Favorite - on the client\'s overview' ?>">
                        <i class="<?= intval($row['document_favorite']) ? 'fas text-warning' : 'far text-body-secondary' ?> fa-star"></i>
                    </a>
                <?php } elseif (intval($row['document_favorite'])) { ?>
                    <i class="fas fa-star text-warning fs-6" title="Favorite"></i>
                <?php } ?>
                <?php if ($document_archived) { ?><span class="fs-6"><span class="badge rounded-pill text-bg-secondary fw-normal">Archived</span></span><?php } ?>
                <?php if ($document_visible) { ?><span class="fs-6"><span class="badge rounded-pill bg-info-subtle text-info-emphasis fw-normal" title="Technical contacts can read this in the client portal">Portal</span></span><?php } ?>
            </h1>
            <?php if ($document_description) { ?>
                <div class="text-body-secondary"><?= $document_description ?></div>
            <?php } ?>

            <!-- Where it lives, where it came from, when it's next looked over -->
            <div class="small text-body-secondary d-flex flex-wrap align-items-center column-gap-3 row-gap-1 mt-2 itflow-document-facts">
                <a class="text-reset text-truncate" href="files.php?client_id=<?= $client_id ?>&folder_id=<?= $document_folder_id ?>" title="Folder"><i class="fas fa-fw fa-folder me-1"></i><?= escapeHtml($folder_path ? implode(' / ', array_column($folder_path, 'folder_name')) : 'Top level') ?></a>
                <?php if ($row['document_template_name'] !== null) { ?>
                    <span title="The template it was made from"><i class="fas fa-fw fa-puzzle-piece me-1"></i><?= $session_is_admin ? '<a class="text-reset" href="/admin/document_template.php?document_template_id=' . intval($row['document_template_id']) . '">' . escapeHtml($row['document_template_name']) . '</a>' : escapeHtml($row['document_template_name']) ?></span>
                <?php } ?>
                <?php if (intval($row['document_is_markdown'])) { ?>
                    <span title="Written in Markdown - Edit shows the Markdown"><i class="fab fa-fw fa-markdown me-1"></i>Markdown</span>
                <?php } ?>
                <?php
                // Its review - due, or when it's next due - and for an agent who may change it, the choices
                $review_text = $review ? ($review['due'] ? 'Review due since ' . date('M j, Y', strtotime($review['next'])) : 'Next review ' . date('M j, Y', strtotime($review['next']))) : 'No review schedule';
                $review_can_set = $can_edit && !$document_archived && documentReviewOwnReady();
                if ($review_can_set) {
                    $review_choices = ($template_review_months !== null ? ['template' => "As its template says - " . lcfirst(DOCUMENT_TEMPLATE_REVIEW_MONTHS[$template_review_months] ?? 'never')] : [])
                        + DOCUMENT_TEMPLATE_REVIEW_MONTHS;
                    $review_current = $row['document_review_months'] !== null ? (string) intval($row['document_review_months']) : ($template_review_months !== null ? 'template' : '0'); ?>
                    <span class="dropdown">
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none dropdown-toggle <?= $review && $review['due'] ? 'text-warning-emphasis fw-semibold' : 'text-reset' ?>" data-bs-toggle="dropdown" aria-expanded="false" title="Review"><i class="fas fa-fw fa-calendar-check me-1"></i><?= $review_text ?></button>
                        <div class="dropdown-menu">
                            <?php if ($review) { ?>
                                <span class="dropdown-item-text small text-body-secondary">
                                    <?= $review['reviewed'] ? 'Reviewed' : (strtotime($review['last']) === strtotime($row['document_created_at']) ? 'Made' : 'Edited') ?> <span title="<?= formatDateTime($review['last']) ?>"><?= timeAgo($review['last']) ?></span><?= $review['reviewed'] && $row['reviewed_by_name'] !== null ? ' by ' . escapeHtml($row['reviewed_by_name']) : '' ?>
                                    &middot; <?= lcfirst(DOCUMENT_TEMPLATE_REVIEW_MONTHS[$review['months']] ?? '') ?><?= $review['own'] ? '' : ', as its template says' ?>
                                </span>
                                <a class="dropdown-item" href="post.php?mark_document_reviewed=<?= $document_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-check text-secondary me-2"></i>Mark Reviewed</a>
                                <div class="dropdown-divider"></div>
                            <?php } ?>
                            <h6 class="dropdown-header">How often it's reviewed</h6>
                            <?php foreach ($review_choices as $months => $label) { ?>
                                <a class="dropdown-item<?= (string) $months === $review_current ? ' active' : '' ?>" href="post.php?set_document_review=<?= $document_id ?>&months=<?= $months ?>&csrf_token=<?= $csrf ?>"><?= escapeHtml($months === 0 && $template_review_months === null ? 'Never - not on a schedule' : $label) ?></a>
                            <?php } ?>
                        </div>
                    </span>
                <?php } elseif ($review) { ?>
                    <span class="<?= $review['due'] ? 'text-warning-emphasis fw-semibold' : '' ?>"><i class="fas fa-fw fa-calendar-check me-1"></i><?= $review_text ?></span>
                <?php } ?>
            </div>

            <div class="small text-body-secondary mt-1">
                <span title="<?= formatDateTime($document_updated_at) ?>">Updated <?= timeAgo($document_updated_at) ?></span><?= $document_updated_by ? " by $document_updated_by" : '' ?>
                &middot; Created <?= date('M j, Y', strtotime($row['document_created_at'])) ?><?= $row['created_by_name'] ? ' by ' . escapeHtml($row['created_by_name']) : '' ?>
                <?php if ($versions) { ?>&middot; <a class="text-reset" href="#documentVersions" data-document-tab="versions"><?= count($versions) ?> earlier version<?= count($versions) === 1 ? '' : 's' ?></a><?php } ?>
            </div>
            <?php if ($document_tags_display) { ?>
                <div class="mt-2"><?= $document_tags_display ?></div>
            <?php } ?>
        </div>
        <div class="itflow-record-actions d-flex flex-wrap gap-2 d-print-none">
            <?php if ($can_edit && !$document_archived) { ?>
                <a class="btn btn-primary" href="document_edit.php?client_id=<?= $client_id ?>&document_id=<?= $document_id ?>">
                    <i class="fas fa-edit me-2"></i>Edit
                </a>
            <?php } ?>
            <?php if (!$document_archived && aiReady('Documentation')) { ?>
                <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-size="lg" data-modal-url="modals/document/document_review.php?id=<?= $document_id ?>" title="AI reads it and says what to fix or check, and what is out of date">
                    <i class="fas fa-clipboard-check"></i><span class="d-none d-xl-inline ms-2">Review with AI</span>
                </button>
            <?php } ?>
            <?php if (!$document_archived && shareCanMake('Document')) { ?>
                <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/share/share_add.php?type=Document&amp;id=<?= $document_id ?>" title="Share a link to it">
                    <i class="fas fa-share-alt me-2"></i>Share
                </button>
            <?php } ?>
            <div class="dropdown">
                <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" title="Download or print it">
                    <i class="fas fa-download me-2"></i>Export
                </button>
                <div class="dropdown-menu dropdown-menu-end">
                    <a class="dropdown-item" href="post.php?export_document=<?= $document_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-file-pdf text-secondary me-2"></i>PDF</a>
                    <a class="dropdown-item" href="post.php?export_document_markdown=<?= $document_id ?>&csrf_token=<?= $csrf ?>"><i class="fab fa-fw fa-markdown text-secondary me-2"></i>Markdown (.md)</a>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item" onclick="window.print();"><i class="fas fa-fw fa-print text-secondary me-2"></i>Print</button>
                </div>
            </div>
            <?php if ($can_edit) { ?>
                <div class="dropdown">
                    <button type="button" class="btn btn-outline-secondary" data-bs-toggle="dropdown" title="More actions"><i class="fas fa-ellipsis-v"></i></button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <?php if (!$document_archived) { ?>
                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/document/document_rename.php?id=<?= $document_id ?>"><i class="fas fa-fw fa-pen text-secondary me-2"></i>Rename</a>
                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/file/file_move.php?document_ids[]=<?= $document_id ?>"><i class="fas fa-fw fa-folder-open text-secondary me-2"></i>Move</a>
                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/document/document_copy.php?id=<?= $document_id ?>" title="For this client or another"><i class="far fa-fw fa-copy text-secondary me-2"></i>Copy</a>
                            <?= linkPickerButton('document', $document_id, '', 'Link', 'dropdown-item', 'fas fa-fw fa-link text-secondary me-2') ?>
                            <?php if ($config_client_portal_enable) { ?>
                                <a class="dropdown-item" href="post.php?toggle_document_visibility=<?= $document_id ?>&csrf_token=<?= $csrf ?>" title="Only the client's technical contacts see documents there, and only to read"><i class="fas fa-fw fa-eye<?= $document_visible ? '-slash' : '' ?> text-secondary me-2"></i><?= $document_visible ? 'Hide from' : 'Show in' ?> Client Portal</a>
                            <?php } ?>
                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/document/document_template_link.php?id=<?= $document_id ?>" title="The template it counts as made from"><i class="fas fa-fw fa-puzzle-piece text-secondary me-2"></i>Template</a>
                            <?php if (kbCan(2)) { ?>
                                <a class="dropdown-item" href="post.php?copy_document_to_kb=<?= $document_id ?>&csrf_token=<?= $csrf ?>" title="A draft article from it, for every client"><i class="fas fa-fw fa-book text-secondary me-2"></i>Copy to Knowledge Base</a>
                            <?php } ?>
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item text-danger" href="post.php?archive_document=<?= $document_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-archive me-2"></i>Archive</a>
                        <?php } else { ?>
                            <a class="dropdown-item" href="post.php?restore_document=<?= $document_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-redo text-secondary me-2"></i>Restore</a>
                        <?php } ?>
                        <?php if ($can_delete) { ?>
                            <?php if ($document_archived) { ?><div class="dropdown-divider"></div><?php } ?>
                            <a class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Delete this document?" href="post.php?delete_document=<?= $document_id ?>&csrf_token=<?= $csrf ?>&from=document_details" data-confirm-text="The document and all its versions are deleted for good."><i class="fas fa-fw fa-trash me-2"></i>Delete</a>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
</div>

<div class="row">

    <!-- The document -->
    <div class="col-lg-8">
        <div class="card mb-3">
            <div class="card-body prettyContent itflow-document-body itflow-prose">
                <?= documentHtmlPurify($row['document_content']) ?: '<p class="text-body-secondary">This document is empty.' . ($can_edit && !$document_archived ?  ' <a href="document_edit.php?client_id=' . $client_id . '&amp;document_id=' . $document_id . '">Start writing</a>' : '') . '</p>' ?>
            </div>
        </div>

        <!-- On paper, the revision history goes at the end of the document -->
        <?php if ($versions) { ?>
            <div class="d-none d-print-block">
                <h4>Revision history</h4>
                <table class="table table-sm">
                    <thead><tr><th>Version</th><th>Date</th><th>Name</th><th>Summary</th><th>Author</th></tr></thead>
                    <tbody>
                    <?php foreach (array_reverse($versions) as $number => $version) { ?>
                        <tr>
                            <td><?= $number + 1 ?></td>
                            <td><?= date('Y-m-d', strtotime($version['document_version_created_at'])) ?></td>
                            <td><?= escapeHtml($version['document_version_name']) ?></td>
                            <td><?= escapeHtml($version['document_version_description']) ?: '-' ?></td>
                            <td><?= escapeHtml($version['user_name']) ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        <?php } ?>
    </div>

    <div class="col-lg-4 d-print-none">

        <!-- Its headings, to jump to - filled by js/document_contents.js when it has a few -->
        <div class="card mb-3 itflow-document-contents" data-document-contents hidden>
            <div class="card-header">
                <h3 class="card-title mb-0"><i class="fas fa-fw fa-list-ul me-2 text-body-secondary"></i>Contents</h3>
            </div>
            <nav class="card-body py-2" aria-label="Contents"></nav>
        </div>

        <?php
        // What goes with it, its earlier versions and who did what to it - one card, a tab each
        $linked_html = linkGroupsHtml('document', $document_id, $client_id, $document_archived, true, $linked_total);
        $history = auditLogHistory('Document', $document_id, 10);
        ?>
        <div class="card mb-3 itflow-asset-related itflow-document-side" id="documentVersions">
            <div class="card-header py-2">
                <ul class="nav nav-pills itflow-asset-pills" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link text-nowrap active <?= $linked_total ? '' : 'is-empty' ?>" data-bs-toggle="pill" data-bs-target="#document-pane-linked" data-document-tab="linked" type="button" role="tab">Linked <span class="badge rounded-pill ms-1"><?= $linked_total ?></span></button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link text-nowrap <?= $versions ? '' : 'is-empty' ?>" data-bs-toggle="pill" data-bs-target="#document-pane-versions" data-document-tab="versions" type="button" role="tab">Versions <span class="badge rounded-pill ms-1"><?= count($versions) ?></span></button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link text-nowrap <?= $history['count'] ? '' : 'is-empty' ?>" data-bs-toggle="pill" data-bs-target="#document-pane-history" data-document-tab="history" type="button" role="tab">History <span class="badge rounded-pill ms-1"><?= number_format($history['count']) ?></span></button>
                    </li>
                </ul>
            </div>
            <div class="tab-content">

                <!-- What it's about - assets, contacts, licenses and the rest -->
                <div class="tab-pane fade show active" id="document-pane-linked" role="tabpanel">
                    <div class="card-body">
                        <?php if ($can_edit && !$document_archived) { ?>
                            <div class="d-flex align-items-center mb-2">
                                <span class="small text-body-secondary me-auto">What this document is about</span>
                                <?= linkPickerButton('document', $document_id, '', 'Link', 'btn btn-sm btn-outline-secondary', 'fas fa-plus me-1') ?>
                            </div>
                        <?php } ?>
                        <?= $linked_html ?>
                    </div>
                </div>

                <!-- Every earlier version -->
                <div class="tab-pane fade" id="document-pane-versions" role="tabpanel">
                    <ul class="list-group list-group-flush itflow-document-history">
                        <li class="list-group-item d-flex align-items-center gap-2">
                            <div class="min-w-0 flex-grow-1">
                                <div class="fw-semibold small">Now</div>
                                <div class="small text-body-secondary">Updated <span title="<?= formatDateTime($document_updated_at) ?>"><?= timeAgo($document_updated_at) ?></span><?= $document_updated_by ? " by $document_updated_by" : '' ?></div>
                            </div>
                            <?php if ($versions) { ?>
                                <!-- What the last edit changed (modals/document/document_changes.php) -->
                                <a class="itflow-copy ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/document/document_changes.php?document_id=<?= $document_id ?>" title="What changed"><i class="fas fa-exchange-alt"></i></a>
                            <?php } ?>
                        </li>
                        <?php foreach ($versions as $version) {
                            $version_id = intval($version['document_version_id']); ?>
                            <li class="list-group-item d-flex align-items-center gap-2">
                                <div class="min-w-0 flex-grow-1">
                                    <a class="small fw-semibold ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/document/document_version_view.php?id=<?= $version_id ?>" title="<?= formatDateTime($version['document_version_created_at']) ?>">
                                        <?= date('M j, Y g:i A', strtotime($version['document_version_created_at'])) ?>
                                    </a>
                                    <div class="small text-body-secondary text-truncate">
                                        <?= escapeHtml($version['user_name'] ?: 'Unknown') ?>
                                        <?php if ($version['document_version_name'] !== $row['document_name']) { ?> &middot; was "<?= escapeHtml($version['document_version_name']) ?>"<?php } ?>
                                    </div>
                                </div>
                                <a class="itflow-copy ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/document/document_changes.php?document_id=<?= $document_id ?>&version_id=<?= $version_id ?>" title="What changed"><i class="fas fa-exchange-alt"></i></a>
                                <?php if ($can_delete) { ?>
                                    <a class="itflow-copy confirm-link text-danger" data-confirm-title="Delete this version?" href="post.php?delete_document_version=<?= $version_id ?>&csrf_token=<?= $csrf ?>" title="Delete this version" data-confirm-text="This version is removed from the history for good."><i class="fas fa-trash"></i></a>
                                <?php } ?>
                            </li>
                        <?php } ?>
                        <?php if (!$versions) { ?>
                            <li class="list-group-item small text-body-secondary">No earlier versions - each edit keeps the one before it here.</li>
                        <?php } ?>
                    </ul>
                </div>

                <!-- Who did what to it, from the audit log -->
                <div class="tab-pane fade" id="document-pane-history" role="tabpanel">
                    <?= auditLogHistoryHtml($history, ['client_id' => $client_id, 'compact' => true]) ?>
                </div>

            </div>
        </div>

    </div>

</div>

<script src="<?= staticFileUrl('/js/pretty_content.js') ?>"></script>
<script src="<?= staticFileUrl('/js/document_contents.js') ?>"></script>

<?php

require_once "../includes/footer.php";
