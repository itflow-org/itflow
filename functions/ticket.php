<?php

/*
 * Tickets - loading one, checking what it may link to, drawing it wherever
 * another page lists tickets, deleting it for good, and the recurring
 * schedules that raise them.
 *
 * A ticket belongs to a client (or to none, for internal work). What it
 * links to - its contact, asset and other assets, site, vendor and project -
 * must be that client's own; ticketClientOwnedId() is the one check, used by
 * the handlers, the API and the cron alike. The change functions for
 * priority, assignee, status and billing are in functions/ticket_fields.php.
 */

/** The built-in statuses (ticket_statuses rows 1-5) - the system sets New and Closed; Resolve sets Resolved. */
const TICKET_STATUS_NEW = 1;
const TICKET_STATUS_OPEN = 2;
const TICKET_STATUS_ON_HOLD = 3;
const TICKET_STATUS_RESOLVED = 4;
const TICKET_STATUS_CLOSED = 5;

/** How often a recurring ticket can run - what is stored, and how far one run is from the next. */
const RECURRING_TICKET_FREQUENCIES = [
    'Three Days' => ['days' => 3],
    'Weekly' => ['days' => 7],
    'Biweekly' => ['days' => 14],
    'Monthly' => ['months' => 1],
    'Quarterly' => ['months' => 3],
    'Biannually' => ['months' => 6],
    'Annually' => ['months' => 12],
];

/** May this agent do this with tickets? 1 is to see them, 2 to work them, 3 to delete them. */
function ticketCan($level) {
    return lookupUserPermission('module_support') >= $level;
}

/** One ticket by id, with its client, contact, status and agent - raw, or null. */
function ticketRow($ticket_id) {
    global $mysqli;
    $ticket_id = intval($ticket_id);
    if (!$ticket_id) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT tickets.*, client_name, contact_name, contact_email,
            ticket_status_name, ticket_status_color, user_name, user_avatar
        FROM tickets
        LEFT JOIN clients ON client_id = ticket_client_id
        LEFT JOIN contacts ON contact_id = ticket_contact_id
        LEFT JOIN ticket_statuses ON ticket_status_id = ticket_status
        LEFT JOIN users ON user_id = ticket_assigned_to
        WHERE ticket_id = $ticket_id LIMIT 1"));
    return $row ?: null;
}

/**
 * For post handlers: the ticket a request names, after the module and client
 * checks (a ticket with no client is internal work any agent may reach) - or
 * back with an error if it is gone. Sets the global $client_id.
 */
function ticketForRequest($ticket_id, $level) {
    global $client_id;
    enforceUserPermission('module_support', $level);
    $row = ticketRow($ticket_id);
    if (!$row) {
        flashAlert('That ticket no longer exists', 'error');
        redirect();
    }
    $client_id = intval($row['ticket_client_id']);
    if ($client_id) {
        enforceClientAccess();
    }
    return $row;
}

/**
 * For modals: the ticket a modal is opened for, after the module and client
 * checks - or the modal's error, and nothing more. $open_only refuses a
 * closed ticket. Sets the global $client_id.
 */
function ticketForModal($ticket_id, $level = 2, $open_only = false) {
    global $client_id;
    enforceUserPermission('module_support', $level);
    $row = ticketRow($ticket_id);
    if (!$row) {
        echo json_encode(['error' => 'That ticket no longer exists.']);
        exit;
    }
    $client_id = intval($row['ticket_client_id']);
    if ($client_id) {
        enforceClientAccess();
    }
    if ($open_only && !empty($row['ticket_closed_at'])) {
        echo json_encode(['error' => 'Ticket ' . ticketReference($row) . ' is closed.']);
        exit;
    }
    return $row;
}

/** For post handlers: the tickets a bulk action names (ticket_ids[]) that this agent may act on - [id => row]. */
function ticketsForBulk($level) {
    global $client_id;
    enforceUserPermission('module_support', $level);
    $rows = [];
    foreach (array_unique(array_map('intval', (array) ($_POST['ticket_ids'] ?? []))) as $ticket_id) {
        $row = ticketRow($ticket_id);
        if (!$row) {
            continue;
        }
        $client_id = intval($row['ticket_client_id']);
        if ($client_id) {
            enforceClientAccess();
        }
        $rows[$ticket_id] = $row;
    }
    return $rows;
}

/** Its reference - TCK-1234. */
function ticketReference($row) {
    return ($row['ticket_prefix'] ?? '') . intval($row['ticket_number'] ?? 0);
}

/** Is it still being worked - neither resolved nor closed? */
function ticketIsOpen($row) {
    return empty($row['ticket_resolved_at']) && empty($row['ticket_closed_at']);
}

/** Where the ticket page is - inside its client when it has one. */
function ticketUrl($ticket_id, $client_id = 0) {
    $client_id = intval($client_id);
    return 'ticket.php?' . ($client_id ? "client_id=$client_id&" : '') . 'ticket_id=' . intval($ticket_id);
}

/** A ticket wherever a page mentions one: its reference, then its subject, both opening the ticket. 'subject' => false for the reference alone. */
function ticketLink($row, $options = []) {
    $url = escapeHtml(ticketUrl($row['ticket_id'], $row['ticket_client_id'] ?? 0));
    $reference = escapeHtml(ticketReference($row));
    // Ticketing switched off (Admin > Settings > Modules) - named, with nothing to open
    if (!moduleOn('ticketing')) {
        $html = '<span class="font-monospace text-nowrap">' . $reference . '</span>';
        if (($options['subject'] ?? true) && isset($row['ticket_subject'])) {
            $html .= ' <span class="text-body-secondary">' . escapeHtml($row['ticket_subject']) . '</span>';
        }
        return $html;
    }
    $html = '<a class="font-monospace text-nowrap" href="' . $url . '">' . $reference . '</a>';
    if (($options['subject'] ?? true) && isset($row['ticket_subject'])) {
        $html .= ' <a class="' . (ticketIsOpen($row) ? 'text-body' : 'text-body-secondary') . '" href="' . $url . '">' . escapeHtml($row['ticket_subject']) . '</a>';
    }
    return $html;
}

/**
 * A record a ticket of this client may link to - its id when it is the
 * client's own, else 0. $kind is contact, asset, location or vendor; a
 * ticket with no client, or on your own company's client record, may only
 * link to our own vendors. $keep is the one the ticket has already, which
 * stays. Its project is ticketProjectId()'s.
 */
function ticketClientOwnedId($kind, $id, $client_id, $keep = 0) {
    $id = intval($id);
    $client_id = intval($client_id);
    if (!$id) {
        return 0;
    }
    if (!$client_id && $kind !== 'vendor') {
        return 0;
    }
    return assetClientOwnedId($kind, $id, $client_id, $keep);
}

/**
 * The project a ticket of this client may go on - its id when it exists and
 * is the client's own or internal (no client), else 0. A client's project
 * holds that client's tickets; an internal one holds any client's - work
 * across several clients, a rollout to all of them, say. $keep_id, the
 * project the ticket is on now, stays whatever it is, so saving a form
 * doesn't take a ticket off a project it was put on before.
 */
function ticketProjectId($id, $client_id, $keep_id = 0) {
    global $mysqli;
    $id = intval($id);
    if (!$id) {
        return 0;
    }
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT project_client_id FROM projects WHERE project_id = $id LIMIT 1"));
    if (!$row) {
        return 0;
    }
    return $id === intval($keep_id) || in_array(intval($row[0]), [0, intval($client_id)], true) ? $id : 0;
}

/** The client's own assets out of a list of ids, without the primary one - for "other assets". */
function ticketClientOwnedAssetIds($ids, $client_id, $primary_asset_id = 0) {
    global $mysqli;
    $ids = array_values(array_diff(array_unique(array_filter(array_map('intval', (array) $ids))), [intval($primary_asset_id)]));
    $client_id = intval($client_id);
    if (!$ids || !$client_id) {
        return [];
    }
    $owned = [];
    $sql = mysqli_query($mysqli, "SELECT asset_id FROM assets WHERE asset_client_id = $client_id AND asset_id IN (" . implode(',', $ids) . ")");
    while ($row = mysqli_fetch_row($sql)) {
        $owned[] = intval($row[0]);
    }
    return $owned;
}

/** Replace a ticket's other assets with these (already checked) ids. */
function ticketSetOtherAssets($ticket_id, array $asset_ids) {
    global $mysqli;
    $ticket_id = intval($ticket_id);
    mysqli_query($mysqli, "DELETE FROM ticket_assets WHERE ticket_id = $ticket_id");
    foreach ($asset_ids as $asset_id) {
        mysqli_query($mysqli, "INSERT IGNORE INTO ticket_assets SET ticket_id = $ticket_id, asset_id = " . intval($asset_id));
    }
}

/**
 * A ticket's (or recurring ticket's) assets from a form's one Assets field - pick one or many:
 * assets[], with an assets_form marker, as an empty multi-select posts nothing. Only the client's
 * own, in the order posted. The ticket keeps one as its main asset - listed first, and what fills
 * in the person and site: asset_main (the one it had, or the window was opened for) while it is
 * still picked, else the first. A form from before posts $main_field and additional_assets[].
 * Returns [main asset id or 0, [the others]], or null when the form has no assets.
 */
function ticketAssetsPosted($client_id, $main_field = 'asset_id') {
    if (isset($_POST['assets_form'])) {
        $posted = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['assets'] ?? [])))));
        $owned = ticketClientOwnedAssetIds($posted, $client_id);
        $ids = array_values(array_filter($posted, function ($id) use ($owned) { return in_array($id, $owned, true); }));
        $keep = intval($_POST['asset_main'] ?? 0);
        $main = in_array($keep, $ids, true) ? $keep : ($ids[0] ?? 0);
        return [$main, array_values(array_diff($ids, [$main]))];
    }
    if (!isset($_POST[$main_field])) {
        return null;
    }
    $main = ticketClientOwnedId('asset', $_POST[$main_field], $client_id);
    return [$main, ticketClientOwnedAssetIds($_POST['additional_assets'] ?? [], $client_id, $main)];
}

/**
 * The one Assets field of a window that edits a ticket's or recurring ticket's assets: the
 * client's assets - its archived ones only where picked - by name, with what it has ticked. It
 * posts assets[], the assets_form marker and its main one as asset_main, for ticketAssetsPosted().
 */
function ticketAssetsFieldHtml($client_id, $main_asset_id, array $other_ids) {
    global $mysqli;
    $client_id = intval($client_id);
    $main_asset_id = intval($main_asset_id);
    $picked = array_values(array_filter(array_merge([$main_asset_id], array_map('intval', $other_ids))));
    $sql = mysqli_query($mysqli, "SELECT asset_id, asset_name, asset_type, asset_make, asset_model, asset_archived_at, " . assetContactNamesSql() . " AS contact_name FROM assets
        WHERE asset_client_id = $client_id AND (asset_archived_at IS NULL OR asset_id IN (" . implode(',', array_merge([0], $picked)) . "))
        ORDER BY asset_name ASC");
    $options = '';
    while ($row = mysqli_fetch_assoc($sql)) {
        $id = intval($row['asset_id']);
        $description = implode(' - ', array_filter([trim($row['asset_make'] . ' ' . $row['asset_model']), (string) $row['contact_name']]));
        $options .= '<option value="' . $id . '"' . (in_array($id, $picked, true) ? ' selected' : '') . selectOptionAsset($row['asset_type'] ?? '', $description) . '>'
            . escapeHtml($row['asset_name']) . ($row['asset_archived_at'] ? ' (archived)' : '') . '</option>';
    }
    return '<label class="form-label">Assets</label>'
        . '<div class="input-group">'
        . '<span class="input-group-text"><i class="fas fa-fw fa-desktop"></i></span>'
        . '<select class="form-select select2" name="assets[]" data-placeholder="- Select assets -" multiple>' . $options . '</select>'
        . '</div>'
        . '<input type="hidden" name="assets_form" value="1">'
        . '<input type="hidden" name="asset_main" value="' . $main_asset_id . '">';
}

/** A ticket's assets besides its main one, by name. */
function ticketOtherAssetIds($ticket_id, $main_asset_id = 0) {
    global $mysqli;
    $ids = [];
    $sql = mysqli_query($mysqli, "SELECT ticket_assets.asset_id FROM ticket_assets JOIN assets ON assets.asset_id = ticket_assets.asset_id
        WHERE ticket_id = " . intval($ticket_id) . " AND ticket_assets.asset_id != " . intval($main_asset_id) . " ORDER BY asset_name ASC");
    while ($row = mysqli_fetch_row($sql)) {
        $ids[] = intval($row[0]);
    }
    return $ids;
}

/**
 * Save a ticket's assets - its main one and the others - and, given what it had ([main, [others]]),
 * note in its history which were added and taken off. Swapping which one is main notes nothing.
 * Returns the names [added, removed].
 */
function ticketAssetsSave($ticket_id, $main_asset_id, array $other_ids, array $before = null) {
    global $mysqli, $session_name;
    $ticket_id = intval($ticket_id);
    $main_asset_id = intval($main_asset_id);
    mysqli_query($mysqli, "UPDATE tickets SET ticket_asset_id = $main_asset_id WHERE ticket_id = $ticket_id");
    ticketSetOtherAssets($ticket_id, array_diff(array_map('intval', $other_ids), [$main_asset_id]));
    if ($before === null) {
        return [[], []];
    }
    $was = array_filter(array_merge([intval($before[0])], array_map('intval', $before[1])));
    $now = array_filter(array_merge([$main_asset_id], array_map('intval', $other_ids)));
    $names = function (array $ids) use ($mysqli) {
        if (!$ids) {
            return [];
        }
        return array_column(mysqli_fetch_all(mysqli_query($mysqli, "SELECT asset_name FROM assets WHERE asset_id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY asset_name ASC")), 0);
    };
    $added = $names(array_values(array_diff($now, $was)));
    $removed = $names(array_values(array_diff($was, $now)));
    $said = [];
    if ($added) {
        $said[] = 'added ' . (count($added) === 1 ? 'asset ' : 'assets ') . implode(', ', $added);
    }
    if ($removed) {
        $said[] = 'removed ' . (count($removed) === 1 ? 'asset ' : 'assets ') . implode(', ', $removed);
    }
    if ($said) {
        logTicketHistory($ticket_id, escapeSql(stripslashes((string) $session_name) . ' ' . implode(' and ', $said)));
    }
    return [$added, $removed];
}

/** An active agent's id, else 0 (unassigned). */
function ticketAgentId($user_id) {
    global $mysqli;
    $user_id = intval($user_id);
    if (!$user_id) {
        return 0;
    }
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_id = $user_id AND user_type = 1 AND user_status = 1 AND user_archived_at IS NULL LIMIT 1"));
    return $row ? $user_id : 0;
}

/** A ticket category's id, else 0 (not categorised). */
function ticketCategoryId($category_id) {
    global $mysqli;
    $category_id = intval($category_id);
    if (!$category_id) {
        return 0;
    }
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT category_id FROM categories WHERE category_id = $category_id AND category_type = 'Ticket' LIMIT 1"));
    return $row ? $category_id : 0;
}

/** A priority as posted, or Medium when it isn't one. */
function ticketPriority($priority) {
    return in_array($priority, TICKET_PRIORITIES, true) ? $priority : 'Medium';
}

/** A due date posted from a datetime-local field (with or without seconds) as SQL - quoted, or NULL. */
function ticketDueSql($input) {
    $input = trim((string) $input);
    if ($input === '') {
        return 'NULL';
    }
    foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
        $date = DateTime::createFromFormat("!$format", $input);
        if ($date && $date->format($format) === $input) {
            return "'" . $date->format('Y-m-d H:i:s') . "'";
        }
    }
    return 'NULL';
}

/** The CCs posted - valid email addresses only, each once, lower-cased. */
function ticketCcEmails($input) {
    $list = is_array($input) ? $input : preg_split('/[\s,;]+/', (string) $input);
    $emails = [];
    foreach ($list as $email) {
        $email = strtolower(trim((string) $email));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $emails[$email] = true;
        }
    }
    return array_keys($emails);
}

/**
 * ticketCcEmails() for the API, where an address that is wrong is said so rather than left out - the list, or null
 * with $bad the first entry that isn't an email address. $input is a list, or one string separated by commas,
 * semicolons or spaces.
 */
function ticketCcEmailsValid($input, &$bad = '') {
    $list = is_array($input) ? $input : preg_split('/[\s,;]+/', is_scalar($input) ? (string) $input : '');
    foreach ($list as $email) {
        if (!is_scalar($email) && $email !== null) {
            $bad = 'a list inside the list';
            return null;
        }
        $email = trim((string) $email);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $bad = $email;
            return null;
        }
    }
    return ticketCcEmails($list);
}

/*
 * Each ticket's CCs on its row, as ticket_ccs - their ticket_cc_id, ticket_cc_name, ticket_cc_email and ticket_cc_vendor
 * (1 for someone at the vendor, functions/ticket_vendor.php), as they were added. For the API's ticket read (api/v1/read_output.php).
 */
function ticketCcsApiAttach(array $rows) {
    global $mysqli;
    $ids = array_unique(array_filter(array_map('intval', array_column($rows, 'ticket_id'))));
    $ccs = [];
    if ($ids) {
        $sql = mysqli_query($mysqli, "SELECT ticket_cc_id, ticket_cc_name, ticket_cc_email, " . ticketCcVendorColumn() . ", ticket_cc_ticket_id FROM ticket_ccs
            WHERE ticket_cc_ticket_id IN (" . implode(',', $ids) . ") ORDER BY ticket_cc_id");
        while ($sql && ($cc = mysqli_fetch_assoc($sql))) {
            $ccs[intval($cc['ticket_cc_ticket_id'])][] = ['ticket_cc_id' => intval($cc['ticket_cc_id']), 'ticket_cc_name' => $cc['ticket_cc_name'], 'ticket_cc_email' => $cc['ticket_cc_email'],
                'ticket_cc_vendor' => intval($cc['ticket_cc_vendor'])];
        }
    }
    foreach ($rows as &$row) {
        $row['ticket_ccs'] = $ccs[intval($row['ticket_id'] ?? 0)] ?? [];
    }
    unset($row);
    return $rows;
}

/*
 * Add CCs a ticket doesn't have already - the ones added. Never one of ITFlow's own addresses (emailOwnAddresses()).
 * $vendor true adds them as vendor CCs, false as the client's; null - the usual - decides each by ticketCcVendorGuess(),
 * with $by_vendor when a vendor CC copied them in (functions/ticket_vendor.php).
 */
function ticketAddCcs($ticket_id, array $emails, $vendor = null, $by_vendor = false) {
    global $mysqli;
    $ticket_id = intval($ticket_id);
    $added = [];
    foreach ($emails as $email) {
        if (emailOwnAddress($email)) {
            continue;
        }
        $email_sql = escapeSql($email);
        if (mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM ticket_ccs WHERE ticket_cc_ticket_id = $ticket_id AND ticket_cc_email = '$email_sql' LIMIT 1"))) {
            continue;
        }
        // Named as the client's contact with that address, when there is one
        $contact = mysqli_fetch_row(mysqli_query($mysqli, "SELECT contact_name FROM contacts JOIN tickets ON ticket_client_id = contact_client_id AND ticket_client_id > 0
            WHERE ticket_id = $ticket_id AND contact_email = '$email_sql' AND contact_archived_at IS NULL LIMIT 1"));
        $is_vendor = $vendor === null ? ticketCcVendorGuess($ticket_id, $email, $by_vendor) : (bool) $vendor;
        mysqli_query($mysqli, "INSERT INTO ticket_ccs SET ticket_cc_email = '$email_sql', ticket_cc_name = '" . escapeSql($contact[0] ?? '') . "'"
            . ($is_vendor && ticketVendorCcsReady() ? ', ticket_cc_vendor = 1' : '') . ", ticket_cc_ticket_id = $ticket_id");
        $added[] = $email;
    }
    return $added;
}

/**
 * Delete a ticket and everything that is only its: replies, views, CCs,
 * attachments (and their files), tasks and their approvals, history and SLA
 * history. Its other-asset links go with it (ON DELETE CASCADE).
 */
function ticketDeleteForGood($ticket_id) {
    global $mysqli;
    $ticket_id = intval($ticket_id);
    if (!$ticket_id) {
        return;
    }
    mysqli_query($mysqli, "DELETE FROM task_approvals WHERE approval_task_id IN (SELECT task_id FROM tasks WHERE task_ticket_id = $ticket_id)");
    mysqli_query($mysqli, "DELETE FROM tasks WHERE task_ticket_id = $ticket_id");
    // The strangers' emails kept with its notes (functions/ticket_stranger.php)
    ticketStrangerForget($ticket_id);
    mysqli_query($mysqli, "DELETE FROM ticket_replies WHERE ticket_reply_ticket_id = $ticket_id");
    mysqli_query($mysqli, "DELETE FROM ticket_views WHERE view_ticket_id = $ticket_id");
    mysqli_query($mysqli, "DELETE FROM ticket_ccs WHERE ticket_cc_ticket_id = $ticket_id");
    mysqli_query($mysqli, "DELETE FROM ticket_attachments WHERE ticket_attachment_ticket_id = $ticket_id");
    mysqli_query($mysqli, "DELETE FROM ticket_history WHERE ticket_history_ticket_id = $ticket_id");
    mysqli_query($mysqli, "DELETE FROM sla_history WHERE sla_history_ticket_id = $ticket_id");
    // The prepaid hours it drew go back to their contracts
    if (function_exists('contractHoursReady') && contractHoursReady()) {
        mysqli_query($mysqli, "DELETE FROM contract_block_uses WHERE contract_block_use_ticket_id = $ticket_id");
    }
    mysqli_query($mysqli, "DELETE FROM tickets WHERE ticket_id = $ticket_id");
    // The driving for it still happened - the trips stay, without the ticket
    mysqli_query($mysqli, "UPDATE trips SET trip_ticket_id = 0 WHERE trip_ticket_id = $ticket_id");
    removeDirectory(__DIR__ . "/../uploads/tickets/$ticket_id");
}

/* ------------------------------------------------------------ Emails about a ticket */

/*
 * Who ticket emails come from - the ticket mailbox (Admin > Mail). $agent_name (raw): an email with an agent's own words
 * in it - their reply, resolving with a note, "your ticket is with" - comes from them by name, at the same address:
 * "Tess Tech | PittPC Support" (ticketEmailFromName()). The client sees who wrote, and their reply still reaches the
 * mailbox. ITFlow's automatic emails, and those to agents, keep the mailbox's own name.
 */
function ticketEmailFrom($agent_name = '') {
    $from = emailFrom('ticket');
    $from['name'] = ticketEmailFromName($agent_name, $from['name']);
    return $from;
}

/*
 * The From name of an email an agent wrote - "Tess Tech | PittPC Support": their name and the mailbox's, or their name
 * alone when the mailbox has none or it is the same. Without an agent, the mailbox's name as it is. Line breaks, quotes
 * and angle brackets are taken out, an old install's &amp; read as &, and it is cut to the 255 characters the mail
 * queue keeps.
 */
function ticketEmailFromName($agent_name, $mailbox_name) {
    $clean = function ($name) {
        $name = html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(["\r", "\n", "\t", '<', '>', '"'], ' ', $name)));
    };
    $agent = mb_substr($clean($agent_name), 0, 100);
    if ($agent === '') {
        return (string) $mailbox_name;
    }
    $mailbox = $clean($mailbox_name);
    return mb_substr($mailbox !== '' && mb_strtolower($mailbox) !== mb_strtolower($agent) ? "$agent | $mailbox" : $agent, 0, 255);
}

/** The agent who wrote $reply_id - their name, raw - when it is a public reply by an agent, else ''. */
function ticketReplyAgentName($reply_id) {
    global $mysqli;
    $reply_id = intval($reply_id);
    if (!$reply_id) {
        return '';
    }
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_name FROM ticket_replies JOIN users ON user_id = ticket_reply_by AND user_type = 1
        WHERE ticket_reply_id = $reply_id AND ticket_reply_type = 'Public' LIMIT 1"));
    return $row ? (string) $row[0] : '';
}

/** Where a contact or CC opens a ticket - its guest link, no sign-in needed, or the portal when it has none. */
function ticketEmailUrl(array $row) {
    global $config_base_url;
    $ticket_id = intval($row['ticket_id']);
    return !empty($row['ticket_url_key'])
        ? "https://$config_base_url/guest/guest_view_ticket.php?ticket_id=$ticket_id&url_key=" . rawurlencode((string) $row['ticket_url_key'])
        : "https://$config_base_url/client/ticket.php?id=$ticket_id";
}

/*
 * A ticket opened by its guest link - ticketRow() when $url_key is the
 * ticket's key exactly, else null. The key is all the guest pages have to go
 * on, so it is compared here, whole and case for case: MySQL's = would let
 * another case or trailing spaces match.
 */
function ticketByGuestKey($ticket_id, $url_key, &$expired = null) {
    $expired = false;
    $row = ticketRow($ticket_id);
    $key = (string) ($row['ticket_url_key'] ?? '');
    if (!$row || $key === '' || !is_string($url_key) || !hash_equals($key, $url_key)) {
        return null;
    }
    // Closed long enough ago, the link has stopped working (functions/guest_link.php) - $expired says so
    if (guestLinkExpired('ticket', $row['ticket_id'])) {
        $expired = true;
        return null;
    }
    return $row;
}

/**
 * New guest links for a ticket, so the ones already emailed stop working - its
 * own (ticket_url_key) and its tasks' client approvals. When it moves to
 * another client: the old client's contacts have those links.
 */
function ticketNewGuestKeys($ticket_id) {
    global $mysqli;
    $ticket_id = intval($ticket_id);
    mysqli_query($mysqli, "UPDATE tickets SET ticket_url_key = '" . randomString(32) . "' WHERE ticket_id = $ticket_id");
    $sql = mysqli_query($mysqli, "SELECT approval_id FROM task_approvals JOIN tasks ON task_id = approval_task_id WHERE task_ticket_id = $ticket_id AND approval_scope = 'client'");
    while ($row = mysqli_fetch_row($sql)) {
        mysqli_query($mysqli, "UPDATE task_approvals SET approval_url_key = '" . randomString(32) . "' WHERE approval_id = " . intval($row[0]));
    }
}

/**
 * Close a merged ticket into another one - notes on both, its tags onto the
 * other, replies moved when asked. From the ticket's Merge (agent/post/ticket.php)
 * and Dispatch's Schedule window (dispatchMerge()). $comment SQL-safe.
 */
function ticketMergeInto($child, $parent, $comment, $move_replies = false) {
    global $mysqli, $session_name, $session_user_id;
    $ticket_id = intval($child['ticket_id']);
    $parent_id = intval($parent['ticket_id']);
    $child_reference = escapeSql(ticketReference($child));
    $parent_reference = escapeSql(ticketReference($parent));
    $child_subject = escapeSql($child['ticket_subject']);
    $child_details = mysqli_real_escape_string($mysqli, (string) $child['ticket_details']);
    $parent_url = escapeSql(ticketUrl($parent_id, $parent['ticket_client_id']));

    $request_attachments = [];
    if ($move_replies) {
        // The replies' attachments go with them - rows and files (uploads/tickets/<ticket id>/) - or
        // they would be left on a ticket the replies are no longer on. So do the files attached to the
        // request, with the note below that carries it across - its pictures are copied with its text
        $sql_attachments = mysqli_query($mysqli, "SELECT ticket_attachment_id, ticket_attachment_reference_name, ticket_attachment_reply_id FROM ticket_attachments
            LEFT JOIN ticket_replies ON ticket_reply_id = ticket_attachment_reply_id AND ticket_reply_ticket_id = $ticket_id
            WHERE ticket_attachment_ticket_id = $ticket_id AND (ticket_reply_id IS NOT NULL OR (ticket_attachment_reply_id IS NULL AND ticket_attachment_inline = 0))");
        if (mysqli_num_rows($sql_attachments)) {
            $from_dir = dirname(__DIR__) . "/uploads/tickets/$ticket_id/";
            $to_dir = dirname(__DIR__) . "/uploads/tickets/$parent_id/";
            mkdirMissing(dirname(__DIR__) . "/uploads/tickets/");
            mkdirMissing($to_dir);
            while ($attachment = mysqli_fetch_assoc($sql_attachments)) {
                $attachment_id = intval($attachment['ticket_attachment_id']);
                $from_name = basename((string) $attachment['ticket_attachment_reference_name']);
                // Never over a file already there - it gets a new name
                $to_name = file_exists($to_dir . $from_name) ? randomString(32) . '.' . strtolower(pathinfo($from_name, PATHINFO_EXTENSION)) : $from_name;
                if ($from_name !== '' && is_file($from_dir . $from_name)) {
                    rename($from_dir . $from_name, $to_dir . $to_name);
                }
                $to_name_sql = escapeSql($to_name);
                mysqli_query($mysqli, "UPDATE ticket_attachments SET ticket_attachment_ticket_id = $parent_id, ticket_attachment_reference_name = '$to_name_sql' WHERE ticket_attachment_id = $attachment_id");
                if ($attachment['ticket_attachment_reply_id'] === null) {
                    $request_attachments[] = $attachment_id;
                }
            }
        }
        mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_ticket_id = $parent_id WHERE ticket_reply_ticket_id = $ticket_id");
        // The work goes over, and the driving and the parts for it with it
        mysqli_query($mysqli, "UPDATE trips SET trip_ticket_id = $parent_id WHERE trip_ticket_id = $ticket_id");
        if (ticketPartsReady()) {
            mysqli_query($mysqli, "UPDATE ticket_parts SET ticket_part_ticket_id = $parent_id WHERE ticket_part_ticket_id = $ticket_id");
        }
    }
    // Booked, it's booked no more - its agent and the client are sent the cancellation
    $booked = ticketRow($ticket_id);
    if ($booked && !empty($booked['ticket_schedule'])) {
        ticketCancelSchedule($booked);
    }
    if (empty($child['ticket_first_response_at'])) {
        setTicketFirstResponse($ticket_id);
    }
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket $child_reference merged into <a href=\"$parent_url\">$parent_reference</a>. Comment: $comment', ticket_reply_time_worked = '00:00:00', ticket_reply_type = 'Internal', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");
    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . TICKET_STATUS_CLOSED . ", ticket_resolved_at = COALESCE(ticket_resolved_at, NOW()), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id");
    syncTicketSlaClock($ticket_id);
    setTicketResolutionSlaMet($ticket_id);

    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket $child_reference was merged into this ticket with comment: $comment.<br><br><b>$child_subject</b><br>$child_details', ticket_reply_time_worked = '00:00:00', ticket_reply_type = 'Internal', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $parent_id");
    $request_note_id = mysqli_insert_id($mysqli);
    // The merged ticket's pictures copied with its details, so they stay with this one (functions/ticket_pictures.php)
    ticketPicturesSaveReply($request_note_id, ['adopt' => 'any']);
    if ($request_attachments) {
        mysqli_query($mysqli, "UPDATE ticket_attachments SET ticket_attachment_reply_id = $request_note_id WHERE ticket_attachment_id IN (" . implode(',', $request_attachments) . ")");
    }
    mysqli_query($mysqli, "UPDATE tickets SET ticket_updated_at = NOW() WHERE ticket_id = $parent_id");

    // Its tags go with it - not archived ones, which aren't put on more tickets
    mysqli_query($mysqli, "INSERT IGNORE INTO ticket_tags (ticket_id, tag_id)
        SELECT $parent_id, ticket_tags.tag_id FROM ticket_tags JOIN tags ON tags.tag_id = ticket_tags.tag_id
        WHERE ticket_tags.ticket_id = $ticket_id AND tags.tag_archived_at IS NULL");

    // So do its related tickets (functions/ticket_link.php)
    ticketLinkCarry($ticket_id, $parent_id);

    // And the people and documentation linked to it - the parent's client's own, and Knowledge Base articles
    if (ticketLinkedReady()) {
        foreach (array_merge(ticketPeopleReady() ? ['contact' => 'ticket_contacts'] : [], ['document' => 'ticket_documents', 'file' => 'ticket_files', 'credential' => 'ticket_credentials']) as $type => $table) {
            $entity = LINK_ENTITIES[$type];
            mysqli_query($mysqli, "INSERT IGNORE INTO $table (ticket_id, {$entity['id']})
                SELECT $parent_id, l.{$entity['id']} FROM $table l
                JOIN {$entity['table']} t ON t.{$entity['id']} = l.{$entity['id']}
                JOIN tickets p ON p.ticket_id = $parent_id AND p.ticket_client_id = t.{$entity['client']}
                WHERE l.ticket_id = $ticket_id");
        }
        mysqli_query($mysqli, "INSERT IGNORE INTO ticket_kb_articles (ticket_id, kb_article_id) SELECT $parent_id, kb_article_id FROM ticket_kb_articles WHERE ticket_id = $ticket_id");
    }

    // And its email conversation - a reply to one of its emails lands on the ticket it was merged into (functions/ticket_mail_thread.php)
    if (ticketMailThreadReady()) {
        mysqli_query($mysqli, "UPDATE IGNORE ticket_mail_threads SET mail_thread_ticket_id = $parent_id WHERE mail_thread_ticket_id = $ticket_id");
    }

    logTicketHistory($ticket_id, "$session_name merged this ticket into $parent_reference and closed it");
    logTicketHistory($parent_id, "$session_name merged $child_reference into this ticket");
    logAudit("Ticket", "Merge", "$session_name merged ticket $child_reference into $parent_reference", intval($child['ticket_client_id']), $ticket_id);
    triggerCustomAction('ticket_merge', $ticket_id);
}

/** The guest ticket page's address, from a page in guest/. */
function ticketGuestPath(array $row) {
    return 'guest_view_ticket.php?ticket_id=' . intval($row['ticket_id']) . '&url_key=' . rawurlencode((string) $row['ticket_url_key']);
}

/** The foot's contact line on a ticket email - the company's phone and the support address. Another office's is officeTicketFoot(). */
function ticketEmailContactLine() {
    $company = billingCompany();
    return implode('  ·  ', array_filter([$company['phone_display'] ?? '', ticketEmailFrom()['email'], $company['company_website'] ?? '']));
}

/*
 * What a new ticket's SLA promises the client - ['summary' => rows to add,
 * 'callout' => a paragraph]: when they will hear back, and for an Urgent or
 * High one, to phone instead of waiting. Nothing when no SLA with a response
 * target applies. Call it after applyTicketSla(), which sets the due time.
 */
function ticketEmailSla($ticket_id) {
    global $mysqli;
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_priority, ticket_response_due_at, sla_response_minutes
        FROM tickets LEFT JOIN slas ON ticket_sla_id = sla_id WHERE ticket_id = " . intval($ticket_id) . " LIMIT 1"));
    if (!$row || empty($row['ticket_response_due_at']) || intval($row['sla_response_minutes']) <= 0) {
        return ['summary' => [], 'callout' => ''];
    }
    $phone = billingCompany()['phone_display'] ?? '';
    $callout = '';
    if ($phone !== '' && $row['ticket_priority'] === 'Urgent') {
        $callout = "This ticket is marked Urgent. If it is stopping work right now, call us on $phone rather than waiting for a reply.";
    } elseif ($phone !== '' && $row['ticket_priority'] === 'High') {
        $callout = "This ticket is marked High priority. If it is holding up your business, calling us on $phone gets you the fastest answer.";
    }
    return [
        'summary' => ['We will respond' => 'within ' . formatSlaMinutes(intval($row['sla_response_minutes'])) . ', by ' . date('D, M j, g:i A', strtotime($row['ticket_response_due_at']))],
        'callout' => $callout,
    ];
}

/*
 * The conversation on a ticket, for the end of an email about it
 * (emailHtml()'s history): its public replies newest first, and at the end
 * the request it was opened with - each a short plain-text excerpt
 * (ticketEmailExcerpt()), so a pasted screenshot or a long signature can't
 * swell the email. Never an internal note, nor the lines the portal writes
 * when a contact resolves, reopens or closes. $opts:
 *   label    the heading - Earlier on this ticket
 *   skip     the HTML of the reply the email itself shows - it, and anything newer, is left out
 *   replies  false for the request alone
 *   request  false leaves the request out, when the email shows it already
 *   limit    how many replies at most (4) - the rest are counted, before the request
 *   internal true for an email to agents only - internal notes too, the ones to and from the vendor among them,
 *            each saying which it is
 * [] when there is nothing earlier to show.
 */
function ticketEmailHistory(array $row, array $opts = []) {
    global $mysqli;
    $ticket_id = intval($row['ticket_id']);
    $limit = max(0, intval($opts['limit'] ?? 4));
    $company_name = (string) (billingCompany()['company_name'] ?? '');
    $items = [];
    $left_out = 0;
    if ($opts['replies'] ?? true) {
        $internal = !empty($opts['internal']);
        $sql = mysqli_query($mysqli, "SELECT ticket_reply, ticket_reply_type, ticket_reply_created_at, " . ticketReplyAuthorSql() . ", user_name, " . ticketReplyVendorColumn() . " FROM ticket_replies
            LEFT JOIN users ON ticket_reply_type != 'Client' AND user_id = ticket_reply_by
            LEFT JOIN contacts ON ticket_reply_type = 'Client' AND contact_id = ticket_reply_by
            WHERE ticket_reply_ticket_id = $ticket_id AND ticket_reply_archived_at IS NULL AND ticket_reply_type IN ('Public', 'Client'" . ($internal ? ", 'Internal'" : '') . ")
            ORDER BY ticket_reply_id DESC");
        $replies = mysqli_fetch_all($sql, MYSQLI_ASSOC);
        // Only what came before the reply the email shows - that one is the newest, but for a preview's sample
        $skip = (string) ($opts['skip'] ?? '');
        if ($skip !== '') {
            foreach ($replies as $i => $reply) {
                if ((string) $reply['ticket_reply'] === $skip) {
                    $replies = array_slice($replies, $i + 1);
                    break;
                }
            }
        }
        foreach ($replies as $reply) {
            $text = ticketEmailExcerpt($reply['ticket_reply']);
            $client = $reply['ticket_reply_type'] === 'Client';
            if ($text === '' || ($client && preg_match('/^Ticket (resolved|reopened|closed) by .{1,200}\.$/', $text))) {
                continue;
            }
            if (count($items) >= $limit) {
                $left_out++;
                continue;
            }
            // An internal note that came by email - someone at the vendor, or a stranger - is theirs, not ours
            $theirs = $client || ($reply['ticket_reply_type'] === 'Internal' && (string) $reply['user_name'] === '' && (string) $reply['contact_name'] !== '');
            $items[] = [
                'by' => $theirs ? ((string) $reply['contact_name'] ?: 'Client') : ((string) $reply['user_name'] ?: $company_name),
                'org' => $theirs ? '' : $company_name,
                'action' => $reply['ticket_reply_type'] === 'Internal' ? (!empty($reply['ticket_reply_vendor']) ? ($theirs ? 'from the vendor' : 'to the vendor') : 'internal note') : '',
                'when' => date('D, M j, g:i A', strtotime($reply['ticket_reply_created_at'])),
                'text' => $text,
                'client' => $theirs,
            ];
        }
    }
    if (!($opts['request'] ?? true) && $left_out) {
        $items[] = ['gap' => $left_out];
    } elseif ($opts['request'] ?? true) {
        $text = ticketEmailExcerpt($row['ticket_details'] ?? '');
        if ($text !== '') {
            if ($left_out) {
                $items[] = ['gap' => $left_out];
            }
            $asked_by = trim((string) ($row['contact_name'] ?? ''));
            $items[] = [
                'by' => $asked_by !== '' ? $asked_by : 'The request',
                'action' => $asked_by !== '' ? 'the request' : '',
                'when' => date('D, M j, g:i A', strtotime($row['ticket_created_at'])),
                'text' => $text,
                'client' => true,
            ];
        }
    }
    return $items ? ['label' => (string) ($opts['label'] ?? 'Earlier on this ticket'), 'items' => $items] : [];
}

/** A ticket message as a short plain-text excerpt - without the "Email from: ... :-" line the email parser puts on what it saves. */
function ticketEmailExcerpt($html, $limit = 700) {
    $html = preg_replace('#^\s*<i>\s*Email from:.*?</i>(\s*<br\s*/?>)*#is', '', (string) $html);
    return emailPlainText($html, $limit);
}

/*
 * What an email about a ticket says - emailHtml()'s fields (functions/email.php),
 * all but who it is to and why they get it, which ticketMailSend() adds for
 * each. $row is ticketRow(). $kind and its $opts:
 *   created   it was opened - how: agent (the default), email (the reply to an emailed one) or scheduled;
 *             stranger (email): to someone who isn't a contact - without its subject or the ticket's link
 *   reply     an agent's reply - message (its HTML), by (who wrote it)
 *   client_reply  a client's reply, passed on to the people following the ticket who didn't have
 *             it (ticketMailRelayClientReply()) - message (its HTML), by (who wrote it), skip (the
 *             reply as saved, left out of the earlier messages)
 *   resolved  marked resolved, pending closure - message (the agent's note, HTML, or ''), by,
 *             no_response (true: the message is the email - Resolve - no response)
 *   closed    closed - asking how we did
 *   cc        they were added as a CC - by (who added them)
 *   assigned  an agent picked it up - message (the "ticket assigned" words, HTML), agent (who has it, or '')
 *   scheduled the work was booked - when (words), where (the site's address), or cancelled: true
 */
function ticketEmailContent(array $row, $kind, array $opts = []) {
    global $config_ticket_autoclose_hours;
    $reference = ticketReference($row);
    $subject = (string) $row['ticket_subject'];
    $url = ticketEmailUrl($row);
    $company_name = (string) (billingCompany()['company_name'] ?? '');
    $by = trim((string) ($opts['by'] ?? '')) !== '' ? trim((string) $opts['by']) : $company_name;
    $summary = ['Ticket' => $reference, 'Subject' => $subject, 'Status' => (string) ($row['ticket_status_name'] ?? '')];
    $email = [
        'marker' => true,
        'preview' => "$reference - $subject",
        'tone' => 'primary',
        'contact' => ticketEmailContactLine(),
        'office' => officeTicketFoot($row),
        'button' => ['label' => 'View the ticket', 'url' => $url],
    ];

    if ($kind === 'created') {
        $how = (string) ($opts['how'] ?? 'agent');
        $sla = ticketEmailSla($row['ticket_id']);
        $email['kind'] = 'New ticket';
        if ($how === 'email') {
            $email['title'] = 'We have your email';
            $email['intro'] = ["Thank you - it is ticket $reference now, and we will reply to you here. To add anything, just reply to this email."];
            // Never their own words back: the sender of an email can be forged, and an echo would carry whatever it said to them.
            // To someone who isn't a contact (stranger) not even its subject, nor the link to the ticket, which shows the lot
            if (!empty($opts['stranger'])) {
                unset($summary['Subject'], $email['button']);
            }
        } else {
            $email['title'] = $how === 'scheduled' ? 'A scheduled ticket was opened for you' : 'We have opened a ticket for you';
            $email['intro'] = [($how === 'scheduled' ? "Ticket $reference was opened for you, as scheduled." : "We have opened ticket $reference for you.")
                . " We will keep you posted here - to add anything, just reply to this email."];
            $email['message'] = ['html' => (string) $row['ticket_details'], 'label' => 'Details'];
        }
        $email['summary'] = $summary + ['Priority' => (string) $row['ticket_priority']] + $sla['summary'];
        $email['callout'] = $sla['callout'];
        if (isset($email['button'])) {
            $email['button']['label'] = 'View your ticket';
        }
    } elseif ($kind === 'reply') {
        $email['kind'] = 'Ticket update';
        $email['title'] = $subject;
        $email['intro'] = ["There is a new reply on your ticket $reference."];
        $email['message'] = ['html' => (string) ($opts['message'] ?? ''), 'label' => "$by replied"];
        $email['summary'] = $summary;
        $email['after'] = ['To answer, just reply to this email.'];
        $email['history'] = ticketEmailHistory($row, ['skip' => (string) ($opts['message'] ?? '')]);
    } elseif ($kind === 'vendor') {
        // To someone at the vendor (functions/ticket_vendor.php) - the agent's words and the ticket's number and subject,
        // nothing of the client's: no link that opens the ticket, no conversation, and not its status
        unset($email['button'], $email['office']);
        $email['kind'] = 'Ticket update';
        $email['title'] = $subject;
        $email['intro'] = ["$by wrote about ticket $reference."];
        $email['message'] = ['html' => (string) ($opts['message'] ?? ''), 'label' => "$by wrote"];
        $email['summary'] = ['Ticket' => $reference, 'Subject' => $subject];
        $email['after'] = ['To answer, just reply to this email - keep the ticket number in the subject.'];
    } elseif ($kind === 'client_reply') {
        $email['kind'] = 'Ticket update';
        $email['title'] = $subject;
        $email['intro'] = ["$by replied on ticket $reference."];
        $email['message'] = ['html' => (string) ($opts['message'] ?? ''), 'label' => "$by wrote"];
        $email['summary'] = $summary;
        $email['after'] = ['To answer, just reply to this email.'];
        $email['history'] = ticketEmailHistory($row, ['skip' => (string) ($opts['skip'] ?? $opts['message'] ?? '')]);
    } elseif ($kind === 'resolved') {
        $hours = intval($config_ticket_autoclose_hours);
        $closes = $hours > 0 ? ' - it closes by itself after ' . ($hours % 24 === 0 ? ($hours / 24) . ' day' . ($hours === 24 ? '' : 's') : "$hours hours") : '';
        $email['kind'] = 'Resolved';
        $email['tone'] = 'success';
        $email['title'] = 'Your ticket is resolved';
        $email['intro'] = ["We have marked ticket $reference resolved.", "If that sorts it, there is nothing more to do$closes. If not, reply to this email or reopen it and tell us what is still wrong."];
        $email['message'] = ['html' => (string) ($opts['message'] ?? ''), 'label' => "$by wrote"];
        $email['summary'] = $summary;
        $email['button']['label'] = 'View or reopen it';
        // Resolved from the button or the board there is no note - the conversation says what was done
        $email['history'] = ticketEmailHistory($row, ['skip' => (string) ($opts['message'] ?? ''),
            'label' => emailPlainText($opts['message'] ?? '') !== '' ? 'Earlier on this ticket' : 'The conversation']);
        // Resolve - no response: the agent's message is the email, in place of its usual words - with what came before it
        // under it, for a client who may not remember what the ticket was about
        if (!empty($opts['no_response'])) {
            $email['intro'] = [];
            $email['content'] = (string) ($opts['message'] ?? '');
            unset($email['message']);
        }
    } elseif ($kind === 'closed') {
        $email['marker'] = false;
        $email['kind'] = 'Closed';
        $email['tone'] = 'secondary';
        $email['title'] = 'Your ticket is closed';
        $email['intro'] = ["Ticket $reference is closed. We hope it was sorted the way you wanted."];
        $email['summary'] = $summary;
        $email['button']['label'] = 'Tell us how we did';
        $email['after'] = ['Need more help with this? Raise a new ticket - a reply to this email isn\'t acted on, as the ticket is closed.'];
        $email['history'] = ticketEmailHistory($row, ['limit' => 3, 'label' => 'The conversation']);
    } elseif ($kind === 'scheduled') {
        $cancelled = !empty($opts['cancelled']);
        $email['kind'] = $cancelled ? 'Visit cancelled' : 'Work booked';
        $email['tone'] = $cancelled ? 'secondary' : 'primary';
        $email['title'] = $cancelled ? 'The booked work is cancelled' : 'Your ticket is booked in';
        $email['intro'] = [$cancelled
            ? "The work booked on ticket $reference is cancelled - the calendar file with this email takes it out of your calendar. We will be in touch to book it again."
            : "We have booked the work on ticket $reference for " . $opts['when'] . ". The calendar file with this email adds it to your calendar."];
        $email['summary'] = $summary + ($cancelled ? [] : ['When' => (string) $opts['when'], 'Where' => !empty($row['ticket_onsite']) ? (trim((string) ($opts['where'] ?? '')) !== '' ? (string) $opts['where'] : 'Onsite') : 'Remote']);
        $email['history'] = $cancelled ? [] : ticketEmailHistory($row, ['limit' => 2, 'label' => 'What it is about']);
    } elseif ($kind === 'assigned') {
        $agent = trim((string) ($opts['agent'] ?? ''));
        $email['kind'] = $agent !== '' ? 'Ticket assigned' : 'Ticket update';
        $email['title'] = $agent !== '' ? "Your ticket is with $agent" : 'Your ticket has been picked up';
        $email['content'] = (string) ($opts['message'] ?? '');
        $email['summary'] = $summary + ($agent !== '' ? ['Assigned to' => $agent] : []);
        $email['history'] = ticketEmailHistory($row, ['limit' => 2, 'label' => 'What it is about', 'skip' => $email['content']]);
    } elseif ($kind === 'cc') {
        $email['kind'] = 'Copied in';
        $email['title'] = 'You were added to a ticket';
        $email['intro'] = ["$by added you to ticket $reference" . (!empty($row['client_name']) ? ' for ' . $row['client_name'] : '') . ", so you will get its updates. To add anything, just reply to this email."];
        $email['message'] = ['html' => (string) $row['ticket_details'], 'label' => 'Details'];
        $email['summary'] = $summary;
        $email['history'] = ticketEmailHistory($row, ['request' => false, 'label' => 'Replies so far']);
    }

    // Your own wording for it, where you changed it (functions/email_template.php) - to someone who isn't a contact, never
    // their subject; Resolve - no response's message is its opening
    $template = [
        'created' => ['agent' => 'ticket_created', 'email' => 'ticket_created_email', 'scheduled' => 'ticket_created_scheduled'][(string) ($opts['how'] ?? 'agent')] ?? '',
        'reply' => 'ticket_reply', 'client_reply' => 'ticket_client_reply', 'resolved' => 'ticket_resolved', 'closed' => 'ticket_closed', 'cc' => 'ticket_cc',
        'scheduled' => !empty($opts['cancelled']) ? 'ticket_schedule_cancelled' : 'ticket_scheduled',
    ][$kind] ?? '';
    if ($template !== '' && emailTemplateReady()) {
        $hours = intval($config_ticket_autoclose_hours);
        $stranger = $kind === 'created' && !empty($opts['stranger']);
        $values = emailTemplateValues($stranger ? ['ticket_subject' => ''] + $row : $row, [
            'By' => $by,
            'Closes After' => $hours > 0 ? ($hours % 24 === 0 ? ($hours / 24) . ' day' . ($hours === 24 ? '' : 's') : "$hours hours") : '',
            'When' => (string) ($opts['when'] ?? ''),
            'Where' => !empty($row['ticket_onsite']) ? (trim((string) ($opts['where'] ?? '')) !== '' ? (string) $opts['where'] : 'Onsite') : 'Remote',
        ]);
        $email = emailTemplateApply($template, $email, $values, array_merge($stranger ? ['subject'] : [], !empty($opts['no_response']) ? ['intro'] : []));
    }
    return ticketEmailPreview($email);
}

/*
 * The inbox's preview line, beside the subject that already gives the number
 * and title - the start of the message the email carries, or else its first
 * line ("We have marked ticket TCK-12 resolved.").
 */
function ticketEmailPreview(array $email) {
    $said = emailPlainText($email['message']['html'] ?? '', 140);
    if ($said === '') {
        $said = (string) (((array) ($email['intro'] ?? []))[0] ?? '');
    }
    if (trim($said) !== '') {
        $email['preview'] = preg_replace('/\s+/', ' ', trim($said));
    }
    return $email;
}

/*
 * Queue an email about a ticket (ticketEmailContent()) to its contact, when
 * $to_contact and the address is good, and to every CC, each told why
 * they get it. Nothing is queued without a mail provider. Its subject is the
 * ticket's (ticketEmailSubject()), and it goes in the ticket's conversation
 * (functions/ticket_mail_thread.php). One email, the contact's, with everyone
 * else copied in - unless Admin > Settings > Tickets says one each.
 * How many it went to. $opts:
 *   attachments  files to send with it ([['path', 'name'], ...])
 *   to_contact   false leaves the contact out
 *   to_ccs       false is the contact alone - no CCs, no colleagues
 *   to           [['email', 'name'], ...] in place of the contact - the sender of an emailed ticket
 *   recipients   emailQueue()'s list in place of everyone - the To line's people
 *                (ticketReplyRecipientsPick()), each with its group. Vendor CCs among
 *                them (group vendor, functions/ticket_vendor.php) get vendor_email in
 *                an email of their own - or nothing, without it
 *   vendor_email ticketEmailContent()'s 'vendor' - what the vendor CCs in recipients get
 *   kind         created, closed or update (the default): a contact who asked
 *                for replies only gets no created or closed email
 *                (ticketContactWantsEmail()), and the client's primary and
 *                technical contacts who asked for every update on their
 *                company's tickets get the rest, as a CC does
 *                (ticketColleagueRecipients())
 *   ticket_reply_id  the agent's reply it carries - each email is kept with it
 *                (emailQueue()), for ticketReplyEmailed() - and comes from them by name
 *                (ticketEmailFrom(), ticketReplyAgentName())
 *   agent_name   who wrote it, raw, for its From name - in place of the reply's agent (a preview has no reply)
 *   answering    the Message-ID of the email it answers, when it answers one
 *   auto         replied or generated - one of ITFlow's own automatic emails (emailQueue()'s auto)
 *   subject      in place of the ticket's own (ticketEmailSubject()) - with its number, so a reply finds it
 */
function ticketMailSend($ticket_id, array $email, array $opts = []) {
    global $mysqli;
    if (!emailReady()) {
        return 0;
    }
    $ticket_id = intval($ticket_id);
    $kind = (string) ($opts['kind'] ?? 'update');
    $to_ccs = $opts['to_ccs'] ?? true;
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject, contact_name, contact_email, contact_ticket_emails
        FROM tickets LEFT JOIN contacts ON contact_id = ticket_contact_id WHERE ticket_id = $ticket_id"));
    if (!$row) {
        return 0;
    }
    $reference = ticketReference($row);
    $company_name = (string) (billingCompany()['company_name'] ?? 'us');
    $recipients = [];
    if (isset($opts['recipients'])) {
        $recipients = (array) $opts['recipients'];
        $to_ccs = false;
    } elseif (isset($opts['to'])) {
        foreach ((array) $opts['to'] as $to) {
            $recipients[] = ['email' => $to['email'], 'name' => (string) ($to['name'] ?? ''), 'group' => 'contact', 'footnote' => "You get this because you emailed $company_name."];
        }
    } elseif (($opts['to_contact'] ?? true) && ticketContactWantsEmail($row['contact_ticket_emails'] ?? 'all', $kind)) {
        $recipients[] = ['email' => (string) $row['contact_email'], 'name' => (string) $row['contact_name'], 'group' => 'contact', 'footnote' => "You get this as the contact on ticket $reference with $company_name."];
    }
    if ($to_ccs) {
        // Greeted by name where it's known - a CC who is one of the client's contacts, or was given one (ticketReplyRecipients()).
        // Never the vendor CCs: the client's emails aren't for them (functions/ticket_vendor.php)
        $known = ticketReplyRecipients($ticket_id);
        $sql = mysqli_query($mysqli, "SELECT ticket_cc_email FROM ticket_ccs WHERE ticket_cc_ticket_id = $ticket_id" . ticketCcClientSql());
        while ($cc = mysqli_fetch_assoc($sql)) {
            $recipients[] = ['email' => trim((string) $cc['ticket_cc_email']), 'greet' => (string) ($known[strtolower(trim((string) $cc['ticket_cc_email']))]['name'] ?? ''), 'group' => 'cc', 'footnote' => "You get this because you are copied in on ticket $reference - ask $company_name if you would like to stop."];
        }
        // A new ticket reaches them by ticketMailColleaguesNew(), in an email of its own
        if ($kind !== 'created') {
            foreach (ticketColleagueRecipients($ticket_id, $kind) as $address => $colleague) {
                $recipients[] = ['email' => $address, 'name' => $colleague['name'], 'group' => 'colleague', 'footnote' => "You get this because you asked for every update on " . $colleague['client_name'] . "'s tickets - change that under Your account in the client portal."];
            }
        }
    }
    // Never to one of ITFlow's own addresses - a CC that is the ticket mailbox would read it back in (emailOwnAddresses()) - and
    // only to an address
    $recipients = array_values(array_filter($recipients, function ($recipient) {
        return filter_var(trim((string) ($recipient['email'] ?? '')), FILTER_VALIDATE_EMAIL) && !emailOwnAddress($recipient['email']);
    }));
    // The vendor CCs in the To line apart - in an email of their own, without the client's link or conversation, below
    $vendors = array_values(array_filter($recipients, function ($recipient) {
        return ($recipient['group'] ?? '') === 'vendor';
    }));
    $recipients = array_values(array_filter($recipients, function ($recipient) {
        return ($recipient['group'] ?? '') !== 'vendor';
    }));
    // One email: to the contact when they are on it - else whoever is first - with the rest copied in
    usort($recipients, function ($a, $b) {
        return (($b['group'] ?? '') === 'contact') <=> (($a['group'] ?? '') === 'contact');
    });
    $to_contact = ($recipients[0]['group'] ?? '') === 'contact';
    // Your own subject for it, when you changed it (emailTemplateSubject(), functions/email_template.php) - a fixed one ($opts) first
    $templated = emailTemplateSubject($row, $email, ticketEmailSubject($row));
    // An agent's own words come from them by name, at the mailbox's address
    $agent_name = (string) ($opts['agent_name'] ?? ticketReplyAgentName($opts['ticket_reply_id'] ?? 0));
    $sent = $recipients ? count(emailQueue($recipients, (string) ($opts['subject'] ?? $templated), $email, ['from' => ticketEmailFrom($agent_name), 'attachments' => $opts['attachments'] ?? [], 'cal_str' => $opts['cal_str'] ?? '',
        'ticket_reply_id' => intval($opts['ticket_reply_id'] ?? 0), 'ticket_id' => $ticket_id,
        'together' => ticketMailSettings()['copy'],
        'together_footnote' => $to_contact
            ? "You get this as the contact on ticket $reference with $company_name, or copied in as someone following it - ask $company_name if you would like to stop."
            : "You get this because you are following ticket $reference with $company_name - ask $company_name if you would like to stop.",
        'thread' => $ticket_id, 'answering' => (string) ($opts['answering'] ?? ''), 'auto' => (string) ($opts['auto'] ?? '')])) : 0;
    // The vendor CCs in its To line - an email of their own, together, in the same conversation so their answer finds the ticket.
    // The ticket's plain subject: your own wording for it is the client's
    // It waits on them now, until they answer (ticketVendorWaitStart(), functions/ticket_vendor.php)
    if ($vendors && !empty($opts['vendor_email'])) {
        $to_vendors = count(emailQueue($vendors, ticketEmailSubject($row), (array) $opts['vendor_email'], ['from' => ticketEmailFrom($agent_name), 'attachments' => $opts['attachments'] ?? [],
            'ticket_reply_id' => intval($opts['ticket_reply_id'] ?? 0), 'ticket_id' => $ticket_id,
            'together' => ticketMailSettings()['copy'],
            'together_footnote' => "You get this because $company_name copied you in on ticket $reference - ask $company_name if you would like to stop.",
            'thread' => $ticket_id, 'thread_ours' => true, 'answering' => (string) ($opts['answering'] ?? '')]));
        if ($to_vendors) {
            ticketVendorWaitStart($ticket_id);
        }
        $sent += $to_vendors;
    }
    return $sent;
}

/** Whether a ticket's contact gets an email of this $kind - no 'created' or 'closed' email for one who asked for replies only. */
function ticketContactWantsEmail($preference, $kind) {
    return !((string) $preference === 'replies' && in_array($kind, ['created', 'closed'], true));
}

/**
 * The client's other primary and technical contacts who asked to hear about
 * their company's tickets (Your account in the portal) - for a 'created'
 * email those who chose new tickets or everything, otherwise those who chose
 * everything. Never the ticket's own contact, nor an archived one.
 * [email => ['name', 'client_name', 'portal' => bool]].
 */
function ticketColleagueRecipients($ticket_id, $kind) {
    global $mysqli;
    $ticket = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id, ticket_contact_id, client_name FROM tickets
        JOIN clients ON client_id = ticket_client_id WHERE ticket_id = " . intval($ticket_id) . " LIMIT 1"));
    if (!$ticket) {
        return [];
    }
    $wanted = $kind === 'created' ? "'new', 'all'" : "'all'";
    $recipients = [];
    $sql = mysqli_query($mysqli, "SELECT contact_name, contact_email, user_id FROM contacts
        LEFT JOIN users ON user_id = contact_user_id AND user_type = 2 AND user_status = 1 AND user_archived_at IS NULL AND user_auth_method IN ('local', 'azure')
        WHERE contact_client_id = " . intval($ticket['ticket_client_id']) . " AND contact_id <> " . intval($ticket['ticket_contact_id']) . "
          AND contact_archived_at IS NULL AND (contact_primary = 1 OR contact_technical = 1)
          AND contact_company_ticket_emails IN ($wanted)");
    while ($row = mysqli_fetch_assoc($sql)) {
        $email = trim((string) $row['contact_email']);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) && !emailOwnAddress($email)) {
            $recipients[$email] = ['name' => (string) $row['contact_name'], 'client_name' => (string) $ticket['client_name'], 'portal' => !empty($row['user_id'])];
        }
    }
    return $recipients;
}

/**
 * Tell the colleagues who asked (ticketColleagueRecipients()) that a ticket
 * was raised at their company - who raised it, what about and how urgent,
 * with a link to it: in the portal for those who can sign in, else the
 * ticket's guest link. Raised in the portal, by email or by an agent; client
 * notifications have to be on (Admin > Ticket). How many were queued.
 */
function ticketMailColleaguesNew($ticket_id) {
    global $config_ticket_client_general_notifications, $config_base_url;
    if (!emailReady() || intval($config_ticket_client_general_notifications) !== 1) {
        return 0;
    }
    $ticket = ticketRow($ticket_id);
    if (!$ticket || !intval($ticket['ticket_client_id'])) {
        return 0;
    }
    $ticket_id = intval($ticket['ticket_id']);
    $reference = ticketReference($ticket);
    $raised_by = trim((string) $ticket['contact_name']) !== '' ? (string) $ticket['contact_name'] : 'We';
    // What was asked - not for an emailed ticket, sent on by itself: a forged sender would have us carry their words to the client
    $echo = (string) $ticket['ticket_source'] !== 'Email';
    $sent = 0;
    foreach (ticketColleagueRecipients($ticket_id, 'created') as $email => $colleague) {
        $url = $colleague['portal'] ? "https://$config_base_url/client/ticket.php?id=$ticket_id" : ticketEmailUrl($ticket);
        $content = [
            'kind' => 'New ticket', 'tone' => 'primary', 'preview' => ($echo ? preg_replace('/\s+/', ' ', emailPlainText($ticket['ticket_details'], 140)) : '') ?: "$reference - " . $ticket['ticket_subject'],
            'title' => "New ticket at " . $colleague['client_name'],
            'intro' => ["$raised_by raised a ticket at " . $colleague['client_name'] . '.'],
            'message' => ['html' => $echo ? (string) $ticket['ticket_details'] : '', 'label' => 'Details'],
            'summary' => ['Ticket' => $reference, 'Subject' => (string) $ticket['ticket_subject'], 'Priority' => (string) $ticket['ticket_priority'], 'Raised by' => $raised_by === 'We' ? 'Us' : $raised_by],
            'button' => ['label' => $colleague['portal'] ? 'View it in the portal' : 'View the ticket', 'url' => $url],
            'contact' => ticketEmailContactLine(),
            'office' => officeTicketFoot($ticket),
        ];
        // Your own wording for it, where you changed it (functions/email_template.php)
        if (emailTemplateReady()) {
            $content = emailTemplateApply('ticket_colleague_new', $content, emailTemplateValues($ticket, ['Raised By' => $raised_by]));
        }
        $subject = emailTemplateSubject($ticket, $content, ticketEmailSubject($ticket));
        $sent += count(emailQueue([[
            'email' => $email, 'name' => $colleague['name'],
            'footnote' => "You get this because you asked to hear about new tickets at " . $colleague['client_name'] . ($colleague['portal'] ? ' - change that under Your account in the client portal.' : '.'),
        ]], $subject, $content, ['from' => ticketEmailFrom(), 'ticket_id' => $ticket_id, 'thread' => $ticket_id, 'auto' => 'generated']));
    }
    return $sent;
}

/*
 * The "a ticket was created for you" email - to its contact, and its CCs
 * unless $to_ccs is false; or to $to (ticketMailSend()'s) in their
 * place. $how agent, email or scheduled (ticketEmailContent()). $stranger:
 * an emailed ticket from someone who isn't a contact, answered without
 * their own words - "[TCK-123] We have your email", with no subject in it
 * and no link to the ticket, which shows the lot.
 */
function ticketMailCreated($ticket_id, $attachments = [], $to_ccs = true, $how = 'agent', ?array $to = null, bool $stranger = false) {
    $row = ticketRow($ticket_id);
    if (!$row) {
        return 0;
    }
    // Emailed in, it is an automatic answer to that email - which says so, so the other side doesn't answer it (functions/ticket_mail_auto.php)
    $stranger = $stranger && $how === 'email';
    return ticketMailSend($row['ticket_id'], ticketEmailContent($row, 'created', ['how' => $how, 'stranger' => $stranger]),
        ['attachments' => $attachments, 'to_ccs' => $to_ccs, 'kind' => 'created'] + ($to !== null ? ['to' => $to] : []) + ($how === 'email' ? ['auto' => 'replied'] : [])
        + ($stranger ? ['subject' => '[' . ticketReference($row) . '] We have your email'] : []));
}

/*
 * A public reply on a ticket, to its contact and CCs - or the people in
 * its To line, $to (ticketReplyRecipientsPick()) - $reply_html as saved (with
 * the signature), $by who wrote it (raw). $resolved when the reply resolved
 * it. $reply_id, the reply in ticket_replies, has who it went to kept with it
 * (ticketReplyEmailed()). How many it went to.
 */
function ticketMailReply($ticket_id, $reply_html, $by, $resolved = false, $attachments = [], $reply_id = 0, ?array $to = null) {
    $row = ticketRow($ticket_id);
    if (!$row) {
        ticketReplyEmailed($reply_id, false);
        return 0;
    }
    // From them by name - read from the reply, or for a preview, which has none, $by. The vendor CCs in its To line get
    // the reply alone (functions/ticket_vendor.php)
    $sent = ticketMailSend($row['ticket_id'], ticketEmailContent($row, $resolved ? 'resolved' : 'reply', ['message' => (string) $reply_html, 'by' => (string) $by]),
        ['attachments' => $attachments, 'ticket_reply_id' => intval($reply_id), 'vendor_email' => ticketEmailContent($row, 'vendor', ['message' => (string) $reply_html, 'by' => (string) $by])]
        + ($to !== null ? ['recipients' => $to] : []) + (intval($reply_id) ? [] : ['agent_name' => (string) $by]));
    ticketReplyEmailed($reply_id, $sent > 0);
    return $sent;
}

/** Whether the 4.2.7 update has run - a client reply by email from someone who isn't a contact keeps who it came from. */
function ticketReplyFromReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.2.7', '>=');
    }
    return $ready;
}

/*
 * Who wrote a reply, for a SELECT joined to contacts on its ticket_reply_by - as contact_name: the
 * contact, or for a client reply from someone who isn't one - a CC, the person whose email
 * raised a ticket with no client - the name and then the address it came from (4.2.7).
 */
function ticketReplyAuthorSql() {
    return ticketReplyFromReady() ? "COALESCE(contact_name, NULLIF(ticket_reply_from_name, ''), ticket_reply_from_email) AS contact_name" : 'contact_name';
}

/** Whether the 3.4.8 update has run - a reply keeps whether it was emailed and who to, and the mail queue which reply an email carried. */
function ticketReplyEmailReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '3.4.8', '>=');
    }
    return $ready;
}

/*
 * Keep on an agent's reply whether it was emailed - and, once its emails are
 * queued with its id ('ticket_reply_id'), who they went to, read back from the
 * mail queue, so the conversation still says so after the queue has cleared
 * them. $emailed false for a public or internal note. Whether it went to anyone.
 */
function ticketReplyEmailed($reply_id, $emailed = true) {
    global $mysqli;
    $reply_id = intval($reply_id);
    if (!$reply_id || !ticketReplyEmailReady()) {
        return false;
    }
    $to = [];
    if ($emailed) {
        // The copied in too (email_cc, 4.2.6)
        $sql = mysqli_query($mysqli, "SELECT email_recipient, email_recipient_name, " . (ticketMailThreadReady() ? 'email_cc' : "'' AS email_cc") . " FROM email_queue WHERE email_ticket_reply_id = $reply_id ORDER BY email_id");
        while ($row = mysqli_fetch_assoc($sql)) {
            $to[strtolower($row['email_recipient'])] = ['email' => (string) $row['email_recipient'],
                'name' => (string) $row['email_recipient_name'] !== (string) $row['email_recipient'] ? (string) $row['email_recipient_name'] : ''];
            foreach (mailQueueCc($row['email_cc']) as $person) {
                $to[strtolower($person['email'])] = $to[strtolower($person['email'])] ?? $person;
            }
        }
    }
    $json = $to ? "'" . escapeSql(json_encode(array_values($to), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "'" : 'NULL';
    // ticket_reply_updated_at kept as it is - it says when the words were edited
    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_emailed = " . ($to ? 1 : 0) . ", ticket_reply_emailed_to = $json,
        ticket_reply_updated_at = ticket_reply_updated_at WHERE ticket_reply_id = $reply_id");
    return (bool) $to;
}

/*
 * Who the agent replies in $rows were emailed to, and whether each email went -
 * for the conversation. $rows each have ticket_reply_id, ticket_reply_emailed
 * and ticket_reply_emailed_to. Reply id => ['to' => [['email', 'name', 'state'
 * => mailQueueState(), or null once the queue has cleared it]], 'key' => sent,
 * waiting (still to go, or being tried again), failed, cancelled, or gone (the
 * queue no longer has them - kept 90 days)], for each reply emailed. An email
 * that bounced for an address it wasn't sent to - someone's mail sent on - or
 * for nobody the report names, when it went to several (mailQueueBounced()):
 * 'elsewhere' => [address, or '' => why], and the key is bounced.
 */
function ticketReplyEmailStates(array $rows) {
    global $mysqli;
    $states = [];
    foreach ($rows as $row) {
        if (intval($row['ticket_reply_emailed'] ?? 0) !== 1) {
            continue;
        }
        $to = [];
        foreach ((array) json_decode((string) ($row['ticket_reply_emailed_to'] ?? ''), true) as $recipient) {
            if (!empty($recipient['email'])) {
                $to[strtolower($recipient['email'])] = ['email' => (string) $recipient['email'], 'name' => (string) ($recipient['name'] ?? ''), 'state' => null];
            }
        }
        $states[intval($row['ticket_reply_id'])] = ['to' => $to, 'key' => 'gone'];
    }
    if (!$states || !ticketReplyEmailReady()) {
        return array_map(function ($state) { $state['to'] = array_values($state['to']); return $state; }, $states);
    }
    $sql = mysqli_query($mysqli, "SELECT email_ticket_reply_id, email_recipient, email_recipient_name, " . (ticketMailThreadReady() ? 'email_cc' : "'' AS email_cc") . ",
            email_status, email_attempts, email_queued_at, email_failed_at, email_sent_at, email_error" . mailQueueBounceColumns() . "
        FROM email_queue WHERE email_ticket_reply_id IN (" . implode(',', array_keys($states)) . ") ORDER BY email_id");
    while ($sql && ($email = mysqli_fetch_assoc($sql))) {
        $reply_id = intval($email['email_ticket_reply_id']);
        $state = mailQueueState($email);
        // Bounced for some on it - the rest got it (mailQueueBounced())
        $got_it = $state['key'] === 'bounced' ? mailQueueState(['email_bounced_at' => null] + $email) : $state;
        // Those copied in went, or didn't, with it
        $people = array_merge([['email' => (string) $email['email_recipient'], 'name' => (string) $email['email_recipient_name'] !== (string) $email['email_recipient'] ? (string) $email['email_recipient_name'] : '']],
            mailQueueCc($email['email_cc']));
        if ($state['key'] === 'bounced') {
            // For an address that isn't on it, or nobody it could name - which of them it was for can't be told
            $on_it = array_flip(array_map(function ($person) { return strtolower($person['email']); }, $people));
            $others = array_diff_key($state['bounce'], $on_it);
            if ($others || !array_intersect_key($state['bounce'], $on_it)) {
                $states[$reply_id]['elsewhere'] = ($states[$reply_id]['elsewhere'] ?? []) + array_map('mailQueueErrorText', $others ?: ['' => '']);
            }
        }
        foreach ($people as $person) {
            $address = strtolower($person['email']);
            $person_state = $state;
            if ($state['key'] === 'bounced') {
                $person_state = array_key_exists($address, $state['bounce']) ? ['error' => mailQueueErrorText($state['bounce'][$address])] + $state : $got_it;
            }
            $states[$reply_id]['to'][$address] = [
                'email' => $person['email'],
                'name' => $states[$reply_id]['to'][$address]['name'] ?? $person['name'],
                'state' => $person_state,
            ];
        }
    }
    foreach ($states as $reply_id => $state) {
        $keys = array_filter(array_map(function ($recipient) { return $recipient['state']['key'] ?? null; }, $state['to']));
        if (!$keys) {
            $key = 'gone';
        } elseif (in_array('failed', $keys, true)) {
            $key = 'failed';
        } elseif (in_array('bounced', $keys, true)) {
            $key = 'bounced';
        } elseif (array_intersect(['waiting', 'sending', 'retrying'], $keys)) {
            $key = 'waiting';
        } elseif (!in_array('sent', $keys, true)) {
            $key = 'cancelled';
        } else {
            $key = 'sent';
        }
        $elsewhere = (array) ($state['elsewhere'] ?? []);
        $states[$reply_id] = ['to' => array_values($state['to']), 'key' => $key === 'sent' && $elsewhere ? 'bounced' : $key] + ($elsewhere ? ['elsewhere' => $elsewhere] : []);
    }
    return $states;
}

/** Tell people just added as a ticket's CCs - $emails, by $by (raw), each an email of their own in its conversation. How many it went to. */
function ticketMailCcsAdded($ticket_id, array $emails, $by) {
    $row = ticketRow($ticket_id);
    // Never to someone at the vendor - it carries the link that opens the ticket, and its conversation (functions/ticket_vendor.php)
    $emails = array_values(array_diff(array_map('strtolower', array_map('trim', $emails)), ticketVendorCcEmails($ticket_id)));
    if (!$row || !$emails) {
        return 0;
    }
    $company_name = (string) (billingCompany()['company_name'] ?? 'us');
    $email = ticketEmailContent($row, 'cc', ['by' => (string) $by]);
    $subject = emailTemplateSubject($row, $email, ticketEmailSubject($row));
    return count(emailQueue(array_map(function ($cc_email) use ($row, $company_name) {
        return ['email' => $cc_email, 'greet' => '', 'footnote' => "You get this because you are copied in on ticket " . ticketReference($row) . " - ask $company_name if you would like to stop."];
    }, $emails), $subject, $email, ['from' => ticketEmailFrom(), 'thread' => intval($row['ticket_id'])]));
}

/* ------------------------------------------------------------ Emails about a ticket, to agents */

/*
 * A notice in the bell about ticket $row (ticketRow(), or null for none) for whoever looks after it - the agent it is
 * assigned to, or the admins (signInAdmins()) when nobody has it or there is no ticket. $details SQL-escaped, as
 * appNotify()'s. What the ticket mailbox found - a bounce, a reply to a closed ticket - went to every agent, one
 * notice an email each. How many were told.
 */
function ticketNotifyOwner(?array $row, $details) {
    global $mysqli;
    $user_id = intval($row['ticket_assigned_to'] ?? 0);
    if ($user_id && !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM users WHERE user_id = $user_id AND user_type = 1 AND user_status = 1 AND user_archived_at IS NULL"))) {
        $user_id = 0;
    }
    $client_id = intval($row['ticket_client_id'] ?? 0);
    return appNotifyUsers($user_id ? [$user_id] : array_keys(signInAdmins()), 'Ticket', $details,
        $row ? '/agent/' . ticketUrl($row['ticket_id'], $client_id) : '', $client_id, intval($row['ticket_id'] ?? 0));
}

/** Where an agent opens a ticket - in ITFlow. */
function ticketAgentUrl(array $row) {
    global $config_base_url;
    return "https://$config_base_url/agent/" . ticketUrl($row['ticket_id'], $row['ticket_client_id'] ?? 0);
}

/** An agent to email - ['email', 'name'] of an active one, or null. */
function ticketMailAgent($user_id) {
    global $mysqli;
    $user_id = intval($user_id);
    $row = $user_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_name, user_email FROM users
        WHERE user_id = $user_id AND user_type = 1 AND user_status = 1 AND user_archived_at IS NULL LIMIT 1")) : null;
    return $row && filter_var($row['user_email'], FILTER_VALIDATE_EMAIL) ? ['email' => $row['user_email'], 'name' => $row['user_name']] : null;
}

/*
 * What an email to an agent about a ticket says - emailHtml()'s fields
 * (functions/email.php), all but who it is to and why. $row is ticketRow().
 * $kind and its $opts:
 *   new       it was raised - how: portal, email, api or scheduled
 *   replied   the client replied - how: portal or email, message (the reply, HTML), by (who)
 *   assigned  it was assigned to them - by (who)
 *   mentioned an internal note mentions them - by (who), message (the note, HTML), reply_id (the note, to open)
 *   sla       an SLA alert - track: response or resolution, breached: true once missed, due (when)
 *   scheduled the work was booked - when, where, or cancelled: true (handed_over: true, it went to someone else)
 *   helper    helping on it (functions/ticket_helpers.php) - when and where they are booked, lead (the lead's
 *             name), or cancelled: true, or added: true (on it, not booked - by, who added them)
 *   paid      the invoice it waits on was paid - invoice (its number), amount, reopened (On Hold to Open)
 *   vendor_waiting  its vendor hasn't answered in time (functions/ticket_vendor.php) - vendor (their name), since (when
 *             the wait began), for (how long, said), takes (how long they were given, said)
 */
function ticketAgentEmailContent(array $row, $kind, array $opts = []) {
    $reference = ticketReference($row);
    $subject = (string) $row['ticket_subject'];
    $client = !empty($row['client_name']) ? (string) $row['client_name'] : (intval($row['ticket_client_id'] ?? 0) ? 'A client' : 'No client');
    $by = trim((string) ($opts['by'] ?? ''));
    $email = [
        'kind' => 'Ticket', 'tone' => 'primary', 'title' => $subject, 'preview' => "$reference - $subject",
        'summary' => ['Client' => $client, 'Ticket' => $reference, 'Priority' => (string) $row['ticket_priority'], 'Status' => (string) ($row['ticket_status_name'] ?? '')],
        'button' => ['label' => 'Open in ITFlow', 'url' => ticketAgentUrl($row)],
        // Its pictures go in, an internal note's too - it is for agents (emailQueue())
        'ticket_pictures' => ['id' => intval($row['ticket_id'] ?? 0), 'internal' => true],
    ];
    if ($kind === 'new') {
        $how = ['portal' => ' in the client portal', 'email' => ' by email', 'text' => ' by text', 'api' => ' through the API', 'scheduled' => ', as scheduled', 'rmm' => ' by an RMM alert', 'managed' => ' by a problem on a managed instance'][$opts['how'] ?? ''] ?? '';
        $who = ($opts['how'] ?? '') === 'scheduled' ? 'A recurring ticket was raised' : (trim((string) ($row['contact_name'] ?? '')) !== '' ? $row['contact_name'] . ' raised a ticket' : 'A ticket was raised');
        $email['kind'] = 'New ticket';
        $email['intro'] = [($opts['how'] ?? '') === 'scheduled' ? "$who for $client, as scheduled." : "$who$how for $client."];
        $email['message'] = ['html' => (string) $row['ticket_details'], 'label' => 'Details'];
        $email['summary'] = ['Client' => $client, 'Ticket' => $reference, 'Priority' => (string) $row['ticket_priority']]
            + (trim((string) ($row['contact_name'] ?? '')) !== '' ? ['Contact' => (string) $row['contact_name']] : []);
    } elseif ($kind === 'paid') {
        $email['kind'] = 'Paid';
        $email['tone'] = 'success';
        $email['intro'] = [(string) ($opts['invoice'] ?? 'Its invoice') . " for $client was paid in full - " . (string) ($opts['amount'] ?? '') . '.',
            "$reference is ready to work on" . (!empty($opts['reopened']) ? ' - it is Open again, from On Hold.' : '.')];
        $email['history'] = ticketEmailHistory($row, ['limit' => 2, 'label' => 'The conversation']);
    } elseif ($kind === 'replied') {
        $how = ['portal' => ' in the client portal', 'email' => ' by email', 'text' => ' by text'][$opts['how'] ?? ''] ?? '';
        $email['kind'] = 'Client replied';
        $email['intro'] = [($by !== '' ? $by : 'The client') . " replied to $reference$how."];
        $email['message'] = ['html' => (string) ($opts['message'] ?? ''), 'label' => ($by !== '' ? $by : 'They') . ' wrote'];
        $email['after'] = ['Answer it in ITFlow, so the client gets your reply.'];
        $email['history'] = ticketEmailHistory($row, ['skip' => (string) ($opts['message'] ?? '')]);
    } elseif ($kind === 'mentioned') {
        $email['kind'] = 'Mentioned you';
        $email['intro'] = [($by !== '' ? $by : 'Someone') . " mentioned you in an internal note on $reference."];
        $email['message'] = ['html' => (string) ($opts['message'] ?? ''), 'label' => ($by !== '' ? $by : 'They') . ' wrote - only your team can see this'];
        $email['history'] = ticketEmailHistory($row, ['limit' => 2, 'label' => 'The conversation']);
        if (!empty($opts['reply_id'])) {
            $email['button'] = ['label' => 'Open the note', 'url' => ticketMentionUrl($row, $opts['reply_id'], true)];
        }
    } elseif ($kind === 'assigned') {
        $email['kind'] = 'Assigned to you';
        $email['intro'] = [($by !== '' ? $by : 'Someone') . " assigned $reference to you."];
        $email['message'] = ['html' => (string) $row['ticket_details'], 'label' => 'Details'];
        $email['history'] = ticketEmailHistory($row, ['request' => false, 'label' => 'Replies so far']);
    } elseif ($kind === 'scheduled') {
        $cancelled = !empty($opts['cancelled']);
        $email['kind'] = $cancelled ? 'Visit cancelled' : 'Work booked';
        $email['tone'] = $cancelled ? 'secondary' : 'primary';
        $email['intro'] = [!empty($opts['handed_over']) ? "The work booked on $reference is with someone else now - the calendar file with this email takes it out of your calendar."
            : ($cancelled ? "The work booked on $reference is cancelled - the calendar file with this email takes it out of your calendar." : "$reference is booked for " . $opts['when'] . " - the calendar file with this email adds it to your calendar.")];
        if (!$cancelled) {
            $email['summary'] += ['When' => (string) $opts['when'], 'Where' => !empty($row['ticket_onsite']) ? (trim((string) ($opts['where'] ?? '')) !== '' ? (string) $opts['where'] : 'Onsite') : 'Remote'];
            $email['history'] = ticketEmailHistory($row, ['limit' => 2, 'label' => 'What it is about']);
        }
    } elseif ($kind === 'helper') {
        $lead = trim((string) ($opts['lead'] ?? ''));
        $lead_line = $lead !== '' ? " $lead is the lead agent." : '';
        if (!empty($opts['cancelled'])) {
            $email['kind'] = 'Visit cancelled';
            $email['tone'] = 'secondary';
            $email['intro'] = ["Your time helping on $reference is cancelled - the calendar file with this email takes it out of your calendar."];
        } elseif (!empty($opts['added'])) {
            $email['kind'] = 'Helping';
            $email['intro'] = [($by !== '' ? $by : 'Someone') . " added you to help on $reference.$lead_line It isn't booked on your calendar."];
            $email['message'] = ['html' => (string) $row['ticket_details'], 'label' => 'Details'];
            $email['history'] = ticketEmailHistory($row, ['request' => false, 'label' => 'Replies so far']);
        } else {
            $email['kind'] = 'Work booked';
            $email['intro'] = ["You're booked to help on $reference for " . $opts['when'] . " - the calendar file with this email adds it to your calendar.$lead_line"];
            $email['summary'] += ['When' => (string) $opts['when'], 'Where' => !empty($row['ticket_onsite']) ? (trim((string) ($opts['where'] ?? '')) !== '' ? (string) $opts['where'] : 'Onsite') : 'Remote'];
            $email['history'] = ticketEmailHistory($row, ['limit' => 2, 'label' => 'What it is about']);
        }
    } elseif ($kind === 'sla') {
        $track = ($opts['track'] ?? 'response') === 'resolution' ? 'resolution' : 'response';
        $due = !empty($opts['due']) ? date('D, M j, g:i A', strtotime($opts['due'])) : '';
        $breached = !empty($opts['breached']);
        $email['kind'] = ucfirst($track) . ($breached ? ' SLA missed' : ' SLA at risk');
        $email['tone'] = $breached ? 'danger' : 'warning';
        $email['intro'] = [$breached
            ? "The $track due on $reference by $due was missed."
            : "$reference is close to its $track SLA - it is due by $due."];
        $email['summary'] += ['Assigned' => !empty($row['user_name']) ? (string) $row['user_name'] : 'Nobody', ucfirst($track) . ' due' => $due];
        $email['history'] = ticketEmailHistory($row, ['limit' => 3, 'label' => 'The conversation']);
    } elseif ($kind === 'vendor_waiting') {
        $named = trim((string) ($opts['vendor'] ?? '')) !== '' && strtolower(trim((string) $opts['vendor'])) !== 'the vendor';
        $vendor = $named ? trim((string) $opts['vendor']) : 'The vendor';
        $since = !empty($opts['since']) ? date('D, M j, g:i A', strtotime($opts['since'])) : '';
        $email['kind'] = 'Waiting on the vendor';
        $email['tone'] = 'warning';
        $email['intro'] = ["$vendor hasn't answered on $reference in " . (string) ($opts['for'] ?? 'a while') . '.',
            'Chase them, or stop the ticket waiting on them if they answered another way.'];
        $case = trim((string) ($row['ticket_vendor_ticket_number'] ?? ''));
        $email['summary'] += ($named ? ['Vendor' => $vendor] : []) + ($case !== '' ? ['Their ticket' => $case] : []) + ['Waiting since' => $since]
            + (trim((string) ($opts['takes'] ?? '')) !== '' ? ['They take' => (string) $opts['takes']] : []);
        $email['history'] = ticketEmailHistory($row, ['limit' => 2, 'label' => 'The conversation', 'internal' => true]);
    }
    return ticketEmailPreview($email);
}

/** Queue an email to agents (ticketAgentEmailContent()) from the ticket mailbox - [['email', 'name', 'footnote'], ...]. How many went. */
function ticketMailAgents(array $recipients, $subject, array $email) {
    return count(emailQueue($recipients, $subject, $email, ['from' => ticketEmailFrom()]));
}

/*
 * Tell the new-ticket address (Admin > Ticket) a ticket was raised - $how:
 * portal, email or scheduled. Nothing when it isn't set.
 */
function ticketMailNewTicketAddress($ticket_id, $how) {
    global $mysqli, $config_app_name;
    $address = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_ticket_new_ticket_notification_email FROM settings WHERE company_id = 1"))[0] ?? '');
    $row = ticketRow($ticket_id);
    // Not to the mailbox ITFlow reads tickets from - it would come back in as an email, and that one raise another
    // ticket (emailReadMailbox()). Admin > Ticket won't save it now; one saved before is skipped here
    if (!filter_var($address, FILTER_VALIDATE_EMAIL) || !$row || emailReadMailbox($address)) {
        return 0;
    }
    $client = !empty($row['client_name']) ? $row['client_name'] : 'Guest';
    $subject = ($config_app_name ?: 'ITFlow') . ($how === 'scheduled' ? ' - New Recurring Ticket - ' : ' - New Ticket - ') . "$client: " . $row['ticket_subject'];
    return ticketMailAgents([['email' => $address, 'greet' => '', 'footnote' => 'You get this at the new-ticket address in Admin > Settings > Tickets.']],
        $subject, ticketAgentEmailContent($row, 'new', ['how' => $how]));
}

/*
 * Tell the agent a ticket is assigned to that the client replied - in the bell, always, and by email - and the agents
 * helping on it - $how portal, email or text, $reply its HTML, $by who. On a ticket nobody has, the new-ticket address
 * (Admin > Ticket) is emailed, or the admins get a notice in the bell when there is none: the reply reopened the ticket,
 * and nobody was told.
 */
function ticketMailAssigneeReplied($ticket_id, $how, $reply, $by) {
    global $config_app_name;
    $row = ticketRow($ticket_id);
    $agent = $row ? ticketMailAgent($row['ticket_assigned_to']) : null;
    if (!$agent) {
        return $row ? ticketMailUnassignedReplied($row, $how, $reply, $by) : 0;
    }
    $who = trim((string) $by) !== '' ? trim((string) $by) : 'The client';
    $way = ['portal' => ' in the portal', 'email' => ' by email', 'text' => ' by text'][$how] ?? '';
    ticketNotifyOwner($row, escapeSql("$who replied$way on " . ticketReference($row) . " - " . $row['ticket_subject']));
    return ticketMailAgents([$agent + ['footnote' => 'You get this as the agent ' . ticketReference($row) . ' is assigned to.']],
        ($config_app_name ?: 'ITFlow') . " - Ticket updated - [" . ticketReference($row) . "] " . $row['ticket_subject'],
        ticketAgentEmailContent($row, 'replied', ['how' => $how, 'message' => (string) $reply, 'by' => (string) $by]))
        + ticketHelpersMailReplied($row, $agent, $how, $reply, $by);
}

/* A client's reply on ticket $row, which nobody is assigned (ticketMailAssigneeReplied()) - to the new-ticket address, else the admins' bell. */
function ticketMailUnassignedReplied(array $row, $how, $reply, $by) {
    global $mysqli, $config_app_name;
    $reference = ticketReference($row);
    $address = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_ticket_new_ticket_notification_email FROM settings WHERE company_id = 1"))[0] ?? '');
    if (filter_var($address, FILTER_VALIDATE_EMAIL) && !emailReadMailbox($address)) {
        $email = ticketAgentEmailContent($row, 'replied', ['how' => $how, 'message' => (string) $reply, 'by' => (string) $by]);
        $email['intro'][] = 'Nobody is assigned it.';
        return ticketMailAgents([['email' => $address, 'greet' => '', 'footnote' => "You get this at the new-ticket address in Admin > Settings > Tickets, as nobody is assigned $reference."]],
            ($config_app_name ?: 'ITFlow') . " - Ticket updated - [$reference] " . $row['ticket_subject'], $email);
    }
    $by = trim((string) $by) !== '' ? trim((string) $by) : 'The client';
    return ticketNotifyOwner($row, escapeSql("$by replied to $reference - " . $row['ticket_subject'] . " - which nobody is assigned"));
}

/*
 * Tell an agent tickets are theirs now - one email for any number. Not when
 * they assigned them themselves. $ticket_ids, $by raw. How many went.
 */
function ticketMailAssigned($user_id, array $ticket_ids, $by) {
    global $session_user_id, $config_app_name, $config_base_url;
    // Switched off in their Account > Preferences - the email preview still shows it
    if (!userTicketPreferences($user_id)['assigned_email'] && !emailCapturing()) {
        return 0;
    }
    $agent = intval($user_id) !== intval($session_user_id ?? 0) ? ticketMailAgent($user_id) : null;
    $rows = array_values(array_filter(array_map('ticketRow', array_unique(array_map('intval', $ticket_ids)))));
    if (!$agent || !$rows) {
        return 0;
    }
    $app = $config_app_name ?: 'ITFlow';
    $agent['footnote'] = 'You get this because ' . (count($rows) === 1 ? 'the ticket was' : 'they were') . ' assigned to you in ITFlow.'
        . (userTicketPreferencesReady() ? ' Turn these emails off in Account > Preferences.' : '');
    if (count($rows) === 1) {
        $row = $rows[0];
        return ticketMailAgents([$agent], "$app - Ticket " . ticketReference($row) . " assigned to you - " . $row['ticket_subject'], ticketAgentEmailContent($row, 'assigned', ['by' => $by]));
    }
    $lines = [];
    foreach ($rows as $row) {
        $lines[] = [['text' => ticketReference($row), 'url' => ticketAgentUrl($row)], (string) $row['ticket_subject'], !empty($row['client_name']) ? (string) $row['client_name'] : '-', (string) $row['ticket_priority']];
    }
    return ticketMailAgents([$agent], "$app - " . count($rows) . " tickets have been assigned to you", [
        'kind' => 'Assigned to you', 'tone' => 'primary', 'preview' => "$by assigned " . count($rows) . ' tickets to you',
        'title' => count($rows) . ' tickets are yours',
        'intro' => ["$by assigned these tickets to you."],
        'lines' => ['head' => ['Ticket', 'Subject', 'Client', 'Priority'], 'rows' => $lines],
        'button' => ['label' => 'Open your tickets', 'url' => "https://$config_base_url/agent/tickets.php?assigned=" . intval($user_id)],
    ]);
}

/*
 * Tell an agent recurring tickets are theirs now - the tickets they raise
 * will be. $subjects (raw) of the recurring tickets, $by who did it. Not when
 * they did it themselves.
 */
function recurringTicketMailAssigned($user_id, array $subjects, $by) {
    global $session_user_id, $config_app_name, $config_base_url;
    $agent = intval($user_id) !== intval($session_user_id ?? 0) ? ticketMailAgent($user_id) : null;
    if (!$agent || !$subjects) {
        return 0;
    }
    $count = count($subjects);
    $agent['footnote'] = 'You get this because ' . ($count === 1 ? 'it was' : 'they were') . ' assigned to you in ITFlow.';
    return ticketMailAgents([$agent], ($config_app_name ?: 'ITFlow') . ($count === 1 ? " - Recurring ticket " . $subjects[0] . " assigned to you" : " - $count recurring tickets assigned to you"), [
        'kind' => 'Assigned to you', 'tone' => 'primary', 'preview' => "$by assigned recurring tickets to you",
        'title' => $count === 1 ? 'A recurring ticket is yours' : "$count recurring tickets are yours",
        'intro' => ["$by assigned " . ($count === 1 ? 'this recurring ticket' : 'these recurring tickets') . " to you - the tickets " . ($count === 1 ? 'it raises' : 'they raise') . " will be yours."],
        'lines' => ['head' => ['Recurring ticket'], 'rows' => array_map(function ($subject) { return [(string) $subject]; }, array_values($subjects))],
        'button' => ['label' => 'Open Recurring Tickets', 'url' => "https://$config_base_url/agent/recurring_tickets.php?assigned_agent=" . intval($user_id)],
    ]);
}

/*
 * Ask for a task's approval by email - the agent named, or the client's: the
 * ticket's contact, or its technical or billing contacts. $by (raw) asked.
 * How many it went to.
 */
function ticketMailTaskApproval($approval_id, $by) {
    global $mysqli, $config_base_url, $session_user_id;
    $approval = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT approval_id, approval_scope, approval_type, approval_required_user_id, approval_url_key, task_name, task_ticket_id
        FROM task_approvals JOIN tasks ON task_id = approval_task_id WHERE approval_id = " . intval($approval_id)));
    $row = $approval ? ticketRow($approval['task_ticket_id']) : null;
    if (!$row) {
        return 0;
    }
    $reference = ticketReference($row);
    $client_id = intval($row['ticket_client_id']);
    $type = (string) $approval['approval_type'];
    $recipients = [];
    if ($approval['approval_scope'] === 'internal' && $type === 'specific' && intval($approval['approval_required_user_id']) !== intval($session_user_id)) {
        if ($agent = ticketMailAgent($approval['approval_required_user_id'])) {
            $recipients[] = $agent + ['footnote' => "You get this because $by asked you to approve it."];
        }
    } elseif ($approval['approval_scope'] === 'client') {
        $where = $type === 'technical' ? "contact_client_id = $client_id AND contact_technical = 1"
            : ($type === 'billing' ? "contact_client_id = $client_id AND contact_billing = 1" : "contact_id = " . intval($row['ticket_contact_id']));
        $sql_contacts = mysqli_query($mysqli, "SELECT contact_name, contact_email FROM contacts WHERE $where AND contact_archived_at IS NULL AND contact_email != ''");
        while ($contact = mysqli_fetch_assoc($sql_contacts)) {
            $recipients[] = ['email' => $contact['contact_email'], 'name' => $contact['contact_name'],
                'footnote' => $type === 'any' ? "You get this as the contact on ticket $reference." : "You get this as a $type contact for " . $row['client_name'] . "."];
        }
    }
    $email = [
        'marker' => true, 'kind' => 'Approval needed', 'tone' => 'warning', 'preview' => "$by needs your approval - " . $approval['task_name'],
        'title' => 'Your approval is needed',
        'intro' => ["$by needs your approval for a task on ticket $reference before the work goes ahead."],
        'summary' => ['Task' => (string) $approval['task_name'], 'Ticket' => $reference, 'Subject' => (string) $row['ticket_subject'], 'Status' => (string) $row['ticket_status_name']],
        'button' => ['label' => 'Review and approve', 'url' => "https://$config_base_url/guest/guest_approve_ticket_task.php?task_approval_id=" . intval($approval['approval_id']) . '&url_key=' . rawurlencode((string) $approval['approval_url_key'])],
        'after' => ['Want to know more first? Just reply to this email.'],
        'contact' => ticketEmailContactLine(),
        'office' => officeTicketFoot($row),
    ];
    // Your own wording for the client's, where you changed it (functions/email_template.php)
    if ($approval['approval_scope'] === 'client' && emailTemplateReady()) {
        $email = emailTemplateApply('ticket_approval', $email, emailTemplateValues($row, ['By' => $by, 'Task' => (string) $approval['task_name']]));
    }
    $subject = emailTemplateSubject($row, $email, "Ticket task approval required - [$reference] - " . $row['ticket_subject']);
    return count(emailQueue($recipients, $subject, $email, ['from' => ticketEmailFrom(), 'sensitive' => true]));
}

/*
 * Tell someone who replied to a closed ticket by email that it is closed, so
 * nobody will act on their reply - it is kept on the ticket as a note, but the
 * ticket isn't reopened - and how to raise a new one. $from_email raw;
 * $answering the Message-ID of their reply, which this answers in the ticket's
 * conversation.
 */
function ticketMailClosedReply($ticket_id, $from_email, $answering = '') {
    $closed = ticketRow($ticket_id);
    if (!$closed) {
        return 0;
    }
    $support = ticketEmailFrom()['email'];
    $email = [
        'kind' => 'Ticket closed', 'tone' => 'warning', 'preview' => 'That ticket is closed, so nobody will act on your reply - raise a new ticket instead',
        'title' => 'That ticket is closed',
        'intro' => ["You replied to ticket " . ticketReference($closed) . " - \"" . $closed['ticket_subject'] . "\" - which is closed. Your reply is kept with it, but the ticket isn't reopened, so nobody will act on it.", "To raise a new ticket, send a new email to $support."],
        'button' => ['label' => 'Email us', 'url' => "mailto:$support"],
        'contact' => ticketEmailContactLine(),
        'office' => officeTicketFoot($closed),
    ];
    // Your own wording for it, where you changed it (functions/email_template.php)
    if (emailTemplateReady()) {
        $email = emailTemplateApply('ticket_closed_reply', $email, emailTemplateValues($closed, ['Support Email' => $support]));
    }
    $subject = emailTemplateSubject($closed, $email, ticketEmailSubject($closed));
    return count(emailQueue([['email' => (string) $from_email, 'greet' => '', 'footnote' => 'You get this because you replied to a closed ticket.']], $subject, $email,
        ['from' => ticketEmailFrom(), 'thread' => intval($closed['ticket_id']), 'answering' => (string) $answering, 'auto' => 'replied']));
}

/*
 * An SLA alert on a ticket - in the app, and by email to the SLA alert address
 * (Admin > Settings > Tickets > SLAs, $address) and the agent it is assigned to. $track response or
 * resolution; $breached true once it was missed; $due when it is or was due.
 */
function ticketSlaAlert($ticket_id, $track, $breached, $due, $address) {
    $row = ticketRow($ticket_id);
    if (!$row) {
        return 0;
    }
    $ticket_id = intval($row['ticket_id']);
    $ticket_ref = ticketReference($row);
    $subject_line = ucfirst($track) . ' SLA ' . ($breached ? 'breached' : 'at risk');

    // appNotify inserts what it is given - escape at the boundary
    appNotify("Ticket SLA", escapeSql("$subject_line - $ticket_ref - " . $row['ticket_subject']), "/agent/ticket.php?ticket_id=$ticket_id", intval($row['ticket_client_id']), $ticket_id);

    $recipients = [];
    if (filter_var($address, FILTER_VALIDATE_EMAIL)) {
        $recipients[] = ['email' => $address, 'greet' => '', 'footnote' => 'You get this at the SLA alert address in Admin > Settings > Tickets > SLAs.'];
    }
    // The assigned agent - once, if they are also the alert address
    if ($agent = ticketMailAgent($row['ticket_assigned_to'])) {
        $recipients[] = $agent + ['footnote' => "You get this as the agent $ticket_ref is assigned to."];
    }
    return ticketMailAgents($recipients, "$subject_line: $ticket_ref - " . $row['ticket_subject'],
        ticketAgentEmailContent($row, 'sla', ['track' => $track, 'breached' => $breached, 'due' => $due]));
}

/** Time worked as posted - HH:MM:SS, or H:MM - normalised to HH:MM:SS; nothing sensible is 00:00:00. */
function ticketTimeWorked($input) {
    if (preg_match('/^\s*(\d{1,3}):([0-5]?\d)(?::([0-5]?\d))?\s*$/', (string) $input, $match)) {
        return sprintf('%02d:%02d:%02d', intval($match[1]), intval($match[2]), intval($match[3] ?? 0));
    }
    return '00:00:00';
}

/*
 * ---------- When a note's time was worked ----------
 * A note with time worked keeps when that work was done - its start and end
 * (ticket_replies.ticket_reply_work_start / _end, 3.7.8), in company time. The
 * reply box fills them from the timer - ending now, starting the time worked
 * ago - until the agent types them, and typed times set the time worked
 * (agent/js/ticket_work_times.js). A note without them - from before, the API,
 * a bulk reply or email - ended when it was posted.
 */

/** Whether the 3.7.8 update has run - a note's start and end. */
function ticketWorkTimesReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '3.7.8', '>=');
    }
    return $ready;
}

/** "HH:MM:SS" as seconds. */
function ticketTimeSeconds($time) {
    $parts = array_map('intval', explode(':', (string) $time) + [0, 0, 0]);
    return $parts[0] * 3600 + $parts[1] * 60 + $parts[2];
}

/** Seconds as "HH:MM:SS", under a day. */
function ticketTimeClock($seconds) {
    $seconds = max(0, min(86399, intval($seconds)));
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
}

/*
 * A date (Y-m-d) and a start and end (HH:MM) as ['Y-m-d H:i:s' start, end] -
 * an end before the start runs past midnight - or null when they aren't times
 * or are a day or more apart.
 */
function ticketWorkRange($date, $start, $end) {
    $date = trim((string) $date);
    $start = trim((string) $start);
    $end = trim((string) $end);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end)) {
        return null;
    }
    $from = strtotime("$date $start:00");
    $to = strtotime("$date $end:00");
    if ($to <= $from) {
        // The next day by the calendar - adding a day's seconds is an hour out on the nights the clocks change
        $to = strtotime("$date $end:00 +1 day");
    }
    if ($to >= strtotime("$date $start:00 +1 day")) {
        return null;
    }
    return [date('Y-m-d H:i:s', $from), date('Y-m-d H:i:s', $to)];
}

/*
 * The time worked to keep with a note's start and end ($range from
 * ticketWorkRange()): the length of the range, unless the time worked agrees
 * with it to the minute - then the timer's seconds stay.
 */
function ticketWorkTimeWorked(array $range, $time_worked) {
    $length = strtotime($range[1]) - strtotime($range[0]);
    return abs($length - ticketTimeSeconds($time_worked)) < 60 ? (string) $time_worked : ticketTimeClock($length);
}

/** "Tue, Nov 17, 9:10 - 9:40 AM" - the end's day too when it runs past midnight. */
function ticketWorkTimesWords($start, $end) {
    $from = strtotime((string) $start);
    $to = strtotime((string) $end);
    $same_day = date('Y-m-d', $from) === date('Y-m-d', $to);
    return date('D, M j, ', $from) . date($same_day && date('A', $from) === date('A', $to) ? 'g:i' : 'g:i A', $from) . ' - '
        . ($same_day ? '' : date('D ', $to)) . date('g:i A', $to);
}

/** The start and end a note without them is shown with - ending when it was posted, as long as its time worked. */
function ticketWorkTimesShown(array $reply) {
    $end = strtotime((string) ($reply['ticket_reply_created_at'] ?? 'now'));
    return [date('Y-m-d H:i:s', $end - ticketTimeSeconds($reply['ticket_reply_time_worked'] ?? '')), date('Y-m-d H:i:s', $end)];
}

/** Statuses a reply may leave the ticket in: the active ones but New and Closed (the system sets those), plus the one it has. */
function ticketReplyStatuses($current_status) {
    global $mysqli;
    $ids = [intval($current_status)];
    $sql = mysqli_query($mysqli, "SELECT ticket_status_id FROM ticket_statuses WHERE ticket_status_id NOT IN (1, 5) AND ticket_status_active = 1");
    while ($row = mysqli_fetch_row($sql)) {
        $ids[] = intval($row[0]);
    }
    return array_values(array_unique($ids));
}

/** How many of a ticket's tasks are not done yet. */
function ticketOpenTaskCount($ticket_id) {
    global $mysqli;
    return intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM tasks WHERE task_ticket_id = " . intval($ticket_id) . " AND task_completed_at IS NULL"))[0]);
}

/**
 * Tickets for another page's list - open ones first, then newest - each with
 * its status, agent and is_open. $where is SQL on tickets; $limit 0 is all.
 */
function ticketRows($where, $limit = 0) {
    global $mysqli;
    $limit = intval($limit);
    $sql = mysqli_query($mysqli, "SELECT tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_priority, ticket_vendor_ticket_number,
            ticket_created_at, ticket_updated_at, ticket_resolved_at, ticket_closed_at, ticket_assigned_to, ticket_client_id, ticket_contact_id,
            user_name, user_avatar, ticket_status_id, ticket_status_name, ticket_status_color
        FROM tickets
        LEFT JOIN users ON ticket_assigned_to = user_id
        LEFT JOIN ticket_statuses ON ticket_status_id = ticket_status
        WHERE ($where) AND ticket_archived_at IS NULL
        ORDER BY (ticket_resolved_at IS NULL AND ticket_closed_at IS NULL) DESC, ticket_number DESC" . ($limit ? " LIMIT $limit" : ''));
    $rows = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $row['is_open'] = ticketIsOpen($row);
        $rows[] = $row;
    }
    return $rows;
}

/*
 * The SQL for "tickets about this asset" - its primary asset or one of its others. Their ids come from a union inside
 * the IN, each half on its own index: "ticket_asset_id = X OR ticket_id IN (...)" reads every ticket.
 */
function ticketAssetSql($asset_id) {
    $asset_id = intval($asset_id);
    return "tickets.ticket_id IN (SELECT ticket_id FROM (SELECT ticket_id FROM tickets WHERE ticket_asset_id = $asset_id
        UNION SELECT ticket_id FROM ticket_assets WHERE asset_id = $asset_id) AS asset_ticket_ids)";
}

/** The SQL for "tickets about this person" - the contact on it, or one of the people linked to it (functions/ticket_link.php) - as ticketAssetSql(). */
function ticketContactSql($contact_id) {
    $contact_id = intval($contact_id);
    if (!ticketPeopleReady()) {
        return "tickets.ticket_contact_id = $contact_id";
    }
    return "tickets.ticket_id IN (SELECT ticket_id FROM (SELECT ticket_id FROM tickets WHERE ticket_contact_id = $contact_id
        UNION SELECT ticket_id FROM ticket_contacts WHERE contact_id = $contact_id) AS contact_ticket_ids)";
}

/** How many tickets match, and how many of those are open - [all, open]. */
function ticketCounts($where) {
    global $mysqli;
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*), COALESCE(SUM(ticket_resolved_at IS NULL AND ticket_closed_at IS NULL), 0) FROM tickets WHERE ($where) AND ticket_archived_at IS NULL"));
    return [intval($row[0]), intval($row[1])];
}

/**
 * Tickets as a table - the one used by the asset, contact, site, vendor and
 * project pages and their quick looks. Options: 'compact' (a quick look's
 * table: no header, no priority), 'vendor_ref' (their reference for it, to
 * copy), 'client' (a Client column, for lists across clients).
 */
function ticketTableHtml(array $rows, $options = []) {
    $compact = !empty($options['compact']);
    $vendor_ref = !empty($options['vendor_ref']);
    $with_client = !empty($options['client']);
    // A person's tickets (ticketContactSql()) - those they're linked to rather than the contact on say so
    $for_contact = intval($options['contact'] ?? 0);
    $html = '<div class="table-responsive"><table class="table ' . ($compact ? 'table-sm ' : '') . 'table-hover align-middle mb-0 itflow-ticket-table">';
    if (!$compact) {
        $html .= '<thead class="text-nowrap table-light"><tr><th>Ticket</th><th>Subject</th>' . ($vendor_ref ? '<th>Their reference</th>' : '')
            . ($with_client ? '<th>Client</th>' : '') . '<th>Priority</th><th>Status</th><th>Assigned</th><th>Updated</th></tr></thead>';
    }
    $html .= '<tbody>';
    foreach ($rows as $row) {
        $is_open = $row['is_open'] ?? ticketIsOpen($row);
        $url = escapeHtml(ticketUrl($row['ticket_id'], $row['ticket_client_id'] ?? 0));
        $last = $row['ticket_updated_at'] ?: $row['ticket_created_at'];
        $their_ref = escapeHtml($row['ticket_vendor_ticket_number'] ?? '');
        $html .= '<tr class="' . ($is_open ? '' : 'text-body-secondary') . '">'
            . '<td class="text-nowrap"><a class="font-monospace" href="' . $url . '">' . escapeHtml(ticketReference($row)) . '</a></td>'
            . '<td class="' . ($compact ? 'w-100' : 'itflow-ticket-subject') . '"><a class="' . ($is_open ? 'text-body' . ($compact ? '' : ' fw-semibold') : 'text-body-secondary') . '" href="' . $url . '">' . escapeHtml($row['ticket_subject']) . '</a>'
            . ($for_contact && intval($row['ticket_contact_id'] ?? 0) !== $for_contact ? ' <span class="badge rounded-pill bg-body-secondary text-body-secondary fw-normal" title="One of the people it is about - not its contact, so not emailed"><i class="fas fa-users me-1"></i>Linked</span>' : '')
            . '</td>';
        if ($vendor_ref) {
            $html .= '<td class="text-nowrap small">' . ($their_ref !== ''
                ? '<span class="font-monospace">' . $their_ref . '</span><button type="button" class="itflow-copy clipboardjs" title="Copy their reference" data-clipboard-text="' . $their_ref . '"><i class="far fa-copy"></i></button>'
                : '<span class="text-body-secondary">-</span>') . '</td>';
        }
        if ($with_client) {
            $html .= '<td class="small">' . escapeHtml($row['client_name'] ?? '') . '</td>';
        }
        if (!$compact) {
            $html .= '<td class="text-nowrap">' . ticketPriorityHtml($row['ticket_priority'], 'detail') . '</td>';
        }
        $html .= '<td class="text-nowrap">' . ticketStatusHtml($row['ticket_status_name'] ?? '', $row['ticket_status_color'] ?? '', 'detail') . '</td>'
            . '<td class="text-nowrap">' . formatAssignee($row['ticket_assigned_to'], $row['user_name'] ?? '', $row['user_avatar'] ?? '', $is_open) . '</td>'
            . '<td class="text-nowrap small text-body-secondary" title="' . formatDateTime($last) . '">' . timeAgo($last) . '</td>'
            . '</tr>';
    }
    return $html . '</tbody></table></div>';
}

/**
 * The other open tickets for the same contact or the same asset as this one
 * (or as the contact and asset given, for a ticket not yet created) - so a
 * duplicate or a related problem shows up. Each row says which it shares.
 */
function ticketAlsoOpen($contact_id, $asset_id, $exclude_ticket_id = 0, $limit = 6) {
    global $mysqli;
    $contact_id = intval($contact_id);
    $asset_id = intval($asset_id);
    $exclude_ticket_id = intval($exclude_ticket_id);
    $match = [];
    if ($contact_id) {
        $match[] = "tickets.ticket_contact_id = $contact_id";
    }
    if ($asset_id) {
        $match[] = ticketAssetSql($asset_id);
    }
    if (!$match) {
        return [];
    }
    $rows = ticketRows('(' . implode(' OR ', $match) . ") AND tickets.ticket_id <> $exclude_ticket_id AND ticket_resolved_at IS NULL AND ticket_closed_at IS NULL", $limit);
    foreach ($rows as &$row) {
        $shares = [];
        $ticket_id = intval($row['ticket_id']);
        $full = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_contact_id, ticket_asset_id FROM tickets WHERE ticket_id = $ticket_id"));
        if ($contact_id && intval($full['ticket_contact_id']) === $contact_id) {
            $shares[] = 'contact';
        }
        if ($asset_id && (intval($full['ticket_asset_id']) === $asset_id
            || mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM ticket_assets WHERE ticket_id = $ticket_id AND asset_id = $asset_id LIMIT 1")))) {
            $shares[] = 'asset';
        }
        $row['shares'] = $shares;
    }
    return $rows;
}

/** Mark a ticket resolved - status, SLA, history, audit and the custom action. The caller has checked it may be. */
function ticketResolve($row, $how = '') {
    global $mysqli, $session_name;
    $ticket_id = intval($row['ticket_id']);
    if (empty($row['ticket_first_response_at'])) {
        setTicketFirstResponse($ticket_id);
    }
    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . TICKET_STATUS_RESOLVED . ", ticket_resolved_at = NOW() WHERE ticket_id = $ticket_id");
    syncTicketSlaClock($ticket_id);
    setTicketResolutionSlaMet($ticket_id);
    logTicketHistory($ticket_id, "$session_name resolved the ticket$how");
    logAudit("Ticket", "Resolve", "$session_name resolved ticket " . escapeSql(ticketReference($row)) . " - " . escapeSql($row['ticket_subject']), intval($row['ticket_client_id']), $ticket_id);
    triggerCustomAction('ticket_resolve', $ticket_id);
}

/*
 * ---------- Resolve - no response ----------
 * For the client who never answers after several tries: a message saying so
 * goes on the ticket as a public note and in the resolved email, in place of
 * its usual words, and the ticket is resolved. It closes as usual, but asks
 * them nothing as it does (ticketMailClosed()). A reply before then reopens
 * it as any reply does.
 */

/** Whether the 3.7.4 update has run - tickets.ticket_no_response_at and config_ticket_no_response_message. */
function ticketNoResponseReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '3.7.4', '>=');
    }
    return $ready;
}

/** Resolve - no response's message - Admin > Settings > Mail > Previews (functions/email_template.php). */
function ticketNoResponseMessage() {
    return emailTemplateMessage('ticket_no_response', 'config_ticket_no_response_message', ticketNoResponseReady());
}

/** The message filled in for a ticket, as plain text for the agent to change - [Agent] is $agent_name, the one sending it. */
function ticketNoResponseText($ticket_id, $agent_name) {
    $html = cannedResponsePlaceholders(nl2br(escapeHtml(trim(ticketNoResponseMessage())), false), $ticket_id, $agent_name);
    return html_entity_decode(strip_tags(str_replace('<br>', '', $html)), ENT_QUOTES, 'UTF-8');
}

/** Whether a ticket was resolved as "no response" - this resolution, not an earlier one it was reopened from. $row is ticketRow(). */
function ticketIsNoResponse(array $row) {
    return !empty($row['ticket_no_response_at']) && (string) $row['ticket_no_response_at'] === (string) ($row['ticket_resolved_at'] ?? '');
}

/*
 * Resolve $row (ticketForRequest()) as "no response": $message - plain text,
 * as the agent left it - as a public note, the ticket resolved
 * (ticketResolve()), and when client notifications are on the resolved
 * email to the contact and CCs saying it in place of its usual words.
 * The caller has checked it may be resolved. How many were emailed.
 */
function ticketResolveNoResponse(array $row, $message) {
    global $mysqli, $session_user_id, $session_name, $config_ticket_client_general_notifications;
    $ticket_id = intval($row['ticket_id']);
    $html = nl2br(escapeHtml(trim((string) $message)), false);
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '" . mysqli_real_escape_string($mysqli, $html) . "', ticket_reply_type = 'Public',
        ticket_reply_time_worked = '00:00:00', ticket_reply_by = " . intval($session_user_id) . ", ticket_reply_ticket_id = $ticket_id");
    $reply_id = intval(mysqli_insert_id($mysqli));

    // Resolved first, so the email says Resolved
    ticketResolve($row, ' - no response from the client');
    if (ticketNoResponseReady()) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_no_response_at = ticket_resolved_at WHERE ticket_id = $ticket_id");
    }

    $sent = 0;
    $ticket = ticketRow($ticket_id);
    if ($ticket && intval($config_ticket_client_general_notifications) === 1) {
        $sent = ticketMailSend($ticket_id, ticketEmailContent($ticket, 'resolved', ['message' => $html, 'by' => stripslashes((string) ($session_name ?? '')), 'no_response' => true]), ['ticket_reply_id' => $reply_id]);
    }
    ticketReplyEmailed($reply_id, $sent > 0);
    return $sent;
}

/** Bring a resolved (not closed) ticket back into a working status. The caller has checked it may be. */
function ticketReopen($row, $status_id = TICKET_STATUS_OPEN, $how = '') {
    global $mysqli, $session_name;
    $ticket_id = intval($row['ticket_id']);
    $status_id = intval($status_id);
    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = $status_id, ticket_resolved_at = NULL WHERE ticket_id = $ticket_id");
    syncTicketSlaClock($ticket_id);
    resetTicketResolutionSla($ticket_id);
    $status_name = escapeSql(getTicketStatusName($status_id));
    logTicketHistory($ticket_id, "$session_name reopened the ticket" . ($status_id === TICKET_STATUS_OPEN ? '' : " to $status_name") . $how);
    logAudit("Ticket", "Reopen", "$session_name reopened ticket " . escapeSql(ticketReference($row)), intval($row['ticket_client_id']), $ticket_id);
    triggerCustomAction('ticket_update', $ticket_id);
}

/** The "your ticket is closed" email - to its contact and CCs, asking how we did. Not for one resolved as "no response". */
function ticketMailClosed($ticket_id) {
    $row = ticketRow($ticket_id);
    if (!$row || ticketIsNoResponse($row)) {
        return 0;
    }
    return ticketMailSend($row['ticket_id'], ticketEmailContent($row, 'closed'), ['kind' => 'closed']);
}

/*
 * The "Emailed to ..." line on an agent's reply in the conversation, and the
 * panel it opens - each recipient and whether their email went. $state is
 * the reply's from ticketReplyEmailStates(); $queue_url the Mail Queue for
 * this ticket's email, for admins, or ''. ['line' => html, 'panel' => html].
 */
function ticketReplyEmailHtml($reply_id, array $state, $queue_url = '') {
    $reply_id = intval($reply_id);
    $to = $state['to'] ?? [];
    if (!$to) {
        // Marked emailed, but who to wasn't kept
        return ['line' => '<span class="ticket-reply-emailed"><i class="fas fa-fw fa-paper-plane me-1"></i>Emailed</span>', 'panel' => ''];
    }
    $who = function ($recipient) {
        return $recipient['name'] !== '' ? $recipient['name'] : $recipient['email'];
    };
    $first = escapeHtml($who($to[0])) . (count($to) > 1 ? ' and ' . (count($to) - 1) . ' more' : '');
    $failed = count(array_filter($to, function ($recipient) {
        return ($recipient['state']['key'] ?? '') === 'failed';
    }));
    $bounced = count(array_filter($to, function ($recipient) {
        return ($recipient['state']['key'] ?? '') === 'bounced';
    }));
    switch ($state['key'] ?? 'gone') {
        case 'sent':
            [$icon, $text, $title] = ['fa-check text-success', "Emailed to $first", 'Sent'];
            break;
        case 'waiting':
            [$icon, $text, $title] = ['fa-hourglass-half text-primary', "Sending to $first", 'Waiting in the mail queue'];
            break;
        case 'failed':
            [$icon, $text, $title] = ['fa-exclamation-circle text-danger', $failed === count($to) ? "<span class=\"text-danger\">Couldn't email $first</span>"
                : "Emailed to $first <span class=\"text-danger\">&middot; $failed not sent</span>", 'Not sent'];
            break;
        case 'cancelled':
            [$icon, $text, $title] = ['fa-ban', "Email to $first cancelled", 'Cancelled'];
            break;
        case 'bounced':
            [$icon, $text, $title] = ['fa-reply text-danger', $bounced === count($to) ? "<span class=\"text-danger\">Email to $first bounced</span>"
                : "Emailed to $first <span class=\"text-danger\">&middot; " . ($bounced ? "$bounced bounced" : 'a bounce came back') . "</span>", 'Bounced'];
            break;
        default:
            [$icon, $text, $title] = ['fa-paper-plane', "Emailed to $first", ''];
    }
    $line = '<a class="ticket-reply-emailed text-reset" data-bs-toggle="collapse" href="#replyEmailed' . $reply_id . '" role="button" aria-expanded="false" aria-controls="replyEmailed' . $reply_id . '"'
        . ' title="' . escapeHtml(($title !== '' ? "$title - " : '') . 'who it went to') . '" data-reply-emailed="' . escapeHtml($state['key'] ?? 'gone') . '">'
        . '<i class="fas fa-fw ' . $icon . ' me-1"></i>' . $text . '</a>';

    $items = '';
    foreach ($to as $recipient) {
        $item_state = $recipient['state'];
        $address = $recipient['name'] !== '' ? escapeHtml($recipient['name']) . ' <span class="text-body-secondary">&lt;' . escapeHtml($recipient['email']) . '&gt;</span>' : escapeHtml($recipient['email']);
        $items .= '<li class="d-flex flex-wrap align-items-center gap-2" data-reply-recipient="' . escapeHtml($recipient['email']) . '">'
            . ($item_state ? '<span class="badge rounded-pill ' . $item_state['badge'] . '" title="' . escapeHtml($item_state['title']) . '"><i class="fas fa-fw ' . $item_state['icon'] . ' me-1"></i>' . escapeHtml($item_state['label']) . '</span>' : '')
            . '<span class="text-break">' . $address . '</span>'
            . ($item_state && $item_state['detail'] !== '' ? '<span class="text-body-secondary">' . escapeHtml($item_state['detail']) . '</span>' : '')
            . ($item_state && $item_state['error'] !== '' ? '<span class="w-100 text-danger">' . escapeHtml($item_state['error']) . '</span>' : '')
            . '</li>';
    }
    $gone = !array_filter(array_column($to, 'state'));
    // It came back for an address it wasn't sent to, or for nobody it named (ticketReplyEmailStates())
    $elsewhere = '';
    foreach ((array) ($state['elsewhere'] ?? []) as $address => $why) {
        $elsewhere .= '<div class="text-danger mt-1" data-reply-bounced-elsewhere>' . ((string) $address !== ''
            ? 'It came back from <strong class="text-break">' . escapeHtml($address) . '</strong>, which it wasn\'t sent to - one of them has their mail sent on there' . ((string) $why !== '' ? ': ' . escapeHtml($why) : '.')
            : 'A bounce came back for this email that doesn\'t say who it couldn\'t reach.') . '</div>';
    }
    $panel = '<div class="collapse" id="replyEmailed' . $reply_id . '">'
        . '<div class="ticket-reply-recipients small mt-2">'
        . '<ul class="list-unstyled d-grid gap-1 mb-0">' . $items . '</ul>' . $elsewhere
        . ($gone ? '<div class="text-body-secondary mt-1">The mail queue keeps email ' . MAIL_QUEUE_KEEP_DAYS . ' days, so whether each one went is no longer known.</div>' : '')
        . ($queue_url !== '' ? '<a class="d-inline-block mt-1" href="' . escapeHtml($queue_url) . '"><i class="fas fa-fw fa-mail-bulk me-1"></i>This ticket\'s email in the Mail Queue</a>' : '')
        . '</div></div>';
    return ['line' => $line, 'panel' => $panel];
}

/*
 * The "your ticket is resolved, pending closure" email - to its contact and
 * CCs. $note is the agent's words as HTML, raw, or ''; $reply_id the
 * reply they were saved as, which keeps who it went to (ticketReplyEmailed()).
 */
function ticketMailResolved($ticket_id, $note = '', $reply_id = 0) {
    global $session_name;
    $row = ticketRow($ticket_id);
    if (!$row) {
        ticketReplyEmailed($reply_id, false);
        return 0;
    }
    $sent = ticketMailSend($row['ticket_id'], ticketEmailContent($row, 'resolved', ['message' => (string) $note, 'by' => stripslashes((string) ($session_name ?? ''))]), ['ticket_reply_id' => intval($reply_id)]);
    ticketReplyEmailed($reply_id, $sent > 0);
    return $sent;
}

/*
 * ---------- the ticket list and board ----------
 *
 * Whose move it is. A ticket is waiting on us until we reply where the
 * client can see it; after that it waits on them until they write back.
 * Internal notes change neither. A status that pauses the SLA clock (On
 * Hold, or one of yours like "Waiting on vendor") parks it - waiting, too.
 */

/** SQL: still being worked - neither resolved nor closed. On tickets. */
const TICKET_OPEN_SQL = "(tickets.ticket_resolved_at IS NULL AND tickets.ticket_closed_at IS NULL)";

/**
 * SQL for who spoke last where the client can see it: 'Client', 'Public'
 * (us), or NULL when nobody has replied yet. Correlated on tickets, so it
 * goes after the open-ticket test in a condition - MySQL stops at the first
 * false AND, and it then only runs for open tickets.
 */
function ticketLastSpokeSql() {
    return "(SELECT tr.ticket_reply_type FROM ticket_replies tr WHERE tr.ticket_reply_ticket_id = tickets.ticket_id
        AND tr.ticket_reply_archived_at IS NULL AND tr.ticket_reply_type IN ('Public', 'Client')
        ORDER BY tr.ticket_reply_id DESC LIMIT 1)";
}

/** SQL: open, not parked, and the client spoke last (or nobody has yet). Needs tickets joined to ticket_statuses. */
function ticketNeedsReplySql() {
    return TICKET_OPEN_SQL . " AND COALESCE(ticket_statuses.ticket_status_pauses_sla, 0) = 0 AND COALESCE(" . ticketLastSpokeSql() . ", 'Client') = 'Client'";
}

/** SQL: open, and parked or we spoke last. Needs tickets joined to ticket_statuses. */
function ticketWaitingSql() {
    return TICKET_OPEN_SQL . " AND (COALESCE(ticket_statuses.ticket_status_pauses_sla, 0) = 1 OR " . ticketLastSpokeSql() . " = 'Public')";
}

/** SQL: open and past its due date, or its SLA is breached. */
function ticketOverdueSql() {
    return TICKET_OPEN_SQL . " AND ((tickets.ticket_due_at IS NOT NULL AND tickets.ticket_due_at < NOW()) OR " . ticketSlaBreachedSql() . ")";
}

/*
 * SLA state, in SQL. While a ticket is open, what counts is the clock running
 * now: the first response's until the ticket is answered, then the
 * resolution's. So a first response that came late stops showing as breached
 * once it's sent and the resolution clock is watched instead - the miss stays
 * recorded (ticket_response_sla_met = 0) for reports, the ticket's own page and
 * ticketSlaResponseMissedSql(). Once done, a ticket missed its SLA if it missed
 * either. ticketSlaState() is the same in PHP.
 */

/** SQL: the alert stage of the SLA clock running now - 1 close, 2 past. On tickets. */
const TICKET_SLA_STAGE_SQL = "IF(tickets.ticket_first_response_at IS NULL, tickets.ticket_response_sla_alert_stage, tickets.ticket_resolution_sla_alert_stage)";

/** SQL: its SLA is breached - while open, the clock running now; once done, either target. 0 or 1. */
function ticketSlaBreachedSql() {
    return "(tickets.ticket_sla_id > 0 AND IF(" . TICKET_OPEN_SQL . ",
        " . TICKET_SLA_STAGE_SQL . " = 2 OR tickets.ticket_resolution_sla_met <=> 0,
        tickets.ticket_response_sla_met <=> 0 OR tickets.ticket_resolution_sla_met <=> 0
            OR tickets.ticket_response_sla_alert_stage = 2 OR tickets.ticket_resolution_sla_alert_stage = 2))";
}

/*
 * The ticket lists' ORDER BY for each column they sort by - the Tickets list
 * (agent/ticket_list.php) and a project's Tickets tab - with $order ASC|DESC
 * from filter_header.php. Due sorts by urgency - late first (on the first
 * click), then close to it, then by the nearest deadline, then parked - and
 * tickets with nothing due always last, whichever way. Late and close are by
 * the SLA clock running now (ticketSlaState()), so a ticket answered late goes
 * by its resolution. Each ends on the ticket number, so tickets that tie keep
 * their place from one page to the next. Needs tickets joined to
 * ticket_statuses, clients, users and contacts for the columns of theirs.
 */
function ticketListSortSql($order) {
    $next_due = "LEAST(COALESCE(ticket_due_at, '9999-12-31'),
        COALESCE(IF(ticket_sla_id > 0, CASE WHEN ticket_first_response_at IS NULL THEN ticket_response_due_at ELSE ticket_resolution_due_at END, NULL), '9999-12-31'))";
    return [
        'ticket_number' => "ticket_number $order",
        'ticket_subject' => "ticket_subject $order, ticket_number DESC",
        'client_name' => "client_name $order, ticket_number DESC",
        'contact_name' => "contact_name $order, ticket_number DESC",
        'ticket_billable' => "ticket_invoice_id > 0 $order, ticket_billable $order, ticket_number DESC",
        'ticket_priority' => "CASE ticket_priority WHEN 'Urgent' THEN 0 WHEN 'High' THEN 1 WHEN 'Medium' THEN 2 WHEN 'Low' THEN 3 ELSE 4 END $order, ticket_number DESC",
        'ticket_status' => "ticket_status_order $order, ticket_status $order, ticket_number DESC",
        'user_name' => "ticket_assigned_to = 0 $order, user_name $order, ticket_number DESC",
        'ticket_updated_at' => "COALESCE(ticket_updated_at, ticket_created_at) $order, ticket_number DESC",
        'ticket_created_at' => "ticket_created_at $order, ticket_number DESC",
        'ticket_sla' => "(NOT " . TICKET_OPEN_SQL . " OR (ticket_due_at IS NULL AND ticket_sla_id = 0)) ASC,
            CASE WHEN " . ticketSlaBreachedSql() . " OR ticket_due_at < NOW() THEN 0
                WHEN COALESCE(ticket_status_pauses_sla, 0) = 1 THEN 3
                WHEN ticket_sla_id > 0 AND " . TICKET_SLA_STAGE_SQL . " = 1 THEN 1
                ELSE 2 END $order,
            $next_due $order, ticket_number DESC",
    ];
}

/** SQL: open, not parked, and the clock running now is close to its deadline. Needs tickets joined to ticket_statuses. */
function ticketSlaAtRiskSql() {
    return "(tickets.ticket_sla_id > 0 AND " . TICKET_OPEN_SQL . " AND COALESCE(ticket_statuses.ticket_status_pauses_sla, 0) = 0 AND " . TICKET_SLA_STAGE_SQL . " = 1)";
}

/** SQL: its first response was late - answered since or not. */
function ticketSlaResponseMissedSql() {
    return "(tickets.ticket_sla_id > 0 AND (tickets.ticket_response_sla_met <=> 0 OR tickets.ticket_response_sla_alert_stage = 2))";
}

/** Whose move: 'us', 'client', 'parked', or '' for a ticket that is done. From a row with ticket_last_spoke and ticket_status_pauses_sla. */
function ticketWhoseMove($row) {
    if (!ticketIsOpen($row)) {
        return '';
    }
    if (intval($row['ticket_status_pauses_sla'] ?? 0)) {
        return 'parked';
    }
    return ($row['ticket_last_spoke'] ?? null) === 'Public' ? 'client' : 'us';
}

/** Its first response was late, by the SLA - answered since or not. */
function ticketSlaResponseMissed($row) {
    return (string) ($row['ticket_response_sla_met'] ?? '') === '0' || intval($row['ticket_response_sla_alert_stage'] ?? 0) === 2;
}

/**
 * A breach recorded against its SLA, ticketSlaBreachedSql() in PHP: while
 * open, the clock running now - the first response's, then once answered the
 * resolution's - went past; once done, either did. It stands even while
 * paused - it already happened.
 */
function ticketSlaBreached($row) {
    if (!intval($row['ticket_sla_id'] ?? 0)) {
        return false;
    }
    $resolution_met_missed = (string) ($row['ticket_resolution_sla_met'] ?? '') === '0';
    if (!ticketIsOpen($row)) {
        return $resolution_met_missed || ticketSlaResponseMissed($row) || intval($row['ticket_resolution_sla_alert_stage'] ?? 0) === 2;
    }
    $stage = $row[empty($row['ticket_first_response_at']) ? 'ticket_response_sla_alert_stage' : 'ticket_resolution_sla_alert_stage'] ?? 0;
    return intval($stage) === 2 || $resolution_met_missed;
}

/**
 * Where its SLA stands: ['key' => breached | at_risk | paused | running |
 * met | missed | none, 'due' => the clock still running's deadline, 'what',
 * 'response_missed' => answered, but late]. While open it's the clock running
 * now, so a late first response, once sent, gives way to the resolution's.
 */
function ticketSlaState($row) {
    if (!intval($row['ticket_sla_id'] ?? 0)) {
        return ['key' => 'none'];
    }
    if (!ticketIsOpen($row)) {
        if (ticketSlaBreached($row)) {
            return ['key' => 'missed'];
        }
        $met = intval($row['ticket_response_sla_met'] ?? 0) && (empty($row['ticket_resolution_due_at']) || intval($row['ticket_resolution_sla_met'] ?? 0));
        return ['key' => $met ? 'met' : 'none'];
    }
    $responded = !empty($row['ticket_first_response_at']);
    $state = [
        'due' => $responded ? ($row['ticket_resolution_due_at'] ?? null) : ($row['ticket_response_due_at'] ?? null),
        'what' => $responded ? 'Resolution due' : 'First response due',
        'response_missed' => $responded && ticketSlaResponseMissed($row),
    ];
    if (ticketSlaBreached($row)) {
        return ['key' => 'breached'] + $state;
    }
    if (intval($row['ticket_status_pauses_sla'] ?? 0)) {
        return ['key' => 'paused'] + $state;
    }
    // Past its deadline is a breach whether or not cron has got round to marking it
    if (!empty($state['due']) && strtotime($state['due']) < time()) {
        return ['key' => 'breached'] + $state;
    }
    if (intval($row[$responded ? 'ticket_resolution_sla_alert_stage' : 'ticket_response_sla_alert_stage'] ?? 0) === 1) {
        return ['key' => 'at_risk'] + $state;
    }
    return ['key' => empty($state['due']) ? 'none' : 'running'] + $state;
}

/** The SLA as a small pill - '' when there is nothing to say. */
function ticketSlaPill($sla) {
    $late = !empty($sla['response_missed']) ? ' - the first response was late' : '';
    $due = !empty($sla['due']) ? ' title="' . escapeHtml($sla['what'] . ' ' . formatDateTime($sla['due']) . $late) . '"' : '';
    switch ($sla['key']) {
        case 'breached':
            return '<span class="badge rounded-pill text-bg-danger"' . $due . '><i class="fas fa-stopwatch me-1"></i>Breached</span>';
        case 'at_risk':
            return '<span class="badge rounded-pill text-bg-warning"' . $due . '><i class="fas fa-stopwatch me-1"></i>' . (!empty($sla['due']) ? timeAgo($sla['due']) : 'At risk') . '</span>';
        case 'paused':
            return '<span class="badge rounded-pill text-bg-secondary" title="The SLA clock is paused in this status"><i class="fas fa-pause me-1"></i>Paused</span>';
        case 'running':
            return '<span class="badge rounded-pill bg-body-secondary text-body-secondary fw-normal"' . $due . '><i class="fas fa-stopwatch me-1"></i>' . timeAgo($sla['due']) . '</span>';
        case 'met':
            return '<span class="badge rounded-pill bg-success-subtle text-success-emphasis fw-normal"><i class="fas fa-check me-1"></i>SLA met</span>';
        case 'missed':
            return '<span class="badge rounded-pill bg-danger-subtle text-danger-emphasis fw-normal"><i class="fas fa-stopwatch me-1"></i>SLA missed</span>';
    }
    // No clock running now - an SLA with no resolution target - but it was answered late
    if (!empty($sla['response_missed'])) {
        return '<span class="badge rounded-pill bg-danger-subtle text-danger-emphasis fw-normal" title="The first response was late"><i class="fas fa-stopwatch me-1"></i>Response missed</span>';
    }
    return '';
}

/** Its own due date, for an open ticket: ['key' => overdue | soon (a day or less) | later, 'at'], or null. */
function ticketDueState($row) {
    if (empty($row['ticket_due_at']) || !ticketIsOpen($row)) {
        return null;
    }
    $left = strtotime($row['ticket_due_at']) - time();
    return ['key' => $left < 0 ? 'overdue' : ($left <= 86400 ? 'soon' : 'later'), 'at' => $row['ticket_due_at']];
}

function ticketDuePill($due) {
    if (!$due) {
        return '';
    }
    $title = ' title="Due ' . escapeHtml(date('M j, Y g:i A', strtotime($due['at']))) . '"';
    if ($due['key'] === 'overdue') {
        return '<span class="badge rounded-pill text-bg-danger"' . $title . '><i class="far fa-calendar-times me-1"></i>Due ' . timeAgo($due['at']) . '</span>';
    }
    return '<span class="badge rounded-pill ' . ($due['key'] === 'soon' ? 'text-bg-warning' : 'bg-body-secondary text-body-secondary fw-normal') . '"' . $title . '><i class="far fa-calendar me-1"></i>Due ' . timeAgo($due['at']) . '</span>';
}

/** The edge a row or card gets: danger (late), warning (close to it) or ''. */
function ticketAttention($sla, $due) {
    if ($sla['key'] === 'breached' || ($due['key'] ?? '') === 'overdue') {
        return 'danger';
    }
    if ($sla['key'] === 'at_risk' || ($due['key'] ?? '') === 'soon') {
        return 'warning';
    }
    return '';
}

/** The last reply on each of these tickets, any kind, with who wrote it - [ticket id => row]. */
function ticketLastReplies(array $ticket_ids) {
    global $mysqli;
    $ids = implode(',', array_filter(array_map('intval', $ticket_ids)));
    if ($ids === '') {
        return [];
    }
    $sql = mysqli_query($mysqli, "SELECT ticket_reply_ticket_id, ticket_reply_type, ticket_reply_created_at, ticket_reply_by,
            " . ticketReplyAuthorSql() . ", contact_photo, contact_client_id, user_name, user_avatar
        FROM ticket_replies
        LEFT JOIN users ON ticket_reply_type <> 'Client' AND ticket_reply_by = user_id
        LEFT JOIN contacts ON ticket_reply_type = 'Client' AND ticket_reply_by = contact_id
        WHERE ticket_reply_id IN (SELECT MAX(ticket_reply_id) FROM ticket_replies
            WHERE ticket_reply_ticket_id IN ($ids) AND ticket_reply_archived_at IS NULL GROUP BY ticket_reply_ticket_id)");
    $rows = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $rows[intval($row['ticket_reply_ticket_id'])] = $row;
    }
    return $rows;
}

/** Tasks on each of these tickets - [ticket id => [done, all]]. */
function ticketTaskCounts(array $ticket_ids) {
    global $mysqli;
    $ids = implode(',', array_filter(array_map('intval', $ticket_ids)));
    if ($ids === '') {
        return [];
    }
    $sql = mysqli_query($mysqli, "SELECT task_ticket_id, COUNT(task_id) AS task_count, SUM(task_completed_at IS NOT NULL) AS done_count
        FROM tasks WHERE task_ticket_id IN ($ids) GROUP BY task_ticket_id");
    $counts = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $counts[intval($row['task_ticket_id'])] = [intval($row['done_count']), intval($row['task_count'])];
    }
    return $counts;
}

/** A small bar and "2/5" for a ticket's tasks - '' when it has none. */
function ticketTasksHtml($counts) {
    if (!$counts || !$counts[1]) {
        return '';
    }
    [$done, $all] = $counts;
    $percent = round($done / $all * 100);
    return '<span class="itflow-ticket-tasks" title="' . "$done of $all tasks done" . '">'
        . '<span class="progress" role="progressbar" aria-valuenow="' . $percent . '" aria-valuemin="0" aria-valuemax="100"><span class="progress-bar ' . ($done === $all ? 'bg-success' : 'bg-secondary') . '" style="width: ' . $percent . '%"></span></span>'
        . "$done/$all</span>";
}

/**
 * The last reply as one line - when, and who - with an icon for which way it
 * went. The whole thing is what the list's Activity column and the board's
 * cards show.
 */
function ticketActivityHtml($reply, $row) {
    if (!$reply) {
        $created = $row['ticket_created_at'];
        return '<span class="text-body-secondary" title="Opened ' . escapeHtml($created) . '"><i class="far fa-fw fa-clock me-1"></i>No replies</span>';
    }
    $type = $reply['ticket_reply_type'];
    $who = $type === 'Client' ? ($reply['contact_name'] ?? '') : ($reply['user_name'] ?? '');
    $icons = [
        'Client' => ['fa-reply text-warning', 'The client replied'],
        'Public' => ['fa-paper-plane text-body-secondary', 'We replied'],
        'Internal' => ['fa-sticky-note text-body-secondary', 'Internal note'],
    ];
    [$icon, $label] = $icons[$type] ?? $icons['Internal'];
    return '<span title="' . escapeHtml($label . ($who !== '' ? " - $who" : '') . ', ' . formatDateTime($reply['ticket_reply_created_at'])) . '">'
        . '<i class="fas fa-fw ' . $icon . ' me-1"></i>' . timeAgo($reply['ticket_reply_created_at']) . '</span>'
        . ($who !== '' ? '<div class="small text-body-secondary text-truncate itflow-ticket-who">' . escapeHtml($who) . '</div>' : '');
}

/** Where it came in from, as an icon - '' for one an agent raised. */
function ticketSourceIcon($source) {
    $icons = ['Email' => ['fa-envelope', 'Came in by email'], 'Portal' => ['fa-globe', 'Raised in the client portal'],
        'Recurring' => ['fa-redo-alt', 'Raised by a recurring ticket'], 'API' => ['fa-plug', 'Raised through the API'],
        'Project' => ['fa-project-diagram', 'From a project template'], 'Text' => ['fa-sms', 'Came in by text'], 'RMM' => ['fa-laptop-medical', 'Opened by an RMM alert'],
        'Phone' => ['fa-phone', 'From a phone call'], 'Managed' => ['fa-network-wired', 'Opened by a problem on a managed instance']];
    foreach ($icons as $match => [$icon, $title]) {
        if (stripos((string) $source, $match) !== false) {
            return '<i class="fas fa-fw ' . $icon . '" title="' . $title . '"></i>';
        }
    }
    return '';
}

/*
 * ---------- recurring tickets ----------
 */

/** One recurring ticket by id, with its client - raw, or null. */
function recurringTicketRow($recurring_ticket_id) {
    global $mysqli;
    $recurring_ticket_id = intval($recurring_ticket_id);
    if (!$recurring_ticket_id) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT recurring_tickets.*, client_name FROM recurring_tickets
        LEFT JOIN clients ON client_id = recurring_ticket_client_id
        WHERE recurring_ticket_id = $recurring_ticket_id LIMIT 1"));
    return $row ?: null;
}

/** A frequency as posted, or '' when it isn't one. */
function recurringTicketFrequency($frequency) {
    foreach (array_keys(RECURRING_TICKET_FREQUENCIES) as $known) {
        if (strcasecmp(trim((string) $frequency), $known) === 0) {
            return $known;
        }
    }
    return '';
}

/**
 * The next run after $after (today by default), stepping from the run that
 * was due. Month-based schedules keep to the day of the month the run that
 * was due fell on - except when that was a shorter month's last day standing
 * in for a later one: one that started ($anchor) on the 31st runs on the last
 * day of shorter months and back on the 31st after, rather than drifting.
 * Missed runs are stepped over, not raised one by one. With a weekday rule
 * ($by_day, "3WE") month-based ones land on that weekday of the month instead.
 */
function recurringTicketNextRun($due, $frequency, $anchor = '', $after = '', $by_day = '') {
    $frequency = recurringTicketFrequency($frequency) ?: 'Monthly';
    $step = RECURRING_TICKET_FREQUENCIES[$frequency];
    $after = $after !== '' ? $after : date('Y-m-d');
    $date = DateTime::createFromFormat('!Y-m-d', substr((string) $due, 0, 10)) ?: new DateTime('today');
    $by_day = isset($step['months']) ? byDayRule($by_day) : '';
    $anchor_date = DateTime::createFromFormat('!Y-m-d', substr((string) $anchor, 0, 10));
    $anchor_day = intval($date->format('j'));
    if ($anchor_date && intval($anchor_date->format('j')) > $anchor_day && $anchor_day === intval($date->format('t'))) {
        $anchor_day = intval($anchor_date->format('j'));
    }
    $guard = 0;
    do {
        if (isset($step['days'])) {
            $date->modify('+' . $step['days'] . ' days');
        } else {
            $year = intval($date->format('Y'));
            $month = intval($date->format('n')) + $step['months'];
            $year += intdiv($month - 1, 12);
            $month = ($month - 1) % 12 + 1;
            if ($by_day !== '') {
                $date = DateTime::createFromFormat('!Y-m-d', byDayDate($year, $month, $by_day));
                continue;
            }
            $days_in_month = intval(date('t', mktime(0, 0, 0, $month, 1, $year)));
            $date->setDate($year, $month, min($anchor_day, $days_in_month));
        }
    } while ($date->format('Y-m-d') <= $after && ++$guard < 5000);
    return $date->format('Y-m-d');
}

/** When in the week or month it comes round, in words - "on Mondays", "on the 15th", "on the last day of the month". */
function recurringTicketCadenceText($row) {
    $frequency = recurringTicketFrequency($row['recurring_ticket_frequency'] ?? '') ?: 'Monthly';
    $next = DateTime::createFromFormat('!Y-m-d', substr((string) ($row['recurring_ticket_next_run'] ?? ''), 0, 10));
    if (!$next) {
        return '';
    }
    $step = RECURRING_TICKET_FREQUENCIES[$frequency];
    if (isset($step['days'])) {
        return $step['days'] === 7 ? 'on ' . $next->format('l') . 's' : ($step['days'] === 14 ? 'every other ' . $next->format('l') : 'every three days');
    }
    $by_day = byDayText($row['recurring_ticket_by_day'] ?? '');
    if ($by_day !== '') {
        return 'on ' . $by_day . ($frequency === 'Annually' ? ' of ' . $next->format('F') : '');
    }
    $day = intval($next->format('j'));
    $start = DateTime::createFromFormat('!Y-m-d', substr((string) ($row['recurring_ticket_start_date'] ?? ''), 0, 10));
    if ($start && intval($start->format('j')) > $day && $day === intval($next->format('t'))) {
        $day = intval($start->format('j'));
    }
    if ($day >= 31 || ($day >= 29 && $day === intval($next->format('t')) && (!$start || intval($start->format('j')) >= 31))) {
        return 'on the last day of the month';
    }
    $suffix = ($day % 100 >= 11 && $day % 100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$day % 10] ?? 'th');
    return "on the $day$suffix";
}

/** Is a recurring ticket paused? */
function recurringTicketPaused($row) {
    return !empty($row['recurring_ticket_paused_at']);
}

/** When it runs next, in words - "Today", "Tomorrow", "In 3 days", "Missed - was due 2 days ago", or "Paused". */
function recurringTicketNextRunText($row) {
    if (recurringTicketPaused($row)) {
        return ['text' => 'Paused', 'tone' => 'secondary', 'icon' => 'fa-pause'];
    }
    $next = DateTime::createFromFormat('!Y-m-d', substr((string) $row['recurring_ticket_next_run'], 0, 10));
    if (!$next) {
        return ['text' => 'Not scheduled', 'tone' => 'secondary', 'icon' => 'fa-question'];
    }
    $days = intval((new DateTime('today'))->diff($next)->format('%r%a'));
    if ($days < 0) {
        return ['text' => 'Missed - was due ' . ($days === -1 ? 'yesterday' : abs($days) . ' days ago'), 'tone' => 'danger', 'icon' => 'fa-exclamation-triangle'];
    }
    if ($days === 0) {
        return ['text' => 'Today', 'tone' => 'warning', 'icon' => 'fa-clock'];
    }
    if ($days === 1) {
        return ['text' => 'Tomorrow', 'tone' => 'info', 'icon' => 'fa-clock'];
    }
    return ['text' => $days <= 14 ? "In $days days" : timeAgo($next->format('Y-m-d')), 'tone' => $days <= 7 ? 'info' : 'success', 'icon' => 'fa-calendar-alt'];
}

/** The next run as a soft pill. */
function recurringTicketNextRunPill($row) {
    $state = recurringTicketNextRunText($row);
    $tone = $state['tone'];
    return '<span class="badge rounded-pill bg-' . $tone . '-subtle text-' . $tone . '-emphasis border border-' . $tone . '-subtle fw-normal" title="' . formatDate($row['recurring_ticket_next_run']) . '">'
        . '<i class="fas ' . $state['icon'] . ' me-1"></i>' . escapeHtml($state['text']) . '</span>';
}

/**
 * Raise the ticket a recurring ticket describes, now: its subject, details,
 * priority, category, agent, contact, asset and other assets, billing and
 * tasks, with the SLA applied, the client told (when general notifications
 * are on) and the new-ticket address told. $by is who did it, for the audit
 * log. Does not move the next run - the caller does. The new ticket's id, or 0.
 */
function recurringTicketRaise($recurring_ticket_id, $by = 'Cron') {
    global $mysqli, $config_ticket_client_general_notifications;

    $row = recurringTicketRow($recurring_ticket_id);
    if (!$row) {
        return 0;
    }

    // The settings, read here: the cron keeps its own copies SQL-escaped, the pages don't
    $settings = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_ticket_prefix, config_ticket_from_email, config_ticket_from_name,
        config_ticket_new_ticket_notification_email, config_ticket_client_general_notifications, config_smtp_provider FROM settings WHERE company_id = 1"));
    $config_ticket_prefix = $settings['config_ticket_prefix'] ?? '';
    $config_ticket_from_email = $settings['config_ticket_from_email'] ?? '';
    $config_ticket_from_name = $settings['config_ticket_from_name'] ?? '';
    $config_ticket_new_ticket_notification_email = $settings['config_ticket_new_ticket_notification_email'] ?? '';
    $config_ticket_client_general_notifications = intval($settings['config_ticket_client_general_notifications'] ?? 0);
    $config_smtp_provider = $settings['config_smtp_provider'] ?? '';
    $recurring_ticket_id = intval($row['recurring_ticket_id']);
    $client_id = intval($row['recurring_ticket_client_id']);
    $subject = escapeSql($row['recurring_ticket_subject']);
    $details = mysqli_real_escape_string($mysqli, (string) $row['recurring_ticket_details']);
    $priority = escapeSql(ticketPriority($row['recurring_ticket_priority']));
    $frequency = strtolower((string) $row['recurring_ticket_frequency']);
    // An internal one's are internal, and your own company's record's our own work - never billable (functions/ticket_internal.php)
    $billable = $client_id && !clientIsOwn($client_id) ? intval($row['recurring_ticket_billable']) : 0;
    $created_by = intval($row['recurring_ticket_created_by']);
    $assigned_to = ticketAgentId($row['recurring_ticket_assigned_to']);
    // What it links to has to still be the client's
    $contact_id = ticketClientOwnedId('contact', $row['recurring_ticket_contact_id'], $client_id);
    $asset_id = ticketClientOwnedId('asset', $row['recurring_ticket_asset_id'], $client_id);
    $category_id = ticketCategoryId($row['recurring_ticket_category']);
    $ticket_status = $assigned_to ? TICKET_STATUS_OPEN : TICKET_STATUS_NEW;
    $url_key = randomString(32);
    $prefix = escapeSql($config_ticket_prefix);

    // Atomically increment and get the new ticket number
    mysqli_query($mysqli, "UPDATE settings SET config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number), config_ticket_next_number = config_ticket_next_number + 1 WHERE company_id = 1");
    $ticket_number = mysqli_insert_id($mysqli);

    mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$prefix', ticket_number = $ticket_number, ticket_source = 'Recurring', ticket_subject = '$subject',
        ticket_details = '$details', ticket_priority = '$priority', ticket_status = $ticket_status, ticket_billable = $billable, ticket_url_key = '$url_key',
        ticket_created_by = $created_by, ticket_assigned_to = $assigned_to, ticket_contact_id = $contact_id, ticket_client_id = $client_id" . ticketInternalSql($client_id) . ",
        ticket_asset_id = $asset_id, ticket_category = $category_id, ticket_recurring_ticket_id = $recurring_ticket_id");
    $ticket_id = mysqli_insert_id($mysqli);
    if (!$ticket_id) {
        return 0;
    }
    applyTicketSla($ticket_id);

    // Its other assets that are still the client's, and its tasks
    mysqli_query($mysqli, "INSERT IGNORE INTO ticket_assets (ticket_id, asset_id)
        SELECT $ticket_id, recurring_ticket_assets.asset_id FROM recurring_ticket_assets
        JOIN assets ON assets.asset_id = recurring_ticket_assets.asset_id AND asset_client_id = $client_id
        WHERE recurring_ticket_id = $recurring_ticket_id AND recurring_ticket_assets.asset_id <> $asset_id");
    addTasksFromRecurringTicket($ticket_id, $recurring_ticket_id);

    // The template it was made from, kept for the template's use, the answers it was given for
    // what the template asks, and its [Client], [Month] and the like filled in - every time
    // it is raised (functions/ticket_template.php)
    $template_id = intval($row['recurring_ticket_ticket_template_id'] ?? 0);
    if ($template_id && ticketTemplateRow($template_id)) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_template_id = $template_id WHERE ticket_id = $ticket_id");
    }
    $fill_ins = ticketFillInsStored('recurring_ticket', $recurring_ticket_id);
    if ($fill_ins) {
        ticketFillInsStore('ticket', $ticket_id, $fill_ins);
    }
    ticketPlaceholdersFill($ticket_id);

    logAudit("Ticket", "Create", escapeSql($by) . " created recurring $frequency ticket $prefix$ticket_number - $subject", $client_id, $ticket_id);
    triggerCustomAction('ticket_create', $ticket_id);

    // The client is told (when general notifications are on) - the contact alone
    $new = ticketRow($ticket_id);
    if (intval($config_ticket_client_general_notifications) === 1 && $new) {
        ticketMailSend($ticket_id, ticketEmailContent($new, 'created', ['how' => 'scheduled']), ['kind' => 'created', 'to_ccs' => false]);
    }

    // The new-ticket address (Admin > Ticket), when there is one
    ticketMailNewTicketAddress($ticket_id, 'scheduled');

    return $ticket_id;
}

/**
 * Raise a recurring ticket's ticket now and move its next run on: one step
 * past the run that was due, or past today when that was missed - so forcing
 * an early run takes the place of the next one, and nothing is raised twice.
 * The new ticket's id, or 0.
 */
function recurringTicketRunNow($row, $by) {
    global $mysqli;
    $recurring_ticket_id = intval($row['recurring_ticket_id']);
    $ticket_id = recurringTicketRaise($recurring_ticket_id, $by);
    if ($ticket_id) {
        $due = (string) $row['recurring_ticket_next_run'];
        // Booked for the day of the run it is for, at its time - when it has one
        recurringTicketBook($ticket_id, $recurring_ticket_id, $due);
        $next_run = recurringTicketNextRun($due, $row['recurring_ticket_frequency'], $row['recurring_ticket_start_date'], max(date('Y-m-d'), substr($due, 0, 10)), $row['recurring_ticket_by_day'] ?? '');
        mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_next_run = '$next_run' WHERE recurring_ticket_id = $recurring_ticket_id");
    }
    return $ticket_id;
}

/*
 * ---------- Recurring tickets booked at a time, and made ahead ----------
 * A recurring ticket with a time books each ticket it raises for its run day
 * at that time, remote or onsite, as the ticket's Schedule window does - the
 * same emails, calendar file, note and history. One made ahead is raised so
 * many days before its run - or before the 1st of the run's month, so every
 * run in a month is made on one day - and its next run stays the day the work
 * is for. The nightly job picks it up then (recurringTicketDueSql()).
 */

/** Whether the 3.7.7 update has run - the time, visit and days ahead on recurring tickets and invoices. */
function recurringAheadReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '3.7.7', '>=');
    }
    return $ready;
}

/** Whether a recurring ticket's repeat counts in months - only those may be made ahead of the 1st of the month. */
function recurringTicketMonthBased($frequency) {
    return isset(RECURRING_TICKET_FREQUENCIES[recurringTicketFrequency($frequency)]['months']);
}

/*
 * The weekday it repeats on (functions/by_day.php), as SQL for recurring_ticket_by_day - NULL is the
 * same date each time. $posted is the Repeats on choice when one was sent (null when not), kept only
 * when $date - the first or next run - falls on it; without one the rule it had ($current) follows the
 * run to $date. Only month-based repeats have one.
 */
function recurringTicketByDaySql($frequency, $date, $posted, $current = '') {
    if (!recurringTicketMonthBased($frequency)) {
        return 'NULL';
    }
    $rule = $posted !== null ? byDayForDate($posted, $date) : byDayFollow($current, $date);
    return $rule !== '' ? "'$rule'" : 'NULL';
}

/*
 * Days ahead as kept: up to 90, and short of one step of the repeat (a month
 * counts as 28 days), so the next run is never due before this one is made -
 * before the 1st of the month, up to 27.
 */
function recurringTicketLeadDays($days, $frequency, $mode = 'days') {
    $step = RECURRING_TICKET_FREQUENCIES[recurringTicketFrequency($frequency) ?: 'Monthly'];
    $most = $mode === 'month' ? 27 : min(90, (isset($step['days']) ? $step['days'] : 28 * $step['months']) - 1);
    return max(0, min(intval($days), $most));
}

/** The day a recurring ticket makes the ticket for a run on $run - Y-m-d. */
function recurringTicketMadeOn($row, $run) {
    $run = substr((string) $run, 0, 10);
    $days = intval($row['recurring_ticket_lead_days'] ?? 0);
    $from = ($row['recurring_ticket_lead_mode'] ?? '') === 'month' ? substr($run, 0, 8) . '01' : $run;
    return $days ? date('Y-m-d', strtotime("$from -$days days")) : $run;
}

/** For the nightly job - the recurring tickets to raise: due today or missed, or with the day come to make one ahead. */
function recurringTicketDueSql() {
    if (!recurringAheadReady()) {
        return "recurring_ticket_next_run <= CURDATE()";
    }
    return "(recurring_ticket_next_run <= CURDATE() OR (recurring_ticket_lead_days > 0 AND DATE_SUB(IF(recurring_ticket_lead_mode = 'month',
        DATE_FORMAT(recurring_ticket_next_run, '%Y-%m-01'), recurring_ticket_next_run), INTERVAL recurring_ticket_lead_days DAY) <= CURDATE()))";
}

/*
 * Book a ticket a recurring ticket raised for the run it is for ($run), at the
 * recurring ticket's time - today, for a run that was missed. Nothing without
 * a time. The nightly job has nobody signed in, so the history and note say
 * the recurring ticket booked it.
 */
function recurringTicketBook($ticket_id, $recurring_ticket_id, $run) {
    global $session_name;
    $recurring = recurringAheadReady() ? recurringTicketRow($recurring_ticket_id) : null;
    $ticket = $recurring && !empty($recurring['recurring_ticket_schedule_time']) ? ticketRow($ticket_id) : null;
    if (!$ticket) {
        return;
    }
    $day = max(date('Y-m-d'), substr((string) $run, 0, 10));
    $was = $session_name ?? null;
    if (empty($session_name)) {
        $GLOBALS['session_name'] = 'Recurring ticket';
    }
    try {
        $start = $day . ' ' . substr($recurring['recurring_ticket_schedule_time'], 0, 5) . ':00';
        $minutes = intval($recurring['recurring_ticket_schedule_minutes'] ?? 0) ?: CALENDAR_TICKET_MINUTES;
        ticketSetSchedule($ticket, $start, intval($recurring['recurring_ticket_schedule_onsite']), date('Y-m-d H:i:s', strtotime($start) + $minutes * 60));
    } finally {
        $GLOBALS['session_name'] = $was;
    }
}

/** "9:00 am for 2 hours onsite · made 3 days ahead", for the recurring tickets list. '' with neither. */
function recurringTicketAheadText($row) {
    $bits = [];
    if (!empty($row['recurring_ticket_schedule_time'])) {
        $minutes = intval($row['recurring_ticket_schedule_minutes'] ?? 0);
        $bits[] = date('g:i A', strtotime('2000-01-01 ' . $row['recurring_ticket_schedule_time'])) . ($minutes && $minutes !== CALENDAR_TICKET_MINUTES ? ' for ' . ticketScheduleLengthText($minutes) : '')
            . (intval($row['recurring_ticket_schedule_onsite']) ? ' onsite' : ' remote');
    }
    $days = intval($row['recurring_ticket_lead_days'] ?? 0);
    if ($days) {
        $bits[] = 'made ' . $days . ' day' . ($days === 1 ? '' : 's') . (($row['recurring_ticket_lead_mode'] ?? '') === 'month' ? ' before the 1st' : ' ahead');
    }
    return implode(' · ', $bits);
}

/**
 * For post handlers: the recurring ticket a request names, after the module
 * and client checks - or back with an error if it is gone. Sets the global
 * $client_id.
 */
function recurringTicketForRequest($recurring_ticket_id, $level) {
    global $client_id;
    enforceUserPermission('module_support', $level);
    $row = recurringTicketRow($recurring_ticket_id);
    if (!$row) {
        flashAlert('That recurring ticket no longer exists', 'error');
        redirect();
    }
    $client_id = intval($row['recurring_ticket_client_id']);
    if ($client_id) {
        enforceClientAccess();
    }
    return $row;
}

/** For post handlers: the recurring tickets a bulk action names (recurring_ticket_ids[]) - [id => row]. */
function recurringTicketsForBulk($level) {
    global $client_id;
    enforceUserPermission('module_support', $level);
    $rows = [];
    foreach (array_unique(array_map('intval', (array) ($_POST['recurring_ticket_ids'] ?? []))) as $recurring_ticket_id) {
        $row = recurringTicketRow($recurring_ticket_id);
        if (!$row) {
            continue;
        }
        $client_id = intval($row['recurring_ticket_client_id']);
        if ($client_id) {
            enforceClientAccess();
        }
        $rows[$recurring_ticket_id] = $row;
    }
    return $rows;
}

/** A date posted from a date field as Y-m-d, or '' when it isn't one. */
function recurringTicketDate($input) {
    $input = trim((string) $input);
    $date = DateTime::createFromFormat('!Y-m-d', $input);
    return $date && $date->format('Y-m-d') === $input && $input <= '2999-12-31' ? $input : '';
}

/** The next few runs from the next one - for showing what a schedule means. */
function recurringTicketUpcoming($row, $count = 3) {
    $runs = [];
    $date = substr((string) $row['recurring_ticket_next_run'], 0, 10);
    if (!recurringTicketDate($date)) {
        return $runs;
    }
    $runs[] = $date;
    while (count($runs) < $count) {
        $date = recurringTicketNextRun($date, $row['recurring_ticket_frequency'], $row['recurring_ticket_start_date'], $date, $row['recurring_ticket_by_day'] ?? '');
        $runs[] = $date;
    }
    return $runs;
}

/** The last ticket each of these recurring tickets raised, with its status - [recurring id => row]. */
function recurringTicketLastTickets(array $recurring_ticket_ids) {
    global $mysqli;
    $ids = array_values(array_unique(array_filter(array_map('intval', $recurring_ticket_ids))));
    if (!$ids) {
        return [];
    }
    $last = [];
    $sql = mysqli_query($mysqli, "SELECT ticket_recurring_ticket_id, MAX(ticket_id) FROM tickets WHERE ticket_recurring_ticket_id IN (" . implode(',', $ids) . ") GROUP BY ticket_recurring_ticket_id");
    while ($row = mysqli_fetch_row($sql)) {
        $last[intval($row[1])] = intval($row[0]);
    }
    if (!$last) {
        return [];
    }
    $rows = [];
    foreach (ticketRows('tickets.ticket_id IN (' . implode(',', array_keys($last)) . ')') as $row) {
        $rows[$last[intval($row['ticket_id'])]] = $row;
    }
    return $rows;
}

/*
 * ---------- scheduled work ----------
 * Booked from the ticket, or by dragging it on the calendar - both come here.
 */

/** Work out when a datetime-local value is - 'Y-m-d H:i:s', or '' when it isn't a date and time. */
function ticketScheduleValue($input) {
    $sql = ticketDueSql($input);
    return $sql === 'NULL' ? '' : trim($sql, "'");
}

/*
 * The scheduled-work emails, each with the calendar file - the invite, or its
 * cancellation: to the agent doing the work, and when client notifications
 * are on (Admin > Ticket) to the contact and the CCs. $row has the
 * ticket's id and, for a booking, location_address. With the booking's $start
 * and $end, the agent's email has the time on their own clock. $tell_client
 * false leaves the contact and CCs out of it (Dispatch). An agent whose own
 * calendar is synced isn't sent the booking's file - it is in their calendar
 * already (functions/calendar_sync.php); a cancellation still carries it.
 */
function ticketMailSchedule($row, $cal_str, $cancelled, $when_text, $start = null, $end = null, $tell_client = true) {
    global $config_ticket_client_general_notifications;
    $ticket = ticketRow($row['ticket_id']);
    if (!$ticket || !emailReady()) {
        return;
    }
    $reference = ticketReference($ticket);
    $opts = ['cancelled' => $cancelled, 'when' => $when_text, 'where' => (string) ($row['location_address'] ?? '')];
    $subject = ($cancelled ? 'Ticket Schedule Cancelled' : 'Ticket Scheduled') . " - [$reference] - " . $ticket['ticket_subject'];
    if ($agent = ticketMailAgent($ticket['ticket_assigned_to'])) {
        emailQueue([$agent + ['footnote' => "You get this as the agent $reference is assigned to."]], $subject,
            ticketAgentEmailContent($ticket, 'scheduled', ['when' => $start ? timezoneWhenFor($start, $end, $ticket['ticket_assigned_to']) : $when_text] + $opts),
            ['from' => ticketEmailFrom()] + ($cancelled || !calendarSyncOn($ticket['ticket_assigned_to']) ? ['cal_str' => $cal_str] : []));
    }
    if ($tell_client && intval($config_ticket_client_general_notifications) === 1) {
        ticketMailSend($ticket['ticket_id'], ticketEmailContent($ticket, 'scheduled', $opts), ['cal_str' => $cal_str]);
    }
}

/*
 * Booked work given to another agent: the one who had it ($row, the ticket as it
 * was) is sent the calendar file's cancellation, so it comes off their calendar -
 * the new agent is sent the booking as it is made again (ticketSetSchedule()).
 */
function ticketMailScheduleAgentCancelled(array $row) {
    if (empty($row['ticket_schedule']) || !emailReady() || !($agent = ticketMailAgent($row['ticket_assigned_to']))) {
        return;
    }
    $ticket = ticketRow($row['ticket_id']);
    if (!$ticket) {
        return;
    }
    $reference = ticketReference($ticket);
    $cal_str = createiCalStrCancel($row['ticket_schedule'], intval($ticket['ticket_number']) . ": " . $ticket['client_name'] . " - " . $ticket['ticket_subject'], getTicketCalendarUid($ticket['ticket_id']));
    emailQueue([$agent + ['footnote' => "You get this because $reference was booked with you and has gone to someone else."]],
        "Ticket Schedule Cancelled - [$reference] - " . $ticket['ticket_subject'],
        ticketAgentEmailContent($ticket, 'scheduled', ['cancelled' => true, 'handed_over' => true, 'when' => '', 'where' => '']), ['from' => ticketEmailFrom(), 'cal_str' => $cal_str]);
}

/** What the booking emails and the calendar file need of a ticket - the site is the ticket's location, else its contact's. */
function ticketScheduleRow($ticket_id) {
    global $mysqli;
    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_details, ticket_client_id, client_name,
            contact_name, contact_email, user_name, user_email, location_address
        FROM tickets
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN locations ON location_id = IF(ticket_location_id > 0, ticket_location_id, " . contactOnlyLocationSql() . ")
        LEFT JOIN users ON ticket_assigned_to = user_id
        WHERE tickets.ticket_id = " . intval($ticket_id))) ?: [];
}

/*
 * ---------- How long booked work takes ----------
 * Booked work has an end as well as a start (tickets.ticket_schedule_end, 3.8.2),
 * in company time. A booking without one - from before, or made without a
 * length - takes the usual CALENDAR_TICKET_MINUTES. Bookings are under a day.
 */

/** Whether the 3.8.2 update has run - a booking's end, and how long a recurring ticket books. */
function ticketScheduleEndReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '3.8.2', '>=');
    }
    return $ready;
}

/** When booked work starting at $start ends - $end when it is after the start, else the usual length later. 'Y-m-d H:i:s', or null without a start. */
function ticketScheduleEnd($start, $end = null) {
    if (empty($start)) {
        return null;
    }
    if (!empty($end) && strtotime($end) > strtotime($start)) {
        return date('Y-m-d H:i:s', strtotime($end));
    }
    return date('Y-m-d H:i:s', strtotime($start) + CALENDAR_TICKET_MINUTES * 60);
}

/** How long booked work takes, in minutes. */
function ticketScheduleMinutes($start, $end = null) {
    return empty($start) ? CALENDAR_TICKET_MINUTES : intval(round((strtotime(ticketScheduleEnd($start, $end)) - strtotime($start)) / 60));
}

/** A length as posted, in minutes - 15 to a day, else the usual. */
function ticketScheduleMinutesValue($input) {
    $minutes = intval($input);
    return $minutes > 0 ? max(15, min(24 * 60, $minutes)) : CALENDAR_TICKET_MINUTES;
}

/** The lengths offered when booking work, minutes => label - with $keep added when it isn't one of them. */
function ticketScheduleLengths($keep = 0) {
    $lengths = [];
    foreach ([15, 30, 45, 60, 90, 120, 150, 180, 240, 300, 360, 420, 480] as $minutes) {
        $lengths[$minutes] = ticketScheduleLengthText($minutes);
    }
    $keep = intval($keep);
    if ($keep > 0 && !isset($lengths[$keep])) {
        $lengths[$keep] = ticketScheduleLengthText($keep);
        ksort($lengths);
    }
    return $lengths;
}

/** "1h 30m", "45m" - how every length of time is written. */
function ticketScheduleLengthText($minutes) {
    $minutes = intval($minutes);
    $hours = intdiv($minutes, 60);
    $rest = $minutes % 60;
    return trim(($hours ? "{$hours}h" : '') . ($rest ? " {$rest}m" : ''));
}

/** "Tuesday, Oct 20, 2026, 1:00 PM - 3:00 PM" - both dates when it runs past midnight. */
function ticketScheduleWhenText($start, $end = null) {
    $end = ticketScheduleEnd($start, $end);
    $from = strtotime($start);
    $to = strtotime($end);
    return date('l, M j, Y, g:i A', $from) . ' - ' . (date('Y-m-d', $from) === date('Y-m-d', $to) ? date('g:i A', $to) : date('l, M j, Y, g:i A', $to));
}

/** "Oct 20, 2026 · 1:00 PM - 3:00 PM", for the ticket page - on the viewer's own clock, with its zone, when they work away from the company's. */
function ticketScheduleShortText($start, $end = null) {
    $end = ticketScheduleEnd($start, $end);
    $zone = '';
    if (timezoneShifted()) {
        [$start, $end, $zone] = [timezoneToView($start), timezoneToView($end), ' ' . timezoneAbbr(timezoneView())];
    }
    $from = strtotime($start);
    $to = strtotime($end);
    return date('M j, Y · g:i A', $from) . ' - ' . (date('Y-m-d', $from) === date('Y-m-d', $to) ? date('g:i A', $to) : date('M j, g:i A', $to)) . $zone;
}

/*
 * SQL: a ticket's booking overlaps $from - $to - not only starting in it, so
 * one from 10 PM to 1 AM shows on both days. Bookings are under a day, so the
 * start is looked for from a day before (and the ticket_schedule index used).
 */
function ticketScheduleOverlapSql($from, $to) {
    $from = escapeSql($from);
    $to = escapeSql($to);
    $end = ticketScheduleEndReady() ? 'IF(ticket_schedule_end > ticket_schedule, ticket_schedule_end, NULL)' : 'NULL';
    return "(ticket_schedule BETWEEN DATE_SUB('$from', INTERVAL 1 DAY) AND '$to'
        AND COALESCE($end, DATE_ADD(ticket_schedule, INTERVAL " . intval(CALENDAR_TICKET_MINUTES) . " MINUTE)) > '$from')";
}

/*
 * An agent's other open work that overlaps $start - $end, as plain text lines:
 * their booked tickets, the timed calendar events they are on, their
 * bookings helping on other tickets, and the appointments in their own
 * calendar when it is synced (functions/calendar_sync.php). A ticket for
 * a client the agent booking it can't see is only said to be there.
 */
function ticketScheduleConflicts($user_id, $start, $end, $ticket_id = 0) {
    global $mysqli;
    $user_id = intval($user_id);
    $ticket_id = intval($ticket_id);
    if (!$user_id || empty($start)) {
        return [];
    }
    $start = date('Y-m-d H:i:s', strtotime($start));
    $end = ticketScheduleEnd($start, $end);
    $conflicts = [];
    $sql = mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number, ticket_subject, ticket_client_id, ticket_schedule" . (ticketScheduleEndReady() ? ', ticket_schedule_end' : ', NULL AS ticket_schedule_end') . "
        FROM tickets WHERE ticket_assigned_to = $user_id AND ticket_id <> $ticket_id AND " . ticketScheduleOverlapSql($start, $end) . " AND ticket_schedule < '" . escapeSql($end) . "'
        AND ticket_resolved_at IS NULL AND ticket_closed_at IS NULL AND ticket_archived_at IS NULL ORDER BY ticket_schedule");
    while ($row = mysqli_fetch_assoc($sql)) {
        // Only when someone is signed in - the nightly job books recurring tickets with nobody's client access to check
        $hidden = !empty($GLOBALS['session_user_id']) && intval($row['ticket_client_id']) && !hasClientAccess($row['ticket_client_id']);
        $what = $hidden ? 'Another booking (a client you can\'t see)' : ticketReference($row) . ' - ' . $row['ticket_subject'];
        $conflicts[] = $what . ' @ ' . date('g:i A', strtotime($row['ticket_schedule'])) . '-' . date('g:i A', strtotime(ticketScheduleEnd($row['ticket_schedule'], $row['ticket_schedule_end'])));
    }
    if (function_exists('calendarEventItems') && function_exists('calendarList')) {
        foreach (calendarEventItems(array_keys(calendarList()), $start, $end, ['client_id' => 0, 'user_id' => $user_id]) as $item) {
            if (empty($item['allDay']) && !empty($item['end']) && $item['end'] > $start && $item['start'] < $end) {
                $conflicts[] = $item['title'] . ' @ ' . date('g:i A', strtotime($item['start'])) . '-' . date('g:i A', strtotime($item['end']));
            }
        }
    }
    // Tickets they are helping on (functions/ticket_helpers.php), and their own calendar's appointments
    return array_merge($conflicts, ticketHelperConflicts($user_id, $start, $end, $ticket_id), calendarSyncBusyConflicts($user_id, $start, $end));
}

/*
 * The calendar file for the work booked on a ticket (ticketScheduleRow()) at
 * $schedule, to $end - the one the booking emails carry, and Add to calendar
 * on the guest ticket page. The UID is the ticket's, so either one updates the
 * same event in the calendar.
 */
function ticketScheduleIcs(array $row, $schedule, $end = null) {
    global $config_base_url;
    $ticket_id = intval($row['ticket_id'] ?? 0);
    $subject = intval($row['ticket_number'] ?? 0) . ": " . ($row['client_name'] ?? '') . " - " . ($row['ticket_subject'] ?? '');
    $description = mb_substr(strip_tags((string) ($row['ticket_details'] ?? '')), 0, 100) . " - https://$config_base_url/client/ticket.php?id=$ticket_id";
    return createiCalStr($schedule, $subject, $description, (string) ($row['location_address'] ?? ''), getTicketCalendarUid($ticket_id), ticketScheduleEnd($schedule, $end));
}

/**
 * Book the work on a ticket for $schedule ('Y-m-d H:i:s') to $end (the usual
 * length when none), onsite or remote: the agent, the contact and the CCs
 * are emailed with the calendar file, and it is a line in its history. Helpers
 * who follow the lead are sent the new time. $tell_client false leaves the
 * contact and CCs out of it. Returns ['when_text' => ..., 'conflicts' =>
 * the same agent's - and those helpers' - other work at that time, as plain
 * text (ticketScheduleConflicts())].
 */
function ticketSetSchedule(array $row, $schedule, $onsite, $end = null, $tell_client = true) {
    global $mysqli, $session_name;
    $ticket_id = intval($row['ticket_id']);
    $client_id = intval($row['ticket_client_id']);
    $onsite = $onsite ? 1 : 0;
    $schedule = date('Y-m-d H:i:s', strtotime($schedule));
    $end = ticketScheduleEnd($schedule, $end);

    mysqli_query($mysqli, "UPDATE tickets SET ticket_schedule = '" . escapeSql($schedule) . "'" . (ticketScheduleEndReady() ? ", ticket_schedule_end = '" . escapeSql($end) . "'" : '') . ", ticket_onsite = $onsite WHERE ticket_id = $ticket_id");

    // The same agent's other work at that time
    $conflicts = ticketScheduleConflicts($row['ticket_assigned_to'], $schedule, $end, $ticket_id);

    // Who to tell, with the calendar file
    $mail_row = ticketScheduleRow($ticket_id);
    $cal_str = ticketScheduleIcs($mail_row, $schedule, $end);
    $when_text = ticketScheduleWhenText($schedule, $end);
    ticketMailSchedule($mail_row, $cal_str, false, $when_text, $schedule, $end, $tell_client);

    // The agents helping at the same time move with it, and are sent the new time (functions/ticket_helpers.php)
    $conflicts = array_merge($conflicts, ticketHelpersLeadMoved($ticket_id));

    // A line in its history, among the replies - not a note as well
    logTicketHistory($ticket_id, "$session_name scheduled the work for " . escapeSql($when_text) . ($onsite ? ' (onsite)' : ' (remote)'));
    logAudit("Ticket", "Edit", "$session_name scheduled ticket " . escapeSql(ticketReference($row)) . " for " . escapeSql($when_text), $client_id, $ticket_id);
    triggerCustomAction('ticket_schedule', $ticket_id);

    return ['when_text' => $when_text, 'conflicts' => $conflicts];
}

/** Take the scheduled work off a ticket, cancelling the calendar file everyone was sent. */
function ticketCancelSchedule(array $row) {
    global $mysqli, $session_name;
    $ticket_id = intval($row['ticket_id']);
    $client_id = intval($row['ticket_client_id']);
    $old_schedule = $row['ticket_schedule'];

    mysqli_query($mysqli, "UPDATE tickets SET ticket_schedule = NULL" . (ticketScheduleEndReady() ? ', ticket_schedule_end = NULL' : '') . " WHERE ticket_id = $ticket_id");

    $mail_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id, client_name,
            contact_name, contact_email, user_name, user_email
        FROM tickets
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN users ON ticket_assigned_to = user_id
        WHERE tickets.ticket_id = $ticket_id"));
    $cal_subject = intval($mail_row['ticket_number']) . ": " . $mail_row['client_name'] . " - " . $mail_row['ticket_subject'];
    $cal_str = createiCalStrCancel($old_schedule, $cal_subject, getTicketCalendarUid($ticket_id));
    ticketMailSchedule($mail_row, $cal_str, true, '');
    ticketHelpersLeadCancelled($ticket_id, $old_schedule);

    logTicketHistory($ticket_id, "$session_name cancelled the scheduled work");
    logAudit("Ticket", "Edit", "$session_name cancelled the schedule of ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_id);
    triggerCustomAction('ticket_unschedule', $ticket_id);
}

/** Whether the 4.7.4 update has run - ticket_replies.ticket_reply_pinned_at, a reply pinned to the top of its ticket. */
function ticketPinsReady() {
    return defined('CURRENT_DATABASE_VERSION') && version_compare(CURRENT_DATABASE_VERSION, '4.7.4', '>=');
}
