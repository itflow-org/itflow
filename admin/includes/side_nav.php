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
                <li class="nav-header">SETUP</li>
                <?php // Users, roles and API keys, as tabs (adminNavGroups()) ?>
                <?= adminNavGroupItemHtml('users') ?>
                <?php // Tags, categories, asset types and custom links, as tabs (adminNavGroups()) - ticket statuses, SLAs, email rules, taxes and payment methods are tabs of Settings' Tickets and Billing ?>
                <?= adminNavGroupItemHtml('lists') ?>
                <li class="nav-item">
                    <a href="/admin/announcements.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'announcements.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-bullhorn"></i>
                        <p>Announcements</p>
                    </a>
                </li>
                <?php // Every kind of template, and canned responses, as tabs (adminNavGroups()) ?>
                <?= adminNavGroupItemHtml('templates') ?>
                <?php // Payment, AI, texting, RMM, network, phone, warranty and sign-in services, as tabs after an overview (adminNavGroups()) ?>
                <?= adminNavGroupItemHtml('integrations') ?>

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
                <?php // The update, the nightly report and Debug, as tabs (adminNavGroups()) ?>
                <?= adminNavGroupItemHtml('update') ?>
                <li class="nav-item">
                    <a href="/admin/starter_content.php" class="nav-link <?= (basename($_SERVER['PHP_SELF']) == 'starter_content.php' ? 'active' : '') ?>">
                        <i class="nav-icon fas fa-seedling"></i>
                        <p>Starter Content</p>
                    </a>
                </li>

                <!-- SETTINGS Section - the pages are listed in functions/settings.php, as the overview shows them -->
                <?php
                // Not the ones that are a tab of another entry - Log Settings is under Logs, the nightly report on Update
                $settings_nav_pages = array_filter(settingsPages(), function ($settings_nav_page) {
                    return empty($settings_nav_page['under']);
                });
                $settings_nav_current = basename($_SERVER['PHP_SELF']);
                // Open on any of them, a tab of Tickets or Billing too - SLAs, Taxes
                $settings_nav_files = array_column($settings_nav_pages, 'url');
                foreach (array_unique(array_filter(array_column($settings_nav_pages, 'tabs'))) as $settings_nav_tabs) {
                    $settings_nav_files = array_merge($settings_nav_files, array_column(adminNavGroups()[$settings_nav_tabs]['pages'] ?? [], 'file'));
                }
                $settings_nav_open = $settings_nav_current === 'settings.php' || in_array($settings_nav_current, $settings_nav_files, true);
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
                        <?php
                        $settings_nav_tabs_shown = [];
                        foreach ($settings_nav_pages as $settings_nav_page) {
                            if (!settingsPageAvailable($settings_nav_page)) {
                                continue;
                            }
                            // Pages that are tabs of one entry (Billing) - the entry once, lit on any of them
                            $settings_nav_url = $settings_nav_page['url'];
                            $settings_nav_title = $settings_nav_page['title'];
                            $settings_nav_icon = $settings_nav_page['icon'];
                            $settings_nav_active = $settings_nav_current === $settings_nav_url;
                            if (!empty($settings_nav_page['tabs'])) {
                                $settings_nav_group = adminNavGroups()[$settings_nav_page['tabs']] ?? null;
                                if (!$settings_nav_group || !$settings_nav_group['pages'] || isset($settings_nav_tabs_shown[$settings_nav_page['tabs']])) {
                                    continue;
                                }
                                $settings_nav_tabs_shown[$settings_nav_page['tabs']] = true;
                                $settings_nav_url = $settings_nav_group['pages'][0]['file'];
                                $settings_nav_title = $settings_nav_group['label'];
                                $settings_nav_icon = $settings_nav_group['icon'];
                                $settings_nav_active = in_array($settings_nav_current, array_column($settings_nav_group['pages'], 'file'), true);
                            } ?>
                            <li class="nav-item">
                                <a href="/admin/<?= escapeHtml($settings_nav_url) ?>" class="nav-link <?= $settings_nav_active ? 'active' : '' ?>">
                                    <i class="nav-icon fas <?= escapeHtml($settings_nav_icon) ?>"></i>
                                    <p><?= escapeHtml($settings_nav_title) ?></p>
                                </a>
                            </li>
                        <?php } ?>
                    </ul>
                </li>

                <?php
                // Your own links (Admin > Lists > Custom Links), under a heading of their own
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