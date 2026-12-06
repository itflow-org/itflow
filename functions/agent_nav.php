<?php

/*
 * Agent pages that share one menu entry, with tabs across their tops
 * (pageTabsHtml()) - as the admin menu's groups are (adminNavGroups()).
 * By group: each page there is - its file, icon, label, the files of its
 * records (they keep the entry lit) and a count for its tab (count, title,
 * tone). A page the agent can't open, or one of a module that is off, is
 * left out. The counts are the menu's own, for the client open or for every
 * client the agent sees (agent/includes/get_side_nav_counts.php,
 * agent/includes/inc_all_client.php). In 26.12.7 Recurring Tickets became a
 * tab of Tickets, Recurring Invoices and Unbilled Time tabs of Invoices,
 * Transactions a tab of Accounts and Certificates a tab of Domains - each page
 * kept its own address.
 */
function agentNavGroups() {
    global $config_module_enable_ticketing, $config_module_enable_accounting, $config_module_enable_itdoc,
        $num_recurring_tickets, $num_recurring_invoices, $num_unbilled_tickets, $num_unbilled_expenses, $num_unbilled_trips,
        $num_certificates, $num_certificates_expired, $num_certificates_expiring;
    static $groups = null; // the menu and the page's tabs both ask
    if ($groups !== null) {
        return $groups;
    }
    $ticketing = !empty($config_module_enable_ticketing) && lookupUserPermission('module_support') >= 1;
    $sales = !empty($config_module_enable_accounting) && lookupUserPermission('module_sales') >= 1;
    $books = !empty($config_module_enable_accounting) && lookupUserPermission('module_financial') >= 1 && moduleOn('bookkeeping');
    $docs = !empty($config_module_enable_itdoc) && lookupUserPermission('module_support') >= 1;
    $unbilled = intval($num_unbilled_tickets ?? 0) + intval($num_unbilled_expenses ?? 0) + intval($num_unbilled_trips ?? 0);
    // "4 billable tickets done, 2 expenses and 1 trip to bill, not invoiced"
    $unbilled_parts = array_values(array_filter([
        intval($num_unbilled_tickets ?? 0) . ' billable ticket' . (intval($num_unbilled_tickets ?? 0) === 1 ? '' : 's') . ' done',
        !empty($num_unbilled_expenses) ? intval($num_unbilled_expenses) . ' expense' . (intval($num_unbilled_expenses) === 1 ? '' : 's') : '',
        !empty($num_unbilled_trips) ? intval($num_unbilled_trips) . ' trip' . (intval($num_unbilled_trips) === 1 ? '' : 's') : '',
    ]));
    $unbilled_last = count($unbilled_parts) > 1 ? array_pop($unbilled_parts) : '';
    $unbilled_title = $unbilled_last === '' ? 'Billable tickets done, not invoiced' : implode(', ', $unbilled_parts) . " and $unbilled_last to bill, not invoiced";
    return $groups = [
        'tickets' => ['pages' => array_values(array_filter([
            $ticketing ? ['file' => 'tickets.php', 'icon' => 'fa-life-ring', 'label' => 'Tickets', 'also' => ['ticket.php']] : null,
            $ticketing ? ['file' => 'recurring_tickets.php', 'icon' => 'fa-redo-alt', 'label' => 'Recurring',
                'count' => intval($num_recurring_tickets ?? 0), 'title' => 'Running'] : null,
        ]))],
        'invoices' => ['pages' => array_values(array_filter([
            $sales ? ['file' => 'invoices.php', 'icon' => 'fa-file-invoice-dollar', 'label' => 'Invoices', 'also' => ['invoice.php']] : null,
            $sales ? ['file' => 'recurring_invoices.php', 'icon' => 'fa-redo-alt', 'label' => 'Recurring', 'also' => ['recurring_invoice.php'],
                'count' => intval($num_recurring_invoices ?? 0), 'title' => 'Recurring invoices'] : null,
            $sales && (!empty($config_module_enable_ticketing) || lookupUserPermission('module_financial') >= 1)
                ? ['file' => 'unbilled_time.php', 'icon' => 'fa-user-clock', 'label' => 'Unbilled Time', 'count' => $unbilled, 'title' => $unbilled_title] : null,
        ]))],
        'accounts' => ['pages' => array_values(array_filter([
            $books ? ['file' => 'accounts.php', 'icon' => 'fa-piggy-bank', 'label' => 'Accounts', 'also' => ['reconcile.php', 'statement_import.php']] : null,
            $books ? ['file' => 'transactions.php', 'icon' => 'fa-list-alt', 'label' => 'Transactions'] : null,
        ]))],
        'domains' => ['pages' => array_values(array_filter([
            $docs ? ['file' => 'domains.php', 'icon' => 'fa-globe', 'label' => 'Domains'] : null,
            $docs ? ['file' => 'certificates.php', 'icon' => 'fa-lock', 'label' => 'Certificates', 'count' => intval($num_certificates ?? 0),
                'tone' => !empty($num_certificates_expired) ? 'text-bg-danger' : (!empty($num_certificates_expiring) ? 'text-bg-warning' : ''),
                'title' => !empty($num_certificates_expired) ? 'One or more has run out' : (!empty($num_certificates_expiring) ? 'One or more runs out soon' : '')] : null,
        ]))],
    ];
}

/* Is the page open one of the group's - its menu entry lit. */
function agentNavGroupActive($key) {
    $here = basename($_SERVER['PHP_SELF'] ?? '');
    foreach (agentNavGroups()[$key]['pages'] ?? [] as $page) {
        if ($here === $page['file'] || in_array($here, $page['also'] ?? [], true)) {
            return true;
        }
    }
    return false;
}

/*
 * The tabs atop a group's pages, the one open lit, each for the client open
 * when there is one ($client_id, else the page's own client_id) - nothing
 * when the group has just one page the agent can open. HTML.
 */
function agentNavGroupTabsHtml($key, $client_id = null) {
    $pages = agentNavGroups()[$key]['pages'] ?? [];
    if (count($pages) < 2) {
        return '';
    }
    $here = basename($_SERVER['PHP_SELF'] ?? '');
    $client_id = intval($client_id ?? ($_GET['client_id'] ?? 0));
    return pageTabsHtml(array_map(function ($page) use ($here, $client_id) {
        return ['url' => $page['file'] . ($client_id ? "?client_id=$client_id" : ''), 'icon' => $page['icon'], 'label' => $page['label'],
            'active' => $here === $page['file'] || in_array($here, $page['also'] ?? [], true),
            'count' => $page['count'] ?? 0, 'title' => $page['title'] ?? '', 'tone' => $page['tone'] ?? ''];
    }, $pages));
}
