<!-- Main Sidebar Container -->
<aside class="app-sidebar shadow d-print-none" data-bs-theme="dark">
    <div class="sidebar-brand">
        <a class="brand-link" href="/agent/<?= escapeHtml($config_start_page) ?>">
            <i class="fas fa-arrow-left me-2"></i>
            <span class="brand-text h6 mb-0">Back | <strong>Administration</strong></span>
        </a>
    </div>

    <!-- Sidebar -->
    <div class="sidebar-wrapper">
        <!-- Sidebar Menu -->
        <nav>
            <ul class="nav nav-pills sidebar-menu flex-column mt-2" data-lte-toggle="treeview" data-accordion="false">
                <?php if (gettingStartedReady()) {
                    $nav_getting_started = gettingStartedProgress(); ?>
                    <li class="nav-item">
                        <a href="/admin/getting_started.php" class="nav-link" data-nav-getting-started>
                            <i class="nav-icon fas fa-flag-checkered"></i>
                            <p>
                                Get Started
                                <?php if (!$nav_getting_started['finished']) { ?>
                                    <span class="right badge rounded-pill text-light" title="Steps done or skipped"><?= number_format(intval($nav_getting_started['done'])) ?>/<?= $nav_getting_started['total'] ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                <?php } ?>
                <li class="nav-header">ACCESS</li>
                <li class="nav-item">
                    <a href="/admin/users.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "users.php") {echo "active";} ?>">
                        <i class="nav-icon fas fa-users"></i>
                        <p>Users</p>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/admin/roles.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "roles.php") {echo "active";} ?>">
                        <i class="nav-icon fas fa-user-shield"></i>
                        <p>Roles</p>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/admin/api_keys.php" class="nav-link <?php if (basename($_SERVER["PHP_SELF"]) == "api_keys.php") {echo "active";} ?>">
                        <i class="nav-icon fas fa-key"></i>
                        <p>API Keys</p>
                    </a>
                </li>

                <li class="nav-header">LISTS & TEMPLATES</li>
                <li class="nav-item">
                    <a href="/admin/tags.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'tags.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-tags"></i>
                        <p>Tags</p>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/admin/categories.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'categories.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-list-ul"></i>
                        <p>Categories</p>
                    </a>
                </li>
                <?php if ($config_module_enable_itdoc) { ?>
                    <li class="nav-item">
                        <a href="/admin/asset_types.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'asset_types.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-layer-group"></i>
                            <p>Asset Types</p>
                        </a>
                    </li>
                <?php } ?>
                <?php if ($config_module_enable_accounting) { ?>
                    <li class="nav-item">
                        <a href="/admin/tax_rates.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'tax_rates.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-balance-scale"></i>
                            <p>Taxes</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="/admin/payment_methods.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'payment_methods.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-hand-holding-usd"></i>
                            <p>Payment Methods</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="/admin/labor_costs.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'labor_costs.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-user-tag"></i>
                            <p>Labor Costs</p>
                        </a>
                    </li>
                <?php } ?>
                <?php if ($config_module_enable_ticketing) { ?>
                    <li class="nav-item">
                        <a href="/admin/ticket_statuses.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'ticket_statuses.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-info-circle"></i>
                            <p>Ticket Statuses</p>
                        </a>
                    </li>
                <?php } ?>
                <?php if ($config_module_enable_ticketing) { ?>
                    <li class="nav-item">
                        <a href="/admin/sla.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'sla.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-stopwatch"></i>
                            <p>SLAs</p>
                        </a>
                    </li>
                <?php } ?>
                <?php if ($config_module_enable_ticketing && mailRouteReady()) { ?>
                    <li class="nav-item">
                        <a href="/admin/email_routing_rules.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'email_routing_rules.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-route"></i>
                            <p>Email Routing</p>
                        </a>
                    </li>
                <?php } ?>
                <?php if ($config_module_enable_ticketing && mailIgnoreReady()) { ?>
                    <li class="nav-item">
                        <a href="/admin/email_ignored_senders.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'email_ignored_senders.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-eye-slash"></i>
                            <p>Ignored Senders</p>
                        </a>
                    </li>
                <?php } ?>
                <li class="nav-item">
                    <a href="/admin/agent_banners.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'agent_banners.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-bullhorn"></i>
                        <p>Agent Banners</p>
                    </a>
                </li>
                <?php // Every kind of template, and canned responses, as tabs (adminNavGroups()) ?>
                <?= adminNavGroupItemHtml('templates') ?>

                <li class="nav-header">INTEGRATIONS</li>
                <?php if ($config_module_enable_accounting) { ?>
                    <li class="nav-item">
                        <a href="/admin/payment_providers.php"
                           class="nav-link <?= (in_array(basename($_SERVER['PHP_SELF']), ['payment_providers.php', 'saved_payment_methods.php']) ? 'active' : '') ?>">
                            <i class="nav-icon far fa-credit-card"></i>
                            <p>Payment Providers</p>
                        </a>
                    </li>
                <?php } ?>
                <li class="nav-item">
                    <a href="/admin/ai_providers.php"
                    class="nav-link <?= (in_array(basename($_SERVER['PHP_SELF']), ['ai_providers.php', 'ai_models.php', 'ai_usage.php']) ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-robot"></i>
                        <p>AI Providers</p>
                    </a>
                </li>
                <?php // Its setup, and the texts sent and received once it's set up (adminNavGroups()) ?>
                <?= adminNavGroupItemHtml('text') ?>
                <?php // A provider's clients page is its family's - a network platform's sites are under Network Platforms
                $nav_rmm_page = basename($_SERVER['PHP_SELF']);
                $nav_rmm_family = $nav_rmm_page === 'rmm_clients.php' && function_exists('rmmFamily') ? rmmFamily(rmmProviderRow($_GET['provider_id'] ?? 0) ?? '') : ''; ?>
                <li class="nav-item">
                    <a href="/admin/rmm_providers.php"
                    class="nav-link <?= ($nav_rmm_page === 'rmm_providers.php' || ($nav_rmm_page === 'rmm_clients.php' && $nav_rmm_family !== 'network') ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-laptop-medical"></i>
                        <p>RMM Providers</p>
                    </a>
                </li>
                <?php if ($config_module_enable_itdoc) { // What a platform brings in are assets ?>
                <li class="nav-item">
                    <a href="/admin/network_platforms.php"
                    class="nav-link <?= ($nav_rmm_page === 'network_platforms.php' || ($nav_rmm_page === 'rmm_clients.php' && $nav_rmm_family === 'network') ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-network-wired"></i>
                        <p>Network Platforms</p>
                    </a>
                </li>
                <?php } ?>
                <li class="nav-item">
                    <a href="/admin/phone_systems.php"
                    class="nav-link <?= (in_array(basename($_SERVER['PHP_SELF']), ['phone_systems.php', 'phone_domains.php']) ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-phone-volume"></i>
                        <p>Phone Systems</p>
                    </a>
                </li>
                <?php // Asset warranties from Dell, HP and Lenovo (functions/warranty.php) - with IT documentation ?>
                <?= adminNavGroupItemHtml('warranty') ?>
                <li class="nav-item">
                    <a href="/admin/identity_providers.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'identity_providers.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-id-badge"></i>
                        <p>Identity Providers</p>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/admin/custom_links.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'custom_links.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-external-link-alt"></i>
                        <p>Custom Links</p>
                    </a>
                </li>

                <!-- One ITFlow managing others (functions/managed.php) - each side only when config.php turns it on -->
                <?php if (managerEnabled() || managedEnabled()) { ?>
                    <li class="nav-header">MANAGEMENT</li>
                <?php } ?>

                <?php if (managerEnabled()) { ?>
                    <li class="nav-item">
                        <a href="/admin/managed_instances.php" class="nav-link <?= (in_array(basename($_SERVER['PHP_SELF']), ['managed_instances.php', 'managed_instance.php']) ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-network-wired"></i>
                            <p>
                                Managed Instances
                                <?php $nav_managed_offline = managedOfflineCount(); ?>
                                <?php if ($nav_managed_offline) { ?>
                                    <span class="right badge rounded-pill text-bg-danger" title="Not checking in" data-nav-managed-offline><?= number_format(intval($nav_managed_offline)) ?></span>
                                <?php } ?>
                            </p>
                        </a>
                    </li>
                <?php } ?>
                <?php if (managedEnabled()) { ?>
                    <li class="nav-item">
                        <a href="/admin/managed_by.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'managed_by.php' ? 'active' : '') ?>">
                            <i class="nav-icon fas fa-handshake"></i>
                            <p>Managed By</p>
                        </a>
                    </li>
                <?php } ?>

                <li class="nav-header">MAINTENANCE</li>

                <li class="nav-item">
                    <a href="/admin/cron.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'cron.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-clock"></i>
                        <p>Cron</p>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/admin/mail_queue.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'mail_queue.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-inbox"></i>
                        <p>
                            Mail Queue
                            <?php $nav_mail_failed = mailQueueSummary()['failed_week']; ?>
                            <?php if ($nav_mail_failed) { ?>
                                <span class="right badge rounded-pill text-bg-danger" title="Failed to send in the last week" data-nav-mail-failed><?= number_format(intval($nav_mail_failed)) ?></span>
                            <?php } ?>
                        </p>
                    </a>
                </li>
                <?php // Audit logs, sign-ins and app logs, as tabs (adminNavGroups()) ?>
                <?= adminNavGroupItemHtml('logs') ?>
                <li class="nav-item">
                    <a href="/admin/backup.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'backup.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-cloud-upload-alt"></i>
                        <p>Backup</p>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/admin/debug.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'debug.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-bug"></i>
                        <p>Debug</p>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/admin/update.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'update.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-download"></i>
                        <p>Update</p>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/admin/starter_content.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'starter_content.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-seedling"></i>
                        <p>Starter Content</p>
                    </a>
                </li>

                <!-- SETTINGS Section - the pages are listed in functions/settings.php, as the overview shows them -->
                <?php
                // Not the ones that are a tab of another entry - Log Settings is under Logs
                $settings_nav_pages = array_filter(settingsPages(), function ($settings_nav_page) {
                    return empty($settings_nav_page['under']);
                });
                $settings_nav_current = basename($_SERVER['PHP_SELF']);
                $settings_nav_open = $settings_nav_current === 'settings.php' || in_array($settings_nav_current, array_column($settings_nav_pages, 'url'), true);
                ?>
                <li class="nav-item mt-2 <?= $settings_nav_open ? 'menu-open' : '' ?>">
                    <a href="#" class="nav-link">
                        <p>
                            SETTINGS
                            <i class="right fas fa-angle-left"></i>
                        </p>
                    </a>
                    <ul class="nav nav-treeview">
                        <li class="nav-item">
                            <a href="/admin/settings.php" class="nav-link <?= $settings_nav_current === 'settings.php' ? 'active' : '' ?>">
                                <i class="nav-icon fas fa-sliders-h"></i>
                                <p>Overview</p>
                            </a>
                        </li>
                        <?php foreach ($settings_nav_pages as $settings_nav_page) {
                            if (!settingsPageAvailable($settings_nav_page)) {
                                continue;
                            } ?>
                            <li class="nav-item">
                                <a href="/admin/<?= escapeHtml($settings_nav_page['url']) ?>" class="nav-link <?= $settings_nav_current === $settings_nav_page['url'] ? 'active' : '' ?>">
                                    <i class="nav-icon fas <?= escapeHtml($settings_nav_page['icon']) ?>"></i>
                                    <p><?= escapeHtml($settings_nav_page['title']) ?></p>
                                </a>
                            </li>
                        <?php } ?>
                    </ul>
                </li>

                <?php
                // Your own links (Admin > Custom Links), under a heading of their own
                $custom_links = customLinksFor(4);
                if ($custom_links) { ?>
                    <li class="nav-header">LINKS</li>
                <?php }
                foreach ($custom_links as $custom_link) {
                    echo customLinkNavItemHtml($custom_link);
                } ?>

            </ul>
        </nav>
        <!-- /.sidebar-menu -->
        <div class="mb-3"></div>
    </div>
    <!-- /.sidebar -->
</aside>