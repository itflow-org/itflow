<?php

/*
 * The Link picker (js/link_picker.js) - a Link button opens the picker every
 * field has (js/itflow_select.js) right under it, instead of a window that only
 * held one. What is linked already is ticked; tick to link, untick to unlink,
 * and it is saved as the picker closes (agent/ajax.php link_picker_save).
 *
 * The kinds of link:
 *   - the pairs in LINK_RELATIONS (functions/links.php) - a document's assets,
 *     a license's seats, a credential's devices and people, who an asset is
 *     assigned to, what a service depends on and the rest. With no $to (a
 *     document's, file's or credential's Link) every kind it can be linked to
 *     is offered, in groups - their values "type:id";
 *   - a project's tickets, a phase's tickets (ones on its project, or that
 *     come onto it with the phase), a service's tickets, a ticket's services,
 *     a ticket's related tickets, and the Knowledge Base articles that help
 *     with a ticket (ticket_kb_articles, functions/ticket_link.php);
 *   - an asset's linked assets - a printer and the knife unit on it - linked
 *     both ways (functions/asset_link.php).
 * Each goes through the same code as the windows it replaces did.
 */

/** The links that aren't LINK_RELATIONS pairs, "from|to" => the permissions they take (module => level). */
const LINK_PICKER_OWN = [
    'project|ticket' => ['module_support' => 2],
    'project_phase|ticket' => ['module_support' => 2],
    'service|ticket' => ['module_support' => 2],
    'ticket|service' => ['module_support' => 2],
    'ticket|ticket' => ['module_support' => 2],
    'ticket|kb' => ['module_support' => 2],
    'ticket|asset' => ['module_support' => 2],
    'ticket|cc' => ['module_support' => 2],
    'asset|asset' => ['module_support' => 2],
];

/*
 * A Link button: $from and $id are the record, $to what it links ('' for
 * everything it can be linked to, in groups). In a .dropdown-menu, give it the
 * dropdown-item class - the picker opens under the menu's button. One with
 * neither a btn nor a dropdown-item class is a link in the text. $label is
 * plain text.
 */
function linkPickerButton($from, $id, $to, $label, $class = 'btn btn-sm btn-outline-secondary', $icon = 'fas fa-link me-2', $title = '') {
    $is_button = preg_match('/\b(btn|dropdown-item)\b/', $class);
    return '<' . ($is_button ? 'button type="button"' : 'a href="#" role="button"') . ' class="' . escapeHtml($class) . '" data-link-picker data-link-from="' . escapeHtml($from)
        . '" data-link-id="' . intval($id) . '" data-link-to="' . escapeHtml($to) . '" data-csrf="' . escapeHtml($_SESSION['csrf_token'] ?? '') . '"'
        . ($title !== '' ? ' title="' . escapeHtml($title) . '"' : '') . ' aria-expanded="false">'
        . ($icon !== '' ? '<i class="' . escapeHtml($icon) . '"></i>' : '') . escapeHtml($label) . '</' . ($is_button ? 'button' : 'a') . '>';
}

/*
 * The record the links are made from, after the permission and client checks:
 * [row - id, name, client_id - or null, why not]. Sets the global $client_id.
 */
function linkPickerSource($from, $id, $to) {
    global $client_id;
    $from = (string) $from;
    $to = (string) $to;
    $id = intval($id);
    $own = LINK_PICKER_OWN["$from|$to"] ?? null;

    if ($own) {
        foreach ($own as $module => $level) {
            if (lookupUserPermission($module) < $level) {
                return [null, permissionRefusedText($module, $level, intval(lookupUserPermission($module)))];
            }
        }
        $row = linkPickerOwnSource($from, $id);
    } elseif ($to === '') {
        if (!isset(LINK_ENTITIES[$from])) {
            return [null, 'Pick what to link.'];
        }
        $row = linkRecord($from, $id);
        if ($row && !array_filter(linkTypesFor($from), function ($type) use ($from) {
            return linkCanEdit($from, $type);
        })) {
            return [null, 'You do not have permission to change these links.'];
        }
    } else {
        if (!linkRelation($from, $to)) {
            return [null, 'Those two can\'t be linked.'];
        }
        if (!in_array($to, linkTypesFor($from), true) || !linkCanEdit($from, $to)) {
            return [null, 'You do not have permission to change these links.'];
        }
        $row = linkRecord($from, $id);
    }

    if (!$row) {
        return [null, 'That record no longer exists.'];
    }
    if (!empty($row['archived_at'])) {
        return [null, 'It is archived - restore it to link things to it.'];
    }
    // One of our vendors links your own company's client record's records (linkClientId(), functions/links.php)
    $client_id = linkClientId($from, $row['client_id']);
    if ($client_id && !hasClientAccess($client_id)) {
        return [null, "You don't have access to that client."];
    }
    if (($from === 'project' || $from === 'project_phase') && !projectIsOpen($row['project'])) {
        return [null, 'Project ' . projectReference($row['project']) . ' is ' . (!empty($row['project']['project_archived_at']) ? 'archived' : 'completed') . ' - reopen it first.'];
    }
    if ($from === 'ticket' && $to === 'service' && !$client_id) {
        return [null, 'A ticket with no client has no services to link.'];
    }
    if ($from === 'ticket' && $to === 'asset' && !$client_id) {
        return [null, 'A ticket with no client has no assets to add.'];
    }
    if ($from === 'ticket' && ($to === 'asset' || $to === 'cc') && !empty($row['ticket']['ticket_closed_at'])) {
        return [null, 'Ticket ' . ticketReference($row['ticket']) . ' is closed - a closed ticket stays as it was.'];
    }
    if ($from === 'ticket' && $to === 'ticket' && !ticketLinksReady()) {
        return [null, 'Related tickets need the database update.'];
    }
    if ($from === 'ticket' && $to === 'kb' && (!ticketLinkedReady() || !kbCan(1))) {
        return [null, ticketLinkedReady() ? kbClosedText(1) : 'Linking articles to a ticket needs the database update.'];
    }
    if ($from === 'asset' && $to === 'asset' && !assetLinksReady()) {
        return [null, 'Linking assets needs the database update.'];
    }
    return [$row, ''];
}

/** An asset, project, service or ticket as linkPickerSource() needs it - or null. */
function linkPickerOwnSource($from, $id) {
    global $mysqli;
    $id = intval($id);
    switch ($from) {
        case 'asset':
            return linkRecord($from, $id);
        case 'project':
            $project = projectRow($id);
            return $project ? ['id' => $id, 'name' => projectReference($project) . ' - ' . $project['project_name'], 'client_id' => intval($project['project_client_id']), 'archived_at' => null, 'project' => $project] : null;
        case 'project_phase':
            $phase = projectPhaseRow($id);
            $project = $phase ? projectRow($phase['project_phase_project_id']) : null;
            return $project ? ['id' => $id, 'name' => projectPhaseLabel($phase) . ' of ' . projectReference($project), 'client_id' => intval($project['project_client_id']), 'archived_at' => null,
                'project' => $project, 'phase' => $phase] : null;
        case 'service':
            $service = serviceRow($id);
            return $service ? ['id' => $id, 'name' => $service['service_name'], 'client_id' => intval($service['service_client_id']), 'archived_at' => $service['service_archived_at'], 'service' => $service] : null;
        case 'ticket':
            $ticket = ticketRow($id);
            return $ticket ? ['id' => $id, 'name' => ticketReference($ticket), 'client_id' => intval($ticket['ticket_client_id']), 'archived_at' => $ticket['ticket_archived_at'] ?? null, 'ticket' => $ticket] : null;
    }
    return null;
}

/** One <option> for the picker - selected when it is linked already. */
function linkPickerOption($value, $label, $linked, $data) {
    return '<option value="' . escapeHtml($value) . '"' . ($linked ? ' selected' : '') . $data . '>' . escapeHtml($label) . '</option>';
}

/*
 * The client's $to records for one record of a LINK_RELATIONS pair, linked
 * or not (linked first) - linkCandidates() with the linked ones in too.
 */
function linkPickerRecords($from, $id, $to, $client_id) {
    global $mysqli;
    $relation = linkRelation($from, $to);
    $from_entity = LINK_ENTITIES[$from];
    $to_entity = LINK_ENTITIES[$to];
    $id = intval($id);
    $client_id = intval($client_id);
    $extra = linkDisplayColumns($to);
    $folder_join = $to === 'file' ? 'LEFT JOIN folders ON folder_id = t.file_folder_id' : '';
    $folder_column = $to === 'file' ? ', folder_name' : '';
    $sql = mysqli_query($mysqli, "SELECT t.{$to_entity['id']} AS id, t.{$to_entity['name']} AS name" . ($extra ? ", $extra" : '') . "$folder_column,
            l.{$to_entity['id']} IS NOT NULL AS linked
        FROM {$to_entity['table']} t
        $folder_join
        LEFT JOIN {$relation['table']} l ON l.{$to_entity['id']} = t.{$to_entity['id']} AND l.{$from_entity['id']} = $id
        WHERE " . linkClientSql($to, $client_id) . " AND t.{$to_entity['archived']} IS NULL
        ORDER BY linked DESC, t.{$to_entity['name']} ASC");
    return mysqli_fetch_all($sql, MYSQLI_ASSOC);
}

/*
 * What the picker offers: ['title', 'options' (HTML), 'count' (choices), 'linked']
 * or ['error']. Choices are the client's own and not archived.
 */
function linkPickerOptions($from, $id, $to) {
    global $mysqli;
    [$source, $why_not] = linkPickerSource($from, $id, $to);
    if (!$source) {
        return ['error' => $why_not];
    }
    $client_id = linkClientId($from, $source['client_id']);
    $options = '';
    $count = 0;
    $linked = 0;
    $add = function ($value, $label, $is_linked, $data) use (&$options, &$count, &$linked) {
        $options .= linkPickerOption($value, $label, $is_linked, $data);
        $count++;
        $linked += $is_linked ? 1 : 0;
    };

    switch ("$from|$to") {
        case 'asset|asset':
            // The client's other assets, linked ones first - each with what it is and where it is
            $source_id = intval($source['id']);
            $sql = mysqli_query($mysqli, "SELECT a.asset_id, a.asset_name, a.asset_type, a.asset_make, a.asset_model, location_name, l.linked_asset_id IS NOT NULL AS linked
                FROM assets a
                LEFT JOIN locations ON location_id = a.asset_location_id AND a.asset_location_id > 0
                LEFT JOIN asset_links l ON l.asset_id = $source_id AND l.linked_asset_id = a.asset_id
                WHERE a.asset_client_id = $client_id AND a.asset_archived_at IS NULL AND a.asset_id != $source_id
                ORDER BY linked DESC, a.asset_name ASC");
            while ($row = mysqli_fetch_assoc($sql)) {
                $add($row['asset_id'], $row['asset_name'], (bool) $row['linked'], selectOptionAsset($row['asset_type'], implode(' · ', array_filter([trim($row['asset_make'] . ' ' . $row['asset_model']), (string) $row['location_name']]))));
            }
            return ['title' => 'Assets linked to ' . $source['name'], 'options' => $options, 'count' => $count, 'linked' => $linked];

        case 'project|ticket':
            // Its tickets, then its client's open ones and those closed in the last 90 days - any client's for an internal project
            $project_id = intval($source['id']);
            $client_sql = $client_id ? "AND ticket_client_id = $client_id" : clientScopeSql('ticket_client_id');
            $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_resolved_at, ticket_closed_at, ticket_project_id,
                    ticket_client_id, " . ticketInternalColumnSql() . ", ticket_status_name, client_name, project_prefix, project_number
                FROM tickets
                LEFT JOIN ticket_statuses ON ticket_status_id = ticket_status
                LEFT JOIN clients ON client_id = ticket_client_id
                LEFT JOIN projects ON project_id = ticket_project_id AND ticket_project_id > 0
                WHERE ticket_archived_at IS NULL $client_sql
                AND (ticket_project_id = $project_id OR " . TICKET_OPEN_SQL . " OR COALESCE(ticket_closed_at, ticket_resolved_at) > NOW() - INTERVAL 90 DAY)
                ORDER BY ticket_project_id = $project_id DESC, " . TICKET_OPEN_SQL . " DESC, ticket_number DESC
                LIMIT 600");
            while ($row = mysqli_fetch_assoc($sql)) {
                $on_this = intval($row['ticket_project_id']) === $project_id;
                $elsewhere = !$on_this && intval($row['ticket_project_id']) ? 'On ' . $row['project_prefix'] . $row['project_number'] . ' - moves here' : '';
                $add($row['ticket_id'], ticketReference($row) . ' ' . $row['ticket_subject'], $on_this, selectOptionData([
                    'icon' => 'fas fa-' . (ticketIsOpen($row) ? 'life-ring' : 'check-circle'),
                    'description' => implode(' · ', array_filter([$client_id ? '' : ticketClientLabel($row), $row['ticket_status_name'], $elsewhere])),
                    'keywords' => $row['client_name'] ?? '',
                ]));
            }
            return ['title' => 'Tickets on ' . $source['name'], 'options' => $options, 'count' => $count, 'linked' => $linked];

        case 'project_phase|ticket':
            // Its tickets, then the project's other tickets, then its client's open ones and those closed in the last 90 days - any client's for an internal project
            $phase_id = intval($source['id']);
            $project_id = intval($source['project']['project_id']);
            $client_sql = $client_id ? "AND ticket_client_id = $client_id" : clientScopeSql('ticket_client_id');
            $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_resolved_at, ticket_closed_at, ticket_project_id,
                    ticket_client_id, " . ticketInternalColumnSql() . ", ticket_status_name, client_name, projects.project_prefix, projects.project_number, COALESCE(ph.project_phase_id, 0) AS phase_id, ph.project_phase_name
                FROM tickets
                LEFT JOIN ticket_statuses ON ticket_status_id = ticket_status
                LEFT JOIN clients ON client_id = ticket_client_id
                LEFT JOIN projects ON projects.project_id = ticket_project_id AND ticket_project_id > 0
                " . PROJECT_PHASE_TICKET_JOIN . "
                WHERE ticket_archived_at IS NULL $client_sql
                AND (ticket_project_id = $project_id OR " . TICKET_OPEN_SQL . " OR COALESCE(ticket_closed_at, ticket_resolved_at) > NOW() - INTERVAL 90 DAY)
                ORDER BY COALESCE(ph.project_phase_id, 0) = $phase_id DESC, ticket_project_id = $project_id DESC, " . TICKET_OPEN_SQL . " DESC, ticket_number DESC
                LIMIT 600");
            while ($row = mysqli_fetch_assoc($sql)) {
                $in_this = intval($row['phase_id']) === $phase_id;
                $on_project = intval($row['ticket_project_id']) === $project_id;
                $where = $in_this ? '' : ($on_project ? ($row['phase_id'] ? 'In ' . $row['project_phase_name'] . ' - moves here' : 'On the project, in no phase')
                    : (intval($row['ticket_project_id']) ? 'On ' . $row['project_prefix'] . $row['project_number'] . ' - moves here' : ''));
                $add($row['ticket_id'], ticketReference($row) . ' ' . $row['ticket_subject'], $in_this, selectOptionData([
                    'icon' => 'fas fa-' . (ticketIsOpen($row) ? 'life-ring' : 'check-circle'),
                    'description' => implode(' · ', array_filter([$client_id ? '' : ticketClientLabel($row), $row['ticket_status_name'], $where])),
                    'keywords' => $row['client_name'] ?? '',
                ]));
            }
            return ['title' => 'Tickets in ' . $source['name'], 'options' => $options, 'count' => $count, 'linked' => $linked];

        case 'service|ticket':
            // Its tickets, then the client's open ones and those from the last year
            $service_id = intval($source['id']);
            $sql = mysqli_query($mysqli, "SELECT tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_created_at, ticket_resolved_at, ticket_closed_at,
                    service_tickets.ticket_id IS NOT NULL AS linked
                FROM tickets
                LEFT JOIN service_tickets ON service_tickets.ticket_id = tickets.ticket_id AND service_tickets.service_id = $service_id
                WHERE ticket_client_id = $client_id AND ticket_archived_at IS NULL
                AND (service_tickets.ticket_id IS NOT NULL OR " . TICKET_OPEN_SQL . " OR ticket_created_at > NOW() - INTERVAL 1 YEAR)
                ORDER BY linked DESC, " . TICKET_OPEN_SQL . " DESC, ticket_number DESC LIMIT 400");
            while ($row = mysqli_fetch_assoc($sql)) {
                $is_open = ticketIsOpen($row);
                $add($row['ticket_id'], $row['ticket_subject'], (bool) $row['linked'], selectOptionData([
                    'icon' => 'fas fa-' . ($is_open ? 'life-ring' : 'check-circle'),
                    'description' => ticketReference($row) . ' · ' . ($is_open ? 'Open' : 'Closed') . ' · ' . date('M j, Y', strtotime($row['ticket_created_at'])),
                    'keywords' => ticketReference($row),
                ]));
            }
            return ['title' => 'Tickets about ' . $source['name'], 'options' => $options, 'count' => $count, 'linked' => $linked];

        case 'ticket|service':
            $ticket_id = intval($source['id']);
            $sql = mysqli_query($mysqli, "SELECT services.service_id, service_name, service_description, service_category, service_importance,
                    service_tickets.service_id IS NOT NULL AS linked
                FROM services
                LEFT JOIN service_tickets ON service_tickets.service_id = services.service_id AND service_tickets.ticket_id = $ticket_id
                WHERE service_client_id = $client_id AND service_archived_at IS NULL
                ORDER BY linked DESC, FIELD(service_importance, 'High', 'Medium', 'Low'), service_name");
            while ($row = mysqli_fetch_assoc($sql)) {
                $add($row['service_id'], $row['service_name'], (bool) $row['linked'], selectOptionService($row));
            }
            return ['title' => 'Services ' . $source['name'] . ' is about', 'options' => $options, 'count' => $count, 'linked' => $linked];

        case 'ticket|ticket':
            // The ones it is related to, then any the agent can open - open, or closed in the last 90 days
            $ticket_id = intval($source['id']);
            $related = ticketRelated($ticket_id);
            foreach (array_merge($related, ticketLinkCandidates($ticket_id)) as $n => $row) {
                $is_open = ticketIsOpen($row);
                $client = $row['client_name'] !== null ? $row['client_name'] : 'Internal';
                $add($row['ticket_id'], ticketReference($row) . ' ' . $row['ticket_subject'], $n < count($related), selectOptionData([
                    'icon' => 'fas fa-life-ring',
                    'description' => $client . ' · ' . ($row['ticket_status_name'] ?? '') . ($is_open ? '' : ' - ' . timeAgo($row['ticket_closed_at'] ?: $row['ticket_resolved_at'])),
                    'keywords' => $client,
                ]));
            }
            return ['title' => 'Related to ' . $source['name'], 'options' => $options, 'count' => $count, 'linked' => $linked];

        case 'ticket|asset':
            // The ones on it - its main one and the others (ticket_assets) - then the rest of the client's, as Edit Ticket's Assets
            $ticket = $source['ticket'];
            $on = array_values(array_filter(array_merge([intval($ticket['ticket_asset_id'])], ticketOtherAssetIds($source['id'], $ticket['ticket_asset_id']))));
            $sql = mysqli_query($mysqli, "SELECT asset_id, asset_name, asset_type, asset_make, asset_model, asset_archived_at, " . assetContactNamesSql() . " AS contact_name FROM assets
                WHERE asset_client_id = $client_id AND (asset_archived_at IS NULL OR asset_id IN (" . implode(',', array_merge([0], $on)) . "))
                ORDER BY asset_id IN (" . implode(',', array_merge([0], $on)) . ") DESC, asset_name ASC");
            while ($row = mysqli_fetch_assoc($sql)) {
                $description = implode(' - ', array_filter([trim($row['asset_make'] . ' ' . $row['asset_model']), (string) $row['contact_name']]));
                $add($row['asset_id'], $row['asset_name'] . ($row['asset_archived_at'] ? ' (archived)' : ''), in_array(intval($row['asset_id']), $on, true),
                    selectOptionAsset($row['asset_type'] ?? '', $description));
            }
            return ['title' => 'Assets ' . ticketReference($ticket) . ' is about', 'options' => $options, 'count' => $count, 'linked' => $linked];

        case 'ticket|cc':
            // Who is copied in, then the people at the vendor copied in before (ticketVendorPeople()), then the client's other
            // contacts with an email - not the one it is for. Any address can be typed (tags), so it opens with none of them too
            $ticket = $source['ticket'];
            $have = [];
            // Named as they were copied in, or as the client's contact with that address - one copied in before names were kept
            // Someone at the vendor says so (functions/ticket_vendor.php)
            $sql = mysqli_query($mysqli, "SELECT ticket_cc_email, " . ticketCcVendorColumn() . ", COALESCE(NULLIF(ticket_cc_name, ''), (SELECT contact_name FROM contacts WHERE contact_client_id = $client_id
                    AND contact_email = ticket_cc_email AND contact_archived_at IS NULL LIMIT 1), '') AS cc_name
                FROM ticket_ccs WHERE ticket_cc_ticket_id = " . intval($source['id']) . " ORDER BY ticket_cc_id");
            while ($row = mysqli_fetch_assoc($sql)) {
                $email = strtolower((string) $row['ticket_cc_email']);
                $have[$email] = true;
                $named = (string) $row['cc_name'] !== '';
                $description = implode(' - ', array_filter([intval($row['ticket_cc_vendor']) === 1 ? 'At the vendor' : '', $named ? $email : '']));
                $add($email, $named ? $row['cc_name'] : $email, true, selectOptionData(['description' => $description, 'keywords' => $email]));
            }
            foreach (ticketVendorPeople($source['id']) as $email => $person) {
                if (!isset($have[$email])) {
                    $have[$email] = true;
                    $add($email, $person['name'] !== '' ? $person['name'] : $email, false, selectOptionData(['icon' => 'fas fa-building',
                        'description' => $person['description'] . ($person['name'] !== '' ? " - $email" : ''), 'keywords' => $email]));
                }
            }
            if ($client_id) {
                $sql = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_client_id, contact_photo, contact_email FROM contacts
                    WHERE contact_client_id = $client_id AND contact_email <> '' AND contact_archived_at IS NULL AND contact_id <> " . intval($ticket['ticket_contact_id']) . "
                    ORDER BY contact_name ASC");
                while ($row = mysqli_fetch_assoc($sql)) {
                    $email = strtolower((string) $row['contact_email']);
                    if (!isset($have[$email])) {
                        $add($email, $row['contact_name'], false, selectOptionContact($row['contact_client_id'], $row['contact_name'], $row['contact_photo'], $row['contact_email'], $row['contact_id']));
                    }
                }
            }
            return ['title' => 'Copied in on ' . ticketReference($ticket), 'options' => $options, 'count' => $count, 'linked' => $linked, 'tags' => true];

        case 'ticket|kb':
            // The ones linked, then every other article - published ones first, saying how its client could read each
            $ticket_id = intval($source['id']);
            $sql = mysqli_query($mysqli, "SELECT kb_articles.kb_article_id, kb_article_title, kb_article_summary, kb_article_visibility, kb_article_all_clients, kb_article_published_at,
                    ticket_kb_articles.ticket_id IS NOT NULL AS linked
                FROM kb_articles
                LEFT JOIN ticket_kb_articles ON ticket_kb_articles.kb_article_id = kb_articles.kb_article_id AND ticket_kb_articles.ticket_id = $ticket_id
                WHERE kb_article_archived_at IS NULL
                ORDER BY linked DESC, kb_article_published_at IS NULL, kb_article_title LIMIT 1000");
            $rows = mysqli_fetch_all($sql, MYSQLI_ASSOC);
            $readable = kbClientReadableIds(array_column($rows, 'kb_article_id'), $client_id);
            foreach ($rows as $row) {
                $reach = kbReachFor($row, isset($readable[intval($row['kb_article_id'])]));
                $add($row['kb_article_id'], $row['kb_article_title'], (bool) $row['linked'], selectOptionData([
                    'icon' => 'fas fa-book',
                    'description' => implode(' · ', array_filter([$row['kb_article_published_at'] ? '' : 'Draft', $row['kb_article_summary'], $reach['text']])),
                ]));
            }
            return ['title' => 'Articles that help with ' . ticketReference($source['ticket']), 'options' => $options, 'count' => $count, 'linked' => $linked];
    }

    // LINK_RELATIONS - one kind, or every kind a document or file can be linked to, in groups
    $types = $to !== '' ? [$to] : array_values(array_filter(linkTypesFor($from), function ($type) use ($from) {
        return linkCanEdit($from, $type);
    }));
    foreach ($types as $type) {
        $group = '';
        foreach (linkPickerRecords($from, $source['id'], $type, $client_id) as $row) {
            $item = linkPickerOption($to !== '' ? $row['id'] : "$type:{$row['id']}", $row['name'], (bool) $row['linked'], linkOptionData($type, $row, $client_id));
            $group .= $item;
            $count++;
            $linked += $row['linked'] ? 1 : 0;
        }
        if ($group !== '') {
            $options .= $to !== '' ? $group : '<optgroup label="' . escapeHtml(LINK_ENTITIES[$type]['plural']) . '">' . $group . '</optgroup>';
        }
    }
    $title = $to !== '' ? LINK_ENTITIES[$to]['plural'] . ' linked to ' . $source['name'] : 'Linked to ' . $source['name'];
    if ($from === 'ticket' && $to === 'contact') {
        // Its People tab - who it's about, not who is emailed
        $title = 'People ' . $source['name'] . ' is about';
    }
    return ['title' => $title, 'options' => $options, 'count' => $count, 'linked' => $linked];
}

/*
 * Link $add and unlink $remove (ids, or "type:id" when $to is ''), as the
 * picker closes. ['message', 'type'] for the message after, or ['error'].
 */
function linkPickerSave($from, $id, $to, array $add, array $remove) {
    global $mysqli, $session_name;
    [$source, $why_not] = linkPickerSource($from, $id, $to);
    if (!$source) {
        return ['error' => $why_not];
    }
    $client_id = linkClientId($from, $source['client_id']);
    $source_id = intval($source['id']);
    $ids = function (array $list) {
        return array_values(array_unique(array_filter(array_map('intval', $list))));
    };
    $linked = [];
    $unlinked = [];
    $warning = '';

    switch ("$from|$to") {
        case 'project|ticket':
            $project = $source['project'];
            $skipped = [];
            foreach ($ids($add) as $ticket_id) {
                $ticket = ticketRow($ticket_id);
                if (!$ticket || intval($ticket['ticket_project_id']) === $source_id) {
                    continue;
                }
                $why = projectAddTicket($project, $ticket);
                if ($why === '') {
                    $linked[] = ticketReference($ticket);
                } else {
                    $skipped[] = ticketReference($ticket) . " ($why)";
                }
            }
            foreach ($ids($remove) as $ticket_id) {
                $ticket = ticketRow($ticket_id);
                if ($ticket && intval($ticket['ticket_project_id']) === $source_id && (!intval($ticket['ticket_client_id']) || hasClientAccess($ticket['ticket_client_id']))) {
                    projectRemoveTicket($ticket);
                    $unlinked[] = ticketReference($ticket);
                }
            }
            if ($linked || $unlinked) {
                logAudit("Project", "Edit", "$session_name " . implode(' and ', array_filter([
                    $linked ? 'added ' . count($linked) . ' ticket(s) to' : '',
                    $unlinked ? 'took ' . count($unlinked) . ' ticket(s) out of' : '',
                ])) . " project " . escapeSql($source['name']), $client_id, $source_id);
            }
            if ($skipped) {
                $warning = ' - skipped ' . escapeHtml(implode(', ', $skipped));
            }
            break;

        case 'project_phase|ticket':
            $project = $source['project'];
            $phase_id = intval($source['id']);
            $skipped = [];
            foreach ($ids($add) as $ticket_id) {
                $ticket = ticketRow($ticket_id);
                if (!$ticket) {
                    continue;
                }
                $why = projectAddTicket($project, $ticket, $phase_id);
                if ($why === '') {
                    $linked[] = ticketReference($ticket);
                } else {
                    $skipped[] = ticketReference($ticket) . " ($why)";
                }
            }
            foreach ($ids($remove) as $ticket_id) {
                $ticket = ticketRow($ticket_id);
                if ($ticket && intval($ticket['ticket_project_id']) === intval($project['project_id']) && intval($ticket['ticket_project_phase_id'] ?? 0) === $phase_id
                    && (!intval($ticket['ticket_client_id']) || hasClientAccess($ticket['ticket_client_id']))) {
                    ticketSetPhase($ticket_id, 0);
                    $unlinked[] = ticketReference($ticket);
                }
            }
            if ($linked || $unlinked) {
                logAudit("Project", "Edit", "$session_name " . implode(' and ', array_filter([
                    $linked ? 'put ' . count($linked) . ' ticket(s) in' : '',
                    $unlinked ? 'took ' . count($unlinked) . ' ticket(s) out of' : '',
                ])) . " " . escapeSql($source['name']), $client_id, intval($project['project_id']));
            }
            if ($skipped) {
                $warning = ' - skipped ' . escapeHtml(implode(', ', $skipped));
            }
            break;

        case 'service|ticket':
        case 'ticket|service':
            // service id => ticket ids, either way round
            $pairs = function (array $others) use ($from, $source_id) {
                return array_map(function ($other) use ($from, $source_id) {
                    return $from === 'service' ? [$source_id, $other] : [$other, $source_id];
                }, $others);
            };
            foreach ($pairs($ids($add)) as [$service_id, $ticket_id]) {
                $service = serviceRow($service_id);
                $ticket = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number FROM tickets WHERE ticket_id = " . intval($ticket_id)));
                if ($service && $ticket && intval($service['service_client_id']) === $client_id && !$service['service_archived_at']
                    && serviceLinkTickets($service_id, $client_id, [$ticket_id])) {
                    logAudit("Service", "Link", "$session_name linked ticket " . escapeSql($ticket['ticket_prefix'] . $ticket['ticket_number']) . " to service " . escapeSql($service['service_name']), $client_id, $service_id);
                    $linked[] = $from === 'service' ? $ticket['ticket_prefix'] . $ticket['ticket_number'] : $service['service_name'];
                }
            }
            foreach ($pairs($ids($remove)) as [$service_id, $ticket_id]) {
                mysqli_query($mysqli, "DELETE service_tickets FROM service_tickets JOIN services ON services.service_id = service_tickets.service_id
                    WHERE service_tickets.service_id = " . intval($service_id) . " AND ticket_id = " . intval($ticket_id) . " AND service_client_id = $client_id");
                if (mysqli_affected_rows($mysqli) > 0) {
                    $service_name = (string) getFieldById('services', $service_id, 'service_name');
                    $ticket = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_prefix, ticket_number FROM tickets WHERE ticket_id = " . intval($ticket_id)));
                    $reference = $ticket ? $ticket['ticket_prefix'] . $ticket['ticket_number'] : "#$ticket_id";
                    logAudit("Service", "Unlink", "$session_name unlinked ticket " . escapeSql($reference) . " from service " . escapeSql($service_name), $client_id, $service_id);
                    $unlinked[] = $from === 'service' ? $reference : $service_name;
                }
            }
            break;

        case 'asset|asset':
            // Both ways, each in both assets' History (functions/asset_link.php)
            $linked = assetLinkAdd($source_id, $ids($add));
            foreach ($ids($remove) as $other_id) {
                $name = assetLinkRemove($source_id, $other_id);
                if ($name !== '') {
                    $unlinked[] = $name;
                }
            }
            break;

        case 'ticket|ticket':
            $ticket = $source['ticket'];
            $join = [$source_id];
            foreach ($ids($add) as $related_id) {
                $related = ticketRow($related_id);
                if ($related && $related_id !== $source_id && (!intval($related['ticket_client_id']) || hasClientAccess($related['ticket_client_id']))) {
                    $join[] = $related_id;
                    $linked[] = ticketReference($related);
                }
            }
            if (count($join) > 1) {
                ticketLinkTogether($join);
                logAudit("Ticket", "Link", "$session_name linked ticket " . escapeSql(ticketReference($ticket)) . " with " . (count($join) - 1) . " other ticket(s)", $client_id, $source_id);
            }
            $group = ticketLinkGroup($source_id);
            foreach ($ids($remove) as $related_id) {
                $related = ticketRow($related_id);
                if ($related && $group && ticketLinkGroup($related_id) === $group && (!intval($related['ticket_client_id']) || hasClientAccess($related['ticket_client_id']))
                    && ticketUnlink($related_id)) {
                    logAudit("Ticket", "Unlink", "$session_name took ticket " . escapeSql(ticketReference($related)) . " out of its related tickets", intval($related['ticket_client_id']), $related_id);
                    $unlinked[] = ticketReference($related);
                }
            }
            break;

        case 'ticket|asset':
            // Saved as Edit Ticket saves them - the main one kept while it stays on, the history saying what came and went
            $ticket = $source['ticket'];
            $before = [intval($ticket['ticket_asset_id']), ticketOtherAssetIds($source_id, $ticket['ticket_asset_id'])];
            $now = array_values(array_unique(array_merge(array_filter(array_merge([$before[0]], $before[1])), ticketClientOwnedAssetIds($ids($add), $client_id))));
            $now = array_values(array_diff($now, $ids($remove)));
            $main = in_array($before[0], $now, true) ? $before[0] : ($now[0] ?? 0);
            [$linked, $unlinked] = ticketAssetsSave($source_id, $main, array_values(array_diff($now, [$main])), $before);
            if ($linked || $unlinked) {
                logAudit("Ticket", "Edit", "$session_name changed the assets on ticket " . escapeSql(ticketReference($ticket)), $client_id, $source_id);
            }
            break;

        case 'ticket|cc':
            // As Add CC did - addresses only, not ITFlow's own - and taken off as the x beside one does. Someone at the vendor's
            // domain - one of its CCs', or the ticket's vendor's - is a CC at the vendor (ticketCcVendorGuess()), and so is
            // someone it offered as the vendor's from earlier tickets (ticketVendorPeople()), named as they were then
            $reference = escapeSql(ticketReference($source['ticket']));
            $vendor_people = ticketVendorPeople($source_id);
            $emails = ticketCcEmails($add);
            $theirs = array_values(array_filter($emails, function ($email) use ($vendor_people) {
                return isset($vendor_people[$email]);
            }));
            $added = array_merge(ticketAddCcs($source_id, array_values(array_diff($emails, $theirs))), $theirs ? ticketAddCcs($source_id, $theirs, true) : []);
            foreach ($added as $email) {
                if (($vendor_people[$email]['name'] ?? '') !== '') {
                    mysqli_query($mysqli, "UPDATE ticket_ccs SET ticket_cc_name = '" . escapeSql(mb_substr($vendor_people[$email]['name'], 0, 255)) . "'
                        WHERE ticket_cc_ticket_id = $source_id AND ticket_cc_email = '" . escapeSql($email) . "' AND (ticket_cc_name IS NULL OR ticket_cc_name = '')");
                }
            }
            $vendor_ccs = ticketVendorCcEmails($source_id);
            foreach ($added as $email) {
                $as = in_array(strtolower($email), $vendor_ccs, true) ? 'a CC at the vendor' : 'a CC';
                logTicketHistory($source_id, "$session_name added " . escapeSql($email) . " as $as");
                logAudit("Ticket", "Edit", "$session_name added " . escapeSql($email) . " as $as on ticket $reference", $client_id, $source_id);
            }
            $removed = [];
            foreach (ticketCcEmails($remove) as $email) {
                mysqli_query($mysqli, "DELETE FROM ticket_ccs WHERE ticket_cc_ticket_id = $source_id AND ticket_cc_email = '" . escapeSql($email) . "'");
                if (mysqli_affected_rows($mysqli) > 0) {
                    $removed[] = $email;
                    logTicketHistory($source_id, "$session_name removed " . escapeSql($email) . " as a CC");
                    logAudit("Ticket", "Edit", "$session_name removed " . escapeSql($email) . " as a CC on ticket $reference", $client_id, $source_id);
                }
            }
            if (!$added && !$removed) {
                return ['message' => $add ? 'No new CCs - those are copied in already, not email addresses, or ITFlow\'s own' : 'Nothing changed', 'type' => $add ? 'error' : 'info'];
            }
            $said = function (array $list) {
                return count($list) === 1 ? '<strong>' . escapeHtml($list[0]) . '</strong>' : '<strong>' . count($list) . '</strong> people';
            };
            return ['message' => implode(', ', array_filter([
                $added ? 'Copied in ' . $said($added) : '',
                $removed ? ($added ? 'stopped copying in ' : 'Stopped copying in ') . $said($removed) : '',
            ])), 'type' => 'success'];

        case 'ticket|kb':
            $reference = ticketReference($source['ticket']);
            foreach ($ids($add) as $kb_article_id) {
                $article = kbArticleRow($kb_article_id);
                if (!$article || $article['kb_article_archived_at']) {
                    continue;
                }
                mysqli_query($mysqli, "INSERT IGNORE INTO ticket_kb_articles SET ticket_id = $source_id, kb_article_id = " . intval($kb_article_id));
                if (mysqli_affected_rows($mysqli) > 0) {
                    $linked[] = $article['kb_article_title'];
                    logTicketHistory($source_id, "$session_name linked article " . escapeSql($article['kb_article_title']));
                }
            }
            foreach ($ids($remove) as $kb_article_id) {
                mysqli_query($mysqli, "DELETE FROM ticket_kb_articles WHERE ticket_id = $source_id AND kb_article_id = " . intval($kb_article_id));
                if (mysqli_affected_rows($mysqli) > 0) {
                    $title = (string) getFieldById('kb_articles', $kb_article_id, 'kb_article_title');
                    $unlinked[] = $title;
                    logTicketHistory($source_id, "$session_name unlinked article " . escapeSql($title));
                }
            }
            if ($linked || $unlinked) {
                logAudit("Ticket", "Link", "$session_name " . implode(' and ', array_filter([
                    $linked ? 'linked ' . count($linked) . ' article(s) to' : '',
                    $unlinked ? 'unlinked ' . count($unlinked) . ' article(s) from' : '',
                ])) . " ticket " . escapeSql($reference), $client_id, $source_id);
            }
            break;

        default:
            // LINK_RELATIONS - ids of one kind, or "type:id" for a document's or file's Link
            $by_type = function (array $list) use ($to) {
                $out = [];
                foreach ($list as $value) {
                    [$type, $other] = $to !== '' ? [$to, $value] : array_pad(explode(':', (string) $value, 2), 2, 0);
                    if (intval($other)) {
                        $out[$type][] = intval($other);
                    }
                }
                return $out;
            };
            foreach ($by_type($add) as $type => $others) {
                if ($to === '' && (!in_array($type, linkTypesFor($from), true) || !linkCanEdit($from, $type))) {
                    continue;
                }
                $added = linkAdd($from, $source_id, $type, $others);
                $linked = array_merge($linked, $added);
                if ($added && in_array(linkRelation($from, $type)['table'], ['software_assets', 'software_contacts'], true)) {
                    foreach ($from === 'software' ? [$source_id] : $others as $software_id) {
                        $warning .= softwareSeatWarning($software_id);
                    }
                }
            }
            foreach ($by_type($remove) as $type => $others) {
                if ($to === '' && (!in_array($type, linkTypesFor($from), true) || !linkCanEdit($from, $type))) {
                    continue;
                }
                foreach ($others as $other) {
                    $name = linkRemove($from, $source_id, $type, $other);
                    if ($name !== '') {
                        $unlinked[] = $name;
                    }
                }
            }
    }

    // One message for the lot - what was linked and what was unlinked
    $plural = $to === 'ticket' ? 'tickets' : ($to === 'kb' ? 'articles' : ($from === 'ticket' && $to === 'contact' ? 'people' : ($to !== '' ? strtolower(LINK_ENTITIES[$to]['plural']) : 'records')));
    $names = function (array $list) use ($plural) {
        return count($list) === 1 ? '<strong>' . escapeHtml($list[0]) . '</strong>' : '<strong>' . count($list) . "</strong> $plural";
    };
    $source_html = '<strong>' . escapeHtml($source['name']) . '</strong>';
    if (!$linked && !$unlinked) {
        return ['message' => 'Nothing changed' . $warning, 'type' => $warning ? 'warning' : 'info'];
    }
    $parts = [];
    if ($linked) {
        $parts[] = (count($linked) === 1 ? '' : 'Linked ') . $names($linked) . (count($linked) === 1 ? ' linked to ' : ' to ') . $source_html;
    }
    if ($unlinked) {
        $parts[] = ($linked ? 'unlinked ' : 'Unlinked ') . $names($unlinked) . ($linked ? '' : ' from ' . $source_html);
    }
    return ['message' => implode(', ', $parts) . $warning, 'type' => $warning ? 'warning' : ($linked ? 'success' : 'error')];
}
