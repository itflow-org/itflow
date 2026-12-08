<?php

/*
 * ITFlow - Timesheets (functions/timesheets.php, functions/timesheet_leave.php)
 *
 * Fills closure days into everyone's pay period that just ended, sends the reminders that are due - on a period's
 * last day, and when the last one is late, each once - adds the leave earned for periods that have settled when
 * timesheets aren't approved, and at the start of each leave year takes off what is over the carry-over limit and
 * adds the yearly grant. Run by cron/cron.php every hour; can also be run directly at any time.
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
$row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_enable_cron FROM settings WHERE company_id = 1"));
if (intval($row['config_enable_cron']) === 0) {
    cronJobStop("Cron: is not enabled -- Quitting..");
}

moduleSwitchesLoad();
if (!moduleOn('timesheets')) {
    cronJobStop("Timesheets are turned off in Settings > Modules");
}

foreach (array_merge(timesheetFillEndedClosures(), timesheetSendReminders(), leaveAccrueEnded(), leaveYearEnds()) as $line) {
    echo "$line\n";
}
