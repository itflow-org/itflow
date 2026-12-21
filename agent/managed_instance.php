<?php

/*
 * Managed Instances (Support) > one instance. At the top, how it is - waiting to connect,
 * checking in or gone quiet - with what can be done to it: sign in as support, update it,
 * check for updates, make it read-only or suspend it. Under that, what needs a look from its
 * last report, the connection code while it's waiting for one, its errors, its backups - to delete,
 * with how they're made and whether that's set here - who holds its seats, its history
 * a day at a time over 30 days, 90 days or a year (managedInstanceHistory()), and what it has
 * been asked and how that went; alongside, what this manager sets for it and what it reported
 * about itself.
 *
 * A connection code shows once, on the page its making redirects to - only its hash is kept
 * (managedInstanceNewCode()). The handlers are agent/post/managed_instances.php. What each
 * agent can do here goes by their Support access (managedCan()).
 */

// If client_id is in URI then show client Side Bar and client header
if (isset($_GET['client_id'])) {
    require_once "includes/inc_all_client.php";
    $client_url = "client_id=$client_id&";
} else {
    require_once "includes/inc_all.php";
    $client_url = '';
}

enforceUserPermission('module_support');

// Off unless config.php turns it on - the list says how
if (!managerEnabled() || !settingsColumnExists($mysqli, 'config_manager_keys')) {
    redirect('managed_instances.php');
}

$instance_id = intval($_GET['id'] ?? 0);
$row = managedInstanceRow($instance_id);

// Not one of the clients this agent can reach, or another client's than the page's - as if it weren't there
if ($row && ((intval($row['managed_instance_client_id']) && !hasClientAccess($row['managed_instance_client_id']))
    || ($client_url && intval($row['managed_instance_client_id']) !== intval($client_id)))) {
    $row = null;
}

if (!$row) { ?>
    <div class="alert alert-secondary"><i class="fas fa-fw fa-question-circle me-2"></i>That instance is gone - it may have been deleted. <a href="managed_instances.php<?= $client_url ? "?client_id=$client_id" : '' ?>" class="alert-link">Managed Instances</a></div>
    <?php
    require_once "../includes/footer.php";
    exit;
}

$name = escapeHtml($row['managed_instance_name']);
$page_title = $row['managed_instance_name'];
$removed = !empty($row['managed_instance_archived_at']);
$health = managedInstanceHealth($row);
// The tickets its problems are on (managerIssueTickets())
$issue_tickets = managedInstanceIssueTickets($instance_id);
$state = $health['state'];
$report = $health['report'];
$app = (array) ($report['app'] ?? []);
$update = (array) ($report['update'] ?? []);
$agents = (array) ($report['agents'] ?? []);
$backup = (array) ($report['backup'] ?? []);
$cron = (array) ($report['cron'] ?? []);
$disk = (array) ($report['disk'] ?? []);
$url = (string) $row['managed_instance_url'];
$mode = (string) $row['managed_instance_mode'];
$seat_limit = intval($row['managed_instance_seat_limit']);
$csrf = $_SESSION['csrf_token'];
$connected = !empty($row['managed_instance_secret_hash']);
$client_id = intval($row['managed_instance_client_id']);

// A code made a moment ago - shown this once
$new_code = (string) ($_SESSION['managed_instance_code'][$instance_id] ?? '');
unset($_SESSION['managed_instance_code'][$instance_id]);

$worst = $health['issues'][0][0] ?? '';
$hero = match (true) {
    $removed => ['tone' => 'secondary', 'icon' => 'fa-unlink'],
    $state === 'pending' => ['tone' => 'secondary', 'icon' => 'fa-plug'],
    $state === 'waiting' => ['tone' => 'warning', 'icon' => 'fa-hourglass-half'],
    $state === 'offline' => ['tone' => 'danger', 'icon' => 'fa-server'],
    $worst === 'danger' => ['tone' => 'danger', 'icon' => 'fa-server'],
    $worst === 'warning' => ['tone' => 'warning', 'icon' => 'fa-server'],
    default => ['tone' => 'success', 'icon' => 'fa-server'],
};

// What it has been asked, newest first
$commands = [];
$sql = mysqli_query($mysqli, "SELECT * FROM managed_instance_commands WHERE managed_command_instance_id = $instance_id
    ORDER BY managed_command_created_at DESC, managed_command_id DESC LIMIT 15");
while ($command = mysqli_fetch_assoc($sql)) {
    $commands[] = $command;
}
$waiting = (bool) array_filter($commands, function ($command) {
    return in_array($command['managed_command_status'], ['queued', 'sent', 'running'], true);
});
$updating = (bool) array_filter($commands, function ($command) {
    return $command['managed_command'] === 'update_now' && in_array($command['managed_command_status'], ['queued', 'sent', 'running'], true);
});

$can_act = !$removed && $connected && $url !== '' && managedCan(2);

$status_pill = function (string $status) {
    $tone = ['queued' => 'secondary', 'sent' => 'info', 'running' => 'primary', 'done' => 'success', 'failed' => 'danger', 'cancelled' => 'secondary'][$status] ?? 'secondary';
    $words = ['queued' => 'Waiting for its check-in', 'sent' => 'Sent', 'running' => 'Running', 'done' => 'Done', 'failed' => 'Failed', 'cancelled' => 'Cancelled'][$status] ?? $status;
    return '<span class="badge rounded-pill bg-' . $tone . '-subtle text-' . $tone . '-emphasis border border-' . $tone . '-subtle fw-normal">' . escapeHtml($words) . '</span>';
};

$fact = function (string $label, string $value_html) {
    return '<li class="list-group-item d-flex justify-content-between gap-3"><span class="text-body-secondary text-nowrap">' . $label . '</span><span class="text-end min-w-0">' . $value_html . '</span></li>';
};
$when = function ($datetime, string $never = 'Never') {
    return $datetime ? '<span title="' . escapeHtml($datetime) . '">' . escapeHtml(timeAgo($datetime)) . '</span>' : '<span class="text-body-secondary">' . $never . '</span>';
};
// Storage it reports in MB, as KB, MB or GB
$size = function ($mb) {
    return formatBytes(floatval($mb) * 1024 * 1024);
};

// The errors it has sent in full (managerErrorsStore()), the newest - once it runs a version that sends them
$errors_sent = managedErrorsReady() && managedInstanceCan($row, 'clear_logs');
$recent_errors = [];
$errors_kept = 0;
if (managedErrorsReady()) {
    $sql = mysqli_query($mysqli, "SELECT managed_instance_errors.*, ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id
        FROM managed_instance_errors
        LEFT JOIN tickets ON ticket_id = managed_error_ticket_id AND managed_error_ticket_id > 0
        WHERE managed_error_instance_id = $instance_id
        ORDER BY managed_error_logged_at DESC, managed_error_remote_id DESC LIMIT 5");
    while ($error = mysqli_fetch_assoc($sql)) {
        $recent_errors[] = $error + ['managed_instance_name' => $row['managed_instance_name'], 'managed_instance_client_id' => $row['managed_instance_client_id']];
    }
    $errors_kept = $recent_errors ? intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM managed_instance_errors WHERE managed_error_instance_id = $instance_id"))[0]) : 0;
}
$errors_url = 'managed_instance_errors.php?' . $client_url . "id=$instance_id";
$can_clear = $can_act && $errors_sent;

// Its backups and how they're set there, as its last report has them - null from a version that doesn't
// send them - with those it has been asked to delete and hasn't yet, and how they're set from here
$backup_list = is_array($backup['list'] ?? null) ? array_values(array_filter($backup['list'], 'is_array')) : null;
$backup_schedule = is_array($backup['schedule'] ?? null) ? $backup['schedule'] : null;
$backup_policy = managerBackupsReady() ? managerBackupPolicyFor($row) : null;
$backups_deleting = [];
if (managedErrorsReady()) {
    $sql = mysqli_query($mysqli, "SELECT managed_command_options FROM managed_instance_commands WHERE managed_command_instance_id = $instance_id
        AND managed_command = 'delete_backups' AND managed_command_status IN ('queued', 'sent')");
    while ($command = mysqli_fetch_assoc($sql)) {
        $backups_deleting = array_merge($backups_deleting, managedDeleteBackupsOptions((array) json_decode((string) $command['managed_command_options'], true))['ids']);
    }
}
$can_delete_backups = $can_act && managedCan(3) && managedErrorsReady() && managedInstanceCan($row, 'delete_backups');
$backup_status_pill = function (string $status) {
    $tone = ['Complete' => 'success', 'Failed' => 'danger', 'Missing' => 'warning', 'Running' => 'primary', 'Pending' => 'secondary'][$status] ?? 'secondary';
    $words = ['Complete' => 'Complete', 'Failed' => 'Failed', 'Missing' => 'File gone', 'Running' => 'Being made', 'Pending' => 'Waiting'][$status] ?? $status;
    return '<span class="badge rounded-pill bg-' . $tone . '-subtle text-' . $tone . '-emphasis border border-' . $tone . '-subtle fw-normal">' . escapeHtml($words) . '</span>';
};

// Errors today, and the categories they were logged under - each opening its errors here, once
// it sends them; before that, its error log on the instance, signed in as support. Only once it
// sends the categories: an older instance would land on its start page
$error_count = intval($report['errors_24h'] ?? 0);
$error_log_link = $errors_sent || ($can_act && array_key_exists('errors_by_category', $report));
$error_link = function (string $text_html, string $category = '') use ($instance_id, $csrf, $error_log_link, $errors_sent, $errors_url) {
    if (!$error_log_link) {
        return $text_html;
    }
    if ($errors_sent) {
        return '<a href="' . escapeHtml($errors_url . '&show=day' . ($category !== '' ? '&category=' . rawurlencode($category) : '')) . '">' . $text_html . '</a>';
    }
    $href = "post.php?managed_support_sign_in=$instance_id&to=errors" . ($category !== '' ? '&category=' . rawurlencode($category) : '') . "&csrf_token=$csrf";
    return '<a href="' . escapeHtml($href) . '" target="_blank" rel="noopener" title="Opens its error log in a new tab, signed in as its support user">' . $text_html . '</a>';
};
$errors_html = '0';
if ($error_count > 0) {
    $errors_html = '<span class="text-warning-emphasis fw-semibold">' . $error_link((string) $error_count) . '</span>';
    foreach (managedInstanceErrorCategories($report) as $category => $logged) {
        $errors_html .= '<div class="text-body-secondary">' . $error_link(escapeHtml($category !== '' ? $category : 'No category'), $category) . ' &middot; ' . intval($logged) . '</div>';
    }
}

?>

<ol class="breadcrumb d-print-none">
    <?php if ($client_url) { ?>
        <li class="breadcrumb-item"><a data-client-card="<?= $client_id ?>" href="client_overview.php?client_id=<?= $client_id ?>"><?= $client_name ?></a></li>
    <?php } ?>
    <li class="breadcrumb-item"><a href="managed_instances.php<?= escapeHtml(($client_url || $removed) ? '?' . http_build_query(array_filter(['client_id' => $client_url ? $client_id : '', 'show' => $removed ? 'removed' : ''])) : '') ?>">Managed Instances</a></li>
    <li class="breadcrumb-item active"><?= $name ?></li>
</ol>

<div class="row g-3">

    <div class="col-lg-8">

        <!-- How it is, and what can be done to it -->
        <div class="card mb-3" data-managed-state="<?= $removed ? 'removed' : $state ?>">
            <div class="card-body p-4"<?= $waiting && !$removed ? ' data-itflow-reload-seconds="20"' : '' ?>>
                <div class="d-flex align-items-start gap-3">
                    <span class="itflow-asset-icon itflow-asset-icon-lg rounded-circle bg-<?= $hero['tone'] ?>-subtle text-<?= $hero['tone'] ?>-emphasis" aria-hidden="true"><i class="fas <?= $hero['icon'] ?>"></i></span>
                    <div class="flex-grow-1 min-w-0">
                        <h2 class="h4 mb-1 text-break"><?= $name ?>
                            <?php if ($removed) { ?>
                                <span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle fw-normal fs-6 align-middle"><i class="fas fa-fw fa-unlink me-1"></i>Removed</span>
                            <?php } elseif ($mode !== 'active') { ?>
                                <span class="fs-6 align-middle"><?= managedModePill($mode) ?></span>
                            <?php } ?>
                        </h2>
                        <div class="text-body-secondary small mb-2 d-flex flex-wrap column-gap-3">
                            <?php if ($url !== '') { ?>
                                <a href="<?= escapeHtml($url) ?>" target="_blank" rel="noopener" class="text-reset text-break"><i class="fas fa-fw fa-globe me-1"></i><?= escapeHtml(preg_replace('#^https?://#', '', $url)) ?></a>
                            <?php } ?>
                            <?php if ($row['client_name'] !== null) { ?>
                                <a href="/agent/client_overview.php?client_id=<?= $client_id ?>" class="text-reset"><i class="fas fa-fw fa-building me-1"></i><?= escapeHtml($row['client_name']) ?></a>
                            <?php } ?>
                            <?php if (!empty($report['company']) && $report['company'] !== $row['managed_instance_name']) { ?>
                                <span title="The company name it has set"><i class="fas fa-fw fa-id-badge me-1"></i><?= escapeHtml($report['company']) ?></span>
                            <?php } ?>
                        </div>

                        <p class="mb-0 text-body-secondary">
                            <?php if ($removed) { ?>
                                Removed <span title="<?= formatDateTime($row['managed_instance_archived_at']) ?>"><?= escapeHtml(timeAgo($row['managed_instance_archived_at'])) ?></span>. It lets go at its next check-in - what this manager set comes off it, and its support user is archived.
                            <?php } elseif ($state === 'pending') { ?>
                                <?= $row['managed_instance_enrolled_at'] ? 'It disconnected itself. To manage it again, it needs a new connection code.' : 'Waiting to connect - give its admin the connection code below.' ?>
                            <?php } elseif ($state === 'waiting') {
                                $cron_command = (string) ($report['cron']['command'] ?? ''); ?>
                                <span class="text-warning-emphasis"><i class="fas fa-fw fa-hourglass-half me-1"></i>Connected <span title="<?= formatDateTime($row['managed_instance_enrolled_at'] ?? $row['managed_instance_last_checkin_at']) ?>"><?= escapeHtml(timeAgo($row['managed_instance_enrolled_at'] ?? $row['managed_instance_last_checkin_at'])) ?></span> - waiting for its cron job.</span>
                                It checks in from cron every minute, so add the cron job in its hosting control panel: every minute (<code>* * * * *</code>)<?= $cron_command !== '' ? ', running' : '' ?>
                                <?php if ($cron_command !== '') { ?>
                                    <span class="d-flex align-items-center gap-2 mt-2" data-managed-cron-command>
                                        <code class="text-break"><?= escapeHtml($cron_command) ?></code>
                                        <button type="button" class="btn btn-sm btn-link p-0 clipboardjs" title="Copy command" data-clipboard-text="<?= escapeHtml($cron_command) ?>"><i class="far fa-copy"></i></button>
                                    </span>
                                <?php } ?>
                            <?php } elseif ($state === 'offline') { ?>
                                <span class="text-danger-emphasis"><i class="fas fa-fw fa-exclamation-circle me-1"></i><?= $row['managed_instance_last_checkin_at'] ? 'Not checked in since <span title="' . formatDateTime($row['managed_instance_last_checkin_at']) . '">' . escapeHtml(timeAgo($row['managed_instance_last_checkin_at'])) . '</span>' : 'Connected, but it hasn\'t checked in' ?>.</span>
                                It checks in every minute from its own cron - either cron has stopped there, the server is down, or it can't reach this ITFlow.
                            <?php } else { ?>
                                Checked in <span title="<?= formatDateTime($row['managed_instance_last_checkin_at']) ?>"><?= escapeHtml(timeAgo($row['managed_instance_last_checkin_at'])) ?></span><?= !empty($app['version']) ? ', on ' . escapeHtml($app['version']) : '' ?>.
                                <?= $health['issues'] ? count($health['issues']) . ' thing' . (count($health['issues']) === 1 ? '' : 's') . ' to look at below.' : 'Everything looks right.' ?>
                            <?php } ?>
                        </p>

                        <?php if ($updating) { ?>
                            <p class="mb-0 mt-2 text-primary-emphasis"><i class="fas fa-fw fa-sync-alt fa-spin me-1"></i>Updating - it picks the request up at its next check-in and updates in the background. This page refreshes itself.</p>
                        <?php } elseif (!$removed && $connected && !empty($update['available']) && $row['managed_instance_update_policy'] === 'auto' && !empty($row['managed_instance_update_seen_at'])) {
                            // When the automatic update comes - managerCheckin() decides at each check-in
                            $auto_at = strtotime($row['managed_instance_update_seen_at']) + intval($row['managed_instance_update_delay_days']) * 86400; ?>
                            <p class="mb-0 mt-2 small text-body-secondary" data-managed-auto-update><i class="fas fa-fw fa-robot me-1"></i>It updates itself
                                <?= !empty($update['security']) || $auto_at <= time() ? 'at its next check-in' : 'on ' . escapeHtml(date('M j', $auto_at)) . ', ' . intval($row['managed_instance_update_delay_days']) . ' days after it was first seen - or update it now' ?>.</p>
                        <?php } ?>

                        <?php if (!$removed && managedCan(2)) { ?>
                            <div class="d-flex flex-wrap gap-2 mt-3" data-managed-actions>
                                <?php if ($can_act) { ?>
                                    <a class="btn btn-primary" href="post.php?managed_support_sign_in=<?= $instance_id ?>&csrf_token=<?= $csrf ?>" target="_blank" rel="noopener" data-managed-support
                                        title="Opens it in a new tab, signed in as its support user - for two hours"><i class="fas fa-fw fa-sign-in-alt me-2"></i>Sign In as Support</a>
                                    <?php if (!empty($update['available']) && !$updating) { ?>
                                        <a class="btn btn-outline-primary confirm-link" href="post.php?managed_command=update_now&id=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"
                                            data-confirm-title="Update <?= $name ?>?" data-confirm-text="It updates its files and then its database, starting at its next check-in. Make sure it has a backup." data-confirm-button="Update" data-confirm-icon="question">
                                            <i class="fas fa-fw fa-download me-2"></i>Update<?= !empty($update['release']) ? ' to ' . escapeHtml($update['release']) : ' Now' ?>
                                        </a>
                                    <?php } ?>
                                <?php } ?>
                                <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/managed_instance/managed_instance_form.php?id=<?= $instance_id ?>"><i class="fas fa-fw fa-edit me-2"></i>Edit</button>
                                <div class="dropdown">
                                    <button class="btn btn-outline-secondary" type="button" data-bs-toggle="dropdown" title="More actions"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                    <div class="dropdown-menu dropdown-menu-end">
                                        <?php if ($can_act) { ?>
                                            <a class="dropdown-item" href="post.php?managed_command=check_updates&id=<?= $instance_id ?>&csrf_token=<?= $csrf ?>" title="It checks at its next check-in, and the answer comes with the one after"><i class="fas fa-fw fa-sync-alt text-secondary me-2"></i>Check for Updates</a>
                                            <div class="dropdown-divider"></div>
                                        <?php } ?>
                                        <?php foreach (MANAGED_MODES as $mode_key => $mode_label) {
                                            if ($mode_key === $mode) {
                                                continue;
                                            }
                                            $mode_text = [
                                                'active' => ['Make It Active', 'fa-check-circle', 'Everything works again for its users.', 'Make Active'],
                                                'read_only' => ['Make It Read-Only', 'fa-lock', 'Its users can sign in and look, export and download - but nothing can be changed. The portal and guest links work the same way.', 'Make Read-Only'],
                                                'suspended' => ['Suspend It', 'fa-ban', 'Nobody can use it - agents, the portal, guest links and the API get a notice instead. Its data stays as it is, and backups and updates still run.', 'Suspend'],
                                            ][$mode_key]; ?>
                                            <a class="dropdown-item confirm-link<?= $mode_key === 'suspended' ? ' text-danger' : '' ?>" href="post.php?managed_instance_mode=<?= $mode_key ?>&id=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"
                                                data-confirm-title="<?= escapeHtml(ucfirst(strtolower($mode_text[0]))) ?>?" data-confirm-text="<?= escapeHtml($mode_text[2] . ($connected ? ' It takes effect at its next check-in, within a minute.' : '')) ?>" data-confirm-button="<?= $mode_text[3] ?>">
                                                <i class="fas fa-fw <?= $mode_text[1] ?> me-2 <?= $mode_key === 'suspended' ? '' : 'text-secondary' ?>"></i><?= escapeHtml($mode_text[0]) ?>
                                            </a>
                                        <?php } ?>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item confirm-link" href="post.php?managed_instance_new_code=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"
                                            data-confirm-title="Make a new connection code?" data-confirm-text="<?= $connected ? 'For moving it to a new server, or connecting a restored copy. Whatever connects with the new code takes the place of what\'s connected now.' : 'The code made before stops working.' ?>" data-confirm-button="Make a Code">
                                            <i class="fas fa-fw fa-key text-secondary me-2"></i>New Connection Code
                                        </a>
                                        <?php if (managedCan(3)) { ?>
                                            <div class="dropdown-divider"></div>
                                            <a class="dropdown-item text-danger confirm-link" href="post.php?remove_managed_instance=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"
                                                data-confirm-title="Remove <?= $name ?>?" data-confirm-text="It stops being managed at its next check-in - what this manager set comes off it, and its support user is archived. Its data stays where it is." data-confirm-button="Remove">
                                                <i class="fas fa-fw fa-unlink me-2"></i>Remove
                                            </a>
                                        <?php } ?>
                                    </div>
                                </div>
                            </div>
                        <?php } elseif ($removed && managedCan(3)) { ?>
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <a class="btn btn-outline-danger confirm-link" href="post.php?delete_managed_instance=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"
                                    data-confirm-title="Delete <?= $name ?>?" data-confirm-text="Its record and history here go for good. The instance itself isn't touched." data-confirm-button="Delete">
                                    <i class="fas fa-fw fa-trash me-2"></i>Delete
                                </a>
                            </div>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>

        <?php if (!$removed && ($state === 'pending' || $new_code !== '')) { ?>
            <!-- Connecting it - the code, the once it's shown, and where it goes -->
            <div class="card mb-3 border-primary-subtle" data-managed-connect>
                <div class="card-header py-3">
                    <h3 class="card-title"><i class="fas fa-fw fa-plug text-secondary me-2"></i>Connect it</h3>
                </div>
                <div class="card-body">
                    <ol class="mb-3 ps-3">
                        <li>On that ITFlow, sign in as an admin and open <strong>Admin &gt; Managed By</strong>. It needs to be on this version or newer.</li>
                        <li>Paste the code there and choose <strong>Connect</strong>. It works once, until <?= escapeHtml(date('M j', strtotime((string) ($row['managed_instance_enroll_expires_at'] ?? 'now')))) ?>.</li>
                    </ol>
                    <?php if ($new_code !== '') { ?>
                        <div class="position-relative">
                            <pre class="itflow-command bg-body-tertiary border rounded p-3 pe-5 mb-2" data-managed-code><code><?= escapeHtml($new_code) ?></code></pre>
                            <button type="button" class="btn btn-sm btn-link position-absolute top-0 end-0 m-1 clipboardjs" title="Copy code" data-clipboard-text="<?= escapeHtml($new_code) ?>"><i class="far fa-copy"></i></button>
                        </div>
                        <p class="small text-warning-emphasis mb-0"><i class="fas fa-fw fa-eye-slash me-1"></i>Copy it now - it isn't shown again. If it's lost, make a new one.</p>

                        <?php $setup_command = managedSetupCommand($row, $new_code); ?>
                        <div class="border-top mt-3 pt-3" data-managed-setup-command>
                            <div class="fw-semibold mb-1"><i class="fas fa-fw fa-terminal me-1"></i>Setting up a new install for it?</div>
                            <p class="small text-body-secondary mb-2">Run this in the new install's folder, as the user that owns its files - it sets ITFlow up, connects it with this code and keeps it connected. It asks for the database<?= trim((string) ($row['managed_instance_url'] ?? '')) === '' ? ', the address' : '' ?> and anything else it needs<?= $client_id ? ", and fills in the rest from " . escapeHtml((string) $row['client_name']) . " - the language, currency and timezone are guessed from where they are, so check those" : '' ?>.</p>
                            <div class="position-relative">
                                <pre class="itflow-command bg-body-tertiary border rounded p-3 pe-5 mb-2"><code><?= escapeHtml($setup_command) ?></code></pre>
                                <button type="button" class="btn btn-sm btn-link position-absolute top-0 end-0 m-1 clipboardjs" title="Copy command" data-clipboard-text="<?= escapeHtml($setup_command) ?>"><i class="far fa-copy"></i></button>
                            </div>
                            <p class="small text-body-secondary mb-0">When it's done, it shows the password made for the first admin<?= $client_id ? '' : ' (or asks for one)' ?> and the cron job to add in the hosting panel. This page says it's waiting for that cron job until it runs. Leave off <code>--manager-required</code> if its admins should be able to disconnect it.</p>
                        </div>
                    <?php } elseif (!empty($row['managed_instance_enroll_expires_at']) && strtotime($row['managed_instance_enroll_expires_at']) > time()) { ?>
                        <p class="small text-body-secondary mb-2">The code was shown when it was made - only a fingerprint of it is kept here. If it's lost, make a new one; the old one stops working.</p>
                        <?php if (managedCan(2)) { ?>
                            <a class="btn btn-sm btn-outline-primary" href="post.php?managed_instance_new_code=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-key me-2"></i>New Connection Code</a>
                        <?php } ?>
                    <?php } else { ?>
                        <p class="small text-body-secondary mb-2">There's no code that works - <?= $row['managed_instance_enroll_expires_at'] ? 'the last one ran out' : 'make one to connect it' ?>.</p>
                        <?php if (managedCan(2)) { ?>
                            <a class="btn btn-sm btn-primary" href="post.php?managed_instance_new_code=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-key me-2"></i>Make a Connection Code</a>
                        <?php } ?>
                    <?php } ?>
                    <p class="small text-body-secondary mt-3 mb-0">
                        <i class="fas fa-fw fa-info-circle me-1"></i>It checks in with this ITFlow at <strong><?= escapeHtml(managedRequestBaseUrl()) ?></strong>, so that has to be reachable from where it is.
                        Nothing here ever connects to it - it can be behind a firewall.
                    </p>
                </div>
            </div>
        <?php } ?>

        <?php if ($report) { ?>
            <!-- What needs a look, from its last report -->
            <div class="card mb-3">
                <div class="card-header py-3">
                    <h3 class="card-title"><i class="fas fa-fw fa-heartbeat text-secondary me-2"></i>Health</h3>
                    <div class="card-tools small text-body-secondary pt-1">Reported <?= $when($report['reported_at'] ?? null) ?></div>
                </div>
                <?php if (!$health['issues']) { ?>
                    <div class="card-body text-success-emphasis"><i class="fas fa-fw fa-check-circle me-2"></i>All good - cron is running, it's up to date, backups are recent and nothing has gone wrong today.</div>
                <?php } else { ?>
                    <ul class="list-group list-group-flush" data-managed-issues>
                        <?php foreach ($health['issues'] as [$tone, $text, $key]) { ?>
                            <li class="list-group-item d-flex gap-2 align-items-start">
                                <i class="fas fa-fw fa-<?= $tone === 'info' ? 'info-circle' : 'exclamation-circle' ?> text-<?= $tone ?>-emphasis mt-1"></i>
                                <span class="flex-grow-1"><?= escapeHtml($text) ?></span>
                                <?php if (isset($issue_tickets[$key])) { ?>
                                    <a class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle fw-normal text-decoration-none mt-1" data-managed-issue-ticket
                                        href="/agent/<?= ticketUrl($issue_tickets[$key]['ticket_id'], $issue_tickets[$key]['client_id']) ?>" title="The ticket this opened"><i class="fas fa-fw fa-ticket-alt me-1"></i><?= escapeHtml($issue_tickets[$key]['reference']) ?></a>
                                <?php } ?>
                            </li>
                        <?php } ?>
                    </ul>
                <?php } ?>
                <?php if (!empty($update['last']['error'])) { ?>
                    <div class="card-footer bg-body small">
                        <div class="text-body-secondary mb-1">The last update stopped with:</div>
                        <pre class="bg-dark text-white p-2 mb-0 text-wrap"><?= escapeHtml($update['last']['error']) ?></pre>
                    </div>
                <?php } ?>
            </div>

            <?php if (managedErrorsReady()) { ?>
                <!-- Its errors in full, the newest - each onto a new ticket or one of its client's -->
                <div class="card mb-3" data-managed-errors-card>
                    <div class="card-header py-2">
                        <h3 class="card-title my-2"><i class="fas fa-fw fa-exclamation-circle text-secondary me-2"></i>Errors</h3>
                        <?php if ($recent_errors || $can_clear) { ?>
                            <div class="card-tools d-flex gap-1">
                                <?php if ($can_clear) { ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ajax-modal" data-modal-url="modals/managed_instance/managed_errors_clear.php?id=<?= $instance_id ?>" title="Clear its errors"><i class="fas fa-fw fa-broom"></i><span class="d-none d-sm-inline ms-1">Clear</span></button>
                                <?php } ?>
                                <?php if ($recent_errors) { ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= escapeHtml($errors_url) ?>">View All <?= number_format($errors_kept) ?></a>
                                <?php } ?>
                            </div>
                        <?php } ?>
                    </div>
                    <?php if (!$recent_errors) { ?>
                        <div class="card-body text-body-secondary small"><?= $errors_sent
                            ? 'None kept - its errors show here in full within a minute of being logged.'
                            : 'Its errors show here in full once it runs a version that sends them - until then, how many it logged today shows under The instance.' ?></div>
                    <?php } else { ?>
                        <ul class="list-group list-group-flush small" data-managed-recent-errors>
                            <?php foreach ($recent_errors as $error) {
                                $error_id = intval($error['managed_error_id']);
                                $on_ticket = intval($error['managed_error_ticket_id']) && $error['ticket_number'] !== null; ?>
                                <li class="list-group-item d-flex gap-2 align-items-start" data-managed-error-id="<?= $error_id ?>">
                                    <i class="fas fa-fw fa-exclamation-circle text-danger-emphasis mt-1"></i>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="text-body-secondary">
                                            <span title="<?= escapeHtml(formatDateTime($error['managed_error_logged_at'])) ?>"><?= escapeHtml(timeAgo($error['managed_error_logged_at'])) ?></span>
                                            <?php if ($error['managed_error_category'] !== '') { ?>&middot; <?= escapeHtml($error['managed_error_category']) ?><?php } ?>
                                        </div>
                                        <?php if (managedCan(2) && moduleOn('ticketing')) { ?>
                                            <a href="#" class="text-reset text-break ajax-modal" style="white-space: pre-wrap" data-modal-url="modals/managed_instance/managed_error_ticket.php?id=<?= $error_id ?>" title="Add it to a ticket"><?= escapeHtml($error['managed_error_details']) ?></a>
                                        <?php } else { ?>
                                            <span class="text-break" style="white-space: pre-wrap"><?= escapeHtml($error['managed_error_details']) ?></span>
                                        <?php } ?>
                                    </div>
                                    <?php if ($on_ticket) { ?>
                                        <a class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle fw-normal text-decoration-none mt-1" href="/agent/<?= ticketUrl($error['ticket_id'], $error['ticket_client_id']) ?>" title="<?= escapeHtml((string) $error['ticket_subject']) ?>"><i class="fas fa-fw fa-ticket-alt me-1"></i><?= escapeHtml($error['ticket_prefix'] . $error['ticket_number']) ?></a>
                                    <?php } ?>
                                    <?php if (managedCan(2) && moduleOn('ticketing')) { ?>
                                        <div class="dropdown dropstart">
                                            <button class="btn btn-sm btn-light py-0" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                            <div class="dropdown-menu">
                                                <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="<?= escapeHtml(managedErrorNewTicketUrl($error)) ?>"><i class="fas fa-fw fa-life-ring text-secondary me-2"></i>New Ticket</a>
                                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/managed_instance/managed_error_ticket.php?id=<?= $error_id ?>"><i class="fas fa-fw fa-life-ring text-secondary me-2"></i>Add to Ticket</a>
                                            </div>
                                        </div>
                                    <?php } ?>
                                </li>
                            <?php } ?>
                        </ul>
                    <?php } ?>
                </div>
            <?php } ?>

            <!-- Its backups - what it has, how they're made, and deleting them -->
            <div class="card mb-3" data-managed-backups>
                <div class="card-header py-2">
                    <h3 class="card-title my-2"><i class="fas fa-fw fa-cloud-upload-alt text-secondary me-2"></i>Backups</h3>
                    <div class="card-tools d-flex gap-2 align-items-center">
                        <?php if ($backup_list) {
                            $backup_bytes = array_sum(array_map(function ($made) {
                                return ($made['status'] ?? '') === 'Complete' ? intval($made['size'] ?? 0) : 0;
                            }, $backup_list)); ?>
                            <span class="small text-body-secondary"><?= count($backup_list) ?> backup<?= count($backup_list) === 1 ? '' : 's' ?> &middot; <?= escapeHtml(backupFormatBytes($backup_bytes)) ?></span>
                        <?php } ?>
                        <?php if ($can_delete_backups && $backup_list) { ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary ajax-modal" data-modal-url="modals/managed_instance/managed_backups_delete.php?id=<?= $instance_id ?>" title="Delete its backups by type and age"><i class="fas fa-fw fa-trash"></i><span class="d-none d-sm-inline ms-1">Delete</span></button>
                        <?php } ?>
                    </div>
                </div>
                <?php if ($backup_list === null) { ?>
                    <div class="card-body text-body-secondary small">Its backups show here once it runs a version that sends them - until then, its last backup shows under The instance.</div>
                <?php } elseif (!$backup_list) { ?>
                    <div class="card-body text-body-secondary small">None yet.</div>
                <?php } else { ?>
                    <div class="table-responsive" style="max-height: 26rem">
                        <table class="table table-sm align-middle mb-0 small" data-managed-backup-list>
                            <thead class="table-light">
                            <tr>
                                <th class="ps-3">Backup</th>
                                <th>Made</th>
                                <th class="text-end">Size</th>
                                <th class="d-none d-md-table-cell">Status</th>
                                <th></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($backup_list as $made) {
                                $made_id = intval($made['id'] ?? 0);
                                $made_status = (string) ($made['status'] ?? '');
                                $made_at = (string) (($made['completed_at'] ?? '') ?: ($made['created_at'] ?? ''));
                                $made_source = (string) ($made['source'] ?? '');
                                $deleting = in_array($made_id, $backups_deleting, true); ?>
                                <tr data-managed-backup-id="<?= $made_id ?>">
                                    <td class="ps-3">
                                        <div class="fw-semibold"><?= escapeHtml(backupTypeLabel((string) ($made['type'] ?? ''))) ?></div>
                                        <div class="text-body-secondary"><?= escapeHtml($made_source === 'Cron' ? 'Scheduled' : ($made_source === 'Manual' ? (($made['by'] ?? '') !== '' ? 'Started by ' . $made['by'] : 'Started by hand') : $made_source)) ?></div>
                                        <?php if ($made_status === 'Failed' && ($made['error'] ?? '') !== '') { ?>
                                            <div class="text-danger-emphasis text-break"><?= escapeHtml($made['error']) ?></div>
                                        <?php } ?>
                                        <div class="d-md-none"><?= $made_status !== 'Complete' ? $backup_status_pill($made_status) : '' ?></div>
                                    </td>
                                    <td class="text-nowrap"><?= $made_at !== '' ? '<span title="' . escapeHtml(formatDateTime(date('Y-m-d H:i:s', strtotime($made_at)))) . '">' . escapeHtml(timeAgo(date('Y-m-d H:i:s', strtotime($made_at)))) . '</span>' : '-' ?></td>
                                    <td class="text-end text-nowrap"><?= $made_status === 'Complete' ? escapeHtml(backupFormatBytes(intval($made['size'] ?? 0))) : '<span class="text-body-secondary">-</span>' ?></td>
                                    <td class="d-none d-md-table-cell"><?= $deleting ? $status_pill('queued') : $backup_status_pill($made_status) ?></td>
                                    <td class="text-end pe-3">
                                        <?php if ($deleting) { ?>
                                            <span class="text-body-secondary" title="Deleted at its next check-in"><i class="fas fa-fw fa-hourglass-half"></i></span>
                                        <?php } elseif ($can_delete_backups && $made_status !== 'Running') { ?>
                                            <a class="btn btn-sm btn-light py-0 confirm-link" href="post.php?managed_delete_backup=<?= $instance_id ?>&backup=<?= $made_id ?>&csrf_token=<?= $csrf ?>" title="Delete"
                                                data-confirm-title="Delete this backup?" data-confirm-text="<?= escapeHtml(backupTypeLabel((string) ($made['type'] ?? '')) . ($made_at !== '' ? ' from ' . date('M j, Y g:i A', strtotime($made_at)) : '') . ' - ' . $name . ' deletes it at its next check-in, for good.') ?>" data-confirm-button="Delete">
                                                <i class="fas fa-fw fa-trash text-danger"></i>
                                            </a>
                                        <?php } ?>
                                    </td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
                <?php if ($backup_schedule !== null || $backup_policy !== null) { ?>
                    <div class="card-footer bg-body small d-flex flex-wrap align-items-center gap-2" data-managed-backup-schedule>
                        <i class="fas fa-fw fa-clock text-body-secondary"></i>
                        <span class="flex-grow-1">
                            <?php if ($backup_schedule !== null) {
                                $reported = ['schedule' => !empty($backup_schedule['on']) ? 'nightly' : 'off', 'time' => (string) ($backup_schedule['time'] ?? ''), 'type' => (string) ($backup_schedule['type'] ?? ''), 'keep' => intval($backup_schedule['keep'] ?? 0)]; ?>
                                <?= escapeHtml(ucfirst(managedBackupPolicyText(managedBackupPolicy($reported)))) ?>
                            <?php } ?>
                            <span class="text-body-secondary">-
                                <?php if ($backup_policy === null) { ?>
                                    its admins set this
                                <?php } elseif ($backup_schedule !== null && managedBackupPolicy($reported) == $backup_policy) { ?>
                                    set from here
                                <?php } elseif (managedInstanceCan($row, 'delete_backups')) { ?>
                                    set from here as <?= escapeHtml(managedBackupPolicyText($backup_policy)) ?>, which it takes at its next check-in
                                <?php } else { ?>
                                    set from here as <?= escapeHtml(managedBackupPolicyText($backup_policy)) ?>, which it takes once it's updated
                                <?php } ?>
                            </span>
                        </span>
                        <?php if (!$removed && managedCan(2) && managerBackupsReady()) { ?>
                            <button type="button" class="btn btn-sm btn-light py-0 ajax-modal" data-modal-url="modals/managed_instance/managed_instance_form.php?id=<?= $instance_id ?>&tab=backups"><?= $backup_policy === null ? 'Set from Here' : 'Change' ?></button>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>

            <!-- Who holds its seats - its active agents, then the invites waiting -->
            <div class="card mb-3" data-managed-agents>
                <div class="card-header py-3">
                    <h3 class="card-title"><i class="fas fa-fw fa-users text-secondary me-2"></i>Agents</h3>
                    <?php if ($agents) { ?>
                        <div class="card-tools small text-body-secondary pt-1"><?= intval($agents['active'] ?? 0) + intval($agents['invites'] ?? 0) ?><?= intval($agents['limit'] ?? 0) > 0 ? ' of ' . intval($agents['limit']) : '' ?> seats taken</div>
                    <?php } ?>
                </div>
                <?php if (!is_array($agents['list'] ?? null)) { ?>
                    <div class="card-body text-body-secondary small">Who they are shows once it runs a version that sends them - until then, only how many.</div>
                <?php } elseif (!$agents['list']) { ?>
                    <div class="card-body text-body-secondary small">No agents yet.</div>
                <?php } else { ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 small">
                            <thead class="table-light">
                            <tr>
                                <th class="ps-3">Agent</th>
                                <th>Role</th>
                                <th class="text-center">MFA</th>
                                <th class="d-none d-md-table-cell">Last signed in</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($agents['list'] as $agent) {
                                if (!is_array($agent)) {
                                    continue;
                                }
                                $invited = !empty($agent['invited']); ?>
                                <tr>
                                    <td class="ps-3">
                                        <div class="fw-semibold"><?= escapeHtml((string) ($agent['name'] ?? '')) ?>
                                            <?php if ($invited) { ?><span class="badge rounded-pill bg-info-subtle text-info-emphasis border border-info-subtle fw-normal ms-1">Invited</span><?php } ?>
                                            <?php if (!empty($agent['service'])) { ?><span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle fw-normal ms-1" title="A login only for API keys - it can't sign in, and takes no seat">API account</span><?php } ?>
                                        </div>
                                        <div class="text-body-secondary text-break"><?= escapeHtml((string) ($agent['email'] ?? '')) ?></div>
                                    </td>
                                    <td><?= escapeHtml((string) ($agent['role'] ?? '')) ?></td>
                                    <td class="text-center">
                                        <?php if ($invited) { ?>
                                            <span class="text-body-secondary">-</span>
                                        <?php } elseif (!empty($agent['mfa'])) { ?>
                                            <i class="fas fa-fw fa-lock text-success" title="Signs in with MFA"></i>
                                        <?php } else { ?>
                                            <i class="fas fa-fw fa-unlock text-warning" title="No MFA"></i>
                                        <?php } ?>
                                    </td>
                                    <td class="d-none d-md-table-cell text-nowrap">
                                        <?php if ($invited) { ?>
                                            <span class="text-body-secondary"><?= !empty($agent['expires_at']) ? 'Invite runs out ' . escapeHtml(date('M j', strtotime((string) $agent['expires_at']))) : 'Invite waiting' ?></span>
                                        <?php } else { ?>
                                            <?= $when($agent['last_login'] ?? null) ?>
                                        <?php } ?>
                                    </td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } ?>
            </div>
        <?php } ?>

        <?php
        // Its history, a day at a time, over the period picked (managedInstanceHistory())
        $history_periods = [30 => '30 days', 90 => '90 days', 365 => '1 year'];
        $history_days = intval($_GET['history'] ?? 30);
        $history_days = isset($history_periods[$history_days]) ? $history_days : 30;
        $history = managedInstanceHistory($row, $history_days);
        $history_list = $history['days'];
        $history_now = [];
        foreach (array_reverse($history_list) as $history_day) {
            if ($history_day['agents'] !== null) {
                $history_now = $history_day;
                break;
            }
        }
        $history_column = function ($key) use ($history_list) {
            return array_column($history_list, $key);
        };
        $history_labels = $history_column('label');
        // Over a year the bars and the backup strip go by the week, so each stays readable
        $history_weekly = count($history_list) > 120;
        $history_bars = $history_list;
        if ($history_weekly) {
            $history_bars = [];
            foreach (array_chunk($history_list, 7) as $week) {
                $sum = function ($key) use ($week) {
                    $values = array_filter(array_column($week, $key), function ($v) { return $v !== null; });
                    return $values ? array_sum($values) : null;
                };
                $backups = array_filter(array_column($week, 'backup'), function ($v) { return $v !== null; });
                $bucket = [
                    'label' => $week[0]['label'],
                    'title' => $week[0]['label'] . ' - ' . end($week)['label'],
                    'errors' => $sum('errors'),
                    'down' => $sum('down'),
                    'backup' => !$backups ? null : (in_array('failed', $backups, true) ? 'failed' : (in_array('', $backups, true) ? '' : 'ok')),
                    'made' => count(array_keys($backups, 'ok', true)),
                    'heard' => count($backups),
                ];
                // Usage adds up over the week - but agents signed in is the most on any one day of it
                foreach (MANAGED_USAGE_FIGURES as $figure) {
                    $values = array_filter(array_column($week, $figure), function ($v) { return $v !== null; });
                    $bucket[$figure] = !$values ? null : ($figure === 'agent_signins' ? max($values) : array_sum($values));
                }
                $history_bars[] = $bucket;
            }
        }
        $bar_labels = array_column($history_bars, 'label');
        $bar_period = $history_weekly ? ' that week' : '';
        $history_block = function ($title, $figure, $body) {
            return '<div class="col-md-6"><div class="fw-semibold small">' . escapeHtml($title) . '</div>'
                . '<div class="small text-body-secondary mb-2">' . $figure . '</div>' . $body . '</div>';
        };
        $history_span = function ($seconds) {
            $minutes = max(1, (int) round($seconds / 60));
            if ($minutes < 90) {
                return $minutes . ' minute' . ($minutes === 1 ? '' : 's');
            }
            $hours = round($minutes / 60, 1);
            return $hours < 48 ? rtrim(rtrim(number_format($hours, 1), '0'), '.') . ' hours' : round($hours / 24) . ' days';
        };
        ?>

        <!-- How it has done, day by day -->
        <div class="card mb-3" id="history" data-managed-history>
            <div class="card-header py-3">
                <h3 class="card-title"><i class="fas fa-fw fa-chart-line text-secondary me-2"></i>History</h3>
                <?php if ($history['since']) { ?>
                    <div class="card-tools">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Period">
                            <?php foreach ($history_periods as $period_days => $period_label) { ?>
                                <a class="btn btn-<?= $period_days === $history_days ? 'secondary' : 'outline-secondary' ?>" href="?<?= $client_url ?>id=<?= $instance_id ?>&history=<?= $period_days ?>#history"
                                    <?= $period_days === $history_days ? 'aria-current="true"' : '' ?>><?= $period_label ?></a>
                            <?php } ?>
                        </div>
                    </div>
                <?php } ?>
            </div>
            <?php if (!managedStatsReady()) { ?>
                <div class="card-body text-body-secondary small">Its history needs this install's database update - apply it from Maintenance &gt; Update.</div>
            <?php } elseif (!$history['since']) { ?>
                <div class="card-body text-body-secondary small">Its history starts with its next check-in - a line a day of its agents, clients, storage, uptime, errors and backups, kept for good.</div>
            <?php } else {
                $since_shown = strtotime($history['since']) > strtotime('-' . ($history_days - 1) . ' days'); ?>
                <div class="card-body">
                    <?php if ($since_shown) { ?>
                        <div class="small text-body-secondary mb-3"><i class="fas fa-fw fa-info-circle me-1"></i>Its history starts on <?= date('M j, Y', strtotime($history['since'])) ?>.</div>
                    <?php } ?>
                    <div class="row g-4">
                        <?php
                        // Agents, and seats taken with the invites, against the seat limit
                        $series = [['label' => 'Agents', 'data' => $history_column('agents'), 'tone' => 'accent', 'fill' => true]];
                        if (array_sum(array_map('intval', $history_column('invites'))) > 0) {
                            $series[] = ['label' => 'With invites waiting', 'tone' => 'muted', 'data' => array_map(function ($d) {
                                return $d['agents'] === null ? null : $d['agents'] + $d['invites'];
                            }, $history_list)];
                        }
                        if (max(array_map('intval', $history_column('limit')) ?: [0]) > 0) {
                            $series[] = ['label' => 'Seat limit', 'data' => array_map(function ($d) {
                                return $d['limit'] ? $d['limit'] : null;
                            }, $history_list), 'tone' => 'faint', 'dashed' => true];
                        }
                        $figure = $history_now ? intval($history_now['agents']) . ' agent' . (intval($history_now['agents']) === 1 ? '' : 's')
                            . ($history_now['invites'] ? ', ' . intval($history_now['invites']) . ' invited' : '')
                            . ($history_now['limit'] ? ' - ' . intval($history_now['limit']) . ' seats' : '') : '';
                        echo $history_block('Agents', $figure, reportChart(['type' => 'line', 'labels' => $history_labels, 'series' => $series, 'format' => 'count'], 'sm', 'Agents by day'));

                        // Clients
                        $clients = array_values(array_filter($history_column('clients'), function ($v) { return $v !== null; }));
                        $change = $clients ? end($clients) - $clients[0] : 0;
                        $figure = $clients ? end($clients) . ' client' . (end($clients) === 1 ? '' : 's') . ($change ? ' - ' . ($change > 0 ? '+' : '') . $change . ' in this period' : '') : '';
                        echo $history_block('Clients', $figure, reportChart(['type' => 'line', 'labels' => $history_labels, 'legend' => false,
                            'series' => [['label' => 'Clients', 'data' => $history_column('clients'), 'tone' => 'accent', 'fill' => true]], 'format' => 'count'], 'sm', 'Clients by day'));

                        // Storage - uploads and the database, in MB, or GB once it's 2 GB
                        $unit = $history['unit'];
                        // (its own name - the page's $size, for The instance below, gives the unit with the figure)
                        $in_unit = function ($mb) use ($unit) {
                            return $mb === null ? null : round($unit === 'GB' ? $mb / 1024 : $mb, 1);
                        };
                        $figure = $history_now ? $in_unit($history_now['uploads'] + $history_now['db']) . " $unit - " . $in_unit($history_now['uploads']) . " $unit uploads, " . $in_unit($history_now['db']) . " $unit database" : '';
                        echo $history_block('Storage', $figure, reportChart(['type' => 'line', 'labels' => $history_labels, 'format' => 'number', 'series' => [
                            ['label' => "Uploads ($unit)", 'data' => array_map($in_unit, $history_column('uploads')), 'tone' => 'accent', 'fill' => true],
                            ['label' => "Database ($unit)", 'data' => array_map($in_unit, $history_column('db')), 'tone' => 'muted'],
                        ]], 'sm', 'Storage by day'));

                        // Uptime - the minutes each day it wasn't checking in, so the days it went quiet stand out
                        $gaps_html = '';
                        if ($history['gaps']) {
                            $gaps_html .= '<ul class="list-unstyled small mt-2 mb-0" data-managed-gaps>';
                            foreach (array_slice($history['gaps'], 0, 5) as $gap) {
                                $same_day = date('Y-m-d', $gap['from']) === date('Y-m-d', $gap['to']);
                                $gaps_html .= '<li class="d-flex gap-2"><i class="fas fa-fw fa-exclamation-circle text-danger-emphasis mt-1"></i><span>'
                                    . ($gap['ongoing'] ? 'Since ' . date('M j, g:i A', $gap['from']) . ' - not checking in now'
                                        : date('M j, g:i A', $gap['from']) . ' - ' . date($same_day ? 'g:i A' : 'M j, g:i A', $gap['to']))
                                    . ' <span class="text-body-secondary">' . $history_span($gap['to'] - $gap['from']) . '</span></span></li>';
                            }
                            if (count($history['gaps']) > 5) {
                                $gaps_html .= '<li class="text-body-secondary ps-4">and ' . (count($history['gaps']) - 5) . ' more</li>';
                            }
                            $gaps_html .= '</ul>';
                        }
                        $quiet = count($history['gaps']);
                        $figure = $history['uptime'] !== null ? rtrim(rtrim(number_format($history['uptime'], 2), '0'), '.') . '% - '
                            . ($quiet ? 'went quiet ' . ($quiet === 1 ? 'once' : "$quiet times") : 'never went quiet') : '';
                        echo $history_block('Uptime', $figure, $quiet ? reportChart(['type' => 'bar', 'labels' => $bar_labels, 'format' => 'count', 'legend' => false,
                            'series' => [['label' => "Minutes not checking in$bar_period", 'data' => array_column($history_bars, 'down'), 'tone' => 'danger']]], 'sm', 'Minutes not checking in') . $gaps_html
                            : '<div class="small text-success-emphasis"><i class="fas fa-fw fa-check-circle me-1"></i>Checking in throughout - no gap of more than ' . MANAGED_OFFLINE_MINUTES . ' minutes.</div>');

                        // Errors - each day's, and the categories they came under over the period
                        $categories_html = '';
                        if ($history['categories']) {
                            $named = [];
                            foreach (array_slice($history['categories'], 0, 5, true) as $category => $logged) {
                                $named[] = escapeHtml($category !== '' ? $category : 'No category') . ' <span class="text-body-secondary">' . intval($logged) . '</span>';
                            }
                            $more = count($history['categories']) - count($named);
                            $categories_html = '<div class="small mt-2">' . implode(' &middot; ', $named) . ($more > 0 ? " <span class=\"text-body-secondary\">and $more more</span>" : '') . '</div>';
                        }
                        $figure = $history['errors'] . ' error' . ($history['errors'] === 1 ? '' : 's') . ' in this period';
                        echo $history_block('Errors', $figure, reportChart(['type' => 'bar', 'labels' => $bar_labels, 'format' => 'count', 'legend' => false,
                            'series' => [['label' => "Errors$bar_period", 'data' => array_column($history_bars, 'errors'), 'tone' => 'accent']]], 'sm', 'Errors') . $categories_html);

                        // Backups - a strip of the days (or weeks): made, failed, none, or nothing heard
                        $backups = $history['backups'];
                        $strip = '<div class="itflow-history-strip' . (count($history_bars) > 60 ? ' is-dense' : '') . '" role="img" aria-label="Backups: made on '
                            . $backups['ok'] . ' of ' . $backups['days'] . ' days' . ($backups['failed'] ? ', failed on ' . $backups['failed'] : '') . '">';
                        $words = ['ok' => ['bg-success', 'backed up'], 'failed' => ['bg-danger', 'a backup failed'], '' => ['bg-secondary bg-opacity-25', 'no backup']];
                        foreach ($history_bars as $d) {
                            [$class, $what] = $d['backup'] === null ? ['is-empty', 'nothing heard'] : $words[$d['backup']] ?? $words[''];
                            $title = $history_weekly ? $d['title'] . ': ' . ($d['heard'] ? 'backed up on ' . $d['made'] . ' of ' . $d['heard'] . ' day' . ($d['heard'] === 1 ? '' : 's') . ($d['backup'] === 'failed' ? ', and one failed' : '') : $what)
                                : $d['label'] . ': ' . $what;
                            $strip .= '<span class="' . $class . '" title="' . escapeHtml($title) . '"></span>';
                        }
                        $strip .= '</div><div class="d-flex flex-wrap gap-3 small text-body-secondary mt-2">'
                            . '<span><span class="itflow-history-key bg-success"></span>Backed up</span>'
                            . '<span><span class="itflow-history-key bg-danger"></span>Failed</span>'
                            . '<span><span class="itflow-history-key bg-secondary bg-opacity-25"></span>None</span></div>';
                        $figure = 'Backed up on ' . $backups['ok'] . ' of ' . $backups['days'] . ' day' . ($backups['days'] === 1 ? '' : 's') . ($backups['failed'] ? ' - ' . $backups['failed'] . ' failed' : '');
                        echo $history_block('Backups', $figure, $strip);
                        ?>
                    </div>

                    <?php
                    // How much it's used - counts only, as it reports them, by its own date
                    $usage = $history['usage'];
                    $total = function ($figure) use ($usage) {
                        return number_format(intval($usage[$figure] ?? 0));
                    };
                    $bars = function ($figure) use ($history_bars) {
                        return array_column($history_bars, $figure);
                    };
                    ?>
                    <div class="d-flex flex-wrap align-items-baseline gap-2 border-top pt-3 mt-4 mb-3">
                        <h4 class="h6 mb-0">Usage</h4>
                        <span class="small text-body-secondary">How much it's used - counts only, by its own date</span>
                    </div>
                    <?php if ($usage === null) { ?>
                        <div class="small text-body-secondary" data-managed-usage-none>Its usage shows once it runs a version that counts it.</div>
                    <?php } else { ?>
                        <div class="row g-4" data-managed-usage>
                            <?php
                            // Tickets opened and resolved
                            $figure = $total('tickets_opened') . ' opened, ' . $total('tickets_resolved') . ' resolved' . (intval($usage['tickets_email'] ?? 0) ? ' - ' . $total('tickets_email') . ' came in by email' : '');
                            echo $history_block('Tickets', $figure, reportChart(['type' => 'bar', 'labels' => $bar_labels, 'format' => 'count', 'series' => [
                                ['label' => "Opened$bar_period", 'data' => $bars('tickets_opened'), 'tone' => 'accent'],
                                ['label' => "Resolved$bar_period", 'data' => $bars('tickets_resolved'), 'tone' => 'muted'],
                            ]], 'sm', 'Tickets opened and resolved'));

                            // Agents' replies
                            echo $history_block('Replies', $total('replies') . ' replies and notes by agents', reportChart(['type' => 'bar', 'labels' => $bar_labels, 'format' => 'count', 'legend' => false,
                                'series' => [['label' => "Replies and notes$bar_period", 'data' => $bars('replies'), 'tone' => 'accent']]], 'sm', 'Replies by agents'));

                            // Who signs in - agents each day, against the agents it has
                            $figure = ($history['agents_30d'] !== null ? $history['agents_30d'] . ($history_now ? ' of ' . intval($history_now['agents']) : '') . ' agents signed in over the last 30 days' : 'Agents who signed in')
                                . ' - ' . $total('portal_signins') . ' client portal sign-ins';
                            echo $history_block('Signing in', $figure, reportChart(['type' => 'bar', 'labels' => $bar_labels, 'format' => 'count', 'legend' => false,
                                'series' => [['label' => $history_weekly ? 'Most agents signed in on a day that week' : 'Agents signed in', 'data' => $bars('agent_signins'), 'tone' => 'accent']]], 'sm', 'Agents signed in'));

                            // Invoices made and payments recorded
                            echo $history_block('Billing', $total('invoices') . ' invoices made, ' . $total('payments') . ' payments recorded', reportChart(['type' => 'bar', 'labels' => $bar_labels, 'format' => 'count', 'series' => [
                                ['label' => "Invoices$bar_period", 'data' => $bars('invoices'), 'tone' => 'accent'],
                                ['label' => "Payments$bar_period", 'data' => $bars('payments'), 'tone' => 'muted'],
                            ]], 'sm', 'Invoices and payments'));

                            // Email sent, and what failed
                            echo $history_block('Email', $total('emails_sent') . ' sent - ' . $total('emails_failed') . ' failed', reportChart(['type' => 'bar', 'labels' => $bar_labels, 'format' => 'count', 'series' => [
                                ['label' => "Sent$bar_period", 'data' => $bars('emails_sent'), 'tone' => 'accent'],
                                ['label' => "Failed$bar_period", 'data' => $bars('emails_failed'), 'tone' => 'danger'],
                            ]], 'sm', 'Email sent and failed'));

                            // API calls, and the keys making them
                            $keys_html = '';
                            if ($history['api_keys']) {
                                $named = [];
                                foreach (array_slice($history['api_keys'], 0, 5, true) as $name => $calls) {
                                    $named[] = escapeHtml($name) . ' <span class="text-body-secondary">' . number_format($calls) . '</span>';
                                }
                                $more = count($history['api_keys']) - count($named);
                                $keys_html = '<div class="small mt-2">' . implode(' &middot; ', $named) . ($more > 0 ? " <span class=\"text-body-secondary\">and $more more</span>" : '') . '</div>';
                            }
                            echo $history_block('API calls', $total('api_calls') . ' calls', reportChart(['type' => 'bar', 'labels' => $bar_labels, 'format' => 'count', 'legend' => false,
                                'series' => [['label' => "Calls$bar_period", 'data' => $bars('api_calls'), 'tone' => 'accent']]], 'sm', 'API calls') . $keys_html);
                            ?>
                        </div>
                    <?php } ?>
                </div>
            <?php } ?>
        </div>

        <!-- What it has been asked, and how that went -->
        <div class="card mb-3">
            <div class="card-header py-3">
                <h3 class="card-title"><i class="fas fa-fw fa-history text-secondary me-2"></i>Requests</h3>
            </div>
            <?php if (!$commands) { ?>
                <div class="card-body text-body-secondary small">Nothing asked of it yet. Updates you start here, and automatic ones, show here with how they went.</div>
            <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small" data-managed-commands>
                        <thead class="table-light">
                        <tr>
                            <th class="ps-3">Request</th>
                            <th>Status</th>
                            <th class="d-none d-md-table-cell">Asked</th>
                            <th class="d-none d-md-table-cell">Result</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($commands as $command) { ?>
                            <tr data-managed-command="<?= escapeHtml($command['managed_command']) ?>" data-managed-command-status="<?= escapeHtml($command['managed_command_status']) ?>">
                                <td class="ps-3">
                                    <div class="fw-semibold"><?= escapeHtml(managedCommandLabel($command['managed_command'])) ?></div>
                                    <?php if ($command['managed_command'] === 'clear_logs') { ?>
                                        <div class="text-body-secondary"><?= escapeHtml(ucfirst(managedClearLogsText((array) json_decode((string) ($command['managed_command_options'] ?? ''), true)))) ?></div>
                                    <?php } elseif ($command['managed_command'] === 'delete_backups') { ?>
                                        <div class="text-body-secondary"><?= escapeHtml(ucfirst(managedDeleteBackupsText((array) json_decode((string) ($command['managed_command_options'] ?? ''), true)))) ?></div>
                                    <?php } ?>
                                    <div class="text-body-secondary"><?= $command['managed_command_source'] === 'auto' ? '<i class="fas fa-fw fa-robot me-1"></i>Automatic' : escapeHtml((string) $command['managed_command_requested_by']) ?></div>
                                    <div class="d-md-none text-body-secondary"><?= escapeHtml((string) $command['managed_command_result']) ?></div>
                                </td>
                                <td><?= $status_pill($command['managed_command_status']) ?></td>
                                <td class="d-none d-md-table-cell text-nowrap"><?= $when($command['managed_command_created_at']) ?></td>
                                <td class="d-none d-md-table-cell text-break"><?= escapeHtml((string) $command['managed_command_result']) ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>

    </div>

    <div class="col-lg-4">

        <!-- What this manager sets for it -->
        <div class="card mb-3">
            <div class="card-header py-2">
                <h3 class="card-title my-2"><i class="fas fa-fw fa-sliders-h text-secondary me-2"></i>Set from here</h3>
                <?php if (!$removed && managedCan(2)) { ?>
                    <div class="card-tools"><button type="button" class="btn btn-sm btn-outline-secondary ajax-modal" data-modal-url="modals/managed_instance/managed_instance_form.php?id=<?= $instance_id ?>"><i class="fas fa-fw fa-edit"></i><span class="visually-hidden">Edit</span></button></div>
                <?php } ?>
            </div>
            <ul class="list-group list-group-flush small" data-managed-policy>
                <?= $fact('Mode', managedModePill($mode) . ($mode !== 'active' && $row['managed_instance_mode_message'] ? '<div class="text-body-secondary mt-1">' . escapeHtml($row['managed_instance_mode_message']) . '</div>' : '')) ?>
                <?= $fact('Seat limit', $seat_limit > 0 ? '<span class="fw-semibold">' . $seat_limit . ' agent' . ($seat_limit === 1 ? '' : 's') . '</span>' : '<span class="text-body-secondary">None - its own config decides</span>') ?>
                <?php
                $key = trim((string) $row['managed_instance_white_label_key']);
                $key_info = $key !== '' ? validateWhitelabelKey($key) : false;
                ?>
                <?php
                // With none set for it, this ITFlow's own white label passes down (managerOwnWhiteLabelKey()) - to one new enough to say so
                $own_key = $key === '' ? managerOwnWhiteLabelKey() : null;
                $own_info = $own_key !== null ? validateWhitelabelKey($own_key) : false;
                $white_label_report = is_array($report['white_label'] ?? null) ? $report['white_label'] : null;
                ?>
                <?= $fact('White label', $key !== ''
                    ? ($key_info ? '<span class="fw-semibold">On</span><div class="text-body-secondary">until ' . escapeHtml(date('M j, Y', strtotime((string) $key_info['expires']))) . '</div>' : '<span class="text-warning-emphasis">The key has run out</span>')
                    : ($own_info ? '<span class="fw-semibold">On, as this ITFlow is</span><div class="text-body-secondary">'
                        . ($white_label_report === null ? ($connected ? 'Once it\'s updated' : 'Once it connects') : (!empty($white_label_report['from_manager']) ? 'until ' . escapeHtml(date('M j, Y', strtotime((string) $own_info['expires']))) : 'At its next check-in')) . '</div>'
                        : '<span class="text-body-secondary">Not set from here</span>')) ?>
                <?= $fact('Updates', $row['managed_instance_update_policy'] === 'auto'
                    ? '<span class="fw-semibold">Automatic</span><div class="text-body-secondary">' . (intval($row['managed_instance_update_delay_days']) > 0 ? intval($row['managed_instance_update_delay_days']) . ' day' . (intval($row['managed_instance_update_delay_days']) === 1 ? '' : 's') . ' after one comes out' : 'As soon as one comes out') . ' - security fixes straight away</div>'
                    : '<span class="fw-semibold">By hand</span><div class="text-body-secondary">From here - its admins can\'t</div>') ?>
                <?php if (managerBackupsReady()) { ?>
                    <?= $fact('Backups', $backup_policy === null ? '<span class="text-body-secondary">Not set from here</span>'
                        : '<span class="fw-semibold">' . ($backup_policy['schedule'] === 'nightly' ? 'Every night at ' . formatTime($backup_policy['time']) : 'None on a schedule') . '</span><div class="text-body-secondary">'
                        . ($backup_policy['schedule'] === 'nightly' ? escapeHtml(backupTypeLabel($backup_policy['type'])) . ', ' : '') . 'keeping ' . intval($backup_policy['keep']) . ' of each type</div>') ?>
                <?php } ?>
            </ul>
        </div>

        <!-- What it says about itself -->
        <div class="card mb-3">
            <div class="card-header py-3">
                <h3 class="card-title"><i class="fas fa-fw fa-server text-secondary me-2"></i>The instance</h3>
            </div>
            <?php if (!$report) { ?>
                <div class="card-body small text-body-secondary">Its details show once it has checked in.</div>
            <?php } else { ?>
                <ul class="list-group list-group-flush small" data-managed-facts>
                    <?= $fact('Version', '<span class="fw-semibold">' . escapeHtml((string) ($app['version'] ?? '')) . '</span>'
                        . (!empty($update['available']) ? ' <span class="text-' . (!empty($update['security']) ? 'danger' : 'primary') . '-emphasis">&rarr; ' . escapeHtml(!empty($update['release']) ? $update['release'] : intval($update['commits'] ?? 0) . ' new') . '</span>' : '')
                        . (!empty($app['branch']) ? '<div class="text-body-secondary">' . escapeHtml($app['branch']) . (!empty($app['commit']) ? ' · <code>' . escapeHtml($app['commit']) . '</code>' : '') . '</div>' : '')) ?>
                    <?= $fact('Database', escapeHtml((string) ($app['db_version'] ?? '')) . (!empty($app['db_latest']) && version_compare((string) $app['db_latest'], (string) ($app['db_version'] ?? ''), '>') ? ' <span class="text-warning-emphasis">&rarr; ' . escapeHtml($app['db_latest']) . '</span>' : '')) ?>
                    <?= $fact('Updates checked', $when($update['checked_at'] ?? null)) ?>
                    <?= $fact('Agents', $agents ? '<span class="fw-semibold">' . (intval($agents['active'] ?? 0) + intval($agents['invites'] ?? 0)) . '</span>' . (intval($agents['limit'] ?? 0) > 0 ? ' of ' . intval($agents['limit']) : '')
                        . (intval($agents['invites'] ?? 0) > 0 ? '<div class="text-body-secondary">' . intval($agents['invites']) . ' invited</div>' : '') : '<span class="text-body-secondary">-</span>') ?>
                    <?= $fact('Clients', intval($report['clients'] ?? 0)) ?>
                    <?php if (is_array($report['white_label'] ?? null)) { ?>
                        <?= $fact('White label', empty($report['white_label']['on']) ? '<span class="text-body-secondary">Off</span>'
                            : 'On<div class="text-body-secondary">' . (!empty($report['white_label']['from_manager']) ? 'As this ITFlow is' : 'Its own key') . '</div>') ?>
                    <?php } ?>
                    <?= $fact('Last backup', $when($backup['last_ok_at'] ?? null, 'None')) ?>
                    <?= $fact('Cron', empty($cron['enabled']) ? '<span class="text-danger-emphasis">Switched off</span>' : 'Last ran ' . $when($cron['last_dispatch_at'] ?? null)) ?>
                    <?= $fact('Errors today', $errors_html) ?>
                    <?php if (!empty($disk['measured_at'])) { ?>
                        <?= $fact('Storage', $size($disk['uploads_mb'] ?? 0) . ' uploads<div class="text-body-secondary">' . $size($disk['db_mb'] ?? 0) . ' database</div>') ?>
                    <?php } ?>
                    <?= $fact('PHP', escapeHtml((string) ($app['php'] ?? ''))) ?>
                    <?= $fact('Time zone', escapeHtml((string) ($report['timezone'] ?? ''))) ?>
                    <?= $fact('Checks in from', '<code>' . escapeHtml((string) $row['managed_instance_last_ip']) . '</code>') ?>
                    <?= $fact('Connected', $when($row['managed_instance_enrolled_at'])) ?>
                </ul>
            <?php } ?>
        </div>

        <?php if (trim((string) $row['managed_instance_notes']) !== '') { ?>
            <div class="card mb-3">
                <div class="card-header py-3">
                    <h3 class="card-title"><i class="fas fa-fw fa-sticky-note text-secondary me-2"></i>Notes</h3>
                </div>
                <div class="card-body small" style="white-space: pre-wrap"><?= escapeHtml($row['managed_instance_notes']) ?></div>
            </div>
        <?php } ?>

    </div>

</div>

<?php if ($waiting && !$removed) { ?>
    <script src="<?= staticFileUrl('/js/auto_reload.js') ?>"></script>
<?php } ?>

<?php
// The History card's charts - drawn by the reports' chart code, after Chart.js in the footer
$page_charts = !empty($history['since']);
require_once "../includes/footer.php";
if ($page_charts) { ?>
    <script src="<?= staticFileUrl('/js/reports.js') ?>"></script>
<?php }
