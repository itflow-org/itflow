<?php

/*
 * ITFlow - Database update to version 4.7.3 (from 4.7.2)
 * Included by admin/database_updates.php - do not access directly
 *
 * A ticket can have the documentation that helps with it linked to it -
 * documents, files and credentials of its client (ticket_documents,
 * ticket_files and ticket_credentials, LINK_RELATIONS in functions/links.php),
 * and Knowledge Base articles (ticket_kb_articles). Each goes with the ticket,
 * or with the record, when either is deleted.
 *
 * Re-runnable: each table is made only when it's missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach ([
    'ticket_documents' => ['document_id', 'documents'],
    'ticket_files' => ['file_id', 'files'],
    'ticket_credentials' => ['credential_id', 'credentials'],
    'ticket_kb_articles' => ['kb_article_id', 'kb_articles'],
] as $itflow_473_table => [$itflow_473_column, $itflow_473_parent]) {
    mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `$itflow_473_table` (
        `ticket_id` int(11) NOT NULL,
        `$itflow_473_column` int(11) NOT NULL,
        PRIMARY KEY (`ticket_id`, `$itflow_473_column`),
        KEY `$itflow_473_column` (`$itflow_473_column`),
        CONSTRAINT `{$itflow_473_table}_ibfk_1` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`ticket_id`) ON DELETE CASCADE,
        CONSTRAINT `{$itflow_473_table}_ibfk_2` FOREIGN KEY (`$itflow_473_column`) REFERENCES `$itflow_473_parent` (`$itflow_473_column`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

unset($itflow_473_table, $itflow_473_column, $itflow_473_parent);
