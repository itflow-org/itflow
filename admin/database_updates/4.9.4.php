<?php

/*
 * ITFlow - Database update to version 4.9.4 (from 4.9.3)
 * Included by admin/database_updates.php - do not access directly
 *
 *   What a sent email said - its text, calendar file and attachments - is kept 30 days, where the mail queue keeps the
 *   email 90 (MAIL_QUEUE_KEEP_TEXT_DAYS, functions/mail_queue.php - cleared nightly from now on, cron/nightly_tasks.php).
 *   The ones older than that are cleared here, and email_queue - often the biggest table - is rebuilt to give the space
 *   back, which a cleared row doesn't by itself.
 *
 * Re-runnable: once they are cleared there is nothing to clear, and the table isn't rebuilt again.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

// email_status 3 is sent
mysqli_query($mysqli, "UPDATE email_queue SET email_content = '', email_cal_str = '', email_attachments = ''
    WHERE email_status = 3 AND email_queued_at < CURDATE() - INTERVAL 30 DAY AND email_content <> ''");
if (mysqli_affected_rows($mysqli) > 0) {
    mysqli_query($mysqli, "OPTIMIZE TABLE email_queue");
}
