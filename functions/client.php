<?php

/*
 * ITFlow - client-wide actions: archiving a client (Archive Client and Offboard), what
 * offboarding one stops (agent/modals/client/client_offboard.php, offboard_client), merging two,
 * and deleting one for good (clientDeleteForGood()).
 */
/*
 * ---------- offboarding (agent/modals/client/client_offboard.php, offboard_client) ----------
 * Everything that keeps working for a client after you stop working for them, counted - so the
 * Offboard window can say what each step will do, and the handler do just those.
 */
function clientOffboardCounts($client_id) {
    global $mysqli;
    $client_id = intval($client_id);
    $count = function ($sql) use ($mysqli) {
        $row = mysqli_fetch_row(mysqli_query($mysqli, $sql));
        return intval($row[0] ?? 0);
    };
    return [
        'portal' => $count("SELECT COUNT(contact_id) FROM contacts JOIN users ON user_id = contact_user_id AND user_type = 2
            WHERE contact_client_id = $client_id AND user_auth_method != ''"),
        'invites' => portalInvitesReady() ? count(portalInvitesWaiting($client_id)) : 0,
        'shares' => $count("SELECT COUNT(item_id) FROM shared_items WHERE item_client_id = $client_id AND item_ended_at IS NULL AND item_active = 1 AND item_expire_at > NOW()"),
        'recurring_invoices' => $count("SELECT COUNT(recurring_invoice_id) FROM recurring_invoices WHERE recurring_invoice_client_id = $client_id AND recurring_invoice_status = 1 AND recurring_invoice_archived_at IS NULL"),
        'recurring_tickets' => $count("SELECT COUNT(recurring_ticket_id) FROM recurring_tickets WHERE recurring_ticket_client_id = $client_id AND recurring_ticket_paused_at IS NULL"),
        'open_tickets' => $count("SELECT COUNT(ticket_id) FROM tickets WHERE ticket_client_id = $client_id AND " . TICKET_OPEN_SQL),
    ];
}

/**
 * Archive a client - as Archive Client and Offboard do: archived, its recurring invoices stopped,
 * and contract signing requests still out to it withdrawn. Returns how many were withdrawn.
 */
function clientArchiveNow($client_id) {
    global $mysqli;
    $client_id = intval($client_id);
    mysqli_query($mysqli, "UPDATE clients SET client_archived_at = NOW() WHERE client_id = $client_id");
    clientStopRecurringInvoices($client_id, 'Recurring Invoice inactive as client archived');
    // Nothing more is signed on their contracts - a request still out, or waiting on our countersignature, is withdrawn
    return contractSignatureWithdrawStale($client_id);
}

/** Stop a client's recurring invoices, each with a line in its history. Returns how many. */
function clientStopRecurringInvoices($client_id, $why) {
    global $mysqli;
    $client_id = intval($client_id);
    $why = escapeSql($why);
    $stopped = 0;
    $sql = mysqli_query($mysqli, "SELECT recurring_invoice_id FROM recurring_invoices WHERE recurring_invoice_client_id = $client_id AND recurring_invoice_status = 1");
    while ($row = mysqli_fetch_assoc($sql)) {
        $recurring_invoice_id = intval($row['recurring_invoice_id']);
        mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_status = 0 WHERE recurring_invoice_id = $recurring_invoice_id AND recurring_invoice_client_id = $client_id");
        mysqli_query($mysqli, "INSERT INTO history SET history_status = 0, history_description = '$why', history_recurring_invoice_id = $recurring_invoice_id");
        $stopped++;
    }
    return $stopped;
}

/*
 * ---------- merging duplicate clients (agent/modals/client/client_merge.php, merge_client) ----------
 * The same company added twice: everything one has goes to the other, and the one left is
 * archived, empty, as "Name (merged into Other)".
 */

/** [table, column] for every record that belongs to a client and simply moves - what exists here. */
function clientMergeTables() {
    global $mysqli;
    $tables = [
        ['contacts', 'contact_client_id'], ['locations', 'location_client_id'], ['assets', 'asset_client_id'],
        ['tickets', 'ticket_client_id'], ['recurring_tickets', 'recurring_ticket_client_id'], ['projects', 'project_client_id'],
        ['invoices', 'invoice_client_id'], ['recurring_invoices', 'recurring_invoice_client_id'], ['quotes', 'quote_client_id'],
        ['credits', 'credit_client_id'], ['contracts', 'contract_client_id'], ['revenues', 'revenue_client_id'],
        ['expenses', 'expense_client_id'], ['recurring_expenses', 'recurring_expense_client_id'], ['trips', 'trip_client_id'],
        ['documents', 'document_client_id'], ['folders', 'folder_client_id'], ['files', 'file_client_id'],
        ['credentials', 'credential_client_id'], ['domains', 'domain_client_id'], ['certificates', 'certificate_client_id'],
        ['networks', 'network_client_id'], ['racks', 'rack_client_id'], ['software', 'software_client_id'],
        ['services', 'service_client_id'], ['vendors', 'vendor_client_id'], ['calendar_events', 'event_client_id'],
        ['client_notes', 'client_note_client_id'], ['shared_items', 'item_client_id'], ['portal_invites', 'invite_client_id'],
        ['portal_announcements', 'announcement_client_id'], ['sms_messages', 'sms_message_client_id'],
        ['kb_article_feedback', 'kb_article_feedback_client_id'], ['order_items', 'order_item_client_id'], ['po_items', 'po_item_client_id'],
        ['expense_import_rules', 'import_rule_client_id'], ['income_import_rules', 'import_rule_client_id'],
        ['rmm_clients', 'rmm_client_client_id'], ['rmm_devices', 'rmm_device_client_id'], ['rmm_alerts', 'rmm_alert_client_id'], ['rmm_networks', 'rmm_network_client_id'], ['rmm_seen', 'rmm_seen_client_id'],
        ['phone_domains', 'phone_domain_client_id'], ['phone_calls', 'phone_call_client_id'], ['phone_devices', 'phone_device_client_id'], ['phone_events', 'phone_event_client_id'],
        ['managed_instances', 'managed_instance_client_id'], ['ai_usage', 'ai_usage_client_id'],
        ['logs', 'log_client_id'], ['notifications', 'notification_client_id'],
    ];
    $have = [];
    $sql = mysqli_query($mysqli, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()");
    while ($row = mysqli_fetch_row($sql)) {
        $have[$row[0] . '.' . $row[1]] = true;
    }
    return array_values(array_filter($tables, function ($t) use ($have) {
        return isset($have[$t[0] . '.' . $t[1]]);
    }));
}

/** What a client has, for the Merge window - ["3 contacts" label => count], only what it has some of. */
function clientMergeSummary($client_id) {
    global $mysqli;
    $client_id = intval($client_id);
    $labels = [
        'contacts' => 'contact', 'locations' => 'location', 'assets' => 'asset', 'tickets' => 'ticket', 'recurring_tickets' => 'recurring ticket',
        'projects' => 'project', 'invoices' => 'invoice', 'recurring_invoices' => 'recurring invoice', 'quotes' => 'quote', 'credits' => 'credit',
        'contracts' => 'contract', 'expenses' => 'expense', 'documents' => 'document', 'files' => 'file', 'credentials' => 'credential',
        'domains' => 'domain', 'certificates' => 'certificate', 'networks' => 'network', 'software' => 'license', 'services' => 'service',
        'vendors' => 'vendor', 'calendar_events' => 'calendar event', 'trips' => 'trip',
    ];
    $summary = [];
    foreach (clientMergeTables() as [$table, $column]) {
        if (!isset($labels[$table])) {
            continue;
        }
        $n = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM `$table` WHERE `$column` = $client_id"))[0]);
        if ($n) {
            $summary[$labels[$table] . ($n === 1 ? '' : 's')] = $n;
        }
    }
    return $summary;
}

/**
 * Agents whose client access the merge changes - allowed to see $from_id but not $into_id (they
 * lose sight of its records), or kept off $from_id but not $into_id (they gain it). [name => 'loses'|'gains'].
 */
function clientMergeAccessChanges($from_id, $into_id) {
    global $mysqli;
    $from_id = intval($from_id);
    $into_id = intval($into_id);
    $changes = [];
    $sql = mysqli_query($mysqli, "SELECT user_name, f.permission_type FROM user_client_permissions f
        JOIN users ON users.user_id = f.user_id AND user_archived_at IS NULL
        LEFT JOIN user_client_permissions t ON t.user_id = f.user_id AND t.client_id = $into_id AND t.permission_type = f.permission_type
        WHERE f.client_id = $from_id AND t.user_id IS NULL");
    while ($row = mysqli_fetch_assoc($sql)) {
        $changes[$row['user_name']] = $row['permission_type'] === 'deny' ? 'gains' : 'loses';
    }
    return $changes;
}

/**
 * What a merge does when your own company's client record (clientIsOwn()) is one of the two, for the merge window to say
 * first - it can't be undone, and clientMerge() says it only after. Merged away, the kept client becomes your own - its
 * tickets not invoiced yet stop being billable and its vendors become yours; merged into, that happens to what comes
 * across (ownClientPickWords()). '' with neither your own, or nothing to say.
 */
function clientMergeOwnNote($from_id, $into_id) {
    $from_id = intval($from_id);
    $into_id = intval($into_id);
    if (clientIsOwn($from_id)) {
        $name = (string) getFieldById('clients', $into_id, 'client_name');
        $words = ownClientPickWords(ownClientPickCounts([$into_id])[$into_id] ?? []);
        return "This is your own company's client record - merging makes " . html_entity_decode($name, ENT_QUOTES, 'UTF-8') . ' your own instead.'
            . ($words['does'] !== '' ? ' That ' . $words['does'] . '.' : '') . ($words['running'] !== '' ? ' ' . ucfirst($words['running']) : '');
    }
    if (clientIsOwn($into_id)) {
        $name = (string) getFieldById('clients', $into_id, 'client_name');
        $words = ownClientPickWords(ownClientPickCounts([$from_id])[$from_id] ?? [], "this client's");
        if ($words['does'] === '' && $words['running'] === '') {
            return '';
        }
        return html_entity_decode($name, ENT_QUOTES, 'UTF-8') . " is your own company's client record."
            . ($words['does'] !== '' ? ' Merging ' . $words['does'] . '.' : '') . ($words['running'] !== '' ? ' ' . ucfirst($words['running']) : '');
    }
    return '';
}

/**
 * Merge $from_id into $into_id - every record moves, the kept client's own settings stay, and
 * $from_id is left archived and empty. Returns a list of notes on what needed a choice.
 */
function clientMerge($from_id, $into_id) {
    global $mysqli, $config_internal_client_id;
    $from = intval($from_id);
    $into = intval($into_id);
    $notes = [];

    foreach (clientMergeTables() as [$table, $column]) {
        mysqli_query($mysqli, "UPDATE `$table` SET `$column` = $into WHERE `$column` = $from");
    }

    // One primary contact and one primary location - the kept client's
    foreach ([['contacts', 'contact'], ['locations', 'location']] as [$table, $prefix]) {
        $has = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM $table WHERE {$prefix}_client_id = $into AND {$prefix}_primary = 1 AND {$prefix}_archived_at IS NULL"));
        if ($has > 1) {
            $keep = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT {$prefix}_id FROM $table WHERE {$prefix}_client_id = $into AND {$prefix}_primary = 1 ORDER BY {$prefix}_id LIMIT 1"))[0]);
            mysqli_query($mysqli, "UPDATE $table SET {$prefix}_primary = 0 WHERE {$prefix}_client_id = $into AND {$prefix}_id != $keep");
        }
    }

    // Lists a client is on - the kept client is on each that either was
    foreach ([['client_tags', 'client_id', 'tag_id'], ['kb_article_clients', 'client_id', 'kb_article_id'], ['ticket_template_portal_clients', 'client_id', 'ticket_template_id']] as [$table, $column, $other]) {
        if (mysqli_num_rows(mysqli_query($mysqli, "SHOW TABLES LIKE '$table'"))) {
            mysqli_query($mysqli, "INSERT IGNORE INTO `$table` (`$column`, `$other`) SELECT $into, `$other` FROM `$table` WHERE `$column` = $from");
            mysqli_query($mysqli, "DELETE FROM `$table` WHERE `$column` = $from");
        }
    }

    // One of each per client - the kept client's wins
    mysqli_query($mysqli, "UPDATE IGNORE sla_assignments SET sla_assignment_client_id = $into WHERE sla_assignment_client_id = $from");
    mysqli_query($mysqli, "DELETE FROM sla_assignments WHERE sla_assignment_client_id = $from");
    if (mysqli_num_rows(mysqli_query($mysqli, "SHOW TABLES LIKE 'kb_search_misses'"))) {
        mysqli_query($mysqli, "UPDATE IGNORE kb_search_misses SET kb_search_miss_client_id = $into WHERE kb_search_miss_client_id = $from");
        mysqli_query($mysqli, "DELETE FROM kb_search_misses WHERE kb_search_miss_client_id = $from");
    }
    if (mysqli_num_rows(mysqli_query($mysqli, "SHOW TABLES LIKE 'client_onboardings'"))) {
        mysqli_query($mysqli, "UPDATE IGNORE client_onboardings SET onboarding_client_id = $into WHERE onboarding_client_id = $from");
        mysqli_query($mysqli, "DELETE FROM client_onboardings WHERE onboarding_client_id = $from");
    }

    // Card payments: a provider only the merged client was set up with comes across with its saved
    // cards; where both were, the kept client's customer stays and the other's saved cards can't follow
    $sql = mysqli_query($mysqli, "SELECT payment_provider_id FROM client_payment_provider WHERE client_id = $from");
    while ($row = mysqli_fetch_row($sql)) {
        $provider_id = intval($row[0]);
        if (mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM client_payment_provider WHERE client_id = $into AND payment_provider_id = $provider_id"))) {
            $dropped = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM client_saved_payment_methods WHERE saved_payment_client_id = $from AND saved_payment_provider_id = $provider_id"))[0]);
            mysqli_query($mysqli, "DELETE FROM client_saved_payment_methods WHERE saved_payment_client_id = $from AND saved_payment_provider_id = $provider_id");
            mysqli_query($mysqli, "DELETE FROM client_payment_provider WHERE client_id = $from AND payment_provider_id = $provider_id");
            if ($dropped) {
                $notes[] = "$dropped saved card" . ($dropped === 1 ? '' : 's') . " of the merged client couldn't come across - both had a card customer - and autopay on them is off";
            }
        } else {
            mysqli_query($mysqli, "UPDATE client_payment_provider SET client_id = $into WHERE client_id = $from AND payment_provider_id = $provider_id");
            mysqli_query($mysqli, "UPDATE client_saved_payment_methods SET saved_payment_client_id = $into WHERE saved_payment_client_id = $from AND saved_payment_provider_id = $provider_id");
        }
    }

    // Their files, contact photos and the like live in a folder per client
    $from_dir = dirname(__DIR__) . "/uploads/clients/$from";
    $into_dir = dirname(__DIR__) . "/uploads/clients/$into";
    if (is_dir($from_dir)) {
        if (!is_dir($into_dir)) {
            mkdir($into_dir, 0755, true);
        }
        foreach (scandir($from_dir) as $name) {
            if ($name === '.' || $name === '..' || file_exists("$into_dir/$name")) {
                continue;
            }
            rename("$from_dir/$name", "$into_dir/$name");
        }
    }

    // Quick notes, after the kept client's own
    $names = mysqli_fetch_all(mysqli_query($mysqli, "SELECT client_id, client_name, client_notes FROM clients WHERE client_id IN ($from, $into)"), MYSQLI_ASSOC);
    $rows = array_column($names, null, 'client_id');
    $from_notes = trim((string) ($rows[$from]['client_notes'] ?? ''));
    if ($from_notes !== '') {
        $into_notes = trim((string) ($rows[$into]['client_notes'] ?? ''));
        $merged_notes = ($into_notes !== '' ? $into_notes . "\n\n" : '') . 'From ' . $rows[$from]['client_name'] . ":\n" . $from_notes;
        mysqli_query($mysqli, "UPDATE clients SET client_notes = '" . escapeSql($merged_notes) . "' WHERE client_id = $into");
    }

    // Your own company's record, if it was this one - the kept one is now
    mysqli_query($mysqli, "UPDATE settings SET config_internal_client_id = $into WHERE config_internal_client_id = $from");
    if (mysqli_affected_rows($mysqli) > 0) {
        $config_internal_client_id = $into;
    }
    // On your own company's record the tickets are our own work: those not invoiced yet that came with it, or were on the
    // record that is your own now, and its recurring tickets, stop being billable (ticketOwnWorkUnbill(), functions/ticket_internal.php)
    // - and the vendors are ours
    if (clientIsOwn($into)) {
        $unbilled = ticketOwnWorkUnbill($into);
        if ($unbilled) {
            $notes[] = "$unbilled " . ($unbilled === 1 ? "ticket not invoiced yet isn't" : "tickets not invoiced yet aren't") . " billable any more - your own company's client record isn't billed";
        }
        // And its vendors are ours - it has none of its own (vendorsMoveToOurs(), functions/vendor.php)
        $moved = vendorsMoveToOurs($into, $twice);
        if ($moved) {
            $notes[] = "$moved " . ($moved === 1 ? 'vendor is' : 'vendors are') . " your own now - your own company's client record has none of its own" . ($twice ? '; ' . vendorsTwiceText($twice, true) : '');
        }
    }

    // What's left: archived and empty, its name saying where it went
    $left_name = mb_substr($rows[$from]['client_name'] . ' (merged into ' . $rows[$into]['client_name'] . ')', 0, 200);
    mysqli_query($mysqli, "UPDATE clients SET client_name = '" . escapeSql($left_name) . "', client_notes = NULL, client_favorite = 0,
        client_archived_at = COALESCE(client_archived_at, NOW()) WHERE client_id = $from");

    return $notes;
}

/*
 * ---------- deleting a client for good (agent/post/client.php delete_client, api/v1/clients/delete.php) ----------
 * Everything that was only theirs goes, each kind the way it goes when deleted on its own: tickets with their replies,
 * tasks, attachments and history (ticketDeleteForGood()), invoices, quotes and recurring invoices with their lines,
 * payments and history, documents with their versions and pictures, domains with their DNS records, contacts with their
 * portal sign-ins, and every link between their records. Other clients' tickets come off their projects. The company's
 * own records that only named them - expenses, purchasing lines, import rules, RMM, phone system domains, managed
 * instances, AI usage, and your own company's vendors - stay, with no client. Stock isn't put back: what was invoiced went out. The caller checks rights
 * and reconciled money (reconcileClientLock()) first, and logs it. How many clients were deleted - 1, or 0.
 */
function clientDeleteForGood($client_id) {
    global $mysqli;
    $client_id = intval($client_id);
    if (!$client_id) {
        return 0;
    }
    // What this database has - a table or column an older one lacks is left out
    $have = [];
    $sql = mysqli_query($mysqli, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()");
    while ($row = mysqli_fetch_row($sql)) {
        $have[$row[0] . '.' . $row[1]] = true;
    }
    $has = function ($table, $column) use ($have) {
        return isset($have["$table.$column"]);
    };
    $ids = function ($query) use ($mysqli) {
        return array_map('intval', array_column(mysqli_fetch_all(mysqli_query($mysqli, $query)), 0));
    };

    // Tickets, each as one is deleted - RMM alerts that opened them no longer point at them
    if ($has('rmm_alerts', 'rmm_alert_ticket_id')) {
        mysqli_query($mysqli, "UPDATE rmm_alerts SET rmm_alert_ticket_id = 0 WHERE rmm_alert_ticket_id IN (SELECT ticket_id FROM tickets WHERE ticket_client_id = $client_id)");
    }
    foreach ($ids("SELECT ticket_id FROM tickets WHERE ticket_client_id = $client_id") as $ticket_id) {
        ticketDeleteForGood($ticket_id);
    }
    // Their projects - another client's tickets (put on one before a client's project took only its own) come off them
    $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_project_id FROM tickets WHERE ticket_client_id <> $client_id
        AND ticket_project_id IN (SELECT project_id FROM projects WHERE project_client_id = $client_id)");
    while ($row = mysqli_fetch_assoc($sql)) {
        projectRemoveTicket($row);
    }
    if (projectPhasesReady()) {
        mysqli_query($mysqli, "DELETE FROM project_phases WHERE project_phase_project_id IN (SELECT project_id FROM projects WHERE project_client_id = $client_id)");
    }

    // Invoices, quotes and recurring invoices with their lines, payments and history
    $invoices = "SELECT invoice_id FROM invoices WHERE invoice_client_id = $client_id";
    mysqli_query($mysqli, "DELETE FROM invoice_items WHERE item_invoice_id IN ($invoices)");
    mysqli_query($mysqli, "DELETE FROM payments WHERE payment_invoice_id IN ($invoices)");
    mysqli_query($mysqli, "DELETE FROM history WHERE history_invoice_id > 0 AND history_invoice_id IN ($invoices)");
    // Expenses billed on them stay, with the company's records, to bill no more
    mysqli_query($mysqli, "UPDATE expenses SET expense_invoice_id = NULL, expense_invoice_item_id = NULL WHERE expense_invoice_id IN ($invoices)");
    foreach ($ids("SELECT quote_id FROM quotes WHERE quote_client_id = $client_id") as $quote_id) {
        quoteImagesDeleteFor("item_quote_id = $quote_id");
    }
    $quotes = "SELECT quote_id FROM quotes WHERE quote_client_id = $client_id";
    mysqli_query($mysqli, "DELETE FROM quote_items WHERE item_quote_id IN ($quotes)");
    mysqli_query($mysqli, "DELETE FROM history WHERE history_quote_id > 0 AND history_quote_id IN ($quotes)");
    $recurring = "SELECT recurring_invoice_id FROM recurring_invoices WHERE recurring_invoice_client_id = $client_id";
    mysqli_query($mysqli, "DELETE FROM recurring_invoice_items WHERE item_recurring_invoice_id IN ($recurring)");
    mysqli_query($mysqli, "DELETE FROM history WHERE history_recurring_invoice_id > 0 AND history_recurring_invoice_id IN ($recurring)");
    mysqli_query($mysqli, "DELETE FROM recurring_payments WHERE recurring_payment_recurring_invoice_id IN ($recurring)");
    mysqli_query($mysqli, "UPDATE recurring_expenses SET recurring_expense_recurring_invoice_id = NULL WHERE recurring_expense_recurring_invoice_id IN ($recurring)");

    // Every link between their records - most go with the records, but not on a database made before the links were tied to them
    foreach (LINK_RELATIONS as $pair => $relation) {
        foreach (array_unique(explode('|', $pair)) as $type) {
            $entity = LINK_ENTITIES[$type];
            mysqli_query($mysqli, "DELETE FROM {$relation['table']} WHERE {$entity['id']} IN (SELECT {$entity['id']} FROM {$entity['table']} WHERE {$entity['client']} = $client_id)");
        }
    }
    // Documents' earlier versions and the pictures in them, domains' DNS records and the services naming them
    foreach ($ids("SELECT document_id FROM documents WHERE document_client_id = $client_id") as $document_id) {
        removeDirectory(dirname(__DIR__) . "/uploads/documents/$document_id");
    }
    mysqli_query($mysqli, "DELETE FROM document_versions WHERE document_version_document_id IN (SELECT document_id FROM documents WHERE document_client_id = $client_id)");
    $domains = "SELECT domain_id FROM domains WHERE domain_client_id = $client_id";
    mysqli_query($mysqli, "DELETE FROM records WHERE record_domain_id IN ($domains)");
    mysqli_query($mysqli, "DELETE FROM service_domains WHERE domain_id IN ($domains)");
    // Their assets come out of racks, and the RMM's devices and alerts no longer point at them
    $assets = "SELECT asset_id FROM assets WHERE asset_client_id = $client_id";
    mysqli_query($mysqli, "DELETE FROM rack_units WHERE unit_asset_id IN ($assets)");
    if ($has('rmm_devices', 'rmm_device_asset_id')) {
        mysqli_query($mysqli, "UPDATE rmm_devices SET rmm_device_asset_id = 0 WHERE rmm_device_asset_id IN ($assets)");
    }
    if ($has('rmm_alerts', 'rmm_alert_asset_id')) {
        mysqli_query($mysqli, "UPDATE rmm_alerts SET rmm_alert_asset_id = 0 WHERE rmm_alert_asset_id IN ($assets)");
    }
    // Their contacts are no agent's (functions/user_contact.php), and lose their portal sign-ins, as a contact deleted on its own does
    userContactUnlink($ids("SELECT contact_id FROM contacts WHERE contact_client_id = $client_id"));
    foreach ($ids("SELECT contact_user_id FROM contacts WHERE contact_client_id = $client_id AND contact_user_id > 0") as $user_id) {
        mysqli_query($mysqli, "DELETE FROM users WHERE user_id = $user_id AND user_type = 2");
        if (passkeysReady()) {
            passkeysForget($user_id);
        }
    }
    mysqli_query($mysqli, "DELETE calendar_event_attendees FROM calendar_event_attendees JOIN calendar_events ON event_id = attendee_event_id WHERE event_client_id = $client_id");

    // The records themselves - the company's own that only named them stay, with no client; logs and notifications last
    $keep = ['expenses', 'recurring_expenses', 'order_items', 'po_items', 'expense_import_rules', 'income_import_rules',
        'rmm_clients', 'rmm_devices', 'rmm_alerts', 'rmm_networks', 'rmm_seen', 'phone_domains', 'managed_instances', 'ai_usage'];
    // Your own company's vendors are ours (vendorOursSql()) - they stay too
    if (clientIsOwn($client_id)) {
        $keep[] = 'vendors';
    }
    $last = ['logs', 'notifications'];
    foreach (clientMergeTables() as [$table, $column]) {
        if (!in_array($table, $last, true)) {
            mysqli_query($mysqli, in_array($table, $keep, true) ? "UPDATE `$table` SET `$column` = 0 WHERE `$column` = $client_id" : "DELETE FROM `$table` WHERE `$column` = $client_id");
        }
    }
    // What hangs off the client alone (most of it goes with it, but not on every database), and mail rules and choices naming it
    foreach ([['sla_assignments', 'sla_assignment_client_id'], ['kb_search_misses', 'kb_search_miss_client_id'], ['client_onboardings', 'onboarding_client_id'],
        ['client_tags', 'client_id'], ['kb_article_clients', 'client_id'], ['ticket_template_portal_clients', 'client_id'], ['user_client_permissions', 'client_id'],
        ['client_saved_payment_methods', 'saved_payment_client_id'], ['client_payment_provider', 'client_id'], ['email_routing_rules', 'routing_rule_client_id']] as [$table, $column]) {
        if ($has($table, $column)) {
            mysqli_query($mysqli, "DELETE FROM `$table` WHERE `$column` = $client_id");
        }
    }
    if ($has('email_unprocessed', 'email_unprocessed_action_client_id')) {
        mysqli_query($mysqli, "UPDATE email_unprocessed SET email_unprocessed_action_client_id = 0, email_unprocessed_action_contact_id = 0, email_unprocessed_action_ticket_id = 0 WHERE email_unprocessed_action_client_id = $client_id");
    }

    removeDirectory(dirname(__DIR__) . "/uploads/clients/$client_id");
    mysqli_query($mysqli, "DELETE FROM clients WHERE client_id = $client_id");
    $deleted = mysqli_affected_rows($mysqli) > 0 ? 1 : 0;
    mysqli_query($mysqli, "DELETE FROM logs WHERE log_client_id = $client_id");
    mysqli_query($mysqli, "DELETE FROM notifications WHERE notification_client_id = $client_id");
    // The company's own-client setting doesn't point at a client that is gone
    mysqli_query($mysqli, "UPDATE settings SET config_internal_client_id = 0 WHERE config_internal_client_id = $client_id");
    return $deleted;
}

/*
 * ---------- your own company's client record (ownClientId(), functions/auth.php) ----------
 * Made by setup, and by Create One in Admin > Settings > Company details when there is none.
 */

/**
 * What making a client your own would change, or leave running: its billable tickets not invoiced yet ('tickets'), its
 * billable recurring tickets ('recurring'), its vendors ('vendors'), its recurring invoices switched on ('invoices') and
 * its active contracts ('contracts') - [client id => [kind => how many]], a client with none left out - and 'same', the
 * names of its vendors that one of yours has too. $client_ids: only these.
 */
function ownClientPickCounts(array $client_ids = []) {
    global $mysqli;
    $ids = array_values(array_filter(array_map('intval', $client_ids)));
    $of = function ($column) use ($ids) {
        return $ids ? "$column IN (" . implode(',', $ids) . ")" : "$column > 0";
    };
    $counts = [];
    foreach ([
        'tickets' => "SELECT ticket_client_id, COUNT(*) FROM tickets WHERE " . $of('ticket_client_id') . " AND ticket_billable = 1 AND ticket_invoice_id = 0 GROUP BY ticket_client_id",
        'recurring' => "SELECT recurring_ticket_client_id, COUNT(*) FROM recurring_tickets WHERE " . $of('recurring_ticket_client_id') . " AND recurring_ticket_billable = 1 GROUP BY recurring_ticket_client_id",
        'vendors' => "SELECT vendor_client_id, COUNT(*) FROM vendors WHERE " . $of('vendor_client_id') . " GROUP BY vendor_client_id",
        'invoices' => "SELECT recurring_invoice_client_id, COUNT(*) FROM recurring_invoices WHERE " . $of('recurring_invoice_client_id') . " AND recurring_invoice_status = 1 AND recurring_invoice_archived_at IS NULL GROUP BY recurring_invoice_client_id",
        'contracts' => "SELECT contract_client_id, COUNT(*) FROM contracts WHERE " . $of('contract_client_id') . " AND contract_status = 'Active' AND contract_archived_at IS NULL GROUP BY contract_client_id",
    ] as $kind => $query) {
        $sql = mysqli_query($mysqli, $query);
        while ($row = mysqli_fetch_row($sql)) {
            $counts[intval($row[0])][$kind] = intval($row[1]);
        }
    }
    // Its vendors with the name of one of yours - 'same', their names (vendorsNamedAsOurs(), functions/vendor.php)
    foreach (vendorsNamedAsOurs($ids) as $client_id => $names) {
        $counts[$client_id]['same'] = $names;
    }
    return $counts;
}

/**
 * One client's ownClientPickCounts() in words: ['does' => what it changes for good - "turns Billable off on its 12 tickets
 * not invoiced yet, and moves its 3 vendors to yours" - 'running' => what goes on - "its 1 recurring invoice keeps running,
 * though your own client record isn't billed."], each '' with nothing to say. $whose names the client - its, this client's.
 */
function ownClientPickWords(array $counts, $whose = 'its') {
    $count = function ($kind, $word) use ($counts) {
        $n = intval($counts[$kind] ?? 0);
        return $n ? "$n $word" . ($n === 1 ? '' : 's') : '';
    };
    $tickets = $count('tickets', 'ticket');
    $recurring = $count('recurring', 'recurring ticket');
    $vendors = $count('vendors', 'vendor');
    $running = array_filter([$count('invoices', 'recurring invoice'), $count('contracts', 'active contract')]);
    $one = intval($counts['invoices'] ?? 0) + intval($counts['contracts'] ?? 0) === 1;
    // The client named once - "its" from then on
    $named = false;
    $who = function () use (&$named, $whose) {
        $word = $named ? 'its' : $whose;
        $named = true;
        return $word;
    };
    $does = [];
    if ($tickets !== '' || $recurring !== '') {
        $does[] = 'turns Billable off on ' . $who() . ' ' . implode(' and ', array_filter([$tickets !== '' ? "$tickets not invoiced yet" : '', $recurring]));
    }
    if ($vendors !== '') {
        // Those with the name of one of yours end up there twice - named, as vendors can't be merged
        $does[] = 'moves ' . $who() . " $vendors to yours" . (!empty($counts['same']) ? ' - ' . vendorsTwiceText($counts['same']) : '');
    }
    return [
        'does' => implode(', and ', $does),
        'running' => $running ? $who() . ' ' . implode(' and ', $running) . ($one ? ' keeps' : ' keep') . " running, though your own client record isn't billed." : '',
    ];
}

/**
 * Make your own company's client record from Company Details - its name and currency, nothing more: your address
 * stays the main office (functions/offices.php) - and set it as your own. Its id - the one set already, when there is one.
 */
function ownClientCreate() {
    global $mysqli, $config_internal_client_id;
    $own = ownClientId();
    if ($own && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM clients WHERE client_id = $own"))) {
        return $own;
    }
    $company = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT company_name, company_currency FROM companies WHERE company_id = 1")) ?: [];
    $name = trim((string) ($company['company_name'] ?? '')) ?: 'Our company';
    $currency = (string) ($company['company_currency'] ?? '') ?: 'USD';
    mysqli_query($mysqli, "INSERT INTO clients SET client_name = '" . escapeSql($name) . "', client_currency_code = '" . escapeSql($currency) . "'");
    $client_id = intval(mysqli_insert_id($mysqli));
    $folder = dirname(__DIR__) . "/uploads/clients/$client_id";
    mkdirMissing($folder);
    if (is_dir($folder) && !file_exists("$folder/index.php")) {
        file_put_contents("$folder/index.php", "");
    }
    mysqli_query($mysqli, "UPDATE settings SET config_internal_client_id = $client_id WHERE company_id = 1");
    $config_internal_client_id = $client_id;
    return $client_id;
}
