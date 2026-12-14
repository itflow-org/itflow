<?php

/*
 * ITFlow - Database update to version 4.7.8 (from 4.7.7)
 * Included by admin/database_updates.php - do not access directly
 *
 *   cron_jobs.cron_job_failing_since - when the first of a job's failed runs in a row started; NULL once a run
 *     doesn't fail (cron/cron.php). Cron Watch emails about a job on an interval only once its runs have failed
 *     in a row for a while, not on one that fails once and works the next time (functions/cron_health.php).
 *
 * Re-runnable: the column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_478_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cron_jobs' AND COLUMN_NAME = 'cron_job_failing_since' LIMIT 1");
if ($itflow_478_has && mysqli_num_rows($itflow_478_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `cron_jobs` ADD `cron_job_failing_since` datetime DEFAULT NULL AFTER `cron_job_last_error_at`");
}

unset($itflow_478_has);
