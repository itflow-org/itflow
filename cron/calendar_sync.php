<?php

/*
 * ITFlow - Calendar Sync job
 *
 * Brings each calendar agents connected under Account > Calendar in line with their work in ITFlow
 * (calendarSyncAll() in functions/calendar_sync.php): what changed in ITFlow goes at once, the
 * calendar is checked for ITFlow's events changed or deleted there every 15 minutes, and the
 * agent's appointments are read in as busy times every 5. Up to 50 seconds a run, the calendar
 * waiting longest first; the rest go next minute.
 *
 * A calendar that fails says why on its agent's Account > Calendar page, and is tried again in 15
 * minutes - it doesn't fail the job. Safe every minute: one with nothing new is a few queries.
 */

// Set working directory to the directory this cron script lives at.
chdir(dirname(__FILE__));

// Ensure we're running from command line
if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

// Prevent overlapping runs of this script
$cron_lock_script = __FILE__;
require_once "includes/cron_lock.php";

require_once "../config.php";
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";

// Read the master switch here rather than trusting a global - see the cron rules in CONTRIBUTING.md
$row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM settings WHERE company_id = 1"));
if (intval($row['config_enable_cron']) === 0) {
    cronJobStop("Cron: is not enabled -- Quitting..");
}

if (!calendarSyncReady()) {
    cronJobStop("Waiting for the database update (Maintenance > Update)");
}

if (intval($row['config_module_enable_calendar'] ?? 1) === 0) {
    cronJobStop("The calendar is turned off in Settings > Modules");
}

[$calendar_sync_done, $calendar_sync_failed] = calendarSyncAll();

foreach ($calendar_sync_done as $calendar_sync_name => $calendar_sync_said) {
    echo "$calendar_sync_name: $calendar_sync_said\n";
}
foreach ($calendar_sync_failed as $calendar_sync_name => $calendar_sync_said) {
    echo "$calendar_sync_name - not synced: $calendar_sync_said\n";
}
if (!$calendar_sync_done && !$calendar_sync_failed) {
    echo "Up to date\n";
}
