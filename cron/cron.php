<?php

/*
 * ITFlow - Cron dispatcher
 *
 * The only entry that belongs in the crontab:
 *
 *   * * * * * php /path/to/itflow/cron/cron.php >/dev/null
 *
 * It wakes once a minute, works out which jobs are due, and runs them. The jobs themselves
 * are listed in includes/cron_jobs.php; when and whether each one runs is held in the
 * cron_jobs table and edited from Maintenance > Cron.
 *
 * WHAT THE JOBS INHERIT
 *
 * Jobs are require'd into this process, so config.php, the timezone and functions.php are
 * already loaded by the time a job's own require_once lines run and those lines become
 * no-ops. That is fine for the bootstrap, which is what every job needs anyway, but it
 * means two things for job code:
 *
 *   - A job must end itself with cronJobStop(), never exit(). exit() ends the whole cycle
 *     and every job after it in the list.
 *   - Jobs share one global scope. A job must set the variables it reads rather than
 *     assuming the state a fresh process would have given it.
 *   - A job that changes the code on disk must set $cron_dispatch_stop_cycle, so the jobs
 *     behind it are not loaded half from the old release and half from the new one.
 *
 * SCHEDULING
 *
 * Due-ness is tracked in the cron_jobs table rather than by matching the clock, so a job
 * whose minute was missed - machine down, previous run still going, dispatch running a
 * second or two late - runs at the next opportunity instead of being skipped for the day.
 * A job is claimed before it runs, not after, so a run that dies half way through is not
 * repeated: nightly_tasks generates invoices and charges cards.
 *
 * Each job is also locked individually for the length of its own run, so a long job (the
 * nightly run, a slow mailbox) never holds up the every-minute jobs - the next minute's
 * dispatch picks those up in a second process while the long one is still going.
 */

// Set working directory to the directory this cron script lives at.
chdir(dirname(__FILE__));

// Ensure we're running from command line
if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

/*
 * Compiled code kept from one minute to the next. PHP on the command line keeps none - OPcache is off there, and its
 * memory goes with the process - so each minute compiled all of ITFlow again, about half its CPU. Started again once
 * with OPcache's file cache, in a folder of this user's own in the temp folder: never one the web can reach, as the
 * compiled config.php holds its passwords, and only one no one else can write to. Its files are checked against the
 * code each run, whatever php.ini says, so an update is never run from what was compiled before it, and a preload
 * script php.ini has for the web isn't run here. Where it can't be started again, it runs as before.
 */
if (extension_loaded('Zend OPcache') && ini_get('opcache.enable') && !ini_get('opcache.file_cache') && function_exists('pcntl_exec') && function_exists('posix_geteuid')) {
    $opcache_dir = sys_get_temp_dir() . '/itflow-opcache-' . posix_geteuid() . '-' . substr(md5(dirname(__DIR__)), 0, 12);
    if (!file_exists($opcache_dir)) {
        @mkdir($opcache_dir, 0700);
    }
    clearstatcache();
    if (!is_link($opcache_dir) && is_dir($opcache_dir) && fileowner($opcache_dir) === posix_geteuid() && (fileperms($opcache_dir) & 0077) === 0) {
        @pcntl_exec(PHP_BINARY, array_merge(['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_cache=' . $opcache_dir, '-d', 'opcache.validate_timestamps=1',
            '-d', 'opcache.preload=', __FILE__], array_slice($argv, 1)));
    }
    unset($opcache_dir);
}

// Tells cron/includes/cron_lock.php and the jobs themselves that they are running under the
// dispatcher rather than being executed directly. Must be defined before anything else
// is loaded.
define('ITFLOW_CRON_DISPATCHER', true);

require_once "includes/cron_lock.php";
require_once "../config.php";

// Set Timezone
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";
require_once "../includes/cron_jobs.php";

/*
 * Claim a job if it is due. The UPDATE is the claim: two dispatchers racing for the same
 * job both run it against the same row and the loser matches nothing, which also holds
 * across two web servers sharing one database, where the file lock would not. The same
 * statement consumes a Run Now request, so a button press can only ever produce one run.
 *
 * Every comparison is made against PHP's clock, not the database's, so the schedule follows
 * the timezone ITFlow is configured for however the database server is set up.
 *
 * With $paused (why), the job is not claimed: if it is due, its status says why it hasn't run,
 * and it is left due - a Run Now request standing - so it runs as soon as it isn't paused.
 */
function cronJobClaim($mysqli, array $job, string $paused = ''): bool
{
    $name = escapeSql($job['name']);
    $now = date('Y-m-d H:i:s');

    cronJobRegister($mysqli, $job);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT cron_job_daily_at, cron_job_enabled, cron_job_interval_minutes, cron_job_schedule FROM cron_jobs WHERE cron_job_name = '$name' LIMIT 1"));

    if (!$row) {
        return false;
    }

    // A Run Now request runs the job whatever its schedule says, and whether or not it is
    // enabled - turning the schedule off and running it by hand is a legitimate way to work.
    $due_clause = "cron_job_run_now = 1";

    if (!empty($row['cron_job_enabled'])) {

        if ($row['cron_job_schedule'] === 'Daily') {
            // Due once the most recent scheduled time has passed, unless we already ran since
            // it. Before today's time, that most recent occurrence was yesterday's - without
            // this, a dispatcher only invoked before the scheduled time (the old single
            // "0 2 * * * cron.php" crontab line against a 03:00 job) would never find the job
            // due and it would silently never run again.
            $threshold = date('Y-m-d') . ' ' . substr((string)$row['cron_job_daily_at'], 0, 5) . ':00';
            if ($now < $threshold) {
                $threshold = date('Y-m-d', strtotime('-1 day')) . ' ' . substr((string)$row['cron_job_daily_at'], 0, 5) . ':00';
            }
            $scheduled = true;
        } else {
            // Interval jobs get 30 seconds of slack. cron fires on the minute but a run can
            // start a second or two late, and an exact n-minute comparison would then find the
            // job 'not due yet' and skip every other cycle.
            $interval = max(1, intval($row['cron_job_interval_minutes']));

            // A job the registry marks interval-unsafe never runs more often than daily,
            // whatever its row says - a leftover row from before the schedule was locked
            // must not revive the every-minute failure. See includes/cron_jobs.php.
            if (($job['interval_safe'] ?? true) === false) {
                $interval = max($interval, 1440);
            }
            $threshold = date('Y-m-d H:i:s', time() - (($interval * 60) - 30));
            $scheduled = true;
        }

        if ($scheduled) {
            $threshold = escapeSql($threshold);
            $due_clause .= " OR (cron_job_enabled = 1 AND (cron_job_last_run_at IS NULL OR cron_job_last_run_at < '$threshold'))";
        }
    }

    if ($paused !== '') {
        mysqli_query($mysqli, "UPDATE cron_jobs SET cron_job_last_status = '" . escapeSql(substr("Stopped: $paused", 0, 200)) . "'
            WHERE cron_job_name = '$name' AND (cron_job_last_status IS NULL OR cron_job_last_status <> 'Running')
            AND ($due_clause)");
        return false;
    }

    mysqli_query($mysqli, "UPDATE cron_jobs SET
        cron_job_last_run_at = '$now',
        cron_job_last_status = 'Running',
        cron_job_run_now = 0
        WHERE cron_job_name = '$name'
        AND ($due_clause)");

    return mysqli_affected_rows($mysqli) === 1;
}

/*
 * Note that $job was run by something other than cron.php at $seen (a timestamp) - an old crontab line that
 * runs its script on its own (cron/includes/cron_lock.php). Written at most every ten minutes: such a line
 * runs every minute, and Maintenance > Cron and Cron Watch only need to know it still does.
 */
function cronJobNoteOutside($mysqli, array $job, int $seen, array &$rows): void
{
    if (!cronOutsideReady()) {
        return;
    }
    $last = $rows[$job['name']]['outside_at'] ?? null;
    if ($last && strtotime($last) > $seen - 600) {
        return;
    }
    if (!isset($rows[$job['name']])) {
        cronJobRegister($mysqli, $job);
    }
    $at = date('Y-m-d H:i:s', $seen);
    mysqli_query($mysqli, "UPDATE cron_jobs SET cron_job_outside_at = '$at' WHERE cron_job_name = '" . escapeSql($job['name']) . "'");
    $rows[$job['name']]['outside_at'] = $at;
}

/*
 * The job's lock file can't be opened - another user made it, root most likely. The job can't run until it's
 * gone, so it fails, saying which file to delete, and the cycle carries on with the next job. Logged when it
 * starts, and its error's time kept within the hour while it lasts - not rewritten every minute.
 */
function cronJobLockFailed($mysqli, array $job, string $problem): void
{
    cronJobRegister($mysqli, $job);
    $name = escapeSql($job['name']);
    $error = escapeSql(substr($problem, 0, 1000));
    $now = date('Y-m-d H:i:s');
    $hour_ago = date('Y-m-d H:i:s', time() - 3600);
    $failing_sql = settingsDatabaseAtLeast('4.7.8') ? ", cron_job_failing_since = IFNULL(cron_job_failing_since, '$now')" : '';
    mysqli_query($mysqli, "UPDATE cron_jobs SET cron_job_last_status = 'Failed', cron_job_last_error = '$error', cron_job_last_error_at = '$now'$failing_sql
        WHERE cron_job_name = '$name' AND NOT (cron_job_last_status <=> 'Failed' AND cron_job_last_error <=> '$error' AND cron_job_last_error_at > '$hour_ago')");
    if (mysqli_affected_rows($mysqli) === 1) {
        try {
            logApp("Cron", "error", "Cron job {$job['name']} can't run: $problem");
        } catch (Throwable $e) {
            // Logging must never end the cycle it is reporting on
        }
    }
}

/*
 * Record how a job ended. The status is the outcome of the run that just happened; the error
 * is sticky and survives later successes, because the run that failed is usually long gone by
 * the time anyone goes looking. Maintenance > Cron clears it. A failed run keeps when the first
 * of the failed runs in a row started (database 4.7.8), and any other outcome lets it go - Cron
 * Watch goes by it (functions/cron_health.php).
 */
function cronJobFinished($mysqli, string $job_name, string $status, ?float $duration = null, ?string $error = null): void
{
    $name = escapeSql($job_name);
    $status = escapeSql(substr($status, 0, 200));
    $finished_at = date('Y-m-d H:i:s');
    $duration_sql = $duration === null ? 'NULL' : "'" . number_format($duration, 2, '.', '') . "'";

    $error_sql = '';
    if ($error !== null) {
        $error_text = escapeSql(substr($error, 0, 1000));
        $error_sql = ", cron_job_last_error = '$error_text', cron_job_last_error_at = '$finished_at'";
    }

    // This is the failure path. A job that killed the database connection - a long backup
    // whose idle connection was closed, a server restart mid-cycle - must not have its
    // bookkeeping throw on top, or an uncaught mysqli_sql_exception ends the dispatch and
    // no record of the original failure survives anywhere.
    if (function_exists('backupDbEnsure')) {
        $mysqli = backupDbEnsure($mysqli);
    }

    try {
        $failing_sql = !settingsDatabaseAtLeast('4.7.8') ? ''
            : ($status === 'Failed' ? ', cron_job_failing_since = IFNULL(cron_job_failing_since, cron_job_last_run_at)' : ', cron_job_failing_since = NULL');
        mysqli_query($mysqli, "UPDATE cron_jobs SET
            cron_job_last_finished_at = '$finished_at',
            cron_job_last_status = '$status',
            cron_job_last_duration = $duration_sql
            $error_sql
            $failing_sql
            WHERE cron_job_name = '$name'");
    } catch (Throwable $e) {
        echo "Cron: could not record the outcome of '$job_name' - " . $e->getMessage() . "\n";
    }
}

// A restore is replacing the database (functions/backup_restore.php) - no job may write to tables
// being replaced. The dispatch that runs the restore carries on; the ones that start meanwhile stop
// here, and the first after it runs everything that came due.
if (backupRestoreInProgress()) {
    echo "Cron: a restore is running - nothing else runs until it's done.\n";
    exit;
}

// Proof the crontab is firing, recorded before any job runs. Maintenance > Cron reads it to tell
// "no job was due" apart from "nothing has run this since the server was rebuilt".
mysqli_query($mysqli, "UPDATE settings SET config_cron_last_dispatch_at = '" . date('Y-m-d H:i:s') . "' WHERE company_id = 1");

// And one a job's script run on its own can see without the database - while it's fresh, such a run steps
// aside and leaves this to run the job (cron/includes/cron_lock.php)
@touch(cronLockDispatchBeat());

// Best effort: ask the server not to hang up while a long job is quiet.
if (function_exists('backupDbHoldOpen')) {
    backupDbHoldOpen($mysqli);
}

// A fatal error inside a job cannot be caught, and it takes the rest of the cycle with it.
// Recording which job was running at the time is the only trace of that left behind.
$cron_dispatch_running = null;
$cron_dispatch_started = null;

/*
 * A job may end the cycle after itself by setting this to true. The application update does:
 * once it has replaced the files on disk, every job still to come would be loaded into a
 * process running the release from before. The next minute's dispatch runs them all against
 * one version of the code.
 */
$cron_dispatch_stop_cycle = false;

/*
 * The jobs with a row, and those asked to Run Now - read once, for the jobs not in use: one of those
 * isn't locked, claimed or loaded (includes/cron_jobs.php), only given its row the first time, so
 * Maintenance > Cron can change it, and run when somebody asks.
 */
$cron_dispatch_rows = [];
$cron_dispatch_result = mysqli_query($mysqli, "SELECT cron_job_name, cron_job_run_now, " . (cronOutsideReady() ? 'cron_job_outside_at' : 'NULL AS cron_job_outside_at') . " FROM cron_jobs");
while ($cron_dispatch_result && ($cron_dispatch_row = mysqli_fetch_assoc($cron_dispatch_result))) {
    $cron_dispatch_rows[$cron_dispatch_row['cron_job_name']] = ['run_now' => intval($cron_dispatch_row['cron_job_run_now']), 'outside_at' => $cron_dispatch_row['cron_job_outside_at']];
}

register_shutdown_function(function () use (&$cron_dispatch_running, &$cron_dispatch_started, $mysqli) {
    if ($cron_dispatch_running === null) {
        return;
    }

    $error = error_get_last();
    $reason = $error['message'] ?? 'ended unexpectedly';
    $duration = $cron_dispatch_started === null ? null : microtime(true) - $cron_dispatch_started;

    cronJobFinished($mysqli, $cron_dispatch_running, 'Failed', $duration, $reason);
});

foreach (cronJobRegistry() as $cron_dispatch_job) {

    $cron_dispatch_path = realpath(__DIR__ . '/' . $cron_dispatch_job['script']);

    if ($cron_dispatch_path === false) {
        // A job listed in the registry with no script behind it is a mistake worth hearing about
        echo "Cron: job '{$cron_dispatch_job['name']}' points at {$cron_dispatch_job['script']}, which does not exist.\n";
        continue;
    }

    // A run of its script on its own stepped aside for this one since we last looked - an old crontab line
    $cron_dispatch_outside = @filemtime(cronLockOutsideFile($cron_dispatch_path));
    if ($cron_dispatch_outside) {
        cronJobNoteOutside($mysqli, $cron_dispatch_job, $cron_dispatch_outside, $cron_dispatch_rows);
    }

    // Nothing to do here - its feature is off or not set up - so it isn't run at all, unless asked to
    if (empty($cron_dispatch_rows[$cron_dispatch_job['name']]['run_now']) && cronJobNotInUse($cron_dispatch_job) !== '') {
        if (!isset($cron_dispatch_rows[$cron_dispatch_job['name']])) {
            cronJobRegister($mysqli, $cron_dispatch_job);
        }
        continue;
    }

    // Locked before the schedule is consulted: if the previous run of this job is still
    // going there is nothing to decide, and its claim already stands.
    $cron_dispatch_lock = cronLockAcquire($cron_dispatch_path);
    if ($cron_dispatch_lock === null) {
        // A lock file another user made - this job fails, saying which, and the rest of the cycle runs
        cronJobLockFailed($mysqli, $cron_dispatch_job, cronLockFileProblem($cron_dispatch_path));
        continue;
    }
    if ($cron_dispatch_lock === false) {
        // Taken by its script run on its own, unattended - an old crontab line, before this cycle's heartbeat
        // was there for it to see - is worth saying; one run by hand, or still going from before, isn't
        if (cronLockHolder($cron_dispatch_path) === 'direct') {
            cronJobNoteOutside($mysqli, $cron_dispatch_job, time(), $cron_dispatch_rows);
        }
        continue;
    }

    // A managed instance its manager has made read-only or suspended runs only the jobs that
    // keep it looked after (MANAGED_KEEP_JOBS) - the rest wait, due, until it's active again.
    // Asked for each job, as the Manager Check-in job at the top of the list can change it.
    $cron_dispatch_mode = managedMode();
    $cron_dispatch_paused = $cron_dispatch_mode !== 'active' && !in_array($cron_dispatch_job['name'], MANAGED_KEEP_JOBS[$cron_dispatch_mode] ?? [], true)
        ? 'Paused - this ITFlow is ' . ($cron_dispatch_mode === 'suspended' ? 'suspended' : 'read-only') . ' by its manager' : '';

    if (!cronJobClaim($mysqli, $cron_dispatch_job, $cron_dispatch_paused)) {
        cronLockRelease($cron_dispatch_lock);
        continue;
    }

    $cron_dispatch_running = $cron_dispatch_job['name'];
    $cron_dispatch_started = microtime(true);

    // Every job runs in this one process on this one connection, and a job that spends
    // minutes on network or file work without querying leaves it idle long enough for a
    // server with a short wait_timeout to close it. The next job then dies on a connection
    // it never touched. Re-establish before each one so a quiet job cannot poison the rest
    // of the cycle.
    if (function_exists('backupDbEnsure')) {
        $mysqli = backupDbEnsure($mysqli);
    }

    try {
        require_once $cron_dispatch_path;
        cronJobFinished($mysqli, $cron_dispatch_job['name'], 'Completed', microtime(true) - $cron_dispatch_started);
    } catch (CronJobStopped $e) {
        // The job ended itself early - disabled in settings, nothing configured, nothing to do. One that
        // stopped with an error code (the mail server turned it away, say) failed, and shows as Failed
        $reason = trim($e->getMessage());
        if ($e->getCode() !== 0) {
            try {
                logApp("Cron", "error", "Cron job {$cron_dispatch_job['name']} stopped with an error" . ($reason === '' ? '' : ": $reason"));
            } catch (Throwable $log_e) {
                // Logging the failure must never become a second, fatal failure
            }
            cronJobFinished($mysqli, $cron_dispatch_job['name'], 'Failed', microtime(true) - $cron_dispatch_started, $reason === '' ? 'Stopped with an error - see App Logs' : $reason);
        } else {
            cronJobFinished($mysqli, $cron_dispatch_job['name'], $reason === '' ? 'Stopped' : "Stopped: $reason", microtime(true) - $cron_dispatch_started);
        }
    } catch (Throwable $e) {
        // One job throwing is not a reason to skip the rest of the cycle
        echo "Cron: job '{$cron_dispatch_job['name']}' failed - " . $e->getMessage() . "\n";
        try {
            logApp("Cron", "error", "Cron job {$cron_dispatch_job['name']} failed: " . $e->getMessage());
        } catch (Throwable $log_e) {
            // Logging the failure must never become a second, fatal failure
        }
        cronJobFinished($mysqli, $cron_dispatch_job['name'], 'Failed', microtime(true) - $cron_dispatch_started, $e->getMessage());
    }

    $cron_dispatch_running = null;
    $cron_dispatch_started = null;

    cronLockRelease($cron_dispatch_lock);

    if ($cron_dispatch_stop_cycle) {
        echo "Cron: '{$cron_dispatch_job['name']}' ended the cycle - the next dispatch picks up the rest.\n";
        break;
    }
}
