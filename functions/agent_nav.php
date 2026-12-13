<?php

/*
 * Agent pages that share one menu entry, with tabs across their tops
 * (pageTabsHtml()) - as the admin menu's groups are (adminNavGroups()).
 * By group: each page there is - its file, icon, label, the files of its
 * records (they keep the entry lit) and a count for its tab (count, title,
 * tone - a count may be a Closure, worked out only when the tabs are drawn).
 * A page with 'main' => true has no client view, one with 'client' => true
 * only a client's; the rest are both. A page the agent can't open, or one of
 * a module that is off, is left out. The counts are the menu's own, for the
 * client open or for every client the agent sees
 * (agent/includes/get_side_nav_counts.php, agent/includes/inc_all_client.php,
 * agent/includes/client_overview_side_nav.php). In 26.12.8 Recurring Tickets
 * became a tab of Tickets, Recurring Invoices, Unbilled Time and a client's
 * Income tabs of Invoices, Transactions a tab of Accounts, Certificates a tab
 * of Domains, Text Messages a tab of Calls, Recurring Expenses and Trips tabs
 * of Expenses, and Racks a tab of Assets, and Dispatch a tab of Calendar -
 * each page kept its own address.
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
    $financial = !empty($config_module_enable_accounting) && lookupUserPermission('module_financial') >= 1;
    $books = $financial && moduleOn('bookkeeping');
    $docs = !empty($config_module_enable_itdoc) && lookupUserPermission('module_support') >= 1;
    $unbilled = intval($num_unbilled_tickets ?? 0) + intval($num_unbilled_expenses ?? 0) + intval($num_unbilled_trips ?? 0);
    // "4 billable tickets done, 2 expenses and 1 trip to bill, not invoiced"
    $unbilled_parts = array_values(array_filter([
        number_format(intval($num_unbilled_tickets ?? 0)) . ' billable ticket' . (intval($num_unbilled_tickets ?? 0) === 1 ? '' : 's') . ' done',
        !empty($num_unbilled_expenses) ? number_format(intval($num_unbilled_expenses)) . ' expense' . (intval($num_unbilled_expenses) === 1 ? '' : 's') : '',
        !empty($num_unbilled_trips) ? number_format(intval($num_unbilled_trips)) . ' trip' . (intval($num_unbilled_trips) === 1 ? '' : 's') : '',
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
            // What the client paid - the main menu's Payments is Finance's own
            $financial ? ['file' => 'payments.php', 'icon' => 'fa-hand-holding-usd', 'label' => 'Payments', 'client' => true,
                'count' => function () { global $num_income; return intval($num_income ?? 0); }, 'title' => 'Invoice payments and other payments'] : null,
        ]))],
        'expenses' => ['pages' => array_values(array_filter([
            $financial ? ['file' => 'expenses.php', 'icon' => 'fa-shopping-cart', 'label' => 'Expenses', 'main' => true] : null,
            $financial ? ['file' => 'recurring_expenses.php', 'icon' => 'fa-redo-alt', 'label' => 'Recurring', 'main' => true, 'title' => 'Running',
                'count' => function () { global $mysqli; return intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM recurring_expenses WHERE " . recurringExpenseRunningSql()))[0]); }] : null,
            // Everyone logs their driving - without Financial access, Trips is the entry
            !empty($config_module_enable_accounting) && moduleOn('trips') ? ['file' => 'trips.php', 'icon' => 'fa-route', 'label' => 'Trips'] : null,
        ]))],
        'accounts' => ['pages' => array_values(array_filter([
            $books ? ['file' => 'accounts.php', 'icon' => 'fa-piggy-bank', 'label' => 'Accounts', 'also' => ['reconcile.php', 'statement_import.php']] : null,
            $books ? ['file' => 'transactions.php', 'icon' => 'fa-list-alt', 'label' => 'Transactions'] : null,
        ]))],
        'phone' => ['pages' => array_values(array_filter([
            lookupUserPermission('module_support') >= 1 && phoneSystemsExist()
                ? ['file' => 'calls.php', 'icon' => 'fa-phone-volume', 'label' => 'Calls', 'tone' => 'text-bg-danger', 'title' => 'Missed today and not on a ticket',
                    'count' => function () { return intval(phoneMissedToday()); }] : null,
            lookupUserPermission('module_support') >= 1 && smsProvider()
                ? ['file' => 'texts.php', 'icon' => 'fa-sms', 'label' => 'Texts', 'main' => true, 'tone' => 'text-bg-warning', 'title' => 'Texts waiting for someone - unmatched, and codes just in',
                    'count' => function () { return intval(smsInboxWaiting()); }] : null,
        ]))],
        'assets' => ['pages' => array_values(array_filter([
            $docs ? ['file' => 'assets.php', 'icon' => 'fa-desktop', 'label' => 'Assets', 'also' => ['asset.php']] : null,
            $docs ? ['file' => 'racks.php', 'icon' => 'fa-server', 'label' => 'Racks', 'also' => ['rack.php'],
                'count' => function () { global $num_racks; return intval($num_racks ?? 0); }] : null,
        ]))],
        // Dispatch books the same tickets onto the same agents' time - the main menu's alone
        'calendar' => ['pages' => array_values(array_filter([
            moduleOn('calendar') ? ['file' => 'calendar.php', 'icon' => 'fa-calendar-alt', 'label' => 'Calendar'] : null,
            dispatchCan() ? ['file' => 'dispatch.php', 'icon' => 'fa-people-arrows', 'label' => 'Dispatch', 'main' => true] : null,
        ]))],
        // Timesheets - your own, and everyone's for Timesheets Read and people's own approvers, with those waiting for you
        'timesheets' => ['pages' => moduleOn('timesheets') ? array_values(array_filter([
            timesheetPerson($GLOBALS['session_user_id'] ?? 0)['keeps'] ? ['file' => 'timesheet.php', 'icon' => 'fa-business-time', 'label' => 'My Timesheet'] : null,
            timesheetLevel() >= 1 || timesheetMyReports() ? ['file' => 'timesheets.php', 'icon' => 'fa-users', 'label' => 'Team', 'main' => true, 'tone' => 'text-bg-warning',
                'title' => 'Waiting for your approval', 'count' => function () { return timesheetWaitingCount(); }] : null,
        ])) : []],
        'domains' => ['pages' => array_values(array_filter([
            $docs ? ['file' => 'domains.php', 'icon' => 'fa-globe', 'label' => 'Domains'] : null,
            $docs ? ['file' => 'certificates.php', 'icon' => 'fa-lock', 'label' => 'Certificates', 'count' => intval($num_certificates ?? 0),
                'tone' => !empty($num_certificates_expired) ? 'text-bg-danger' : (!empty($num_certificates_expiring) ? 'text-bg-warning' : ''),
                'title' => !empty($num_certificates_expired) ? 'One or more has run out' : (!empty($num_certificates_expiring) ? 'One or more runs out soon' : '')] : null,
        ]))],
    ];
}

/*
 * A group's pages there are in the menu showing - a client's ($in_client), or the
 * main menu and Across Clients. Null: as the page open is, by its client_id.
 */
function agentNavGroupPages($key, $in_client = null) {
    $in_client = $in_client ?? !empty($_GET['client_id']);
    return array_values(array_filter(agentNavGroups()[$key]['pages'] ?? [], function ($page) use ($in_client) {
        return $in_client ? empty($page['main']) : empty($page['client']);
    }));
}

/* The page a group's menu entry opens, and its icon and label - its first the agent can open there - or null. */
function agentNavGroupEntry($key, $in_client = null) {
    return agentNavGroupPages($key, $in_client)[0] ?? null;
}

/* Is the page open one of the group's - its menu entry lit. */
function agentNavGroupActive($key, $in_client = null) {
    $here = basename($_SERVER['PHP_SELF'] ?? '');
    foreach (agentNavGroupPages($key, $in_client) as $page) {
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
    $client_id = intval($client_id ?? ($_GET['client_id'] ?? 0));
    $pages = agentNavGroupPages($key, $client_id > 0);
    $here = basename($_SERVER['PHP_SELF'] ?? '');
    // None on a page that isn't one of them here - Income outside a client is Finance's own
    $is_here = array_filter($pages, function ($page) use ($here) { return $here === $page['file'] || in_array($here, $page['also'] ?? [], true); });
    if (count($pages) < 2 || !$is_here) {
        return '';
    }
    return pageTabsHtml(array_map(function ($page) use ($here, $client_id) {
        $count = $page['count'] ?? 0;
        return ['url' => $page['file'] . ($client_id ? "?client_id=$client_id" : ''), 'icon' => $page['icon'], 'label' => $page['label'],
            'active' => $here === $page['file'] || in_array($here, $page['also'] ?? [], true),
            'count' => $count instanceof Closure ? $count() : $count, 'title' => $page['title'] ?? '', 'tone' => $page['tone'] ?? ''];
    }, $pages));
}
