<?php

/*
 * Managed Instances (Support) - adding and changing them, their connection codes, asking them
 * to update, read-only and suspended, signing in to them as support, clearing their errors and
 * putting them on tickets, and removing them. Support edit access for all of that, full access to
 * delete their backups, remove and delete them (managedCan()); which problems open tickets is an
 * admin's to set. The workings are in functions/managed.php.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

// Off unless config.php turns it on (managerEnabled()) - then none of this answers
if (!managerEnabled()) {
    return;
}

/* An instance's page - in its client's view when the request came from there */
$managed_instance_page = function (int $instance_id, int $client_id) {
    $from_client = $client_id && strpos((string) ($_SERVER['HTTP_REFERER'] ?? ''), 'client_id=') !== false;
    return 'managed_instance.php?' . ($from_client ? "client_id=$client_id&" : '') . "id=$instance_id";
};

/* The instance a request is about, not removed and one of the clients this agent can reach - or back with why */
$managed_instance_for_request = function ($id, bool $connected = false) use ($managed_instance_page) {
    $row = managedInstanceRow(intval($id));
    if (!$row || (intval($row['managed_instance_client_id']) && !hasClientAccess($row['managed_instance_client_id']))) {
        flashAlert("That instance is gone - it may have been deleted", 'error');
        redirect('managed_instances.php');
    }
    if (!empty($row['managed_instance_archived_at'])) {
        flashAlert(escapeHtml($row['managed_instance_name']) . " has been removed", 'error');
        redirect($managed_instance_page(intval($row['managed_instance_id']), intval($row['managed_instance_client_id'])));
    }
    if ($connected && (empty($row['managed_instance_secret_hash']) || trim((string) $row['managed_instance_url']) === '')) {
        flashAlert(escapeHtml($row['managed_instance_name']) . " isn't connected yet", 'error');
        redirect($managed_instance_page(intval($row['managed_instance_id']), intval($row['managed_instance_client_id'])));
    }
    return $row;
};

/* Where to go once an instance is removed or deleted - from its own page, the list (the client's, when it came from there); else back */
$managed_instance_done = function (array $row, string $show = '') {
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if (!preg_match('#/managed_instance\.php#', $referer)) {
        redirect();
    }
    redirect('managed_instances.php?' . http_build_query(array_filter([
        'client_id' => strpos($referer, 'client_id=') !== false ? intval($row['managed_instance_client_id']) : 0,
        'show' => $show,
    ])));
};

/* A client picked for an instance, when this agent can't reach that client - or '' */
$managed_client_refused = function (array $fields) {
    return $fields['client_id'] && !hasClientAccess($fields['client_id']) ? "You can't reach that client" : '';
};

if (isset($_POST['add_managed_instance'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 2);

    [$fields, $error] = managedInstanceFromInput($_POST);
    $error = $error !== '' ? $error : $managed_client_refused($fields);
    if ($error !== '') {
        flashAlert(escapeHtml($error), 'error');
        redirect();
    }

    // The signing key is made now, so a server that can't make one says so before anything connects
    try {
        managerKeys();
    } catch (Throwable $e) {
        flashAlert(escapeHtml($e->getMessage()), 'error');
        redirect();
    }

    mysqli_query($mysqli, "INSERT INTO managed_instances SET managed_instance_uuid = '" . managedUuid() . "', " . managedInstanceSetSql($fields));
    $instance_id = intval(mysqli_insert_id($mysqli));

    $_SESSION['managed_instance_code'][$instance_id] = managedInstanceNewCode($instance_id);

    logAudit("Managed Instance", "Create", "$session_name added managed instance " . escapeSql($fields['name']), $fields['client_id'], $instance_id);

    flashAlert("<strong>" . escapeHtml($fields['name']) . "</strong> created - now connect it with the code below");

    redirect($managed_instance_page($instance_id, intval($fields['client_id'])));

}

if (isset($_POST['edit_managed_instance'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 2);

    $row = $managed_instance_for_request($_POST['managed_instance_id'] ?? 0);
    $instance_id = intval($row['managed_instance_id']);

    [$fields, $error] = managedInstanceFromInput($_POST);
    $error = $error !== '' ? $error : $managed_client_refused($fields);
    if ($error !== '') {
        flashAlert(escapeHtml($error), 'error');
        redirect();
    }
    // Once it has connected, its address is the one it says it has
    if (!empty($row['managed_instance_secret_hash'])) {
        $fields['url'] = null;
    }

    mysqli_query($mysqli, "UPDATE managed_instances SET " . managedInstanceSetSql($fields) . " WHERE managed_instance_id = $instance_id");

    // What changed, for the audit log - what it's set to, in words
    $changes = [];
    if ($row['managed_instance_name'] !== $fields['name']) {
        $changes[] = 'renamed from ' . $row['managed_instance_name'];
    }
    if (intval($row['managed_instance_seat_limit']) !== $fields['seat_limit']) {
        $changes[] = 'seat limit ' . ($fields['seat_limit'] ?: 'none') . ' (was ' . (intval($row['managed_instance_seat_limit']) ?: 'none') . ')';
    }
    if ($row['managed_instance_update_policy'] !== $fields['update_policy'] || intval($row['managed_instance_update_delay_days']) !== $fields['update_delay_days']) {
        $changes[] = 'updates ' . ($fields['update_policy'] === 'auto' ? 'automatic after ' . $fields['update_delay_days'] . ' days' : 'by hand');
    }
    if ((string) $row['managed_instance_white_label_key'] !== $fields['white_label_key']) {
        $changes[] = $fields['white_label_key'] === '' ? 'white-label key taken off' : 'white-label key set';
    }
    if ($row['managed_instance_mode'] !== $fields['mode']) {
        $changes[] = strtolower(MANAGED_MODES[$fields['mode']]) . ' (was ' . strtolower(MANAGED_MODES[$row['managed_instance_mode']] ?? $row['managed_instance_mode']) . ')';
    }
    if (intval($row['managed_instance_client_id']) !== $fields['client_id']) {
        $changes[] = 'client changed';
    }
    if ($fields['url'] !== null && (string) $row['managed_instance_url'] !== $fields['url']) {
        $changes[] = $fields['url'] === '' ? 'address taken off' : 'address ' . $fields['url'];
    }
    if (managerBackupsReady()) {
        $backup_was = managerBackupPolicyFor($row);
        $backup_now = managerBackupPolicyFor(['managed_instance_backup_schedule' => $fields['backup_schedule'], 'managed_instance_backup_time' => $fields['backup_time'],
            'managed_instance_backup_type' => $fields['backup_type'], 'managed_instance_backup_keep' => $fields['backup_keep']]);
        if ($backup_was !== $backup_now) {
            $changes[] = $backup_now === null ? 'backups left to its admins' : 'backups set to ' . managedBackupPolicyText($backup_now);
        }
    }
    if ($changes) {
        logAudit("Managed Instance", "Edit", "$session_name edited managed instance " . escapeSql($fields['name']) . " - " . escapeSql(implode(', ', $changes)), $fields['client_id'], $instance_id);
    }

    flashAlert("<strong>" . escapeHtml($fields['name']) . "</strong> " . ($changes ? 'saved' . (!empty($row['managed_instance_secret_hash']) ? ' - it takes the change at its next check-in' : '') : 'unchanged'));

    redirect();

}

if (isset($_POST['edit_managed_instance_tickets'])) {

    validateCSRFToken();
    enforceAdminPermission();

    if (!managerTicketsReady()) {
        flashAlert("Problem tickets need this install's database update - apply it from Maintenance &gt; Update first", 'error');
        redirect();
    }

    $level = (string) ($_POST['ticket_level'] ?? '');
    $levels = managerTicketLevels();
    if (!isset($levels[$level])) {
        $level = '';
    }
    $category_id = ticketCategoryId($_POST['ticket_category_id'] ?? 0);

    mysqli_query($mysqli, "UPDATE settings SET config_manager_ticket_level = '" . escapeSql($level) . "', config_manager_ticket_category_id = $category_id WHERE company_id = 1");

    logAudit("Managed Instance", "Edit", "$session_name set the problems that open tickets to " . escapeSql($levels[$level]));

    flashAlert($level === '' ? "Problems no longer open tickets" : "<strong>" . escapeHtml($levels[$level]) . "</strong> now open tickets");

    redirect();

}

if (isset($_GET['managed_instance_new_code'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 2);

    $row = $managed_instance_for_request($_GET['managed_instance_new_code']);
    $instance_id = intval($row['managed_instance_id']);

    $_SESSION['managed_instance_code'][$instance_id] = managedInstanceNewCode($instance_id);

    logAudit("Managed Instance", "Code", "$session_name made a new connection code for " . escapeSql($row['managed_instance_name']), intval($row['managed_instance_client_id']), $instance_id);

    redirect($managed_instance_page($instance_id, intval($row['managed_instance_client_id'])));

}

if (isset($_GET['managed_command'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 2);

    $command = (string) $_GET['managed_command'];
    if (!in_array($command, ['update_now', 'check_updates'], true)) {
        flashAlert("That isn't something an instance can be asked", 'error');
        redirect();
    }

    $row = $managed_instance_for_request($_GET['id'] ?? 0, true);
    $instance_id = intval($row['managed_instance_id']);
    $by = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_name FROM users WHERE user_id = " . intval($session_user_id)))[0] ?? 'An admin');

    managedQueueCommand($instance_id, $command, $by);

    logAudit("Managed Instance", $command === 'update_now' ? "Update" : "Check", "$session_name asked " . escapeSql($row['managed_instance_name']) . " to " . strtolower(managedCommandLabel($command)), intval($row['managed_instance_client_id']), $instance_id);

    flashAlert("Asked - <strong>" . escapeHtml($row['managed_instance_name']) . "</strong> picks it up at its next check-in, within a minute");

    redirect();

}

if (isset($_POST['managed_clear_errors'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 2);

    $row = $managed_instance_for_request($_POST['managed_clear_errors'], true);
    $instance_id = intval($row['managed_instance_id']);
    if (!managedErrorsReady()) {
        flashAlert("This needs this install's database update - apply it from Maintenance &gt; Update first", 'error');
        redirect($managed_instance_page($instance_id, intval($row['managed_instance_client_id'])));
    }
    if (!managedInstanceCan($row, 'clear_logs')) {
        flashAlert(escapeHtml($row['managed_instance_name']) . " runs a version that can't clear its errors from here - update it first", 'error');
        redirect($managed_instance_page($instance_id, intval($row['managed_instance_client_id'])));
    }

    $options = managedClearLogsOptions($_POST);
    $by = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_name FROM users WHERE user_id = " . intval($session_user_id)))[0] ?? 'An admin');
    managedQueueCommand($instance_id, 'clear_logs', $by, 'manual', $options);

    logAudit("Managed Instance", "Clear", "$session_name asked " . escapeSql($row['managed_instance_name']) . " to clear its " . escapeSql(managedClearLogsText($options)), intval($row['managed_instance_client_id']), $instance_id);

    flashAlert("Asked - <strong>" . escapeHtml($row['managed_instance_name']) . "</strong> clears its " . escapeHtml(managedClearLogsText($options)) . " at its next check-in, and they go from here once it has");

    redirect();

}

/*
 * Delete backups on an instance - one from its list (backup=, its id there), or those of a type
 * and age with the newest of each type kept. Support full access, as removing an instance is
 */
if (isset($_GET['managed_delete_backup']) || isset($_POST['managed_delete_backups'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 3);

    $row = $managed_instance_for_request($_GET['managed_delete_backup'] ?? $_POST['managed_delete_backups'], true);
    $instance_id = intval($row['managed_instance_id']);
    if (!managedErrorsReady()) {
        flashAlert("This needs this install's database update - apply it from Maintenance &gt; Update first", 'error');
        redirect($managed_instance_page($instance_id, intval($row['managed_instance_client_id'])));
    }
    if (!managedInstanceCan($row, 'delete_backups')) {
        flashAlert(escapeHtml($row['managed_instance_name']) . " runs a version that can't delete its backups from here - update it first", 'error');
        redirect($managed_instance_page($instance_id, intval($row['managed_instance_client_id'])));
    }

    $options = managedDeleteBackupsOptions(isset($_GET['managed_delete_backup']) ? ['ids' => [intval($_GET['backup'] ?? 0)]] : $_POST);
    if (isset($_GET['managed_delete_backup']) && !$options['ids']) {
        flashAlert("Pick a backup to delete", 'error');
        redirect();
    }
    $by = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_name FROM users WHERE user_id = " . intval($session_user_id)))[0] ?? 'An admin');
    managedQueueCommand($instance_id, 'delete_backups', $by, 'manual', $options);

    // In words - the one picked, as its last report has it
    $what = managedDeleteBackupsText($options);
    if (count($options['ids']) === 1) {
        foreach ((array) (managedInstanceReport($row)['backup']['list'] ?? []) as $backup) {
            if (is_array($backup) && intval($backup['id'] ?? 0) === $options['ids'][0]) {
                $what = 'the ' . backupTypeLabel((string) ($backup['type'] ?? '')) . ' from ' . date('M j, Y g:i A', strtotime((string) ($backup['created_at'] ?? 'now')));
            }
        }
    }

    logAudit("Managed Instance", "Delete", "$session_name asked " . escapeSql($row['managed_instance_name']) . " to delete " . escapeSql($what), intval($row['managed_instance_client_id']), $instance_id);

    flashAlert("Asked - <strong>" . escapeHtml($row['managed_instance_name']) . "</strong> deletes " . escapeHtml($what) . " at its next check-in", 'error');

    redirect();

}

/* An error an instance sent, on one of its client's open tickets - with a note */
if (isset($_POST['managed_error_ticket'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 2);

    $error = managedErrorRow($_POST['managed_error_id'] ?? 0);
    if (!$error || (intval($error['managed_instance_client_id']) && !hasClientAccess($error['managed_instance_client_id']))) {
        flashAlert("That error is gone - it may have been cleared", 'error');
        redirect();
    }
    // Its client's ticket - or, with no client to go by, any the agent can reach
    $client_id = managedInstanceTicketClient($error);
    $ticket = ticketRow($_POST['ticket_id'] ?? 0);
    if (!$ticket || ($client_id && intval($ticket['ticket_client_id']) !== $client_id) || !hasClientAccess($ticket['ticket_client_id']) || $ticket['ticket_closed_at'] || $ticket['ticket_resolved_at']) {
        flashAlert("Pick one of the client's open tickets", 'error');
        redirect();
    }
    $client_id = intval($ticket['ticket_client_id']);

    managedErrorToTicket($error, $ticket, mb_substr((string) ($_POST['note'] ?? ''), 0, 5000));
    $reference = $ticket['ticket_prefix'] . $ticket['ticket_number'];

    logAudit("Ticket", "Edit", "$session_name added an error from " . escapeSql($error['managed_instance_name'] . " to ticket $reference"), $client_id, intval($ticket['ticket_id']));

    flashAlert('Error added to <strong>' . escapeHtml($reference) . '</strong>');

    redirect();

}

if (isset($_GET['managed_instance_mode'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 2);

    $mode = (string) $_GET['managed_instance_mode'];
    if (!isset(MANAGED_MODES[$mode])) {
        flashAlert("That isn't a mode", 'error');
        redirect();
    }

    $row = $managed_instance_for_request($_GET['id'] ?? 0);
    $instance_id = intval($row['managed_instance_id']);

    mysqli_query($mysqli, "UPDATE managed_instances SET managed_instance_mode = '$mode' WHERE managed_instance_id = $instance_id");

    logAudit("Managed Instance", "Mode", "$session_name made " . escapeSql($row['managed_instance_name']) . " " . strtolower(MANAGED_MODES[$mode]) . " (was " . strtolower(MANAGED_MODES[$row['managed_instance_mode']] ?? $row['managed_instance_mode']) . ")", intval($row['managed_instance_client_id']), $instance_id);

    flashAlert("<strong>" . escapeHtml($row['managed_instance_name']) . "</strong> is " . strtolower(MANAGED_MODES[$mode]) . (!empty($row['managed_instance_secret_hash']) ? ' from its next check-in' : ' - it takes it when it connects'));

    redirect();

}

if (isset($_GET['managed_support_sign_in'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 2);

    $row = $managed_instance_for_request($_GET['managed_support_sign_in'], true);
    $instance_id = intval($row['managed_instance_id']);
    $me = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_name, user_email FROM users WHERE user_id = " . intval($session_user_id))) ?: [];

    // Straight to its error log, or one category of it - from Errors today on its page
    $page = '';
    if (($_GET['to'] ?? '') === 'errors') {
        $category = is_string($_GET['category'] ?? null) ? mb_substr(trim($_GET['category']), 0, 100) : '';
        $page = 'admin/app_logs.php?' . http_build_query(array_filter(['view' => 'error', 'category' => $category], 'strlen'));
    }

    try {
        $link = managedSupportLink($row, (string) ($me['user_name'] ?? ''), (string) ($me['user_email'] ?? ''), $page);
    } catch (Throwable $e) {
        flashAlert(escapeHtml($e->getMessage()), 'error');
        redirect($managed_instance_page($instance_id, intval($row['managed_instance_client_id'])));
    }

    logAudit("Managed Instance", "Support", "$session_name signed in to " . escapeSql($row['managed_instance_name']) . " as support" . ($page !== '' ? ' to look at its errors' : ''), intval($row['managed_instance_client_id']), $instance_id);

    redirect($link);

}

if (isset($_GET['remove_managed_instance'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 3);

    $row = $managed_instance_for_request($_GET['remove_managed_instance']);
    $instance_id = intval($row['managed_instance_id']);

    mysqli_query($mysqli, "UPDATE managed_instances SET managed_instance_archived_at = NOW(), managed_instance_enroll_hash = NULL, managed_instance_enroll_expires_at = NULL
        WHERE managed_instance_id = $instance_id");
    // What it hasn't picked up, it won't now
    mysqli_query($mysqli, "UPDATE managed_instance_commands SET managed_command_status = 'cancelled', managed_command_result = 'The instance was removed', managed_command_done_at = NOW()
        WHERE managed_command_instance_id = $instance_id AND managed_command_status = 'queued'");

    logAudit("Managed Instance", "Remove", "$session_name removed managed instance " . escapeSql($row['managed_instance_name']), intval($row['managed_instance_client_id']), $instance_id);

    flashAlert("<strong>" . escapeHtml($row['managed_instance_name']) . "</strong> removed" . (!empty($row['managed_instance_secret_hash']) ? ' - it lets go at its next check-in' : ''), 'error');

    $managed_instance_done($row);

}

if (isset($_GET['delete_managed_instance'])) {

    validateCSRFToken();
    enforceUserPermission('module_support', 3);

    $row = managedInstanceRow(intval($_GET['delete_managed_instance']));
    if (!$row || empty($row['managed_instance_archived_at']) || (intval($row['managed_instance_client_id']) && !hasClientAccess($row['managed_instance_client_id']))) {
        flashAlert("Only a removed instance can be deleted", 'error');
        redirect();
    }
    $instance_id = intval($row['managed_instance_id']);

    mysqli_query($mysqli, "DELETE FROM managed_instance_commands WHERE managed_command_instance_id = $instance_id");
    if (managerTicketsReady()) {
        mysqli_query($mysqli, "DELETE FROM managed_instance_issues WHERE managed_issue_instance_id = $instance_id");
    }
    if (managedStatsReady()) {
        mysqli_query($mysqli, "DELETE FROM managed_instance_stats WHERE managed_stat_instance_id = $instance_id");
    }
    if (managedErrorsReady()) {
        mysqli_query($mysqli, "DELETE FROM managed_instance_errors WHERE managed_error_instance_id = $instance_id");
    }
    mysqli_query($mysqli, "DELETE FROM managed_instances WHERE managed_instance_id = $instance_id");

    logAudit("Managed Instance", "Delete", "$session_name deleted managed instance " . escapeSql($row['managed_instance_name']), intval($row['managed_instance_client_id']), $instance_id);

    flashAlert("<strong>" . escapeHtml($row['managed_instance_name']) . "</strong> deleted", 'error');

    $managed_instance_done($row, 'removed');

}
