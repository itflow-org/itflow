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
     * The company's mark: the square logo from Admin > Settings > Company Details - its
     * version for a dark background as it is, or the light one on a light tile - else
     * the wide logo the same way, the tile growing sideways for it rather than shrinking
     * it to a postage stamp, else the company's initials on the theme colour. The name
     * wraps to two lines, then ellipses - the full name is in the tooltip.
     */
    foreach (['square_dark', 'square', 'wide_dark', 'wide'] as $brand_logo_kind) {
        $brand_logo = companyLogos()[$brand_logo_kind];
        if ($brand_logo !== '') {
            break;
        }
    }
    $brand_name = escapeHtml($session_company_name);
    ?>

    <div class="sidebar-brand itflow-brand">
        <a class="brand-link itflow-brand-link" href="<?= $brand_link ?>" title="<?= $brand_name ?>">
            <?php if ($brand_logo !== '') { ?>
                <span class="itflow-brand-mark itflow-brand-mark-logo<?= strpos($brand_logo_kind, 'square') === 0 ? ' is-square' : '' ?><?= substr($brand_logo_kind, -5) === '_dark' ? ' is-dark' : '' ?>">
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

                <?php // Calendar, with Dispatch as its tab - or Dispatch alone with the calendar off (agentNavGroups())
                $nav_calendar = agentNavGroupEntry('calendar', false);
                if ($nav_calendar) { ?>
                    <li class="nav-item">
                        <a href="/agent/<?= $nav_calendar['file'] ?>" class="nav-link <?= agentNavGroupActive('calendar', false) ? 'active' : '' ?>">
                            <i class="nav-icon fas <?= $nav_calendar['icon'] ?>"></i>
                            <p><?= $nav_calendar['label'] ?></p>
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
                    <?php if ($config_module_enable_ticketing == 1 || managerEnabled()) { ?>
                        <li class="nav-header mt-3">SUPPORT</li>
                    <?php } ?>
                    <?php if ($config_module_enable_ticketing == 1) { ?>
                        <li class="nav-item">
                            <?php // Recurring Tickets is a tab of Tickets (agentNavGroups()) ?>
                            <a href="/agent/tickets.php" class="nav-link <?= agentNavGroupActive('tickets') ? 'active' : '' ?>">
                                <i class="nav-icon fas fa-life-ring"></i>
                                <p>
                                    Tickets
                                    <?php if ($num_active_tickets) { ?>
                                        <span class="right badge rounded-pill text-light" title="Open Tickets"><?= number_format(intval($num_active_tickets)) ?></span>
                                    <?php } ?>
                                </p>
                            </a>
                        </li>
                        <?php // Calls, with Texts as its tab - or Texts alone - once a phone system or texting is set up (agentNavGroups())
                        $nav_phone = agentNavGroupEntry('phone', false);
                        if ($nav_phone) {
                            $nav_calls_missed = $nav_phone['file'] === 'calls.php' ? intval(phoneMissedToday()) : 0;
                            $nav_texts_waiting = smsProvider() ? intval(smsInboxWaiting()) : 0;
                            $nav_phone_title = implode(', ', array_filter([
                                $nav_calls_missed ? $nav_calls_missed . ' missed today and not on a ticket' : '',
                                $nav_texts_waiting ? $nav_texts_waiting . ' text' . ($nav_texts_waiting === 1 ? '' : 's') . ' waiting for someone' : '',
                            ])); ?>
                            <li class="nav-item">
                                <a href="/agent/<?= $nav_phone['file'] ?>" class="nav-link <?= agentNavGroupActive('phone', false) ? 'active' : '' ?>">
                                    <i class="nav-icon fas <?= $nav_phone['icon'] ?>"></i>
                                    <p>
                                        <?= $nav_phone['label'] ?>
                                        <?php if ($nav_calls_missed + $nav_texts_waiting) { ?>
                                            <span class="right badge rounded-pill <?= $nav_calls_missed ? 'text-bg-danger' : 'text-bg-warning' ?>" title="<?= escapeHtml(ucfirst($nav_phone_title)) ?>" data-nav-phone-waiting><?= number_format($nav_calls_missed + $nav_texts_waiting) ?></span>
                                        <?php } ?>
                                    </p>
                                </a>
                            </li>
                        <?php } ?>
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
                    <?php // The ITFlow installs this one manages (functions/managed.php) - once config.php turns it on
                    if (managerEnabled()) {
                        [, $nav_managed_offline] = managedNavCounts(); ?>
                        <li class="nav-item">
                            <a href="/agent/managed_instances.php" class="nav-link <?= in_array(basename($_SERVER['PHP_SELF']), ['managed_instances.php', 'managed_instance.php']) ? 'active' : '' ?>">
                                <i class="nav-icon fas fa-network-wired"></i>
                                <p>
                                    Managed Instances
                                    <?php if ($nav_managed_offline) { ?>
                                        <span class="right badge rounded-pill text-bg-danger" title="Not checking in" data-nav-managed-offline><?= number_format($nav_managed_offline) ?></span>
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
                        <?php // Recurring Invoices and Unbilled Time are tabs of Invoices (agentNavGroups()) ?>
                        <a href="/agent/invoices.php" class="nav-link <?= agentNavGroupActive('invoices') ? 'active' : '' ?>">
                            <i class="nav-icon fas fa-file-invoice-dollar"></i>
                            <p>
                                Invoices
                                <?php if ($num_open_invoices) { ?>
                                    <span class="right badge rounded-pill text-light" title="Open Invoices"><?= number_format(intval($num_open_invoices)) ?></span>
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
                            <a href="/agent/payments.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "payments.php") { echo "active"; } ?>">
                                <i class="nav-icon fas fa-hand-holding-usd"></i>
                                <p>Payments</p>
                            </a>
                        </li>
                    <?php } ?>
                    <?php // Expenses, with Recurring and Trips as its tabs - Trips alone without Financial access, as everyone logs their driving (agentNavGroups())
                    $nav_expenses = agentNavGroupEntry('expenses', false);
                    if ($nav_expenses) { ?>
                        <li class="nav-item">
                            <a href="/agent/<?= $nav_expenses['file'] ?>" class="nav-link <?= agentNavGroupActive('expenses', false) ? 'active' : '' ?>">
                                <i class="nav-icon fas <?= $nav_expenses['icon'] ?>"></i>
                                <p><?= $nav_expenses['label'] ?></p>
                            </a>
                        </li>
                    <?php } ?>
                    <?php // Accounts, with Transactions as its tab (agentNavGroups()) - with Bookkeeping on (Admin > Settings > Modules)
                    if (lookupUserPermission("module_financial") >= 1 && moduleOn('bookkeeping')) { ?>
                        <li class="nav-item">
                            <a href="/agent/accounts.php" class="nav-link <?= agentNavGroupActive('accounts') ? 'active' : '' ?>">
                                <i class="nav-icon fas fa-piggy-bank"></i>
                                <p>Accounts</p>
                            </a>
                        </li>
                    <?php } ?>
                <?php } ?>

                <?php
                // Your own links (Admin > Lists > Custom Links) go under Tools too - with its heading even when Reports isn't shown
                $custom_links = customLinksFor(1);
                $archived_can = archivedCan();
                $nav_timesheets = agentNavGroupEntry('timesheets', false);
                if (lookupUserPermission("module_reporting") >= 1 || $archived_can || $custom_links || $nav_timesheets) { ?>
                    <li class="nav-header mt-3">TOOLS</li>
                <?php } ?>
                <?php if ($nav_timesheets) {
                    // Timesheets, with Team as its tab (agentNavGroups()) - the badge is what waits for this agent's approval
                    $nav_timesheets_waiting = timesheetLevel() >= 1 || timesheetMyReports() ? timesheetWaitingCount() : 0; ?>
                    <li class="nav-item">
                        <a href="/agent/<?= $nav_timesheets['file'] ?>" class="nav-link <?= agentNavGroupActive('timesheets', false) ? 'active' : '' ?>">
                            <i class="nav-icon fas fa-business-time"></i>
                            <p>
                                Timesheets
                                <?php if ($nav_timesheets_waiting) { ?>
                                    <span class="right badge rounded-pill text-bg-warning" title="Waiting for your approval"><?= intval($nav_timesheets_waiting) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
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
