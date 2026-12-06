<!-- Main Sidebar Container -->
<aside class="app-sidebar shadow d-print-none" data-bs-theme="dark">

    <?php
    /*
     * The company name goes to your own company's client record once one is designated in
     * Admin > Settings > Company Details, and falls back to the dashboard otherwise. The
     * access check keeps a restricted agent from being sent to a client they would only be
     * bounced off, and costs no query - the permission arrays are already in the session.
     */
    $brand_link = "/agent/dashboard.php";
    if (!empty($config_internal_client_id) && lookupUserPermission("module_client") >= 1 && hasClientAccess($config_internal_client_id)) {
        $brand_link = "/agent/client_overview.php?client_id=" . intval($config_internal_client_id);
    }

    /*
     * The company's mark: the logo from Admin > Settings > Company Details on a light
     * tile, or the company's initials on the theme colour when there is none (or the
     * file has gone missing). The tile grows sideways for a wide logo rather than
     * shrinking it to a postage stamp. The name wraps to two lines, then ellipses -
     * the full name is in the tooltip.
     */
    $brand_logo = basename((string) ($session_company_logo ?? ''));
    if ($brand_logo === '' || !is_file(__DIR__ . "/../../uploads/settings/$brand_logo")) {
        $brand_logo = '';
    }
    $brand_name = escapeHtml($session_company_name);
    ?>

    <div class="sidebar-brand itflow-brand">
        <a class="brand-link itflow-brand-link" href="<?= $brand_link ?>" title="<?= $brand_name ?>">
            <?php if ($brand_logo) { ?>
                <span class="itflow-brand-mark itflow-brand-mark-logo">
                    <img src="/uploads/settings/<?= escapeHtml(rawurlencode($brand_logo)) ?>" alt="" decoding="async">
                </span>
            <?php } else { ?>
                <span class="itflow-brand-mark itflow-brand-mark-initials" aria-hidden="true"><?= escapeHtml(clientInitials('', $session_company_name)) ?></span>
            <?php } ?>
            <span class="itflow-brand-name"><?= $brand_name ?></span>
        </a>
    </div>

    <!-- Sidebar -->
    <div class="sidebar-wrapper">

        <!-- Sidebar Menu -->
        <nav>
            <ul class="nav nav-pills sidebar-menu flex-column mt-3" data-lte-toggle="treeview" data-accordion="false">
                <li class="nav-item">
                    <a href="/agent/dashboard.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "dashboard.php") { echo "active"; } ?>">
                        <i class="nav-icon fas fa-tachometer-alt"></i>
                        <p>Dashboard</p>
                    </a>
                </li>
                <?php if (lookupUserPermission("module_client") >= 1) { ?>
                    <li class="nav-item">
                        <a href="/agent/clients.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "clients.php") { echo "active"; } ?>">
                            <i class="nav-icon fas fa-users"></i>
                            <p>
                                Clients
                                <?php if ($num_active_clients) { ?>
                                    <span class="right badge rounded-pill text-light" title="Active Clients"><?= number_format(intval($num_active_clients)) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                <?php } ?>

                <?php // Our vendors with the Vendors permission; without it, every client's when the agent sees clients ?>
                <?php $nav_vendors = vendorCan(0, 1) ? '/agent/vendors.php' : (lookupUserPermission('module_client') >= 1 ? '/agent/vendors.php?view=clients' : ''); ?>
                <?php if ($nav_vendors !== '') { ?>
                    <li class="nav-item">
                        <a href="<?= $nav_vendors ?>" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "vendors.php" || basename($_SERVER["PHP_SELF"]) == "vendor.php") { echo "active"; } ?>">
                            <i class="nav-icon fas fa-building"></i>
                            <p>Vendors</p>
                        </a>
                    </li>
                <?php } ?>

                <?php if (moduleOn('calendar')) { ?>
                    <li class="nav-item">
                        <a href="/agent/calendar.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "calendar.php") { echo "active"; } ?>">
                            <i class="nav-icon fas fa-calendar-alt"></i>
                            <p>Calendar</p>
                        </a>
                    </li>
                <?php } ?>
                <?php if (kbCan(1)) { ?>
                    <li class="nav-item">
                        <a href="/agent/kb.php" class="nav-link <?php if (in_array(basename($_SERVER["PHP_SELF"]), ["kb.php", "kb_article.php"], true)) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-book"></i>
                            <p>
                                Knowledge Base
                                <?php if (!empty($num_kb_attention)) { ?>
                                    <span class="right badge rounded-pill text-bg-warning" title="Due for review, or readers said they didn't help"><?= intval($num_kb_attention) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                <?php } ?>

                <?php if (lookupUserPermission("module_support") >= 1) { ?>
                    <?php if ($config_module_enable_ticketing == 1) { ?>
                        <li class="nav-header mt-3">SUPPORT</li>
                        <li class="nav-item">
                            <a href="/agent/tickets.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "tickets.php" || basename($_SERVER["PHP_SELF"]) == "ticket.php") { echo "active"; } ?>">
                                <i class="nav-icon fas fa-life-ring"></i>
                                <p>
                                    Tickets
                                    <?php if ($num_active_tickets) { ?>
                                        <span class="right badge rounded-pill text-light" title="Open Tickets"><?= number_format(intval($num_active_tickets)) ?></span>
                                    <?php } ?>
                                </p>
                            </a>
                        </li>
                        <?php if (moduleOn('dispatch')) { ?>
                            <li class="nav-item">
                                <a href="/agent/dispatch.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "dispatch.php") { echo "active"; } ?>">
                                    <i class="nav-icon fas fa-people-arrows"></i>
                                    <p>Dispatch</p>
                                </a>
                            </li>
                        <?php } ?>
                        <?php if (smsProvider()) { ?>
                            <li class="nav-item">
                                <a href="/agent/texts.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "texts.php") { echo "active"; } ?>">
                                    <i class="nav-icon fas fa-sms"></i>
                                    <p>
                                        Texts
                                        <?php $nav_texts_waiting = smsInboxWaiting(); ?>
                                        <?php if ($nav_texts_waiting) { ?>
                                            <span class="right badge rounded-pill text-bg-warning" title="Texts waiting for someone - unmatched, and codes just in" data-nav-texts-waiting><?= number_format(intval($nav_texts_waiting)) ?></span>
                                        <?php } ?>
                                    </p>
                                </a>
                            </li>
                        <?php } ?>
                        <?php if (phoneSystemsExist()) { ?>
                            <li class="nav-item">
                                <a href="/agent/calls.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "calls.php") { echo "active"; } ?>">
                                    <i class="nav-icon fas fa-phone-volume"></i>
                                    <p>
                                        Calls
                                        <?php $nav_calls_missed = phoneMissedToday(); ?>
                                        <?php if ($nav_calls_missed) { ?>
                                            <span class="right badge rounded-pill text-bg-danger" title="Missed today and not on a ticket" data-nav-calls-missed><?= number_format($nav_calls_missed) ?></span>
                                        <?php } ?>
                                    </p>
                                </a>
                            </li>
                        <?php } ?>
                        <li class="nav-item">
                            <a href="/agent/recurring_tickets.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "recurring_tickets.php") { echo "active"; } ?>">
                                <i class="nav-icon fas fa-redo-alt"></i>
                                <p>
                                    Recurring Tickets
                                    <?php if ($num_recurring_tickets) { ?>
                                        <span class="right badge rounded-pill text-light" title="Active Recurring Tickets"><?= number_format(intval($num_recurring_tickets)) ?></span>
                                    <?php } ?>
                                </p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="/agent/projects.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "projects.php" || basename($_SERVER["PHP_SELF"]) == "project.php") { echo "active"; } ?>">
                                <i class="nav-icon fas fa-project-diagram"></i>
                                <p>
                                    Projects
                                    <?php if ($num_active_projects) { ?>
                                        <span class="right badge rounded-pill text-light" title="Open Projects"><?= number_format(intval($num_active_projects)) ?></span>
                                    <?php } ?>
                                </p>
                            </a>
                        </li>
                    <?php } ?>
                <?php } ?>

                <?php if ($config_module_enable_accounting == 1 && (lookupUserPermission("module_sales") >= 1 || poLevel() >= 1)) { ?>
                    <li class="nav-header mt-3">BILLING</li>
                <?php } ?>
                <?php if ($config_module_enable_accounting == 1 && lookupUserPermission("module_sales") >= 1) { ?>
                    <li class="nav-item">
                        <a href="/agent/quotes.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "quotes.php" || basename($_SERVER["PHP_SELF"]) == "quote.php") { echo "active"; } ?>">
                            <i class="nav-icon fas fa-comment-dollar"></i>
                            <p>
                                Quotes
                                <?php if ($num_open_quotes) { ?>
                                    <span class="right badge rounded-pill text-light" title="Active Quotes"><?= number_format(intval($num_open_quotes)) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="/agent/invoices.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "invoices.php" || basename($_SERVER["PHP_SELF"]) == "invoice.php") { echo "active"; } ?>">
                            <i class="nav-icon fas fa-file-invoice-dollar"></i>
                            <p>
                                Invoices
                                <?php if ($num_open_invoices) { ?>
                                    <span class="right badge rounded-pill text-light" title="Open Invoices"><?= number_format(intval($num_open_invoices)) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                    <?php if ($config_module_enable_ticketing == 1 || lookupUserPermission('module_financial') >= 1) { ?>
                        <li class="nav-item">
                            <a href="/agent/unbilled_time.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "unbilled_time.php") { echo "active"; } ?>">
                                <i class="nav-icon fas fa-user-clock"></i>
                                <p>
                                    Unbilled Time
                                    <?php if ($num_unbilled_tickets || $num_unbilled_expenses || $num_unbilled_trips) {
                                        // "4 billable tickets done, 2 expenses and 1 trip to bill, not invoiced"
                                        $unbilled_parts = array_values(array_filter([
                                            "$num_unbilled_tickets billable ticket" . ($num_unbilled_tickets == 1 ? '' : 's') . ' done',
                                            $num_unbilled_expenses ? "$num_unbilled_expenses expense" . ($num_unbilled_expenses == 1 ? '' : 's') : '',
                                            $num_unbilled_trips ? "$num_unbilled_trips trip" . ($num_unbilled_trips == 1 ? '' : 's') : '',
                                        ]));
                                        $unbilled_last = count($unbilled_parts) > 1 ? array_pop($unbilled_parts) : '';
                                        $unbilled_title = $unbilled_last === '' ? 'Billable tickets done, not invoiced' : implode(', ', $unbilled_parts) . " and $unbilled_last to bill, not invoiced"; ?>
                                        <span class="right badge rounded-pill text-light" title="<?= escapeHtml($unbilled_title) ?>"><?= $num_unbilled_tickets + $num_unbilled_expenses + $num_unbilled_trips ?></span>
                                    <?php } ?>
                                </p>
                            </a>
                        </li>
                    <?php } ?>
                    <li class="nav-item">
                        <a href="/agent/recurring_invoices.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "recurring_invoices.php" || basename($_SERVER["PHP_SELF"]) == "recurring_invoice.php") { echo "active"; } ?>">
                            <i class="nav-icon fas fa-redo-alt"></i>
                            <p>
                                Recurring Invoices
                                <?php if ($num_recurring_invoices) { ?>
                                    <span class="right badge rounded-pill text-light" title="Active Recurring Invoices"><?= number_format(intval($num_recurring_invoices)) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="/agent/contracts.php" class="nav-link <?php if (in_array(basename($_SERVER["PHP_SELF"]), ['contracts.php', 'contract.php', 'contract_document.php'], true)) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-file-contract"></i>
                            <p>
                                Contracts
                                <?php if (!empty($num_contracts_soon)) { ?>
                                    <span class="right badge rounded-pill text-bg-warning" title="Ending or renewing soon"><?= intval($num_contracts_soon) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="/agent/products.php" class="nav-link <?php if (in_array(basename($_SERVER["PHP_SELF"]), ['products.php', 'product.php', 'products_count.php'], true)) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-box-open"></i>
                            <p>
                                Products
                                <?php if (!empty($num_products_reorder)) { ?>
                                    <span class="right badge rounded-pill text-bg-warning" title="To reorder"><?= intval($num_products_reorder) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                <?php } ?>
                <?php if (poLevel() >= 1) {
                    // Purchasing - one entry; To Order, Purchase Orders and Receiving are tabs across its pages (poTabsHtml()).
                    // Its badge is what waits for this agent's approval, otherwise what is waiting to be ordered. ?>
                    <li class="nav-item">
                        <a href="/agent/to_order.php" class="nav-link <?= in_array(basename($_SERVER["PHP_SELF"]), ['to_order.php', 'purchase_orders.php', 'purchase_order.php', 'receiving.php'], true) ? 'active' : '' ?>">
                            <i class="nav-icon fas fa-truck-loading"></i>
                            <p>
                                Purchasing
                                <?php if ($num_purchasing['pending']) { ?>
                                    <span class="right badge rounded-pill text-bg-warning" title="Purchase orders waiting for your approval"><?= intval($num_purchasing['pending']) ?></span>
                                <?php } elseif ($num_purchasing['to_order']) { ?>
                                    <span class="right badge rounded-pill text-light" title="Waiting to go on a purchase order"><?= intval($num_purchasing['to_order']) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                <?php } ?>

                <?php if ($config_module_enable_accounting == 1) { ?>
                    <li class="nav-header mt-3">FINANCE</li>
                    <?php if (lookupUserPermission("module_financial") >= 1) { ?>
                        <li class="nav-item">
                            <a href="/agent/income.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "income.php") { echo "active"; } ?>">
                                <i class="nav-icon fas fa-hand-holding-usd"></i>
                                <p>Income</p>
                            </a>
                        </li>
                        <?php // Recurring expenses are a tab of Expenses ?>
                        <li class="nav-item">
                            <a href="/agent/expenses.php" class="nav-link <?php if (in_array(basename($_SERVER["PHP_SELF"]), ["expenses.php", "recurring_expenses.php", "expense_import.php"], true)) { echo "active"; } ?>">
                                <i class="nav-icon fas fa-shopping-cart"></i>
                                <p>Expenses</p>
                            </a>
                        </li>
                    <?php } ?>
                    <?php // Everyone logs their driving - without Financial access, their own trips
                    if (moduleOn('trips')) { ?>
                        <li class="nav-item">
                            <a href="/agent/trips.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "trips.php") { echo "active"; } ?>">
                                <i class="nav-icon fas fa-route"></i>
                                <p>Trips</p>
                            </a>
                        </li>
                    <?php } ?>
                    <?php // Accounts and Transactions - with Bookkeeping on (Admin > Settings > Modules)
                    if (lookupUserPermission("module_financial") >= 1 && moduleOn('bookkeeping')) { ?>
                        <li class="nav-item">
                            <a href="/agent/accounts.php" class="nav-link <?php if (in_array(basename($_SERVER["PHP_SELF"]), ["accounts.php", "reconcile.php"], true)) { echo "active"; } ?>">
                                <i class="nav-icon fas fa-piggy-bank"></i>
                                <p>Accounts</p>
                            </a>
                        </li>
                        <?php // Transfers are a tab of Transactions ?>
                        <li class="nav-item">
                            <a href="/agent/transactions.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "transactions.php") { echo "active"; } ?>">
                                <i class="nav-icon fas fa-list-alt"></i>
                                <p>Transactions</p>
                            </a>
                        </li>
                    <?php } ?>
                <?php } ?>

                <?php
                // Your own links (Admin > Lists > Custom Links) go under Tools too - with its heading even when Reports isn't shown
                $custom_links = customLinksFor(1);
                $archived_can = archivedCan();
                if (lookupUserPermission("module_reporting") >= 1 || $archived_can || $custom_links) { ?>
                    <li class="nav-header mt-3">TOOLS</li>
                <?php } ?>
                <?php if (lookupUserPermission("module_reporting") >= 1) { ?>
                    <li class="nav-item">
                        <a href="/agent/reports/" class="nav-link">
                            <i class="fas fa-chart-line nav-icon"></i>
                            <p>Reports</p>
                            <i class="fas fa-angle-right nav-icon float-end"></i>
                        </a>
                    </li>
                <?php } ?>
                <?php if ($archived_can) { ?>
                    <!-- What was archived lately, every kind on one list, to restore (agent/archived.php) -->
                    <li class="nav-item">
                        <a href="/agent/archived.php" class="nav-link <?= basename($_SERVER["PHP_SELF"]) == "archived.php" ? "active" : "" ?>">
                            <i class="fas fa-archive nav-icon"></i>
                            <p>Archived</p>
                        </a>
                    </li>
                <?php } ?>
                <?php foreach ($custom_links as $custom_link) {
                    echo customLinkNavItemHtml($custom_link);
                } ?>

            </ul>
        </nav>
        <!-- /.sidebar-menu -->

        <div class="mb-3"></div>

    </div>
    <!-- /.sidebar -->

</aside>
