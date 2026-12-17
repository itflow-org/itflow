<?php

/*
 * ITFlow - Database update to version 4.8.0 (from 4.7.9)
 * Included by admin/database_updates.php - do not access directly
 *
 *   uploads/favicon.ico - the browser tab icon once uploaded on Admin > Settings > Company details is deleted.
 *     The tab's icon is the company's square logo now, or ITFlow's own /favicon.ico (faviconHtml(),
 *     functions/picture.php), so nothing reads it.
 *
 * No change to the database. Re-runnable: the file is deleted only where it is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

if (is_file(dirname(__DIR__, 2) . '/uploads/favicon.ico')) {
    unlink(dirname(__DIR__, 2) . '/uploads/favicon.ico');
}
