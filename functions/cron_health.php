<?php

/*
 * ITFlow - Cron health
 *
 * Is cron running, and is every job that's on keeping up? Maintenance > Cron
 * already records each job's last run, how it went and its error (cron_jobs);
 * this reads them and says so:
 *   - an email when a job keeps failing, gets stuck or falls behind, again once
 *     a day while it lasts, and when it's fixed (the Cron Watch job, cron/cron_watch.php),
 *   - a health address for an uptime monitor (/health.php) - the only thing
 *     that can tell anyone cron itself has stopped, since cron sends the email.
 *
 * Settings (database 3.7.9): config_cron_alert_to (addresses; empty = every
 * active admin - the alerts are always emailed, a switch until 4.4.8),
 * config_cron_health_key (the health address's key) and config_cron_alert_state
 * (JSON: 'sent' - each problem's key => when it was last emailed; 'waiting' -
 * each job that's on but has never run => since when). Set on Maintenance >
 * Cron's Alerts card (admin/post/cron.php).
 */

// A job still running after this many minutes counts as stuck
const CRON_HEALTH_STUCK_MINUTES = 120;
// A job on an interval counts as failed once its runs have failed in a row for this long, or for its interval when that's longer
const CRON_HEALTH_FAILING_MINUTES = 15;
// A job run by something other than cron.php is said so for this long after the last time - a day and a bit, for a nightly line
const CRON_HEALTH_OUTSIDE_HOURS = 26;

// The dispatcher writes its heartbeat every minute - older than this and cron isn't running
const CRON_HEALTH_HEARTBEAT_SECONDS = 300;

/** Whether the 3.7.9 update has run - the alert settings are there. */
function cronHealthReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '3.7.9', '>=');
    }
    return $ready;
}

/** The cron settings this reads, fresh from the database (a job runs in a long process). */
function cronHealthSettings() {
    global $mysqli;
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_enable_cron, config_cron_last_dispatch_at,
        config_cron_alert_to, config_cron_health_key, config_cron_alert_state FROM settings WHERE company_id = 1"));
    $state = json_decode((string) ($row['config_cron_alert_state'] ?? ''), true);
    $state = is_array($state) ? $state : [];
    $row['state'] = ['sent' => (array) ($state['sent'] ?? []), 'waiting' => (array) ($state['waiting'] ?? [])];
    return $row;
}

function cronHealthSaveState(array $state) {
    global $mysqli;
    $json = escapeSql(json_encode(['sent' => (object) $state['sent'], 'waiting' => (object) $state['waiting']]));
    mysqli_query($mysqli, "UPDATE settings SET config_cron_alert_state = '$json' WHERE company_id = 1");
}

/*
 * The switched-on jobs cron is expected to run, with their rows: name => row + label.
 * A job a manager has paused (a read-only or suspended managed instance) isn't expected to,
 * nor one with nothing to do here (cronJobNotInUse(), includes/cron_jobs.php).
 */
function cronHealthJobs() {
    global $mysqli;
    require_once __DIR__ . '/../includes/cron_jobs.php';
    $mode = managedMode();
    $kept = $mode === 'active' ? null : (MANAGED_KEEP_JOBS[$mode] ?? []);
    $rows = [];
    $result = mysqli_query($mysqli, "SELECT cron_job_name, cron_job_schedule, cron_job_interval_minutes, cron_job_daily_at, cron_job_last_run_at,
        cron_job_last_status, cron_job_last_error, cron_job_last_error_at, " . (cronOutsideReady() ? 'cron_job_outside_at' : 'NULL AS cron_job_outside_at') . ",
        " . (settingsDatabaseAtLeast('4.7.8') ? 'cron_job_failing_since' : 'NULL AS cron_job_failing_since') . " FROM cron_jobs WHERE cron_job_enabled = 1");
    while ($row = mysqli_fetch_assoc($result)) {
        $rows[$row['cron_job_name']] = $row;
    }
    $jobs = [];
    foreach (cronJobRegistry() as $entry) {
        if (!isset($rows[$entry['name']]) || ($kept !== null && !in_array($entry['name'], $kept, true)) || cronJobNotInUse($entry) !== '') {
            continue;
        }
        $jobs[$entry['name']] = $rows[$entry['name']] + ['label' => $entry['label']];
    }
    return $jobs;
}

/*
 * Whether a job has gone too long without a run. An interval job may miss one
 * run - late is past two intervals, and never less than ten minutes over. A
 * daily job is late two hours after its time went by without a run.
 */
function cronHealthOverdue(array $job) {
    $last_run = $job['cron_job_last_run_at'] ? strtotime($job['cron_job_last_run_at']) : 0;
    if ($job['cron_job_schedule'] === 'Daily') {
        $occurrence = strtotime(date('Y-m-d') . ' ' . substr((string) $job['cron_job_daily_at'], 0, 5) . ':00');
        if ($occurrence > time()) {
            $occurrence -= 86400;
        }
        return $last_run < $occurrence && time() - $occurrence > 2 * 3600;
    }
    $interval = max(1, intval($job['cron_job_interval_minutes']));
    return time() - $last_run > ($interval + max(10, $interval)) * 60;
}

/** The longest a job may wait for its first run, in seconds - as long as it may go between runs. */
function cronHealthFirstRunGap(array $job) {
    if ($job['cron_job_schedule'] === 'Daily') {
        return 26 * 3600;
    }
    $interval = max(1, intval($job['cron_job_interval_minutes']));
    return ($interval + max(10, $interval)) * 60;
}

/*
 * What's wrong, as a list of problems - empty when all is well. Each:
 *   key     the same for as long as the problem lasts (what the emails go by)
 *   job     the job's name, or '' for cron itself
 *   label   the job's label, or 'Cron'
 *   kind    not_running, off, failed, stuck or overdue
 *   text    a sentence for people
 *   detail  the job's error, or ''
 * $fresh reads again - the answer is kept for the rest of the request.
 */
function cronHealthProblems($fresh = false) {
    static $problems = null;
    if ($problems !== null && !$fresh) {
        return $problems;
    }
    $problems = [];
    if (!cronHealthReady()) {
        return $problems;
    }

    $settings = cronHealthSettings();
    $heartbeat = $settings['config_cron_last_dispatch_at'] ?? null;
    $running = $heartbeat && time() - strtotime($heartbeat) < CRON_HEALTH_HEARTBEAT_SECONDS;
    if (!$running) {
        $problems[] = ['key' => 'not_running', 'job' => '', 'label' => 'Cron', 'kind' => 'not_running', 'detail' => '',
            'text' => ($heartbeat ? 'Cron isn\'t running - it last ran ' . timeAgo($heartbeat) . '.' : 'Cron has never run on this server.')
                . ' No email goes out, no email becomes a ticket and nothing is invoiced until it does.'];
    }
    if (intval($settings['config_enable_cron'] ?? 0) !== 1) {
        // Every job stops itself, so none of them is late either
        $problems[] = ['key' => 'off', 'job' => '', 'label' => 'Cron', 'kind' => 'off', 'detail' => '',
            'text' => 'Cron is switched off on Maintenance > Cron - every job stops itself until it\'s turned back on.'];
        return $problems;
    }

    // Old crontab lines that run job scripts on their own, and jobs found run that way
    $outside = cronOutsideJobs();
    $stray = cronStrayLines();
    if ($stray) {
        $problems[] = ['key' => 'stray:' . md5(json_encode(array_column($stray, 'text'))), 'job' => '', 'label' => 'Cron', 'kind' => 'stray',
            'text' => cronStrayText($stray),
            'detail' => implode("\n", array_map(function ($line) { return $line['file'] . ' line ' . $line['line'] . ': ' . $line['text']; }, $stray))];
    }
    $stray_jobs = array_filter(array_column($stray, 'job'));
    foreach ($outside as $name => $job) {
        if (!in_array($name, $stray_jobs, true)) {
            $problems[] = ['key' => "outside:$name", 'job' => $name, 'label' => $job['label'], 'kind' => 'outside', 'detail' => '',
                'text' => $job['label'] . ' is started by something other than cron.php too - last ' . timeAgo($job['at'])
                    . '. A crontab line from before 26.08, most likely - crontab -l, as root and as ' . cronFilesOwner() . '. Take it out: cron.php runs it now.'];
        }
    }

    foreach (cronHealthJobs() as $name => $job) {
        $label = $job['label'];
        $status = (string) $job['cron_job_last_status'];

        if (!$job['cron_job_last_run_at']) {
            // Never run: late once it has waited longer than it may go between runs, counted from when the
            // Cron Watch job first saw it waiting (cron_jobs keeps no "switched on since")
            $waiting = intval($settings['state']['waiting'][$name] ?? 0);
            if ($running && $waiting && time() - $waiting > cronHealthFirstRunGap($job)) {
                $problems[] = ['key' => "never:$name", 'job' => $name, 'label' => $label, 'kind' => 'overdue', 'detail' => '',
                    'text' => "$label hasn't run yet - it has waited " . preg_replace('/ ago$/', '', timeAgo(date('Y-m-d H:i:s', $waiting))) . ' for its first run.'];
            }
            continue;
        }

        if ($status === 'Failed') {
            // A job on an interval that fails once and works the next time - a busy mail server, a passing network
            // hiccup - isn't a problem yet. It is once its runs have failed in a row for CRON_HEALTH_FAILING_MINUTES,
            // or for its interval when that's longer: Cron Watch runs after the other jobs, so by then the next run
            // has come round and failed too (the 30 seconds are the dispatcher's own slack). A daily job is on its
            // first failure. One with no start - a failure from before the 4.7.8 update - is too
            $since = $job['cron_job_failing_since'] ? strtotime($job['cron_job_failing_since']) : 0;
            if ($job['cron_job_schedule'] === 'Daily' || !$since) {
                $text = "$label failed " . timeAgo($job['cron_job_last_error_at'] ?: $job['cron_job_last_run_at']) . '.';
            } elseif (time() - $since >= max(CRON_HEALTH_FAILING_MINUTES, intval($job['cron_job_interval_minutes'])) * 60 - 30) {
                $text = "$label has failed every run for " . preg_replace('/ ago$/', '', timeAgo($job['cron_job_failing_since'])) . '.';
            } else {
                continue;
            }
            $problems[] = ['key' => "failed:$name", 'job' => $name, 'label' => $label, 'kind' => 'failed', 'text' => $text,
                'detail' => mb_substr(trim((string) $job['cron_job_last_error']), 0, 500)];
        } elseif ($status === 'Running' && time() - strtotime($job['cron_job_last_run_at']) > CRON_HEALTH_STUCK_MINUTES * 60) {
            $problems[] = ['key' => "stuck:$name", 'job' => $name, 'label' => $label, 'kind' => 'stuck', 'detail' => '',
                'text' => "$label started " . timeAgo($job['cron_job_last_run_at']) . ' and is still running - it may have stopped part way.'];
        } elseif ($running && cronHealthOverdue($job) && !isset($outside[$name])) {
            // Behind because something else runs it is said above, as what it is
            // Late only means something while cron is running - otherwise "isn't running" says it all
            $problems[] = ['key' => "overdue:$name", 'job' => $name, 'label' => $label, 'kind' => 'overdue', 'detail' => '',
                'text' => "$label is behind - it last ran " . timeAgo($job['cron_job_last_run_at']) . '.'];
        }
    }
    return $problems;
}

/** Who the alerts go to: name keyed by address - the addresses set, or every active admin with one. */
function cronHealthRecipients($to = null) {
    global $mysqli;
    $to = $to ?? (string) (cronHealthReady() ? (cronHealthSettings()['config_cron_alert_to'] ?? '') : '');
    $set = cronHealthAddresses($to)[0];
    if ($set) {
        return array_fill_keys($set, '');
    }
    $recipients = [];
    $result = mysqli_query($mysqli, "SELECT user_name, user_email FROM users JOIN user_roles ON role_id = user_role_id
        WHERE role_is_admin = 1 AND user_type = 1" . serviceAccountsOutSql() . " AND user_status = 1 AND user_archived_at IS NULL ORDER BY user_name");
    while ($row = mysqli_fetch_assoc($result)) {
        if (filter_var($row['user_email'], FILTER_VALIDATE_EMAIL)) {
            $recipients[$row['user_email']] = $row['user_name'];
        }
    }
    return $recipients;
}

/** Addresses typed with commas, semicolons or spaces between: [good, not addresses]. */
function cronHealthAddresses($text) {
    $good = $bad = [];
    foreach (preg_split('/[\s,;]+/', trim((string) $text)) as $address) {
        if ($address === '') {
            continue;
        }
        if (filter_var($address, FILTER_VALIDATE_EMAIL)) {
            $good[strtolower($address)] = $address;
        } else {
            $bad[] = $address;
        }
    }
    return [array_values($good), $bad];
}

/** Queue an alert to everyone it goes to - or to $to's addresses (a test of ones typed). Returns how many it was queued for. */
function cronHealthMail($subject, array $email, $to = null) {
    global $config_base_url;
    $to = $to ?? (string) (cronHealthSettings()['config_cron_alert_to'] ?? '');
    $footnote = cronHealthAddresses($to)[0] ? 'This address is set to get cron alerts on Maintenance > Cron.' : 'You get this as an admin of ITFlow - Maintenance > Cron says who cron alerts go to.';
    $recipients = [];
    foreach (cronHealthRecipients($to) as $address => $name) {
        $recipients[] = ['email' => $address, 'name' => $name, 'footnote' => $footnote];
    }
    if (!$recipients) {
        return 0;
    }
    $email += ['kind' => 'Cron', 'button' => ['label' => 'Open Maintenance > Cron', 'url' => 'https://' . $config_base_url . '/admin/cron.php']];
    return count(emailQueue($recipients, $subject, $email));
}

/** "1 problem", "3 problems". */
function cronHealthProblemsText(array $problems) {
    $n = count($problems);
    return $n . ' ' . ($n === 1 ? 'problem' : 'problems');
}

/*
 * The Cron Watch job: email about problems that are new, still there a day
 * later, or gone. Cron is running when this runs, so "isn't running" never
 * comes up here - that's what the health address is for. Also notes when it
 * first saw each job waiting for its first run. Returns lines for the log.
 */
function cronHealthWatch() {
    $settings = cronHealthSettings();
    $state = $settings['state'];

    // Jobs that are on and have never run: since when (kept), the rest let go
    $waiting = [];
    foreach (cronHealthJobs() as $name => $job) {
        if (!$job['cron_job_last_run_at']) {
            $waiting[$name] = intval($state['waiting'][$name] ?? 0) ?: time();
        }
    }
    $state['waiting'] = $waiting;
    cronHealthSaveState($state);

    $problems = array_values(array_filter(cronHealthProblems(true), function ($problem) {
        return $problem['kind'] !== 'not_running' && $problem['job'] !== 'cron_watch';
    }));

    $now = time();
    $new = $reminders = $sent = [];
    foreach ($problems as $problem) {
        $last = intval($state['sent'][$problem['key']] ?? 0);
        if (!$last) {
            $new[] = $problem;
            $sent[$problem['key']] = $now;
        } elseif ($now - $last >= 86400) {
            $reminders[] = $problem;
            $sent[$problem['key']] = $now;
        } else {
            $sent[$problem['key']] = $last;
        }
    }
    $fixed = array_diff_key($state['sent'], $sent);
    $state['sent'] = $sent;
    cronHealthSaveState($state);

    if (!$new && !$reminders && !$fixed) {
        return [$problems ? cronHealthProblemsText($problems) . ', already emailed' : 'All well'];
    }
    if (!emailReady()) {
        return ['No mail server is set up - ' . cronHealthProblemsText($problems)];
    }

    $count = cronHealthAlert($new, $reminders, count($fixed), count($problems));
    return ['Emailed ' . $count . ' - new ' . count($new) . ', reminders ' . count($reminders) . ', fixed ' . count($fixed)];
}

/*
 * The alert email: the problems that are new and those still there a day
 * later, how many were fixed, and how many there are now - an all clear when
 * none. Returns how many it was queued for.
 */
function cronHealthAlert(array $new, array $reminders, $fixed, $total) {
    $list = function (array $items) {
        $html = '<ul>';
        foreach ($items as $problem) {
            $html .= '<li>' . escapeHtml($problem['text']) . ($problem['detail'] !== '' ? '<br><small>' . escapeHtml($problem['detail']) . '</small>' : '') . '</li>';
        }
        return $html . '</ul>';
    };
    if (!$total) {
        return cronHealthMail('ITFlow cron: all clear', [
            'tone' => 'success', 'title' => 'Cron: all clear',
            'intro' => ['Every cron job is keeping up again - nothing needs looking at.'],
        ]);
    }
    $content = '';
    if ($new) {
        $content .= '<p><strong>New:</strong></p>' . $list($new);
    }
    if ($reminders) {
        $content .= '<p><strong>Still not fixed:</strong></p>' . $list($reminders);
    }
    if ($fixed) {
        $content .= '<p><strong>Fixed since the last email:</strong> ' . $fixed . ' problem' . ($fixed === 1 ? '' : 's') . '.</p>';
    }
    return cronHealthMail("ITFlow cron needs attention ($total)", [
        'tone' => 'danger', 'title' => 'Cron needs attention',
        'intro' => [$total === 1 ? 'A cron job on ITFlow needs looking at.' : "$total cron jobs on ITFlow need looking at."],
        'content' => $content,
    ]);
}

/** The key in the health address - made the first time it's asked for, or new with $renew. */
function cronHealthKey($renew = false) {
    global $mysqli;
    $key = (string) (cronHealthSettings()['config_cron_health_key'] ?? '');
    if ($key === '' || $renew) {
        $key = bin2hex(random_bytes(20));
        mysqli_query($mysqli, "UPDATE settings SET config_cron_health_key = '$key' WHERE company_id = 1");
    }
    return $key;
}

function cronHealthUrl() {
    global $config_base_url;
    return 'https://' . $config_base_url . '/health.php?key=' . cronHealthKey();
}

/** Whether the 4.4.2 update has run - cron_jobs.cron_job_outside_at is there. */
function cronOutsideReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.4.2', '>=');
    }
    return $ready;
}

/*
 * The jobs found run by something other than cron.php in the last CRON_HEALTH_OUTSIDE_HOURS - an old
 * crontab line that runs the job's script on its own (cron/includes/cron_lock.php): name => ['label', 'at'].
 * Whether the job is on or off - a line that runs a job switched off is the point.
 */
function cronOutsideJobs() {
    global $mysqli;
    if (!cronOutsideReady()) {
        return [];
    }
    require_once __DIR__ . '/../includes/cron_jobs.php';
    $registry = cronJobRegistryByName();
    $since = date('Y-m-d H:i:s', time() - CRON_HEALTH_OUTSIDE_HOURS * 3600);
    $jobs = [];
    $result = mysqli_query($mysqli, "SELECT cron_job_name, cron_job_outside_at FROM cron_jobs WHERE cron_job_outside_at > '$since'");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        if (isset($registry[$row['cron_job_name']])) {
            $jobs[$row['cron_job_name']] = ['label' => $registry[$row['cron_job_name']]['label'], 'at' => $row['cron_job_outside_at']];
        }
    }
    return $jobs;
}

/*
 * Lines in the system's cron files - /etc/crontab and /etc/cron.d - that run one of this install's job scripts
 * on its own: a script in cron/ other than cron.php, or the scripts/cron*.php and cron_*.php from before 26.08.
 * The install script wrote them to /etc/cron.d/itflow, and since 26.08 cron.php runs every job, so they only run
 * the job a second time, outside its schedule and its Off switch. Each: file, line (from 1), text, script (as the
 * line names it), job and label (the job it is for), gone (the script isn't there any more - the line only errors).
 * The script is named from the install's folder - /var/www/itflow/cron/x.php, or cd /var/www/itflow && php
 * cron/x.php - so someone's own scripts elsewhere in it, like custom/cron_backup.php or cron/custom/, are theirs
 * to run. So is a cron_*.php of their own kept where the old ones were: one that is there and runs no job.
 * A file cron itself skips - a name
 * with a dot, like itflow.bak - isn't read, and nor is anything this user can't read (users' own crontabs).
 * $files is for tests.
 */
function cronStrayLines(?array $files = null) {
    $root = dirname(__DIR__);
    $roots = array_values(array_unique(array_filter([$root, (string) realpath($root)])));
    if ($files === null) {
        $files = ['/etc/crontab'];
        foreach ((@scandir('/etc/cron.d') ?: []) as $name) {
            if (preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
                $files[] = "/etc/cron.d/$name";
            }
        }
    }
    require_once __DIR__ . '/../includes/cron_jobs.php';
    $by_script = [];
    foreach (cronJobRegistry() as $job) {
        $by_script[$job['script']] = $job;
    }
    // scripts/cron.php was the nightly work's
    $by_script['cron.php'] = $by_script['nightly_tasks.php'] ?? null;
    $script = '(cron/(?!cron\.php\b)[A-Za-z0-9_]+\.php|scripts/cron[A-Za-z0-9_]*\.php|cron_[A-Za-z0-9_]+\.php)';
    $found = [];
    foreach ($files as $file) {
        if (!@is_file($file) || !@is_readable($file)) {
            continue;
        }
        foreach ((@file($file, FILE_IGNORE_NEW_LINES) ?: []) as $i => $text) {
            $text = trim($text);
            if ($text === '' || $text[0] === '#') {
                continue;
            }
            foreach ($roots as $install) {
                $at = preg_quote(rtrim($install, '/'), '#');
                // From this install's folder - /var/www/itflow/cron/x.php, or cd /var/www/itflow && php cron/x.php - not /var/www/itflow2's
                if (!preg_match('#' . $at . '/' . $script . '#', $text, $match)
                    && !preg_match('#(?:^|[\s;&|])cd\s+["\']?' . $at . '/?["\']?(?=[\s;&|]|$).*?[\s"\'](?:\./)?' . $script . '#', $text, $match)) {
                    continue;
                }
                // cron/mail_queue.php, or what it was called before: scripts/cron_mail_queue.php, cron_mail_queue.php
                $job = $by_script[preg_replace('#^(?:cron/|scripts/)?(?:cron_)?#', '', $match[1])] ?? null;
                $gone = !is_file(rtrim($install, '/') . '/' . $match[1]);
                if (!$job && !$gone && strpos($match[1], 'cron/') !== 0) {
                    continue;
                }
                $found[] = ['file' => $file, 'line' => $i + 1, 'text' => mb_substr($text, 0, 300), 'script' => $match[1],
                    'job' => $job['name'] ?? '', 'label' => $job['label'] ?? '', 'gone' => $gone];
                break;
            }
        }
    }
    return $found;
}

/* What cronStrayLines() found, in a sentence: which file and lines, and what they run. */
function cronStrayText(array $stray) {
    $by_file = [];
    foreach ($stray as $line) {
        $by_file[$line['file']][] = 'line ' . $line['line'] . ' (' . cronStrayWhat($line) . ')';
    }
    $where = [];
    foreach ($by_file as $file => $lines) {
        $where[] = $file . ' ' . implode(', ', $lines);
    }
    return 'Old cron lines run ITFlow\'s jobs on their own, besides cron.php: ' . implode('; ', $where)
        . '. Take them out - cron.php runs every job now. While it runs they step aside, but whenever it doesn\'t, they run their jobs outside the schedules and switches on Maintenance > Cron.';
}

/* The user that owns ITFlow's files - who cron should run as. */
function cronFilesOwner() {
    $owner = @fileowner(dirname(__DIR__) . '/cron/cron.php');
    if ($owner !== false && function_exists('posix_getpwuid')) {
        return (string) (posix_getpwuid($owner)['name'] ?? 'the user that owns ITFlow\'s files');
    }
    return 'the user that owns ITFlow\'s files';
}

/* What a stray line is for: "Mail Queue", or "an old Mail Queue script that no longer exists - it only errors". */
function cronStrayWhat(array $line) {
    if (!$line['gone']) {
        return $line['label'] !== '' ? $line['label'] : $line['script'];
    }
    return 'an old ' . ($line['label'] !== '' ? $line['label'] . ' ' : '') . 'script that no longer exists - it only errors';
}
