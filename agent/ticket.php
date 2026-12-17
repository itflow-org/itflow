<?php

// If client_id is in URI then show client Side Bar and client header
if (isset($_GET['client_id'])) {
    require_once "includes/inc_all_client.php";
    $client_url = "client_id=$client_id&";
} else {
    $agent_banners_later = true; // drawn below, with its client's, once that is known (functions/agent_banner.php)
    require_once "includes/inc_all.php";
    $client_url = '';
}

// Tickets with no client stay visible to restricted agents - clientScopeSql() includes 0
$access_permission_query_overide = clientScopeSql('ticket_client_id');

// Perms
enforceUserPermission('module_support');

// Initialize the HTML Purifier to prevent XSS
require_once "../libs/htmlpurifier/HTMLPurifier.standalone.php";

$purifier_config = HTMLPurifier_Config::createDefault();
$purifier_config->set('Cache.DefinitionImpl', null); // Disable cache by setting a non-existent directory or an invalid one
$purifier_config->set('URI.AllowedSchemes', purifierUriSchemes());
// Classes our scripts act on (ajax-modal fetches a page and runs it) never come from stored HTML
$purifier_config->set('Attr.ForbiddenClasses', ['ajax-modal']);
$purifier = new HTMLPurifier($purifier_config);

// No ticket asked for: as for one that isn't there - the page's scripts below need a ticket
if (!isset($_GET['ticket_id'])) {
    echo emptyStateHtml(['thing' => 'tickets', 'title' => 'That ticket is gone', 'text' => "It may have been deleted, or it isn't one you can open.", 'icon' => 'fa-life-ring', 'filtered' => false,
        'actions' => [['label' => 'Back to Tickets', 'href' => 'tickets.php' . (isset($_GET['client_id']) ? '?client_id=' . intval($_GET['client_id']) : ''), 'icon' => 'fa-arrow-left']]]);
    require_once "../includes/footer.php";
    exit;
}

if (isset($_GET['ticket_id'])) {
    $ticket_id = intval($_GET['ticket_id']);

    $sql = mysqli_query(
        $mysqli,
        "SELECT * FROM tickets
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN users ON ticket_assigned_to = user_id
        LEFT JOIN locations ON ticket_location_id = location_id
        LEFT JOIN assets ON ticket_asset_id = asset_id
        LEFT JOIN asset_interfaces ON interface_asset_id = asset_id AND interface_primary = 1
        LEFT JOIN vendors ON ticket_vendor_id = vendor_id
        LEFT JOIN projects ON ticket_project_id = project_id
        LEFT JOIN quotes ON ticket_quote_id = quote_id
        LEFT JOIN invoices ON ticket_invoice_id = invoice_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        LEFT JOIN categories ON ticket_category = category_id
        WHERE ticket_id = $ticket_id
        $access_permission_query_overide
        LIMIT 1"
    );

    if (mysqli_num_rows($sql) == 0) {
        echo emptyStateHtml(['thing' => 'tickets', 'title' => 'That ticket is gone', 'text' => "It may have been deleted, or it isn't one you can open.", 'icon' => 'fa-life-ring', 'filtered' => false,
        'actions' => [['label' => 'Back to Tickets', 'href' => 'tickets.php' . (isset($_GET['client_id']) ? '?client_id=' . intval($_GET['client_id']) : ''), 'icon' => 'fa-arrow-left']]]);

        require_once "../includes/footer.php";
    } else {

        $ticket = mysqli_fetch_assoc($sql);
        // A case with one of our vendors, to an agent the Vendors permission keeps out - its name only
        $ticket = $ticket ? vendorRedact($ticket, $ticket['ticket_vendor_id']) : $ticket;

        // Seen - no longer in bold on this agent's tickets list (functions/ticket_read.php)
        ticketMarkRead($ticket_id, $session_user_id);

        $client_id = intval($ticket['client_id']);
        $client_name = escapeHtml($ticket['client_name']);
        // Our own work - no client, never billable (functions/ticket_internal.php)
        $ticket_internal = ticketIsInternal($ticket);

        $ticket_prefix = escapeHtml($ticket['ticket_prefix']);
        $ticket_number = intval($ticket['ticket_number']);
        $ticket_reference = "$ticket_prefix$ticket_number";
        $ticket_source = escapeHtml($ticket['ticket_source']);
        $ticket_category = intval($ticket['ticket_category']);
        $ticket_category_display = escapeHtml($ticket['category_name']);
        $ticket_subject = escapeHtml($ticket['ticket_subject']);
        // Pictures from other sites held back until Show pictures (functions/ticket_pictures.php)
        $ticket_details = ticketHtmlForAgents($purifier, $ticket['ticket_details']);
        $ticket_priority = escapeHtml($ticket['ticket_priority']);
        $ticket_billable = $ticket_internal ? 0 : intval($ticket['ticket_billable']);
        $ticket_scheduled_for = escapeHtml($ticket['ticket_schedule']);
        $ticket_onsite = intval($ticket['ticket_onsite']);

        $ticket_feedback = $ticket['ticket_feedback'] === 'Bad' ? 'Not Good' : escapeHtml($ticket['ticket_feedback']); // as the portal's button says it

        $ticket_status = intval($ticket['ticket_status_id']);
        $ticket_status_id = intval($ticket['ticket_status_id']);
        $ticket_status_name = escapeHtml($ticket['ticket_status_name']);
        $ticket_status_color = escapeHtml($ticket['ticket_status_color']);

        $ticket_vendor_ticket_number = escapeHtml($ticket['ticket_vendor_ticket_number']);
        $ticket_created_at = escapeHtml($ticket['ticket_created_at']);
        // When it was opened - the date and time on hover
        $ticket_created_at_ago = '<span title="' . formatDateTime($ticket['ticket_created_at']) . '">' . timeAgo($ticket['ticket_created_at']) . '</span>';
        $ticket_created_by = intval($ticket['ticket_created_by']);
        $ticket_date = date('Y-m-d', strtotime($ticket_created_at));
        $ticket_first_response_at = escapeHtml($ticket['ticket_first_response_at']);
        $ticket_sla_id = intval($ticket['ticket_sla_id']);
        $ticket_response_due_at = escapeHtml($ticket['ticket_response_due_at']);
        $ticket_resolution_due_at = escapeHtml($ticket['ticket_resolution_due_at']);
        $ticket_response_sla_met = $ticket['ticket_response_sla_met'];
        $ticket_resolution_sla_met = $ticket['ticket_resolution_sla_met'];
        $ticket_sla_paused = intval($ticket['ticket_status_pauses_sla']);
        $ticket_sla_name = "None";
        if ($ticket_sla_id) {
            $sla_name_sql = mysqli_query($mysqli, "SELECT sla_name FROM slas WHERE sla_id = $ticket_sla_id");
            if (mysqli_num_rows($sla_name_sql)) {
                $ticket_sla_name = escapeHtml(mysqli_fetch_assoc($sla_name_sql)['sla_name']);
            }
        }
        $ticket_resolved_at = escapeHtml($ticket['ticket_resolved_at']);
        $ticket_resolved_at_ago = timeAgo($ticket['ticket_resolved_at']);
        $ticket_closed_at = escapeHtml($ticket['ticket_closed_at']);
        $ticket_closed_at_ago = timeAgo($ticket['ticket_closed_at']);
        $ticket_closed_by = intval($ticket['ticket_closed_by']);

        // The three states the page keys its controls off
        $ticket_is_closed = !empty($ticket_closed_at);
        $ticket_is_resolved = !empty($ticket_resolved_at);
        $ticket_is_open = !$ticket_is_resolved && !$ticket_is_closed;
        $can_edit_ticket = lookupUserPermission("module_support") >= 2;

        $ticket_assigned_to_display = formatAssignee($ticket['ticket_assigned_to'], $ticket['user_name'], $ticket['user_avatar'], $ticket_is_open);

        // Tab Title // No Sanitizing needed
        $page_title = $ticket['ticket_subject'];
        $tab_title = "{$ticket['ticket_prefix']}{$ticket['ticket_number']}";

        $contact_id = intval($ticket['contact_id']);
        $contact_client_id = intval($ticket['contact_client_id']);
        $contact_name = escapeHtml($ticket['contact_name']);
        $contact_photo = escapeHtml($ticket['contact_photo']);
        $contact_title = escapeHtml($ticket['contact_title']);
        $contact_email = escapeHtml($ticket['contact_email']);
        $contact_phone_country_code = escapeHtml($ticket['contact_phone_country_code']);
        $contact_phone = escapeHtml(formatPhoneNumber($ticket['contact_phone'], $contact_phone_country_code));
        $contact_extension = escapeHtml($ticket['contact_extension']);
        $contact_mobile_country_code = escapeHtml($ticket['contact_mobile_country_code']);
        $contact_mobile = escapeHtml(formatPhoneNumber($ticket['contact_mobile'], $contact_mobile_country_code));

        $asset_id = intval($ticket['asset_id']);
        $asset_name = escapeHtml($ticket['asset_name']);
        $asset_type = escapeHtml($ticket['asset_type']);
        $asset_icon = getAssetIcon($asset_type);

        $vendor_id = intval($ticket['ticket_vendor_id']);
        $vendor_name = escapeHtml($ticket['vendor_name']);
        $vendor_phone_country_code = escapeHtml($ticket['vendor_phone_country_code']);
        $vendor_phone = escapeHtml(formatPhoneNumber($ticket['vendor_phone'], $vendor_phone_country_code));
        $vendor_email = escapeHtml($ticket['vendor_email']);
        $vendor_website = escapeHtml($ticket['vendor_website']);

        $location_id = intval($ticket['location_id']);
        $location_name = escapeHtml($ticket['location_name']);
        $location_phone = formatPhoneNumber($ticket['location_phone']);

        $quote_id = intval($ticket['ticket_quote_id']);
        $quote_prefix = escapeHtml($ticket['quote_prefix']);
        $quote_number = intval($ticket['quote_number']);
        // The quote row may have been deleted out from under the ticket
        $quote_reference = $quote_number ? "$quote_prefix$quote_number" : "#$quote_id";

        $invoice_id = intval($ticket['ticket_invoice_id']);
        $invoice_prefix = escapeHtml($ticket['invoice_prefix']);
        $invoice_number = intval($ticket['invoice_number']);
        // Same for the invoice - fall back to the id rather than rendering a bare 0
        $invoice_reference = $invoice_number ? "$invoice_prefix$invoice_number" : "#$invoice_id";

        $project_id = intval($ticket['project_id']);
        $project_name = escapeHtml($ticket['project_name']);
        $project_manager = intval($ticket['project_manager']);
        $project_manager_name = '';
        if ($project_manager) {
            $project_manager_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_name FROM users WHERE user_id = $project_manager"));
            $project_manager_name = escapeHtml($project_manager_row['user_name']);
        }
        // How far along the project it is part of is - and where its page is
        $project_stats = $project_id ? projectStats([$project_id])[$project_id] : null;
        $project_url = $project_id ? escapeHtml(projectUrl($project_id, $ticket['project_client_id'])) : '';
        // The phase of it the ticket is in, while it is one of its project's (functions/project_phase.php)
        $ticket_phase = $project_id && intval($ticket['ticket_project_phase_id'] ?? 0) ? projectPhaseRow($ticket['ticket_project_phase_id']) : null;
        if ($ticket_phase && intval($ticket_phase['project_phase_project_id']) !== $project_id) {
            $ticket_phase = null;
        }

        $ticket_created_by_display = '';
        if ($ticket_created_by) {
            $created_by_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_name, user_avatar FROM users WHERE user_id = $ticket_created_by"));
            $ticket_created_by_display = escapeHtml($created_by_row['user_name'] ?? '');
        }

        $ticket_closed_by_display = '';
        if ($ticket_is_closed) {
            $ticket_closed_by_display = 'User';
            if (!empty($ticket_closed_by)) {
                $closed_by_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_name FROM users WHERE user_id = $ticket_closed_by"));
                $ticket_closed_by_display = escapeHtml($closed_by_row['user_name']);
            }
        }

        /*
         * How much else this contact has open. The old queries compared the
         * integer ticket_status column against the string 'Closed', which MySQL
         * casts to 0 - so "open" matched every ticket and "closed" matched none.
         * Resolution state lives in ticket_resolved_at, same as the ticket list.
         */
        // The other open tickets for the same person or device - a duplicate, or a
        // problem with something bigger behind it, shows up while working this one
        $also_open = empty($ticket['ticket_resolved_at']) && empty($ticket['ticket_closed_at'])
            ? ticketAlsoOpen($contact_id, intval($ticket['ticket_asset_id']), $ticket_id, 6) : [];

        // The tickets it is linked with - the same outage at other clients, say (functions/ticket_link.php)
        $related = ticketRelated($ticket_id);
        $related_hidden = ticketLinkHidden($ticket_id, count($related));
        // This one and the open ones, for one update or resolve to them all
        $related_open_ids = array_merge($ticket_is_closed ? [] : [$ticket_id], array_map('intval', array_column(array_filter($related, function ($other) {
            return $other['is_open'];
        }), 'ticket_id')));
        $related_open_query = implode('&amp;', array_map(function ($id) {
            return 'ticket_ids[]=' . $id;
        }, $related_open_ids));

        // Reply counts, one pass - these drive the conversation filter
        $reply_counts = array('total' => 0, 'public' => 0, 'internal' => 0);
        $sql_reply_counts = mysqli_query(
            $mysqli,
            "SELECT ticket_reply_type, COUNT(ticket_reply_id) AS reply_count
            FROM ticket_replies
            WHERE ticket_reply_archived_at IS NULL AND ticket_reply_ticket_id = $ticket_id
            GROUP BY ticket_reply_type"
        );
        while ($reply_count_row = mysqli_fetch_assoc($sql_reply_counts)) {
            $reply_count = intval($reply_count_row['reply_count']);
            $reply_counts['total'] += $reply_count;
            if ($reply_count_row['ticket_reply_type'] == 'Internal') {
                $reply_counts['internal'] += $reply_count;
            } else {
                $reply_counts['public'] += $reply_count;
            }
        }

        // Get Total Ticket Time
        $ticket_total_reply_time = escapeHtml(mysqli_fetch_assoc(mysqli_query(
            $mysqli,
            "SELECT SEC_TO_TIME(SUM(TIME_TO_SEC(ticket_reply_time_worked))) AS ticket_total_reply_time
            FROM ticket_replies WHERE ticket_reply_archived_at IS NULL AND ticket_reply_ticket_id = $ticket_id"
        ))['ticket_total_reply_time']);
        // And who logged it, most first - shown under the total when more than one agent did
        $ticket_time_by_agent = mysqli_fetch_all(mysqli_query($mysqli, "SELECT user_name, SUM(TIME_TO_SEC(ticket_reply_time_worked)) AS seconds
            FROM ticket_replies JOIN users ON user_id = ticket_reply_by
            WHERE ticket_reply_archived_at IS NULL AND ticket_reply_ticket_id = $ticket_id AND ticket_reply_type != 'Client'
            GROUP BY user_id, user_name HAVING seconds > 0 ORDER BY seconds DESC, user_name"), MYSQLI_ASSOC);

        /*
         * Agents who have worked this ticket. The old query joined every reply's
         * ticket_reply_by against users, but a Client reply stores a CONTACT id
         * there - so any contact whose id collided with a user id showed up as a
         * collaborator. That is the bug the old commented-out block ran into.
         */
        $ticket_collaborators = escapeHtml(mysqli_fetch_assoc(mysqli_query(
            $mysqli,
            "SELECT GROUP_CONCAT(DISTINCT user_name ORDER BY user_name SEPARATOR ', ') AS user_names
            FROM ticket_replies
            INNER JOIN users ON ticket_reply_by = user_id
            WHERE ticket_reply_archived_at IS NULL
            AND ticket_reply_ticket_id = $ticket_id
            AND ticket_reply_type != 'Client'"
        ))['user_names']);

        /*
         * Its replies - with whether each of yours was emailed, and who to. A long conversation - over 40 - starts with its
         * newest 30, the rest a click away (Show 12 Older, ?replies=all); newest or oldest first is each agent's own.
         */
        $replies_all = ($_GET['replies'] ?? '') === 'all' || $reply_counts['total'] <= 40;
        $replies_oldest_first = userTicketPreferences($session_user_id)['oldest_first'];
        $reply_select_sql = "SELECT " . ticketReplyAuthorSql() . ", contact_photo, ticket_reply, ticket_reply_by, ticket_reply_created_at, ticket_reply_id,
            ticket_reply_time_worked, ticket_reply_type, ticket_reply_updated_at, user_avatar, user_id, user_name, " . ticketReplyVendorColumn() . ", " . ticketStrangerColumns() . ",
            " . (ticketReplyFromReady() ? 'ticket_reply_from_email' : 'NULL AS ticket_reply_from_email') . ",
            " . (ticketWorkTimesReady() ? 'ticket_reply_work_start, ticket_reply_work_end,' : 'NULL AS ticket_reply_work_start, NULL AS ticket_reply_work_end,') . "
            " . (ticketReplyEmailReady() ? 'ticket_reply_emailed, ticket_reply_emailed_to' : 'NULL AS ticket_reply_emailed, NULL AS ticket_reply_emailed_to') . "
            FROM ticket_replies
            LEFT JOIN users ON ticket_reply_by = user_id
            LEFT JOIN contacts ON ticket_reply_by = contact_id
            WHERE ticket_reply_ticket_id = $ticket_id
            AND ticket_reply_archived_at IS NULL";
        $ticket_reply_rows = mysqli_fetch_all(mysqli_query($mysqli, "$reply_select_sql ORDER BY ticket_reply_id DESC" . ($replies_all ? '' : ' LIMIT 30')), MYSQLI_ASSOC);
        $replies_older = $reply_counts['total'] - count($ticket_reply_rows);
        // The ones pinned to the top - a handover note, how the client wants to be reached (database 4.7.4) - older ones too
        $ticket_pinned = [];
        if (ticketPinsReady()) {
            $pinned_ids = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($mysqli, "SELECT ticket_reply_id FROM ticket_replies
                WHERE ticket_reply_ticket_id = $ticket_id AND ticket_reply_archived_at IS NULL AND ticket_reply_pinned_at IS NOT NULL ORDER BY ticket_reply_pinned_at DESC")), 0));
            $pinned_rows = array_column($ticket_reply_rows, null, 'ticket_reply_id');
            $pinned_missing = array_diff($pinned_ids, array_map('intval', array_keys($pinned_rows)));
            if ($pinned_missing) {
                $pinned_rows += array_column(mysqli_fetch_all(mysqli_query($mysqli, "$reply_select_sql AND ticket_reply_id IN (" . implode(',', $pinned_missing) . ")"), MYSQLI_ASSOC), null, 'ticket_reply_id');
            }
            foreach ($pinned_ids as $pinned_id) {
                if (isset($pinned_rows[$pinned_id])) {
                    $ticket_pinned[$pinned_id] = $pinned_rows[$pinned_id];
                }
            }
        }
        // When you last had it open - what came in after, from someone else, gets a line above it (ticket_views, kept by
        // agent/js/ticket_collision_detection.js; the page keeps the first it was given as it is drawn again)
        $replies_seen_before = strtotime((string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT MAX(view_timestamp) FROM ticket_views
            WHERE view_ticket_id = $ticket_id AND view_user_id = " . intval($session_user_id)))[0] ?? '')) ?: 0;
        $ticket_last_reply_id = $ticket_reply_rows ? intval($ticket_reply_rows[0]['ticket_reply_id']) : 0;
        // Who each internal note @mentions - "Mentions you" on yours (functions/ticket_mention.php)
        $reply_mentions = ticketMentionsForTicket($ticket_id);
        // Whether each email went, from the mail queue while it has them
        $reply_email_states = ticketReplyEmailStates($ticket_reply_rows);
        // Which replies were texts, either way, and whether the ones out went (functions/sms.php)
        $reply_sms_states = smsRepliesForTicket($ticket_id);
        $reply_email_queue_url = $session_is_admin ? '/admin/mail_queue.php?q=' . rawurlencode('[' . ticketReference($ticket) . ']') : '';

        /*
         * Every attachment on the ticket in one query, split by reply. The page
         * used to fire one attachment query per reply as it rendered.
         */
        $ticket_attachments = array();       // attachments on the ticket itself
        $reply_attachments = array();        // attachments keyed by reply id
        $ticket_has_pictures = false;        // any to open in the previewer
        $sql_all_attachments = mysqli_query(
            $mysqli,
            "SELECT ticket_attachment_id, ticket_attachment_name, ticket_attachment_reference_name, ticket_attachment_created_at, ticket_attachment_reply_id, ticket_attachment_ticket_id
            FROM ticket_attachments WHERE ticket_attachment_ticket_id = $ticket_id" . ticketAttachmentsListedSql()
        );
        while ($attachment_row = mysqli_fetch_assoc($sql_all_attachments)) {
            $attachment_reply_id = intval($attachment_row['ticket_attachment_reply_id']);
            if ($attachment_reply_id) {
                $reply_attachments[$attachment_reply_id][] = $attachment_row;
            } else {
                $ticket_attachments[] = $attachment_row;
            }
            $ticket_has_pictures = $ticket_has_pictures || ticketAttachmentIsImage($attachment_row['ticket_attachment_name']);
        }
        // How each one is listed - in Files already, Save to Files, Delete (functions/ticket_attachment_files.php)
        $attachment_ctx = [
            'saved' => ticketAttachmentSavedFiles(array_column(array_merge($ticket_attachments, ...array_values($reply_attachments)), 'ticket_attachment_id'), $client_id),
            'client_id' => $client_id,
            'can_save' => lookupUserPermission('module_support') >= 2,
            'can_delete' => lookupUserPermission('module_support') >= 3,
        ];

        // Get CCs
        // The client's first, then the vendor's (functions/ticket_vendor.php)
        $sql_ticket_ccs = mysqli_query($mysqli, "SELECT ticket_cc_email, ticket_cc_name, ticket_cc_id, " . ticketCcVendorColumn() . " FROM ticket_ccs WHERE ticket_cc_ticket_id = $ticket_id
            ORDER BY ticket_cc_vendor, ticket_cc_name = '', ticket_cc_name, ticket_cc_email");
        $cc_count = mysqli_num_rows($sql_ticket_ccs);

        // Its assets besides its main one, by name
        $sql_additional_assets = mysqli_query($mysqli, "SELECT assets.asset_id, asset_name, asset_type, asset_make, asset_model FROM assets, ticket_assets
            WHERE assets.asset_id = ticket_assets.asset_id
            AND ticket_id = $ticket_id
            AND assets.asset_id != $asset_id
            ORDER BY asset_name ASC"
        );

        // Its tasks, in their order - the ones still to do, and the done ones (the Tasks card in the side)
        $task_rows = mysqli_fetch_all(mysqli_query($mysqli, "SELECT task_completed_at, task_id, task_name FROM tasks WHERE task_ticket_id = $ticket_id ORDER BY task_order ASC, task_id ASC"), MYSQLI_ASSOC);
        $tasks_to_do = array_values(array_filter($task_rows, function ($task_row) {
            return empty($task_row['task_completed_at']);
        }));
        $tasks_done = array_values(array_filter($task_rows, function ($task_row) {
            return !empty($task_row['task_completed_at']);
        }));
        $task_count = count($task_rows);
        $completed_task_count = count($tasks_done);

        // Tasks Completed Percent
        $tasks_completed_percent = 0;
        if ($task_count) {
            $tasks_completed_percent = round(($completed_task_count / $task_count) * 100);
        }

        // Tasks still open block resolving the ticket - the page says so rather than just hiding the button
        $tasks_block_resolve = $task_count !== $completed_task_count;
        $open_task_count = $task_count - $completed_task_count;
        // Tasks are added and changed while it's open; a resolved ticket with none has no Tasks card - nothing to add to it now
        $can_change_tasks = !$ticket_is_resolved && $can_edit_ticket;
        $show_tasks = $task_count || $can_change_tasks;

        /*
         * All approvals for this ticket's tasks in one query. The task loop used
         * to run two approval queries per row.
         */
        $task_approvals = array();
        if ($task_count) {
            $sql_task_approvals = mysqli_query(
                $mysqli,
                "SELECT approval_id, approval_task_id, approval_scope, approval_type,
                    approval_required_user_id, approval_created_by, approval_status
                FROM task_approvals
                INNER JOIN tasks ON approval_task_id = task_id
                WHERE task_ticket_id = $ticket_id
                AND approval_status IN ('pending','declined')"
            );
            while ($approval_row = mysqli_fetch_assoc($sql_task_approvals)) {
                $task_approvals[intval($approval_row['approval_task_id'])][] = $approval_row;
            }
        }

        /*
         * Ticket history. agent/post/ticket.php has been writing priority, SLA,
         * contact, CC and asset changes here all along - the page fetched
         * the rows and then never rendered them.
         */
        $sql_ticket_history = mysqli_query($mysqli, "SELECT ticket_history_id, ticket_history_description, ticket_history_created_at
            FROM ticket_history
            WHERE ticket_history_ticket_id = $ticket_id
            ORDER BY ticket_history_id DESC"
        );
        $ticket_history_rows = mysqli_fetch_all($sql_ticket_history, MYSQLI_ASSOC);
        $ticket_history_count = count($ticket_history_rows);
        // Its newest change - for the page to say when someone changes it after it was opened (agent/js/ticket_collision_detection.js)
        $ticket_last_change_id = $ticket_history_rows ? intval($ticket_history_rows[0]['ticket_history_id']) : 0;

        /*
         * The single most useful thing on the page: which clock is running and
         * how long is left - the badge on the SLA row in Details. Everything else about the SLA is detail.
         */
        $sla_badge = '';        // what the badge says - the row already says "SLA"
        $sla_badge_class = '';
        $sla_badge_icon = 'fa-stopwatch';
        $sla_badge_title = '';  // when it is or was due, on hover

        /*
         * Only surface the SLA field when SLAs are actually in play - either this
         * ticket has one, or plans exist to assign. Mirrors $sla_filter_in_use on
         * agent/tickets.php so an install that does not use SLAs never sees them.
         * The count is only queried when the ticket has no SLA of its own.
         */
        $sla_in_use = $ticket_sla_id > 0;
        if (!$sla_in_use && $can_edit_ticket) {
            $sla_in_use = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(sla_id) FROM slas WHERE sla_archived_at IS NULL"))[0] > 0;
        }
        if ($ticket_sla_id) {
            $sla_next_due = empty($ticket_first_response_at) ? $ticket_response_due_at : $ticket_resolution_due_at;
            $sla_next_label = empty($ticket_first_response_at) ? 'First response due' : 'Resolution due';
            // By the clock running now - once answered, a late first response gives way to the resolution's, its miss shown on Respond by
            $sla_breached = ticketSlaBreached($ticket);

            if ($sla_breached) {
                $sla_badge = 'Breached';
                $sla_badge_class = 'text-bg-danger';
                $sla_badge_icon = 'fa-exclamation-triangle';
            } elseif (!$ticket_is_open) {
                $sla_badge = 'Met';
                $sla_badge_class = 'text-bg-success';
                $sla_badge_icon = 'fa-check';
            } elseif ($ticket_sla_paused) {
                $sla_badge = 'Paused';
                $sla_badge_class = 'text-bg-secondary';
                $sla_badge_icon = 'fa-pause';
                $sla_badge_title = 'While it is ' . escapeHtml($ticket['ticket_status_name']);
            } elseif (!empty($sla_next_due)) {
                $sla_overdue = strtotime($sla_next_due) < time();
                // An overdue clock says so plainly rather than "Resolution due 1 minute ago"
                $sla_badge = $sla_overdue ? (empty($ticket_first_response_at) ? 'First response' : 'Resolution') . ' overdue' : $sla_next_label . ' ' . timeAgo($sla_next_due);
                $sla_badge_class = $sla_overdue ? 'text-bg-danger' : 'bg-body-tertiary text-body border';
                $sla_badge_icon = $sla_overdue ? 'fa-exclamation-triangle' : 'fa-stopwatch';
                $sla_badge_title = formatDateTime($sla_next_due) . (!empty($ticket_first_response_at) && ticketSlaResponseMissed($ticket) ? ' - the first response was late' : '');
            }
        }

        // Due date from the edit modal - it was saved and never shown anywhere
        $ticket_due_at = escapeHtml($ticket['ticket_due_at']);
        $ticket_due_overdue = $ticket_due_at && $ticket_is_open && strtotime($ticket_due_at) < time();

        // How the ticket arrived, in words rather than the raw source value ("via Agent")
        if ($ticket_source == 'Email') {
            $ticket_opened_wording = "Came in by email $ticket_created_at_ago";
        } elseif ($ticket_source == 'Portal') {
            $ticket_opened_wording = "Submitted in the client portal $ticket_created_at_ago";
        } elseif ($ticket_source == 'Recurring') {
            $ticket_opened_wording = "Created $ticket_created_at_ago from a recurring ticket";
        } elseif ($ticket_source == 'API') {
            $ticket_opened_wording = "Created $ticket_created_at_ago through the API";
        } elseif ($ticket_source == 'Text') {
            $ticket_opened_wording = "Came in by text $ticket_created_at_ago";
        } elseif ($ticket_source == 'RMM') {
            $ticket_opened_wording = "Opened $ticket_created_at_ago by an RMM alert";
        } elseif ($ticket_source == 'Managed') {
            $ticket_opened_wording = "Opened $ticket_created_at_ago by a problem on a managed instance";
        } elseif ($ticket_source && $ticket_source !== 'Agent') {
            $ticket_opened_wording = "Opened $ticket_created_at_ago via $ticket_source";
        } else {
            $ticket_opened_wording = "Opened $ticket_created_at_ago" . ($ticket_created_by_display ? " by $ticket_created_by_display" : '');
        }

        /*
         * Statuses an agent can pick by hand, shared by the status menu in the
         * Details panel and the reply form. New and Closed are system-managed.
         */
        $ticket_status_options = array();
        if ($can_edit_ticket && $ticket_is_open) {
            $sql_ticket_status_options = mysqli_query($mysqli, "SELECT ticket_status_id, ticket_status_name, ticket_status_color FROM ticket_statuses WHERE ticket_status_id != 1 AND ticket_status_id != 5 AND ticket_status_active = 1 ORDER BY ticket_status_order, ticket_status_id");
            while ($status_option_row = mysqli_fetch_assoc($sql_ticket_status_options)) {
                $ticket_status_options[] = $status_option_row;
            }
        }

        // An emailed reply needs an address to go to and mail set up to send it -
        // without mail configured the option used to save as public and email nobody
        $can_email_reply = !empty($contact_email) && !empty($config_smtp_provider);
        // Who it goes to - the To line, kept for the ticket (functions/ticket_reply_recipients.php)
        $reply_to = $can_email_reply && $can_edit_ticket && $ticket_is_open && ticketReplyRecipientsReady() ? ticketReplyRecipients($ticket_id) : [];
        // A text reply - to its contact's mobile, or the number texting on it (functions/sms.php)
        $sms_recipient = smsTicketRecipient($ticket);
        // Texted in while texting is Receive only - replies can't be texted, so the box says how to reach them
        $sms_texted_in = $sms_recipient ? '' : smsTicketTextedInNumber($ticket);

        // The Resolve confirmation says what resolving does - resolve_ticket emails the
        // contact when client notifications are on, and the nightly job closes it later
        $resolve_confirm_text = '';
        if (!empty($config_smtp_provider) && $config_ticket_client_general_notifications == 1 && $contact_email) {
            $resolve_confirm_text .= "$contact_name is emailed that it is resolved. ";
        }
        if ($config_ticket_autoclose_hours > 0) {
            $resolve_confirm_text .= "It closes on its own after $config_ticket_autoclose_hours hours unless the client replies.";
        }

        // AI - offered only when a model is set up for it and the role may use AI (functions/ai_ticket.php)
        $ai_summary_available = aiReady('Tickets');
        $ai_triage_available = $ai_summary_available && $can_edit_ticket && $ticket_is_open && aiTriageReady();
        // A ticket with no client is written up in your own company's documents, when there is one
        $ai_document_client_id = $client_id ?: intval($config_internal_client_id ?? 0);
        $ai_document_available = $can_edit_ticket && $ai_document_client_id > 0 && aiReady('Documentation');
        // Write up for the Knowledge Base - with AI when it is set up for documentation, otherwise from the ticket's own words
        $kb_write_up_available = kbCan(2);
        // What AI triage suggests that the ticket doesn't have yet
        $ai_triage = $ai_summary_available && aiTriageReady() ? aiTriageRow($ticket_id) : null;
        $ai_triage_changes = $ai_triage && $ai_triage['ai_triage_state'] === 'suggested' && $ticket_is_open ? aiTriageChanges($ai_triage, $ticket) : [];

        // Billing actions, decided once - the header shows Invoice once the work is done
        $show_quote_button = $can_edit_ticket && $config_module_enable_accounting && $ticket_billable == 1 && empty($quote_id) && empty($invoice_id) && lookupUserPermission("module_sales") >= 2;
        // Prepaid hours on a contract it drew from - all of it covered leaves nothing to invoice
        $ticket_prepaid_kept_out = false;
        $ticket_prepaid_uses = $config_module_enable_accounting && lookupUserPermission("module_sales") >= 1 ? contractHoursTicketUses($ticket_id, $ticket_prepaid_kept_out) : [];
        $ticket_prepaid_hours = round(array_sum(array_column($ticket_prepaid_uses, 'contract_block_use_hours')), 2);
        $ticket_prepaid_full = in_array('1', array_map('strval', array_column($ticket_prepaid_uses, 'contract_block_use_full')), true);
        $show_invoice_button = $can_edit_ticket && $config_module_enable_accounting && $ticket_billable == 1 && empty($invoice_id) && !$ticket_prepaid_full && lookupUserPermission("module_sales") >= 2;

        // Trips - the driving done for it: anyone working it can log theirs (functions/trips.php)
        $show_trips = moduleOn('trips') && $client_id > 0;
        $ticket_trips = $show_trips ? tripsFor('trip_ticket_id', $ticket_id, 5) : [];
        [$ticket_trip_count, $ticket_trip_miles] = $show_trips ? tripTotalsFor('trip_ticket_id', $ticket_id) : [0, 0.0];

        // Parts and materials used on it - added by anyone working it, billed with it (functions/ticket_parts.php)
        $show_parts = $config_module_enable_accounting && $client_id > 0 && ticketPartsReady();
        $ticket_parts = $show_parts ? ticketPartsFor($ticket_id) : [];
        $ticket_part_totals = $show_parts ? ticketPartsTotals($ticket_id) : ['count' => 0, 'to_bill' => 0, 'value' => 0.0, 'unpriced' => 0];
        $can_add_parts = $show_parts && $can_edit_ticket;
        $can_see_part_prices = ticketPartCanPrice(1);
        // Invoice opens for parts still to bill too, when its time is billed already or isn't billable
        $show_invoice_button = $show_invoice_button || ($can_edit_ticket && $ticket_part_totals['to_bill'] > 0 && ticketPartCanPrice(2));

        // Values in the Details panel are links only when they can actually be changed
        $can_change_fields = $can_edit_ticket && !$ticket_is_closed;
        // Additional agents helping the one it is assigned to (functions/ticket_helpers.php)
        $helpers = ticketHelpersReady() ? ticketHelpers($ticket_id) : [];
        $can_change_helpers = $can_change_fields && ticketHelpersReady() && lookupUserPermission('module_support') >= 2;
        // Assets, documentation and people copied in can be linked until it is closed
        $can_link = $can_edit_ticket && !$ticket_is_closed;

        // Waiting on the vendor - since when, how long they take, and who is told when they haven't answered. On the vendor card,
        // or under the CCs when the ticket has no vendor (functions/ticket_vendor.php)
        // From the ticket as it is, not as redacted for an agent the Vendors permission keeps out: their SLA sets the wait
        $vendor_wait = !empty($ticket['ticket_vendor_waiting_at']) ? ticketVendorWaitState(ticketVendorWaitRow($ticket_id)) : null;
        $vendor_wait_html = '';
        if ($vendor_wait) {
            $vendor_wait_when = function ($datetime) {
                return escapeHtml(date(date('Y', strtotime($datetime)) === date('Y') ? 'D, M j, g:i A' : 'M j, Y, g:i A', strtotime($datetime)));
            };
            $vendor_wait_who = intval($ticket['ticket_assigned_to']) ? escapeHtml($ticket['user_name']) : 'the admins';
            $vendor_wait_line = $vendor_wait['late']
                ? 'Past the ' . escapeHtml($vendor_wait['takes']) . ' they take' . ($vendor_wait['chased'] !== '' ? " - $vendor_wait_who " . ($vendor_wait_who === 'the admins' ? 'were' : 'was') . ' told ' . $vendor_wait_when($vendor_wait['chased']) : '')
                : 'If they haven\'t answered by ' . $vendor_wait_when($vendor_wait['due']) . ", $vendor_wait_who " . ($vendor_wait_who === 'the admins' ? 'are' : 'is') . ' told';
            $vendor_wait_html = '<div class="d-flex align-items-start gap-2 mt-2 small" data-vendor-wait>'
                . '<i class="fas fa-fw fa-hourglass-half mt-1 ' . ($vendor_wait['late'] ? 'text-warning' : 'text-secondary') . '"></i>'
                . '<div class="flex-grow-1 min-w-0">'
                . '<div class="' . ($vendor_wait['late'] ? 'text-warning-emphasis fw-semibold' : '') . '" title="Since ' . $vendor_wait_when($vendor_wait['since']) . '">Waiting on ' . ($vendor_id ? 'them' : 'the vendor') . ' &middot; ' . ticketVendorWaitFor($vendor_wait['since']) . '</div>'
                . '<div class="text-body-secondary">' . $vendor_wait_line . '</div>'
                . '</div>'
                . ($can_edit_ticket ? '<a class="ticket-cc-remove" href="post.php?vendor_wait=' . $ticket_id . '&wait=0&csrf_token=' . $_SESSION['csrf_token'] . '" title="Stop waiting on them - they answered another way, by phone or in their portal"><i class="fas fa-fw fa-times"></i></a>' : '')
                . '</div>';
        }

        $ticket_tags = tagsForRecord('ticket', $ticket_id);
        $ticket_tags_display = tagPills('ticket', $ticket_id, $ticket_tags, $client_id ? "tickets.php?client_id=$client_id&" : 'tickets.php?', $can_change_fields);

        // The banners, with the client's when the ticket was opened without the client around it (functions/agent_banner.php)
        echo agentBannersHtml($client_id);

        ?>

        <link rel="stylesheet" href="<?= staticFileUrl('/agent/css/ticket.css') ?>">

        <?php
        /*
         * The way here: the list across every client it was opened from, if it was, then its client - and, opened
         * from its project, the project in place of Tickets, back to it as it was opened (navFrom(), functions/agent_nav.php)
         */
        [$from_list, $from_project] = navFrom();
        $from_project = $from_project && $project_id;
        ?>
        <ol class="breadcrumb d-print-none">
            <?= navFromCrumb() ?>
            <?php if ($client_url) { ?>
                <li class="breadcrumb-item"><a href="client_overview.php?client_id=<?= $client_id ?>"><?= $client_name ?></a></li>
            <?php } ?>
            <?php if ($from_project) { ?>
                <?php if ($from_list === '') { ?>
                    <li class="breadcrumb-item"><a href="projects.php<?= $client_url ? "?client_id=$client_id" : '' ?>">Projects</a></li>
                <?php } ?>
                <li class="breadcrumb-item"><a href="<?= $project_url . ($from_list !== '' ? "&amp;from=$from_list" : '') ?>" title="<?= $project_name ?>"><?= escapeHtml(projectReference($ticket)) ?></a></li>
            <?php } else { ?>
                <li class="breadcrumb-item"><a href="tickets.php<?= $client_url ? "?client_id=$client_id" : '' ?>">Tickets</a></li>
                <?php if (!$client_url && $client_id) { ?>
                    <li class="breadcrumb-item"><a data-client-card="<?= $client_id ?>" href="tickets.php?client_id=<?= $client_id ?>"><?= $client_name ?></a></li>
                <?php } ?>
            <?php } ?>
            <li class="breadcrumb-item active"><?= $ticket_reference ?></li>
        </ol>

        <!-- Collision detection reads this - keep it outside the reply form so it exists on resolved tickets too -->
        <input type="hidden" id="ticket_id" value="<?= $ticket_id ?>">

        <!--
            Two columns that both start at the top: the header and the conversation on the left,
            everything ABOUT the ticket on the right. On a phone they stack as header, Details,
            conversation, then the rest of the sidebar - ticket.css pulls the Details card up
            above the conversation so its SLA and its booking are never at the bottom.
        -->
        <div class="ticket-layout">

            <!-- Header - which ticket this is, and the one or two things you do to it. Each data-live part is drawn again
                 in place after a change (agent/js/ticket_live.js) -->
            <div class="ticket-layout-header card mb-3" data-live="head" data-tab-title="<?= escapeHtml("$tab_title - $page_title") ?>">
                <div class="card-body itflow-record-head d-flex flex-wrap align-items-start gap-3">

                    <div class="flex-grow-1 min-w-0">

                        <?php // Its number and client are in the breadcrumbs above, and the contact in their card on the right - a click on the subject changes it ?>
                        <div class="ticket-subject-row" data-subject-row>
                            <h1 class="h4 ticket-subject mb-0<?= $can_change_fields ? ' is-editable' : '' ?>"<?= $can_change_fields ? ' role="button" tabindex="0" title="Change the subject" data-subject-edit' : '' ?>><?= $ticket_subject ?><?php if ($can_change_fields) { ?><i class="fas fa-pen ticket-subject-pen d-print-none" aria-hidden="true"></i><?php } ?></h1>
                        </div>
                        <?php if ($can_change_fields) { ?>
                            <form action="post.php" method="post" autocomplete="off" class="ticket-subject-form d-print-none" data-subject-form hidden>
                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
                                <div class="input-group">
                                    <input type="text" class="form-control" name="subject" value="<?= $ticket_subject ?>" maxlength="500" required aria-label="Subject">
                                    <button type="submit" name="rename_ticket" class="btn btn-primary fw-bold"><i class="fas fa-check me-1"></i>Save</button>
                                    <button type="button" class="btn btn-light border" data-subject-cancel title="Keep it as it was (Esc)"><i class="fas fa-times"></i></button>
                                </div>
                            </form>
                        <?php } ?>

                        <?php // Its status, priority and who has it are the first rows of Details, on the right ?>
                        <div class="ticket-meta mt-1">
                            <?php if (!$client_id) {
                                if ($ticket_internal) { ?>
                                    <span data-ticket-internal title="Our own work - no client"><i class="fas fa-building me-1"></i>Internal</span>
                                <?php } else { ?>
                                    <span data-ticket-no-client title="From someone who isn't a client yet"><i class="fas fa-question-circle me-1"></i>No client</span>
                                    <?php if ($can_edit_ticket && empty($ticket['ticket_closed_at'])) { ?>
                                        <a class="ajax-modal ms-1 d-print-none" href="#" data-modal-url="modals/ticket/ticket_change_client.php?ticket_id=<?= $ticket_id ?>" data-ticket-pick-client>Pick a Client</a>
                                    <?php } ?>
                                <?php } ?>
                                <span class="mx-1">&middot;</span>
                            <?php } ?>
                            <?php // Kept whole, so beside Details the line breaks before it ?>
                            <span class="text-nowrap"><?= $ticket_opened_wording ?></span>
                            <?php
                            // What they owe that is past due, for those who can see billing, with invoicing on - only without the client header, which says it already
                            $client_overdue = $client_id && $client_url === '' && moduleOn('accounting') && lookupUserPermission('module_sales') >= 1 ? billingClientOverdue($client_id) : null;
                            if ($client_overdue) { ?>
                                <a class="badge rounded-pill text-bg-danger fw-normal text-decoration-none ms-2 d-print-none" href="invoices.php?client_id=<?= $client_id ?>&amp;status=Overdue" data-client-overdue
                                    title="<?= $client_overdue['count'] ?> invoice<?= $client_overdue['count'] === 1 ? '' : 's' ?> past due, the oldest by <?= $client_overdue['days'] ?> day<?= $client_overdue['days'] === 1 ? '' : 's' ?>"><i class="fas fa-exclamation-circle me-1"></i><?= escapeHtml(billingMoney($client_overdue['amount'], $client_overdue['currency'])) ?> overdue</a>
                            <?php } ?>
                            <!-- Who else is on it - their faces, with a pen on those writing a reply (agent/js/ticket_collision_detection.js) -->
                            <span class="ticket-viewers d-print-none" id="ticket_collision_viewing" hidden></span>
                        </div>
                        <?php // Its tags, when it has some - added from Tags in the menu, so an untagged ticket has no row for them ?>
                        <?php if ($ticket_tags_display) { ?>
                            <div class="mt-2 d-print-none" data-tags-hide-empty<?= $ticket_tags ? '' : ' hidden' ?>><?= $ticket_tags_display ?></div>
                        <?php } ?>

                    </div>

                    <!--
                        One primary action for the stage the ticket is at. Billing and
                        the rarer actions live in the menu; Invoice comes out of it once
                        the work is done, which is when it is actually wanted. The menu is
                        there for everyone: it prints the work order.
                    -->
                        <div class="itflow-record-actions ticket-actions d-flex flex-wrap align-items-center gap-2 d-print-none">

                            <?php if ($can_edit_ticket && $ticket_is_open) { ?>
                                <?php if ($tasks_block_resolve) { ?>
                                    <!-- A disabled button gets no pointer events, so the reason sits on a wrapper that does -->
                                    <span class="d-inline-block" tabindex="0" title="Finish the <?= $open_task_count ?> open task<?= $open_task_count == 1 ? '' : 's' ?> first" data-ticket-resolve>
                                        <button type="button" class="btn btn-success" disabled>
                                            <i class="fas fa-fw fa-check me-2"></i>Resolve
                                        </button>
                                    </span>
                                <?php } else { ?>
                                    <!-- Resolve, and beside it the other way to resolve: for a client who never answered. The group is
                                         what a task ticked off swaps in (data-ticket-resolve, the script at the end) -->
                                    <div class="btn-group" data-ticket-resolve>
                                        <a href="post.php?resolve_ticket=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                            class="btn btn-success confirm-link" id="ticket_close"
                                            data-confirm-title="Resolve this ticket?"
                                            data-confirm-text="<?= $resolve_confirm_text ?>"
                                            data-confirm-button="Resolve">
                                            <i class="fas fa-fw fa-check me-2"></i>Resolve
                                        </a>
                                        <button type="button" class="btn btn-success dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false" title="More ways to resolve">
                                            <span class="visually-hidden">More Ways to Resolve</span>
                                        </button>
                                        <div class="dropdown-menu dropdown-menu-end">
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_resolve_no_response.php?ticket_id=<?= $ticket_id ?>" data-modal-size="lg">
                                                <i class="fas fa-fw fa-comment-slash text-secondary me-2"></i>Resolve - No Response
                                                <div class="small text-body-secondary ms-4">Tell a client who never answered, and close without asking how we did</div>
                                            </a>
                                        </div>
                                    </div>
                                <?php } ?>
                            <?php } ?>

                            <?php if ($can_edit_ticket && $ticket_is_resolved && !$ticket_is_closed) { ?>
                                <a href="post.php?reopen_ticket=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" class="btn btn-outline-secondary">
                                    <i class="fas fa-fw fa-redo me-2"></i>Reopen
                                </a>
                                <a href="post.php?close_ticket=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                    class="btn btn-dark confirm-link" id="ticket_close"
                                    data-confirm-title="Close this ticket?"
                                    data-confirm-text="Closing is final - a closed ticket cannot be reopened."
                                    data-confirm-button="Close Ticket">
                                    <i class="fas fa-fw fa-lock me-2"></i>Close
                                </a>
                            <?php } ?>

                            <?php if ($show_invoice_button && !$ticket_is_open) { ?>
                                <a href="#" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/ticket/ticket_invoice_add.php?ticket_id=<?= $ticket_id ?>" data-modal-size="lg">
                                    <i class="fas fa-fw fa-file-invoice-dollar me-2"></i>Invoice
                                </a>
                            <?php } ?>

                            <?php if ($can_change_fields) { ?>
                                <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-size="lg" data-modal-url="modals/ticket/ticket_edit.php?id=<?= $ticket_id ?>"><i class="fas fa-edit me-2"></i>Edit</button>
                            <?php } ?>

                            <div class="dropdown">
                                <button class="btn btn-outline-secondary" type="button" data-bs-toggle="dropdown" title="More actions">
                                    <i class="fas fa-fw fa-ellipsis-v"></i>
                                </button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    <button type="button" class="dropdown-item" data-print-page title="The ticket as a work order: who, where, the job, its tasks and public replies, and lines to sign it off">
                                        <i class="fas fa-fw fa-print text-secondary me-2"></i>Print Work Order
                                    </button>
                                    <button type="button" class="dropdown-item" data-copy-text="<?= $ticket_reference ?>" data-copy-said="Ticket number copied - <?= $ticket_reference ?>">
                                        <i class="fas fa-fw fa-hashtag text-secondary me-2"></i>Copy Ticket Number
                                    </button>
                                    <button type="button" class="dropdown-item" data-copy-text="<?= escapeHtml(ticketAgentUrl($ticket)) ?>" data-copy-said="Link to <?= $ticket_reference ?> copied">
                                        <i class="fas fa-fw fa-link text-secondary me-2"></i>Copy Link
                                    </button>
                                    <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#ticketShortcuts">
                                        <i class="fas fa-fw fa-keyboard text-secondary me-2"></i>Keyboard Shortcuts<span class="ms-2 small text-body-secondary"><kbd>?</kbd></span>
                                    </button>
                                    <?php if ($can_change_helpers && ticketIsOpen($ticket) && !$helpers) { ?>
                                        <a href="#" class="dropdown-item ajax-modal" data-modal-url="modals/ticket/ticket_helper.php?ticket_id=<?= $ticket_id ?>" title="Another agent to help, with their own booking">
                                            <i class="fas fa-fw fa-user-plus text-secondary me-2"></i>Add an Agent
                                        </a>
                                    <?php } ?>
                                    <?php if ($can_change_fields) { ?>
                                        <?= tagMenuItem('ticket', $ticket_id) ?>
                                        <?php if (!$ticket_due_at) { ?>
                                            <button type="button" class="dropdown-item" data-due-set>
                                                <i class="fas fa-fw fa-calendar-times text-secondary me-2"></i>Set a Due Date
                                            </button>
                                        <?php } ?>
                                    <?php } ?>
                                    <?php if ($ai_summary_available || $ai_triage_available || $ai_document_available || $kb_write_up_available || $show_trips || $can_edit_ticket) { ?>
                                        <div class="dropdown-divider"></div>
                                    <?php } ?>
                                    <?php if ($ai_summary_available) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_summary.php?ticket_id=<?= $ticket_id ?>" data-modal-size="lg">
                                            <i class="fas fa-fw fa-magic text-secondary me-2"></i>Summarize with AI
                                        </a>
                                    <?php } ?>
                                    <?php if ($ai_triage_available) { ?>
                                        <a class="dropdown-item" href="post.php?triage_ticket_ai=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Suggests a category and priority, to apply or dismiss">
                                            <i class="fas fa-fw fa-sort-amount-down text-secondary me-2"></i>Triage with AI
                                        </a>
                                    <?php } ?>
                                    <?php if ($ai_document_available) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_document.php?ticket_id=<?= $ticket_id ?>" data-modal-size="xl" title="A document for next time, drafted by AI from the ticket">
                                            <i class="fas fa-fw fa-file-medical text-secondary me-2"></i>Write Up as a Document
                                        </a>
                                    <?php } ?>
                                    <?php if ($kb_write_up_available) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/kb/kb_article_from_ticket.php?ticket_id=<?= $ticket_id ?>" data-modal-size="xl" title="A draft article for every client, <?= aiReady('Documentation') ? 'written by AI' : 'started' ?> from the ticket">
                                            <i class="fas fa-fw fa-book-medical text-secondary me-2"></i>Write Up for the Knowledge Base
                                        </a>
                                    <?php } ?>
                                    <?php if (($ai_summary_available || $ai_document_available || $kb_write_up_available) && ($show_trips || $can_edit_ticket)) { ?>
                                        <div class="dropdown-divider"></div>
                                    <?php } ?>
                                    <?php if ($can_add_parts) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_part.php?ticket_id=<?= $ticket_id ?>">
                                            <i class="fas fa-fw fa-box-open text-secondary me-2"></i>Add a Part
                                        </a>
                                        <?php if (!$show_trips) { ?>
                                            <div class="dropdown-divider"></div>
                                        <?php } ?>
                                    <?php } ?>
                                    <?php if ($show_trips) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/trip/trip_add.php?ticket_id=<?= $ticket_id ?>" data-modal-size="lg">
                                            <i class="fas fa-fw fa-route text-secondary me-2"></i>Log a Trip
                                        </a>
                                        <?php if ($can_edit_ticket) { ?>
                                            <div class="dropdown-divider"></div>
                                        <?php } ?>
                                    <?php } ?>
                                    <?php if ($can_edit_ticket) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_merge.php?ticket_ids[]=<?= $ticket_id ?>">
                                            <i class="fas fa-fw fa-clone text-secondary me-2"></i>Merge into Another Ticket
                                        </a>
                                        <?php if (ticketLinksReady()) { ?>
                                            <?= linkPickerButton('ticket', $ticket_id, 'ticket', 'Link Related Tickets', 'dropdown-item', 'fas fa-fw fa-link text-secondary me-2') ?>
                                        <?php } ?>
                                        <a class="dropdown-item ajax-modal" href="#" id="clientChangeTicketModalLoad" data-modal-url="modals/ticket/ticket_change_client.php?ticket_id=<?= $ticket_id ?>">
                                            <i class="fas fa-fw fa-people-carry text-secondary me-2"></i>Move to Another Client
                                        </a>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_add.php?copy_ticket_id=<?= $ticket_id ?>" data-modal-size="lg">
                                            <i class="far fa-fw fa-copy text-secondary me-2"></i>Copy as a New Ticket
                                        </a>
                                        <?php if (!$ticket_is_closed) { ?>
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_apply_template.php?ticket_id=<?= $ticket_id ?>" data-modal-size="lg">
                                                <i class="fas fa-fw fa-cube text-secondary me-2"></i>Apply a Template
                                            </a>
                                        <?php } ?>
                                        <?php // Once it's resolved, the Invoice button beside Reopen opens the same window
                                        $menu_invoice = $show_invoice_button && $ticket_is_open;
                                        if ($show_quote_button || $menu_invoice) { ?>
                                            <div class="dropdown-divider"></div>
                                            <?php if ($show_quote_button) { ?>
                                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_quote_add.php?ticket_id=<?= $ticket_id ?>" data-modal-size="lg">
                                                    <i class="fas fa-fw fa-comment-dollar text-secondary me-2"></i>Create Quote
                                                </a>
                                            <?php } ?>
                                            <?php if ($menu_invoice) { ?>
                                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_invoice_add.php?ticket_id=<?= $ticket_id ?>" data-modal-size="lg">
                                                    <i class="fas fa-fw fa-file-invoice-dollar text-secondary me-2"></i>Create Invoice
                                                </a>
                                            <?php } ?>
                                        <?php } ?>
                                        <?php if (lookupUserPermission("module_support") == 3 && !$ticket_is_closed) { ?>
                                            <div class="dropdown-divider"></div>
                                            <a class="dropdown-item text-danger fw-bold confirm-link" href="post.php?delete_ticket=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                                data-confirm-title="Delete <?= $ticket_reference ?>?"
                                                data-confirm-text="The ticket, its conversation and its attachments are removed for good."
                                                data-confirm-button="Delete Ticket">
                                                <i class="fas fa-fw fa-trash me-2"></i>Delete Ticket
                                            </a>
                                        <?php } ?>
                                    <?php } ?>
                                </div>
                            </div>

                        </div>

                </div>

            </div>


            <div class="ticket-layout-main">

                <div data-live="main-top">

                <?php if ($ai_triage_changes) { ?>
                    <!-- What AI triage suggests, to apply or dismiss -->
                    <form action="post.php" method="post" class="alert alert-info d-print-none py-2 mb-3" data-ai-triage>
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <i class="fas fa-fw fa-robot"></i>
                            <strong class="me-1">AI triage suggests</strong>
                            <?php foreach ($ai_triage_changes as $field => $change) { ?>
                                <label class="form-check-label d-inline-flex align-items-center gap-1 me-2" data-ai-triage-change="<?= $field ?>">
                                    <input class="form-check-input mt-0" type="checkbox" name="apply[]" value="<?= $field ?>" checked <?= $can_change_fields ? '' : 'disabled' ?>>
                                    <?= $field === 'category' ? 'Category' : 'Priority' ?>
                                    <?php if ($field === 'priority') { ?>
                                        <?= ticketPriorityHtml($change[1], 'detail') ?>
                                    <?php } else { ?>
                                        <strong><?= escapeHtml($change[1]) ?></strong>
                                    <?php } ?>
                                    <span class="small opacity-75">(<?= escapeHtml($change[0] === 'none' ? 'none now' : 'now ' . $change[0]) ?>)</span>
                                </label>
                            <?php } ?>
                            <?php if ($can_change_fields) { ?>
                                <div class="ms-auto d-flex gap-2">
                                    <button type="submit" name="apply_ticket_ai_triage" class="btn btn-sm btn-info"><i class="fas fa-fw fa-check me-1"></i>Apply</button>
                                    <button type="submit" name="dismiss_ticket_ai_triage" class="btn btn-sm btn-light border"><i class="fas fa-fw fa-times me-1"></i>Dismiss</button>
                                </div>
                            <?php } ?>
                        </div>
                        <?php if (trim((string) $ai_triage['ai_triage_summary']) !== '' || trim((string) $ai_triage['ai_triage_reason']) !== '') { ?>
                            <div class="small mt-1" data-ai-triage-summary>
                                <?= escapeHtml((string) $ai_triage['ai_triage_summary']) ?>
                                <?php if (trim((string) $ai_triage['ai_triage_reason']) !== '' && isset($ai_triage_changes['priority'])) { ?>
                                    <span class="opacity-75">- <?= escapeHtml(lcfirst((string) $ai_triage['ai_triage_reason'])) ?></span>
                                <?php } ?>
                            </div>
                        <?php } ?>
                    </form>
                <?php } ?>

                <!-- Pictures from other sites, hidden - shown with a click (functions/ticket_pictures.php, js/app.js) -->
                <?= ticketRemoteImagesNote() ?>

                <?php
                /*
                 * The original request - the conversation's first message, under who asked: the contact, for
                 * one that came from them; the agent who opened it; or what raised it - a recurring ticket,
                 * an RMM alert. Long ones fold, as long replies do (the script at the end).
                 */
                $request_from_contact = $contact_id && in_array($ticket_source, ['Email', 'Portal', 'Text'], true);
                if ($request_from_contact) {
                    $request_by = $contact_name;
                    $request_avatar = contactAvatar($contact_client_id, $contact_id, $contact_name, $contact_photo, 'md');
                } elseif ($ticket_created_by_display !== '') {
                    $request_by = $ticket_created_by_display;
                    $request_avatar = userAvatar($ticket_created_by, $created_by_row['user_name'] ?? '', $created_by_row['user_avatar'] ?? '', 'md');
                } else {
                    $request_by = ['Recurring' => 'Recurring ticket', 'API' => 'The API', 'RMM' => 'RMM alert', 'Managed' => 'Managed instance', 'Text' => 'A text'][$ticket_source] ?? ($ticket_source !== '' ? $ticket_source : 'ITFlow');
                    $request_avatar = '<span class="itflow-contact-avatar itflow-contact-avatar-md bg-secondary-subtle text-secondary-emphasis" aria-hidden="true"><i class="fas fa-' . ($ticket_source === 'Recurring' ? 'redo-alt' : 'robot') . '"></i></span>';
                }
                ?>
                <div class="ticket-thread ticket-request mb-3">
                    <article class="ticket-msg ticket-msg-request" data-reply-group="request">
                        <div class="ticket-msg-avatar"><?= $request_avatar ?></div>
                        <div class="ticket-msg-bubble">
                            <div class="ticket-msg-head">
                                <div class="ticket-msg-who">
                                    <span class="ticket-msg-name"><?= $request_by ?></span>
                                    <span class="ticket-type-pill" title="What was asked for when it was opened - the client can see it"><i class="fas fa-fw fa-flag me-1"></i>Request</span>
                                    <?php if (!$request_from_contact && $contact_id) { ?>
                                        <span class="small text-body-secondary">for <?= $contact_name ?></span>
                                    <?php } ?>
                                </div>
                                <span class="ticket-msg-when" title="Opened <?= formatDateTime($ticket_created_at) ?>" data-time-ago="<?= strtotime($ticket['ticket_created_at']) ?>"><?= timeAgo($ticket['ticket_created_at']) ?></span>
                                <?php if ($can_change_fields || ($can_edit_ticket && $ticket_is_open)) { ?>
                                    <div class="dropdown d-print-none">
                                        <button class="btn btn-sm btn-tool ticket-msg-menu" title="More actions" type="button" data-bs-toggle="dropdown">
                                            <i class="fas fa-fw fa-ellipsis-v"></i>
                                        </button>
                                        <div class="dropdown-menu dropdown-menu-end">
                                            <?php if ($can_edit_ticket && $ticket_is_open) { ?>
                                                <button type="button" class="dropdown-item" data-quote-reply>
                                                    <i class="fas fa-fw fa-quote-left text-secondary me-2"></i>Quote in Reply
                                                </button>
                                            <?php } ?>
                                            <?php if ($can_change_fields) { ?>
                                                <a href="#" class="dropdown-item ajax-modal" data-modal-size="lg" data-modal-url="modals/ticket/ticket_edit.php?id=<?= $ticket_id ?>">
                                                    <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                                </a>
                                            <?php } ?>
                                        </div>
                                    </div>
                                <?php } ?>
                            </div>
                            <div class="ticket-msg-body prettyContent" id="ticketDetails">
                                <?= $ticket_details ?>
                            </div>
                            <?php if ($ticket_attachments) { ?>
                                <div class="ticket-msg-files">
                                    <?php foreach ($ticket_attachments as $ticket_attachment) {
                                        echo ticketAttachmentRowHtml($ticket_attachment, $attachment_ctx);
                                    } ?>
                                </div>
                            <?php } ?>
                        </div>
                    </article>
                </div>

                <!-- Fill-ins - what its template asked for when it was raised, and the answers -->
                <?php
                $ticket_fill_ins = ticketFillInsStored('ticket', $ticket_id);
                if ($ticket_fill_ins) {
                    $fill_in_template = intval($ticket['ticket_template_id'] ?? 0) ? ticketTemplateRow($ticket['ticket_template_id']) : null;
                    ?>
                    <div class="card mb-3 itflow-ticket-fill-ins">
                        <div class="card-header py-2 d-flex align-items-center gap-2">
                            <h3 class="card-title my-2 me-auto"><i class="fas fa-fw fa-pen-square text-secondary me-2"></i>Fill-ins<?php if ($fill_in_template) { ?> <span class="small fw-normal text-secondary ms-1">from <?= escapeHtml($fill_in_template['ticket_template_name']) ?></span><?php } ?></h3>
                            <div class="card-tools">
                                <?php if ($can_edit_ticket && !$ticket_is_closed) { ?>
                                    <a class="btn btn-tool ajax-modal" href="#" data-modal-url="modals/ticket/ticket_fill_ins.php?id=<?= $ticket_id ?>" title="Answer or change">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                <?php } ?>
                                <button type="button" class="btn btn-tool" title="Show/hide" data-lte-toggle="card-collapse">
                                    <i class="fas fa-chevron-down"></i>
                                </button>
                            </div>
                        </div>
                        <div class="card-body p-3">
                            <div class="row row-cols-1 row-cols-sm-2 g-2">
                                <?php foreach ($ticket_fill_ins as $answer) {
                                    $answer_text = ticketFillInText($answer); ?>
                                    <div>
                                        <div class="small text-secondary"><?= escapeHtml($answer['name']) ?><?php if (!$answer['client']) { ?><i class="fas fa-user-lock ms-1" title="Agents only - not shown to the client"></i><?php } ?></div>
                                        <?php if ($answer_text !== '') { ?>
                                            <div class="text-break"><?= escapeHtml($answer_text) ?></div>
                                        <?php } else { ?>
                                            <div class="<?= $answer['required'] ? 'text-warning-emphasis' : 'text-secondary' ?> fst-italic">Not answered<?= $answer['required'] ? ' yet' : '' ?></div>
                                        <?php } ?>
                                    </div>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                <?php } ?>

                <?php if ($ticket_pinned) { ?>
                    <!-- Pinned - replies kept at the top for everyone, newest pin first; Show goes to the reply in the conversation. No
                         heading - each one has the pin, in its kind's colour -->
                    <div class="card ticket-pinned mb-3" data-ticket-pinned>
                        <div class="list-group list-group-flush">
                            <?php foreach ($ticket_pinned as $pinned_id => $pinned_row) {
                                $pinned_type = $pinned_row['ticket_reply_type'];
                                $pinned_tone = $pinned_type === 'Internal' ? 'internal' : ($pinned_type === 'Client' ? 'client' : (intval($pinned_row['ticket_reply_emailed']) === 1 ? 'email' : 'note'));
                                $pinned_kind = ['internal' => 'an internal note', 'client' => "the client's reply", 'email' => 'an email reply', 'note' => 'a public note'][$pinned_tone];
                                $pinned_by = $pinned_type === 'Client' || !intval($pinned_row['ticket_reply_by']) ? $pinned_row['contact_name'] : $pinned_row['user_name'];
                                $pinned_text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', (string) $pinned_row['ticket_reply'])), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                                ?>
                                <div class="list-group-item ticket-pinned-item d-flex align-items-start gap-2 ticket-msg-<?= $pinned_tone ?>">
                                    <i class="fas fa-fw fa-thumbtack ticket-pinned-icon mt-1" title="Pinned - <?= $pinned_kind ?>"></i>
                                    <div class="min-w-0 flex-grow-1">
                                        <div class="small"><strong><?= escapeHtml((string) $pinned_by) ?></strong> <span class="text-body-secondary" title="<?= formatDateTime($pinned_row['ticket_reply_created_at']) ?>"><?= timeAgo($pinned_row['ticket_reply_created_at']) ?></span></div>
                                        <div class="ticket-pinned-text"><?= escapeHtml(mb_strimwidth($pinned_text, 0, 260, '...')) ?></div>
                                    </div>
                                    <a href="#reply-<?= $pinned_id ?>" class="btn btn-sm btn-light border flex-shrink-0" data-pinned-show title="Show it in the conversation">Show</a>
                                    <?php if ($can_edit_ticket) { ?>
                                        <a href="post.php?unpin_ticket_reply=<?= $pinned_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" class="btn btn-sm btn-link text-body-secondary px-1 flex-shrink-0" title="Unpin"><i class="fas fa-times"></i></a>
                                    <?php } ?>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                <?php } ?>

                </div>

                <!-- Reply composer - only while the ticket is still being worked. Kept as it is when the page is drawn again in
                     place - what is being typed stays (agent/js/ticket_live.js) -->
                <?php if ($can_edit_ticket && $ticket_is_open) {
                    // The reply this agent was writing and didn't send (functions/ticket_reply_draft.php)
                    $reply_draft = ticketReplyDraft($ticket_id, $session_user_id);
                    ?>

                    <form action="post.php" method="post" enctype="multipart/form-data" autocomplete="off" id="ticketReplyForm"
                        data-billable="<?= $config_module_enable_accounting && $ticket_billable ? 1 : 0 ?>" data-drafts="<?= ticketReplyDraftsReady() ? 1 : 0 ?>"
                        data-undo-seconds="<?= TICKET_REPLY_UNDO_SECONDS ?>"<?= $reply_draft ? ' data-draft-type="' . intval($reply_draft['type'] ?? 0) . '"' : '' ?>>
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">

                        <div class="card mb-3 d-print-none ticket-composer" id="ticketComposer">
                            <div class="card-body">

                                <!--
                                 * Picking who it is for is what opens the composer below. Nothing is
                                 * preselected, so a client-visible reply is always a deliberate choice.
                                 * Each type has its own colour - an internal note amber, a public note
                                 * teal, an email blue and a text green - the same colour its replies
                                 * wear in the conversation, the composer's edge and its Send button
                                 * once picked. "Public note" and "Email reply" are both client-visible -
                                 * the difference is whether an email goes out, which each one says when
                                 * pointed at, and the line in the reply box once it is picked.
                                -->
                                <div class="ticket-reply-head">
                                <div class="ticket-reply-types" role="group" id="replyTypePicker" aria-label="Reply type">
                                    <input class="btn-check" id="public_reply_type_opt0" type="radio" name="public_reply_type" value="0">
                                    <label class="ticket-reply-type" data-tone="internal" for="public_reply_type_opt0" title="Your team only">
                                        <i class="fas fa-fw fa-lock"></i><span class="ticket-reply-type-name">Internal<span class="ticket-reply-type-more"> note</span></span>
                                    </label>
                                    <input class="btn-check" id="public_reply_type_opt1" type="radio" name="public_reply_type" value="1">
                                    <label class="ticket-reply-type" data-tone="note" for="public_reply_type_opt1" title="In the portal, not emailed">
                                        <i class="fas fa-fw fa-eye"></i><span class="ticket-reply-type-name">Public<span class="ticket-reply-type-more"> note</span></span>
                                    </label>
                                    <?php if ($can_email_reply) { ?>
                                        <input class="btn-check" id="public_reply_type_opt2" type="radio" name="public_reply_type" value="2">
                                        <label class="ticket-reply-type" data-tone="email" for="public_reply_type_opt2" title="<?= $reply_to ? 'Emails the people in To' : 'Emails ' . ($contact_name !== '' ? $contact_name : 'the contact') ?>">
                                            <i class="fas fa-fw fa-paper-plane"></i><span class="ticket-reply-type-name">Email<span class="ticket-reply-type-more"> reply</span></span>
                                        </label>
                                    <?php } ?>
                                    <?php if ($sms_recipient) { ?>
                                        <input class="btn-check" id="public_reply_type_opt3" type="radio" name="public_reply_type" value="3" <?= $sms_recipient['opted_out'] ? 'disabled' : '' ?>>
                                        <label class="ticket-reply-type" data-tone="text" for="public_reply_type_opt3" title="<?= $sms_recipient['opted_out'] ? 'They replied STOP to your texts - they get none until they reply START' : 'Texts ' . escapeHtml(smsNumberText($sms_recipient['number'])) ?>">
                                            <i class="fas fa-fw fa-sms"></i><span class="ticket-reply-type-name">Text<span class="ticket-reply-type-more"> reply</span></span>
                                        </label>
                                    <?php } ?>
                                </div>
                                <!-- Who will see it, for the type that is picked - quiet, at the end of the row -->
                                <div class="ticket-reply-audience" id="replyAudience">
                                    <div data-audience="0" hidden><i class="fas fa-fw fa-lock me-1"></i>Only your team can see this</div>
                                    <div data-audience="1" hidden><i class="fas fa-fw fa-eye me-1"></i>The client sees this in the portal - <strong>no email is sent</strong></div>
                                    <?php if ($reply_to) { ?>
                                        <div data-audience="2" hidden><i class="fas fa-fw fa-paper-plane me-1"></i>Emails the people in To, and shows in the portal</div>
                                    <?php } elseif ($can_email_reply) { ?>
                                        <div data-audience="2" hidden><i class="fas fa-fw fa-paper-plane me-1"></i>Emails <strong><?= $contact_name ?></strong><?php if ($cc_count) { ?> and <?= $cc_count ?> CC<?= $cc_count == 1 ? '' : 's' ?><?php } ?>, and shows in the portal</div>
                                    <?php } ?>
                                    <?php if ($sms_recipient && !$sms_recipient['opted_out']) { ?>
                                        <div data-audience="3" hidden title="Formatting is dropped, and attached files stay on the ticket">
                                            <i class="fas fa-fw fa-sms me-1"></i>Texts <?= $sms_recipient['name'] !== '' ? '<strong>' . escapeHtml($sms_recipient['name']) . '</strong> at ' : '' ?><strong><?= escapeHtml(smsNumberText($sms_recipient['number'])) ?></strong> as plain text, and shows in the portal
                                            <span data-sms-count></span>
                                        </div>
                                    <?php } ?>
                                </div>
                                </div>
                                <?php if ($sms_recipient && $sms_recipient['opted_out']) { ?>
                                    <div class="small text-body-secondary mt-2"><i class="fas fa-fw fa-ban me-1"></i><?= escapeHtml(smsNumberText($sms_recipient['number'])) ?> replied STOP to your texts - they can't be texted until they reply START.</div>
                                <?php } ?>
                                <?php if ($sms_texted_in !== '') { ?>
                                    <div class="small text-body-secondary mt-2" data-sms-receive-only><i class="fas fa-fw fa-sms me-1"></i>This came in by text from <strong><?= escapeHtml(smsNumberText($sms_texted_in)) ?></strong>. Texting is Receive only, so replies aren't texted - <?= $can_email_reply ? 'email them, or call that number.' : 'call that number, or add an email address to the contact to email them.' ?></div>
                                <?php } ?>

                                <?php if ($reply_draft) { ?>
                                    <div class="small text-body-secondary mt-2" data-reply-draft-note>
                                        <i class="fas fa-fw fa-pen me-1"></i>Your unsent reply from <span title="<?= escapeHtml(timezoneToView($reply_draft['updated_at'])) ?>"><?= escapeHtml(timeAgo($reply_draft['updated_at'])) ?></span> is kept below - carry on with it, or <a href="#" data-reply-draft-discard>discard it</a>.
                                    </div>
                                <?php } ?>
                                <!-- Files dropped on the reply box before a type is picked (agent/js/ticket_reply_extras.js) -->
                                <div class="small text-body-secondary mt-2" data-reply-files-note hidden></div>

                                <div class="collapse" id="replyComposer">
                                    <div class="pt-3">

                                        <?php if ($reply_to) { ?>
                                            <!--
                                             * Who an email reply goes to: the contact, CCs and colleagues to start
                                             * with; anyone else here, or an address typed in, can be added. Whatever is
                                             * changed is kept for the ticket, so its next email reply starts from it.
                                            -->
                                            <div class="mb-3" id="replyTo" hidden>
                                                <input type="hidden" name="email_to_shown" value="1" disabled>
                                                <div class="input-group">
                                                    <span class="input-group-text" title="<?= ticketMailSettings()['copy'] ? 'One email, to the contact with everyone else copied in. ' : '' ?>Who's in To is kept for this ticket - its next email reply starts with the same people."><i class="fas fa-fw fa-envelope me-1"></i>To</span>
                                                    <select class="form-select select2" name="email_to[]" id="replyToSelect" multiple data-tags="true" data-avatar="initials" data-placeholder="Type a name or an email address" aria-label="Email it to">
                                                        <?php foreach ($reply_to as $reply_to_email => $reply_to_person) { ?>
                                                            <option value="<?= escapeHtml($reply_to_email) ?>"<?= $reply_to_person['send'] ? ' selected' : '' ?><?= $reply_to_person['look'] ?><?= selectOptionData(['description' => TICKET_REPLY_TO_GROUPS[$reply_to_person['group']] . ($reply_to_person['name'] !== '' ? " - $reply_to_email" : ''), 'keywords' => $reply_to_email]) ?>><?= escapeHtml($reply_to_person['name'] !== '' ? $reply_to_person['name'] : $reply_to_email) ?></option>
                                                        <?php } ?>
                                                    </select>
                                                </div>
                                                <div class="invalid-feedback d-block" id="replyToProblem" hidden></div>
                                                <?php if (array_filter($reply_to, function ($person) { return $person['group'] === 'vendor'; })) { ?>
                                                    <!-- The vendor CCs, offered here and never in To to start with (functions/ticket_vendor.php) -->
                                                    <div class="form-text"><i class="fas fa-fw fa-building me-1"></i>People at the vendor get your words alone, in an email of their own - not the link to the ticket or its conversation. Sent to them alone, it stays an internal note.</div>
                                                <?php } ?>
                                            </div>
                                        <?php } ?>

                                        <?php
                                        // @ offers the agents who can open this ticket, in an internal note (functions/ticket_mention.php)
                                        $mention_attr = ticketMentionAgentsAttr($client_id);
                                        // The empty box says what / and @ do - the editor reads it once, so it covers every type
                                        $reply_placeholder = 'Type a reply - / for a canned response' . ($mention_attr !== '' ? ', @ in a note to mention someone' : '');
                                        ?>
                                        <div class="mb-3">
                                            <textarea class="form-control tinymceTicket" id="ticket_reply" name="ticket_reply" placeholder="<?= $reply_placeholder ?>" data-reply-tools data-canned-picker="cannedPickerReply" data-ai-client-id="<?= intval($client_id) ?>" data-ai-ticket-id="<?= $ticket_id ?>"<?= $mention_attr ?>><?= $reply_draft ? escapeHtml($reply_draft['body']) : '' ?></textarea>
                                            <?php if ($mention_attr !== '') { ?>
                                                <div class="form-text text-warning-emphasis" data-mention-public hidden><i class="fas fa-fw fa-exclamation-triangle me-1"></i>Mentions only tell people in an internal note - in this reply they're plain text, and nobody is told.</div>
                                            <?php } ?>
                                        </div>

                                        <?php
                                        /*
                                         * What the editor's toolbar opens (data-reply-tools, js/app.js): files - picked here, or dropped on the reply box
                                         * (agent/js/ticket_reply_extras.js), each picked one a chip under the reply to take off again - then the canned
                                         * responses offered on this ticket (the agent's own, then the ones for its category, then the ones offered on
                                         * every ticket; names only - the body is fetched, filled in for this ticket, when one is picked; / in the reply box
                                         * offers the same ones; the picker is there with none on offer too, to save the reply as one) and the Knowledge
                                         * Base articles that might help (agent/includes/inc_kb_picker.php). Their own buttons are hidden - the lists open
                                         * under the toolbar's.
                                         */
                                        $canned_picker_groups = cannedResponsesForTicket(intval($ticket_category), $session_user_id);
                                        $canned_picker_id = 'cannedPickerReply';
                                        $canned_picker_editor = 'ticket_reply';
                                        $canned_picker_ticket_id = intval($ticket_id);
                                        $kb_picker_editor = 'ticket_reply';
                                        $kb_picker_ticket = $ticket;
                                        ?>
                                        <div class="ticket-reply-tools">
                                            <input type="file" class="visually-hidden" id="ticket_reply_attachments" name="attachments[]" multiple accept="<?= escapeHtml(ticketAttachmentAccept()) ?>" data-reply-attach tabindex="-1">
                                            <?php require __DIR__ . "/includes/inc_canned_response_picker.php"; ?>
                                            <?php require __DIR__ . "/includes/inc_kb_picker.php"; ?>
                                        </div>
                                        <div class="ticket-attach-list mb-3" data-attach-list></div>

                                        <!-- How it is logged - the time and when it was worked - and sending it, the status after it on Send's arrow -->
                                        <div class="ticket-composer-foot">

                                        <!-- The time, and when it was worked - filled from the timer until typed (agent/js/ticket_work_times.js) -->
                                        <div class="row g-2 align-items-end">
                                            <div class="col-md-auto">
                                                <label class="form-label small text-secondary mb-1 d-block" for="hours">Time worked</label>
                                                <!-- Typed as 1:15 or 1.5 in any box too, or 90 minutes - read and shown back as hours, minutes and seconds (agent/js/ticket_time_tracking.js) -->
                                                <div class="input-group ticket-time-worked">
                                                    <input type="text" class="form-control" inputmode="decimal" id="hours" name="hours" placeholder="Hrs" aria-label="Hours" pattern="\d{0,3}([.,]\d+)?|\d{1,3}:\d{1,2}(:\d{1,2})?">
                                                    <input type="text" class="form-control" inputmode="decimal" id="minutes" name="minutes" placeholder="Mins" aria-label="Minutes" pattern="\d{0,3}([.,]\d+)?|\d{1,3}:\d{1,2}(:\d{1,2})?">
                                                    <input type="text" class="form-control" inputmode="decimal" id="seconds" name="seconds" placeholder="Secs" aria-label="Seconds" pattern="\d{0,3}([.,]\d+)?|\d{1,3}:\d{1,2}(:\d{1,2})?">
                                                    <button type="button" class="btn btn-light border" id="startStopTimer" title="Start / pause the timer"><i class="fas fa-play"></i></button>
                                                    <button type="button" class="btn btn-light border" id="resetTimer" title="Reset the timer"><i class="fas fa-redo-alt"></i></button>
                                                    <!-- A block of time in one click - the timer stops at the new total (agent/js/ticket_reply_extras.js) -->
                                                    <button type="button" class="btn btn-light border" data-bs-toggle="dropdown" aria-expanded="false" title="Add time"><i class="fas fa-plus"></i></button>
                                                    <div class="dropdown-menu dropdown-menu-end">
                                                        <?php foreach ([15 => 'Add 15 Minutes', 30 => 'Add 30 Minutes', 60 => 'Add an Hour'] as $minutes => $label) { ?>
                                                            <button type="button" class="dropdown-item" data-time-add-minutes="<?= $minutes ?>"><i class="fas fa-fw fa-plus text-secondary me-2"></i><?= $label ?></button>
                                                        <?php } ?>
                                                    </div>
                                                </div>
                                            </div>
                                            <?php if (ticketWorkTimesReady()) { ?>
                                                <div class="col-md" id="workTimes" data-now="<?= date('Y-m-d\TH:i:s') ?>">
                                                    <label class="form-label small text-secondary mb-1 d-block" for="workWhen" title="From the timer until you type a time">When it was worked</label>
                                                    <!-- Said in a line - from the timer, or what was typed - until it is clicked for the date, start and end -->
                                                    <button type="button" class="ticket-work-when" id="workWhen" data-work-when title="Change when it was worked"><span data-work-when-text></span><i class="fas fa-pen"></i></button>
                                                    <div class="input-group" data-work-when-edit hidden>
                                                        <span class="input-group-text"><i class="fas fa-fw fa-calendar-day"></i></span>
                                                        <input type="date" class="form-control" id="work_date" name="work_date" max="2999-12-31" aria-label="Date worked" style="min-width: 9.5rem">
                                                        <input type="time" class="form-control" id="work_start" name="work_start" step="60" aria-label="Start" style="min-width: 7.5rem">
                                                        <span class="input-group-text px-2">-</span>
                                                        <input type="time" class="form-control" id="work_end" name="work_end" step="60" aria-label="End" style="min-width: 7.5rem">
                                                    </div>
                                                </div>
                                            <?php } ?>

                                            <?php
                                            /*
                                             * Send, and on its arrow the statuses a reply can set - the reply and the status in one click. On its own
                                             * it leaves the status as it is (status left empty - agent/post/ticket.php keeps the ticket's), but a New
                                             * ticket's reply makes it Open; the arrow leaves out that one, as Send alone sets it ($reply_status_stays),
                                             * and Resolved while tasks are open. A canned response can pick one, which the button then says, and
                                             * which is kept with the draft (draft_status) - back here if it is still on offer.
                                             */
                                            $reply_status_default = intval($ticket_status) === TICKET_STATUS_NEW ? (string) TICKET_STATUS_OPEN : '';
                                            $reply_status_stays = $reply_status_default !== '' ? intval($reply_status_default) : intval($ticket_status);
                                            $send_status_options = array_values(array_filter($ticket_status_options, function ($status_option) use ($reply_status_stays, $tasks_block_resolve) {
                                                $status_option_id = intval($status_option['ticket_status_id']);
                                                return $status_option_id !== $reply_status_stays && !($status_option_id === TICKET_STATUS_RESOLVED && $tasks_block_resolve);
                                            }));
                                            $reply_status_value = $reply_status_default;
                                            if ($reply_draft && $reply_draft['status'] !== null && in_array($reply_draft['status'], array_map('intval', array_column($send_status_options, 'ticket_status_id')), true)) {
                                                $reply_status_value = (string) $reply_draft['status'];
                                            }
                                            ?>
                                            <div class="col-md-auto ms-auto">
                                                <input type="hidden" name="status" id="ticket_reply_status" value="<?= $reply_status_value ?>" data-default="<?= $reply_status_default ?>" data-stays="<?= $reply_status_stays ?>">
                                                <div class="d-flex gap-2">
                                                    <div class="btn-group flex-grow-1">
                                                        <button type="submit" id="ticket_add_reply" name="add_ticket_reply" class="btn ticket-send fw-bold">
                                                            <i class="fas fa-fw fa-paper-plane me-2"></i><span id="replySubmitLabel">Send</span><span class="ticket-send-status" data-send-status-label></span>
                                                        </button>
                                                        <button type="button" class="btn ticket-send dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false" title="Send it and set the status">
                                                            <span class="visually-hidden">Send It and Set the Status</span>
                                                        </button>
                                                        <div class="dropdown-menu dropdown-menu-end" data-send-status-menu>
                                                            <h6 class="dropdown-header">Send, and set the status to</h6>
                                                            <?php foreach ($send_status_options as $status_option) { ?>
                                                                <button type="button" class="dropdown-item" data-send-status="<?= intval($status_option['ticket_status_id']) ?>" data-send-status-name="<?= escapeHtml($status_option['ticket_status_name']) ?>">
                                                                    <?= ticketStatusHtml($status_option['ticket_status_name'], $status_option['ticket_status_color'], 'detail') ?>
                                                                </button>
                                                            <?php } ?>
                                                        </div>
                                                    </div>
                                                    <button type="button" id="cancelReply" class="btn btn-light border" title="Close without replying">
                                                        <i class="fas fa-fw fa-times"></i>
                                                    </button>
                                                </div>
                                            </div>

                                            <div class="col-12 order-last d-flex flex-wrap column-gap-3 small">
                                                <!-- Sending a reply stops the timer - said when the page comes back (agent/js/ticket_time_tracking.js) -->
                                                <span class="text-body-secondary" data-timer-replied title="Press play to time more" hidden><i class="fas fa-fw fa-stopwatch me-1"></i>Stopped with your reply</span>
                                                <!-- One timer counts at a time, so opening this ticket didn't start its timer; and one counting long enough to have been left on -->
                                                <span class="text-body-secondary" data-timer-elsewhere hidden><i class="fas fa-fw fa-stopwatch me-1"></i><span data-timer-elsewhere-text></span></span>
                                                <span class="text-danger-emphasis" data-timer-long hidden><i class="fas fa-fw fa-stopwatch me-1"></i><span data-timer-long-text></span></span>
                                                <?php if (ticketWorkTimesReady()) { ?>
                                                    <span class="text-body-secondary" data-work-times-mode></span>
                                                    <span class="text-danger" data-work-times-problem hidden></span>
                                                <?php } ?>
                                                <span class="text-body-secondary ms-auto" data-reply-draft-status></span>
                                            </div>
                                        </div>
                                        </div>

                                    </div>
                                </div>

                            </div>
                        </div>

                        <!-- Undo send - an emailed or texted reply waits here, the reply box above it locked, before it goes (agent/js/ticket_reply_extras.js) -->
                        <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2 py-2 mb-3 d-print-none" role="status" data-reply-hold hidden>
                            <i class="fas fa-fw fa-paper-plane"></i>
                            <span class="me-auto"><span data-reply-hold-what>Sending it</span> in <strong data-reply-hold-count></strong> seconds</span>
                            <button type="button" class="btn btn-sm btn-dark" data-reply-hold-undo><i class="fas fa-undo-alt me-2"></i>Undo</button>
                            <button type="button" class="btn btn-sm btn-outline-dark" data-reply-hold-now><i class="fas fa-paper-plane me-2"></i>Send Now</button>
                        </div>
                    </form>

                <?php } ?>

                <!--
                    The work on the ticket, in tabs: its conversation - all of it, what the client can
                    see, or the notes only your team can read - then the driving done for it and its
                    history. Its tasks are in the side, under Details. The tab last open on this ticket
                    comes back when the page does (sessionStorage, the script at the end).
                -->
                <!-- A reply, or a change, from someone else since the page was opened, floating at the foot of the screen wherever
                     it is scrolled to (agent/js/ticket_collision_detection.js) - Show It draws the page again with it -->
                <div class="ticket-new-reply d-print-none" role="status" data-new-reply hidden>
                    <i class="fas fa-fw fa-comment-dots"></i>
                    <span data-new-reply-text></span>
                    <button type="button" class="btn btn-sm btn-light rounded-pill fw-semibold" data-new-reply-show><i class="fas fa-fw fa-sync-alt me-1"></i>Show It</button>
                </div>

                <div class="card ticket-work mb-3" data-live="work" data-last-reply-id="<?= $ticket_last_reply_id ?>" data-last-change-id="<?= $ticket_last_change_id ?>">
                    <div class="card-header ticket-work-head d-print-none">
                        <ul class="nav nav-tabs card-header-tabs ticket-work-tabs" role="tablist" id="ticketWorkTabs" data-ticket-id="<?= $ticket_id ?>">
                            <li class="nav-item" role="presentation">
                                <button type="button" class="nav-link active" role="tab" aria-selected="true" data-ticket-tab="all" title="The whole conversation, <?= $replies_oldest_first ? 'oldest' : 'newest' ?> first">
                                    <i class="fas fa-fw fa-comments me-1"></i>All<span class="badge rounded-pill ms-1"><?= number_format($reply_counts['total']) ?></span>
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button type="button" class="nav-link" role="tab" aria-selected="false" data-ticket-tab="public" title="What the client can see - their replies, and your emails and public notes">
                                    <i class="fas fa-fw fa-eye me-1"></i>Public<span class="badge rounded-pill ms-1"><?= number_format($reply_counts['public']) ?></span>
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button type="button" class="nav-link" role="tab" aria-selected="false" data-ticket-tab="internal" title="Notes only your team can read">
                                    <i class="fas fa-fw fa-lock me-1"></i>Internal<span class="badge rounded-pill ms-1"><?= number_format($reply_counts['internal']) ?></span>
                                </button>
                            </li>
                            <?php // Once a trip is logged - from Log a Trip in the menu ?>
                            <?php // Once a part is added - from Add a Part in the menu ?>
                            <?php if ($ticket_parts) { ?>
                                <li class="nav-item" role="presentation">
                                    <button type="button" class="nav-link" role="tab" aria-selected="false" data-ticket-tab="parts" title="The parts and materials used on it, billed with it">
                                        <i class="fas fa-fw fa-box-open me-1"></i>Parts<span class="badge rounded-pill ms-1"><?= number_format(count($ticket_parts)) ?></span>
                                    </button>
                                </li>
                            <?php } ?>
                            <?php if ($ticket_trips) { ?>
                                <li class="nav-item" role="presentation">
                                    <button type="button" class="nav-link" role="tab" aria-selected="false" data-ticket-tab="trips" title="The driving done for it">
                                        <i class="fas fa-fw fa-route me-1"></i>Trips<span class="badge rounded-pill ms-1"><?= number_format(intval($ticket_trip_count)) ?></span>
                                    </button>
                                </li>
                            <?php } ?>
                            <li class="nav-item" role="presentation">
                                <button type="button" class="nav-link" role="tab" aria-selected="false" data-ticket-tab="history" title="When it was opened, answered and resolved, and every change made to it">
                                    <i class="fas fa-fw fa-history me-1"></i>History<?php if ($ticket_history_count) { ?><span class="badge rounded-pill ms-1"><?= number_format($ticket_history_count) ?></span><?php } ?>
                                </button>
                            </li>
                        </ul>
                    </div>

                    <div class="card-body ticket-work-body">

                        <!-- Conversation - newest first, or oldest first for the agents who like it that way -->
                        <div class="ticket-pane" data-ticket-pane="conversation" role="tabpanel">
                            <?php if (!$reply_counts['total']) { ?>
                                <div class="ticket-empty">
                                    <i class="far fa-comments"></i>
                                    <div class="fw-semibold">No replies yet</div>
                                    <div class="small"><?= $can_edit_ticket && $ticket_is_open ? 'Pick how to reply above - a note for your team, a note the client sees in the portal, or an email.' : 'Nothing was written on this ticket after it was opened.' ?></div>
                                </div>
                            <?php } ?>

                            <?php if ($reply_counts['total'] > 5) { ?>
                                <!-- A longer one can be searched, and turned round - the order is the agent's own (agent/post/ticket.php) -->
                                <div class="ticket-thread-tools d-print-none">
                                    <div class="input-group input-group-sm ticket-thread-search">
                                        <span class="input-group-text"><i class="fas fa-fw fa-search"></i></span>
                                        <input type="search" class="form-control" placeholder="Search the conversation" aria-label="Search the conversation" data-thread-search>
                                    </div>
                                    <span class="small text-body-secondary" data-thread-found></span>
                                    <a class="small text-decoration-none ms-auto text-nowrap" href="post.php?ticket_reply_order=<?= $replies_oldest_first ? 'newest' : 'oldest' ?>&amp;csrf_token=<?= $_SESSION['csrf_token'] ?>" title="<?= $replies_oldest_first ? 'Show the newest first' : 'Show the oldest first' ?> - on every ticket">
                                        <i class="fas fa-fw fa-sort-amount-<?= $replies_oldest_first ? 'up' : 'down' ?> me-1"></i><?= $replies_oldest_first ? 'Oldest first' : 'Newest first' ?>
                                    </a>
                                </div>
                            <?php } ?>

                            <div class="ticket-thread" data-seen-before="<?= $replies_seen_before ?>"<?= $replies_oldest_first ? ' data-oldest-first' : '' ?>>
                            <?php

                            /*
                             * The changes made to it, on All, among the replies when they were made - newest first, as
                             * the replies are (ticket_history). A run of more than three shows two and folds the rest.
                             * The thread is built newest first, a piece at a time, and turned round for oldest first.
                             */
                            $thread_items = [];
                            $history_at = 0;
                            $thread_changes = function ($newer_than) use ($ticket_history_rows, &$history_at, $replies_oldest_first) {
                                $run = [];
                                while ($history_at < count($ticket_history_rows)
                                    && ($newer_than === null || strtotime($ticket_history_rows[$history_at]['ticket_history_created_at']) >= $newer_than)) {
                                    $run[] = $ticket_history_rows[$history_at++];
                                }
                                if (!$run) {
                                    return '';
                                }
                                // Task lines first - a task's name could hold any of the other words
                                $icons = ['the task ' => 'fa-tasks', 'all tasks ' => 'fa-tasks', 'took the ticket' => 'fa-user-check', 'pinned' => 'fa-thumbtack', 'merged' => 'fa-clone', 'reopen' => 'fa-redo', 'resolved' => 'fa-check-circle', 'closed' => 'fa-lock', 'status' => 'fa-exchange-alt',
                                    'assign' => 'fa-user-check', 'agent' => 'fa-user-friends', 'priority' => 'fa-flag', ' cc' => 'fa-user-plus', 'linked' => 'fa-link', 'sla' => 'fa-stopwatch',
                                    'schedul' => 'fa-calendar-check', 'book' => 'fa-calendar-check', 'tag' => 'fa-tag', 'contact' => 'fa-address-book', 'subject' => 'fa-heading',
                                    'asset' => 'fa-desktop', 'project' => 'fa-project-diagram', 'vendor' => 'fa-building', 'created' => 'fa-plus-circle', 'opened' => 'fa-plus-circle'];
                                $rows = [];
                                foreach ($run as $change) {
                                    $text = (string) $change['ticket_history_description'];
                                    $icon = 'fa-circle';
                                    foreach ($icons as $word => $word_icon) {
                                        if (stripos(" $text", $word) !== false) {
                                            $icon = $word_icon;
                                            break;
                                        }
                                    }
                                    $rows[] = '<div class="ticket-event"><span class="ticket-event-icon"><i class="fas fa-fw ' . $icon . '"></i></span>'
                                        . '<span class="ticket-event-text">' . escapeHtml($text) . '</span>'
                                        . '<span class="ticket-event-when" title="' . formatDateTime($change['ticket_history_created_at']) . '" data-time-ago="' . strtotime($change['ticket_history_created_at']) . '">' . timeAgo($change['ticket_history_created_at']) . '</span></div>';
                                }
                                if ($replies_oldest_first) {
                                    $rows = array_reverse($rows);
                                }
                                $more = count($rows) > 3 ? array_splice($rows, 2) : [];
                                return '<div class="ticket-events" data-reply-group="event">' . implode('', $rows)
                                    . ($more ? '<button type="button" class="ticket-event-toggle" data-event-toggle><i class="fas fa-fw fa-ellipsis-h me-1"></i>' . count($more) . ' more changes</button><div class="ticket-event-more" hidden>' . implode('', $more) . '</div>' : '')
                                    . '</div>';
                            };

                            // What a reply other than an internal note is - an icon, the words on hover
                            $reply_kind = function ($icon, $words, $more) {
                                return "<span class='ticket-type-icon' role='img' aria-label='$words' title='$words - $more'><i class='fas fa-fw $icon'></i></span>";
                            };

                            foreach ($ticket_reply_rows as $reply_row) {
                                $thread_items[] = $thread_changes(strtotime($reply_row['ticket_reply_created_at']));
                                ob_start();
                                $ticket_reply_id = intval($reply_row['ticket_reply_id']);
                                $ticket_reply = ticketHtmlForAgents($purifier, $reply_row['ticket_reply']);
                                $ticket_reply_type = escapeHtml($reply_row['ticket_reply_type']);
                                // A note that mentions you says so, and your name in it stands out
                                $reply_mentions_me = in_array(intval($session_user_id), $reply_mentions[$ticket_reply_id] ?? [], true);
                                if ($reply_mentions_me && $ticket_reply_type == 'Internal') {
                                    $ticket_reply = str_replace('itflow-mention-u' . intval($session_user_id) . '"', 'itflow-mention-u' . intval($session_user_id) . ' is-me"', $ticket_reply);
                                }
                                $ticket_reply_created_at = escapeHtml($reply_row['ticket_reply_created_at']);
                                $ticket_reply_created_at_ago = timeAgo($reply_row['ticket_reply_created_at']);
                                $ticket_reply_updated_at = escapeHtml($reply_row['ticket_reply_updated_at']);
                                $ticket_reply_time_worked = '';

                                // A client's reply wears their contact avatar, an agent's theirs - each their own colour, the same as everywhere else they appear.
                                // One the client wrote before the ticket moved to another is an internal note with no agent, and keeps their name
                                if ($ticket_reply_type == "Client" || (!intval($reply_row['ticket_reply_by']) && trim((string) $reply_row['contact_name']) !== '')) {
                                    $ticket_reply_by_display = escapeHtml($reply_row['contact_name']);
                                    $reply_avatar = contactAvatar($client_id, $reply_row['ticket_reply_by'], $reply_row['contact_name'], $reply_row['contact_photo'], 'md');
                                } else {
                                    $ticket_reply_by_display = escapeHtml($reply_row['user_name']);
                                    $reply_avatar = userAvatar($reply_row['user_id'], $reply_row['user_name'], $reply_row['user_avatar'], 'md');
                                    $ticket_reply_time_worked = $reply_row['ticket_reply_time_worked'];
                                }

                                /*
                                 * Each kind has its own colour, the same as the reply type that writes it
                                 * above: an internal note amber - the one thing that must never be taken
                                 * for something the client saw, so it also says so in words - an email
                                 * blue, a public note teal, a text green, and the client's own grey. The
                                 * others say what they are with an icon, the words on hover ($reply_kind).
                                 */
                                // To or from the vendor (functions/ticket_vendor.php) - an internal note, as the client never sees it
                                $reply_vendor = intval($reply_row['ticket_reply_vendor']) === 1;
                                $reply_from_vendor = $reply_vendor && !intval($reply_row['ticket_reply_by']);
                                // From someone who isn't on the ticket - an agent can say who it is from (functions/ticket_stranger.php)
                                $reply_stranger = intval($reply_row['ticket_reply_stranger']) === 1 && trim((string) $reply_row['ticket_reply_from_email']) !== '';
                                if ($ticket_reply_type == 'Internal' && $reply_vendor) {
                                    $reply_tone = 'internal';
                                    $reply_badge = $reply_from_vendor
                                        ? "<span class='ticket-type-pill' title='Only your team can see this - the vendor emailed it, and it was not passed on to the client'><i class='fas fa-fw fa-building me-1'></i>From the vendor</span>"
                                        : "<span class='ticket-type-pill' title='Only your team can see this - it was emailed to the vendor alone'><i class='fas fa-fw fa-building me-1'></i>To the vendor</span>";
                                    $reply_group = 'internal';
                                } elseif ($ticket_reply_type == 'Internal') {
                                    $reply_tone = 'internal';
                                    $reply_badge = "<span class='ticket-type-pill' title='Only your team can see this'><i class='fas fa-fw fa-lock me-1'></i>Internal note</span>";
                                    $reply_group = 'internal';
                                } elseif ($ticket_reply_type == 'Client') {
                                    $reply_tone = 'client';
                                    $reply_badge = $reply_kind('fa-reply', 'From the client', 'their reply');
                                    $reply_group = 'public';
                                } elseif ($reply_row['ticket_reply_emailed'] === null) {
                                    // From before ITFlow kept whether a reply was emailed
                                    $reply_tone = 'note';
                                    $reply_badge = $reply_kind('fa-eye', 'Public', 'the client can see this');
                                    $reply_group = 'public';
                                } elseif (intval($reply_row['ticket_reply_emailed']) === 1) {
                                    $reply_tone = 'email';
                                    $reply_badge = $reply_kind('fa-paper-plane', 'Email reply', 'the client can see this, and it was emailed');
                                    $reply_group = 'public';
                                } else {
                                    $reply_tone = 'note';
                                    $reply_badge = $reply_kind('fa-eye', 'Public note', 'the client can see this in the portal, it was not emailed');
                                    $reply_group = 'public';
                                }

                                // Who it was emailed to, and whether it went
                                $reply_emailed = isset($reply_email_states[$ticket_reply_id]) ? ticketReplyEmailHtml($ticket_reply_id, $reply_email_states[$ticket_reply_id], $reply_email_queue_url) : null;

                                // A text - the one it was texted to and whether it went, or that it came in by text
                                $reply_sms = $reply_sms_states[$ticket_reply_id] ?? null;
                                $reply_sms_line = '';
                                if ($reply_sms && $reply_sms['direction'] === 'out') {
                                    [$sms_icon, $sms_words, $sms_tone] = smsReplyStateText($reply_sms);
                                    $reply_sms_line = "<span class='$sms_tone' data-reply-sms='" . escapeHtml($reply_sms['status']) . "'><i class='fas fa-fw $sms_icon me-1'></i>" . escapeHtml($sms_words) . '</span>';
                                    if ($ticket_reply_type == 'Public') {
                                        $reply_tone = 'text';
                                        $reply_badge = $reply_kind('fa-sms', 'Text reply', 'the client can see this, and it was texted');
                                    }
                                } elseif ($reply_sms && $ticket_reply_type == 'Client') {
                                    $reply_badge .= " <span class='badge rounded-pill bg-body-tertiary text-body border fw-normal' title='Texted from " . escapeHtml(smsNumberText($reply_sms['number'])) . "' data-reply-sms='in'><i class='fas fa-fw fa-sms me-1'></i>By text</span>";
                                    if (trim((string) $reply_row['contact_name']) === '' || !intval($reply_row['ticket_reply_by'])) {
                                        $ticket_reply_by_display = escapeHtml(smsNumberText($reply_sms['number']));
                                        $reply_avatar = '<span class="itflow-contact-avatar itflow-contact-avatar-md bg-secondary-subtle text-secondary-emphasis" title="Not one of your contacts"><i class="fas fa-mobile-alt"></i></span>';
                                    }
                                }

                                // The quieter line under the name - the time worked and when, where it was emailed or texted
                                $reply_meta = [];
                                if ($ticket_reply_type !== "Client" && $ticket_reply_time_worked && $ticket_reply_time_worked !== "00:00:00") {
                                    $reply_meta[] = '<span class="text-nowrap" title="Time worked"><i class="far fa-fw fa-clock me-1"></i>' . formatDuration($ticket_reply_time_worked) . '</span>'
                                        . (!empty($reply_row['ticket_reply_work_start']) && !empty($reply_row['ticket_reply_work_end']) ? ' <span class="text-nowrap" title="When the work was done">(' . escapeHtml(ticketWorkTimesWords($reply_row['ticket_reply_work_start'], $reply_row['ticket_reply_work_end'])) . ')</span>' : '');
                                }
                                if ($reply_emailed) {
                                    $reply_meta[] = $reply_emailed['line'];
                                }
                                if ($reply_sms_line !== '') {
                                    $reply_meta[] = $reply_sms_line;
                                }
                                ?>

                                <article class="ticket-msg ticket-reply ticket-msg-<?= $reply_tone ?>" id="reply-<?= $ticket_reply_id ?>" data-reply-group="<?= $reply_group ?>" data-at="<?= strtotime($reply_row['ticket_reply_created_at']) ?>"<?= $ticket_reply_type != 'Client' && intval($reply_row['ticket_reply_by']) === intval($session_user_id) ? ' data-mine' : '' ?><?= $reply_mentions_me ? ' data-reply-mentions-me' : '' ?>>
                                    <div class="ticket-msg-avatar"><?= $reply_avatar ?></div>
                                    <div class="ticket-msg-bubble">
                                        <div class="ticket-msg-head">
                                            <div class="ticket-msg-who">
                                                <span class="ticket-msg-name"><?= $ticket_reply_by_display ?></span>
                                                <?= $reply_badge ?>
                                                <?php if ($reply_mentions_me) { ?>
                                                    <span class="badge rounded-pill text-bg-warning fw-normal" title="This note mentions you"><i class="fas fa-fw fa-at me-1"></i>Mentions you</span>
                                                <?php } ?>
                                                <?php if (isset($ticket_pinned[$ticket_reply_id])) { ?>
                                                    <i class="fas fa-thumbtack text-body-secondary small" title="Pinned to the top"></i>
                                                <?php } ?>
                                            </div>
                                            <span class="ticket-msg-when" title="Written <?= formatDateTime($ticket_reply_created_at) ?><?php if ($ticket_reply_updated_at) { echo ' - edited ' . formatDateTime($ticket_reply_updated_at); } ?>">
                                                <span data-time-ago="<?= strtotime($reply_row['ticket_reply_created_at']) ?>"><?= $ticket_reply_created_at_ago ?></span><?php if ($ticket_reply_updated_at) { echo ' <em>(edited)</em>'; } ?>
                                            </span>

                                            <?php if ($can_edit_ticket) { ?>
                                                <div class="dropdown d-print-none">
                                                    <button class="btn btn-sm btn-tool ticket-msg-menu" title="More actions" type="button" data-bs-toggle="dropdown">
                                                        <i class="fas fa-fw fa-ellipsis-v"></i>
                                                    </button>
                                                    <div class="dropdown-menu dropdown-menu-end">
                                                        <?php if ($ticket_is_open) { ?>
                                                            <button type="button" class="dropdown-item" data-quote-reply>
                                                                <i class="fas fa-fw fa-quote-left text-secondary me-2"></i>Quote in Reply
                                                            </button>
                                                        <?php } ?>
                                                        <?php if (ticketPinsReady()) { ?>
                                                            <a class="dropdown-item" href="post.php?<?= isset($ticket_pinned[$ticket_reply_id]) ? 'unpin' : 'pin' ?>_ticket_reply=<?= $ticket_reply_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                                <i class="fas fa-fw fa-thumbtack text-secondary me-2"></i><?= isset($ticket_pinned[$ticket_reply_id]) ? 'Unpin' : 'Pin to the Top' ?>
                                                            </a>
                                                        <?php } ?>
                                                        <?php if ($ticket_reply_type !== "Client" && !$reply_from_vendor && !$ticket_is_closed) { ?>
                                                            <a href="#" class="dropdown-item ajax-modal" data-modal-size="lg"
                                                                data-modal-url="modals/ticket/ticket_reply_edit.php?id=<?= $ticket_reply_id ?>">
                                                                <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit or Change Type
                                                            </a>
                                                        <?php } ?>
                                                        <?php if ($ticket_reply_type === "Client" && !$ticket_is_closed) { ?>
                                                            <a href="#" class="dropdown-item ajax-modal" data-modal-size="lg"
                                                                data-modal-url="modals/ticket/ticket_reply_split.php?id=<?= $ticket_reply_id ?>">
                                                                <i class="fas fa-fw fa-code-branch text-secondary me-2"></i>Split into a New Ticket
                                                            </a>
                                                        <?php } ?>
                                                        <?php if ($ticket_reply_type === "Client" || $reply_from_vendor || $ticket_is_closed) {
                                                            // Your team's own, on an open ticket, Edit changes - the client's and the vendor's are redacted ?>
                                                            <a href="#" class="dropdown-item ajax-modal" data-modal-size="lg"
                                                                data-modal-url="modals/ticket/ticket_reply_redact.php?id=<?= $ticket_reply_id ?>">
                                                                <i class="fas fa-fw fa-user-secret text-secondary me-2"></i>Redact
                                                            </a>
                                                        <?php } ?>
                                                        <?php if ($ticket_reply_type !== "Client" && !$ticket_is_closed) { ?>
                                                            <div class="dropdown-divider"></div>
                                                            <a class="dropdown-item text-danger" href="post.php?archive_ticket_reply=<?= $ticket_reply_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                                <i class="fas fa-fw fa-archive me-2"></i>Archive
                                                            </a>
                                                        <?php } ?>
                                                    </div>
                                                </div>
                                            <?php } ?>
                                        </div>

                                        <?php if ($reply_meta) { ?>
                                            <div class="ticket-msg-meta"><?= implode('<span class="mx-1">&middot;</span>', $reply_meta) ?></div>
                                        <?php } ?>
                                        <?= $reply_emailed ? $reply_emailed['panel'] : '' ?>

                                        <div class="ticket-msg-body prettyContent">
                                            <?= $ticket_reply ?>
                                        </div>

                                        <?php if ($reply_stranger && $can_edit_ticket && !$ticket_is_closed) {
                                            // Someone who isn't on the ticket - copied in, this is their reply or the vendor's note, with its files
                                            $stranger_email_html = escapeHtml($reply_row['ticket_reply_from_email']); ?>
                                            <div class="d-flex flex-wrap align-items-center gap-2 mt-2 pt-2 border-top small" data-reply-stranger>
                                                <span class="text-body-secondary me-auto"><i class="fas fa-fw fa-user-secret me-1"></i><?= $stranger_email_html ?> isn't on this ticket<?= trim((string) $reply_row['ticket_reply_held']) === '' ? ' - their email is no longer kept, so its files can\'t be added' : '' ?>. Know them?</span>
                                                <a class="btn btn-sm btn-outline-secondary confirm-link" href="post.php?promote_ticket_reply=<?= $ticket_reply_id ?>&as=cc&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                                    data-confirm-title="Copy them in?" data-confirm-text="<?= $stranger_email_html ?> becomes one of the client's CCs, and this note their reply, which the client can see - with its files. It isn't passed on to anyone." data-confirm-button="Add as CC"
                                                    title="Copy them in as one of the client's CCs - this becomes their reply, with its files"><i class="fas fa-fw fa-user-plus me-1"></i>Add as CC</a>
                                                <?php if (ticketVendorCcsReady()) { ?>
                                                    <a class="btn btn-sm btn-outline-secondary" href="post.php?promote_ticket_reply=<?= $ticket_reply_id ?>&as=vendor&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                                        title="Copy them in as a CC at the vendor - this becomes a note from the vendor, with its files"><i class="fas fa-fw fa-building me-1"></i>Add as CC at the Vendor</a>
                                                <?php } ?>
                                            </div>
                                        <?php } ?>

                                        <?php if (isset($reply_attachments[$ticket_reply_id])) { ?>
                                            <div class="ticket-msg-files">
                                                <?php foreach ($reply_attachments[$ticket_reply_id] as $ticket_attachment) {
                                                    echo ticketAttachmentRowHtml($ticket_attachment, $attachment_ctx);
                                                } ?>
                                            </div>
                                        <?php } ?>
                                    </div>
                                </article>

                                <?php
                                $thread_items[] = ob_get_clean();

                            }

                            // The changes before the oldest reply drawn - or, with older ones still to come, the button that brings them
                            if ($replies_older) {
                                $thread_items[] = '<div class="ticket-replies-older"><button type="button" class="btn btn-sm btn-light border" data-replies-older>'
                                    . '<i class="fas fa-fw fa-history me-1"></i>Show ' . number_format($replies_older) . ' Older</button></div>';
                            } else {
                                $thread_items[] = $thread_changes(null);
                            }
                            echo implode('', $replies_oldest_first ? array_reverse($thread_items) : $thread_items);

                            ?>
                            </div>
                            <!-- Nothing has the words searched for -->
                            <div class="ticket-empty" data-thread-search-empty hidden>
                                <i class="fas fa-search"></i>
                                <div class="fw-semibold">Nothing with those words</div>
                            </div>

                            <!-- What a Public or Internal tab says with nothing of its kind -->
                            <div class="ticket-empty" data-thread-empty hidden>
                                <i class="far fa-comment-dots"></i>
                                <div class="fw-semibold" data-thread-empty-text></div>
                            </div>
                        </div>

                        <?php if ($ticket_parts) { ?>
                            <!-- Parts - what was used on it, billed with it -->
                            <div class="ticket-pane" data-ticket-pane="parts" role="tabpanel" hidden>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                    <span class="small text-body-secondary me-auto">
                                        <?= number_format($ticket_part_totals['count']) ?> part<?= $ticket_part_totals['count'] === 1 ? '' : 's' ?><?php if ($ticket_part_totals['to_bill']) { ?>,
                                            <?= number_format($ticket_part_totals['to_bill']) ?> to bill<?php if ($can_see_part_prices && $ticket_part_totals['value'] > 0) { ?> - <?= escapeHtml(billingMoney($ticket_part_totals['value'], $session_company_currency)) ?><?php } ?><?php if ($can_see_part_prices && $ticket_part_totals['unpriced']) { ?>,
                                                <span class="text-warning-emphasis"><?= number_format($ticket_part_totals['unpriced']) ?> with no price yet</span><?php } ?>
                                        <?php } ?>
                                    </span>
                                    <?php if ($show_invoice_button && $ticket_part_totals['to_bill']) { ?>
                                        <a href="#" class="btn btn-sm btn-outline-secondary ajax-modal" data-modal-size="lg" data-modal-url="modals/ticket/ticket_invoice_add.php?ticket_id=<?= $ticket_id ?>"><i class="fas fa-fw fa-file-invoice-dollar me-1"></i>Invoice</a>
                                    <?php } ?>
                                    <?php if ($can_add_parts) { ?>
                                        <a href="#" class="btn btn-sm btn-primary fw-bold ajax-modal" data-modal-url="modals/ticket/ticket_part.php?ticket_id=<?= $ticket_id ?>"><i class="fas fa-fw fa-plus me-1"></i>Add a Part</a>
                                    <?php } ?>
                                </div>
                                <div class="list-group">
                                    <?php foreach ($ticket_parts as $part) {
                                        $part_state = ticketPartState($part);
                                        $part_editable = $can_add_parts && $part_state === 'to_bill';
                                        $part_tag = $part_editable ? 'a' : 'div'; ?>
                                        <<?= $part_tag ?> <?= $part_editable ? 'href="#" data-modal-url="modals/ticket/ticket_part.php?id=' . intval($part['ticket_part_id']) . '"' : '' ?>
                                            class="list-group-item <?= $part_editable ? 'list-group-item-action ajax-modal' : '' ?> d-flex align-items-center gap-3">
                                            <span class="itflow-asset-icon itflow-asset-icon-sm itflow-asset-tone-other" aria-hidden="true"><i class="fas fa-fw fa-box-open"></i></span>
                                            <span class="min-w-0 flex-grow-1">
                                                <span class="d-block text-truncate"><?= escapeHtml($part['ticket_part_name']) ?><?php if (trim((string) $part['product_code']) !== '') { ?> <span class="small text-body-secondary"><?= escapeHtml($part['product_code']) ?></span><?php } ?></span>
                                                <span class="d-block small text-body-secondary text-truncate">
                                                    <?= escapeHtml(implode(' · ', array_filter([
                                                        $part['asset_name'] ? 'For ' . $part['asset_name'] : '',
                                                        trim((string) $part['ticket_part_description']),
                                                    ]))) ?>
                                                </span>
                                            </span>
                                            <?php if ($part_state === 'billed') { ?>
                                                <span class="badge rounded-pill text-bg-success" title="Billed"><?= escapeHtml($part['invoice_prefix'] . $part['invoice_number']) ?></span>
                                            <?php } elseif ($part_state === 'not_billed') { ?>
                                                <span class="badge rounded-pill text-bg-secondary">Not billable</span>
                                            <?php } elseif ($can_see_part_prices && $part['ticket_part_price'] === null) { ?>
                                                <span class="badge rounded-pill text-bg-warning">No price yet</span>
                                            <?php } ?>
                                            <span class="text-end text-nowrap">
                                                <span class="d-block fw-semibold"><?= escapeHtml(billingQuantity($part['ticket_part_quantity'])) ?> &times;</span>
                                                <?php if ($can_see_part_prices && $part['ticket_part_price'] !== null) { ?>
                                                    <span class="d-block small text-body-secondary"><?= escapeHtml(billingMoney($part['ticket_part_price'], $session_company_currency)) ?></span>
                                                <?php } ?>
                                            </span>
                                        </<?= $part_tag ?>>
                                    <?php } ?>
                                </div>
                                <?php if ($can_add_parts && $ticket_part_totals['to_bill']) { ?>
                                    <div class="small text-body-secondary mt-2">They go on the invoice with the ticket's time, a line each - a product that tracks stock comes off the shelf then.</div>
                                <?php } ?>
                            </div>
                        <?php } ?>

                        <?php if ($ticket_trips) { ?>
                            <!-- Trips - the driving done for it -->
                            <div class="ticket-pane" data-ticket-pane="trips" role="tabpanel" hidden>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                    <span class="small text-body-secondary me-auto"><?= escapeHtml(tripMilesText($ticket_trip_miles)) ?> driven on <?= number_format(intval($ticket_trip_count)) ?> trip<?= intval($ticket_trip_count) === 1 ? '' : 's' ?></span>
                                    <a href="trips.php?client_id=<?= $client_id ?>&amp;ticket_id=<?= $ticket_id ?>" class="btn btn-sm btn-outline-secondary"><i class="fas fa-fw fa-external-link-alt me-1"></i><?= $ticket_trip_count > count($ticket_trips) ? "All $ticket_trip_count in Trips" : 'Open in Trips' ?></a>
                                    <a href="#" class="btn btn-sm btn-primary fw-bold ajax-modal" data-modal-size="lg" data-modal-url="modals/trip/trip_add.php?ticket_id=<?= $ticket_id ?>"><i class="fas fa-fw fa-plus me-1"></i>Log a Trip</a>
                                </div>
                                <div class="list-group">
                                    <?php foreach ($ticket_trips as $trip) { ?>
                                        <a href="#" class="list-group-item list-group-item-action ajax-modal d-flex align-items-center gap-3" data-modal-size="lg" data-modal-url="modals/trip/trip.php?id=<?= intval($trip['trip_id']) ?>">
                                            <span class="itflow-asset-icon itflow-asset-icon-sm itflow-asset-tone-other" aria-hidden="true"><i class="fas fa-fw fa-car"></i></span>
                                            <span class="min-w-0 flex-grow-1">
                                                <span class="d-block text-truncate"><?= escapeHtml($trip['trip_source']) ?> &rarr; <?= escapeHtml($trip['trip_destination']) ?></span>
                                                <span class="d-block small text-body-secondary"><?= escapeHtml(date('D, M j', strtotime($trip['trip_date']))) ?> &middot; <?= escapeHtml($trip['driver_name'] ?? 'Unknown') ?></span>
                                            </span>
                                            <span class="fw-semibold text-nowrap"><?= escapeHtml(tripMilesText($trip['trip_miles'])) ?><?php if (intval($trip['round_trip'])) { ?><i class="fas fa-sync-alt text-body-secondary small ms-1" title="Round trip"></i><?php } ?></span>
                                        </a>
                                    <?php } ?>
                                </div>
                            </div>
                        <?php } ?>

                        <!-- History - the milestones and SLA, then every change made to it -->
                        <div class="ticket-pane" data-ticket-pane="history" role="tabpanel" hidden>
                            <div class="row g-4">
                                <div class="col-md-5">
                                    <div class="ticket-link-heading mb-2">Milestones</div>
                                    <dl class="ticket-history-facts mb-0">
                                        <dt>Opened</dt>
                                        <dd title="<?= formatDateTime($ticket_created_at) ?>"><?= date('M j, Y g:i A', strtotime($ticket_created_at)) ?></dd>

                                        <?php if ($ticket_first_response_at) { ?>
                                            <dt>First response</dt>
                                            <dd title="<?= formatDateTime($ticket_first_response_at) ?>"><?= date('M j, Y g:i A', strtotime($ticket_first_response_at)) ?></dd>
                                        <?php } ?>

                                        <?php if ($ticket_sla_id && $ticket_response_due_at) { ?>
                                            <dt>Respond by</dt>
                                            <dd>
                                                <?= date('M j, Y g:i A', strtotime($ticket_response_due_at)) ?>
                                                <?php if (!is_null($ticket_response_sla_met)) { echo $ticket_response_sla_met ? "<i class='fas fa-fw fa-check text-success ms-1' title='Response SLA met'></i>" : "<i class='fas fa-fw fa-exclamation-triangle text-danger ms-1' title='Response SLA missed'></i>"; } ?>
                                            </dd>
                                        <?php } ?>

                                        <?php if ($ticket_sla_id && $ticket_resolution_due_at) { ?>
                                            <dt>Resolve by</dt>
                                            <dd>
                                                <?php if ($ticket_sla_paused && $ticket_is_open) { ?>
                                                    <span class="text-warning-emphasis"><i class="fas fa-fw fa-pause-circle me-1"></i>Paused</span>
                                                <?php } else { ?>
                                                    <?= date('M j, Y g:i A', strtotime($ticket_resolution_due_at)) ?>
                                                <?php } ?>
                                                <?php if (!is_null($ticket_resolution_sla_met)) { echo $ticket_resolution_sla_met ? "<i class='fas fa-fw fa-check text-success ms-1' title='Resolution SLA met'></i>" : "<i class='fas fa-fw fa-exclamation-triangle text-danger ms-1' title='Resolution SLA missed'></i>"; } ?>
                                            </dd>
                                        <?php } ?>

                                        <?php if ($ticket_collaborators) { ?>
                                            <dt>Worked on by</dt>
                                            <dd><?= $ticket_collaborators ?></dd>
                                        <?php } ?>

                                        <?php if ($ticket_resolved_at) { ?>
                                            <dt>Resolved</dt>
                                            <dd title="<?= ucfirst($ticket_resolved_at_ago) ?>"><?= formatDateTime($ticket_resolved_at) ?></dd>
                                        <?php } ?>

                                        <?php if ($ticket_is_closed) { ?>
                                            <dt>Closed</dt>
                                            <dd title="<?= ucfirst($ticket_closed_at_ago) ?>">
                                                <?= formatDateTime($ticket_closed_at) ?>
                                                <?php
                                                // A zero closed_by is the client closing it from the portal or guest link,
                                                // or the nightly auto-close on an unassigned ticket - so no name is shown
                                                // rather than the old catch-all "User"
                                                if (!empty($ticket_closed_by)) { echo "<div class='small text-body-secondary'>by " . $ticket_closed_by_display . "</div>"; }
                                                ?>
                                            </dd>
                                            <?php if ($ticket_feedback) { ?>
                                                <dt>Client feedback</dt>
                                                <dd><?= $ticket_feedback ?></dd>
                                            <?php } ?>
                                        <?php } ?>
                                    </dl>
                                </div>

                                <div class="col-md-7">
                                    <div class="ticket-link-heading mb-2">Changes</div>
                                    <?php if ($ticket_history_count) { ?>
                                        <ol class="ticket-timeline list-unstyled mb-0">
                                            <?php foreach ($ticket_history_rows as $history_row) {
                                                $ticket_history_description = escapeHtml($history_row['ticket_history_description']);
                                                $ticket_history_created_at = escapeHtml($history_row['ticket_history_created_at']);
                                                ?>
                                                <li>
                                                    <div><?= $ticket_history_description ?></div>
                                                    <div class="small text-body-secondary" title="<?= formatDateTime($ticket_history_created_at) ?>"><?= timeAgo($ticket_history_created_at) ?></div>
                                                </li>
                                            <?php } ?>
                                        </ol>
                                    <?php } else { ?>
                                        <div class="small text-body-secondary">No changes yet.</div>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>

            </div> <!-- End ticket-layout-main -->

            <div class="ticket-layout-side" data-live="side">

                <!--
                    Details - where the ticket stands, one property per row, each a click away from being changed:
                    its status, priority and who has it first - with the agents helping as faces beside the lead -
                    then the rest, in the same order on every ticket so an agent's eye knows where to look. No
                    heading - it is the first thing on the right, and the room goes to the rows.
                -->
                <div class="ticket-details card mb-3">
                    <div class="card-body px-2 py-2">

                        <?php
                        /*
                         * When it's due - changed in place (Set a Due Date in the menu shows it while it has none). Under the SLA, as
                         * both say when it has to be done; a row of its own where SLAs aren't used.
                         */
                        $due_block = function () use ($ticket_due_at, $ticket_due_overdue, $can_change_fields, $ticket_id, $sla_in_use) {
                            if (!$ticket_due_at && !$can_change_fields) {
                                return;
                            }
                            $due_value = $ticket_due_at ? "<span class='" . ($ticket_due_overdue ? 'text-danger fw-bold' : '') . "' title='$ticket_due_at'>" . ($sla_in_use ? 'Due ' : '') . date('M j, Y g:i A', strtotime($ticket_due_at)) . "</span>" : '';
                            if ($can_change_fields) { ?>
                                <button type="button" class="ticket-prop-edit" data-due-edit title="Change when it's due"<?= $ticket_due_at ? '' : ' hidden' ?>>
                                    <span><?= $due_value ?></span>
                                    <i class="fas fa-pen ticket-prop-edit-icon"></i>
                                </button>
                                <form action="post.php" method="post" class="ticket-prop-form" data-due-form hidden>
                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                    <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
                                    <input type="datetime-local" class="form-control form-control-sm" name="due" value="<?= $ticket_due_at ? date('Y-m-d\TH:i', strtotime($ticket_due_at)) : '' ?>" aria-label="Due">
                                    <div class="d-flex gap-1 mt-1">
                                        <button type="submit" name="set_ticket_due" class="btn btn-sm btn-primary fw-bold"><i class="fas fa-check me-1"></i>Save</button>
                                        <?php if ($ticket_due_at) { ?>
                                            <button type="submit" name="set_ticket_due" value="clear" class="btn btn-sm btn-light border" title="No due date">Clear</button>
                                        <?php } ?>
                                        <button type="button" class="btn btn-sm btn-light border ms-auto" data-due-cancel title="Keep it as it was (Esc)"><i class="fas fa-times"></i></button>
                                    </div>
                                </form>
                            <?php } else { ?>
                                <span class="ticket-prop-static"><?= $due_value ?></span>
                            <?php }
                        };
                        ?>

                        <dl class="ticket-props mb-0">

                            <div class="ticket-prop">
                                <dt>Status</dt>
                                <dd>
                                    <?php // A picker (js/quick_pick.js) - Resolved is not offered: the Resolve button does that, and it also emails the client ?>
                                    <?php if ($ticket_status_options) { ?>
                                        <span class="d-block" data-ticket-status-for="<?= $ticket_id ?>" data-quick-style="detail" data-status-id="<?= intval($ticket_status) ?>">
                                            <?= quickPick('status', $ticket_id, (string) intval($ticket_status), ticketStatusHtml($ticket['ticket_status_name'], $ticket['ticket_status_color'], 'detail'), 'detail') ?>
                                        </span>
                                    <?php } else { ?>
                                        <span class="ticket-prop-static" data-ticket-status-for="<?= $ticket_id ?>" data-quick-style="detail" data-status-id="<?= intval($ticket_status) ?>"><?= ticketStatusHtml($ticket['ticket_status_name'], $ticket['ticket_status_color'], 'detail') ?></span>
                                    <?php } ?>
                                </dd>
                            </div>

                            <div class="ticket-prop">
                                <dt>Priority</dt>
                                <dd>
                                    <?php if ($can_change_fields) { ?>
                                        <?= quickPick('priority', $ticket_id, $ticket_priority, ticketPriorityHtml($ticket_priority, 'detail'), 'detail') ?>
                                    <?php } else { ?>
                                        <span class="ticket-prop-static"><?= ticketPriorityHtml($ticket_priority, 'detail') ?></span>
                                    <?php } ?>
                                </dd>
                            </div>

                            <?php
                            // Who has it, with Assign to Me. Another agent to help is added from the menu, and once someone is
                            // helping, from the + after their faces
                            $offer_assign_me = $can_change_fields && $ticket_is_open && intval($ticket['ticket_assigned_to']) !== intval($session_user_id);
                            ?>
                            <div class="ticket-prop">
                                <dt>Assigned to</dt>
                                <dd>
                                    <div class="ticket-prop-people">
                                        <?php if ($can_change_fields) { ?>
                                            <?= quickPick('assignee', $ticket_id, (string) intval($ticket['ticket_assigned_to']), $ticket_assigned_to_display, 'detail', $ticket['ticket_status']) ?>
                                        <?php } else { ?>
                                            <span class="ticket-prop-static"><?= $ticket_assigned_to_display ?></span>
                                        <?php } ?>
                                        <?php
                                        // The agents helping - a face each, its colour theirs on the calendar, with their booking on hover; a click changes it
                                        foreach ($helpers as $helper_id => $helper) {
                                            $helper_title = escapeHtml($helper['user_name'] . ' is helping - ' . ticketHelperWhenText($helper));
                                            $helper_face = $helper['user_avatar']
                                                ? '<img src="/uploads/users/' . intval($helper_id) . '/' . escapeHtml($helper['user_avatar']) . '" alt="">'
                                                : escapeHtml(initials($helper['user_name']));
                                            if ($can_change_helpers) { ?>
                                                <a href="#" class="ticket-helper-face ajax-modal" style="--helper-color: <?= calendarAgentColor($helper_id) ?>" data-modal-url="modals/ticket/ticket_helper.php?ticket_id=<?= $ticket_id ?>&user_id=<?= $helper_id ?>" title="<?= $helper_title ?> - click to change"><?= $helper_face ?></a>
                                            <?php } else { ?>
                                                <span class="ticket-helper-face" style="--helper-color: <?= calendarAgentColor($helper_id) ?>" title="<?= $helper_title ?>"><?= $helper_face ?></span>
                                            <?php }
                                        }
                                        if ($helpers && $can_change_helpers && ticketIsOpen($ticket)) { ?>
                                            <a href="#" class="ticket-helper-face is-add ajax-modal" data-modal-url="modals/ticket/ticket_helper.php?ticket_id=<?= $ticket_id ?>" title="Add another agent to help"><i class="fas fa-plus" aria-hidden="true"></i><span class="visually-hidden">Add another agent to help</span></a>
                                        <?php } ?>
                                    </div>
                                    <?php if ($offer_assign_me) { ?>
                                        <button type="button" class="btn btn-link btn-sm ticket-prop-action d-print-none" data-assign-me="<?= intval($session_user_id) ?>" data-csrf="<?= $_SESSION['csrf_token'] ?>">Assign to Me</button>
                                    <?php } ?>
                                </dd>
                            </div>

                            <?php if ($sla_in_use) {
                                // The clock as a badge with the plan under it - or the plan alone, or None. A project can go by its own dates instead
                                $sla_project_off = projectTicketsSlaOff($ticket);
                                if ($sla_project_off) {
                                    $sla_value = "<span class='text-body-secondary'>None</span><span class='ticket-prop-sub'>Its project's dates count</span>";
                                } elseif ($sla_badge) {
                                    $sla_value = "<span class='badge rounded-pill $sla_badge_class'" . ($sla_badge_title ? " title='$sla_badge_title'" : '') . "><i class='fas fa-fw $sla_badge_icon me-1'></i>$sla_badge</span><span class='ticket-prop-sub'>$ticket_sla_name</span>";
                                } else {
                                    $sla_value = $ticket_sla_id ? $ticket_sla_name : "<span class='text-body-secondary'>None</span>";
                                }
                                ?>
                                <div class="ticket-prop" data-ticket-sla>
                                    <dt>SLA</dt>
                                    <dd>
                                        <?php if ($can_change_fields && !$sla_project_off) { ?>
                                            <?= quickPick('sla', $ticket_id, (string) intval($ticket_sla_id), "<span>$sla_value</span>", 'detail') ?>
                                        <?php } else { ?>
                                            <span class="ticket-prop-static"><span><?= $sla_value ?></span></span>
                                        <?php } ?>
                                        <?php if ($ticket_due_at || $can_change_fields) { ?>
                                            <div class="ticket-prop-due" data-due-row<?= $ticket_due_at ? '' : ' hidden' ?>><?php $due_block(); ?></div>
                                        <?php } ?>
                                    </dd>
                                </div>
                            <?php } elseif ($ticket_due_at || $can_change_fields) { ?>
                                <div class="ticket-prop" data-due-row<?= $ticket_due_at ? '' : ' hidden' ?>>
                                    <dt>Due</dt>
                                    <dd><?php $due_block(); ?></dd>
                                </div>
                            <?php } ?>

                            <div class="ticket-prop">
                                <dt>Category</dt>
                                <dd>
                                    <?php $category_value = $ticket_category ? categoryMarkHtml($ticket['category_color'] ?? '', $ticket['category_icon'] ?? '', '<i class="fas fa-circle itflow-ticket-dot"%s aria-hidden="true"></i>') . $ticket_category_display : "<span class='text-body-secondary'>None</span>"; ?>
                                    <?php if ($can_change_fields) { ?>
                                        <?= quickPick('category', $ticket_id, (string) $ticket_category, "<span>$category_value</span>", 'detail') ?>
                                    <?php } else { ?>
                                        <span class="ticket-prop-static"><span><?= $category_value ?></span></span>
                                    <?php } ?>
                                </dd>
                            </div>

                            <div class="ticket-prop" data-ticket-scheduled>
                                <dt>Scheduled</dt>
                                <dd>
                                    <?php
                                    // From when to when (functions/ticket.php), and onsite or remote under it
                                    if ($ticket_scheduled_for) {
                                        $schedule_value = escapeHtml(ticketScheduleShortText($ticket['ticket_schedule'], $ticket['ticket_schedule_end'] ?? null))
                                            . "<span class='ticket-prop-sub'>" . ($ticket_onsite ? "<i class='fas fa-fw fa-map-marker-alt me-1'></i>Onsite" : "<i class='fas fa-fw fa-headset me-1'></i>Remote") . "</span>";
                                    } else {
                                        $schedule_value = "<span class='text-body-secondary'>Not scheduled</span>";
                                    }
                                    ?>
                                    <?php if ($can_change_fields) { ?>
                                        <a href="#" class="ticket-prop-edit ajax-modal" data-modal-url="modals/ticket/ticket_edit_schedule.php?ticket_id=<?= $ticket_id ?>" title="<?= $ticket_scheduled_for ? 'Change the booking' : 'Book a visit or call' ?>">
                                            <span><?= $schedule_value ?></span>
                                            <i class="fas fa-pen ticket-prop-edit-icon"></i>
                                        </a>
                                    <?php } else { ?>
                                        <span class="ticket-prop-static"><span><?= $schedule_value ?></span></span>
                                    <?php } ?>
                                </dd>
                            </div>

                            <?php if ($project_id) { ?>
                                <div class="ticket-prop" data-ticket-project>
                                    <dt>Project</dt>
                                    <dd>
                                        <a href="<?= $project_url ?>" class="ticket-prop-edit" title="Open the project<?= $project_manager_name ? ' - ' . $project_manager_name . ' manages it' : '' ?>">
                                            <span class="min-w-0">
                                                <span class="d-block text-truncate"><i class="fas fa-fw fa-project-diagram text-secondary me-1"></i><?= $project_name ?></span>
                                                <?php if ($ticket_phase) { ?>
                                                    <span class="ticket-prop-sub d-flex flex-wrap align-items-center gap-1" data-ticket-phase><span class="text-truncate"><?= escapeHtml(projectPhaseLabel($ticket_phase)) ?></span><?= projectPhasePill($ticket_phase) ?></span>
                                                <?php } elseif ($project_stats && $project_stats['tickets']) { ?>
                                                    <span class="ticket-prop-sub"><?= projectProgressHtml($project_stats) ?></span>
                                                <?php } ?>
                                            </span>
                                        </a>
                                    </dd>
                                </div>
                            <?php } ?>

                            <?php
                            /*
                             * Time - what it has logged and who logged it, and how it bills, on one line: billable or not (a picker), or
                             * the invoice or quote it's on; under it, prepaid hours it draws on. Billing only for those who see invoices.
                             */
                            $show_billing = $config_module_enable_accounting && lookupUserPermission("module_sales") >= 1;
                            ?>
                            <div class="ticket-prop" data-ticket-time>
                                <dt>Time</dt>
                                <dd>
                                    <div class="ticket-prop-inline">
                                        <span><?= $ticket_total_reply_time ? formatDuration($ticket_total_reply_time) : "<span class='text-body-secondary'>None yet</span>" ?></span>
                                        <?php if ($show_billing) { ?>
                                            <span class="text-body-secondary" aria-hidden="true">&middot;</span>
                                            <?php if ($invoice_id) { ?>
                                                <a href="invoice.php?invoice_id=<?= $invoice_id ?>" title="Open the invoice">Invoiced on <?= $invoice_reference ?></a>
                                            <?php } elseif ($quote_id) { ?>
                                                <a href="quote.php?quote_id=<?= $quote_id ?>" title="Open the quote">Quoted on <?= $quote_reference ?></a>
                                            <?php } elseif ($ticket_internal) { ?>
                                                <span class="text-body-secondary" data-ticket-internal-billing title="Our own work - there's no client to invoice">Internal - not billed</span>
                                            <?php } elseif ($can_edit_ticket && lookupUserPermission("module_sales") >= 2) { ?>
                                                <?= quickPick('billable', $ticket_id, $ticket_billable ? '1' : '0', ticketBillableHtml($ticket_billable, 'detail'), 'detail') ?>
                                            <?php } else { ?>
                                                <?= ticketBillableHtml($ticket_billable, 'detail') ?>
                                            <?php } ?>
                                        <?php } ?>
                                    </div>
                                    <?php if ($ticket_total_reply_time) { ?>
                                        <?php // Who logged it - each one's share when there is more than one ?>
                                        <span class="ticket-prop-sub ticket-prop-pad" data-ticket-time-by><?= count($ticket_time_by_agent) === 1 ? 'By ' . escapeHtml($ticket_time_by_agent[0]['user_name']) : implode(' &middot; ', array_map(function ($agent) {
                                            return '<span class="text-nowrap">' . escapeHtml($agent['user_name']) . ' ' . formatDuration(gmdate('H:i:s', intval($agent['seconds']))) . '</span>';
                                        }, $ticket_time_by_agent)) ?></span>
                                    <?php } ?>
                                    <?php if ($show_billing && ($ticket_prepaid_uses || $ticket_prepaid_kept_out)) {
                                        $prepaid_contract = $ticket_prepaid_uses[0] ?? null; ?>
                                        <span class="ticket-prop-sub ticket-prop-pad" data-ticket-prepaid>
                                            <i class="fas fa-fw fa-hourglass-half me-1"></i><?php if ($prepaid_contract) { ?><a class="text-reset" href="contract.php?client_id=<?= intval($prepaid_contract['contract_client_id']) ?>&contract_id=<?= intval($prepaid_contract['contract_id']) ?>" title="Open the contract"><?php if ($ticket_prepaid_hours > 0) { ?><?= escapeHtml(contractHoursText($ticket_prepaid_hours)) ?> prepaid, from <?= escapeHtml($prepaid_contract['contract_name']) ?><?= $ticket_prepaid_full ? '' : ' - the rest is billed' ?><?php } else { ?>Covered by <?= escapeHtml($prepaid_contract['contract_name']) ?> - no time to bill<?php } ?></a><?php } else { ?><span title="Its prepaid hours were put back - it is billed as usual">Prepaid hours put back</span>
                                                <?php if (empty($invoice_id) && lookupUserPermission("module_sales") >= 2) { ?>
                                                    <form action="post.php" method="post" class="d-inline">
                                                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                                        <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
                                                        <button type="submit" name="draw_contract_hours" value="1" class="btn btn-link btn-sm p-0 ms-1 align-baseline" title="Draw its time from the prepaid hours after all">Draw it</button>
                                                    </form>
                                                <?php } ?>
                                            <?php } ?>
                                        </span>
                                    <?php } ?>
                                </dd>
                            </div>

                        </dl>
                    </div>
                </div>

                <?php if ($show_tasks) {
                    /*
                     * Tasks - the job's steps, every one done before it can be resolved. Under Details, and kept small: the
                     * ones still to do (six, then Show more), a line to add one, and the done ones folded under their count.
                     * A task is ticked off from its circle and back from its check; its handle and menu show on hover. After
                     * adding one, the line is ready for the next (the script at the end, which also keeps Show more and the
                     * done ones open when the page is drawn again after a change).
                     */
                    $task_more_after = 6;
                    $task_line = function (array $task_row, bool $more) use ($task_approvals, $session_user_id, $can_edit_ticket, $can_change_tasks) {
                        $task_id = intval($task_row['task_id']);
                        $task_done_at = $task_row['task_completed_at'];
                        $task_done_when = $task_done_at ? escapeHtml(formatDateTime($task_done_at)) : '';

                        // Waiting for approval - and whether this agent can give it (the approvals came from the one query above)
                        $task_needs_approval = !$task_done_at && isset($task_approvals[$task_id]);
                        $approval_id = 0;
                        foreach ($task_needs_approval ? $task_approvals[$task_id] : [] as $approval) {
                            $for_me = $approval['approval_type'] === 'specific' && intval($approval['approval_required_user_id']) === intval($session_user_id);
                            $for_anyone_else = $approval['approval_type'] === 'any' && intval($approval['approval_created_by']) !== intval($session_user_id);
                            if ($approval['approval_status'] === 'pending' && $approval['approval_scope'] === 'internal' && ($for_me || $for_anyone_else)) {
                                $approval_id = intval($approval['approval_id']);
                            }
                        }
                        ?>
                        <li class="ticket-task<?= $task_done_at ? ' is-done' : '' ?><?= $more ? ' is-more' : '' ?>" data-task-id="<?= $task_id ?>">
                            <span class="ticket-task-check">
                                <?php if ($task_done_at && $can_change_tasks) { ?>
                                    <a href="post.php?undo_complete_task=<?= $task_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Done <?= $task_done_when ?> - click if it isn't" data-task-toggle>
                                        <i class="fas fa-fw fa-check-circle"></i>
                                    </a>
                                <?php } elseif ($task_done_at) { ?>
                                    <i class="fas fa-fw fa-check-circle" title="Done <?= $task_done_when ?>"></i>
                                <?php } elseif ($task_needs_approval) { ?>
                                    <i class="fas fa-fw fa-shield-alt text-warning" title="Waiting for approval"></i>
                                <?php } elseif ($can_edit_ticket) { ?>
                                    <a href="post.php?complete_task=<?= $task_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Mark it done" data-task-toggle>
                                        <i class="far fa-fw fa-circle"></i>
                                    </a>
                                <?php } else { ?>
                                    <i class="far fa-fw fa-circle"></i>
                                <?php } ?>
                            </span>
                            <span class="ticket-task-name">
                                <span class="ticket-task-text" title="<?= escapeHtml($task_row['task_name']) ?>"><?= escapeHtml($task_row['task_name']) ?></span>
                                <?php if ($task_needs_approval) { ?>
                                    <!-- Said in words - a bare shield did not tell anyone what was holding the task -->
                                    <span class="d-block small text-warning-emphasis">
                                        Waiting for approval
                                        <?php if ($approval_id && $can_edit_ticket) { ?>
                                            &middot; <a class="confirm-link" href="post.php?approve_ticket_task=<?= $task_id ?>&approval_id=<?= $approval_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" data-confirm-title="Approve this task?" data-confirm-button="Approve">Approve</a>
                                        <?php } ?>
                                    </span>
                                <?php } ?>
                            </span>
                            <?php if ($can_change_tasks) { ?>
                                <span class="ticket-task-tools">
                                    <?php if (!$task_done_at) { ?>
                                        <button type="button" class="btn btn-link ticket-task-grip" title="Drag to reorder" aria-label="Drag to reorder"><i class="fas fa-fw fa-grip-vertical"></i></button>
                                    <?php } ?>
                                    <span class="dropdown">
                                        <button class="btn btn-link" title="More" aria-label="More" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                        <span class="dropdown-menu dropdown-menu-end">
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_task_edit.php?id=<?= $task_id ?>">
                                                <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                            </a>
                                            <?php if (!$task_done_at) { ?>
                                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_task_approver_add.php?id=<?= $task_id ?>">
                                                    <i class="fas fa-fw fa-shield-alt text-secondary me-2"></i>Require Approval
                                                </a>
                                            <?php } ?>
                                            <span class="dropdown-divider d-block"></span>
                                            <a class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Delete this task?" href="post.php?delete_task=<?= $task_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                <i class="fas fa-fw fa-trash me-2"></i>Delete
                                            </a>
                                        </span>
                                    </span>
                                </span>
                            <?php } ?>
                        </li>
                        <?php
                    };
                    ?>
                    <div class="card mb-3 ticket-tasks" id="ticketTasks">
                        <?php if ($task_count) { ?>
                            <!-- No heading - how many are done says what the card is -->
                            <div class="ticket-tasks-head">
                                <span><strong><?= $completed_task_count ?></strong> of <?= $task_count ?> task<?= $task_count === 1 ? '' : 's' ?> done</span>
                                <?php if ($can_change_tasks) { ?>
                                    <span class="dropdown">
                                        <button class="btn btn-link" title="Every task" aria-label="Every task" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                        <span class="dropdown-menu dropdown-menu-end">
                                            <?php if ($tasks_to_do) { ?>
                                                <a class="dropdown-item" href="post.php?complete_all_tasks=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                    <i class="fas fa-fw fa-check-double text-secondary me-2"></i>Mark All Done
                                                </a>
                                            <?php } ?>
                                            <?php if ($tasks_done) { ?>
                                                <a class="dropdown-item" href="post.php?undo_complete_all_tasks=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                    <i class="far fa-fw fa-circle text-secondary me-2"></i>Mark All Not Done
                                                </a>
                                            <?php } ?>
                                        </span>
                                    </span>
                                <?php } ?>
                            </div>
                            <div class="progress ticket-tasks-progress" role="progressbar" aria-label="Tasks done" aria-valuenow="<?= $tasks_completed_percent ?>" aria-valuemin="0" aria-valuemax="100">
                                <div class="progress-bar <?= $tasks_block_resolve ? 'bg-primary' : 'bg-success' ?>" style="width: <?= $tasks_completed_percent ?>%"></div>
                            </div>
                        <?php } ?>

                        <?php if ($tasks_to_do) { ?>
                            <ul class="ticket-task-list" data-task-list>
                                <?php foreach ($tasks_to_do as $task_index => $task_row) {
                                    $task_line($task_row, $task_index >= $task_more_after);
                                } ?>
                            </ul>
                            <?php if (count($tasks_to_do) > $task_more_after) { ?>
                                <button type="button" class="btn btn-link ticket-tasks-more" data-tasks-more data-more-text="Show <?= count($tasks_to_do) - $task_more_after ?> more" data-less-text="Show fewer">Show <?= count($tasks_to_do) - $task_more_after ?> more</button>
                            <?php } ?>
                        <?php } ?>

                        <?php if ($can_change_tasks) { ?>
                            <form action="post.php" method="post" autocomplete="off" class="ticket-task-add" data-task-add>
                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
                                <input type="hidden" name="add_task" value="1">
                                <i class="fas fa-fw fa-plus" aria-hidden="true"></i>
                                <input type="text" class="form-control form-control-sm" name="name" placeholder="Add a task" aria-label="Add a task - press Enter" required maxlength="255">
                                <button type="submit" class="btn btn-sm btn-primary" title="Add it" aria-label="Add it"><i class="fas fa-fw fa-arrow-up"></i></button>
                            </form>
                        <?php } ?>

                        <?php if ($tasks_done) { ?>
                            <details class="ticket-tasks-done" data-tasks-done>
                                <summary><i class="fas fa-fw fa-chevron-right" aria-hidden="true"></i><?= $completed_task_count ?> done</summary>
                                <ul class="ticket-task-list">
                                    <?php foreach ($tasks_done as $task_row) {
                                        $task_line($task_row, false);
                                    } ?>
                                </ul>
                            </details>
                        <?php } ?>
                    </div>
                <?php } ?>

                <!-- Contact - who this is for and how to reach them, who else is copied in, and the site - where the work is -->
                <?php
                // Rendered even with no contact set, so there is somewhere to set one - and to copy people in
                $can_set_contact = $can_edit_ticket && !$ticket_is_resolved && $client_id;
                $ticket_has_site = $location_id && $location_name;
                if ($contact_id || $can_set_contact || $cc_count || $can_link || $ticket_has_site) { ?>
                    <!-- No heading - who it is says what the card is; another contact is picked from the button at the end of that line -->
                    <?php $contact_tools = $can_set_contact ? '<div class="ticket-side-tools">' . quickPick('contact', $ticket_id, (string) intval($contact_id), '<i class="fas fa-fw fa-exchange-alt"></i>', 'tool', 0, $client_id) . '</div>' : ''; ?>
                    <div class="card mb-3" data-ticket-contact>
                        <div class="card-body p-3">

                            <?php if (!$contact_id) { ?>
                                <div class="d-flex align-items-center gap-2">
                                    <div class="text-body-secondary small flex-grow-1"><i class="fas fa-fw fa-address-book me-2"></i>No contact on this ticket yet.</div>
                                    <?= $contact_tools ?>
                                </div>
                            <?php } else { ?>

                                <div class="d-flex align-items-center gap-2">
                                    <?= contactAvatar($contact_client_id, $contact_id, $contact_name, $contact_photo) ?>
                                    <div class="min-w-0 flex-grow-1">
                                        <a href="#" class="ajax-modal fw-bold text-break" data-modal-size="lg" data-modal-url="modals/contact/contact.php?id=<?= $contact_id ?>"><?= $contact_name ?></a>
                                        <?php if ($contact_title) { ?><div class="text-body-secondary small text-truncate"><?= $contact_title ?></div><?php } ?>
                                    </div>
                                    <?= $contact_tools ?>
                                </div>

                                <?php if (!empty($contact_phone)) { ?>
                                    <div class="mt-2">
                                        <i class="fas fa-fw fa-phone text-secondary me-2"></i><a href="tel:<?= escapeHtml(phoneDialNumber($ticket['contact_phone'], $ticket['contact_phone_country_code'])) ?>"><?= $contact_phone ?></a>
                                        <?php if ($contact_extension) { ?><span class="text-body-secondary small">ext. <?= $contact_extension ?></span><?php } ?>
                                    </div>
                                <?php } ?>

                                <?php if (!empty($contact_mobile)) { ?>
                                    <div class="mt-2">
                                        <i class="fas fa-fw fa-mobile-alt text-secondary me-2"></i><a href="tel:<?= escapeHtml(phoneDialNumber($ticket['contact_mobile'], $ticket['contact_mobile_country_code'])) ?>"><?= $contact_mobile ?></a>
                                    </div>
                                <?php } ?>

                                <?php if (!empty($contact_email)) { ?>
                                    <div class="mt-2 text-truncate">
                                        <i class="fas fa-fw fa-envelope text-secondary me-2"></i><a href="mailto:<?= $contact_email ?>" title="<?= $contact_email ?>"><?= $contact_email ?></a>
                                    </div>
                                <?php } ?>

                                <?php
                                // Their PIN, to check it's them on a call - dots until the eye is clicked, as a shared screen may be watched
                                $contact_pin_html = vendorSecretHtml($ticket['contact_pin'] ?? '');
                                if ($contact_pin_html !== '') { ?>
                                    <div class="mt-2" data-contact-pin>
                                        <i class="fas fa-fw fa-key text-secondary me-2" title="PIN - to check it's them on a call"></i><span class="small text-body-secondary me-1">PIN</span><?= $contact_pin_html ?>
                                    </div>
                                <?php } ?>

                            <?php } ?>

                            <?php if ($cc_count || $can_link) { ?>
                                <!-- CC - who else gets its emails, under the person they are for -->
                                <div class="ticket-cc<?= $contact_id || $can_set_contact ? ' mt-3 pt-3 border-top' : '' ?>" data-ticket-cc>
                                    <div class="d-flex align-items-center gap-2 mb-1">
                                        <span class="ticket-link-heading me-auto">CC</span>
                                        <?php if ($can_link) { ?>
                                            <?= linkPickerButton('ticket', $ticket_id, 'cc', 'Add CC', 'small text-nowrap', 'fas fa-plus me-1', 'Pick contacts or type email addresses - untick one to stop copying them in') ?>
                                        <?php } ?>
                                    </div>
                                    <?php if (!$cc_count) { ?>
                                        <div class="small text-body-secondary">Nobody else is copied in.</div>
                                    <?php } ?>
                                    <?php while ($cc_row = mysqli_fetch_assoc($sql_ticket_ccs)) {
                                        $cc_id = intval($cc_row['ticket_cc_id']);
                                        $cc_email_html = escapeHtml($cc_row['ticket_cc_email']);
                                        $cc_name_html = escapeHtml((string) ($cc_row['ticket_cc_name'] ?? ''));
                                        // Someone at the vendor - sent none of the client's emails, only the replies sent to them (functions/ticket_vendor.php)
                                        $cc_vendor = intval($cc_row['ticket_cc_vendor']) === 1;
                                        ?>
                                        <div class="ticket-cc-row d-flex align-items-center gap-2 mt-1"<?= $cc_vendor ? ' data-cc-vendor' : '' ?>>
                                            <i class="fas fa-fw <?= $cc_vendor ? 'fa-building' : 'fa-envelope' ?> text-secondary"<?= $cc_vendor ? ' title="At the vendor - gets only the replies you send them, and what they write back stays an internal note"' : '' ?>></i>
                                            <span class="text-truncate flex-grow-1" title="<?= $cc_email_html ?>"><?= $cc_name_html !== '' ? "$cc_name_html <span class=\"small text-body-secondary\">$cc_email_html</span>" : $cc_email_html ?><?= $cc_vendor ? ' <span class="badge rounded-pill bg-body-tertiary text-body border fw-normal">Vendor</span>' : '' ?></span>
                                            <?php if ($can_link) { ?>
                                                <?php if (ticketVendorCcsReady()) { ?>
                                                    <a class="ticket-cc-remove" href="post.php?vendor_ticket_cc=<?= $cc_id ?>&vendor=<?= $cc_vendor ? 0 : 1 ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                                        title="<?= $cc_vendor ? "Make $cc_email_html one of the client's CCs - they get the client's emails, and their replies count as the client's" : "Make $cc_email_html a CC at the vendor - they get only the replies you send them, and what they write back stays an internal note" ?>">
                                                        <i class="fas fa-fw <?= $cc_vendor ? 'fa-user' : 'fa-building' ?>"></i>
                                                    </a>
                                                <?php } ?>
                                                <?php if (!empty($config_smtp_provider) && !$cc_vendor) { ?>
                                                    <a class="ticket-cc-remove" href="post.php?email_ticket_cc=<?= $cc_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Email <?= $cc_email_html ?> a link to this ticket">
                                                        <i class="fas fa-fw fa-paper-plane"></i>
                                                    </a>
                                                <?php } ?>
                                                <a class="ticket-cc-remove confirm-link" data-confirm-title="Stop copying them in?" href="post.php?delete_ticket_cc=<?= $cc_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Stop copying <?= $cc_email_html ?> in">
                                                    <i class="fas fa-fw fa-times"></i>
                                                </a>
                                            <?php } ?>
                                        </div>
                                    <?php } ?>
                                    <?php if (!$vendor_id) { ?>
                                        <?= $vendor_wait_html ?>
                                    <?php } ?>
                                </div>
                            <?php } ?>

                            <!-- Site - where the work is: getting there and getting in -->
                            <?php if ($ticket_has_site) {
                                // Its country only when it isn't yours
                                $ticket_location_address = locationAddressText($ticket, ($ticket['location_country'] ?? '') !== ($session_company_country ?? ''));
                                $ticket_location_directions = locationDirectionsUrl($ticket);
                                $ticket_location_phone = contactPhoneLink($ticket['location_phone'], $ticket['location_phone_country_code'], $ticket['location_phone_extension']);
                                $ticket_location_notes = trim((string) $ticket['location_notes']); ?>
                                <div class="<?= $contact_id || $can_set_contact || $cc_count || $can_link ? 'mt-3 pt-3 border-top' : '' ?>" data-ticket-site>
                                    <div class="d-flex align-items-center gap-2">
                                        <a class="fw-semibold ajax-modal flex-grow-1 min-w-0" href="#" data-modal-size="lg" data-modal-url="modals/location/location.php?id=<?= $location_id ?>"><i class="fas fa-fw fa-map-marker-alt text-secondary me-1"></i><?= $location_name ?></a>
                                        <div class="ticket-side-tools">
                                            <?php if ($ticket_location_directions) { ?>
                                                <a class="btn btn-tool" href="<?= escapeHtml($ticket_location_directions) ?>" target="_blank" rel="noopener" title="Directions"><i class="fas fa-fw fa-directions"></i></a>
                                            <?php } ?>
                                            <?php if ($can_edit_ticket && !$ticket_is_closed) { ?>
                                                <?= quickPick('location', $ticket_id, (string) intval($location_id), '<i class="fas fa-fw fa-exchange-alt"></i>', 'tool', 0, $client_id) ?>
                                            <?php } ?>
                                        </div>
                                    </div>
                                    <?php if ($ticket_location_address !== '') { ?>
                                        <div class="small mt-1">
                                            <a class="text-reset" href="<?= escapeHtml(locationMapUrl($ticket)) ?>" target="_blank" rel="noopener" title="Open in maps"><?= escapeHtml($ticket_location_address) ?></a><button type="button" class="itflow-copy clipboardjs" title="Copy address" data-clipboard-text="<?= escapeHtml($ticket_location_address) ?>"><i class="far fa-copy"></i></button>
                                        </div>
                                    <?php } ?>
                                    <?php if ($ticket_location_phone) { ?>
                                        <div class="small mt-1"><i class="fas fa-fw fa-phone text-secondary me-1"></i><?= $ticket_location_phone ?></div>
                                    <?php } ?>
                                    <?php if ($ticket['location_hours']) { ?>
                                        <div class="small mt-1 text-body-secondary"><i class="fas fa-fw fa-clock me-1"></i><?= escapeHtml($ticket['location_hours']) ?></div>
                                    <?php } ?>
                                    <?php // The time there, when it isn't yours - and isn't the client header's already (functions/user_timezone.php)
                                    $ticket_location_zone = timezoneOfPlace($ticket['location_country'], $ticket['location_state']);
                                    if ($ticket_location_zone !== ($client_head_zone ?? '')) { ?>
                                        <?= timezoneClockHtml($ticket_location_zone) ?>
                                    <?php } ?>
                                    <?php if ($ticket_location_notes !== '') { ?>
                                        <div class="small mt-2 pt-2 border-top text-body-secondary itflow-ticket-site-notes" title="Access notes"><i class="fas fa-fw fa-door-open me-1"></i><?= nl2br(escapeHtml($ticket_location_notes)) ?></div>
                                    <?php } ?>
                                </div>
                            <?php } ?>

                        </div>
                    </div>
                <?php } ?>

                <!--
                    Linked - everything that helps with the ticket, a tab each: the assets it's
                    about and the services they run, the people it's about (not emailed), then its
                    client's documents, files and credentials (LINK_RELATIONS, functions/links.php) and Knowledge Base articles
                    (ticket_kb_articles, functions/ticket_link.php), and last other tickets - those
                    related to it, any client's, and others still open for the same contact or
                    asset. The first tab with something in it opens, or the one last open on this
                    ticket.
                -->
                <?php
                // Its assets and services are IT documentation - not shown while that is switched off (Admin > Settings > Modules)
                $ticket_itdoc = moduleOn('itdoc');
                $linked_tabs = [];
                $linked_rows = [];
                $linked_assets = [];
                $ticket_services = [];
                if ($client_id && $ticket_itdoc) {
                    // Its main asset first, then the others - all one list, each can be taken off
                    if ($asset_id) {
                        $linked_assets[] = ['id' => $asset_id, 'name' => $ticket['asset_name'], 'asset_type' => $ticket['asset_type'], 'asset_make' => $ticket['asset_make'], 'asset_model' => $ticket['asset_model']];
                    }
                    while ($additional_asset_row = mysqli_fetch_assoc($sql_additional_assets)) {
                        $linked_assets[] = ['id' => intval($additional_asset_row['asset_id']), 'name' => $additional_asset_row['asset_name'], 'asset_type' => $additional_asset_row['asset_type'],
                            'asset_make' => $additional_asset_row['asset_make'], 'asset_model' => $additional_asset_row['asset_model']];
                    }
                    // The services it is about - raised for them, or through its assets
                    $ticket_services = ticketServices($ticket_id);
                    $linked_tabs['asset'] = ['label' => 'Assets', 'icon' => 'fa-desktop', 'count' => count($linked_assets) + count($ticket_services)];
                }
                if ($client_id && ticketLinkedReady()) {
                    foreach (linkTypesFor('ticket') as $linked_type) {
                        $linked_rows[$linked_type] = linkedRecords('ticket', $ticket_id, $linked_type);
                        $linked_tabs[$linked_type] = $linked_type === 'contact'
                            ? ['label' => 'People', 'icon' => 'fa-users', 'count' => count($linked_rows[$linked_type]), 'title' => "The people it's about - not emailed"]
                            : ['label' => LINK_ENTITIES[$linked_type]['plural'], 'icon' => LINK_ENTITIES[$linked_type]['icon'], 'count' => count($linked_rows[$linked_type])];
                    }
                }
                if (ticketLinkedReady() && kbOn() && kbCan(1)) {
                    $linked_kb = ticketKbArticles($ticket_id);
                    $linked_tabs['kb'] = ['label' => 'Articles', 'icon' => 'fa-book', 'count' => count($linked_kb), 'title' => 'Knowledge Base articles'];
                }
                // Credentials last, after Articles
                if (isset($linked_tabs['credential'])) {
                    $credential_tab = $linked_tabs['credential'];
                    unset($linked_tabs['credential']);
                    $linked_tabs['credential'] = $credential_tab;
                }
                // Tickets once there are some - more are linked from the + (and the ticket's menu)
                if ($related || $related_hidden || $also_open) {
                    $linked_tabs['ticket'] = ['label' => 'Tickets', 'icon' => 'fa-life-ring', 'count' => count($related) + $related_hidden + count($also_open), 'title' => 'Related tickets, and others open for the same contact or asset'];
                }
                // Once it is closed nothing more can be linked - only the tabs with something in them
                if (!$can_link) {
                    $linked_tabs = array_filter($linked_tabs, function ($linked_tab) { return $linked_tab['count'] > 0; });
                }
                $linked_open = '';
                foreach ($linked_tabs as $linked_type => $linked_tab) {
                    if ($linked_tab['count']) {
                        $linked_open = $linked_type;
                        break;
                    }
                }
                $linked_open = $linked_open ?: (string) array_key_first($linked_tabs);
                $linked_empty = [
                    'asset' => 'No assets on this ticket - add the device or server it is about.',
                    'contact' => "No people linked - link who it's about, such as a new starter or everyone an outage hit. They aren't emailed.",
                    'document' => 'No documents linked - link the runbook or how-to that helps with it.',
                    'file' => 'No files linked - link a config backup, a diagram or a screenshot.',
                    'credential' => 'No credentials linked - link the logins the work needs.',
                    'kb' => 'No articles linked - link the Knowledge Base article it follows.',
                ];
                if ($linked_tabs) { ?>
                    <div class="card mb-3 ticket-linked" id="ticketLinked" data-ticket-id="<?= $ticket_id ?>">
                        <!-- No heading - its tabs are the top of it, and + at the end of them links something more -->
                        <div class="ticket-linked-tabs d-print-none" role="tablist" style="--linked-tabs: <?= count($linked_tabs) ?>">
                            <?php foreach ($linked_tabs as $linked_type => $linked_tab) { ?>
                                <button type="button" class="ticket-linked-tab<?= $linked_type === $linked_open ? ' active' : '' ?>" role="tab" aria-selected="<?= $linked_type === $linked_open ? 'true' : 'false' ?>"
                                    data-linked-tab="<?= $linked_type ?>" title="<?= escapeHtml($linked_tab['title'] ?? $linked_tab['label']) ?>">
                                    <i class="fas fa-fw <?= $linked_tab['icon'] ?>"></i>
                                    <span class="ticket-linked-tab-label"><?= $linked_tab['label'] ?></span>
                                    <?php if ($linked_tab['count']) { ?><span class="ticket-linked-tab-count"><?= $linked_tab['count'] ?></span><?php } ?>
                                </button>
                            <?php } ?>
                            <?php if ($can_link) { ?>
                                <div class="dropdown ticket-linked-plus">
                                    <button class="ticket-linked-tab w-100" type="button" data-bs-toggle="dropdown" title="Link something to this ticket">
                                        <i class="fas fa-fw fa-plus"></i>
                                        <span class="ticket-linked-tab-label">Link</span>
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-end">
                                        <?php if (isset($linked_tabs['asset'])) { ?>
                                            <?= linkPickerButton('ticket', $ticket_id, 'asset', $linked_assets ? 'Change Assets' : 'Add Assets', 'dropdown-item', 'fas fa-fw fa-desktop text-secondary me-2') ?>
                                            <?= linkPickerButton('ticket', $ticket_id, 'service', 'Link Services', 'dropdown-item', 'fas fa-fw fa-stream text-secondary me-2') ?>
                                        <?php } ?>
                                        <?php foreach (['contact', 'document', 'file', 'credential'] as $linked_type) {
                                            if (isset($linked_tabs[$linked_type]) && linkCanEdit('ticket', $linked_type)) { ?>
                                                <?= linkPickerButton('ticket', $ticket_id, $linked_type, 'Link ' . $linked_tabs[$linked_type]['label'], 'dropdown-item', 'fas fa-fw ' . $linked_tabs[$linked_type]['icon'] . ' text-secondary me-2') ?>
                                            <?php }
                                        } ?>
                                        <?php if (isset($linked_tabs['kb'])) { ?>
                                            <?= linkPickerButton('ticket', $ticket_id, 'kb', 'Link Articles', 'dropdown-item', 'fas fa-fw fa-book text-secondary me-2') ?>
                                        <?php } ?>
                                        <?php if (ticketLinksReady()) { ?>
                                            <?= linkPickerButton('ticket', $ticket_id, 'ticket', 'Link Tickets', 'dropdown-item', 'fas fa-fw fa-life-ring text-secondary me-2') ?>
                                        <?php } ?>
                                        <?php if ($client_id) { ?>
                                            <div class="dropdown-divider"></div>
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/ticket/ticket_edit.php?id=<?= $ticket_id ?>&tab=related">
                                                <i class="fas fa-fw fa-building text-secondary me-2"></i><?= $vendor_id ? 'Change Vendor' : 'Add Vendor' ?>
                                            </a>
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/ticket/ticket_edit.php?id=<?= $ticket_id ?>&tab=related">
                                                <i class="fas fa-fw fa-project-diagram text-secondary me-2"></i><?= $project_id ? 'Change Project' : 'Add to a Project' ?>
                                            </a>
                                        <?php } ?>
                                    </div>
                                </div>
                            <?php } ?>
                        </div>

                        <div class="card-body ticket-linked-body">
                            <?php foreach ($linked_tabs as $linked_type => $linked_tab) {
                                if ($linked_type === 'ticket') { ?>
                                    <div class="ticket-linked-pane" data-linked-pane="ticket" role="tabpanel"<?= $linked_open === 'ticket' ? '' : ' hidden' ?>>
                                        <?php if ($related || $related_hidden) { ?>
                                            <div class="d-flex align-items-center gap-2 mb-1">
                                                <span class="ticket-link-heading me-auto">Related <span class="fw-normal">&middot; <?= count($related) + $related_hidden ?></span></span>
                                                <?php if ($can_edit_ticket && count($related_open_ids) > 1) { ?>
                                                    <div class="dropdown">
                                                        <button class="btn btn-tool" type="button" data-bs-toggle="dropdown" title="To them all"><i class="fas fa-ellipsis-v"></i></button>
                                                        <div class="dropdown-menu dropdown-menu-end">
                                                            <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/ticket/ticket_bulk_reply.php?<?= $related_open_query ?>">
                                                                <i class="fas fa-fw fa-paper-plane text-secondary me-2"></i>Reply to All <?= count($related_open_ids) ?> Open
                                                            </a>
                                                            <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/ticket/ticket_bulk_resolve.php?<?= $related_open_query ?>">
                                                                <i class="fas fa-fw fa-check text-secondary me-2"></i>Resolve All <?= count($related_open_ids) ?> Open
                                                            </a>
                                                        </div>
                                                    </div>
                                                <?php } ?>
                                            </div>
                                            <ul class="list-unstyled mb-0 ticket-linked-tickets" data-related-tickets>
                                                <?php foreach ($related as $other) {
                                                    $other_id = intval($other['ticket_id']); ?>
                                                    <li>
                                                        <div class="d-flex align-items-start gap-2">
                                                            <div class="text-truncate flex-grow-1"><?= ticketLink($other) ?></div>
                                                            <?php if ($can_edit_ticket && (!intval($other['ticket_client_id']) || hasClientAccess($other['ticket_client_id']))) { ?>
                                                                <a class="itflow-link-remove confirm-link" data-confirm-title="Unlink this ticket?" href="post.php?unlink_ticket=<?= $other_id ?>&amp;csrf_token=<?= $_SESSION['csrf_token'] ?>" title="No longer related"><i class="fas fa-unlink"></i></a>
                                                            <?php } ?>
                                                        </div>
                                                        <div class="d-flex align-items-center gap-2 mt-1 small text-body-secondary">
                                                            <?= ticketStatusHtml($other['ticket_status_name'], $other['ticket_status_color'], 'detail') ?>
                                                            <span class="text-truncate"><?= escapeHtml(ticketClientLabel($other)) ?></span>
                                                            <span class="ms-auto text-nowrap"><?= $other['user_name'] !== null ? escapeHtml($other['user_name']) : 'Unassigned' ?></span>
                                                        </div>
                                                    </li>
                                                <?php } ?>
                                                <?php if ($related_hidden) { ?>
                                                    <li class="small text-body-secondary">
                                                        <i class="fas fa-fw fa-lock me-1"></i><?= $related_hidden ?> more for <?= $related_hidden === 1 ? 'a client' : 'clients' ?> you can't open
                                                    </li>
                                                <?php } ?>
                                            </ul>
                                        <?php } ?>
                                        <?php if ($also_open) { ?>
                                            <div class="ticket-link-heading mb-1<?= $related || $related_hidden ? ' mt-3' : '' ?>">Also open <span class="fw-normal">&middot; same contact or asset</span></div>
                                            <ul class="list-unstyled mb-0 ticket-linked-tickets" data-also-open>
                                                <?php foreach ($also_open as $other) { ?>
                                                    <li>
                                                        <div class="text-truncate"><?= ticketLink($other) ?></div>
                                                        <div class="d-flex align-items-center gap-2 mt-1 small text-body-secondary">
                                                            <?= ticketStatusHtml($other['ticket_status_name'], $other['ticket_status_color'], 'detail') ?>
                                                            <span>Same <?= implode(' and ', $other['shares']) ?></span>
                                                            <span class="ms-auto text-nowrap" title="<?= formatDateTime($other['ticket_created_at']) ?>"><?= timeAgo($other['ticket_created_at']) ?></span>
                                                        </div>
                                                    </li>
                                                <?php } ?>
                                            </ul>
                                        <?php } ?>
                                        <?php if ($can_link && ticketLinksReady()) { ?>
                                            <div class="ticket-linked-add">
                                                <?= linkPickerButton('ticket', $ticket_id, 'ticket', 'Link Tickets', 'btn btn-link p-0', 'fas fa-fw fa-plus me-1') ?>
                                            </div>
                                        <?php } ?>
                                    </div>
                                    <?php continue;
                                }
                                $linked_can_edit = $can_link && ($linked_type === 'asset' || $linked_type === 'kb' || linkCanEdit('ticket', $linked_type));
                                ?>
                                <div class="ticket-linked-pane" data-linked-pane="<?= $linked_type ?>" role="tabpanel"<?= $linked_type === $linked_open ? '' : ' hidden' ?>>
                                    <?php if (!$linked_tab['count']) { ?>
                                        <div class="small text-body-secondary mb-2"><?= $linked_empty[$linked_type] ?></div>
                                    <?php } ?>
                                    <ul class="list-unstyled itflow-links mb-0">
                                        <?php if ($linked_type === 'asset') {
                                            foreach ($linked_assets as $linked_asset) { ?>
                                                <li class="itflow-link-row">
                                                    <?= linkRowHtml('asset', $linked_asset, $client_id) ?>
                                                    <?php if ($linked_can_edit) { ?>
                                                        <a class="itflow-link-remove confirm-link" data-confirm-title="Take this asset off the ticket?" href="post.php?remove_ticket_asset=<?= intval($linked_asset['id']) ?>&ticket_id=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Take off this ticket"><i class="fas fa-unlink"></i></a>
                                                    <?php } ?>
                                                </li>
                                            <?php }
                                            if ($ticket_services) { ?>
                                                <li class="ticket-link-heading mt-2 mb-1">Services</li>
                                                <?php foreach ($ticket_services as $ticket_service) {
                                                    $ticket_service_id = intval($ticket_service['service_id']); ?>
                                                    <li class="itflow-link-row">
                                                        <?= linkRowHtml('service', ['id' => $ticket_service_id, 'name' => $ticket_service['service_name'], 'service_client_id' => $client_id] + $ticket_service, $client_id) ?>
                                                        <?php if (!$ticket_service['linked']) { ?>
                                                            <span class="small text-body-secondary text-nowrap align-self-center" title="One of its assets is on this ticket">via asset</span>
                                                        <?php } elseif ($linked_can_edit) { ?>
                                                            <a class="itflow-link-remove confirm-link" data-confirm-title="Unlink this service?" href="post.php?unlink_service_ticket=<?= $ticket_id ?>&service_id=<?= $ticket_service_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Not about this service"><i class="fas fa-unlink"></i></a>
                                                        <?php } ?>
                                                    </li>
                                                <?php }
                                            }
                                        } elseif ($linked_type === 'kb') {
                                            $linked_kb_readable = kbClientReadableIds(array_column($linked_kb, 'kb_article_id'), $client_id);
                                            foreach ($linked_kb as $linked_article) {
                                                $linked_article_id = intval($linked_article['kb_article_id']);
                                                $linked_reach = kbReachFor($linked_article, isset($linked_kb_readable[$linked_article_id])); ?>
                                                <li class="itflow-link-row">
                                                    <?= kbArticleTile($linked_article, 'sm') ?>
                                                    <div class="min-w-0 flex-grow-1">
                                                        <div class="d-flex"><a class="ajax-modal text-truncate" href="#" data-modal-size="lg" data-modal-url="modals/kb/kb_article_view.php?id=<?= $linked_article_id ?>"><?= escapeHtml($linked_article['kb_article_title']) ?></a></div>
                                                        <div class="small text-body-secondary text-truncate"><i class="fas fa-fw <?= $linked_reach['icon'] ?> me-1"></i><?= empty($linked_article['kb_article_published_at']) ? 'Draft' : $linked_reach['text'] ?></div>
                                                    </div>
                                                    <?php if ($linked_can_edit) { ?>
                                                        <a class="itflow-link-remove confirm-link" data-confirm-title="Unlink this article?" href="post.php?unlink_ticket_kb_article=<?= $linked_article_id ?>&ticket_id=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Unlink article"><i class="fas fa-unlink"></i></a>
                                                    <?php } ?>
                                                </li>
                                            <?php }
                                        } else {
                                            foreach ($linked_rows[$linked_type] as $linked_row) { ?>
                                                <li class="itflow-link-row">
                                                    <?= linkRowHtml($linked_type, $linked_row, $client_id) ?>
                                                    <?php if ($linked_can_edit) { ?>
                                                        <a class="itflow-link-remove confirm-link" data-confirm-title="Unlink this <?= LINK_ENTITIES[$linked_type]['label'] ?>?" href="post.php?unlink_item&amp;from=ticket&amp;id=<?= $ticket_id ?>&amp;to=<?= $linked_type ?>&amp;other=<?= intval($linked_row['id']) ?>&amp;csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Unlink <?= LINK_ENTITIES[$linked_type]['label'] ?>"><i class="fas fa-unlink"></i></a>
                                                    <?php } ?>
                                                </li>
                                            <?php }
                                        } ?>
                                    </ul>
                                    <?php if ($linked_can_edit) { ?>
                                        <div class="ticket-linked-add">
                                            <?php if ($linked_type === 'asset') { ?>
                                                <?= linkPickerButton('ticket', $ticket_id, 'asset', $linked_assets ? 'Change Assets' : 'Add Assets', 'btn btn-link p-0', 'fas fa-fw fa-desktop me-1') ?>
                                                <?= linkPickerButton('ticket', $ticket_id, 'service', 'Link Services', 'btn btn-link p-0', 'fas fa-fw fa-stream me-1') ?>
                                            <?php } else { ?>
                                                <?= linkPickerButton('ticket', $ticket_id, $linked_type, 'Link ' . $linked_tab['label'], 'btn btn-link p-0', 'fas fa-fw fa-plus me-1') ?>
                                            <?php } ?>
                                        </div>
                                    <?php } ?>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                <?php } ?>

                <?php if ($vendor_id) {
                    // A case with a vendor - everything for the call to them: the line, their reference, and what they will ask for
                    $vendor_phone_link = contactPhoneLink($ticket['vendor_phone'], $ticket['vendor_phone_country_code'], $ticket['vendor_extension']);
                    $vendor_account = escapeHtml($ticket['vendor_account_number']);
                    $vendor_pin = vendorSecretHtml($ticket['vendor_code']);
                    $vendor_website_url = vendorWebsiteUrl($ticket['vendor_website']);
                    $vendor_when = escapeHtml(implode(' · ', array_filter([$ticket['vendor_hours'], $ticket['vendor_sla']])));
                    $vendor_status_url = vendorWebsiteUrl($ticket['vendor_status_page']);
                    ?>
                    <div class="card mb-3" data-ticket-vendor>
                        <div class="card-body p-3">
                            <div class="d-flex align-items-center gap-2 mb-1">
                                <span class="ticket-link-heading flex-grow-1">Vendor</span>
                                <?php if ($can_link) { ?>
                                    <div class="ticket-side-tools">
                                        <?= quickPick('vendor', $ticket_id, (string) intval($vendor_id), '<i class="fas fa-fw fa-exchange-alt"></i>', 'tool', 0, $client_id) ?>
                                    </div>
                                <?php } ?>
                            </div>
                            <div class="d-flex min-w-0 fw-semibold">
                                <?= vendorLink($vendor_id, $ticket['vendor_name'], ['archived' => !empty($ticket['vendor_archived_at'])]) ?>
                            </div>
                            <?php if ($ticket_vendor_ticket_number || $can_link) { ?>
                                <!-- Their ticket number - labelled, as a bare reference beside a tag icon read as nothing in particular. A click on
                                     the pencil changes it in place -->
                                <div class="mt-2" data-vendor-number-row>
                                    <div class="d-flex align-items-center min-w-0">
                                        <i class="fas fa-fw fa-hashtag text-secondary me-2"></i>
                                        <?php if ($ticket_vendor_ticket_number) { ?>
                                            <span class="text-body-secondary me-1">Their ticket</span><span class="font-monospace text-truncate"><?= $ticket_vendor_ticket_number ?></span><button type="button" class="itflow-copy clipboardjs" title="Copy their ticket number" data-clipboard-text="<?= $ticket_vendor_ticket_number ?>"><i class="far fa-copy"></i></button>
                                            <?php if ($can_link) { ?><button type="button" class="itflow-copy" data-vendor-number-edit title="Change their ticket number"><i class="fas fa-pen"></i></button><?php } ?>
                                        <?php } else { ?>
                                            <a href="#" class="small" data-vendor-number-edit>Add Their Ticket Number</a>
                                        <?php } ?>
                                    </div>
                                    <?php if ($can_link) { ?>
                                        <form action="post.php" method="post" class="mt-1" data-vendor-number-form hidden>
                                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                            <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
                                            <div class="input-group input-group-sm">
                                                <input type="text" class="form-control font-monospace" name="vendor_ticket_number" value="<?= $ticket_vendor_ticket_number ?>" maxlength="255" placeholder="Their case number" aria-label="Their ticket number">
                                                <button type="submit" name="set_ticket_vendor_number" class="btn btn-primary" title="Save"><i class="fas fa-check"></i></button>
                                                <button type="button" class="btn btn-light border" data-vendor-number-cancel title="Keep it as it was (Esc)"><i class="fas fa-times"></i></button>
                                            </div>
                                        </form>
                                    <?php } ?>
                                </div>
                            <?php } ?>
                            <?php if ($vendor_wait_html) { ?>
                                <?= $vendor_wait_html ?>
                            <?php } elseif ($can_edit_ticket && $ticket_is_open && ticketVendorWaitReady()) { ?>
                                <!-- A case opened with them by phone or in their portal - waited on all the same -->
                                <div class="mt-1"><i class="fas fa-fw fa-hourglass-start text-secondary me-2"></i><a class="small" href="post.php?vendor_wait=<?= $ticket_id ?>&wait=1&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="You called them or opened a case in their portal - whoever has the ticket is told if they haven't answered in <?= escapeHtml(formatSlaMinutes(ticketVendorWaitMinutes(getFieldById('vendors', $vendor_id, 'vendor_sla')))) ?>">Start Waiting on Them</a></div>
                            <?php } ?>
                            <?php if ($vendor_phone_link) { ?>
                                <div class="mt-1"><i class="fas fa-fw fa-phone text-secondary me-2"></i><?= $vendor_phone_link ?></div>
                            <?php } ?>
                            <?php if ($vendor_when) { ?>
                                <div class="mt-1 small text-body-secondary text-truncate" title="<?= $vendor_when ?>"><i class="fas fa-fw fa-clock text-secondary me-2"></i><?= $vendor_when ?></div>
                            <?php } ?>
                            <?php if ($vendor_account || $vendor_pin) { ?>
                                <div class="mt-1 small" title="What they will ask for">
                                    <i class="fas fa-fw fa-fingerprint text-secondary me-2"></i><?php if ($vendor_account) { ?><span class="font-monospace"><?= $vendor_account ?></span><button type="button" class="itflow-copy clipboardjs" title="Copy account number" data-clipboard-text="<?= $vendor_account ?>"><i class="far fa-copy"></i></button><?php } ?>
                                    <?php if ($vendor_pin) { ?><span class="text-body-secondary ms-1">PIN</span> <?= $vendor_pin ?><?php } ?>
                                </div>
                            <?php } ?>
                            <?php if ($vendor_email) { ?>
                                <div class="mt-1 text-truncate"><i class="fas fa-fw fa-envelope text-secondary me-2"></i><a href="mailto:<?= $vendor_email ?>" title="<?= $vendor_email ?>"><?= $vendor_email ?></a></div>
                            <?php } ?>
                            <?php if ($vendor_website_url) { ?>
                                <div class="mt-1 text-truncate"><i class="fas fa-fw fa-globe text-secondary me-2"></i><a href="<?= escapeHtml($vendor_website_url) ?>" target="_blank" rel="noopener noreferrer" title="<?= $vendor_website ?>"><?= escapeHtml(vendorWebsiteLabel($ticket['vendor_website'])) ?></a></div>
                            <?php } ?>
                            <?php if ($vendor_status_url) { ?>
                                <!-- Whether it is them - their outages -->
                                <div class="mt-1 text-truncate"><i class="fas fa-fw fa-heartbeat text-secondary me-2"></i><a href="<?= escapeHtml($vendor_status_url) ?>" target="_blank" rel="noopener noreferrer" title="Their status page - <?= escapeHtml(vendorWebsiteLabel($ticket['vendor_status_page'])) ?>">Status page</a></div>
                            <?php } ?>
                        </div>
                    </div>
                <?php } ?>

            </div> <!-- End ticket-layout-side -->

        </div> <!-- End ticket-layout -->

        <?php if ($can_edit_ticket && $ticket_is_open) { ?>
            <!-- On a phone - a note or a reply from the bottom of the screen, wherever it is scrolled to -->
            <nav class="ticket-phone-bar d-lg-none d-print-none" aria-label="Reply">
                <button type="button" class="ticket-phone-bar-btn" data-phone-reply="0" data-tone="internal"><i class="fas fa-lock"></i><span>Note</span></button>
                <button type="button" class="ticket-phone-bar-btn" data-phone-reply="<?= $can_email_reply ? '2' : '1' ?>" data-tone="<?= $can_email_reply ? 'email' : 'note' ?>"><i class="fas fa-<?= $can_email_reply ? 'paper-plane' : 'eye' ?>"></i><span><?= $can_email_reply ? 'Email' : 'Public note' ?></span></button>
                <button type="button" class="ticket-phone-bar-btn" data-phone-tasks<?= $show_tasks ? '' : ' hidden' ?>><i class="fas fa-tasks"></i><span>Tasks</span></button>
                <button type="button" class="ticket-phone-bar-btn" data-phone-top><i class="fas fa-arrow-up"></i><span>Top</span></button>
            </nav>
        <?php } ?>

        <!-- Keyboard shortcuts - ? opens it, and so does the ticket's menu (the script at the end) -->
        <div class="modal fade" id="ticketShortcuts" tabindex="-1" aria-labelledby="ticketShortcutsTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header bg-dark">
                        <h5 class="modal-title" id="ticketShortcutsTitle"><i class="fas fa-fw fa-keyboard me-2"></i>Keyboard Shortcuts</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-body-secondary">On this page, while you aren't typing in a box.</p>
                        <dl class="ticket-shortcuts mb-0">
                            <?php if ($can_edit_ticket && $ticket_is_open) { ?>
                                <dt><kbd>R</kbd></dt><dd>Reply - an email reply, or a public note when it can't be emailed</dd>
                                <dt><kbd>N</kbd></dt><dd>Internal note</dd>
                                <dt><kbd>P</kbd></dt><dd>Public note</dd>
                                <dt><kbd>Ctrl</kbd> <kbd>Enter</kbd></dt><dd>Send the reply, from the reply box (<kbd>&#8984;</kbd> <kbd>Enter</kbd> on a Mac)</dd>
                            <?php } ?>
                            <?php if ($can_change_fields) { ?>
                                <dt><kbd>E</kbd></dt><dd>Edit the ticket</dd>
                            <?php } ?>
                            <?php if ($can_change_fields && $ticket_is_open && intval($ticket['ticket_assigned_to']) !== intval($session_user_id)) { ?>
                                <dt><kbd>M</kbd></dt><dd>Assign it to me</dd>
                            <?php } ?>
                            <?php if ($ticket_status_options) { ?>
                                <dt><kbd>S</kbd></dt><dd>Change the status</dd>
                            <?php } ?>
                            <?php if ($can_link) { ?>
                                <dt><kbd>C</kbd></dt><dd>Copy someone in (CC)</dd>
                            <?php } ?>
                            <dt><kbd>J</kbd> / <kbd>K</kbd></dt><dd>Next / previous reply</dd>
                            <dt><kbd>A</kbd></dt><dd>The whole conversation</dd>
                            <?php if ($show_tasks) { ?>
                                <dt><kbd>T</kbd></dt><dd>Tasks<?= $can_change_tasks ? ' - and add one' : '' ?></dd>
                            <?php } ?>
                            <dt><kbd>H</kbd></dt><dd>History</dd>
                            <dt><kbd>?</kbd></dt><dd>This list</dd>
                        </dl>
                    </div>
                </div>
            </div>
        </div>

        <!-- What prints - the work order, in place of the page (functions/print_sheet.php) -->
        <?= ticketWorkOrderHtml($ticket, $purifier, $replies_all ? $ticket_reply_rows : mysqli_fetch_all(mysqli_query($mysqli, "$reply_select_sql AND ticket_reply_type != 'Internal'"), MYSQLI_ASSOC)) ?>

        <?php if ($ticket_has_pictures) {
            // Its pictures one at a time, full size (agent/js/ticket_attachment_preview.js)
            require_once "includes/ticket_attachment_preview.php"; ?>
            <script src="<?= staticFileUrl('/agent/js/ticket_attachment_preview.js') ?>"></script>
        <?php } ?>

    <?php
    }
}

require_once "../includes/footer.php";

?>

<script src="<?= staticFileUrl('/js/show_modals.js') ?>"></script>

<?php
// The timer drives the Time worked fields in the reply form, so it only loads where that form is.
// It used to load on resolved tickets and for read-only agents too, find no fields, and throw.
if (!empty($can_edit_ticket) && !empty($ticket_is_open)) { ?>
    <!-- create js variable related to ticket timer setting -->
    <script type="text/javascript">
        var ticketAutoStart = <?= json_encode($config_ticket_timer_autostart) ?>;
    </script>
    <?= quickTicketTimerScript($ticket_id) // Raised with Quick ticket - its timer runs from when the window said (functions/quick_ticket.php) ?>

    <!-- Ticket Time Tracking JS -->
    <script src="<?= staticFileUrl('/agent/js/ticket_time_tracking.js') ?>"></script>
    <?php if (ticketWorkTimesReady()) { ?>
        <!-- When the time was worked, kept in step with the timer -->
        <script src="<?= staticFileUrl('/agent/js/ticket_work_times.js') ?>"></script>
    <?php } ?>
    <!-- Drafts, dropped files, quick time and the no-time check -->
    <script src="<?= staticFileUrl('/agent/js/ticket_reply_extras.js') ?>"></script>
<?php } ?>

<?php
// Only with a ticket on the page - for one that's gone or not theirs ("That ticket is gone") it found no ticket and threw.
if (isset($ticket_is_open) && empty($ticket_closed_at)) { ?>
    <!-- Ticket collision detect JS (jQuery is called in footer, so collision detection script MUST be below it) -->
    <script src="<?= staticFileUrl('/agent/js/ticket_collision_detection.js') ?>"></script>
<?php } ?>

<script src="<?= staticFileUrl('/js/pretty_content.js') ?>"></script>

<script src="<?= staticFileUrl('/libs/SortableJS/Sortable.min.js') ?>"></script>
<script>
(function () {
    // Task reordering, the ones still to do by their handles - again on the list drawn in place after a change. The done ones keep their order after them
    function initTaskSort() {
        const taskList = document.querySelector('#ticketTasks [data-task-list]');
        if (!taskList || taskList.dataset.sortable || !taskList.querySelector('.ticket-task-grip')) {
            return;
        }
        taskList.dataset.sortable = '1';
        new Sortable(taskList, {
            handle: '.ticket-task-grip',
            animation: 150,
            onEnd: function () {
                const rows = document.querySelectorAll('#ticketTasks [data-task-id]');
                const positions = Array.from(rows).map((row, index) => ({
                    id: row.dataset.taskId,
                    order: index
                }));

                itflowPostForm('ajax.php', {
                    update_ticket_tasks_order: true,
                    csrf_token: '<?= $_SESSION['csrf_token'] ?>',
                    ticket_id: <?= $ticket_id ?>,
                    positions: positions
                });
            }
        });
    }
    initTaskSort();
    document.addEventListener('ticket:refreshed', initTaskSort);

    // Reply composer - the type buttons above are the entry point. The composer stays
    // collapsed until one is picked, so the conversation is not pushed down the page and
    // a public reply is never the default.
    const replyComposer = document.getElementById('replyComposer');
    if (replyComposer) {
        const replyComposerCollapse = bootstrap.Collapse.getOrCreateInstance(replyComposer, { toggle: false });
        // The type tiles - asked for each time, as they follow the ticket while none is picked (agent/js/ticket_live.js)
        const replyTypes = () => replyComposer.closest('form').querySelectorAll('input[name="public_reply_type"]');

        // Who will see it and what the button does, for whichever type is picked
        const replyAudience = document.getElementById('replyAudience');
        const replySubmitLabel = document.getElementById('replySubmitLabel');
        const replySubmitLabels = { '0': 'Add Note', '1': 'Post Note', '2': 'Send Email', '3': 'Send Text' };

        // A text reply's length, and how many texts it goes as (SMS_TEXT_LIMIT in functions/sms.php)
        const smsCount = document.querySelector('[data-sms-count]');
        function countSms() {
            if (!smsCount) {
                return;
            }
            const editor = window.tinymce ? tinymce.get('ticket_reply') : null;
            const text = (editor ? editor.getContent({ format: 'text' }) : (document.getElementById('ticket_reply') || {}).value || '').trim();
            const parts = text.length ? Math.ceil(text.length / <?= SMS_TEXT_LIMIT ?>) : 0;
            smsCount.textContent = text.length ? text.length + ' characters' + (parts > 1 ? ', as ' + parts + ' texts' : '') : '';
        }
        if (smsCount) {
            const hookSmsCount = function () {
                const editor = window.tinymce ? tinymce.get('ticket_reply') : null;
                if (editor) {
                    editor.on('input change keyup SetContent', countSms);
                } else {
                    const textarea = document.getElementById('ticket_reply');
                    if (textarea) textarea.addEventListener('input', countSms);
                }
            };
            if (window.tinymce && tinymce.get('ticket_reply')) {
                hookSmsCount();
            } else {
                window.addEventListener('load', hookSmsCount);
            }
        }

        // The composer wears the type's colour - its edge and its Send button (ticket.css)
        const replyComposerCard = document.getElementById('ticketComposer');
        function showReplyType(type) {
            if (replyComposerCard) {
                replyComposerCard.dataset.replyType = type || '';
            }
            if (replyAudience) {
                replyAudience.querySelectorAll('[data-audience]').forEach(line => {
                    line.hidden = line.dataset.audience !== type;
                });
            }
            if (replySubmitLabel) {
                replySubmitLabel.textContent = replySubmitLabels[type] || 'Send';
            }
            // The To line is for an email reply - and only then is it sent with the reply
            if (replyTo) {
                replyTo.hidden = type !== '2';
                replyTo.querySelector('[name="email_to_shown"]').disabled = type !== '2';
                replyToProblem.hidden = true;
            }
        }

        // What's wrong with the To line, if anything - nobody in it, or something that isn't an email address
        const replyTo = document.getElementById('replyTo');
        const replyToSelect = document.getElementById('replyToSelect');
        const replyToProblem = document.getElementById('replyToProblem');
        function replyToCheck() {
            if (!replyTo || replyTo.hidden) {
                return '';
            }
            const picked = Array.from(replyToSelect.selectedOptions).map(option => option.value.trim());
            const wrong = picked.filter(value => !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value));
            if (!picked.length) {
                return 'Put someone in To - or pick Public note to post it without an email.';
            }
            if (wrong.length) {
                return 'Not an email address: ' + wrong.join(', ') + ' - take it out of To, or type the whole address.';
            }
            return '';
        }
        if (replyToSelect) {
            replyToSelect.addEventListener('change', function () {
                if (!replyToProblem.hidden) {
                    const problem = replyToCheck();
                    replyToProblem.textContent = problem;
                    replyToProblem.hidden = problem === '';
                }
            });
        }

        // The type picked last on this ticket, in this browser - for coming back to it while its timer runs
        const replyTicketId = <?= intval($ticket_id) ?>;
        const replyTypeKey = 'ticket-reply-type-' + replyTicketId;
        function rememberReplyType(type) {
            try {
                if (type === null) {
                    localStorage.removeItem(replyTypeKey);
                } else {
                    localStorage.setItem(replyTypeKey, type);
                }
            } catch (e) {}
        }

        // Only ever opens. Switching Internal -> Public mid-draft must not throw the draft away.
        replyComposer.closest('form').addEventListener('change', function (e) {
            const radio = e.target;
            if (radio.name !== 'public_reply_type') {
                return;
            }
            showReplyType(radio.value);
            rememberReplyType(radio.value);
            replyComposerCollapse.show();
        });

        replyComposer.addEventListener('shown.bs.collapse', function () {
            // TinyMCE's autoresize plugin measured the editor while its container was
            // display:none, so it sized to nothing. Re-measure now the box is real.
            const editor = window.tinymce ? tinymce.get('ticket_reply') : null;

            if (editor) {
                editor.execCommand('mceAutoResize');
                editor.focus();
            } else {
                const textarea = document.getElementById('ticket_reply');
                if (textarea) textarea.focus();
            }
        });

        /*
         * Back on a ticket with a reply on the go - an unsent reply kept as a draft, or its timer running from before this
         * page (not one that only started now, with Start the timer on opening a ticket): the reply box is open, on the
         * type it was - the draft's, else the one picked last here - and an internal note when neither is known or that
         * type can't be used now. Opened as the page is drawn, without moving the page to it or taking the focus.
         */
        const replyFormEl = replyComposer.closest('form');
        let replyTimerRunning = false;
        let replyTypeRemembered = null;
        try {
            replyTimerRunning = !!localStorage.getItem(replyTicketId + '-startTime');
            replyTypeRemembered = localStorage.getItem(replyTypeKey);
        } catch (e) {}
        const replyDraftType = replyFormEl && replyFormEl.dataset.draftType !== undefined ? replyFormEl.dataset.draftType : null;
        const replyOpenOn = replyDraftType !== null ? replyDraftType : (replyTimerRunning ? (replyTypeRemembered || '0') : null);
        if (replyOpenOn !== null) {
            let radio = document.querySelector('input[name="public_reply_type"][value="' + CSS.escape(replyOpenOn) + '"]');
            if (!radio || radio.disabled) {
                radio = document.getElementById('public_reply_type_opt0');
            }
            if (radio) {
                radio.checked = true;
                showReplyType(radio.value);
                replyComposer.classList.add('show');
                replyComposer.dataset.openedOnReturn = replyDraftType !== null ? 'draft' : 'timer';
            }
        }

        function closeReply() {
            replyComposerCollapse.hide();
            replyTypes().forEach(radio => { radio.checked = false; });
            if (replyComposerCard) {
                replyComposerCard.dataset.replyType = '';
            }
            rememberReplyType(null);
        }
        const cancelReply = document.getElementById('cancelReply');
        if (cancelReply) {
            cancelReply.addEventListener('click', closeReply);
        }

        // Sent without the page loading again (agent/js/ticket_live.js) - the box emptied and shut, for the next reply
        replyComposer.closest('form').addEventListener('ticket:reply-sent', function () {
            const editor = window.tinymce ? tinymce.get('ticket_reply') : null;
            if (editor) {
                editor.setContent('');
                editor.undoManager.clear();
            }
            const textarea = document.getElementById('ticket_reply');
            if (textarea) {
                textarea.value = '';
            }
            closeReply();
            countSms();
            delete replyComposer.dataset.openedOnReturn;
            const draftNote = document.querySelector('[data-reply-draft-note]');
            if (draftNote) {
                draftNote.remove();
            }
        });

        // The status select is required and lives inside the collapse. A required control in a
        // display:none container blocks submission with nothing on screen to explain it, and the
        // form can still be submitted with Enter from a focused reply-type button, so refuse
        // outright while the composer is shut.
        const replyForm = replyComposer.closest('form');
        if (replyForm) {
            replyForm.addEventListener('submit', function (e) {
                if (!replyComposer.classList.contains('show')) {
                    e.preventDefault();
                    return;
                }
                const problem = replyToCheck();
                if (problem) {
                    e.preventDefault();
                    replyToProblem.textContent = problem;
                    replyToProblem.hidden = false;
                    replyTo.scrollIntoView({ block: 'nearest' });
                    return;
                }
                // On its way - the next visit starts from nothing picked, not this type
                rememberReplyType(null);
            });
        }
    }

    /*
     * The work tabs - All, Public and Internal show the conversation, all of it or one kind; Tasks, Trips and
     * History their own pane. Coming back to the same ticket - a reload, or the page again after something on
     * it was saved (a task added, ticked or deleted) - opens the tab it was on (sessionStorage - this tab of
     * the browser, this ticket); coming to it from anywhere else opens All. So does a link to a reply
     * (#reply-12, from a mention), so the reply is there to scroll to.
     */
    const ticketReturn = (function () {
        try {
            const nav = performance.getEntriesByType('navigation')[0];
            if (nav && nav.type === 'reload') {
                return true;
            }
            const from = new URL(document.referrer);
            return from.origin === location.origin && from.pathname === location.pathname
                && from.searchParams.get('ticket_id') === new URLSearchParams(location.search).get('ticket_id');
        } catch (e) {
            return false;
        }
    })();
    const threadEmptyText = { public: 'Nothing the client can see yet', internal: 'No internal notes yet' };
    const workKey = 'ticket-tab-<?= $ticket_id ?>';
    // Asked for each time - the tabs are drawn again in place after a change (agent/js/ticket_live.js)
    function showWorkTab(name, remember) {
        const workTabs = document.getElementById('ticketWorkTabs');
        const tab = workTabs ? workTabs.querySelector('[data-ticket-tab="' + name + '"]') : null;
        if (!tab) {
            return;
        }
        workTabs.querySelectorAll('[data-ticket-tab]').forEach(other => {
            other.classList.toggle('active', other === tab);
            other.setAttribute('aria-selected', other === tab ? 'true' : 'false');
        });
        const conversation = ['all', 'public', 'internal'].includes(name);
        document.querySelectorAll('[data-ticket-pane]').forEach(pane => {
            pane.hidden = pane.dataset.ticketPane !== (conversation ? 'conversation' : name);
        });
        if (conversation) {
            let shown = 0;
            document.querySelectorAll('[data-ticket-pane="conversation"] .ticket-msg').forEach(msg => {
                msg.hidden = name !== 'all' && msg.dataset.replyGroup !== name;
                shown += msg.hidden ? 0 : 1;
            });
            // The changes are on All only
            document.querySelectorAll('[data-ticket-pane="conversation"] .ticket-events').forEach(changes => {
                changes.hidden = name !== 'all';
            });
            const threadEmpty = document.querySelector('[data-thread-empty]');
            if (threadEmpty) {
                threadEmpty.hidden = name === 'all' || shown > 0;
                threadEmpty.querySelector('[data-thread-empty-text]').textContent = threadEmptyText[name] || '';
            }
        }
        if (remember) {
            try {
                sessionStorage.setItem(workKey, name);
            } catch (e) {}
        }
    }
    document.addEventListener('click', function (e) {
        const tab = e.target.closest('#ticketWorkTabs [data-ticket-tab]');
        if (tab) {
            showWorkTab(tab.dataset.ticketTab, true);
        }
    });
    let workStart = null;
    if (ticketReturn && !/^#reply-\d+$/.test(location.hash)) {
        try {
            workStart = sessionStorage.getItem(workKey);
        } catch (e) {}
    }
    // Sent to one of them - back from adding or changing a part, #parts
    const hashTab = location.hash.replace(/^#/, '');
    if (hashTab && document.querySelector('#ticketWorkTabs [data-ticket-tab="' + CSS.escape(hashTab) + '"]')) {
        workStart = hashTab;
    }
    if (workStart && workStart !== 'all') {
        showWorkTab(workStart, false);
    }

    // The Linked card's tabs - coming back to the same ticket opens the one it was on, as the work tabs do
    const linkedKey = 'ticket-linked-<?= $ticket_id ?>';
    function showLinkedTab(name, remember) {
        const linkedCard = document.getElementById('ticketLinked');
        const tab = linkedCard ? linkedCard.querySelector('[data-linked-tab="' + name + '"]') : null;
        if (!tab) {
            return;
        }
        linkedCard.querySelectorAll('[data-linked-tab]').forEach(other => {
            other.classList.toggle('active', other === tab);
            other.setAttribute('aria-selected', other === tab ? 'true' : 'false');
        });
        linkedCard.querySelectorAll('[data-linked-pane]').forEach(pane => {
            pane.hidden = pane.dataset.linkedPane !== name;
        });
        if (remember) {
            try {
                sessionStorage.setItem(linkedKey, name);
            } catch (e) {}
        }
    }
    document.addEventListener('click', function (e) {
        const tab = e.target.closest('#ticketLinked [data-linked-tab]');
        if (tab) {
            showLinkedTab(tab.dataset.linkedTab, true);
        }
    });
    try {
        const linkedStart = ticketReturn ? sessionStorage.getItem(linkedKey) : null;
        if (linkedStart) {
            showLinkedTab(linkedStart, false);
        }
    } catch (e) {}

    /*
     * The Tasks card - Show more for the rest of the ones still to do. Drawn again after a change, it keeps those and the
     * done ones open as they were, and after a task is added the line to add one is ready for the next.
     */
    document.addEventListener('click', function (e) {
        const more = e.target.closest('[data-tasks-more]');
        if (more) {
            const showing = document.getElementById('ticketTasks').classList.toggle('is-showing-more');
            more.textContent = showing ? more.dataset.lessText : more.dataset.moreText;
        }
    });
    let taskAddAgain = false;
    document.addEventListener('submit', function (e) {
        if (e.target.matches('[data-task-add]')) {
            taskAddAgain = true;
        }
    }, true);
    let tasksBefore = null;
    document.addEventListener('ticket:before-refresh', function () {
        const card = document.getElementById('ticketTasks');
        const doneList = card ? card.querySelector('[data-tasks-done]') : null;
        tasksBefore = card ? { more: card.classList.contains('is-showing-more'), done: !!(doneList && doneList.open) } : null;
    });
    document.addEventListener('ticket:refreshed', function () {
        const card = document.getElementById('ticketTasks');
        if (card && tasksBefore) {
            const more = card.querySelector('[data-tasks-more]');
            if (tasksBefore.more && more) {
                more.click();
            }
            const doneList = card.querySelector('[data-tasks-done]');
            if (doneList) {
                doneList.open = tasksBefore.done;
            }
        }
        const add = card ? card.querySelector('[data-task-add] input[name="name"]') : null;
        if (taskAddAgain && add) {
            add.focus({ preventScroll: true });
        }
        taskAddAgain = false;
    });
    // The Tasks card scrolled to - from Tasks on a phone's bar, and from T, which has the line to add one ready when there is one
    function showTasks(addOne) {
        const card = document.getElementById('ticketTasks');
        if (!card) {
            return false;
        }
        card.scrollIntoView({ block: 'center', behavior: 'smooth' });
        const add = card.querySelector('[data-task-add] input[name="name"]');
        if (addOne && add) {
            add.focus({ preventScroll: true });
        }
        return true;
    }

    // Drawn again in place - back on the tabs it was on
    let tabsBefore = null;
    document.addEventListener('ticket:before-refresh', function () {
        const work = document.querySelector('#ticketWorkTabs [data-ticket-tab].active');
        const linked = document.querySelector('#ticketLinked [data-linked-tab].active');
        tabsBefore = { work: work ? work.dataset.ticketTab : null, linked: linked ? linked.dataset.linkedTab : null };
    });
    document.addEventListener('ticket:refreshed', function (e) {
        // Sent to a tab by the change - #parts after a part is added - or the one it was on
        const sentTo = e.detail && e.detail.hash ? e.detail.hash.replace(/^#/, '') : '';
        if (sentTo && document.querySelector('#ticketWorkTabs [data-ticket-tab="' + CSS.escape(sentTo) + '"]')) {
            showWorkTab(sentTo, true);
        } else if (tabsBefore && tabsBefore.work) {
            showWorkTab(tabsBefore.work, false);
        }
        if (tabsBefore && tabsBefore.linked) {
            showLinkedTab(tabsBefore.linked, false);
        }
    });

    // A run of changes folded in the thread - the rest of it
    document.addEventListener('click', function (e) {
        const toggle = e.target.closest('[data-event-toggle]');
        if (toggle) {
            const more = toggle.nextElementSibling;
            if (more) {
                more.hidden = false;
            }
            toggle.remove();
        }
    });

    /*
     * Long messages fold. The email they replied to, quoted under a reply - Gmail's, Outlook's, Apple Mail's,
     * "On ... wrote:" - is put away behind a ••• button, as a mail program does; then a message still taller
     * than about a screenful shows its start, with Show more.
     */
    const quoteStarts = '.gmail_quote, .gmail_extra, blockquote[type="cite"], #divRplyFwdMsg, #appendonsend, .moz-cite-prefix, #mail-editor-reference-message-container, .yahoo_quoted';
    function foldQuotes() {
        document.querySelectorAll('.ticket-msg-body:not([data-quote-checked])').forEach(function (body) {
            body.dataset.quoteChecked = '1';
            let start = body.querySelector(quoteStarts);
            if (!start) {
                start = Array.from(body.querySelectorAll('p, div')).find(function (el) {
                    return el.children.length < 3 && /^\s*On .{6,200} wrote:\s*$/.test(el.textContent);
                }) || null;
            }
            // From the start of the quote to the end of the message - climbing to a child of the body itself
            while (start && start.parentElement !== body) {
                start = start.parentElement;
            }
            if (start && start !== body.firstElementChild) {
                const quoted = document.createElement('div');
                quoted.className = 'ticket-msg-quoted';
                quoted.hidden = true;
                while (start.nextSibling) {
                    quoted.appendChild(start.nextSibling);
                }
                quoted.insertBefore(start, quoted.firstChild);
                const toggle = document.createElement('button');
                toggle.type = 'button';
                toggle.className = 'ticket-msg-quote-toggle';
                toggle.title = 'Show the email it replied to';
                toggle.innerHTML = '<i class="fas fa-ellipsis-h"></i>';
                body.appendChild(toggle);
                body.appendChild(quoted);
            }
        });
    }
    function foldLongMessages() {
        document.querySelectorAll('.ticket-msg-body:not([data-fold-checked])').forEach(function (body) {
            if (!body.offsetParent) {
                return; // hidden in another tab - measured when it is shown
            }
            body.dataset.foldChecked = '1';
            if (body.scrollHeight <= 420) {
                return;
            }
            body.classList.add('is-folded');
            const more = document.createElement('button');
            more.type = 'button';
            more.className = 'btn btn-sm btn-light border ticket-msg-more';
            more.innerHTML = '<i class="fas fa-chevron-down me-1"></i>Show more';
            body.after(more);
        });
    }
    foldQuotes();
    foldLongMessages();
    window.addEventListener('load', foldLongMessages);
    document.addEventListener('ticket:refreshed', function () {
        foldQuotes();
        foldLongMessages();
    });
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-ticket-tab]')) {
            setTimeout(foldLongMessages, 0);
        }
        // The quoted email, and the rest of a long message
        const quoteToggle = e.target.closest('.ticket-msg-quote-toggle');
        if (quoteToggle && quoteToggle.nextElementSibling) {
            const quoted = quoteToggle.nextElementSibling;
            quoted.hidden = !quoted.hidden;
            quoteToggle.title = quoted.hidden ? 'Show the email it replied to' : 'Hide the email it replied to';
        }
        const more = e.target.closest('.ticket-msg-more');
        if (more && more.previousElementSibling) {
            const folded = more.previousElementSibling.classList.toggle('is-folded');
            more.innerHTML = folded ? '<i class="fas fa-chevron-down me-1"></i>Show more' : '<i class="fas fa-chevron-up me-1"></i>Show less';
        }
    });

    // The reply box - opened on a type, as picking it does
    const replyForm = document.getElementById('ticketReplyForm');
    function openReply(type) {
        let radio = document.querySelector('input[name="public_reply_type"][value="' + type + '"]');
        if (!radio || radio.disabled) {
            radio = type === '2' ? document.getElementById('public_reply_type_opt1') : null;
        }
        if (!radio) {
            return false;
        }
        if (!radio.checked) {
            radio.checked = true;
            radio.dispatchEvent(new Event('change', { bubbles: true }));
        } else {
            const composer = document.getElementById('replyComposer');
            if (composer) {
                bootstrap.Collapse.getOrCreateInstance(composer, { toggle: false }).show();
            }
        }
        const card = document.getElementById('ticketComposer');
        if (card) {
            card.scrollIntoView({ block: 'start', behavior: 'smooth' });
        }
        return true;
    }

    /*
     * Quote in Reply - what a message says, less the email it quoted, into the reply box as a quote under
     * who wrote it. A type picked already is kept; otherwise an internal note's is an internal note, and
     * anything else an email reply (a public note when it can't be emailed).
     */
    document.addEventListener('click', function (e) {
        const button = e.target.closest('[data-quote-reply]');
        if (!button || !replyForm) {
            return;
        }
        const msg = button.closest('.ticket-msg');
        const body = msg ? msg.querySelector('.ticket-msg-body') : null;
        if (!body) {
            return;
        }
        const copy = body.cloneNode(true);
        copy.querySelectorAll('.ticket-msg-quoted, .ticket-msg-quote-toggle, script').forEach(el => el.remove());
        const who = (msg.querySelector('.ticket-msg-name') || {}).textContent || '';
        const quote = '<blockquote><p><strong>' + who.trim().replace(/[<>&]/g, c => ({ '<': '&lt;', '>': '&gt;', '&': '&amp;' }[c])) + ' wrote:</strong></p>' + copy.innerHTML.trim() + '</blockquote><p></p>';
        const picked = replyForm.querySelector('input[name="public_reply_type"]:checked');
        openReply(picked ? picked.value : (msg.dataset.replyGroup === 'internal' ? '0' : '2'));
        const editor = window.tinymce ? tinymce.get('ticket_reply') : null;
        if (editor) {
            editor.focus();
            editor.selection.select(editor.getBody(), true);
            editor.selection.collapse(false);
            editor.insertContent(quote);
            editor.execCommand('mceAutoResize');
        } else {
            const textarea = document.getElementById('ticket_reply');
            if (textarea) {
                textarea.value += quote;
            }
        }
    });

    /*
     * Send and set the status - a status on Send's arrow sends it with that status. Send alone leaves the status as it
     * is, unless one was picked (a canned response can) - then the button says which, after its words. Sent, it goes
     * back to leaving it.
     */
    function sayReplyStatus() {
        const status = document.getElementById('ticket_reply_status');
        const said = document.querySelector('[data-send-status-label]');
        if (!status || !said) {
            return;
        }
        const item = status.value !== status.dataset.default ? document.querySelector('[data-send-status="' + status.value + '"]') : null;
        said.textContent = item ? ' - ' + item.dataset.sendStatusName : '';
    }
    document.addEventListener('click', function (e) {
        const item = e.target.closest('[data-send-status]');
        const status = document.getElementById('ticket_reply_status');
        if (!item || !status || !replyForm) {
            return;
        }
        status.value = item.dataset.sendStatus;
        sayReplyStatus();
        replyForm.requestSubmit(document.getElementById('ticket_add_reply'));
    });
    document.addEventListener('change', function (e) {
        if (e.target.id === 'ticket_reply_status') {
            sayReplyStatus();
        }
    });
    // A status kept with the draft
    sayReplyStatus();
    if (replyForm) {
        replyForm.addEventListener('ticket:reply-sent', function () {
            const status = document.getElementById('ticket_reply_status');
            if (status) {
                status.value = status.dataset.default || '';
                sayReplyStatus();
            }
        });
    }

    // Ctrl+Enter (Cmd+Enter on a Mac) in the reply box sends it
    // Ahead of the editor's own Enter, which would add a new line to the reply first
    function sendOnCtrlEnter(editor) {
        editor.on('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && replyForm) {
                e.preventDefault();
                replyForm.requestSubmit(document.getElementById('ticket_add_reply'));
            }
        }, true);
    }
    if (replyForm) {
        if (window.tinymce && tinymce.get('ticket_reply')) {
            sendOnCtrlEnter(tinymce.get('ticket_reply'));
        } else {
            window.addEventListener('load', function () {
                if (window.tinymce && tinymce.get('ticket_reply')) {
                    sendOnCtrlEnter(tinymce.get('ticket_reply'));
                }
            });
        }
    }

    // The subject, changed in place - a click (or Enter) on it opens the box, Esc puts it back. The header is drawn again
    // in place once it is saved, so the parts are asked for each time
    function subjectEditing(on) {
        const subjectRow = document.querySelector('[data-subject-row]');
        const subjectForm = document.querySelector('[data-subject-form]');
        if (!subjectRow || !subjectForm) {
            return;
        }
        const subjectInput = subjectForm.querySelector('input[name="subject"]');
        subjectRow.hidden = on;
        subjectForm.hidden = !on;
        if (on) {
            subjectInput.focus();
            subjectInput.select();
        } else {
            subjectInput.value = subjectInput.defaultValue;
        }
    }
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-subject-edit]')) {
            subjectEditing(true);
        } else if (e.target.closest('[data-subject-cancel]')) {
            subjectEditing(false);
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.target.closest('[data-subject-edit]') && (e.key === 'Enter' || e.key === ' ')) {
            e.preventDefault();
            subjectEditing(true);
        } else if (e.key === 'Escape' && e.target.closest('[data-subject-form]')) {
            subjectEditing(false);
        }
    });

    /*
     * Changed in place - when it's due, in Details, and the vendor's ticket number on their card: the pencil (or Set a Due
     * Date in the menu, Add Their Ticket Number) shows the box in place of the value, Esc or x puts it back. Asked for each
     * time, as the side is drawn again once one is saved.
     */
    function dueEditing(on) {
        const row = document.querySelector('[data-due-row]');
        const form = row ? row.querySelector('[data-due-form]') : null;
        if (!form) {
            return;
        }
        const value = row.querySelector('[data-due-edit]');
        const input = form.querySelector('input[name="due"]');
        form.hidden = !on;
        value.hidden = on || input.defaultValue === '';
        row.hidden = !on && input.defaultValue === '';
        if (on) {
            input.focus();
        } else {
            input.value = input.defaultValue;
        }
    }
    function vendorNumberEditing(on) {
        const form = document.querySelector('[data-vendor-number-form]');
        if (!form) {
            return;
        }
        const input = form.querySelector('input[name="vendor_ticket_number"]');
        form.hidden = !on;
        form.previousElementSibling.hidden = on;
        if (on) {
            input.focus();
            input.select();
        } else {
            input.value = input.defaultValue;
        }
    }
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-due-edit], [data-due-set]')) {
            e.preventDefault();
            dueEditing(true);
        } else if (e.target.closest('[data-due-cancel]')) {
            dueEditing(false);
        } else if (e.target.closest('[data-vendor-number-edit]')) {
            e.preventDefault();
            vendorNumberEditing(true);
        } else if (e.target.closest('[data-vendor-number-cancel]')) {
            vendorNumberEditing(false);
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        if (e.target.closest('[data-due-form]')) {
            dueEditing(false);
        } else if (e.target.closest('[data-vendor-number-form]')) {
            vendorNumberEditing(false);
        }
    });

    // Copy Ticket Number and Copy Link, from the ticket's menu - said in a message, as the menu shuts
    document.addEventListener('click', function (e) {
        const copy = e.target.closest('[data-copy-text]');
        if (!copy) {
            return;
        }
        itflowCopyText(copy.dataset.copyText, copy).then(
            () => itflowToast(copy.dataset.copySaid || 'Copied', 'success'),
            () => itflowToast('That could not be copied - your browser stopped it', 'error')
        );
    });

    // How long ago, kept current while the page stays open - as functions/format.php timeAgo() words it
    function timeAgoWords(seconds) {
        const difference = seconds - Math.floor(Date.now() / 1000);
        if (difference === 0) {
            return 'right now';
        }
        const away = Math.abs(difference);
        const rules = [[31536000, 'year'], [2592000, 'month'], [604800, 'week'], [86400, 'day'], [3600, 'hour'], [60, 'minute'], [1, 'second']];
        for (const [secs, word] of rules) {
            if (away / secs >= 1) {
                const count = Math.round(away / secs);
                const words = count + ' ' + word + (count > 1 ? 's' : '');
                return difference > 0 ? 'in ' + words : words + ' ago';
            }
        }
        return 'right now';
    }
    setInterval(function () {
        document.querySelectorAll('[data-time-ago]').forEach(when => {
            when.textContent = timeAgoWords(parseInt(when.dataset.timeAgo, 10));
        });
    }, 60 * 1000);

    // Assign to Me - the ticket to this agent in one click, as picking them in Assigned to does, then the page drawn again
    function assignToMe() {
        const button = document.querySelector('[data-assign-me]');
        if (!button) {
            return false;
        }
        button.disabled = true;
        itflowPost('ajax.php', {
            quick_pick_set: 1,
            csrf_token: button.dataset.csrf,
            field: 'assignee',
            value: button.dataset.assignMe,
            ids: [document.getElementById('ticket_id').value]
        }, function (text) {
            let result = null;
            try {
                result = JSON.parse(text);
            } catch (e) {}
            if (result && result.records) {
                if (window.itflowLive) {
                    window.itflowLive.refresh();
                } else {
                    location.reload();
                }
                return;
            }
            button.disabled = false;
            itflowToast((result && result.error) || 'That change was not saved - try again.', 'error');
        }, function () {
            button.disabled = false;
            itflowToast('That change was not saved - try again.', 'error');
        });
        return true;
    }
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-assign-me]')) {
            assignToMe();
        }
    });

    // Show on a pinned reply - the whole conversation, opened out at it
    document.addEventListener('click', function (e) {
        const show = e.target.closest('[data-pinned-show]');
        if (!show) {
            return;
        }
        const reply = document.querySelector(show.getAttribute('href'));
        if (!reply) {
            // Older than the replies drawn - bring them, opened out at it
            if (document.querySelector('[data-replies-older]')) {
                e.preventDefault();
                loadOlderReplies(show.getAttribute('href'));
            }
            return;
        }
        e.preventDefault();
        const all = document.querySelector('[data-ticket-tab="all"]');
        if (all && !all.classList.contains('active')) {
            all.click();
        }
        reply.classList.remove('is-folded');
        document.querySelectorAll('.ticket-msg.is-current').forEach(m => m.classList.remove('is-current'));
        reply.classList.add('is-current');
        reply.scrollIntoView({ block: 'center', behavior: 'smooth' });
        history.replaceState(null, '', show.getAttribute('href'));
    });

    /*
     * A long conversation's older replies - Show 12 Older draws them all in place (?replies=all, kept in the address so
     * the page drawn again keeps them). A link to a reply that isn't drawn yet - from a mention, or a pinned reply's
     * Show - brings them, opened at it.
     */
    function loadOlderReplies(hash) {
        const url = new URL(location.href);
        url.searchParams.set('replies', 'all');
        history.replaceState(history.state, '', url.pathname + url.search + (hash || location.hash));
        if (!window.itflowLive) {
            location.reload();
            return;
        }
        window.itflowLive.refresh().then(function () {
            const reply = hash ? document.querySelector(hash) : null;
            if (reply) {
                reply.classList.remove('is-folded');
                document.querySelectorAll('.ticket-msg.is-current').forEach(m => m.classList.remove('is-current'));
                reply.classList.add('is-current');
                reply.scrollIntoView({ block: 'center' });
            }
        });
    }
    document.addEventListener('click', function (e) {
        const older = e.target.closest('[data-replies-older]');
        if (older) {
            older.disabled = true;
            loadOlderReplies();
        }
    });
    // Opened at one, or sent to one while here - once agent/js/ticket_live.js, loaded after this, is there to draw them
    function olderForHash() {
        if (/^#reply-\d+$/.test(location.hash) && !document.querySelector(location.hash) && document.querySelector('[data-replies-older]')) {
            loadOlderReplies(location.hash);
        }
    }
    document.addEventListener('DOMContentLoaded', olderForHash);
    window.addEventListener('hashchange', olderForHash);

    /*
     * New since you last looked - a line under the oldest reply someone else wrote after you last had the ticket open
     * (above it, oldest first). When that was is kept from the page as it opened: drawn again, the page says now.
     */
    let repliesSeenBefore = null;
    function markNewSince() {
        const thread = document.querySelector('.ticket-thread[data-seen-before]');
        if (!thread) {
            return;
        }
        if (repliesSeenBefore === null) {
            repliesSeenBefore = parseInt(thread.dataset.seenBefore || '0', 10) || 0;
        }
        thread.querySelectorAll('.ticket-new-since').forEach(line => line.remove());
        if (!repliesSeenBefore) {
            return;
        }
        const fresh = Array.from(thread.querySelectorAll('.ticket-msg[data-at]')).filter(msg => parseInt(msg.dataset.at, 10) > repliesSeenBefore && !msg.hasAttribute('data-mine'));
        if (!fresh.length) {
            return;
        }
        // The earliest of them, by when it was written
        const first = fresh.reduce((a, b) => (parseInt(b.dataset.at, 10) < parseInt(a.dataset.at, 10) ? b : a));
        const line = document.createElement('div');
        line.className = 'ticket-new-since';
        line.innerHTML = '<span>New since you last looked</span>';
        if (thread.hasAttribute('data-oldest-first')) {
            first.before(line);
        } else {
            first.after(line);
        }
    }
    markNewSince();
    document.addEventListener('ticket:refreshed', markNewSince);

    /*
     * Search the conversation - only the replies with every word typed stay, the changes between them aside. A long
     * one brings its older replies first. What's typed is kept as the page is drawn again.
     */
    let threadSearchFor = '';
    function searchThread() {
        const box = document.querySelector('[data-thread-search]');
        const thread = document.querySelector('.ticket-thread[data-seen-before]');
        if (!box || !thread) {
            return;
        }
        const words = box.value.toLowerCase().split(/\s+/).filter(Boolean);
        threadSearchFor = box.value;
        if (words.length && document.querySelector('[data-replies-older]')) {
            loadOlderReplies();
            return;
        }
        if (words.length) {
            showWorkTab('all', false);
        }
        let found = 0;
        thread.querySelectorAll('.ticket-msg').forEach(function (msg) {
            const text = msg.textContent.toLowerCase();
            const has = words.every(word => text.includes(word));
            msg.classList.toggle('is-search-hidden', words.length > 0 && !has);
            found += words.length && has ? 1 : 0;
        });
        thread.classList.toggle('is-searching', words.length > 0);
        const said = document.querySelector('[data-thread-found]');
        if (said) {
            said.textContent = words.length ? found + ' found' : '';
        }
        const none = document.querySelector('[data-thread-search-empty]');
        if (none) {
            none.hidden = !words.length || found > 0;
        }
    }
    document.addEventListener('input', function (e) {
        if (e.target.matches('[data-thread-search]')) {
            searchThread();
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && e.target.matches('[data-thread-search]') && e.target.value) {
            e.target.value = '';
            searchThread();
        }
    });
    document.addEventListener('ticket:refreshed', function () {
        const box = document.querySelector('[data-thread-search]');
        if (box && threadSearchFor) {
            box.value = threadSearchFor;
            box.focus();
            searchThread();
        }
    });

    // The phone bar along the bottom of the screen
    document.addEventListener('click', function (e) {
        const button = e.target.closest('.ticket-phone-bar-btn');
        if (!button) {
            return;
        }
        if (button.dataset.phoneReply !== undefined) {
            openReply(button.dataset.phoneReply);
        } else if (button.hasAttribute('data-phone-tasks')) {
            showTasks(false);
        } else if (button.hasAttribute('data-phone-top')) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    });

    /*
     * Keyboard shortcuts - R, N and P open the reply box on a type, E edits the ticket, M assigns it to you, S and C open
     * the status and CC pickers, J and K step through the replies, A and H open those tabs, T goes to the tasks, ? lists them (#ticketShortcuts). Never while typing in a
     * box, or with Ctrl, Alt or Cmd held - those are the browser's.
     */
    let shortcutAt = -1;
    document.addEventListener('keydown', function (e) {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || e.repeat) {
            return;
        }
        const target = e.target;
        if (target.closest('input, textarea, select, [contenteditable="true"], .modal.show, .dropdown-menu.show, .tox')) {
            return;
        }
        const key = e.key;
        const tab = function (name) {
            const button = document.querySelector('[data-ticket-tab="' + name + '"]');
            if (button) {
                button.click();
                return true;
            }
            return false;
        };
        let done = false;
        if (key === '?') {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('ticketShortcuts')).show();
            done = true;
        } else if (key === 'r' || key === 'R') {
            done = openReply('2');
        } else if (key === 'n' || key === 'N') {
            done = openReply('0');
        } else if (key === 'p' || key === 'P') {
            done = openReply('1');
        } else if (key === 'e' || key === 'E') {
            const edit = document.querySelector('.ticket-actions [data-modal-url*="ticket_edit.php"]');
            if (edit) {
                edit.click();
                done = true;
            }
        } else if (key === 'm' || key === 'M') {
            done = assignToMe();
        } else if (key === 's' || key === 'S' || key === 'c' || key === 'C') {
            // The status picker, or the CC one
            const opener = document.querySelector(key.toLowerCase() === 's' ? '.ticket-details [data-quick-pick="status"]' : '[data-link-picker][data-link-to="cc"]');
            if (opener) {
                opener.click();
                done = true;
            }
        } else if (key === 'a' || key === 'A') {
            done = tab('all');
        } else if (key === 't' || key === 'T') {
            done = showTasks(true);
        } else if (key === 'h' || key === 'H') {
            done = tab('history');
        } else if (key === 'j' || key === 'J' || key === 'k' || key === 'K') {
            const msgs = Array.from(document.querySelectorAll('[data-ticket-pane="conversation"] .ticket-msg')).filter(m => !m.hidden && m.offsetParent);
            if (msgs.length) {
                shortcutAt = Math.max(0, Math.min(msgs.length - 1, shortcutAt + (key.toLowerCase() === 'j' ? 1 : -1)));
                msgs.forEach(m => m.classList.remove('is-current'));
                msgs[shortcutAt].classList.add('is-current');
                msgs[shortcutAt].scrollIntoView({ block: 'center', behavior: 'smooth' });
                done = true;
            }
        }
        if (done) {
            e.preventDefault();
        }
    });
})();
</script>
<!-- Last - after every check on a reply, so it posts what they let go (agent/js/ticket_live.js) -->
<script src="<?= staticFileUrl('/agent/js/ticket_live.js') ?>"></script>
