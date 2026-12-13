<?php

/*
 * Admin > Settings > Tickets > Email Rules - what the ticket mailbox does with email from an address or a domain, in one list: a routing
 * rule sends its new tickets to a client, with a category, priority, agent and template (functions/mail_route.php,
 * email_routing_rules); an ignore rule sets its email aside - no ticket, no reply on one, no answer
 * (functions/mail_ignore.php, email_ignored_senders). Each with why, who added it, and how many emails it matched and
 * the last. All, Route and Set aside are the views; search looks in every part of a rule. New and edit in
 * modals/email_routing_rule/email_routing_rule.php and modals/email_ignored_sender/email_ignored_sender.php; the
 * handlers are admin/post/email_routing_rule.php and admin/post/email_ignored_sender.php. Email Routing and Ignored
 * Senders until 26.12.
 */

// Default Column Sortby Filter
$sort = "rule_match";
$order = "ASC";

require_once "includes/inc_all_admin.php";

$route_ready = mailRouteReady();
$ignore_ready = mailIgnoreReady();
if (!$route_ready && !$ignore_ready) { ?>
    <div class="alert alert-warning">Email rules need the database update - <a href="update.php" class="alert-link">Maintenance &gt; Update</a>.</div>
    <?php require_once "../includes/footer.php";
    return;
}

$views = [
    '' => ['label' => 'All', 'title' => 'Every rule'],
    'route' => ['label' => 'Route', 'icon' => 'fa-route', 'title' => 'New tickets by email sent to a client, with a category, priority, agent or template'],
    'ignore' => ['label' => 'Set aside', 'icon' => 'fa-eye-slash', 'title' => 'Email that never becomes a ticket, and isn\'t answered'],
];
$show = (string) ($_GET['show'] ?? '');
$show = isset($views[$show]) ? $show : '';

// Only these sort - an unknown column would take the page down
$sortable_columns = [
    'rule_match' => "rule_match $order, rule_subject ASC",
    'rule_matches' => "rule_matches $order, rule_match ASC",
    'rule_matched_at' => "rule_matched_at IS NULL, rule_matched_at $order, rule_match ASC",
    'rule_created_at' => "rule_created_at $order, rule_match ASC",
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'rule_match';
}

// Both kinds as one list - what a routing rule sets is searched too
$parts = [];
if ($route_ready) {
    $parts['route'] = "SELECT 'route' AS rule_kind, routing_rule_id AS rule_id, routing_rule_match AS rule_match, routing_rule_subject AS rule_subject, routing_rule_note AS rule_note,
            routing_rule_matches AS rule_matches, routing_rule_matched_at AS rule_matched_at, routing_rule_created_at AS rule_created_at, routing_rule_created_by AS rule_created_by
        FROM email_routing_rules
        LEFT JOIN clients ON client_id = routing_rule_client_id
        LEFT JOIN contacts ON contact_id = routing_rule_contact_id
        LEFT JOIN categories ON category_id = routing_rule_category_id
        LEFT JOIN users agent ON agent.user_id = routing_rule_assigned_to
        LEFT JOIN ticket_templates ON ticket_template_id = routing_rule_ticket_template_id
        WHERE (routing_rule_match LIKE '%$q%' OR routing_rule_subject LIKE '%$q%' OR routing_rule_note LIKE '%$q%' OR client_name LIKE '%$q%' OR contact_name LIKE '%$q%'
            OR category_name LIKE '%$q%' OR agent.user_name LIKE '%$q%' OR ticket_template_name LIKE '%$q%')";
}
if ($ignore_ready) {
    $parts['ignore'] = "SELECT 'ignore' AS rule_kind, ignored_sender_id AS rule_id, ignored_sender_match AS rule_match, '' AS rule_subject, ignored_sender_note AS rule_note,
            ignored_sender_matches AS rule_matches, ignored_sender_matched_at AS rule_matched_at, ignored_sender_created_at AS rule_created_at, ignored_sender_created_by AS rule_created_by
        FROM email_ignored_senders
        WHERE (ignored_sender_match LIKE '%$q%' OR ignored_sender_note LIKE '%$q%')";
}
$view_counts = ['' => 0, 'route' => 0, 'ignore' => 0];
foreach ($parts as $kind => $part) {
    $view_counts[$kind] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM ($part) AS counted"))[0]);
    $view_counts[''] += $view_counts[$kind];
}
$listed = $show === '' ? $parts : array_intersect_key($parts, [$show => true]);
$rules = [];
$num_rows = [0];
if ($listed) {
    $sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS rules.*, creator.user_name AS creator_name FROM (" . implode(" UNION ALL ", $listed) . ") AS rules
        LEFT JOIN users creator ON creator.user_id = rules.rule_created_by
        ORDER BY {$sortable_columns[$sort]}
        LIMIT $record_from, $record_to");
    $num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));
    while ($row = mysqli_fetch_assoc($sql)) {
        $rules[] = $row;
    }
}

// What each routing rule on this page sets, and what it names that isn't there any more
$route_ids = array_map('intval', array_column(array_filter($rules, function ($rule) { return $rule['rule_kind'] === 'route'; }), 'rule_id'));
$routes = [];
if ($route_ids) {
    $sql = mysqli_query($mysqli, "SELECT routing_rule_id, routing_rule_client_id, routing_rule_contact_id, routing_rule_category_id, routing_rule_priority, routing_rule_assigned_to,
            routing_rule_ticket_template_id, client_name, client_archived_at, contact_name, contact_archived_at, contact_client_id, category_name, category_archived_at,
            agent.user_name AS agent_name, agent.user_status AS agent_status, agent.user_archived_at AS agent_archived_at, ticket_template_name, ticket_template_archived_at
        FROM email_routing_rules
        LEFT JOIN clients ON client_id = routing_rule_client_id
        LEFT JOIN contacts ON contact_id = routing_rule_contact_id
        LEFT JOIN categories ON category_id = routing_rule_category_id
        LEFT JOIN users agent ON agent.user_id = routing_rule_assigned_to
        LEFT JOIN ticket_templates ON ticket_template_id = routing_rule_ticket_template_id
        WHERE routing_rule_id IN (" . implode(',', $route_ids) . ")");
    while ($row = mysqli_fetch_assoc($sql)) {
        $routes[intval($row['routing_rule_id'])] = $row;
    }
}

$pill_url = function ($view) {
    return '?' . http_build_query(array_filter(['q' => $_GET['q'] ?? '', 'show' => $view]));
};
$csrf = $_SESSION['csrf_token'];

?>

<?= adminNavGroupTabsHtml('tickets') ?>

<div class="card" data-email-rules>
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-route me-2"></i>Email Rules</h3>
        <div class="card-tools">
            <div class="btn-group">
                <button type="button" class="btn btn-primary ajax-modal" data-modal-size="lg" data-modal-url="modals/email_routing_rule/email_routing_rule.php"<?= $route_ready ? '' : ' disabled' ?>>
                    <i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New Rule</span>
                </button>
                <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false" title="Another kind of rule"></button>
                <div class="dropdown-menu dropdown-menu-end">
                    <?php if ($route_ready) { ?>
                        <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/email_routing_rule/email_routing_rule.php"><i class="fas fa-fw fa-route text-secondary me-2"></i>Route Their Tickets</a>
                    <?php } ?>
                    <?php if ($ignore_ready) { ?>
                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/email_ignored_sender/email_ignored_sender.php" data-email-rule-ignore-add><i class="fas fa-fw fa-eye-slash text-secondary me-2"></i>Set Their Email Aside</a>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>

    <div class="card-header py-3">
        <p class="small text-body-secondary mb-3">
            What the ticket mailbox does with email from an address or a domain - a domain takes its subdomains too. A rule that sets email aside comes first: no
            ticket, no reply on one, and no answer, and it is moved to the mailbox's ITFlow folder like the rest - a mail server's bounce is still read. A routing
            rule sends a new ticket to its client, over the sender's own contact or domain, with its category, priority, agent and template; replies to a ticket
            still go on it, and the sender is answered and copied in only when they are the ticket's contact. When more than one routing rule takes an email, the
            most exact routes it: an address before a domain, and a rule with subject words before one without. <a href="settings_ticket.php#section-email">Try an Email</a>
            shows what one would do, and an email an agent makes a ticket from in <a href="/agent/email_unprocessed.php">Unprocessed Email</a> goes where they say.
        </p>
        <form autocomplete="off">
            <?php if ($show !== '') { ?><input type="hidden" name="show" value="<?= escapeHtml($show) ?>"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(escapeHtml($q)); } ?>" placeholder="Search email rules..." title="An address, a domain, subject words, a client, a category, an agent, a template, or why">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
            </div>
        </form>
        <nav class="nav nav-pills itflow-asset-tabs mt-2 flex-nowrap overflow-auto">
            <?php foreach ($views as $view_key => $view) { ?>
                <a class="nav-link text-nowrap <?= $show === (string) $view_key ? 'active' : '' ?>" href="<?= escapeHtml($pill_url($view_key)) ?>" title="<?= escapeHtml($view['title']) ?>"><?php if (!empty($view['icon'])) { ?><i class="fas fa-fw <?= $view['icon'] ?> me-1"></i><?php } ?><?= escapeHtml($view['label']) ?> <span class="badge rounded-pill ms-1"><?= intval($view_counts[$view_key]) ?></span></a>
            <?php } ?>
        </nav>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light text-nowrap <?php if ($num_rows[0] == 0) { echo "d-none"; } ?>">
            <tr>
                <th class="ps-3"><?= sortLink('rule_match', 'Sender') ?></th>
                <th>What happens</th>
                <th><?= sortLink('rule_matches', 'Matched') ?></th>
                <th class="d-none d-lg-table-cell"><?= sortLink('rule_matched_at', 'Last') ?></th>
                <th class="d-none d-xl-table-cell"><?= sortLink('rule_created_at', 'Added') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rules as $row) {
                $id = intval($row['rule_id']);
                $routing = $row['rule_kind'] === 'route';
                $match = (string) $row['rule_match'];
                $domain = strpos($match, '@') === false;
                $note = trim((string) $row['rule_note']);
                $edit = $routing ? 'data-modal-size="lg" data-modal-url="modals/email_routing_rule/email_routing_rule.php?id=' . $id . '"'
                    : 'data-modal-url="modals/email_ignored_sender/email_ignored_sender.php?id=' . $id . '"';

                // A routing rule - where it goes, what it sets, and what it names that isn't there any more (skipped when it routes)
                $goes_html = '';
                $sets = [];
                $gone = [];
                if ($routing && isset($routes[$id])) {
                    $route = $routes[$id];
                    $client_ok = intval($route['routing_rule_client_id']) && $route['client_name'] !== null && $route['client_archived_at'] === null;
                    if (intval($route['routing_rule_client_id']) && !$client_ok) {
                        $gone[] = 'Client archived or deleted';
                    }
                    $contact_ok = intval($route['routing_rule_contact_id']) && $route['contact_name'] !== null && $route['contact_archived_at'] === null
                        && intval($route['contact_client_id']) === intval($route['routing_rule_client_id']);
                    if (intval($route['routing_rule_contact_id']) && !$contact_ok) {
                        $gone[] = 'Contact archived or deleted';
                    }
                    if ($client_ok) {
                        $goes_html = 'To <a class="text-body fw-semibold text-break" href="/agent/client_overview.php?client_id=' . intval($route['routing_rule_client_id']) . '">' . escapeHtml($route['client_name']) . '</a>'
                            . ($contact_ok ? '<span class="text-body-secondary text-break">, <i class="fas fa-fw fa-user me-1"></i>' . escapeHtml($route['contact_name']) . '</span>' : '');
                    } else {
                        $goes_html = '<span class="text-body-secondary" title="Its client is found from the sender, as for any email">To whoever it\'s from</span>';
                    }
                    if (intval($route['routing_rule_category_id'])) {
                        if ($route['category_name'] !== null && $route['category_archived_at'] === null) {
                            $sets[] = '<span class="badge rounded-pill bg-body-tertiary text-body border fw-normal" title="Category"><i class="fas fa-fw fa-layer-group me-1 text-body-secondary"></i>' . escapeHtml($route['category_name']) . '</span>';
                        } else {
                            $gone[] = 'Category archived or deleted';
                        }
                    }
                    if ((string) $route['routing_rule_priority'] !== '') {
                        $sets[] = '<span class="badge rounded-pill text-bg-' . ticketPriorityColor($route['routing_rule_priority']) . '" title="Priority">' . escapeHtml($route['routing_rule_priority']) . '</span>';
                    }
                    if (intval($route['routing_rule_assigned_to'])) {
                        if ($route['agent_name'] !== null && intval($route['agent_status']) === 1 && $route['agent_archived_at'] === null) {
                            $sets[] = '<span class="badge rounded-pill bg-body-tertiary text-body border fw-normal" title="Assigned to"><i class="fas fa-fw fa-user-check me-1 text-body-secondary"></i>' . escapeHtml($route['agent_name']) . '</span>';
                        } else {
                            $gone[] = 'Agent disabled or archived';
                        }
                    }
                    if (intval($route['routing_rule_ticket_template_id'])) {
                        if ($route['ticket_template_name'] !== null && $route['ticket_template_archived_at'] === null) {
                            $sets[] = '<span class="badge rounded-pill bg-body-tertiary text-body border fw-normal" title="Ticket template"><i class="fas fa-fw fa-life-ring me-1 text-body-secondary"></i>' . escapeHtml($route['ticket_template_name']) . '</span>';
                        } else {
                            $gone[] = 'Template archived or deleted';
                        }
                    }
                }
                ?>
                <tr data-email-rule="<?= escapeHtml($match) ?>" data-email-rule-kind="<?= $routing ? 'route' : 'ignore' ?>">
                    <td class="ps-3 min-w-0">
                        <a class="ajax-modal fw-semibold text-body text-break" href="#" <?= $edit ?>><?= escapeHtml($domain ? "@$match" : $match) ?></a>
                        <div class="small text-body-secondary text-break">
                            <?= $domain ? 'Everyone at this domain and its subdomains' : 'This address' ?><?php if ((string) $row['rule_subject'] !== '') { ?>,
                                with <strong class="text-body">&ldquo;<?= escapeHtml($row['rule_subject']) ?>&rdquo;</strong> in the subject<?php } ?>
                        </div>
                        <?php if ($note !== '') { ?>
                            <div class="small text-body-tertiary text-break"><i class="fas fa-fw fa-sticky-note me-1"></i><?= escapeHtml($note) ?></div>
                        <?php } ?>
                    </td>
                    <td class="small min-w-0">
                        <?php if ($routing) { ?>
                            <div><span class="badge rounded-pill text-bg-primary me-1"><i class="fas fa-fw fa-route me-1"></i>Route</span><?= $goes_html ?></div>
                            <?php if ($sets) { ?><div class="mt-1 d-flex flex-wrap gap-1"><?= implode('', $sets) ?></div><?php } ?>
                            <?php if ($gone) { ?>
                                <div class="text-danger mt-1" data-routing-gone><i class="fas fa-fw fa-exclamation-triangle me-1"></i><?= escapeHtml(implode(', ', $gone)) ?> - skipped until it's fixed</div>
                            <?php } ?>
                        <?php } else { ?>
                            <span class="badge rounded-pill text-bg-secondary me-1"><i class="fas fa-fw fa-eye-slash me-1"></i>Set aside</span><span class="text-body-secondary">No ticket, and no answer</span>
                        <?php } ?>
                    </td>
                    <td data-email-rule-count><?= number_format(intval($row['rule_matches'])) ?> <span class="small text-body-secondary"><?= $routing ? 'ticket' : 'email' ?><?= intval($row['rule_matches']) === 1 ? '' : 's' ?></span></td>
                    <td class="d-none d-lg-table-cell small text-nowrap text-body-secondary"><?= $row['rule_matched_at'] ? '<span title="' . formatDateTime($row['rule_matched_at']) . '">' . escapeHtml(timeAgo($row['rule_matched_at'])) . '</span>' : 'Never' ?></td>
                    <td class="d-none d-xl-table-cell small text-nowrap text-body-secondary">
                        <?= escapeHtml(date('M j, Y', strtotime((string) $row['rule_created_at']))) ?>
                        <?php if ($row['creator_name'] !== null) { ?><div><?= escapeHtml($row['creator_name']) ?></div><?php } ?>
                    </td>
                    <td class="text-end pe-3">
                        <div class="dropdown dropstart">
                            <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item ajax-modal" href="#" <?= $edit ?>><i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit</a>
                                <div class="dropdown-divider"></div>
                                <?php if ($routing) { ?>
                                    <a class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Delete this rule?" href="post.php?delete_routing_rule=<?= $id ?>&csrf_token=<?= $csrf ?>" data-routing-delete>
                                        <i class="fas fa-fw fa-trash me-2"></i>Delete
                                    </a>
                                <?php } else { ?>
                                    <a class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Stop ignoring this sender?" href="post.php?delete_ignored_sender=<?= $id ?>&csrf_token=<?= $csrf ?>" data-ignored-delete>
                                        <i class="fas fa-fw fa-trash me-2"></i>Stop Ignoring
                                    </a>
                                <?php } ?>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>

    <?php
    $empty_state = [
        'thing' => ['route' => 'routing rules', 'ignore' => 'rules setting email aside'][$show] ?? 'email rules',
        'icon' => 'fa-route',
        'views' => ['show'],
        'text' => 'Send the new tickets from an address or a domain to a client, with a category, priority, agent or template - a vendor\'s alerts about one client, a monitoring system, a form. Or set an address\'s or a domain\'s email aside - newsletters, spam that gets through, a noisy system.',
        'actions' => array_values(array_filter([
            $route_ready ? ['label' => 'Route Their Tickets', 'modal' => 'modals/email_routing_rule/email_routing_rule.php', 'size' => 'lg'] : null,
            $ignore_ready ? ['label' => 'Set Their Email Aside', 'modal' => 'modals/email_ignored_sender/email_ignored_sender.php'] : null,
        ])),
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<?php
require_once "../includes/footer.php";
