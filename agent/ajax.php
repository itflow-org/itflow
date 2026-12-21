<?php

/*
 * ajax.php
 * Similar to post.php, but for requests using Asynchronous JavaScript
 * Always returns data in JSON format, unless otherwise specified
 */

require_once "../config.php";
require_once "../functions.php";
require_once "../includes/check_login.php";
require_once "../libs/totp/totp.php";

/*
 * Adding a passkey in Your account > Security (js/passkey.js, functions/passkey.php): their password
 * checked first, so a typo doesn't leave a passkey on their device that doesn't work here - then
 * what to ask the browser for. The passkey itself comes back with the form, to add_your_passkey.
 */
if (isset($_POST['passkey_create_options'])) {
    validateCSRFToken();
    header('Content-Type: application/json');
    if (!passkeysOn()) {
        http_response_code(403);
        exit(json_encode(['error' => 'Passkeys are turned off.']));
    }
    // A security key, for the second step after their password - there only while MFA is on
    $second_step = !empty($_POST['second_step']);
    if ($second_step && (!securityKeysOn() || trim((string) $session_token) === '')) {
        exit(json_encode(['error' => 'Turn on multi-factor authentication first.']));
    }
    [$password_ok, $password_message, $me] = passkeyPasswordCheck($session_user_id, (string) ($_POST['current_password'] ?? ''), $second_step ? 'add a security key' : 'add a passkey');
    if (!$password_ok) {
        exit(json_encode(['error' => $password_message]));
    }
    echo json_encode($second_step ? securityKeyCreateOptions($session_user_id, $me['user_email'], $me['user_name']) : passkeyCreateOptions($session_user_id, $me['user_email'], $me['user_name']));
    exit;
}

/*
 * A timesheet's day, saved as it is typed (agent/js/timesheet.js, functions/timesheets.php): its hours on charge codes and
 * notes, and on California rules its blocks of work, the person's answers about their breaks and why someone else
 * changed them - the same checks as the timesheet itself. Sends back the day again, the figures along the top, leave
 * left, the changes made by others and what still stops it being submitted. Always 200 - the reason in 'error'.
 */
if (isset($_POST['timesheet_save_day'])) {
    validateCSRFToken();
    header('Content-Type: application/json');
    $user_id = intval($_POST['user_id'] ?? 0);
    $period = timesheetPeriodFromRequest($_POST['start'] ?? '');
    $date = (string) ($_POST['date'] ?? '');
    if (!moduleOn('timesheets') || !timesheetMaySee($user_id) || !(timesheetUsers([$user_id])[$user_id] ?? null)) {
        exit(json_encode(['error' => "That timesheet isn't yours."]));
    }
    if (!in_array($date, timesheetDates($period), true)) {
        exit(json_encode(['error' => "That day isn't in this pay period."]));
    }
    // One at a time with a submit or an approval - and checked again once it has the timesheet, so a save can't land after one
    $lock = timesheetLock($user_id, $period['start'], 10);
    if ($lock === '') {
        exit(json_encode(['error' => 'The timesheet is being submitted or approved right now - try again in a moment.']));
    }
    $sheet = timesheetSheet($user_id, $period);
    if (($locked = timesheetWhyLocked($sheet)) !== '') {
        timesheetUnlock($lock);
        exit(json_encode(['error' => $locked]));
    }
    [$ok, $message] = [true, ''];
    if (timesheetCaOn($user_id, $period['end']) && isset($_POST['blocks'])) {
        [$ok, $message] = timesheetCaSave($sheet, $period, $date, (array) $_POST['blocks'], (array) ($_POST['answers'] ?? []), $_POST['reason'] ?? '');
    } elseif (isset($_POST['answers']['rest_missed'])) {
        timesheetRestMissedSave($user_id, $date, !empty($_POST['answers']['rest_missed']));
    }
    if ($ok) {
        [$ok, $message] = timesheetSaveCells(timesheetSheet($user_id, $period), $period, [$date => (array) ($_POST['cells'] ?? [])], [$date => (array) ($_POST['notes'] ?? [])]);
    }
    timesheetUnlock($lock);
    $ca = timesheetCaOn($user_id, $period['end']);
    echo json_encode([
        'ok' => $ok, 'message' => $message,
        'day' => timesheetViewDays($user_id, $period, [$date])[$date] ?? null,
        'summary' => timesheetViewSummary($user_id, $period),
        'leave' => leaveTimesheetBox($user_id),
        'problems' => $ca ? timesheetCaProblems($user_id, $period) : [],
        'changes' => $ca ? timesheetCaChangesBox($user_id, $period, $user_id === intval($session_user_id)) : '',
    ]);
    exit;
}

/*
 * Unlocking the credentials with your password - after a passkey sign-in that couldn't open the
 * vault (vaultUnlock()). The vault session's cookie comes back with the answer.
 */
if (isset($_POST['vault_unlock'])) {
    validateCSRFToken();
    header('Content-Type: application/json');
    [$unlocked, $unlock_message] = vaultUnlock($session_user_id, (string) ($_POST['password'] ?? ''));
    echo json_encode($unlocked ? ['unlocked' => true] : ['error' => $unlock_message]);
    exit;
}

/*
 * Or with a passkey of theirs that opens the vault (vaultUnlockPasskey(), js/passkey.js):
 * vault_unlock_passkey_options is what to ask the browser for, vault_unlock_passkey checks its answer.
 */
if (isset($_POST['vault_unlock_passkey_options']) || isset($_POST['vault_unlock_passkey'])) {
    validateCSRFToken();
    header('Content-Type: application/json');
    if (!passkeyVaultCount($session_user_id)) {
        exit(json_encode(['error' => 'None of your passkeys opens your credentials here - type your password.']));
    }
    if (isset($_POST['vault_unlock_passkey_options'])) {
        exit(json_encode(passkeyUnlockOptions($session_user_id)));
    }
    [$unlocked, $unlock_message] = vaultUnlockPasskey($session_user_id, $_POST);
    echo json_encode($unlocked ? ['unlocked' => true] : ['error' => $unlock_message]);
    exit;
}

/*
 * Markdown for a document's editors (js/document_markdown.js, functions/markdown.php): Markdown as
 * the HTML it shows as - its Preview, switching it to the rich text editor, and Markdown pasted
 * into that editor - and the rich text editor's HTML as Markdown, switching the other way.
 * Changes nothing; answers {html}, or {markdown, kept, dropped}.
 */
if (isset($_GET['markdown_to_html']) || isset($_GET['html_to_markdown'])) {
    header('Content-Type: application/json');
    $text = (string) ($_POST[isset($_GET['markdown_to_html']) ? 'markdown' : 'html'] ?? '');
    if (strlen($text) > 16 * 1024 * 1024) {
        exit(json_encode(['error' => 'That is too long to convert - over 16 MB.']));
    }
    if (isset($_GET['markdown_to_html'])) {
        exit(json_encode(['html' => markdownToHtml($text)]));
    }
    $markdown = htmlToMarkdown($text, $markdown_notes);
    exit(json_encode(['markdown' => $markdown, 'kept' => $markdown_notes['kept'], 'dropped' => $markdown_notes['dropped']]));
}

/*
 * The host in a New / Edit Certificate form, checked when asked: connect,
 * take the certificate it serves and say what it is - OK, for another name,
 * untrusted, expired, or nothing answering - with what will be saved, the
 * client's domain it belongs to, and whether the client has it already.
 */
if (isset($_GET['certificate_check'])) {
    enforceUserPermission('module_support', 2);

    header('Content-Type: application/json');

    $input = trim((string) ($_GET['host'] ?? ''));
    $check_client_id = intval($_GET['client_id'] ?? 0);
    $check_certificate_id = intval($_GET['certificate_id'] ?? 0);

    if ($input === '') {
        echo json_encode(['state' => '', 'message' => '', 'html' => '']);
        exit;
    }
    $host = certificateHost($input);
    if (!$host) {
        echo json_encode(['state' => 'bad', 'message' => "That isn't a host - something like www.example.com, or portal.example.com:8443.", 'html' => '']);
        exit;
    }

    $response = ['host' => $host['display'], 'domain_ids' => [], 'html' => ''];
    $notes = [];
    if (strcasecmp($input, $host['display']) !== 0) {
        $notes[] = "Saved as {$host['display']}.";
    }

    // Already on this client?
    if ($check_client_id) {
        $client_id = $check_client_id;
        enforceClientAccess();
        $host_sql = escapeSql($host['display']);
        $existing = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT certificate_name FROM certificates WHERE certificate_domain = '$host_sql' AND certificate_client_id = $check_client_id AND certificate_id <> $check_certificate_id AND certificate_archived_at IS NULL LIMIT 1"));
        if ($existing) {
            $notes[] = 'This client already has it, as ' . $existing['certificate_name'] . '.';
        }
    }

    // Which of the client's domains it covers - the host's, and those of the names it serves
    $check = certificateCheck($host);
    if ($check_client_id) {
        $response['domain_ids'] = certificateDomainsFor(array_merge([$host['host']], $check['names'] ?? []), $check_client_id);
    }
    if (empty($check['reachable'])) {
        $response['state'] = 'bad';
        $response['message'] = trim(implode(' ', $notes) . " Nothing answered on {$host['display']} - check the host and port. If ITFlow can't reach it, paste the certificate instead.");
        echo json_encode($response);
        exit;
    }

    $state = CERTIFICATE_CHECK_STATES[$check['status']];
    $response['state'] = $check['status'] === 'ok' ? 'ok' : 'warn';
    $response['message'] = trim(implode(' ', $notes) . ' ' . $state['text'] . '.');

    $expiry = certificateExpiry(['certificate_expire' => $check['expire'], 'certificate_issued_at' => $check['issued_at']]);
    $names = $check['names'];
    $response['html'] = '<div class="d-flex flex-wrap gap-2 mb-2">'
        . certificateStatusPill(['certificate_check_status' => $check['status'], 'certificate_domain' => $host['display']])
        . certificateExpiryPill($expiry, true) . '</div>'
        . '<dl class="itflow-asset-dl mb-0">'
        . '<dt>Issuer</dt><dd class="text-break">' . escapeHtml($check['issuer'] ?: 'Unknown') . ($check['self_signed'] ? ' <span class="text-body-secondary">(self-signed)</span>' : '') . '</dd>'
        . '<dt>Valid</dt><dd>' . formatDate($check['issued_at']) . ' to ' . formatDate($check['expire']) . ' <span class="text-body-secondary">(' . $check['days'] . ' days)</span></dd>'
        . '<dt>Covers</dt><dd class="text-break">' . escapeHtml(implode(', ', array_slice($names, 0, 6))) . (count($names) > 6 ? ' <span class="text-body-secondary">and ' . (count($names) - 6) . ' more</span>' : '') . '</dd>'
        . '</dl>';

    echo json_encode($response);
    exit;
}

/*
 * Link picker (js/link_picker.js, functions/link_picker.php) - replaces the
 * Link windows. GET what a record can be linked to, the linked ones ticked;
 * POST what was ticked and unticked, as the picker closes. With flash=1 the
 * message is kept for the page the picker reloads, as a post handler's is.
 */
if (isset($_GET['link_picker'])) {
    header('Content-Type: application/json');
    $answer = linkPickerOptions((string) ($_GET['from'] ?? ''), intval($_GET['id'] ?? 0), (string) ($_GET['to'] ?? ''));
    if (isset($answer['error'])) {
        http_response_code(403);
    }
    echo json_encode($answer);
    exit;
}

if (isset($_POST['link_picker_save'])) {
    validateCSRFToken();
    header('Content-Type: application/json');
    $answer = linkPickerSave((string) ($_POST['from'] ?? ''), intval($_POST['id'] ?? 0), (string) ($_POST['to'] ?? ''),
        (array) ($_POST['add'] ?? []), (array) ($_POST['remove'] ?? []));
    if (isset($answer['error'])) {
        http_response_code(403);
    } elseif (!empty($_POST['flash'])) {
        flashAlert($answer['message'], $answer['type']);
    }
    echo json_encode($answer);
    exit;
}

/*
 * Tag picker (js/tag_picker.js) - replaces the "Assign Tags" modals.
 *
 * tag_picker lists the tags one record, or a bulk selection of records, can
 * have and how many of them have each - posted, as a few hundred ticked are
 * more than an address takes. tag_picker_set ticks a tag on or off for all of them -
 * or, for an admin, makes a new tag and ticks it on - and sends back the
 * redrawn pills for every record, so the page updates in place.
 *
 * Same checks the modals' post handlers made: edit rights on the module and
 * access to each record's client. tagRecordsEditable() does both.
 */
if (isset($_POST['tag_picker'])) {

    validateCSRFToken();
    header('Content-Type: application/json');

    $entity = (string) ($_POST['entity'] ?? '');
    $config = tagEntity($entity);
    $records = $config ? tagRecordsEditable($entity, (array) ($_POST['ids'] ?? [])) : false;

    if ($records === false) {
        http_response_code(403);
        echo json_encode(['error' => 'You cannot change the tags on these.']);
        exit();
    }

    $ids = implode(',', array_keys($records));
    $response = [
        'records' => count($records),
        'type' => $config['type'],
        'create' => (bool) $session_is_admin,
        'manage' => $session_is_admin ? "/admin/tags.php?type={$config['type']}" : '',
        'tags' => []
    ];

    // An archived tag is only offered to take it off the records that still have it
    $sql = mysqli_query($mysqli,
        "SELECT tag_id, tag_name, tag_description, tag_color, tag_icon, tag_archived_at,
            (SELECT COUNT(*) FROM {$config['link_table']}
                WHERE {$config['link_tag']} = tags.tag_id AND {$config['link_record']} IN ($ids)) AS chosen
        FROM tags
        WHERE tag_type = {$config['type']}
        ORDER BY tag_name ASC"
    );
    while ($row = mysqli_fetch_assoc($sql)) {
        if ($row['tag_archived_at'] && !intval($row['chosen'])) {
            continue;
        }
        $response['tags'][] = [
            'id' => intval($row['tag_id']),
            'name' => $row['tag_name'],
            'description' => trim((string) $row['tag_description']) . ($row['tag_archived_at'] ? (trim((string) $row['tag_description']) !== '' ? ' - ' : '') . 'Archived' : ''),
            'color' => tagColor($row['tag_color']),
            'icon' => tagIcon($row['tag_icon']),
            'chosen' => intval($row['chosen'])
        ];
    }

    echo json_encode($response);
    exit();
}

if (isset($_POST['tag_picker_set']) || isset($_POST['tag_picker_create'])) {

    validateCSRFToken();

    header('Content-Type: application/json');

    $entity = (string) ($_POST['entity'] ?? '');
    $config = tagEntity($entity);
    $records = $config ? tagRecordsEditable($entity, (array) ($_POST['ids'] ?? [])) : false;

    if ($records === false) {
        http_response_code(403);
        echo json_encode(['error' => 'You cannot change the tags on these.']);
        exit();
    }

    $type = $config['type'];
    $link = $config['link_table'];
    $link_record = $config['link_record'];
    $link_tag = $config['link_tag'];

    if (isset($_POST['tag_picker_create'])) {

        // Making tags is an admin job everywhere else (Admin > Lists > Tags), so it is here too
        $name = trim((string) ($_POST['name'] ?? ''));
        if (!$session_is_admin || $name === '' || mb_strlen($name) > 200) {
            http_response_code(403);
            echo json_encode(['error' => 'That tag cannot be made here.']);
            exit();
        }
        $name_sql = escapeSql($name);

        // Typing the name of a tag that already exists just picks it - an archived one comes back
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT tag_id, tag_archived_at FROM tags WHERE tag_type = $type AND LOWER(tag_name) = LOWER('$name_sql') LIMIT 1"));
        if ($row) {
            $tag_id = intval($row['tag_id']);
            if ($row['tag_archived_at']) {
                tagRestore($tag_id);
                logAudit("Tag", "Restore", "$session_name restored {$config['label']} tag $name_sql", 0, $tag_id);
            }
        } else {
            $tag_id = tagCreate(['name' => $name, 'description' => '', 'type' => $type, 'color' => tagNextColor($type), 'icon' => 'tag']);
            logAudit("Tag", "Create", "$session_name created {$config['label']} tag $name_sql", 0, $tag_id);
        }
        $on = true;

    } else {
        $tag_id = intval($_POST['tag_id'] ?? 0);
        $on = !empty($_POST['on']);
    }

    // The tag has to be one of this kind of record's tags
    $tag = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT tag_name, tag_archived_at FROM tags WHERE tag_id = $tag_id AND tag_type = $type"));
    if (!$tag) {
        http_response_code(404);
        echo json_encode(['error' => 'That tag no longer exists.']);
        exit();
    }
    // An archived tag can come off records, not go on more
    if ($on && $tag['tag_archived_at']) {
        http_response_code(409);
        echo json_encode(['error' => 'That tag is archived.']);
        exit();
    }
    $tag_name = escapeSql($tag['tag_name']);

    $changed = 0;
    foreach ($records as $record_id => $record) {
        $has = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM $link WHERE $link_record = $record_id AND $link_tag = $tag_id")) > 0;
        $record_name = escapeSql($record['name']);
        if ($on && !$has) {
            mysqli_query($mysqli, "INSERT INTO $link SET $link_record = $record_id, $link_tag = $tag_id");
            logAudit($config['log'], "Edit", "$session_name added tag $tag_name to $record_name", $record['client_id'], $record_id);
            if ($entity === 'ticket') {
                logTicketHistory($record_id, "$session_name added tag $tag_name");
            }
            $changed++;
        } elseif (!$on && $has) {
            mysqli_query($mysqli, "DELETE FROM $link WHERE $link_record = $record_id AND $link_tag = $tag_id");
            logAudit($config['log'], "Edit", "$session_name removed tag $tag_name from $record_name", $record['client_id'], $record_id);
            if ($entity === 'ticket') {
                logTicketHistory($record_id, "$session_name removed tag $tag_name");
            }
            $changed++;
        }
    }

    $filter = (string) ($_POST['filter'] ?? '');
    $pills = [];
    foreach (tagsForRecords($entity, array_keys($records)) as $record_id => $tags) {
        $pills[$record_id] = tagPills($entity, $record_id, $tags, $filter);
    }

    echo json_encode(['tag_id' => $tag_id, 'changed' => $changed, 'pills' => $pills]);
    exit();
}

/*
 * Quick pickers (js/quick_pick.js) - a ticket's status, priority, assignee
 * and billable, a project's manager, a recurring ticket's assignee, a
 * service's importance and an asset's status and location, changed in place instead of through a modal. GET lists the choices; POST makes the change through the same
 * functions the post.php handlers use (functions/ticket_fields.php) and sends
 * back the redrawn values.
 */
if (isset($_GET['quick_pick_options'])) {

    header('Content-Type: application/json');
    enforceUserPermission('module_support', 2);

    $field = (string) ($_GET['field'] ?? '');
    $options = [];

    if ($field === 'priority') {
        $colors = ['Urgent' => 'var(--bs-emphasis-color)', 'High' => 'var(--bs-danger)', 'Medium' => 'var(--bs-warning)', 'Low' => 'var(--bs-info)'];
        foreach (TICKET_PRIORITIES as $priority) {
            $options[] = ['value' => $priority, 'label' => $priority, 'color' => $colors[$priority]];
        }
    } elseif ($field === 'status') {
        $all_statuses = ticketStatusesAll();
        foreach (ticketPickableStatuses() as $status_id => $status) {
            $options[] = ['value' => (string) $status_id, 'label' => $status['ticket_status_name'], 'color' => ticketStatusColor($status['ticket_status_color']),
                'title' => isset($all_statuses[$status_id]) ? ticketStatusAbout($all_statuses[$status_id]) : ''];
        }
    } elseif ($field === 'billable') {
        $options[] = ['value' => '1', 'label' => 'Billable', 'icon' => 'fas fa-dollar-sign', 'description' => 'Shows under Unbilled Time once done, until invoiced'];
        $options[] = ['value' => '0', 'label' => 'Not billable', 'icon' => 'fas fa-minus'];
    } elseif ($field === 'assignee' || $field === 'recurring_assignee') {
        $options = quickPickAgents();
    } elseif ($field === 'project_manager') {
        $options = quickPickAgents('No manager');
    } elseif ($field === 'service_importance') {
        $colors = ['High' => 'var(--bs-danger)', 'Medium' => 'var(--bs-warning)', 'Low' => 'var(--bs-secondary)'];
        $descriptions = ['High' => 'Down means the client cannot work', 'Medium' => 'Down hurts, but there is a way round it', 'Low' => 'Down is an inconvenience'];
        foreach (SERVICE_IMPORTANCE as $importance) {
            $options[] = ['value' => $importance, 'label' => $importance, 'color' => $colors[$importance], 'description' => $descriptions[$importance]];
        }
    } elseif ($field === 'network_type') {
        foreach (NETWORK_TYPES as $type => [$icon, $tone, $hint]) {
            $options[] = ['value' => $type, 'label' => $type, 'icon' => "fas $icon", 'color' => networkToneColor($tone), 'description' => $hint];
        }
    } elseif (in_array($field, TICKET_QUICK_FIELDS, true)) {
        // A ticket's category, contact, site or SLA plan - contacts and sites are its client's (functions/ticket_fields.php)
        $options = ticketQuickOptions($field, intval($_GET['scope'] ?? 0));
        if ($options === null) {
            http_response_code(403);
            echo json_encode(['error' => 'You cannot see that client.']);
            exit();
        }
    } elseif (in_array($field, ASSET_QUICK_FIELDS, true)) {
        // Locations are the client's own - functions/asset.php
        $options = assetQuickOptions($field, intval($_GET['scope'] ?? 0));
        if ($options === null) {
            http_response_code(403);
            echo json_encode(['error' => 'You cannot see that client.']);
            exit();
        }
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Unknown field']);
        exit();
    }

    echo json_encode(['options' => $options]);
    exit();
}

if (isset($_POST['quick_pick_set'])) {

    validateCSRFToken();

    header('Content-Type: application/json');

    $field = (string) ($_POST['field'] ?? '');
    $value = (string) ($_POST['value'] ?? '');
    $ticket_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));

    // An asset's status, location or contact - assets of clients this agent
    // can reach, with the same permission as Edit Asset (functions/asset.php)
    if (in_array($field, ASSET_QUICK_FIELDS, true)) {
        $asset_ids = $ticket_ids;
        $allowed = lookupUserPermission('module_support') >= 2 && $asset_ids;
        foreach ($allowed ? $asset_ids : [] as $id) {
            $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_client_id FROM assets WHERE asset_id = $id"));
            if (!$row || !hasClientAccess($row['asset_client_id'])) {
                $allowed = false;
                break;
            }
        }
        if (!$allowed) {
            http_response_code(403);
            echo json_encode(['error' => 'You cannot change that on these assets.']);
            exit();
        }

        $message = '';
        $response = ['records' => []];
        foreach ($asset_ids as $id) {
            [$ok, $message] = assetQuickSet($id, $field, $value);
            if (!$ok) {
                http_response_code(422);
                echo json_encode(['error' => $message]);
                exit();
            }
            $response['records'][$id] = assetQuickRecord($id, $field);
        }
        $response['message'] = count($asset_ids) === 1 ? $message : 'Updated ' . count($asset_ids) . ' assets';
        echo json_encode($response);
        exit();
    }

    // A service's importance - services of clients this agent can reach, not archived, like Edit Service
    // A network's type - networks of clients this agent can reach, like Edit Network
    if ($field === 'network_type') {
        $allowed = networkCan(2) && $ticket_ids && isset(NETWORK_TYPES[$value]);
        $rows = [];
        foreach ($allowed ? $ticket_ids : [] as $id) {
            $row = networkRow($id);
            if (!$row || !hasClientAccess($row['network_client_id'])) {
                $allowed = false;
                break;
            }
            $rows[$id] = $row;
        }
        if (!$allowed) {
            http_response_code(403);
            echo json_encode(['error' => 'You cannot change that on these networks.']);
            exit();
        }

        $response = ['records' => []];
        foreach ($rows as $id => $row) {
            mysqli_query($mysqli, "UPDATE networks SET network_type = '$value' WHERE network_id = $id");
            if ($row['network_type'] !== $value) {
                logAudit("Network", "Edit", "$session_name changed the type of network " . escapeSql($row['network_name']) . " from " . escapeSql(networkType($row)) . " to $value", intval($row['network_client_id']), $id);
            }
            $html = networkTypeLabel($value);
            $response['records'][$id] = ['current' => $value, 'html' => ['list' => $html, 'detail' => $html]];
        }
        $response['message'] = count($rows) === 1 ? 'Type set to ' . $value : 'Updated ' . count($rows) . ' networks';
        echo json_encode($response);
        exit();
    }

    if ($field === 'service_importance') {
        $service_ids = $ticket_ids;
        $allowed = serviceCan(2) && $service_ids && in_array($value, SERVICE_IMPORTANCE, true);
        $rows = [];
        foreach ($allowed ? $service_ids : [] as $id) {
            $row = serviceRow($id);
            if (!$row || $row['service_archived_at'] || !hasClientAccess($row['service_client_id'])) {
                $allowed = false;
                break;
            }
            $rows[$id] = $row;
        }
        if (!$allowed) {
            http_response_code(403);
            echo json_encode(['error' => 'You cannot change that on these services.']);
            exit();
        }

        $response = ['records' => []];
        foreach ($rows as $id => $row) {
            mysqli_query($mysqli, "UPDATE services SET service_importance = '$value' WHERE service_id = $id");
            if ($row['service_importance'] !== $value) {
                logAudit("Service", "Edit", "$session_name changed the importance of service " . escapeSql($row['service_name']) . " from {$row['service_importance']} to $value", intval($row['service_client_id']), $id);
            }
            $html = serviceImportancePill($value);
            $response['records'][$id] = ['current' => $value, 'html' => ['list' => $html, 'detail' => $html]];
        }
        $response['message'] = count($rows) === 1 ? 'Importance set to ' . $value : 'Updated ' . count($rows) . ' services';
        echo json_encode($response);
        exit();
    }

    // A ticket's category, contact, site or SLA plan - one ticket, open or resolved but not closed, of a client this agent
    // can reach. The page draws itself again after (agent/js/ticket_live.js), so the value is all that comes back
    if (in_array($field, TICKET_QUICK_FIELDS, true)) {
        $row = count($ticket_ids) === 1 && lookupUserPermission('module_support') >= 2 ? ticketFieldsRow($ticket_ids[0]) : null;
        if (!$row || $row['ticket_closed_at'] || (intval($row['ticket_client_id']) && !hasClientAccess($row['ticket_client_id']))) {
            http_response_code(403);
            echo json_encode(['error' => 'You cannot change that on this ticket.']);
            exit();
        }
        [$ok, $message] = ticketQuickSet($ticket_ids[0], $field, $value);
        if (!$ok) {
            http_response_code(422);
            echo json_encode(['error' => $message]);
            exit();
        }
        echo json_encode(['records' => [], 'message' => $message, 'refresh' => true]);
        exit();
    }

    // A project's manager or a recurring ticket's assignee - open projects
    // and recurring tickets of clients this agent can reach, like their edit modals
    if ($field === 'project_manager' || $field === 'recurring_assignee') {
        $is_project = $field === 'project_manager';
        $allowed = lookupUserPermission('module_support') >= 2 && $ticket_ids;
        foreach ($allowed ? $ticket_ids : [] as $id) {
            $row = mysqli_fetch_assoc(mysqli_query($mysqli, $is_project
                ? "SELECT project_client_id AS client_id, project_completed_at IS NULL AND project_archived_at IS NULL AS is_open FROM projects WHERE project_id = $id"
                : "SELECT recurring_ticket_client_id AS client_id, 1 AS is_open FROM recurring_tickets WHERE recurring_ticket_id = $id"
            ));
            if (!$row || !$row['is_open'] || (intval($row['client_id']) && !hasClientAccess($row['client_id']))) {
                $allowed = false;
                break;
            }
        }
        if (!$allowed) {
            http_response_code(403);
            echo json_encode(['error' => 'You cannot change that here.']);
            exit();
        }

        $response = ['records' => []];
        foreach ($ticket_ids as $id) {
            [$ok, $message] = $is_project ? projectChangeManager($id, intval($value)) : recurringTicketChangeAssignee($id, intval($value));
            if (!$ok) {
                http_response_code(422);
                echo json_encode(['error' => $message]);
                exit();
            }
            $row = mysqli_fetch_assoc(mysqli_query($mysqli, $is_project
                ? "SELECT project_manager AS user_id, user_name, user_avatar FROM projects LEFT JOIN users ON user_id = project_manager WHERE project_id = $id"
                : "SELECT recurring_ticket_assigned_to AS user_id, user_name, user_avatar FROM recurring_tickets LEFT JOIN users ON user_id = recurring_ticket_assigned_to WHERE recurring_ticket_id = $id"
            ));
            $html = formatAssignee($row['user_id'], $row['user_name'], $row['user_avatar'], false, $is_project ? 'No manager' : 'Unassigned');
            $response['records'][$id] = ['current' => (string) intval($row['user_id']), 'html' => ['list' => $html, 'detail' => $html]];
        }
        $response['message'] = $message;
        echo json_encode($response);
        exit();
    }

    $allowed = lookupUserPermission('module_support') >= 2
        && in_array($field, ['priority', 'assignee', 'billable', 'status'], true)
        && ($field !== 'billable' || lookupUserPermission('module_sales') >= 2)
        && $ticket_ids;

    // Every ticket has to be one this agent can reach, and still open
    // for priority and assignee - the same tickets the pickers are shown on
    if ($allowed) {
        foreach ($ticket_ids as $ticket_id) {
            $row = ticketFieldsRow($ticket_id);
            if (!$row || (intval($row['ticket_client_id']) && !hasClientAccess($row['ticket_client_id']))
                || ($field !== 'billable' && $row['ticket_closed_at'])) {
                $allowed = false;
                break;
            }
        }
    }
    if (!$allowed) {
        http_response_code(403);
        echo json_encode(['error' => 'You cannot change that on these tickets.']);
        exit();
    }

    $message = '';
    $response = ['records' => []];
    foreach ($ticket_ids as $ticket_id) {
        if ($field === 'priority') {
            [$ok, $message] = ticketChangePriority($ticket_id, $value);
        } elseif ($field === 'assignee') {
            [$ok, $message] = ticketChangeAssignee($ticket_id, intval($value));
        } elseif ($field === 'status') {
            [$ok, $message] = ticketChangeStatus($ticket_id, intval($value));
        } else {
            [$ok, $message] = ticketChangeBillable($ticket_id, intval($value));
        }
        if (!$ok) {
            http_response_code(422);
            echo json_encode(['error' => strip_tags($message)]);
            exit();
        }

        // Redraw what changed, in both looks, plus the status (assigning a New ticket opens it)
        $row = mysqli_fetch_assoc(mysqli_query($mysqli,
            "SELECT ticket_priority, ticket_assigned_to, ticket_billable, ticket_closed_at, ticket_resolved_at, ticket_status,
                ticket_status_name, ticket_status_color, user_name, user_avatar
            FROM tickets
            LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
            LEFT JOIN users ON user_id = ticket_assigned_to
            WHERE ticket_id = $ticket_id"
        ));
        $is_open = empty($row['ticket_resolved_at']) && empty($row['ticket_closed_at']);
        if ($field === 'priority') {
            $current = $row['ticket_priority'];
            $html = ['list' => ticketPriorityHtml($current, 'list'), 'detail' => ticketPriorityHtml($current, 'detail')];
        } elseif ($field === 'assignee') {
            $current = (string) intval($row['ticket_assigned_to']);
            $assignee = formatAssignee($row['ticket_assigned_to'], $row['user_name'], $row['user_avatar'], $is_open);
            $html = ['list' => $assignee, 'detail' => $assignee];
        } elseif ($field === 'status') {
            $current = (string) intval($row['ticket_status']);
            $html = ['list' => ticketStatusHtml($row['ticket_status_name'], $row['ticket_status_color'], 'list'), 'detail' => ticketStatusHtml($row['ticket_status_name'], $row['ticket_status_color'], 'detail')];
        } else {
            $current = (string) intval($row['ticket_billable']);
            $html = ['list' => ticketBillableHtml($current, 'list'), 'detail' => ticketBillableHtml($current, 'detail')];
        }
        $response['records'][$ticket_id] = [
            'current' => $current,
            'html' => $html,
            'status_id' => intval($row['ticket_status']),
            'status' => ['list' => ticketStatusHtml($row['ticket_status_name'], $row['ticket_status_color'], 'list'), 'detail' => ticketStatusHtml($row['ticket_status_name'], $row['ticket_status_color'], 'detail')]
        ];
    }

    $response['message'] = count($ticket_ids) === 1 ? strip_tags($message) : 'Updated ' . count($ticket_ids) . ' tickets';
    echo json_encode($response);
    exit();
}

if (isset($_POST['client_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_client', 2);

    $client_id = intval($_POST['client_id']);
    $notes = escapeSql($_POST['notes']);

    enforceClientAccess();

    // Update notes
    mysqli_query($mysqli, "UPDATE clients SET client_notes = '$notes' WHERE client_id = $client_id");

    // Logging
    logAudit("Client", "Edit", "$session_name edited client notes", $client_id);

}

/*
 * Inline notes for sales documents.
 *
 * These replace the invoice/quote/recurring-invoice note modals, which posted
 * to post.php and reloaded the page. Same permission, client-access and audit
 * behaviour as those handlers had - only the delivery changed.
 */

if (isset($_POST['invoice_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $invoice_id = intval($_POST['invoice_id']);
    $note = escapeSql($_POST['note']);

    $sql = mysqli_query($mysqli, "SELECT invoice_client_id, invoice_number, invoice_prefix FROM invoices WHERE invoice_id = $invoice_id");
    $row = mysqli_fetch_assoc($sql);
    $invoice_prefix = escapeSql($row['invoice_prefix']);
    $invoice_number = intval($row['invoice_number']);
    $client_id = intval($row['invoice_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli, "UPDATE invoices SET invoice_note = '$note' WHERE invoice_id = $invoice_id");

    logAudit("Invoice", "Edit", "$session_name edited notes on invoice $invoice_prefix$invoice_number", $client_id, $invoice_id);

}

if (isset($_POST['quote_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $quote_id = intval($_POST['quote_id']);
    $note = escapeSql($_POST['note']);

    $sql = mysqli_query($mysqli, "SELECT quote_client_id, quote_number, quote_prefix FROM quotes WHERE quote_id = $quote_id");
    $row = mysqli_fetch_assoc($sql);
    $quote_prefix = escapeSql($row['quote_prefix']);
    $quote_number = intval($row['quote_number']);
    $client_id = intval($row['quote_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli, "UPDATE quotes SET quote_note = '$note' WHERE quote_id = $quote_id");

    logAudit("Quote", "Edit", "$session_name edited notes on quote $quote_prefix$quote_number", $client_id, $quote_id);

}

if (isset($_POST['product_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    // A product's internal notes, from its page
    $product_id = intval($_POST['product_id'] ?? 0);
    $product = productRow($product_id);
    if (!$product) {
        http_response_code(404);
        exit;
    }
    productSave(['notes' => (string) ($_POST['note'] ?? '')], $product_id);

    logAudit("Product", "Edit", "$session_name edited notes on product " . escapeSql($product['product_name']), 0, $product_id);

}

if (isset($_POST['recurring_invoice_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_id = intval($_POST['recurring_invoice_id']);
    $note = escapeSql($_POST['note']);

    $sql = mysqli_query($mysqli, "SELECT recurring_invoice_prefix, recurring_invoice_number, recurring_invoice_client_id FROM recurring_invoices WHERE recurring_invoice_id = $recurring_invoice_id");
    $row = mysqli_fetch_assoc($sql);
    $recurring_invoice_prefix = escapeSql($row['recurring_invoice_prefix']);
    $recurring_invoice_number = intval($row['recurring_invoice_number']);
    $client_id = intval($row['recurring_invoice_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_note = '$note' WHERE recurring_invoice_id = $recurring_invoice_id");

    logAudit("Recurring Invoice", "Edit", "$session_name edited notes on recurring invoice $recurring_invoice_prefix$recurring_invoice_number", $client_id, $recurring_invoice_id);

}

if (isset($_POST['contact_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_client', 2);

    $contact_id = intval($_POST['contact_id']);
    $notes = escapeSql($_POST['notes']);

    // Get Contact Details and Client ID for Logging
    $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id
        FROM contacts WHERE contact_id = $contact_id"
    );
    $row = mysqli_fetch_assoc($sql);
    $contact_name = escapeSql($row['contact_name']);
    $client_id = intval($row['contact_client_id']);

    enforceClientAccess();

    // Update notes
    mysqli_query($mysqli, "UPDATE contacts SET contact_notes = '$notes' WHERE contact_id = $contact_id");

    // Logging
    logAudit("Contact", "Edit", "$session_name edited contact notes for $contact_name", $client_id, $contact_id);

}

if (isset($_POST['asset_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_POST['asset_id']);
    $notes = escapeSql($_POST['notes']);

    // Get Asset Details and Client ID for Logging
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id
        FROM assets WHERE asset_id = $asset_id"
    );
    $row = mysqli_fetch_assoc($sql);
    $asset_name = escapeSql($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    // Update notes
    mysqli_query($mysqli, "UPDATE assets SET asset_notes = '$notes' WHERE asset_id = $asset_id");

    // Logging
    logAudit("Asset", "Edit", "$session_name edited asset notes for $asset_name", $client_id, $asset_id);

}

/*
 * Location notes (access, parking, alarm) - the location page and quick look save on blur
 */
if (isset($_POST['location_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_client', 2);

    $row = locationRow($_POST['location_id'] ?? 0);
    if (!$row) {
        exit;
    }
    $client_id = intval($row['location_client_id']);

    enforceClientAccess();

    $location_id = intval($row['location_id']);
    $notes = escapeSql($_POST['notes'] ?? '');
    mysqli_query($mysqli, "UPDATE locations SET location_notes = '$notes' WHERE location_id = $location_id");

    logAudit("Location", "Edit", "$session_name edited the notes on location " . escapeSql($row['location_name']), $client_id, $location_id);

}

/*
 * Vendor notes (escalation path, who is authorised to call) - the vendor page saves on blur
 */
if (isset($_POST['vendor_set_notes'])) {

    validateCSRFToken();

    $row = vendorRow($_POST['vendor_id'] ?? 0);
    if (!$row) {
        exit;
    }
    $client_id = intval($row['vendor_client_id']);

    vendorEnforce($client_id, 2);

    $vendor_id = intval($row['vendor_id']);
    $notes = escapeSql($_POST['notes'] ?? '');
    mysqli_query($mysqli, "UPDATE vendors SET vendor_notes = '$notes' WHERE vendor_id = $vendor_id");

    logAudit("Vendor", "Edit", "$session_name edited the notes on vendor " . escapeSql($row['vendor_name']), $client_id, $vendor_id);

}

/*
 * License quick notes - the license page and quick look save on blur
 */
if (isset($_POST['software_set_notes'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $software_id = intval($_POST['software_id'] ?? 0);
    $row = softwareRow($software_id);
    if (!$row) {
        exit;
    }
    $client_id = intval($row['software_client_id']);

    enforceClientAccess();

    $notes = escapeSql($_POST['notes'] ?? '');
    mysqli_query($mysqli, "UPDATE software SET software_notes = '$notes' WHERE software_id = $software_id");

    logAudit("License", "Edit", "$session_name edited the notes on license " . escapeSql($row['software_name']), $client_id, $software_id);

}

/*
 * Ticketing Collision Detection/Avoidance
 * Called upon loading a ticket, and every 2 mins thereafter
 * Is used in conjunction with ticket_query_views to show who is currently viewing a ticket
 */
if (isset($_GET['ticket_add_view'])) {
    $ticket_id = intval($_GET['ticket_id'] ?? 0);
    $view_ticket = ticketRow($ticket_id);

    // Only a ticket this agent may open - the list of who is looking is no one else's business
    if (lookupUserPermission('module_support') >= 1 && $view_ticket && (!intval($view_ticket['ticket_client_id']) || hasClientAccess($view_ticket['ticket_client_id']))) {
        mysqli_query($mysqli, "INSERT INTO ticket_views SET view_ticket_id = $ticket_id, view_user_id = $session_user_id, view_timestamp = NOW()");
    }
}

/*
 * Ticketing Collision Detection/Avoidance
 * Who else is on a ticket - the agents who looked at it in the last two minutes, and which of
 * them are writing a reply (their unsent reply saved in that time, functions/ticket_reply_draft.php)
 * - as their faces for beside its subject ('html'), and in words ('message'). And its newest reply
 * (last_reply_*) and change (last_change_*), for the page to say one came from someone else since it was opened.
 * Called upon loading a ticket, and every 30 seconds thereafter
 */
if (isset($_GET['ticket_query_views'])) {
    header('Content-Type: application/json');

    $ticket_id = intval($_GET['ticket_id'] ?? 0);
    $view_ticket = ticketRow($ticket_id);
    $users = [];
    $last_reply = null;
    $last_change = null;

    if (lookupUserPermission('module_support') >= 1 && $view_ticket && (!intval($view_ticket['ticket_client_id']) || hasClientAccess($view_ticket['ticket_client_id']))) {
        // Its newest reply - for the page to say when one came in after it was opened, by anyone but this agent - and its newest
        // change (ticket_history), for one made somewhere else since
        $last_reply = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply_id, ticket_reply_type, ticket_reply_by, " . ticketReplyVendorColumn() . ", user_name, contact_name FROM ticket_replies
            LEFT JOIN users ON ticket_reply_type != 'Client' AND user_id = ticket_reply_by
            LEFT JOIN contacts ON ticket_reply_type = 'Client' AND contact_id = ticket_reply_by
            WHERE ticket_reply_ticket_id = $ticket_id AND ticket_reply_archived_at IS NULL
            ORDER BY ticket_reply_id DESC LIMIT 1"));
        $last_change = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_history_id, ticket_history_description FROM ticket_history
            WHERE ticket_history_ticket_id = $ticket_id ORDER BY ticket_history_id DESC LIMIT 1"));

        $query = mysqli_query($mysqli, "SELECT DISTINCT user_id, user_name, user_avatar FROM ticket_views JOIN users ON view_user_id = user_id
            WHERE view_ticket_id = $ticket_id AND view_user_id != $session_user_id AND view_timestamp > DATE_SUB(NOW(), INTERVAL 2 MINUTE) ORDER BY user_name");
        while ($row = mysqli_fetch_assoc($query)) {
            $users[intval($row['user_id'])] = $row + ['replying' => false];
        }
        if ($users && ticketReplyDraftsReady()) {
            $query = mysqli_query($mysqli, "SELECT user_id FROM ticket_reply_drafts WHERE ticket_id = $ticket_id AND user_id IN (" . implode(',', array_keys($users)) . ")
                AND draft_updated_at > DATE_SUB(NOW(), INTERVAL 2 MINUTE)");
            while ($row = mysqli_fetch_row($query)) {
                $users[intval($row[0])]['replying'] = true;
            }
        }
    }

    $names = array_column($users, 'user_name');
    $response = ['message' => '', 'html' => ''];
    if ($last_reply) {
        $response['last_reply_id'] = intval($last_reply['ticket_reply_id']);
        $response['last_reply_mine'] = $last_reply['ticket_reply_type'] !== 'Client' && intval($last_reply['ticket_reply_by']) === intval($session_user_id);
        $response['last_reply_by'] = (string) ($last_reply['ticket_reply_type'] === 'Client' ? ($last_reply['contact_name'] ?: 'The client')
            : ($last_reply['user_name'] ?: (intval($last_reply['ticket_reply_vendor']) === 1 ? 'The vendor' : 'Someone')));
        $response['last_reply_internal'] = $last_reply['ticket_reply_type'] === 'Internal';
    }
    if ($last_change) {
        $response['last_change_id'] = intval($last_change['ticket_history_id']);
        $response['last_change'] = (string) $last_change['ticket_history_description'];
    }
    if (count($names) > 1) {
        $response['message'] = "<i class='fas fa-fw fa-eye me-2'></i>" . escapeHtml(implode(", ", $names) . " are viewing this ticket.");
    } elseif ($names) {
        $response['message'] = "<i class='fas fa-fw fa-eye me-2'></i>" . escapeHtml($names[0] . " is viewing this ticket.");
    }
    foreach ($users as $user_id => $user) {
        $words = $user['user_name'] . ($user['replying'] ? ' is writing a reply' : ' is looking at this ticket');
        $response['html'] .= '<span class="ticket-viewer' . ($user['replying'] ? ' is-replying' : '') . '" title="' . escapeHtml($words) . '">'
            . userAvatar($user_id, $user['user_name'], $user['user_avatar'], 'sm')
            . ($user['replying'] ? '<span class="ticket-viewer-typing" aria-hidden="true"><i class="fas fa-pen"></i></span>' : '')
            . '<span class="visually-hidden">' . escapeHtml($words) . '</span></span>';
    }

    echo json_encode($response);
}

/*
 * Whose access a client merge changes (agent/modals/client/client_merge.php) - restricted agents
 * who can see one of the two clients and not the other.
 */
if (isset($_GET['client_merge_access'])) {
    header('Content-Type: application/json');
    $from = intval($_GET['client_merge_access']);
    $into = intval($_GET['into'] ?? 0);
    $changes = [];
    // With your own company's client record one of the two, what the merge does to the other (clientMergeOwnNote(), functions/client.php)
    $own = '';
    if (lookupUserPermission('module_client') >= 3 && hasClientAccess($from) && hasClientAccess($into)) {
        foreach (clientMergeAccessChanges($from, $into) as $name => $what) {
            $changes[] = ['name' => $name, 'what' => $what];
        }
        $own = clientMergeOwnNote($from, $into);
    }
    echo json_encode(['changes' => $changes, 'own' => $own]);
    exit;
}

/*
 * A client at a glance, for the card that shows when a client's name is hovered (js/client_card.js):
 * its type, primary contact and how to reach them, its main site's phone and address, and its open
 * tickets. Text only - the page builds the card with textContent.
 */
if (isset($_GET['client_card'])) {
    header('Content-Type: application/json');

    $card_client_id = intval($_GET['client_card']);
    if (lookupUserPermission('module_client') < 1 || !$card_client_id || !hasClientAccess($card_client_id)) {
        echo json_encode(['ok' => false]);
        exit;
    }
    $client = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_name, client_type, client_website, client_archived_at FROM clients WHERE client_id = $card_client_id"));
    if (!$client) {
        echo json_encode(['ok' => false]);
        exit;
    }
    $card = [
        'ok' => true,
        'name' => (string) $client['client_name'],
        'type' => (string) $client['client_type'],
        'archived' => $client['client_archived_at'] !== null,
        'url' => "client_overview.php?client_id=$card_client_id",
        'contact' => null,
        'site' => null,
        'open_tickets' => null,
    ];
    $contact = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_title, contact_email, contact_phone, contact_phone_country_code, contact_extension,
            contact_mobile, contact_mobile_country_code
        FROM contacts WHERE contact_client_id = $card_client_id AND contact_archived_at IS NULL ORDER BY contact_primary DESC, contact_important DESC, contact_name LIMIT 1"));
    if ($contact) {
        $phone_number = $contact['contact_phone'] ?: $contact['contact_mobile'];
        $phone_country = $contact['contact_phone'] ? $contact['contact_phone_country_code'] : $contact['contact_mobile_country_code'];
        $card['contact'] = [
            'name' => (string) $contact['contact_name'],
            'title' => (string) $contact['contact_title'],
            'email' => (string) $contact['contact_email'],
            'phone' => $phone_number ? formatPhoneNumber($phone_number, $phone_country) . ($contact['contact_phone'] && $contact['contact_extension'] ? ' x' . $contact['contact_extension'] : '') : '',
            'dial' => $phone_number ? phoneDialNumber($phone_number, $phone_country) : '',
            'url' => "contact.php?client_id=$card_client_id&contact_id=" . intval($contact['contact_id']),
        ];
    }
    $site = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT location_name, location_address, location_city, location_state, location_phone, location_phone_country_code
        FROM locations WHERE location_client_id = $card_client_id AND location_archived_at IS NULL ORDER BY location_primary DESC, location_name LIMIT 1"));
    if ($site) {
        $card['site'] = [
            'name' => (string) $site['location_name'],
            'address' => implode(', ', array_filter([trim((string) $site['location_address']), trim((string) $site['location_city']), trim((string) $site['location_state'])])),
            'phone' => $site['location_phone'] ? formatPhoneNumber($site['location_phone'], $site['location_phone_country_code']) : '',
            'dial' => $site['location_phone'] ? phoneDialNumber($site['location_phone'], $site['location_phone_country_code']) : '',
        ];
    }
    if ($config_module_enable_ticketing && lookupUserPermission('module_support') >= 1) {
        $card['open_tickets'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(ticket_id) FROM tickets WHERE ticket_client_id = $card_client_id AND " . TICKET_OPEN_SQL))[0]);
        $card['tickets_url'] = "tickets.php?client_id=$card_client_id";
    }

    echo json_encode($card);
    exit;
}

/*
 * Rename a file or a document from its name on the files list (agent/js/files.js) - the name only;
 * the Rename window still changes the description. Answers {ok, name} or {error}.
 */
if (isset($_POST['files_rename'])) {
    validateCSRFToken();
    header('Content-Type: application/json');

    if (lookupUserPermission('module_support') < 2) {
        echo json_encode(['error' => "You can't rename files."]);
        exit;
    }
    $kind = $_POST['kind'] ?? '';
    $id = intval($_POST['id'] ?? 0);
    $new_name = trim((string) ($_POST['name'] ?? ''));
    $table = ['file' => 'files', 'document' => 'documents'][$kind] ?? '';
    if ($table === '' || $new_name === '') {
        echo json_encode(['error' => $new_name === '' ? 'It needs a name.' : 'Nothing to rename.']);
        exit;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT {$kind}_name AS name, {$kind}_client_id AS client_id, {$kind}_archived_at AS archived_at FROM $table WHERE {$kind}_id = $id"));
    if (!$row || !hasClientAccess($row['client_id']) || $row['archived_at'] !== null) {
        echo json_encode(['error' => 'That is no longer here to rename.']);
        exit;
    }
    $new_name = mb_substr($new_name, 0, 200);
    $name_sql = escapeSql($new_name);
    if ($kind === 'file') {
        mysqli_query($mysqli, "UPDATE files SET file_name = '$name_sql' WHERE file_id = $id");
        logAudit("File", "Rename", "$session_name renamed file " . escapeSql($row['name']) . " to $name_sql", intval($row['client_id']), $id);
    } else {
        mysqli_query($mysqli, "UPDATE documents SET document_name = '$name_sql', document_updated_at = document_updated_at WHERE document_id = $id");
        logAudit("Document", "Edit", "$session_name renamed document " . escapeSql($row['name']) . " to $name_sql", intval($row['client_id']), $id);
    }
    echo json_encode(['ok' => true, 'name' => $new_name]);
    exit;
}

/*
 * The last reply on a ticket, as text - shown when the Activity cell on the tickets list is
 * hovered (agent/js/ticket_reply_peek.js). With no replies yet, what the ticket says.
 */
if (isset($_GET['ticket_reply_peek'])) {
    header('Content-Type: application/json');

    $ticket_id = intval($_GET['ticket_reply_peek']);
    $peek_ticket = ticketRow($ticket_id);
    if (lookupUserPermission('module_support') < 1 || !$peek_ticket || (intval($peek_ticket['ticket_client_id']) && !hasClientAccess($peek_ticket['ticket_client_id']))) {
        echo json_encode(['ok' => false]);
        exit;
    }

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply, ticket_reply_type, ticket_reply_created_at, user_name, " . ticketReplyAuthorSql() . "
        FROM ticket_replies
        LEFT JOIN users ON ticket_reply_type <> 'Client' AND ticket_reply_by = user_id
        LEFT JOIN contacts ON ticket_reply_type = 'Client' AND ticket_reply_by = contact_id
        WHERE ticket_reply_ticket_id = $ticket_id AND ticket_reply_archived_at IS NULL
        ORDER BY ticket_reply_id DESC LIMIT 1"));
    if ($row) {
        $type = $row['ticket_reply_type'];
        $peek = [
            'label' => ['Client' => 'From the client', 'Public' => 'Our reply', 'Internal' => 'Internal note'][$type] ?? 'Internal note',
            'who' => (string) ($type === 'Client' ? $row['contact_name'] : $row['user_name']),
            'at' => $row['ticket_reply_created_at'],
            'html' => $row['ticket_reply'],
        ];
    } else {
        $peek = ['label' => 'No replies yet - the ticket says', 'who' => '', 'at' => $peek_ticket['ticket_created_at'], 'html' => $peek_ticket['ticket_details']];
    }

    echo json_encode([
        'ok' => true,
        'label' => $peek['label'],
        'who' => $peek['who'],
        'when' => timeAgo($peek['at']),
        'at' => formatDateTime($peek['at']),
        'text' => emailPlainText($peek['html'], 600),
    ]);
    exit;
}

/*
 * Screen pops (js/phone_pop.js, every few seconds while a page is in view): the calls on this
 * agent's desk phone to show - phonePopCalls(), functions/phone.php. The session is let go of
 * first, so the asking never holds up the agent's other pages.
 */
if (isset($_GET['phone_pop'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $phone_pop_made = (array) ($_SESSION['phone_pop_tickets'] ?? []);
    session_write_close();
    if (phoneLineForUser(intval($session_user_id)) === '' || lookupUserPermission('module_support') < 1) {
        echo json_encode(['ok' => true, 'line' => false, 'calls' => []]);
        exit;
    }
    echo json_encode(['ok' => true, 'line' => true, 'calls' => phonePopCalls(intval($session_user_id), $phone_pop_made)]);
    exit;
}

/*
 * A project's Tasks tab (agent/project.php), drawn the first time it is opened: every task on the project's
 * tickets that this agent may reach, open tickets first, then newest (agent/includes/project_tasks.php).
 */
if (isset($_GET['project_tasks'])) {
    enforceUserPermission('module_support');
    $project = projectRow($_GET['project_tasks']);
    if (!$project || (intval($project['project_client_id']) && !hasClientAccess($project['project_client_id']))) {
        http_response_code(404);
        exit;
    }
    session_write_close();
    $project_id = intval($project['project_id']);
    $can_edit = projectCan(2);
    $tickets = [];
    $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id, ticket_resolved_at, ticket_closed_at
        FROM tickets WHERE ticket_project_id = $project_id AND ticket_archived_at IS NULL " . clientScopeSql('ticket_client_id') . "
        ORDER BY " . TICKET_OPEN_SQL . " DESC, ticket_number DESC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $tickets[intval($row['ticket_id'])] = $row;
    }
    $tasks_by_ticket = [];
    if ($tickets) {
        $sql = mysqli_query($mysqli, "SELECT task_id, task_name, task_ticket_id, task_completed_at, user_name AS completed_by
            FROM tasks LEFT JOIN users ON user_id = task_completed_by
            WHERE task_ticket_id IN (" . implode(',', array_keys($tickets)) . ")
            ORDER BY task_order ASC, task_id ASC");
        while ($row = mysqli_fetch_assoc($sql)) {
            $tasks_by_ticket[intval($row['task_ticket_id'])][] = $row;
        }
    }
    require 'includes/project_tasks.php';
    exit;
}

/*
 * For the browser tab's title and desktop notifications, from every agent page (js/ticket_pulse.js,
 * once a minute per browser): how many open tickets are assigned to this agent - the Mine count.
 * With desktop=1 also the tickets not yet closed that are assigned to them, for the page to work
 * out which are new, and client replies on those since the reply id it last saw. With about= a
 * few of those ids, what they are. The session is let go of first, as for screen pops.
 */
if (isset($_GET['ticket_pulse'])) {
    header('Content-Type: application/json');
    session_write_close();

    if (lookupUserPermission('module_support') < 1) {
        echo json_encode(['ok' => false]);
        exit;
    }

    $pulse_scope = clientScopeSql('ticket_client_id');
    $pulse_mine = ticketAssignedSql($session_user_id);

    if (isset($_GET['about'])) {
        $about = [];
        $about_ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string) $_GET['about'])))), 0, 5);
        if ($about_ids) {
            $sql = mysqli_query($mysqli, "SELECT tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id, " . ticketInternalColumnSql() . ", client_name
                FROM tickets LEFT JOIN clients ON ticket_client_id = client_id
                WHERE tickets.ticket_id IN (" . implode(',', $about_ids) . ") AND tickets.ticket_closed_at IS NULL AND $pulse_mine $pulse_scope");
            while ($row = mysqli_fetch_assoc($sql)) {
                $about[] = [
                    'id' => intval($row['ticket_id']),
                    'ref' => ticketReference($row),
                    'subject' => (string) $row['ticket_subject'],
                    'client' => ticketClientLabel($row),
                    'url' => '/agent/' . ticketUrl($row['ticket_id'], $row['ticket_client_id']),
                ];
            }
        }
        echo json_encode(['ok' => true, 'about' => $about]);
        exit;
    }

    $pulse = ['ok' => true];
    $pulse['count'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(tickets.ticket_id) FROM tickets WHERE " . TICKET_OPEN_SQL . " AND $pulse_mine $pulse_scope"))[0]);

    if (!empty($_GET['desktop'])) {
        $pulse_ids = [];
        $sql = mysqli_query($mysqli, "SELECT tickets.ticket_id FROM tickets WHERE tickets.ticket_closed_at IS NULL AND $pulse_mine $pulse_scope ORDER BY tickets.ticket_id DESC LIMIT 500");
        while ($row = mysqli_fetch_row($sql)) {
            $pulse_ids[] = intval($row[0]);
        }
        $pulse['ids'] = $pulse_ids;
        $pulse['reply_max'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(ticket_reply_id), 0) FROM ticket_replies"))[0]);

        $pulse['replies'] = [];
        $since_reply = intval($_GET['since_reply'] ?? 0);
        if ($since_reply > 0 && $pulse_ids) {
            $sql = mysqli_query($mysqli, "SELECT ticket_reply_id, ticket_reply, tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id, " . ticketReplyAuthorSql() . "
                FROM ticket_replies
                JOIN tickets ON ticket_reply_ticket_id = tickets.ticket_id
                LEFT JOIN contacts ON ticket_reply_by = contact_id
                WHERE ticket_reply_id > $since_reply AND ticket_reply_type = 'Client' AND ticket_reply_archived_at IS NULL
                    AND tickets.ticket_id IN (" . implode(',', $pulse_ids) . ")
                ORDER BY ticket_reply_id DESC LIMIT 5");
            while ($row = mysqli_fetch_assoc($sql)) {
                $pulse['replies'][] = [
                    'id' => intval($row['ticket_reply_id']),
                    'ticket' => intval($row['ticket_id']),
                    'ref' => ticketReference($row),
                    'subject' => (string) $row['ticket_subject'],
                    'who' => (string) ($row['contact_name'] ?? ''),
                    'text' => emailPlainText($row['ticket_reply'], 140),
                    'url' => '/agent/' . ticketUrl($row['ticket_id'], $row['ticket_client_id']),
                ];
            }
        }
    }

    echo json_encode($pulse);
    exit;
}

/*
 * Make a shared link (agent/modals/share/share_add.php, functions/share.php)
 * - a login, a document, a file, a secure note, the client's IT documentation
 * as a PDF, or a request for a login. The link comes back once, with a QR
 * code of it; its secret is not kept.
 */
if (isset($_POST['share_create'])) {

    validateCSRFToken();

    header('Content-Type: application/json');

    $type = (string) ($_POST['type'] ?? '');
    if (!shareCanMake($type)) {
        exit(json_encode(['error' => "You don't have access to share that."]));
    }
    $client_id = intval($_POST['client_id'] ?? 0);
    if (!$client_id || !hasClientAccess($client_id)) {
        exit(json_encode(['error' => "You don't have access to that client."]));
    }

    // The IT documentation - the PDF Export Data makes (functions/client_export.php), made now
    // with what this agent may see, and locked with a password when passwords go in it
    $export = null;
    $export_options = null;
    if ($type === 'Export') {
        $client_name = (string) getFieldById('clients', $client_id, 'client_name');
        $export_options = clientExportOptions($_POST, 'pdf');
        if ($export_error = clientExportCheck($export_options, $_POST)) {
            exit(json_encode(['error' => $export_error]));
        }
        set_time_limit(0);
        try {
            $export_pdf = clientExportPdf($client_id, $export_options);
        } catch (Exception $exception) {
            error_log('ITFlow client export PDF (share): ' . $exception->getMessage());
            exit(json_encode(['error' => 'The PDF could not be made. Try again with fewer sections.']));
        }
        $export = [
            'pdf' => $export_pdf,
            'name' => clientExportFileName($client_name, 'IT Documentation', 'pdf'),
            'secret' => $export_options['secrets'],
        ];
    }

    $result = shareCreate([
        'client_id' => $client_id,
        'type' => $type,
        'related_id' => intval($_POST['id'] ?? 0),
        'name' => (string) ($_POST['name'] ?? ''),
        'text' => (string) ($_POST['text'] ?? ''),
        'recipient' => (string) ($_POST['recipient'] ?? ''),
        'send' => !empty($_POST['send']),
        'expires' => intval($_POST['expires'] ?? 0),
        'views' => intval($_POST['views'] ?? 1),
        'protect' => (string) ($_POST['protect'] ?? ''),
        'passphrase' => (string) ($_POST['passphrase'] ?? ''),
        'otp' => !empty($_POST['otp']),
        'notify' => !empty($_POST['notify']),
        'note' => (string) ($_POST['note'] ?? ''),
        'export' => $export,
    ], $error);

    if (!$result) {
        exit(json_encode(['error' => $error]));
    }

    if ($type === 'Export') {
        // In the client's history as an export, as a download would be
        logAudit("Client", "Export", "$session_name shared the documentation PDF for " . escapeSql($client_name) . " by link"
            . ($result['recipient'] !== '' ? ' for ' . escapeSql($result['recipient']) : '') . " (" . escapeSql(clientExportSummary($export_options))
            . ($export_options['secrets'] ? ', including passwords and 2FA secrets' : '') . ")", $client_id, $client_id);
    }

    // "Works until Oct 17 at 9:00 AM, opens once, needs a passphrase, emailed to bob@example.com"
    $summary = ['Works until ' . date('M j, Y g:i A', strtotime($result['expire_at']))];
    if ($type !== 'Request') {
        $summary[] = $result['views'] ? 'opens ' . strtolower(shareViewOptions()[$result['views']]) : 'opens any number of times';
    }
    if ($result['protect'] === 'passphrase') {
        $summary[] = 'needs the passphrase';
    } elseif ($result['protect'] === 'code') {
        $summary[] = 'needs a code emailed to ' . $result['recipient'];
    }
    if ($result['emailed']) {
        $summary[] = 'emailed to ' . $result['recipient'];
    }

    echo json_encode([
        'url' => $result['url'],
        'passphrase' => $result['passphrase'],
        'summary' => implode(', ', $summary),
        'qr' => shareQrSvg($result['url']),
    ]);
    exit;
}

/*
 * Returns sorted list of active clients
 */
/*
 * Every active client this agent can open, leads aside, most recently opened first - the
 * client switcher in the client side nav (js/client_switcher.js) loads it once
 * and filters it as you type. Names are raw; the script renders them as text.
 */
if (isset($_GET['get_active_clients'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_client');

    $client_sql = mysqli_query(
        $mysqli,
        "SELECT client_id, client_name, client_abbreviation FROM clients
        WHERE client_archived_at IS NULL" . clientNotLeadSql() . "
        " . clientScopeSql('clients.client_id') . "
        ORDER BY client_accessed_at DESC"
    );

    $response = ['clients' => []];
    while ($row = mysqli_fetch_assoc($client_sql)) {
        $response['clients'][] = [
            'client_id' => intval($row['client_id']),
            'client_name' => $row['client_name'],
            'client_initials' => clientInitials($row['client_abbreviation'], $row['client_name']),
            'client_tone' => clientInitialsTone($row['client_id']),
        ];
    }

    echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE);
}

/*
 * The bell panel in the top bar (js/notifications.js).
 *
 * notifications_feed  - the latest notifications for the panel, and the unread count
 * notifications_count - just the count, polled for the badge
 * notifications_mark  - POST: mark ids read or unread, or all=1 for everything
 *
 * All of it goes through functions/notifications.php, which only ever reads or
 * changes the current user's own rows. Reading one is not audited; marking all
 * read is, as the old "Dismiss all" was. The two that only read let go of the
 * session first, as screen pops do - the count is asked for every minute.
 */
if (isset($_GET['notifications_feed'])) {
    $notifications_view = ($_GET['view'] ?? '') === 'all' ? 'all' : 'unread';

    header('Content-Type: application/json');
    session_write_close();
    echo json_encode([
        'unread_count' => notificationUnreadCount(),
        'items' => notificationsFetch($notifications_view, 20),
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (isset($_GET['notifications_count'])) {
    header('Content-Type: application/json');
    session_write_close();
    echo json_encode(['unread_count' => notificationUnreadCount()]);
    exit;
}

if (isset($_POST['notifications_mark'])) {

    validateCSRFToken();

    if (!empty($_POST['all'])) {
        $notifications_changed = notificationsMarkAllRead();
        if ($notifications_changed) {
            logAudit("Notification", "Dismiss", "$session_name marked $notifications_changed notifications as read");
        }
    } else {
        notificationsMark($_POST['ids'] ?? [], ($_POST['state'] ?? 'read') !== 'unread');
    }

    header('Content-Type: application/json');
    echo json_encode(['unread_count' => notificationUnreadCount()]);
    exit;
}

/*
 * Live results for the search palette in the top bar (js/global_search.js).
 *
 * Same search as the full results page - functions/search.php - so the two can
 * never disagree about what this user may see. Five per group plus any app page
 * whose name matches, and for admins the settings that match (settingsSearch());
 * with nothing typed yet, the recently opened clients.
 * Values are raw: the palette renders them as text, never as HTML.
 */
if (isset($_GET['global_search'])) {

    $global_search_query = (string) ($_GET['q'] ?? '');

    $response = [
        'query' => $global_search_query,
        'pages' => [],
        'settings' => [],
        'groups' => [],
        'recent' => [],
    ];

    if (trim($global_search_query) === '') {
        $response['recent'] = globalSearchRecentClients();
    } else {
        $response['pages'] = globalSearchPages($global_search_query);
        // Admins find a setting too - Admin > Settings, the page and where on it
        $response['settings'] = !empty($session_is_admin) ? settingsSearch($global_search_query) : [];
        $response['groups'] = globalSearch($global_search_query, 5);
    }

    header('Content-Type: application/json');
    echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/*
 * Returns the body of one canned response, for the picker on the ticket reply form,
 * filled in for the ticket (ticket_id) - cannedResponseFill(). Fetched on demand rather
 * than rendered into every ticket page, because the bodies are full HTML replies and an
 * install can have a lot of them.
 */
/*
 * What making a document from a template asks for, for a client - the site
 * and contact its placeholders come from (when it uses them; the client's
 * primary ones picked), and its fill-ins - as the window's fields (HTML), with
 * a line on what is filled in from the client. agent/js/document_template_make.js
 * draws it in the Document from template and New document for a client windows.
 */
if (isset($_GET['document_template_asks'])) {
    header('Content-Type: application/json');

    $asks_template = documentTemplateRow($_GET['document_template_asks']);
    $asks_client_id = intval($_GET['client_id'] ?? 0);
    if (intval(lookupUserPermission('module_support')) < 2 || !$asks_template || $asks_template['document_template_archived_at'] || !$asks_client_id || !hasClientAccess($asks_client_id)) {
        echo json_encode(['html' => '']);
        exit;
    }
    $asks_used = documentTemplateWordsUsed($asks_template);
    $asks_fill_ins = documentTemplateFillIns($asks_template, documentTemplateFillInRowsFor([$asks_template['document_template_id']])[$asks_template['document_template_id']]);
    $asks_site = array_intersect(array_keys($asks_used['placeholder']), DOCUMENT_TEMPLATE_SITE_PLACEHOLDERS);
    $asks_contact = array_intersect(array_keys($asks_used['placeholder']), DOCUMENT_TEMPLATE_CONTACT_PLACEHOLDERS);

    $html = '';
    if ($asks_used['placeholder'] || $asks_used['table']) {
        $filled = array_map(function ($word) {
            return '[' . $word . ']';
        }, array_values($asks_used['placeholder'] + $asks_used['table']));
        $html .= '<div class="small text-secondary mb-2"><i class="fas fa-fw fa-magic me-1"></i>Filled in from the client: <span class="font-monospace">' . escapeHtml(implode(' ', $filled)) . '</span>'
            . ($asks_used['table'] ? ' - its records as they are now' : '') . '</div>';
    }
    if ($asks_site || $asks_contact) {
        $html .= '<div class="row g-2 mb-2">';
        if ($asks_site) {
            $html .= '<div class="col-md-6"><label class="form-label mb-1">Site</label><div class="input-group"><span class="input-group-text"><i class="fas fa-fw fa-map-marker-alt"></i></span>'
                . '<select class="form-select select2" name="location_id"><option value="-1">- None -</option>';
            $first = true;
            foreach (documentTemplateClientLocations($asks_client_id) as $location_id => $location) {
                $html .= '<option value="' . $location_id . '"' . ($first ? ' selected' : '') . '>' . escapeHtml($location['location_name']) . (intval($location['location_primary']) ? ' (primary)' : '') . '</option>';
                $first = false;
            }
            $html .= '</select></div></div>';
        }
        if ($asks_contact) {
            $html .= '<div class="col-md-6"><label class="form-label mb-1">Contact</label><div class="input-group"><span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>'
                . '<select class="form-select select2" name="contact_id"><option value="-1">- None -</option>';
            $first = true;
            foreach (documentTemplateClientContacts($asks_client_id) as $contact_id => $contact) {
                $html .= '<option value="' . $contact_id . '"' . ($first ? ' selected' : '') . '>' . escapeHtml($contact['contact_name']) . (intval($contact['contact_primary']) ? ' (primary)' : '') . '</option>';
                $first = false;
            }
            $html .= '</select></div></div>';
        }
        $html .= '</div>';
    }
    if ($asks_fill_ins) {
        $html .= '<div class="fw-semibold mt-2 mb-1"><i class="fas fa-fw fa-pen-square text-secondary me-1"></i>It asks for</div>'
            . '<div class="small text-secondary mb-2">Each answer goes in wherever its [Name] is. Leave one blank to fill it in on the document later.</div><div class="row g-2">';
        foreach ($asks_fill_ins as $fill_in) {
            $html .= '<div class="col-md-6">' . ticketFillInFieldHtml($fill_in, '') . '</div>';
        }
        $html .= '</div>';
    }

    echo json_encode(['html' => $html !== '' ? '<div class="border rounded p-3 bg-body-tertiary">' . $html . '</div>' : '']);
    exit;
}

if (isset($_GET['get_canned_response'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_support');

    // A current one this agent may use - shared, or their own
    $canned_row = cannedResponseRow($_GET['get_canned_response']);
    if ($canned_row && ($canned_row['canned_response_archived_at'] || !cannedResponseUsable($canned_row, $session_user_id))) {
        $canned_row = null;
    }

    // The ticket it goes into, if this agent may see it - otherwise nothing is filled in
    $canned_ticket_id = 0;
    $canned_ticket = ticketRow(intval($_GET['ticket_id'] ?? 0));
    if ($canned_ticket) {
        $client_id = intval($canned_ticket['ticket_client_id']);
        if ($client_id) {
            enforceClientAccess();
        }
        $canned_ticket_id = intval($canned_ticket['ticket_id']);
    }

    // Purified here rather than at save time, the same way ticket replies and ticket
    // template details are - what lands in the editor is what would have been rendered.
    // With what picking it sets up on the reply (cannedResponseActions())
    $response = ['found' => false, 'body' => ''];
    if ($canned_row) {
        $actions = cannedResponseActions($canned_row);
        $response = [
            'found' => true,
            'id' => intval($canned_row['canned_response_id']),
            'name' => $canned_row['canned_response_name'],
            'body' => cannedResponseFill($canned_row['canned_response_body'], $canned_ticket_id, stripslashes($session_name)),
            'reply_type' => $actions['reply_type'],
            'reply_type_name' => $actions['reply_type'] === null ? '' : CANNED_RESPONSE_REPLY_TYPES[$actions['reply_type']][0],
            'ticket_status' => $actions['ticket_status'],
            'status_name' => $actions['status_name'],
            'minutes' => $actions['minutes'],
            'minutes_text' => $actions['minutes'] ? cannedResponseMinutesText($actions['minutes']) : '',
            // The files that go with it - copied onto the ticket when the reply is sent
            'files' => array_map(function ($file) {
                return ['id' => intval($file['canned_response_file_id']), 'name' => $file['canned_response_file_name'], 'size' => cannedResponseFileSizeText($file['canned_response_file_size'])];
            }, cannedResponseFiles($canned_row['canned_response_id'])),
        ];
    }

    echo json_encode($response);

}

/*
 * The Knowledge Base picker above a ticket reply (agent/js/kb_picker.js): the
 * published articles a search finds, as the picker's rows for the ticket's
 * client (kb_picker), and what one article says, for the reply
 * (kb_article_reply). JSON. Reading the Knowledge Base takes Support; how the
 * client could read an article is only worked out for a client the agent can
 * reach.
 */
if (isset($_GET['kb_picker']) || isset($_GET['kb_article_reply'])) {
    header('Content-Type: application/json');

    if (!kbCan(1)) {
        echo json_encode(['error' => kbClosedText(1)]);
        exit;
    }
    $kb_ticket = ticketRow(intval($_GET['ticket_id'] ?? 0));
    $kb_client_id = $kb_ticket && intval($kb_ticket['ticket_client_id']) && hasClientAccess(intval($kb_ticket['ticket_client_id'])) ? intval($kb_ticket['ticket_client_id']) : 0;

    if (isset($_GET['kb_picker'])) {
        $kb_rows = kbFind((string) $_GET['kb_picker'], '', 10, true);
        echo json_encode(['html' => $kb_rows ? kbPickerRowsHtml($kb_rows, $kb_client_id) : '<div class="px-3 py-3 small text-body-secondary">No published article matches.</div>']);
        exit;
    }

    $kb_row = kbArticleRow($_GET['kb_article_reply']);
    if (!$kb_row || $kb_row['kb_article_archived_at']) {
        echo json_encode(['error' => "That article isn't in the Knowledge Base any more."]);
        exit;
    }
    echo json_encode(['html' => kbArticleReplyHtml($kb_row)]);
    exit;
}

/*
 * The reply an agent is writing on a ticket, kept as they type (agent/js/ticket_reply_extras.js;
 * functions/ticket_reply_draft.php). POST ticket_id, html - empty drops it - type, how it was to go, and status, the status
 * Send was to set ('' for none); answers whether one is kept now, and the time on the agent's clock.
 */
if (isset($_POST['ticket_reply_draft'])) {
    header('Content-Type: application/json');

    if (intval(lookupUserPermission('module_support')) < 2 || !hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        exit;
    }
    $draft_ticket = ticketRow(intval($_POST['ticket_id'] ?? 0));
    if (!$draft_ticket || !empty($draft_ticket['ticket_closed_at'])
        || (intval($draft_ticket['ticket_client_id']) && !hasClientAccess($draft_ticket['ticket_client_id']))) {
        http_response_code(404);
        echo json_encode(['ok' => false]);
        exit;
    }
    ticketReplyDraftSave($draft_ticket['ticket_id'], $session_user_id, (string) ($_POST['html'] ?? ''), $_POST['type'] ?? null, $_POST['status'] ?? null);
    $kept = ticketReplyDraft($draft_ticket['ticket_id'], $session_user_id) !== null;
    echo json_encode(['ok' => true, 'kept' => $kept, 'time' => date('g:i A', strtotime(timezoneToView(date('Y-m-d H:i:s'))))]);
    exit;
}

/*
 * A reply being written on a ticket, for saving as a canned response (Save
 * your reply as a canned response - agent/js/canned_response_save.js): made safe, with this
 * ticket's details in it swapped for placeholders (cannedResponseUnfill()).
 * POST html and ticket_id; answers html and the placeholders put in. Nothing
 * is kept.
 */
if (isset($_GET['canned_response_unfill'])) {
    header('Content-Type: application/json');

    if (intval(lookupUserPermission('module_support')) < 2 || !hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'html' => '', 'placeholders' => []]);
        exit;
    }

    $unfill_html = documentHtmlPurify((string) ($_POST['html'] ?? ''));
    $unfill_ticket = ticketRow(intval($_POST['ticket_id'] ?? 0));
    if ($unfill_ticket && intval($unfill_ticket['ticket_client_id']) && !hasClientAccess($unfill_ticket['ticket_client_id'])) {
        $unfill_ticket = null;
    }
    [$unfilled, $placeholders] = $unfill_ticket ? cannedResponseUnfill($unfill_html, $unfill_ticket['ticket_id'], stripslashes($session_name)) : [$unfill_html, []];

    echo json_encode(['ok' => true, 'html' => $unfilled, 'original' => $unfill_html, 'placeholders' => $placeholders]);
    exit;
}

/*
 * Returns a document's rendered content for the file previewer on agent/files.php.
 *
 * The previewer shows files by pointing an iframe at file.php, but a document is
 * rows in a table, not bytes on disk. Rather than embedding every document's
 * HTML in the page payload - a folder of long documents would be megabytes of
 * JSON on a page that shows two dozen tiles - it is fetched when the document is
 * actually opened.
 *
 * Purified here rather than at save time, the same way canned responses above
 * and agent/document.php do it.
 */
if (isset($_GET['get_document_content'])) {
    header('Content-Type: application/json');

    // Whoever can open the files list can preview its documents in the grid
    enforceUserPermission('module_client');

    $document_id = intval($_GET['get_document_content']);

    $document_sql = mysqli_query($mysqli, "SELECT document_client_id, document_content, document_name
        FROM documents WHERE document_id = $document_id LIMIT 1");

    $document_row = mysqli_fetch_assoc($document_sql);

    $response = [];

    if ($document_row) {
        // Scope the fetch to the client the document belongs to - this endpoint
        // takes an id straight from the query string
        $client_id = intval($document_row['document_client_id']);
        enforceClientAccess();

        $response['name'] = $document_row['document_name'];
        $response['content'] = documentHtmlPurify($document_row['document_content']);
    } else {
        $response['name'] = '';
        $response['content'] = '';
    }

    echo json_encode($response);

}

/*
 * An uploaded .md file as its Markdown reads, for the files grid's previewer and the file's quick
 * look - made safe by markdownToHtml(). The pictures it points to that are in the client's Files
 * show from there (functions/markdown_upload.php).
 */
if (isset($_GET['get_file_markdown'])) {
    header('Content-Type: application/json');

    // Whoever can open the files list can preview its files
    enforceUserPermission('module_client');

    echo json_encode(['content' => fileMarkdownPreviewHtml(intval($_GET['get_file_markdown']))]);
    exit;
}

/*
 * Returns ordered list of active contacts for a specified client
 */
if (isset($_GET['get_client_contacts'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_client');

    $client_id = intval($_GET['client_id']);

    // An internal ticket's (no client) has none
    if (!$client_id) {
        echo json_encode(['contacts' => []]);
        exit;
    }

    enforceClientAccess();

    $contact_sql = mysqli_query(
        $mysqli,
        "SELECT contact_id, contact_name, contact_title, contact_email, contact_phone, contact_mobile, contact_photo, contact_primary, contact_important, contact_technical,
            " . contactOnlyLocationSql() . " AS location_id FROM contacts
        LEFT JOIN clients on contact_client_id = client_id
        WHERE contacts.contact_archived_at IS NULL AND contact_client_id = $client_id
        " . clientScopeSql('contact_client_id') . "
        ORDER BY contact_primary DESC, contact_technical DESC, contact_important DESC, contact_name"
    );

    // Always return the key, so a client with none gives [] rather than null
    $response['contacts'] = [];

    while ($row = mysqli_fetch_assoc($contact_sql)) {
        // For the picker: initials on their own colour, or the photo when there is one
        $row['contact_initials'] = personInitials($row['contact_name']);
        $row['contact_tone'] = contactAvatarTone($row['contact_id']);
        $row['contact_photo_url'] = $row['contact_photo'] ? "/uploads/clients/$client_id/" . rawurlencode($row['contact_photo']) : '';
        unset($row['contact_photo']);
        $response['contacts'][] = $row;
    }

    echo json_encode($response);
}

/*
 * New Ticket - the other open tickets for the contact or asset picked, so a
 * second ticket for the same problem shows up before it is raised. With work
 * (Quick ticket - agent/js/ticket_quick.js), who has each and when it last
 * moved, a Work on this one button on each, and a line when there are none.
 */
if (isset($_GET['ticket_also_open'])) {
    enforceUserPermission('module_support', 2);

    header('Content-Type: application/json');

    $client_id = intval($_GET['client_id'] ?? 0);
    if (!$client_id || !hasClientAccess($client_id)) {
        echo json_encode(['html' => '']);
        exit;
    }
    $also_contact_id = ticketClientOwnedId('contact', $_GET['contact_id'] ?? 0, $client_id);
    $also_asset_id = ticketClientOwnedId('asset', $_GET['asset_id'] ?? 0, $client_id);
    $also_work = !empty($_GET['work']);
    $rows = ticketAlsoOpen($also_contact_id, $also_asset_id, 0, $also_work ? 10 : 5);

    $html = '';
    if ($rows) {
        $html = '<div class="alert alert-warning small py-2 mb-3"><div class="fw-semibold mb-1"><i class="fas fa-layer-group me-1"></i>Already open for '
            . ($also_contact_id && $also_asset_id ? 'this contact or asset' : ($also_contact_id ? 'this contact' : 'this asset')) . ($also_work ? ' (' . count($rows) . ')' : '') . '</div>'
            . ($also_work ? '<div class="itflow-also-open-list">' : '');
        foreach ($rows as $row) {
            if ($also_work) {
                // From the top bar on any page, admin's too - so the agent's address in full
                $also_url = '/agent/' . ticketUrl(intval($row['ticket_id']), $client_id);
                $also_who = !intval($row['ticket_assigned_to']) ? 'Nobody has it' : (intval($row['ticket_assigned_to']) === intval($session_user_id) ? 'Yours' : (string) $row['user_name']);
                $html .= '<div class="d-flex align-items-center gap-2 py-1 border-top border-warning-subtle" data-also-open="' . intval($row['ticket_id']) . '">'
                    . '<div class="min-w-0 me-auto"><div class="text-truncate"><a class="font-monospace text-nowrap" href="' . escapeHtml($also_url) . '">' . escapeHtml(ticketReference($row)) . '</a> '
                    . '<a class="text-body" href="' . escapeHtml($also_url) . '">' . escapeHtml($row['ticket_subject']) . '</a></div>'
                    . '<div class="text-body-secondary text-truncate">' . escapeHtml($also_who) . ' · <span title="' . formatDateTime($row['ticket_updated_at'] ?: $row['ticket_created_at']) . '">' . escapeHtml(timeAgo($row['ticket_updated_at'] ?: $row['ticket_created_at'])) . '</span></div></div>'
                    . '<span class="flex-shrink-0">' . ticketStatusHtml($row['ticket_status_name'], $row['ticket_status_color'], 'detail') . '</span>'
                    . '<button type="button" class="btn btn-sm btn-outline-dark flex-shrink-0" data-ticket-work="' . intval($row['ticket_id']) . '" data-url="' . escapeHtml($also_url) . '">Work on This One</button></div>';
            } else {
                $html .= '<div class="d-flex align-items-center gap-2 text-truncate">' . ticketLink($row)
                    . ' <span class="ms-auto flex-shrink-0">' . ticketStatusHtml($row['ticket_status_name'], $row['ticket_status_color'], 'detail') . '</span></div>';
            }
        }
        $html .= ($also_work ? '</div>' : '') . '<div class="text-body-secondary mt-1">Add to one of these instead, if it is the same problem.</div></div>';
    } elseif ($also_work && $also_contact_id) {
        $html = '<div class="small text-body-secondary mb-3"><i class="fas fa-fw fa-check-circle text-success me-1"></i>No open tickets for this contact.</div>';
    }

    echo json_encode(['html' => $html]);
    exit;
}

/*
 * The tickets behind the timers in this browser (js/ticket_timers.js) - each
 * one's number, subject, client and whether it is still open. Only tickets
 * the agent can open come back.
 */
if (isset($_GET['ticket_timer_tickets'])) {
    header('Content-Type: application/json');

    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? '')))))), 0, 100);
    $timer_tickets = [];
    if ($ids && lookupUserPermission('module_support') >= 1) {
        $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id, ticket_resolved_at, ticket_closed_at, ticket_archived_at, client_name
            FROM tickets LEFT JOIN clients ON client_id = ticket_client_id
            WHERE ticket_id IN (" . implode(',', $ids) . ") " . clientScopeSql('ticket_client_id'));
        while ($row = mysqli_fetch_assoc($sql)) {
            $timer_tickets[intval($row['ticket_id'])] = [
                'reference' => ticketReference($row),
                'subject' => html_entity_decode((string) $row['ticket_subject'], ENT_QUOTES, 'UTF-8'),
                'client' => html_entity_decode((string) $row['client_name'], ENT_QUOTES, 'UTF-8'),
                'client_id' => intval($row['ticket_client_id']),
                'open' => ticketIsOpen($row) && empty($row['ticket_archived_at']),
                'state' => !empty($row['ticket_closed_at']) ? 'Closed' : (!empty($row['ticket_resolved_at']) ? 'Resolved' : (!empty($row['ticket_archived_at']) ? 'Archived' : '')),
            ];
        }
    }
    echo json_encode((object) $timer_tickets);
    exit;
}

/*
 * The top bar's timers panel (js/ticket_timers.js): open tickets to put a timer
 * started before there was a ticket on - by number, subject or client, or with
 * nothing typed the agent's own, latest first. Only tickets the agent can open.
 */
if (isset($_GET['ticket_timer_search'])) {
    header('Content-Type: application/json');

    $found = [];
    if (lookupUserPermission('module_support') >= 1) {
        $search = trim((string) ($_GET['q'] ?? ''));
        $where = "ticket_archived_at IS NULL AND " . TICKET_OPEN_SQL . clientScopeSql('ticket_client_id');
        if ($search === '') {
            $where .= " AND ticket_assigned_to = " . intval($session_user_id);
        } else {
            $like = escapeSql(str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($search, 0, 100)));
            $number = intval(preg_replace('/\D/', '', $search));
            $where .= " AND (ticket_subject LIKE '%$like%' OR client_name LIKE '%$like%'" . ($number ? " OR ticket_number = $number" : '') . ")";
        }
        $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id, client_name
            FROM tickets LEFT JOIN clients ON client_id = ticket_client_id
            WHERE $where
            ORDER BY ticket_updated_at DESC, ticket_id DESC LIMIT 8");
        while ($row = mysqli_fetch_assoc($sql)) {
            $found[] = [
                'id' => intval($row['ticket_id']),
                'reference' => ticketReference($row),
                'subject' => html_entity_decode((string) $row['ticket_subject'], ENT_QUOTES, 'UTF-8'),
                'client' => html_entity_decode((string) $row['client_name'], ENT_QUOTES, 'UTF-8'),
                'client_id' => intval($row['ticket_client_id']),
            ];
        }
    }
    echo json_encode($found);
    exit;
}

/*
 * The agent's own time logged on tickets today and this week - the week starting on the
 * day their calendars do - for the top bar's timers panel (js/ticket_timers.js). In seconds.
 */
if (isset($_GET['my_time_logged'])) {
    header('Content-Type: application/json');

    $first_day = calendarFirstDay();
    $today = date('Y-m-d');
    $week_start = date('Y-m-d', strtotime($today . ' -' . ((intval(date('w')) - $first_day + 7) % 7) . ' days'));
    $day_sql = function_exists('ticketWorkTimesReady') && ticketWorkTimesReady() ? 'DATE(COALESCE(ticket_reply_work_start, ticket_reply_created_at))' : 'DATE(ticket_reply_created_at)';
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT
            COALESCE(SUM(CASE WHEN $day_sql = '$today' THEN TIME_TO_SEC(ticket_reply_time_worked) END), 0),
            COALESCE(SUM(TIME_TO_SEC(ticket_reply_time_worked)), 0)
        FROM ticket_replies
        WHERE ticket_reply_by = " . intval($session_user_id) . " AND ticket_reply_archived_at IS NULL AND ticket_reply_time_worked IS NOT NULL
        AND ticket_reply_type != 'Client' AND ticket_reply_created_at >= '$week_start' - INTERVAL 1 DAY AND $day_sql BETWEEN '$week_start' AND '$today'"));
    echo json_encode(['today' => intval($row[0]), 'week' => intval($row[1]), 'week_start' => $week_start]);
    exit;
}

/*
 * Returns ordered list of active assets for a specified client
 */
if (isset($_GET['get_client_assets'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_client');

    $client_id = intval($_GET['client_id']);

    // An internal ticket's (no client) has none
    if (!$client_id) {
        echo json_encode(['assets' => []]);
        exit;
    }

    enforceClientAccess();

    $asset_sql = mysqli_query(
        $mysqli,
        "SELECT asset_id, asset_name, asset_type, asset_make, asset_model, asset_location_id, " . assetContactNamesSql() . " AS contact_name,
            (SELECT IF(COUNT(*) = 1, MIN(ca.contact_id), 0) FROM contact_assets ca JOIN contacts c ON c.contact_id = ca.contact_id AND c.contact_archived_at IS NULL WHERE ca.asset_id = assets.asset_id) AS contact_id FROM assets
        LEFT JOIN clients on asset_client_id = client_id
        WHERE assets.asset_archived_at IS NULL AND asset_client_id = $client_id
        " . clientScopeSql('asset_client_id') . "
        ORDER BY asset_type ASC, asset_favorite DESC, asset_name"
    );

    // Always return the key, so a client with no assets gives [] rather than null
    $response['assets'] = [];

    while ($row = mysqli_fetch_assoc($asset_sql)) {
        $row['asset_icon'] = getAssetIcon($row['asset_type']);
        $response['assets'][] = $row;
    }

    echo json_encode($response);
}

/*
 * Returns locations for a specified client
 */
if (isset($_GET['get_client_locations'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_client');

    $client_id = intval($_GET['client_id']);

    // An internal ticket's (no client) has none
    if (!$client_id) {
        echo json_encode(['locations' => []]);
        exit;
    }

    enforceClientAccess();

    $locations_sql = mysqli_query(
        $mysqli,
        "SELECT location_id, location_name FROM locations
        LEFT JOIN clients on location_client_id = client_id
        WHERE locations.location_archived_at IS NULL AND location_client_id = $client_id
        " . clientScopeSql('location_client_id') . "
        ORDER BY location_primary DESC, location_name ASC"
    );

    // Always return the key, so a client with none gives [] rather than null
    $response['locations'] = [];

    while ($row = mysqli_fetch_assoc($locations_sql)) {
        $response['locations'][] = $row;
    }

    echo json_encode($response);
}

/*
 * Returns ordered list of vendors for a specified client
 */
if (isset($_GET['get_client_vendors'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_client');

    $client_id = intval($_GET['client_id']);

    // An internal ticket's (no client), or one on your own company's client record - our own vendors (vendorForClientSql())
    if ($client_id) {
        enforceClientAccess();
    }

    $vendors_sql = mysqli_query(
        $mysqli,
        "SELECT vendor_id, vendor_name, vendor_description FROM vendors
        LEFT JOIN clients on vendor_client_id = client_id
        WHERE vendors.vendor_archived_at IS NULL AND " . vendorForClientSql($client_id) . "
        " . clientScopeSql('vendor_client_id') . "
        ORDER BY vendor_favorite DESC, vendor_name ASC"
    );

    // Always return the key, so a client with none gives [] rather than null
    $response['vendors'] = [];

    while ($row = mysqli_fetch_assoc($vendors_sql)) {
        // The vendor's tile in the picker, the same as everywhere else
        $row['vendor_initials'] = vendorInitials($row['vendor_name']);
        $row['vendor_tone'] = vendorTone($row['vendor_name']);
        $response['vendors'][] = $row;
    }

    echo json_encode($response);
}

/*
 * Returns the open projects a ticket of this client can go on - the client's
 * own, then our internal ones, which take any client's (projectTicketPickRows())
 */
if (isset($_GET['get_client_projects'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_client');

    $client_id = intval($_GET['client_id']);

    // An internal ticket's (no client) - our own internal projects
    if ($client_id) {
        enforceClientAccess();
    }

    // Always return the key, so none gives [] rather than null
    $response['projects'] = [];

    foreach (projectTicketPickRows([$client_id]) as $row) {
        $response['projects'][] = ['project_id' => $row['project_id'], 'project_name' => $row['project_name'], 'description' => projectTicketPickDescription($row)];
    }

    echo json_encode($response);
}

/*
 * Returns a project's phases, in order, for a ticket's Phase picker
 * (agent/js/project_phase_select.js) - a project this agent can reach.
 */
if (isset($_GET['get_project_phases'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_support');

    $response = ['phases' => []];
    $project = projectRow($_GET['project_id'] ?? 0);
    if ($project && (!intval($project['project_client_id']) || hasClientAccess($project['project_client_id']))) {
        foreach (projectPhases($project['project_id']) as $phase_id => $phase) {
            $response['phases'][] = ['id' => $phase_id, 'name' => $phase['number'] . '. ' . $phase['project_phase_name'],
                'description' => trim(projectPhaseDatesText($phase) . (!empty($phase['project_phase_completed_at']) ? ' - done' : ''), ' -')];
        }
    }

    echo json_encode($response);
    exit();
}

/*
 * NEW TOTP getter for client login/passwords page
 * When provided with a login ID, checks permissions and returns the 6-digit code
 */
if (isset($_GET['get_totp_token_via_id'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_credential');

    // Signed in with a passkey that couldn't open the vault - their password unlocks it (js/credentials.js)
    if (vaultLocked()) {
        exit(json_encode(['locked' => true]));
    }

    $credential_id = intval($_GET['credential_id']);

    $sql = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT credential_name, credential_otp_secret, credential_client_id FROM credentials WHERE credential_id = $credential_id"));
    if (!$sql) {
        echo json_encode('');
        exit;
    }
    $name = escapeSql($sql['credential_name']);
    $totp_secret = credentialOtpSecret($sql['credential_otp_secret']);
    $client_id = intval($sql['credential_client_id']);

    enforceClientAccess();

    // Seeds saved before they were tidied on save may still carry spaces, dashes or the whole otpauth:// link
    $totp_seed = credentialOtpSeed($totp_secret);
    $otp = $totp_seed ? TokenAuth6238::getTokenCode($totp_seed) : '';
    echo json_encode($otp);

    // Logging
    //  Only log the TOTP view if the user hasn't already viewed this specific login entry recently, this prevents logs filling if a user hovers across an entry a few times
    $check_recent_totp_view_logged_sql = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT(log_id) AS recent_totp_view FROM logs WHERE log_type = 'Credential' AND log_action = 'View TOTP' AND log_user_id = $session_user_id AND log_entity_id = $credential_id AND log_client_id = $client_id AND log_created_at > (NOW() - INTERVAL 5 MINUTE)"));
    $recent_totp_view_logged_count = intval($check_recent_totp_view_logged_sql['recent_totp_view']);

    if ($recent_totp_view_logged_count == 0) {
        // Logging
        logAudit("Credential", "View TOTP", "$session_name viewed credential TOTP code for $name", $client_id, $credential_id);

    }
}

if (isset($_GET['get_readable_pass'])) {
    header('Content-Type: application/json');

    echo json_encode(generateReadablePassword());
}

/*
 * ITFlow - POST request handler for client tickets
 */
/*
 * The ticket board (agent/ticket_kanban.php, js/tickets_kanban.js).
 *
 * Moving a column reorders the statuses - for whoever can edit tickets.
 * Moving a card changes its status the way the ticket page does: into
 * Resolved resolves it (open tasks first, and the client is told), out of
 * Resolved reopens it, anything else is a status change. New is set when a
 * ticket comes in and Closed by closing it, so neither is a place to drop
 * one. With ticket ordering on, the column's order is kept too.
 */
if (isset($_POST['update_kanban_status_position'])) {

    validateCSRFToken();

    header('Content-Type: application/json');

    if (lookupUserPermission('module_support') < 2) {
        http_response_code(403);
        echo json_encode(['error' => 'Columns cannot be moved here.']);
        exit;
    }

    foreach ((array) ($_POST['positions'] ?? []) as $position) {
        $status_id = intval($position['status_id'] ?? 0);
        $kanban = intval($position['status_kanban'] ?? 0);
        mysqli_query($mysqli, "UPDATE ticket_statuses SET ticket_status_order = $kanban WHERE ticket_status_id = $status_id");
    }

    echo json_encode(['ok' => true]);
    exit;
}

if (isset($_POST['update_kanban_ticket'])) {

    validateCSRFToken();

    header('Content-Type: application/json');

    $kanban_error = function ($message, $code = 422) {
        http_response_code($code);
        echo json_encode(['error' => $message]);
        exit;
    };

    if (lookupUserPermission('module_support') < 2) {
        $kanban_error('You cannot change tickets.', 403);
    }

    $row = ticketRow($_POST['ticket_id'] ?? 0);
    if (!$row || (intval($row['ticket_client_id']) && !hasClientAccess($row['ticket_client_id']))) {
        $kanban_error('That ticket is not there any more - reload the board.', 404);
    }
    $ticket_id = intval($row['ticket_id']);
    $reference = ticketReference($row);
    if (!empty($row['ticket_closed_at'])) {
        $kanban_error("$reference is closed.");
    }

    $status_id = intval($_POST['status_id'] ?? 0);
    $current_status = intval($row['ticket_status']);
    $message = '';

    if ($status_id !== $current_status) {
        $pickable = ticketPickableStatuses();
        if ($status_id === TICKET_STATUS_RESOLVED) {
            $open_tasks = ticketOpenTaskCount($ticket_id);
            if ($open_tasks) {
                $kanban_error("Finish the $open_tasks open task" . ($open_tasks === 1 ? '' : 's') . " on $reference before resolving it.");
            }
            ticketResolve($row, ' from the board');
            if (intval($config_ticket_client_general_notifications) === 1) {
                ticketMailResolved($ticket_id);
            }
            $message = "$reference resolved";
        } elseif (isset($pickable[$status_id])) {
            if (!empty($row['ticket_resolved_at'])) {
                ticketReopen($row, $status_id, ' from the board');
                $message = "$reference reopened";
            } else {
                [$ok, $message] = ticketChangeStatus($ticket_id, $status_id);
                if (!$ok) {
                    $kanban_error(strip_tags($message));
                }
                $message = "$reference: " . strip_tags($message);
            }
        } elseif ($status_id === TICKET_STATUS_NEW) {
            $kanban_error('New is for tickets nobody has picked up yet - a ticket can only move on from there.');
        } else {
            $kanban_error('A ticket cannot be moved to that status.');
        }
    }

    // The column's order, when the agent sorts the board by hand. Setting ticket_updated_at to
    // itself stops ON UPDATE moving it - reordering a board is not activity.
    if (userTicketPreferences($session_user_id)['board_by_hand']) {
        $scope = clientScopeSql('ticket_client_id');
        foreach (array_values((array) ($_POST['order'] ?? [])) as $position => $order_ticket_id) {
            $order_ticket_id = intval($order_ticket_id);
            mysqli_query($mysqli, "UPDATE tickets SET ticket_order = $position, ticket_updated_at = ticket_updated_at WHERE ticket_id = $order_ticket_id $scope");
        }
    }

    echo json_encode(['ok' => true, 'message' => $message, 'status_id' => $status_id]);
    exit;
}

if (isset($_POST['update_ticket_tasks_order'])) {
    // Update multiple ticket tasks order

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $positions = (array) ($_POST['positions'] ?? []);
    $ticket_id = intval($_POST['ticket_id'] ?? 0);

    // A ticket this agent can reach - one with no client is internal work anyone can
    $task_ticket = ticketRow($ticket_id);
    if (!$task_ticket || (intval($task_ticket['ticket_client_id']) && !hasClientAccess($task_ticket['ticket_client_id']))) {
        http_response_code(403);
        echo json_encode(['status' => 'error']);
        exit;
    }

    foreach ($positions as $position) {
        $id = intval($position['id'] ?? 0);
        $order = intval($position['order'] ?? 0);

        mysqli_query($mysqli, "UPDATE tasks SET task_order = $order WHERE task_ticket_id = $ticket_id AND task_id = $id");
    }

    // return a response
    echo json_encode(['status' => 'success']);
    exit;
}

if (isset($_POST['update_task_templates_order'])) {
    // Update multiple task templates order

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $positions = $_POST['positions'];
    $ticket_template_id = intval($_POST['ticket_template_id']);

    foreach ($positions as $position) {
        $id = intval($position['id']);
        $order = intval($position['order']);

        mysqli_query($mysqli, "UPDATE task_templates SET task_template_order = $order WHERE task_template_ticket_template_id = $ticket_template_id AND task_template_id = $id");
    }

    // return a response
    echo json_encode(['status' => 'success']);
    exit;
}

if (isset($_POST['update_project_template_ticket_order'])) {

    validateCSRFToken();

    // Project templates are the admins' - admin/project_template.php
    if (empty($session_is_admin)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Only an admin can change a project template.']);
        exit;
    }

    $positions = (array) ($_POST['positions'] ?? []);
    $project_template_id = intval($_POST['project_template_id']);

    // Each one's place, and the phase it was dropped in - one of the template's, or none (functions/project_phase.php)
    $template_phases = projectTemplatePhases($project_template_id);
    foreach ($positions as $position) {
        $id = intval($position['id']);
        $order = intval($position['order']);
        $phase_sql = '';
        if (isset($position['phase']) && projectPhasesReady()) {
            $phase_sql = ', project_template_phase_id = ' . (isset($template_phases[intval($position['phase'])]) ? intval($position['phase']) : 0);
        }

        mysqli_query($mysqli, "UPDATE project_template_ticket_templates SET ticket_template_order = $order$phase_sql WHERE project_template_id = $project_template_id AND ticket_template_id = $id");
    }

    // return a response
    echo json_encode(['status' => 'success']);
    exit;
}

/*
 * The order of the lines on an invoice, quote or recurring invoice, after a
 * drag - "items" is the line ids top to bottom, comma separated.
 */
if (isset($_POST['billing_items_order'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    header('Content-Type: application/json');

    $type = (string) ($_POST['type'] ?? '');
    $doc = billingType($type) ? billingRow($type, intval($_POST['doc_id'] ?? 0)) : null;
    if (!$doc || !hasClientAccess(intval($doc['client_id'])) || !billingCanEditItems($type, $doc)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => "Those lines can't be moved now."]);
        exit;
    }

    $item_ids = array_filter(array_map('intval', explode(',', (string) ($_POST['items'] ?? ''))));
    billingItemsOrder($type, intval($doc[billingType($type)['col'] . '_id']), $item_ids);

    echo json_encode(['status' => 'success']);
    exit;
}

/*
 * A line added to an invoice, quote or recurring invoice from the page's
 * add field, or one thing about a line changed where it sits
 * (js/billing_items.js). The same rules as post.php's billing_item_save,
 * answered as {status: 'success', item_id} or {status: 'error', message} -
 * with reload when the document can no longer be changed, so the page shows
 * why. The page draws itself again from its own address afterwards, so how a
 * line and the totals look is written once, in includes/billing_paper.php.
 *
 *   billing_item_add  name, and from a picked product its description,
 *                     price, tax_id, product_id, and frequency (a quote) or
 *                     seat_source (a recurring invoice)
 *   billing_item_set  item_id, field (name, description, qty, price, tax_id,
 *                     or frequency on a quote) and value
 */
if (isset($_POST['billing_item_add']) || isset($_POST['billing_item_set'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    header('Content-Type: application/json');

    $type = (string) ($_POST['type'] ?? '');
    $doc_id = intval($_POST['doc_id'] ?? 0);
    $doc = billingType($type) ? billingRow($type, $doc_id) : null;
    if (!$doc || !hasClientAccess(intval($doc['client_id'])) || !billingCanEditItems($type, $doc)) {
        echo json_encode(['status' => 'error', 'reload' => true, 'message' => $doc ? billingNumber($type, $doc) . " can't be changed now." : 'That document no longer exists, or is not one you can open.']);
        exit;
    }
    $client_id = intval($doc['client_id']);
    $number = billingNumber($type, $doc);
    $audit_type = ucwords(billingType($type)['label']);

    if (isset($_POST['billing_item_add'])) {
        // A line typed in, not picked, gets the rate the client's lines usually do
        $item_id = billingItemSave($type, $doc_id, $_POST + ['tax_id' => taxDefaultFor($client_id)], 0, $error);
        if ($item_id) {
            logAudit($audit_type, 'Edit', escapeSql("$session_name added line " . trim((string) ($_POST['name'] ?? '')) . " to $number"), $client_id, $doc_id);
        }
    } else {
        $item_id = billingItemSetField($type, $doc_id, intval($_POST['item_id'] ?? 0), (string) ($_POST['field'] ?? ''), $_POST['value'] ?? '', $error, $change);
        if ($item_id && $change !== '') {
            $name = (string) mysqli_fetch_row(mysqli_query($mysqli, "SELECT item_name FROM " . billingType($type)['items'] . " WHERE item_id = " . intval($item_id)))[0];
            logAudit($audit_type, 'Edit', escapeSql("$session_name edited line $name on $number - $change"), $client_id, $doc_id);
        }
    }

    echo json_encode($item_id ? ['status' => 'success', 'item_id' => intval($item_id)] : ['status' => 'error', 'message' => $error]);
    exit;
}

/*
 * How many a seat line on a recurring invoice would count now - for the Edit
 * Line window as its choices change. source, tag, types[], software_id,
 * count (used or total) and minimum, as the form posts them.
 */
if (isset($_GET['recurring_seat_count'])) {

    enforceUserPermission('module_sales', 2);

    header('Content-Type: application/json');

    $recurring = billingRow('recurring', intval($_GET['recurring_invoice_id'] ?? 0));
    if (!$recurring || !hasClientAccess(intval($recurring['client_id']))) {
        http_response_code(403);
        echo json_encode(['error' => "That recurring invoice can't be opened."]);
        exit;
    }

    $source = (string) ($_GET['source'] ?? '');
    if (!isset(recurringSeatSources()[$source])) {
        echo json_encode(['error' => 'Pick what to count.']);
        exit;
    }
    $filter = recurringSeatFilter($source, ['tag' => $_GET['seat_tag'] ?? 0, 'types' => (array) ($_GET['seat_types'] ?? []), 'rmm' => $_GET['seat_rmm'] ?? 0,
        'software_id' => $_GET['seat_software_id'] ?? 0, 'count' => $_GET['seat_count'] ?? 'used']);
    $count = recurringSeatCount(intval($recurring['client_id']), $source, $filter);
    if ($count === null) {
        echo json_encode(['error' => $source === 'managed' ? 'That RMM provider is gone - pick another.' : "Pick one of the client's licenses."]);
        exit;
    }
    $minimum = billingNumberInput($_GET['seat_minimum'] ?? '0');
    if ($minimum === null || $minimum < 0) {
        echo json_encode(['error' => 'The minimum has to be a number, zero or more.']);
        exit;
    }

    echo json_encode(['count' => $count, 'quantity' => billingQuantity(max($count, $minimum)), 'label' => recurringSeatDescribe($source, $filter)]);
    exit;
}

/*
 * An asset's serial number or MAC address already on file (the asset form, as it is typed - the
 * same idea as contact_email_check). MACs match whatever separators they were written with.
 * Advisory: saving doesn't refuse it - two records can be right, a replaced board say.
 */
if (isset($_GET['asset_duplicate_check'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_support', 1);

    $field = $_GET['asset_duplicate_check'] === 'mac' ? 'mac' : 'serial';
    $value = trim((string) ($_GET['value'] ?? ''));
    $exclude_asset = intval($_GET['exclude'] ?? 0);
    $message = '';

    if ($field === 'serial' && mb_strlen($value) >= 4) {
        $where = "LOWER(asset_serial) = '" . escapeSql(mb_strtolower($value)) . "'";
    } elseif ($field === 'mac' && strlen($hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $value))) === 12) {
        $where = "asset_id IN (SELECT interface_asset_id FROM asset_interfaces WHERE interface_archived_at IS NULL
            AND UPPER(REPLACE(REPLACE(REPLACE(interface_mac, ':', ''), '-', ''), '.', '')) = '$hex')";
    }
    if (isset($where)) {
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_id, asset_name, asset_client_id, asset_archived_at, client_name FROM assets
            LEFT JOIN clients ON client_id = asset_client_id
            WHERE $where AND asset_id != $exclude_asset ORDER BY asset_archived_at IS NOT NULL, asset_id DESC LIMIT 1"));
        if ($row) {
            $what = $field === 'mac' ? 'This MAC address' : 'This serial number';
            $message = hasClientAccess($row['asset_client_id'])
                ? "<i class='far fa-fw fa-copy me-2'></i>$what is already on <a href='asset.php?client_id=" . intval($row['asset_client_id']) . "&asset_id=" . intval($row['asset_id']) . "' target='_blank' rel='noopener'>" . escapeHtml($row['asset_name']) . "</a>"
                    . " at " . escapeHtml($row['client_name']) . ($row['asset_archived_at'] ? ' (archived)' : '')
                : "<i class='far fa-fw fa-copy me-2'></i>$what is already on an asset of a client you cannot open.";
        }
    }

    echo json_encode(['message' => $message]);
    exit;
}

/*
 * Warranty lookup (functions/warranty.php, js/warranty_lookup.js). warranty_lookup: asset_ids[] -
 * up to 25 assets, looked up and their empty dates filled, for Assets' bulk window; or make, model
 * and serial - what the asset form has typed, looked up for the form to fill in. warranty_hp_check:
 * an HP job asked after, with the same asset_ids[] or serial. Answers {results} or {answer}, an HP
 * job not finished {done: false}, and anything refused {error}.
 */
if (isset($_POST['warranty_lookup']) || isset($_POST['warranty_hp_check'])) {
    validateCSRFToken();
    header('Content-Type: application/json');
    if (!moduleOn('itdoc')) {
        exit(json_encode(['error' => moduleOffText('itdoc')]));
    }
    if (lookupUserPermission('module_support') < 2) {
        exit(json_encode(['error' => 'Looking up warranties takes Support at Modify in your role.']));
    }
    if (!warrantyAnyReady()) {
        exit(json_encode(['error' => 'Warranty lookup isn\'t set up - Admin > Integrations > Warranty Lookup.']));
    }
    session_write_close(); // a lookup can take a while - other pages needn't wait on it
    $asset_ids = array_slice(array_map('intval', (array) ($_POST['asset_ids'] ?? [])), 0, 25);

    if (isset($_POST['warranty_hp_check'])) {
        $job = (string) $_POST['warranty_hp_check'];
        if ($asset_ids) {
            $check = warrantyAssetsHpCheck($job, $asset_ids);
            exit(json_encode($check['done'] ? ['done' => true, 'results' => $check['results']] : ['done' => false]));
        }
        $serial = strtoupper(trim((string) ($_POST['serial'] ?? '')));
        $check = warrantyHpCheck($job, [$serial]);
        if (!$check['done']) {
            exit(json_encode(['done' => false]));
        }
        $result = $check['error'] !== '' ? warrantyNotFound($check['error'], 'error') : ($check['results'][$serial] ?? warrantyNotFound("doesn't know serial number $serial"));
        exit(json_encode(['done' => true, 'answer' => warrantyFormAnswer('hp', $result)]));
    }

    if ($asset_ids) {
        exit(json_encode(['results' => warrantyAssetsLookup($asset_ids)]));
    }
    $maker = warrantyMaker($_POST['make'] ?? '', $_POST['model'] ?? '');
    $result = warrantyLookup(['form' => ['maker' => $maker, 'serial' => mb_substr((string) ($_POST['serial'] ?? ''), 0, 60)]])['form'];
    exit(json_encode(['answer' => warrantyFormAnswer($maker, $result)]));
}

if (isset($_GET['client_duplicate_check'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_client', 2);

    $name = escapeSql($_GET['name']);

    $response['message'] = ""; // default

    if (strlen($name) >= 5) {
        $sql_clients = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients
        WHERE client_archived_at IS NULL
        AND client_name LIKE '%" . addcslashes($name, '%_') . "%'
        ORDER BY client_id DESC LIMIT 1"
        );

        if (mysqli_num_rows($sql_clients) > 0) {
            while ($row = mysqli_fetch_assoc($sql_clients)) {
                // Named only to an agent who can open it - otherwise typing names would list the clients they can't see
                $response['message'] = hasClientAccess($row['client_id'])
                    ? "<i class='far fa-fw fa-copy me-2'></i> Potential duplicate: <i>" . escapeHtml($row['client_name']) . "</i> already exists."
                    : "<i class='far fa-fw fa-copy me-2'></i> Potential duplicate: a client you cannot open has a name like this.";
            }
        }
    }

    echo json_encode($response);
}

/*
 * Live check behind the IP address field on the add/edit network IP modals.
 *
 * Runs the exact same checkIpForNetwork() the POST handler runs, so what the
 * field says while you type is what the save will do - no second copy of the
 * rules to drift. It's advisory only; the handler still checks on submit.
 */
if (isset($_GET['network_ip_check'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_support', 2);

    $network_id = intval($_GET['network_id'] ?? 0);
    $ip_id = intval($_GET['ip_id'] ?? 0);

    $client_id = intval(getFieldById('networks', $network_id, 'network_client_id'));

    enforceClientAccess();

    $ip = $_GET['ip'] ?? '';

    $response = ['ok' => false, 'ip' => '', 'message' => ''];

    if (trim($ip) !== '') {

        $ip_error = checkIpForNetwork($ip, $network_id, $ip_id);

        if ($ip_error === '') {
            $response['ok'] = true;
            $response['ip'] = $ip;
            // Worth knowing, not wrong - a device has it already, or DHCP hands it out
            $notes = [];
            $network = networkRow($network_id);
            $device = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_name, interface_name FROM asset_interfaces JOIN assets ON asset_id = interface_asset_id
                WHERE interface_network_id = $network_id AND interface_ip = '" . escapeSql($ip) . "' AND interface_archived_at IS NULL AND asset_archived_at IS NULL LIMIT 1"));
            if ($device) {
                $notes[] = 'on ' . escapeHtml($device['asset_name'] . ' ' . $device['interface_name']);
            }
            $pool = networkParseRange($network['network_dhcp_range'] ?? '', networkSubnetInfo($network['network'] ?? ''));
            $int = ipv4ToInt($ip);
            if ($pool && $int !== null && $int >= $pool[0] && $int <= $pool[1]) {
                $notes[] = 'inside the DHCP range - right for a reservation, not a fixed address';
            }
            if ($ip === normalizeIpAddress((string) ($network['network_gateway'] ?? ''))) {
                $notes[] = 'the gateway';
            }
            $response['message'] = "<i class='fas fa-fw fa-check me-2'></i>" . escapeHtml($ip) . ($notes ? ' - ' . implode('; ', $notes) : ' is free');
        } else {
            // checkIpForNetwork() builds its message for flashAlert(), which
            // escapes at render - this lands in innerHTML instead, so it has
            // to be escaped here
            $response['message'] = "<i class='fas fa-fw fa-exclamation-triangle me-2'></i>" . alertMessageHtml($ip_error);
        }

    }

    echo json_encode($response);
}

/*
 * What a subnet typed into New / Edit Network is - its size, mask, first and
 * last host, a gateway and DHCP range to suggest, and the client's networks it
 * overlaps (agent/js/network_form.js).
 */
if (isset($_GET['network_subnet_info'])) {

    header('Content-Type: application/json');
    enforceUserPermission('module_support', 2);

    $client_id = intval($_GET['client_id'] ?? 0);
    if ($client_id) {
        enforceClientAccess();
    }

    $info = networkSubnetInfo((string) ($_GET['cidr'] ?? ''));
    if (!$info) {
        echo json_encode(['ok' => false]);
        exit();
    }

    $response = ['ok' => true, 'cidr' => $info['cidr'], 'family' => $info['family'], 'size' => networkSizeText($info), 'first' => $info['first_host'], 'last' => $info['last_host'], 'gateway' => '', 'range' => '', 'overlaps' => []];
    if ($info['family'] === 4 && $info['prefix'] <= 30) {
        $first = ipv4ToInt($info['first_host']);
        $last = ipv4ToInt($info['last_host']);
        $response['gateway'] = $info['first_host'];
        // Room at the bottom for fixed addresses and some at the top, the middle to DHCP: .100 to .199 of a /24;
        // the second /24 of a /23; the second /24 to the second-last of anything bigger
        $hosts = $last - $first + 1;
        $base = ipv4ToInt($info['network']);
        if ($info['prefix'] === 24) {
            [$start, $end] = [$first + 99, $first + 198];
        } elseif ($info['prefix'] === 23) {
            [$start, $end] = [$base + 257, $base + 510];
        } elseif ($info['prefix'] < 23) {
            [$start, $end] = [$base + 257, $last - 256];
        } elseif ($hosts >= 30) {
            [$start, $end] = [$first + intdiv($hosts * 2, 5), $first + intdiv($hosts * 4, 5)];
        }
        if (isset($start) && $start < $end) {
            $response['range'] = intToIpv4($start) . ' - ' . intToIpv4($end);
        }
    }
    if ($client_id) {
        foreach (networkOverlaps(['network' => $info['cidr'], 'network_client_id' => $client_id, 'network_id' => intval($_GET['network_id'] ?? 0)]) as $overlap) {
            $response['overlaps'][] = $overlap['network_name'] . ' (' . $overlap['network'] . ')' . ($overlap['location_name'] ? ' at ' . $overlap['location_name'] : '');
        }
    }

    echo json_encode($response);
    exit();
}

// The first address on a network nothing has - not documented, on no device, not the gateway, outside the DHCP range
if (isset($_GET['network_next_free_ip'])) {

    header('Content-Type: application/json');
    enforceUserPermission('module_support', 2);

    $network = networkRow($_GET['network_id'] ?? 0);
    if (!$network || !hasClientAccess($network['network_client_id'])) {
        echo json_encode(['ip' => '', 'message' => 'That network no longer exists.']);
        exit();
    }

    $plan = networkAddressPlan($network);
    echo json_encode([
        'ip' => $plan['next_free'],
        'message' => $plan['next_free'] ? '' : ($plan['info'] && $plan['info']['family'] === 4 && $plan['info']['prefix'] >= 20 ? 'Every address outside the DHCP range is taken.' : 'Next free works on IPv4 networks up to a /20.'),
    ]);
    exit();
}

/*
 * The address typed on New / Edit Interface - whether it is one, inside the
 * network picked, and who else has it (agent/js/interface_form.js). The same
 * checks interfaceFormSet() makes on saving.
 */
if (isset($_GET['interface_ip_check'])) {

    header('Content-Type: application/json');
    enforceUserPermission('module_support', 2);

    $ip_typed = trim((string) ($_GET['ip'] ?? ''));
    $network = intval($_GET['network_id'] ?? 0) ? networkRow($_GET['network_id']) : null;
    if ($network && !hasClientAccess($network['network_client_id'])) {
        $network = null;
    }

    $reply = function ($state, $message) {
        echo json_encode(['state' => $state, 'message' => $message]);
        exit();
    };

    if ($ip_typed === '') {
        $reply('', '');
    }
    $ip = normalizeIpAddress($ip_typed);
    if ($ip === false) {
        $reply('error', escapeHtml($ip_typed) . ' is not an IP address');
    }
    if (!$network) {
        $reply('ok', escapeHtml($ip) . ' - pick its network to check it against the others there');
    }
    if (networkSubnetInfo($network['network']) && !isIpInSubnet($ip, $network['network'])) {
        $reply('error', escapeHtml($ip) . ' is outside ' . escapeHtml($network['network_name']) . ' (' . escapeHtml($network['network']) . ')');
    }
    $info = networkSubnetInfo($network['network']);
    if ($info && $info['family'] === 4 && $info['prefix'] <= 30 && ($ip === $info['network'] || $ip === $info['last'])) {
        $reply('error', escapeHtml($ip) . ' is the ' . ($ip === $info['network'] ? 'network' : 'broadcast') . ' address of ' . escapeHtml($network['network']) . ' - no device can use it');
    }
    $clash = interfaceIpClash($ip, $network['network_id'], intval($_GET['interface_id'] ?? 0), intval($_GET['asset_id'] ?? 0));
    if ($clash) {
        $reply('warning', escapeHtml($ip) . ' is on ' . escapeHtml($clash) . ' too');
    }
    $documented = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ip_type, ip_hostname, ip_mac FROM network_ips WHERE ip_network_id = " . intval($network['network_id']) . " AND ip_address = '" . escapeSql($ip) . "' LIMIT 1"));
    $mac = normalizeMacAddress($_GET['mac'] ?? '');
    if ($documented && $documented['ip_type'] === 'Reservation' && $mac && normalizeMacAddress($documented['ip_mac']) && normalizeMacAddress($documented['ip_mac']) !== $mac) {
        $reply('warning', escapeHtml($ip) . ' is reserved for ' . escapeHtml($documented['ip_mac']) . ($documented['ip_hostname'] ? ' (' . escapeHtml($documented['ip_hostname']) . ')' : ''));
    }
    if ($documented && $documented['ip_type'] === 'Reserved') {
        $reply('warning', escapeHtml($ip) . ' is held back' . ($documented['ip_hostname'] ? ' for ' . escapeHtml($documented['ip_hostname']) : '') . ' - not to be used');
    }
    $pool = networkParseRange($network['network_dhcp_range'], $info);
    $int = ipv4ToInt($ip);
    if ($pool && $int !== null && $int >= $pool[0] && $int <= $pool[1]) {
        $reply('warning', escapeHtml($ip) . ' is inside the DHCP range (' . escapeHtml($network['network_dhcp_range']) . ') - fixed there, DHCP can hand it to something else');
    }
    if ($ip === normalizeIpAddress((string) $network['network_gateway'])) {
        $reply('warning', escapeHtml($ip) . ' is the gateway of ' . escapeHtml($network['network_name']));
    }
    $reply('ok', escapeHtml($ip) . ($documented ? ' - documented' . ($documented['ip_hostname'] ? ' as ' . escapeHtml($documented['ip_hostname']) : '') : ' is free on ' . escapeHtml($network['network_name'])));
}

if (isset($_GET['contact_email_check'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_client', 2);

    $email = escapeSql($_GET['email']);
    $domain = escapeSql(substr($_GET['email'], strpos($_GET['email'], '@') + 1));

    $response['message'] = ""; // default

    if (strlen($email) >= 3) {

        // 1. Duplicate check - who has it, where the agent may see them; not the contact being edited
        $exclude_contact = intval($_GET['exclude'] ?? 0);
        // Their email, or their alternate one (contactEmailSql(), functions/contact.php)
        $sql_contacts = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_client_id, contact_archived_at, client_name,
            " . (contactEmailAltReady() ? "contact_email_alt = '$email' AND contact_email <> '$email'" : '0') . " AS as_alt FROM contacts
            LEFT JOIN clients ON client_id = contact_client_id
            WHERE " . contactEmailSql(stripslashes($email)) . " AND contact_id != $exclude_contact ORDER BY contact_archived_at IS NOT NULL, contact_id DESC LIMIT 1");
        if ($row = mysqli_fetch_assoc($sql_contacts)) {
            $response['message'] = hasClientAccess($row['contact_client_id'])
                ? "<i class='far fa-fw fa-copy me-2'></i>Already on file: <a href='contact.php?client_id=" . intval($row['contact_client_id']) . "&contact_id=" . intval($row['contact_id']) . "' target='_blank' rel='noopener'>" . escapeHtml($row['contact_name']) . "</a>"
                    . " at " . escapeHtml($row['client_name']) . (intval($row['as_alt']) ? ', as their alternate email' : '') . ($row['contact_archived_at'] ? ' (archived)' : '')
                : "<i class='far fa-fw fa-copy me-2'></i>Already on file for a client you cannot open.";
        }

        // 2. MX record check - said as well as the duplicate, not instead of it
        if (!checkdnsrr($domain, 'MX')) {
            $response['message'] = trim($response['message'] . ($response['message'] !== '' ? '<br>' : '') . "<i class='fas fa-fw fa-exclamation-triangle me-2'></i> E-mail domain invalid.");
        }

    }

    echo json_encode($response);
}

/*
 * AI - Reword, the ticket features and a document template draft. Each needs
 * the role's Use AI permission (module_ai) and a model for its use case
 * (functions/ai.php), and names itself so AI Usage can tell them apart.
 * Passwords and keys are taken out of what is sent, and put back in the answer,
 * by callAiApi(). What comes back as HTML goes through the purifier first.
 */

// The agent may not use AI - said as the rest of ajax.php says it, JSON with a 403
$aiRefuse = function () {
    permissionRefuse(permissionRefusedText('module_ai', 1, 0));
};

if (isset($_GET['ai_reword'])) {

    header('Content-Type: application/json');
    if (!aiCan()) {
        $aiRefuse();
    }

    // The ticket reply editor asks for the Tickets model, every other editor General.
    // Anything unrecognised is treated as General rather than trusted into the query.
    $use_case = ($_GET['use_case'] ?? '') === 'Tickets' ? 'Tickets' : 'General';
    $model = getAiModel($use_case);
    if (!$model) {
        echo json_encode(['error' => aiModelMissingError($use_case)]);
        exit;
    }

    $input = requestJson();   // JSON, or as a file when it holds HTML (functions/request_fields.php)
    $text = is_array($input) ? (string) ($input['text'] ?? '') : '';
    if (trim(str_replace("\xC2\xA0", ' ', html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'))) === '') {
        echo json_encode(['error' => 'There is nothing to reword yet - write something first.']);
        exit;
    }
    if (mb_strlen($text) > 60000) {
        echo json_encode(['error' => 'That is too long to reword in one go - reword it a part at a time.']);
        exit;
    }
    // The client it is for, when the editor knows - for AI Usage
    $reword_client_id = intval($input['client_id'] ?? 0);
    if ($reword_client_id && !getFieldById('clients', $reword_client_id, 'client_id')) {
        $reword_client_id = 0;
    }

    // What to do to it - a tone from the button's menu, and for Translate, the language
    $tone = (string) ($input['tone'] ?? 'reword');
    $tone = isset(aiRewordTones()[$tone]) ? $tone : 'reword';
    $language = (string) ($input['language'] ?? '');
    if ($tone === 'translate' && !in_array($language, aiLanguages(), true)) {
        echo json_encode(['error' => 'Pick a language to translate it into.']);
        exit;
    }

    $result = callAiApi($model, [
        ['role' => 'system', 'content' => aiRewordInstructions($use_case, $tone, $language)],
        ['role' => 'user', 'content' => $text],
    ], ['feature' => $tone === 'translate' ? 'translate' : ($use_case === 'Tickets' ? 'reword_ticket' : 'reword'), 'client_id' => $reword_client_id]);

    // Report failures as an error, never as reworded text - the editor writes
    // rewordedText straight back over the user's content
    if (!$result['ok']) {
        echo json_encode(['error' => $result['error']]);
        exit;
    }
    $reworded = aiCleanHtml($result['content']);
    if ($reworded === '') {
        echo json_encode(['error' => 'The AI provider answered with nothing - try again.']);
        exit;
    }

    echo json_encode(['rewordedText' => $reworded]);
    exit;

}

if (isset($_GET['ai_create_document_template'])) {

    enforceUserPermission('module_support');
    if (!aiCan()) {
        $aiRefuse();
    }

    header('Content-Type: text/html; charset=UTF-8');

    $prompt = trim((string) ($_POST['prompt'] ?? ''));
    if ($prompt === '') {
        echo "No prompt provided.";
        exit;
    }

    $model = getAiModel('Documentation');
    if (!$model) {
        echo escapeHtml(aiModelMissingError('Documentation'));
        exit;
    }

    // It writes in the words a document template fills in from the client, and asks for the rest
    $system_message = "You are a helpful IT documentation assistant. You will create a well-structured HTML template for IT documentation based on a given prompt. Include headings, subheadings, bullet points, and possibly tables for clarity. No Lorem Ipsum, professional language."
        . " These words in square brackets are filled in from the client when a document is made from the template - use them where those details belong: " . implode(', ', array_map(function ($word) {
            return "[$word]";
        }, array_keys(DOCUMENT_TEMPLATE_PLACEHOLDERS))) . "."
        . " These put in the client's records, as a table when on a line of their own (<p>[Networks]</p>) and as a list of names in a sentence - use them instead of drawing those tables yourself: " . implode(', ', array_map(function ($word) {
            return "[$word]";
        }, array_keys(DOCUMENT_TEMPLATE_TABLES))) . "."
        . " For anything else someone fills in, use a short name of its own in square brackets, like [Firewall Model] or [Backup Schedule] - letters, digits and spaces, starting with a letter."
        . " Answer with the HTML only - no <html>, <head> or <body>, no introduction, no code fences.";
    $user_message = "Create an HTML formatted IT documentation template based on the following request:\n\n\"$prompt\"\n\nThe template should be structured, professional, and useful for IT staff. Include relevant sections, instructions, prerequisites, and best practices.";

    $result = callAiApi($model, [
        ["role" => "system", "content" => $system_message],
        ["role" => "user", "content" => $user_message]
    ], ['feature' => 'document_template']);

    if (!$result['ok']) {
        echo "<p>" . escapeHtml($result['error']) . "</p>";
        exit;
    }

    echo aiCleanHtml($result['content']);
    exit;

}

/*
 * The ticket features - each answers JSON: what was asked for, or 'error'.
 * The agent needs Support (to change it, for a draft or a document), the
 * ticket's client, and Use AI.
 */
$aiTicket = function ($ticket_id, $level) use ($aiRefuse) {
    header('Content-Type: application/json');
    if (!aiCan()) {
        $aiRefuse();
    }
    enforceUserPermission('module_support', $level);
    $row = ticketRow($ticket_id);
    if (!$row) {
        echo json_encode(['error' => 'That ticket no longer exists.']);
        exit;
    }
    if (intval($row['ticket_client_id']) && !hasClientAccess(intval($row['ticket_client_id']))) {
        permissionRefuse("You don't have access to that client's tickets.");
    }
    return $row;
};

// The ticket summed up for the agents working it
if (isset($_GET['ai_ticket_summary'])) {
    $row = $aiTicket($_POST['ticket_id'] ?? 0, 1);
    $result = aiTicketSummary(intval($row['ticket_id']));
    echo json_encode($result['ok'] ? ['html' => $result['html']] : ['error' => $result['error']]);
    exit;
}

// The next reply, drafted - from what the agent has typed so far, for who will read it
if (isset($_GET['ai_ticket_draft'])) {
    $input = requestJson();   // JSON, or as a file when it holds HTML (functions/request_fields.php)
    $input = is_array($input) ? $input : [];
    $row = $aiTicket($input['ticket_id'] ?? 0, 2);
    if (!empty($row['ticket_closed_at'])) {
        echo json_encode(['error' => 'This ticket is closed - start a new one instead.']);
        exit;
    }
    $result = aiTicketDraft(intval($row['ticket_id']), (string) ($input['notes'] ?? ''), (string) ($input['type'] ?? 'email'));
    echo json_encode($result['ok'] ? ['html' => $result['html']] : ['error' => $result['error']]);
    exit;
}

// The ticket written up as a document - its title, summary and what it says, passwords and keys left out
if (isset($_GET['ai_ticket_document'])) {
    $row = $aiTicket($_POST['ticket_id'] ?? 0, 2);
    $result = aiTicketDocument(intval($row['ticket_id']));
    echo json_encode($result['ok'] ? ['title' => $result['title'], 'description' => $result['description'], 'html' => $result['html'], 'removed' => $result['removed']] : ['error' => $result['error']]);
    exit;
}

// The ticket written up as a Knowledge Base article, for every client - a draft to read through (agent/modals/kb/kb_article_from_ticket.php)
if (isset($_GET['ai_ticket_kb_article'])) {
    $row = $aiTicket($_POST['ticket_id'] ?? 0, 2);
    if (!kbCan(2)) {
        echo json_encode(['error' => kbClosedText(2)]);
        exit;
    }
    $result = aiTicketKbArticle(intval($row['ticket_id']));
    echo json_encode($result['ok'] ? ['title' => $result['title'], 'description' => $result['description'], 'html' => $result['html'], 'removed' => $result['removed']] : ['error' => $result['error']]);
    exit;
}

/*
 * A client's things - the briefing, and documents. Each answers JSON; the
 * agent needs Use AI, the client, and Clients (a briefing) or Support (a
 * document - to change one, for a draft).
 */
$aiClient = function ($client_id, $module, $level) use ($aiRefuse) {
    header('Content-Type: application/json');
    if (!aiCan()) {
        $aiRefuse();
    }
    enforceUserPermission($module, $level);
    $client_id = intval($client_id);
    $name = getFieldById('clients', $client_id, 'client_name');
    if ($name === null) {
        echo json_encode(['error' => 'That client no longer exists.']);
        exit;
    }
    if (!hasClientAccess($client_id)) {
        permissionRefuse("You don't have access to that client.");
    }
    return $client_id;
};

// A client briefing, for the last 30, 90 or 365 days
if (isset($_GET['ai_client_briefing'])) {
    $client_id = $aiClient($_POST['client_id'] ?? 0, 'module_client', 1);
    $result = aiClientBriefing($client_id, intval($_POST['days'] ?? 90));
    echo json_encode($result['ok'] ? ['html' => $result['html']] : ['error' => $result['error']]);
    exit;
}

// A new document drafted from a line on what it is for - with what ITFlow knows of the client, unless asked not to
if (isset($_GET['ai_document_draft'])) {
    $client_id = $aiClient($_POST['client_id'] ?? 0, 'module_support', 2);
    $result = aiDocumentDraft($client_id, (string) ($_POST['prompt'] ?? ''), !empty($_POST['use_client']));
    echo json_encode($result['ok'] ? ['title' => $result['title'], 'description' => $result['description'], 'html' => $result['html']] : ['error' => $result['error']]);
    exit;
}

// A document reviewed - what to fix or check, a summary for it, and the passwords written in it
if (isset($_GET['ai_document_review'])) {
    $document_id = intval($_POST['document_id'] ?? 0);
    $document_client_id = getFieldById('documents', $document_id, 'document_client_id');
    if ($document_client_id === null) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'That document no longer exists.']);
        exit;
    }
    $client_id = $aiClient($document_client_id, 'module_support', 1);
    $result = aiDocumentReview($document_id);
    echo json_encode($result['ok'] ? array_diff_key($result, ['ok' => 1]) : ['error' => $result['error']]);
    exit;
}

// A Knowledge Base article reviewed - what to fix or check, what shouldn't be shared, a summary for it, and the passwords written in it
if (isset($_GET['ai_kb_article_review'])) {
    header('Content-Type: application/json');
    if (!aiCan()) {
        $aiRefuse();
    }
    if (!kbCan(1)) {
        echo json_encode(['error' => kbClosedText(1)]);
        exit;
    }
    $result = aiKbArticleReview(intval($_POST['kb_article_id'] ?? 0));
    echo json_encode($result['ok'] ? array_diff_key($result, ['ok' => 1]) : ['error' => $result['error']]);
    exit;
}

/*
 * Quotes and invoices (functions/ai_billing.php). Each answers JSON; the agent
 * needs Use AI, the client, and Sales to change them. Nothing is saved here.
 */

// A ticket's work in words, for the invoice line that bills its time
if (isset($_GET['ai_ticket_invoice_description'])) {
    $row = $aiTicket($_POST['ticket_id'] ?? 0, 1);
    enforceUserPermission('module_sales', 2);
    if (!intval($row['ticket_client_id'])) {
        echo json_encode(['error' => 'Move the ticket to a client before invoicing it.']);
        exit;
    }
    $result = aiTicketInvoiceDescription(intval($row['ticket_id']));
    echo json_encode($result['ok'] ? ['text' => $result['text']] : ['error' => $result['error']]);
    exit;
}

// A quote or invoice written from a line on what it is for - its scope, lines and a note, for the agent to tick and change
if (isset($_GET['ai_billing_draft'])) {
    header('Content-Type: application/json');
    if (!aiCan()) {
        $aiRefuse();
    }
    enforceUserPermission('module_sales', 2);
    $type = (string) ($_POST['type'] ?? '');
    $row = in_array($type, ['quote', 'invoice'], true) ? billingRow($type, intval($_POST['doc_id'] ?? 0)) : null;
    if (!$row) {
        echo json_encode(['error' => 'That document no longer exists, or is not one you can open.']);
        exit;
    }
    if (!hasClientAccess(intval($row['client_id']))) {
        permissionRefuse("You don't have access to that client.");
    }
    if (!billingCanEditItems($type, $row)) {
        echo json_encode(['error' => billingNumber($type, $row) . " can't be changed now - " . ($type === 'quote' ? 'it has been answered or invoiced.' : 'it is paid, cancelled or non-billable.')]);
        exit;
    }
    $result = aiBillingDraft($type, $row, (string) ($_POST['prompt'] ?? ''), !empty($_POST['use_ticket']), !empty($_POST['use_client']));
    echo json_encode($result['ok'] ? array_diff_key($result, ['ok' => 1]) : ['error' => $result['error']]);
    exit;
}

// Stops people trying to use sub-domains in the domains tracker
/*
 * The domain name in a New / Edit Domain form, checked as it is typed: what it
 * is saved as, whether DNS answers for it, whether it looks like a subdomain
 * of one that does, and whether the client has it already.
 */
if (isset($_GET['domain_check'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_support', 2);

    $input = (string) ($_GET['domain'] ?? '');
    $name = domainNormalizeName($input);
    $check_client_id = intval($_GET['client_id'] ?? 0);
    $check_domain_id = intval($_GET['domain_id'] ?? 0);
    $response = ['state' => '', 'message' => '', 'name' => $name];

    if (trim($input) === '') {
        echo json_encode($response);
        exit;
    }
    if ($name === '') {
        echo json_encode(['state' => 'bad', 'message' => "That isn't a domain name - something like example.com.", 'name' => '']);
        exit;
    }

    $saved_as = strcasecmp(trim($input), $name) !== 0 ? "Saved as $name. " : '';

    // Already on this client?
    if ($check_client_id) {
        $client_id = $check_client_id;
        enforceClientAccess();
        $name_sql = escapeSql($name);
        if (mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM domains WHERE domain_name = '$name_sql' AND domain_client_id = $check_client_id AND domain_id <> $check_domain_id LIMIT 1"))) {
            echo json_encode(['state' => 'bad', 'message' => $saved_as . "$name is already on this client.", 'name' => $name]);
            exit;
        }
    }

    if (@checkdnsrr($name, 'SOA')) {
        $response = ['state' => 'ok', 'message' => $saved_as . 'Found in DNS - its records and expiry are looked up when it is saved.', 'name' => $name];
    } else {
        // Nothing for the name itself - is it a subdomain of one that does answer?
        $parts = explode('.', $name);
        $parent = '';
        while (count($parts) > 2) {
            array_shift($parts);
            $candidate = implode('.', $parts);
            if (@checkdnsrr($candidate, 'SOA')) {
                $parent = $candidate;
                break;
            }
        }
        $response = $parent
            ? ['state' => 'warn', 'message' => $saved_as . "That looks like a subdomain of $parent - add $parent instead, unless it is registered on its own.", 'name' => $name]
            : ['state' => 'warn', 'message' => $saved_as . "Nothing answers for it in DNS yet - check the spelling. It can still be saved.", 'name' => $name];
    }

    echo json_encode($response);
    exit;
}

// Get internal users/techs
if (isset($_GET['get_internal_users'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_support');

    $sql = mysqli_query(
        $mysqli,
        "SELECT user_id, user_name
         FROM users
         WHERE user_type = 1" . serviceAccountsOutSql() . " AND user_status = 1 AND user_archived_at IS NULL
         ORDER BY user_name"
    );

    while ($row = mysqli_fetch_assoc($sql)) {
        $response['users'][] = $row;
    }

    echo json_encode($response);
    exit;
}

/*
 * Texts > Codes - one verification code revealed, while it is fresh (functions/sms.php).
 * Asked each time, by POST, so every reveal is in the audit log.
 */
if (isset($_GET['sms_reveal_code'])) {
    enforceUserPermission('module_credential');
    validateCSRFToken();

    header('Content-Type: application/json');

    $row = smsMessageRow($_POST['id'] ?? 0);
    if (!$row || $row['sms_message_status'] !== 'code' || $row['sms_message_direction'] !== 'in') {
        echo json_encode(['error' => 'That code is gone.']);
        exit;
    }
    if (!hasClientAccess($row['sms_message_client_id'])) {
        echo json_encode(['error' => 'That code is gone.']);
        exit;
    }
    if (!smsCodeFresh($row)) {
        echo json_encode(['error' => 'It came more than ' . SMS_CODE_MASK_MINUTES . ' minutes ago - ask for a new one.']);
        exit;
    }
    $sender = smsNumberLabel($row['sms_message_number']);
    $sender = $sender !== '' ? "$sender (" . smsNumberText($row['sms_message_number']) . ')' : smsNumberText($row['sms_message_number']);
    logAudit('Text Message', 'View', "$session_name revealed a verification code texted by " . escapeSql($sender), 0, intval($row['sms_message_id']));

    echo json_encode(['code' => (string) $row['sms_message_code'], 'body' => (string) $row['sms_message_body']]);
    exit;
}

/* Texts > Codes - the newest code's id, so the page can come again when another lands */
if (isset($_GET['sms_latest_code'])) {
    enforceUserPermission('module_credential');

    header('Content-Type: application/json');

    $latest = 0;
    try {
        $latest = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(sms_message_id), 0) FROM sms_messages WHERE sms_message_direction = 'in' AND sms_message_status = 'code'"))[0]);
    } catch (Throwable $e) {
        // Before the 3.6.0 database update
    }
    echo json_encode(['latest' => $latest]);
    exit;
}

if (isset($_GET['get_credential_via_id'])) {
    header('Content-Type: application/json');

    enforceUserPermission('module_credential');

    // Signed in with a passkey that couldn't open the vault - their password unlocks it (js/credentials.js)
    if (vaultLocked()) {
        exit(json_encode(['locked' => true]));
    }

    $credential_id = intval($_GET['credential_id']);

    $sql = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT credential_name, credential_username, credential_password, credential_client_id FROM credentials WHERE credential_id = $credential_id"));
    if (!$sql) {
        echo json_encode(['error' => 'That credential no longer exists.']);
        exit;
    }
    $name = escapeSql($sql['credential_name']);
    $client_id = intval($sql['credential_client_id']);

    enforceClientAccess($client_id);

    // One of its earlier passwords (the credential quick look's Earlier passwords) - logged apart from views of the current one
    $history_id = intval($_GET['history_id'] ?? 0);
    if ($history_id) {
        $history = credentialPasswordHistoryRow($history_id);
        if (!$history || intval($history['credential_id']) !== $credential_id) {
            echo json_encode(['error' => 'That earlier password is no longer kept.']);
            exit;
        }
        echo json_encode(['password' => decryptCredentialEntry($history['password_history_password'])]);
        $what = "$session_name viewed an earlier password of credential $name";
        // Compared as logAudit() keeps it - $what is escaped already
        $recent = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(log_id) FROM logs WHERE log_type = 'Credential' AND log_action = 'View' AND log_user_id = $session_user_id AND log_entity_id = $credential_id
            AND log_description = '" . logSqlText($what, 1000) . "' AND log_created_at > (NOW() - INTERVAL 5 MINUTE)"));
        if (!intval($recent[0])) {
            logAudit("Credential", "View", $what, $client_id, $credential_id);
        }
        exit;
    }

    $response = array(
        'username' => decryptCredentialEntry($sql['credential_username']),
        'password' => decryptCredentialEntry($sql['credential_password'])
    );
    echo json_encode($response);

    // When it was last used - the credentials list sorts by it. Kept off the updated date, which means an edit
    mysqli_query($mysqli, "UPDATE credentials SET credential_accessed_at = NOW(), credential_updated_at = credential_updated_at WHERE credential_id = $credential_id");

    // Only log if this user hasn't viewed this credential recently (mirrors TOTP dedup) - a view of one of its earlier passwords isn't a view of this one
    $check_recent_view = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT(log_id) AS recent_view FROM logs WHERE log_type = 'Credential' AND log_action = 'View' AND log_user_id = $session_user_id AND log_entity_id = $credential_id AND log_client_id = $client_id
        AND log_description NOT LIKE '% viewed an earlier password of credential %' AND log_created_at > (NOW() - INTERVAL 5 MINUTE)"));

    if (intval($check_recent_view['recent_view']) == 0) {
        logAudit("Credential", "View", "$session_name viewed credential $name", $client_id, $credential_id);
    }
}

/*
 * The calendar page's own calls - none while the calendar is switched off
 * (Admin > Settings > Modules). calendar_day stays: the ticket booking window
 * shows the agent's day with it.
 */
if (!moduleOn('calendar') && (array_intersect(['calendar_items', 'calendar_unscheduled', 'calendar_left_behind'], array_keys($_GET))
    || array_intersect(['calendar_move', 'calendar_state'], array_keys($_POST)))) {
    http_response_code(403);
    header('Content-Type: application/json');
    exit(json_encode(['error' => moduleOffText('calendar')]));
}

/*
 * The calendar page's items between two days: the events on the calendars
 * shown, and what the built-in sources shown have dated (calendarSources()),
 * for one client or every client this agent can reach, everyone's or one
 * agent's. Repeating events come back as their occurrences.
 */
if (isset($_GET['calendar_items'])) {

    header('Content-Type: application/json');

    $from = calendarIsDate($_GET['from'] ?? '') ? $_GET['from'] . ' 00:00:00' : date('Y-m-01 00:00:00');
    $to = calendarIsDate($_GET['to'] ?? '') ? $_GET['to'] . ' 23:59:59' : date('Y-m-t 23:59:59');
    // A window of more than a year is not something the page asks for
    if (strtotime($to) - strtotime($from) > 86400 * 400) {
        $to = date('Y-m-d 23:59:59', strtotime($from) + 86400 * 400);
    }

    $client_id = intval($_GET['client_id'] ?? 0);
    if ($client_id && !hasClientAccess($client_id)) {
        http_response_code(403);
        echo json_encode(['error' => 'You do not have access to that client.']);
        exit;
    }
    $opts = ['client_id' => $client_id, 'user_id' => intval($_GET['user_id'] ?? 0)];

    // The days asked for are on the viewer's clock, and so are the times sent back (functions/user_timezone.php)
    [$from, $to] = [timezoneFromView($from), timezoneFromView($to)];

    $calendar_ids = array_filter(array_map('intval', explode(',', (string) ($_GET['calendars'] ?? ''))));
    $items = calendarEventItems($calendar_ids, $from, $to, $opts);
    foreach (array_filter(explode(',', (string) ($_GET['sources'] ?? ''))) as $key) {
        $items = array_merge($items, calendarSourceItems($key, $from, $to, $opts));
    }

    echo json_encode(timezoneItems($items));
    exit;
}

/*
 * Something dragged on the calendar: a scheduled ticket to a new time, a
 * ticket from To schedule onto the calendar, or an event that does not repeat
 * to a new day or length. A ticket is booked exactly as from the ticket - the
 * agent, contact and CCs are emailed - and an event moved with notify
 * sends the update to the people who have it in their calendar.
 */
if (isset($_POST['calendar_move'])) {

    validateCSRFToken();

    header('Content-Type: application/json');
    $fail = function ($message, $code = 400) {
        http_response_code($code);
        echo json_encode(['error' => $message]);
        exit;
    };

    // Dropped on the viewer's clock - as the company's clock reads it (functions/user_timezone.php)
    $_POST = timezoneMovePost($_POST);

    $start = ticketScheduleValue($_POST['start'] ?? '');
    if ($start === '') {
        $fail('That is not a date and time.');
    }

    if (($_POST['kind'] ?? '') === 'ticket') {

        if (!calendarCanScheduleTickets()) {
            $fail('Your role cannot schedule tickets.', 403);
        }
        $row = ticketRow($_POST['id'] ?? 0);
        if (!$row || !empty($row['ticket_archived_at'])) {
            $fail('That ticket no longer exists.', 404);
        }
        if (intval($row['ticket_client_id']) && !hasClientAccess($row['ticket_client_id'])) {
            $fail('You do not have access to that client.', 403);
        }
        if (!ticketIsOpen($row)) {
            $fail('Ticket ' . ticketReference($row) . ' is resolved or closed - reopen it to schedule work.');
        }
        // Dropped on a whole day: the time it already had, or 9:00
        if (!empty($_POST['all_day'])) {
            $start = substr($start, 0, 10) . ' ' . ($row['ticket_schedule'] ? date('H:i:s', strtotime($row['ticket_schedule'])) : '09:00:00');
        }
        // Its end dragged - or moved as it is, keeping its length (the usual length for one not booked yet)
        $end = !empty($_POST['all_day']) ? '' : ticketScheduleValue($_POST['end'] ?? '');
        if ($end === '' || $end <= $start || strtotime($end) - strtotime($start) > 86400) {
            $end = date('Y-m-d H:i:s', strtotime($start) + ticketScheduleMinutes($row['ticket_schedule'], $row['ticket_schedule_end'] ?? null) * 60);
        }
        $onsite = isset($_POST['onsite']) ? intval($_POST['onsite']) : intval($row['ticket_onsite']);
        $result = ticketSetSchedule($row, $start, $onsite, $end);

        echo json_encode(['ok' => true, 'message' => ticketReference($row) . ' scheduled for ' . timezoneWhenFor($start, $end, $session_user_id), 'conflicts' => $result['conflicts']]);
        exit;
    }

    // An agent helping on a ticket - moved or stretched, it is a time of their own (functions/ticket_helpers.php)
    if (($_POST['kind'] ?? '') === 'helper') {

        if (!calendarCanScheduleTickets()) {
            $fail('Your role cannot schedule tickets.', 403);
        }
        $row = ticketRow($_POST['id'] ?? 0);
        if (!$row || !empty($row['ticket_archived_at'])) {
            $fail('That ticket no longer exists.', 404);
        }
        if (intval($row['ticket_client_id']) && !hasClientAccess($row['ticket_client_id'])) {
            $fail('You do not have access to that client.', 403);
        }
        if (!ticketIsOpen($row)) {
            $fail('Ticket ' . ticketReference($row) . ' is resolved or closed - reopen it to schedule work.');
        }
        $helper = ticketHelpers($row['ticket_id'])[intval($_POST['user_id'] ?? 0)] ?? null;
        if (!$helper) {
            $fail('That agent is no longer on the ticket.', 404);
        }
        if (!empty($_POST['all_day'])) {
            $start = substr($start, 0, 10) . ' ' . ($helper['start'] !== '' ? date('H:i:s', strtotime($helper['start'])) : '09:00:00');
        }
        $end = !empty($_POST['all_day']) ? '' : ticketScheduleValue($_POST['end'] ?? '');
        if ($end === '' || $end <= $start || strtotime($end) - strtotime($start) > 86400) {
            $end = date('Y-m-d H:i:s', strtotime($start) + ($helper['start'] !== '' ? ticketScheduleMinutes($helper['start'], $helper['end']) : CALENDAR_TICKET_MINUTES) * 60);
        }
        [$ok, $message, $conflicts] = ticketHelperSave($row, $helper['user_id'], 'own', $start, $end);
        if (!$ok) {
            $fail($message);
        }
        echo json_encode(['ok' => true, 'message' => $helper['user_name'] . ' booked on ' . ticketReference($row) . ' for ' . timezoneWhenFor($start, $end, $session_user_id), 'conflicts' => $conflicts]);
        exit;
    }

    $event = calendarEventRow($_POST['id'] ?? 0);
    if (!$event) {
        $fail('That event no longer exists.', 404);
    }
    if (intval($event['event_client_id']) && !hasClientAccess($event['event_client_id'])) {
        $fail('You do not have access to that client.', 403);
    }
    if (!calendarEventCan($event, 'edit')) {
        $fail(permissionRefusedText('module_client', 2, intval(lookupUserPermission('module_client'))), 403);
    }
    if (calendarEventRepeats($event)) {
        $fail('A repeating event is moved from Edit, so the whole series moves together.');
    }
    $event_id = intval($event['event_id']);

    if (!empty($_POST['all_day'])) {
        // FullCalendar's all-day end is exclusive; event_end is the last day covered
        $start = substr($start, 0, 10) . ' 00:00:00';
        $end_value = ticketScheduleValue($_POST['end'] ?? '');
        $end = $end_value !== '' ? date('Y-m-d 00:00:00', strtotime(substr($end_value, 0, 10) . ' -1 day')) : $start;
        if ($end < $start) {
            $end = $start;
        }
        $all_day = 1;
    } else {
        $end = ticketScheduleValue($_POST['end'] ?? '');
        if ($end === '' || $end <= $start) {
            // Keep its length - or an hour, coming off a whole day
            $length = $event['event_all_day'] ? 3600 : max(900, strtotime($event['event_end'] ?: $event['event_start']) - strtotime($event['event_start']));
            $end = date('Y-m-d H:i:s', strtotime($start) + $length);
        }
        $all_day = 0;
    }

    mysqli_query($mysqli, "UPDATE calendar_events SET event_start = '$start', event_end = '$end', event_all_day = $all_day, event_sequence = event_sequence + 1 WHERE event_id = $event_id");

    $event = calendarEventRow($event_id);
    $sent = !empty($_POST['notify']) ? calendarSendInvites($event, 'update', calendarInvitedAttendees($event_id)) : 0;

    logAudit("Calendar Event", "Edit", "$session_name moved the event " . escapeSql($event['event_title']) . " to " . escapeSql(calendarWhenText($event)), intval($event['event_client_id']), $event_id);

    echo json_encode(['ok' => true, 'message' => $event['event_title'] . ' moved to ' . timezoneEventWhenText($event, $event['event_start'], $event['event_end']) . ($sent ? " - the update was emailed to $sent " . ($sent === 1 ? 'person' : 'people') : '')]);
    exit;
}

/*
 * Dispatch (functions/dispatch.php, agent/js/dispatch.js) - JSON:
 *   GET  ?dispatch_queue=unassigned|unbooked|left_behind [&client_id &priority &q]  the queue and each tab's count
 *   GET  ?dispatch_items=1&from=Y-m-d&to=Y-m-d&agents=1,2   the board's bookings, events and holidays
 *   GET  ?dispatch_workload=1&agents=1,2&first_day=0-6      each agent's open tickets, SLAs and booked hours
 *   POST dispatch_book=1 ticket_id agent_id start minutes onsite tell_client   give it to the agent and book it
 *   POST dispatch_unbook=1 ticket_id                        take its booking off
 *   POST dispatch_assign=1 ticket_id agent_id               give it to the agent, not booked
 *   POST dispatch_event_move=1 event_id start end all_day from to   a one-off event to another time or agent
 *   POST dispatch_state=1 view hidden weekends              what this agent had on Dispatch
 *   GET  dispatch_contact_tickets=<ticket id>               its contact's other open tickets, for the Schedule window
 *   POST dispatch_merge=1 child_id parent_id comment move_replies   merge a duplicate there
 * Times come and go on the viewer's clock (functions/user_timezone.php). Looking takes
 * Support at View; changing anything but your own view takes Modify.
 */
if (isset($_GET['dispatch_queue']) || isset($_GET['dispatch_items']) || isset($_GET['dispatch_workload']) || isset($_GET['dispatch_contact_tickets'])
    || isset($_POST['dispatch_book']) || isset($_POST['dispatch_unbook']) || isset($_POST['dispatch_assign']) || isset($_POST['dispatch_event_move']) || isset($_POST['dispatch_state'])
    || isset($_POST['dispatch_merge'])) {

    header('Content-Type: application/json');
    $fail = function ($message, $code = 400) {
        http_response_code($code);
        echo json_encode(['error' => $message]);
        exit;
    };
    if (!dispatchCan()) {
        $fail('Dispatch takes Support in your role.', 403);
    }
    $agent_list = function ($value) {
        return array_filter(array_map('intval', explode(',', (string) $value)));
    };

    if (isset($_GET['dispatch_queue'])) {
        echo json_encode(dispatchQueue((string) $_GET['dispatch_queue'], $_GET));
        exit;
    }
    if (isset($_GET['dispatch_items'])) {
        $from = calendarIsDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d');
        $to = calendarIsDate($_GET['to'] ?? '') ? $_GET['to'] : $from;
        if ($to < $from || strtotime($to) - strtotime($from) > 86400 * 42) {
            $to = $from;
        }
        echo json_encode(dispatchItems($from, $to, $agent_list($_GET['agents'] ?? '')));
        exit;
    }
    if (isset($_GET['dispatch_workload'])) {
        echo json_encode(dispatchWorkload($agent_list($_GET['agents'] ?? ''), max(0, min(6, intval($_GET['first_day'] ?? 0)))));
        exit;
    }
    if (isset($_GET['dispatch_contact_tickets'])) {
        echo json_encode(dispatchContactTickets($_GET['dispatch_contact_tickets']));
        exit;
    }

    validateCSRFToken();
    if (isset($_POST['dispatch_state'])) {
        echo json_encode(['ok' => dispatchStateSave($_POST)]);
        exit;
    }
    if (!dispatchCanEdit()) {
        $fail('Booking and moving tickets takes Support at Modify in your role - you can look, not change.', 403);
    }
    // Picked on the viewer's own clock - as the company's clock reads it
    $_POST = timezoneMovePost($_POST);

    if (isset($_POST['dispatch_book'])) {
        [$ok, $message, $conflicts] = dispatchBook($_POST['ticket_id'] ?? 0, $_POST['agent_id'] ?? 0, (string) ($_POST['start'] ?? ''),
            $_POST['minutes'] ?? CALENDAR_TICKET_MINUTES, !empty($_POST['onsite']), !empty($_POST['tell_client']));
        if (!$ok) {
            $fail($message);
        }
        echo json_encode(['ok' => true, 'message' => $message, 'conflicts' => $conflicts]);
        exit;
    }
    if (isset($_POST['dispatch_unbook'])) {
        [$ok, $message] = dispatchUnbook($_POST['ticket_id'] ?? 0);
        $ok ? print(json_encode(['ok' => true, 'message' => $message])) : $fail($message);
        exit;
    }
    if (isset($_POST['dispatch_assign'])) {
        [$ok, $message] = dispatchAssign($_POST['ticket_id'] ?? 0, $_POST['agent_id'] ?? 0);
        $ok ? print(json_encode(['ok' => true, 'message' => $message])) : $fail($message);
        exit;
    }
    if (isset($_POST['dispatch_merge'])) {
        [$ok, $message] = dispatchMerge($_POST['child_id'] ?? 0, $_POST['parent_id'] ?? 0, (string) ($_POST['comment'] ?? ''), !empty($_POST['move_replies']));
        $ok ? print(json_encode(['ok' => true, 'message' => $message])) : $fail($message);
        exit;
    }
    if (isset($_POST['dispatch_event_move'])) {
        [$ok, $message] = dispatchEventMove($_POST['event_id'] ?? 0, (string) ($_POST['start'] ?? ''), (string) ($_POST['end'] ?? ''),
            !empty($_POST['all_day']), $_POST['from'] ?? 0, $_POST['to'] ?? 0);
        $ok ? print(json_encode(['ok' => true, 'message' => $message])) : $fail($message);
        exit;
    }
}

/*
 * The calendar's To schedule list: an agent's open tickets with no work booked
 * (most urgent first), to drag onto the calendar - in one client, or all.
 * user_id 0 is everyone's: the open tickets assigned to anyone.
 */
if (isset($_GET['calendar_unscheduled'])) {

    header('Content-Type: application/json');

    if (!calendarCanScheduleTickets()) {
        echo json_encode(['tickets' => []]);
        exit;
    }
    $user_id = intval($_GET['user_id'] ?? $session_user_id);
    $client_id = intval($_GET['client_id'] ?? 0);
    if ($client_id && !hasClientAccess($client_id)) {
        echo json_encode(['tickets' => []]);
        exit;
    }

    $sql = mysqli_query($mysqli, "SELECT tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_priority, ticket_onsite, ticket_client_id, " . ticketInternalColumnSql() . ", client_name, user_name
        FROM tickets
        LEFT JOIN clients ON client_id = ticket_client_id
        LEFT JOIN users ON user_id = ticket_assigned_to
        WHERE ticket_schedule IS NULL AND ticket_resolved_at IS NULL AND ticket_closed_at IS NULL AND ticket_archived_at IS NULL
        AND " . ($user_id ? "ticket_assigned_to = $user_id" : 'ticket_assigned_to > 0') . "
        " . ($client_id ? "AND " . ticketClientSql($client_id) : '') . "
        " . clientScopeSql('ticket_client_id') . "
        ORDER BY FIELD(ticket_priority, 'Urgent', 'High', 'Medium', 'Low'), ticket_created_at ASC
        LIMIT " . ($user_id ? 25 : 50));
    $tickets = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $tickets[] = [
            'id' => intval($row['ticket_id']),
            'reference' => ticketReference($row),
            'subject' => $row['ticket_subject'],
            'client' => ticketClientLabel($row),
            'priority' => $row['ticket_priority'],
            'onsite' => intval($row['ticket_onsite']),
            'agent' => (string) ($row['user_name'] ?? ''),
        ];
    }

    echo json_encode(['tickets' => $tickets]);
    exit;
}

/*
 * The calendar's Left behind list: open tickets booked on a day gone by
 * (calendarLeftBehindTickets()) - one agent's or everyone's, in one client or all.
 */
if (isset($_GET['calendar_left_behind'])) {

    header('Content-Type: application/json');

    $client_id = intval($_GET['client_id'] ?? 0);
    if (!calendarCanScheduleTickets() || ($client_id && !hasClientAccess($client_id))) {
        echo json_encode(['tickets' => []]);
        exit;
    }

    echo json_encode(['tickets' => calendarLeftBehindTickets($_GET['user_id'] ?? 0, $client_id)]);
    exit;
}

/*
 * What the calendar page shows - calendars, sources, whose, the view - kept to
 * the agent's account, so every device opens the same way.
 */
if (isset($_POST['calendar_state'])) {

    validateCSRFToken();

    header('Content-Type: application/json');
    $raw = (string) ($_POST['state'] ?? '');
    $state = strlen($raw) <= 8192 ? json_decode($raw, true) : null;
    if (!is_array($state)) {
        http_response_code(400);
        echo json_encode(['error' => 'That is not the calendar\'s settings.']);
        exit;
    }

    echo json_encode(['ok' => calendarUserStateSave($session_user_id, ($_POST['page'] ?? '') === 'client' ? 'client' : 'all', $state)]);
    exit;
}

/*
 * One agent's day - their scheduled tickets, the events they are on and the
 * appointments in their own calendar, when it is synced - for the ticket's
 * Schedule dialog, so a visit is not booked on top of another.
 * $_GET: date, user_id, ticket_id (the ticket being scheduled, left out).
 */
if (isset($_GET['calendar_day'])) {

    header('Content-Type: application/json');

    $date = calendarIsDate($_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');
    $user_id = intval($_GET['user_id'] ?? 0);
    $skip_ticket = 'ticket-' . intval($_GET['ticket_id'] ?? 0);
    if (!$user_id || lookupUserPermission('module_support') < 1) {
        echo json_encode(['items' => []]);
        exit;
    }

    // The viewer's day, and its times on their clock (functions/user_timezone.php)
    $from = timezoneFromView("$date 00:00:00");
    $to = timezoneFromView("$date 23:59:59");
    $opts = ['user_id' => $user_id];
    $items = timezoneItems(array_merge(
        calendarSourceItems('tickets', $from, $to, $opts),
        calendarEventItems(array_keys(calendarList()), $from, $to, $opts),
        calendarSyncBusyItems($from, $to, $opts)
    ));

    $day = [];
    foreach ($items as $item) {
        // The ticket being booked - the lead's booking, and the agents helping on it
        if ($item['id'] === $skip_ticket || strpos($item['id'], 'helper-' . intval($_GET['ticket_id'] ?? 0) . '-') === 0) {
            continue;
        }
        $all_day = !empty($item['allDay']);
        $day[] = [
            'start' => $all_day ? $date . ' 00:00:00' : $item['start'],
            'time' => $all_day ? 'All day' : date('g:i A', strtotime($item['start'])) . (!empty($item['end']) ? ' - ' . date('g:i A', strtotime($item['end'])) : ''),
            'title' => $item['title'],
            'kind' => $item['extendedProps']['kind'] ?? '',
            'color' => $item['color'] ?? '',
        ];
    }
    usort($day, function ($a, $b) {
        return strcmp($a['start'], $b['start']);
    });

    echo json_encode(['items' => $day]);
    exit;
}

/*
 * Reconcile (agent/reconcile.php, js/reconcile.js): tick or untick lines on
 * a statement being reconciled - POST reconciliation_id, lines[] (payment-12,
 * revenue-5, expense-9) and tick (1 or 0). Answers with where it stands now
 * (reconcileTotals()).
 */
if (isset($_POST['reconcile_tick'])) {

    validateCSRFToken();

    header('Content-Type: application/json');

    if (lookupUserPermission('module_financial') < 2) {
        http_response_code(403);
        echo json_encode(['error' => 'Reconciling takes write access to Financial.']);
        exit;
    }
    $reconciliation_id = intval($_POST['reconciliation_id'] ?? 0);
    $lines = array_slice(array_values(array_filter(array_map('strval', (array) ($_POST['lines'] ?? [])))), 0, 5000);
    $changed = reconcileTick($reconciliation_id, $lines, !empty($_POST['tick']), $error);
    if ($changed === null) {
        echo json_encode(['error' => $error]);
        exit;
    }
    $row = reconcileRow($reconciliation_id);
    echo json_encode(['changed' => $changed, 'totals' => reconcileTotals($row)]);
    exit;
}
