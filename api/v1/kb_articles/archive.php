<?php

/*
 * API - Knowledge Base articles - Archive
 * POST /api/v1/kb_articles/archive.php
 *
 * Archive an article - it leaves the Knowledge Base's lists, the client portal and the public
 * help center, and comes back with unarchive.php.
 *
 * Parameters (POST, JSON body):
 *   api_key         required - Your API key
 *   kb_article_id   required - The article
 */

require_once '../validate_api_key.php';

require_once '../require_post_method.php';

require_once 'kb_article_model.php';

$update_count = false;

$row = kbApiArticle($_POST['kb_article_id'] ?? 0);
if ($row['kb_article_archived_at']) {
    kbApiFail('That article is archived already.');
}

$kb_article_id = intval($row['kb_article_id']);
mysqli_query($mysqli, "UPDATE kb_articles SET kb_article_archived_at = NOW() WHERE kb_article_id = $kb_article_id");
$update_count = mysqli_affected_rows($mysqli);

$title = escapeSql($row['kb_article_title']);
logAudit("Knowledge Base", "Archive", "$session_name archived article $title via API ($api_key_name)", 0, $kb_article_id);
logAudit("API", "Success", "Archived Knowledge Base article $title via API ($api_key_name)", 0);

// Output
require_once '../update_output.php';
