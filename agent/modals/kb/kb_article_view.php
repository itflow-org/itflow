<?php

/*
 * A Knowledge Base article's quick look - read it without leaving the page,
 * laid out like a document's (modals/document/document_view.php): what it
 * says with the same typography (.itflow-prose), its category, who can read
 * it, its review and its files. Open goes to its page (agent/kb_article.php),
 * Edit to its editor, and it can be exported or its link copied from here.
 *
 * Readable by anyone who can open the article's page (Support).
 */

require_once '../../../includes/modal_header.php';

$kb_closed = kbClosedText(1);
if ($kb_closed !== '') {
    echo json_encode(['error' => $kb_closed]);
    exit;
}

$kb_article_id = intval($_GET['id'] ?? 0);
$row = kbArticleRow($kb_article_id);
if (!$row) {
    echo json_encode(['error' => 'That article no longer exists.']);
    exit;
}

$can_edit = kbCan(2);
$archived = !empty($row['kb_article_archived_at']);
$updated_at = $row['kb_article_updated_at'] ?: $row['kb_article_created_at'];
$updated_by = $row['updated_by_name'] ?: (string) $row['created_by_name'];
$visibility = isset(KB_VISIBILITY[$row['kb_article_visibility']]) ? $row['kb_article_visibility'] : 'agents';
$audience = kbAudiencesFor([$kb_article_id])[$kb_article_id];
$review = kbReviewState($row);
$tags = tagsForRecord('kb_article', $kb_article_id);
$files = kbArticleFiles($kb_article_id);
$copy_links = kbCopyLinks($row);
$csrf = $_SESSION['csrf_token'];

ob_start();

?>

<div class="modal-header bg-dark" data-bs-theme="dark">
    <div class="d-flex align-items-center gap-3 min-w-0">
        <?= kbArticleTile($row, 'lg') ?>
        <div class="min-w-0">
            <h5 class="modal-title d-flex flex-wrap align-items-center column-gap-2">
                <span class="fw-semibold text-break"><?= escapeHtml($row['kb_article_title']) ?></span>
                <?= kbArticleBadges($row, 'lg') ?>
            </h5>
            <div class="small text-body-secondary mt-1">
                <?php if ((string) $row['kb_article_summary'] !== '') { ?><?= escapeHtml($row['kb_article_summary']) ?> &middot; <?php } ?>
                <span title="<?= formatDateTime($updated_at) ?>">Updated <?= timeAgo($updated_at) ?></span><?= $updated_by !== '' ? ' by ' . escapeHtml($updated_by) : '' ?>
            </div>
        </div>
    </div>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<div class="modal-body">

    <!-- Where it sits, who can read it, when it's next looked over - as beside it on its page -->
    <div class="small text-body-secondary d-flex flex-wrap align-items-center column-gap-3 row-gap-1 mb-3 itflow-document-facts">
        <?php if ($row['category_name'] !== null) { ?>
            <a class="text-reset text-decoration-none" href="kb.php?category=<?= intval($row['category_id']) ?>" title="Category"><?= categoryChip($row) ?></a>
        <?php } ?>
        <span title="Who can read it"><i class="fas fa-fw <?= KB_VISIBILITY[$visibility][1] ?> me-1"></i><?= escapeHtml(kbAudienceText($row, $audience)) ?></span>
        <?php if (($row['kb_article_markdown'] ?? null) !== null) { ?>
            <span title="Written in Markdown - Edit shows the Markdown"><i class="fab fa-fw fa-markdown me-1"></i>Markdown</span>
        <?php } ?>
        <?php if ($review && !$review['due']) { ?>
            <span title="Reviewed <?= lcfirst(KB_REVIEW_MONTHS[intval($row['kb_article_review_months'])] ?? '') ?>"><i class="fas fa-fw fa-calendar-check me-1"></i>Next review <?= date('M j, Y', strtotime($review['next'])) ?></span>
        <?php } ?>
        <?php if ($tags) { ?>
            <span><?= tagPills('kb_article', $kb_article_id, $tags, 'kb.php?', false) ?></span>
        <?php } ?>
    </div>

    <!-- What it says, as it reads on its page -->
    <div class="prettyContent itflow-prose itflow-document-quick-content"><?= documentHtmlPurify($row['kb_article_content']) ?: '<p class="text-body-secondary mb-0">Nothing written yet.</p>' ?></div>

    <!-- The files that go with it -->
    <?php if ($files) { ?>
        <div class="mt-3">
            <div class="small fw-semibold text-uppercase text-body-secondary mb-2">Files <span class="badge rounded-pill text-bg-secondary ms-1"><?= count($files) ?></span></div>
            <ul class="list-unstyled itflow-links mb-0">
                <?php foreach ($files as $file) {
                    $file_id = intval($file['kb_article_file_id']); ?>
                    <li class="itflow-link-row">
                        <?= fileTypeTile(strtolower(pathinfo($file['kb_article_file_name'], PATHINFO_EXTENSION)), 'sm') ?>
                        <div class="min-w-0 flex-grow-1">
                            <div class="d-flex"><a class="text-truncate" href="kb_file.php?file_id=<?= $file_id ?>&action=view" target="_blank" rel="noopener" title="Open it - or download it, for a kind the browser can't show"><?= escapeHtml($file['kb_article_file_name']) ?></a></div>
                            <div class="small text-body-secondary"><?= formatBytes(intval($file['kb_article_file_size'])) ?></div>
                        </div>
                        <a class="itflow-copy" href="kb_file.php?file_id=<?= $file_id ?>" title="Download"><i class="fas fa-download"></i></a>
                    </li>
                <?php } ?>
            </ul>
        </div>
    <?php } ?>

</div>

<div class="modal-footer">
    <a href="kb_article.php?kb_article_id=<?= $kb_article_id ?>" class="btn btn-primary fw-bold"><i class="fas fa-arrow-right me-2"></i>Open Article</a>
    <?php if ($can_edit && !$archived) { ?>
        <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-size="xl" data-modal-url="modals/kb/kb_article_edit.php?id=<?= $kb_article_id ?>"><i class="fas fa-edit me-2"></i>Edit</button>
    <?php } ?>
    <?php if ($copy_links) { ?>
        <div class="dropup">
            <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" title="A link to it, for whoever reads it"><i class="fas fa-link me-2"></i>Copy Link</button>
            <div class="dropdown-menu dropdown-menu-end"><?= kbCopyLinksMenuHtml($copy_links, 'text-secondary') ?></div>
        </div>
    <?php } ?>
    <div class="dropup">
        <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" title="Download it"><i class="fas fa-download me-2"></i>Export</button>
        <div class="dropdown-menu dropdown-menu-end">
            <a class="dropdown-item" href="post.php?export_kb_article=<?= $kb_article_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-file-pdf text-secondary me-2"></i>PDF</a>
            <a class="dropdown-item" href="post.php?export_kb_article_markdown=<?= $kb_article_id ?>&csrf_token=<?= $csrf ?>"><i class="fab fa-fw fa-markdown text-secondary me-2"></i>Markdown (.md)</a>
        </div>
    </div>
    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button>
</div>

<script src="<?= staticFileUrl('/js/pretty_content.js') ?>"></script>

<?php
require_once '../../../includes/modal_footer.php';
