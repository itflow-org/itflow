<?php

/*
 * Admin > Settings - every settings page at a glance (functions/settings.php),
 * each with how it is set now; the settings that need looking at, at the top;
 * and Find a setting, which searches every setting by its name or what it is
 * for and goes straight to it (js/settings.js).
 */

require_once "includes/inc_all_admin.php";

$company = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT company_name, company_city, company_state, company_country, company_logo, company_locale, company_currency, company_email
    FROM companies WHERE company_id = 1")) ?: [];
$localization = settingsLocalizationArrays();
$themes = settingsThemes();
$on_off = function ($on) {
    return $on ? 'on' : 'off';
};
$days = function ($n) {
    return $n == 1 ? '1 day' : intval($n) . ' days';
};

// How each page is set now - a line or two, and whether it is switched off
$modules_on = array_keys(array_filter([
    'IT documentation' => moduleOn('itdoc'),
    'Ticketing' => moduleOn('ticketing'),
    'Dispatch' => isset($config_module_enable_dispatch) && moduleOn('dispatch'),
    'Invoicing' => moduleOn('accounting'),
    'Bookkeeping' => isset($config_module_enable_bookkeeping) && moduleOn('bookkeeping'),
    'Purchasing' => isset($config_module_enable_purchasing) && moduleOn('purchasing'),
    'Trips' => isset($config_module_enable_trips) && moduleOn('trips'),
    'Calendar' => isset($config_module_enable_calendar) && moduleOn('calendar'),
    'Knowledge Base' => kbOn(),
    'Client portal' => moduleOn('portal'),
]));
$where = array_filter([$company['company_city'] ?? '', $company['company_country'] ?? '']);
$summaries = [
    'company' => escapeHtml($company['company_name'] ?? '') . ($where ? ' · ' . escapeHtml(implode(', ', $where)) : '') . (empty($company['company_logo']) ? ' · <span class="text-warning-emphasis">no logo yet</span>' : '')
        . '<br><span class="itflow-settings-dot theme-' . escapeHtml($config_theme) . '"></span>' . escapeHtml($themes[$config_theme] ?? $config_theme)
        . ' · ' . escapeHtml(implode(' · ', array_filter([$localization['locales'][$company['company_locale'] ?? ''] ?? '', $company['company_currency'] ?? '', $config_timezone]))),
    'ticket' => 'Next ' . escapeHtml($config_ticket_prefix . $config_ticket_next_number) . ' and ' . escapeHtml($config_project_prefix . $config_project_next_number) . ' · email to ticket ' . $on_off($config_ticket_email_parse),
    'quote' => 'Quotes: next ' . escapeHtml($config_quote_prefix . $config_quote_next_number),
    'purchase_order' => 'Purchase orders: ' . (poReady() ? 'next ' . escapeHtml(poSettings()['prefix'] . poSettings()['next']) . ' · approval ' . $on_off(poSettings()['approval']) : 'needs the database update'),
    'invoice' => 'Next ' . escapeHtml($config_invoice_prefix . $config_invoice_next_number) . ' · ' . ($config_default_net_terms ? 'net ' . intval($config_default_net_terms) : 'due on receipt')
        . ($config_default_hourly_rate > 0 ? ' · ' . escapeHtml(billingMoney($config_default_hourly_rate, $session_company_currency)) . ' an hour' : '')
        . (billingDefaults()['after_hours'] > 0 ? ', ' . escapeHtml(billingMoney(billingDefaults()['after_hours'], $session_company_currency)) . ' after hours' : '')
        . '<br>Reminders ' . $on_off(billingReminderRules()['enabled']) . ' · late fees ' . $on_off(floatval($config_invoice_late_fee_percent) > 0)
        . ' · cards ' . $on_off(billingStripeProvider()),
    'mail' => 'Sending ' . ($config_smtp_provider ? 'on' : '<span class="text-danger-emphasis">off</span>') . ' · receiving ' . $on_off($config_imap_provider)
        . (mailQueueSummary()['failed_week'] ? ' · <span class="text-danger-emphasis">' . mailQueueSummary()['failed_week'] . ' failed this week</span>' : ''),
    'security' => 'Devices remembered ' . $days($config_login_remember_me_expire) . (moduleOn('portal') ? ' · two-step for contacts ' . ($config_client_portal_require_mfa ? 'required' : 'optional') : ''),
    'module' => $modules_on ? escapeHtml(implode(', ', $modules_on)) : 'None in use',
];
// Tickets' SLAs and Billing's taxes, on their tiles too
if (moduleOn('ticketing')) {
    $sla_settings = getSlaSettings();
    $sla_days = $sla_settings['business_days'];
    sort($sla_days);
    $day_names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    $sla_day_text = $sla_days && count($sla_days) > 2 && $sla_days === range($sla_days[0], end($sla_days))
        ? $day_names[$sla_days[0]] . '-' . $day_names[end($sla_days)] : implode(', ', array_map(function ($day) use ($day_names) { return $day_names[$day]; }, $sla_days));
    $sla_count = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM slas WHERE sla_archived_at IS NULL"))[0]);
    $summaries['sla'] = 'SLAs: ' . $sla_count . ' · ' . ($sla_days ? escapeHtml($sla_day_text . ', ' . substr((string) $sla_settings['business_hours_start'], 0, 5) . '-' . substr((string) $sla_settings['business_hours_end'], 0, 5)) : 'clocks run around the clock');
}
if (moduleOn('accounting')) {
    $default_tax = taxRow(taxSettings()['default_id']);
    $summaries['tax'] = 'Taxes: ' . ($default_tax ? escapeHtml(taxLabel($default_tax)) . ' to start with' : 'no default rate');
}

// What needs looking at
$attention = [];
if (empty($config_smtp_provider)) {
    $attention[] = ['danger', 'fa-envelope', 'Mail sending is off', 'No email leaves ITFlow - not invoices, reminders, ticket replies or password resets.', 'settings_mail.php?tab=sending#setting=config_smtp_provider', 'Set up sending'];
}
if ($config_ticket_email_parse && $config_module_enable_ticketing && empty($config_imap_provider)) {
    $attention[] = ['warning', 'fa-inbox', 'Email to ticket has no mailbox', 'Turning emails into tickets is on, but no mailbox is set up for ITFlow to read.', 'settings_mail.php?tab=receiving#setting=config_imap_provider', 'Set up receiving'];
}
// The mail queue - email given up on, or a queue that isn't moving (sending off is said above)
$mail_queue = mailQueueSummary();
if ($mail_queue['failed_day']) {
    $attention[] = ['danger', 'fa-envelope-open-text', $mail_queue['failed_day'] . ' email' . ($mail_queue['failed_day'] === 1 ? '' : 's') . ' failed to send',
        'In the last day - out of tries, or turned away for good by the mail server. The Mail Queue says why, and can try again.', 'mail_queue.php?show=failed', 'See why'];
}
$mail_queue_health = mailQueueHealth();
if (!empty($config_smtp_provider) && in_array($mail_queue_health['key'], ['cron_off', 'cron_stopped', 'job_off', 'slow'], true)) {
    $attention[] = [$mail_queue_health['level'], 'fa-inbox', $mail_queue_health['title'], $mail_queue_health['text'], 'mail_queue.php', 'Mail Queue'];
}
// Taking card payments - test keys, an account that is archived or gone, fees not being recorded
if ($config_module_enable_accounting) {
    foreach (paymentProviderProblems() as $problem) {
        $attention[] = $problem;
    }
}
// AI requests failing - and still failing
foreach (aiProblems() as $problem) {
    $attention[] = $problem;
}
if (trim((string) $config_timezone) === '') {
    $attention[] = ['warning', 'fa-clock', 'No timezone', 'Dates and times are in the server\'s timezone until one is picked.', 'settings_company.php#setting=config_timezone', 'Pick one'];
}

$pages = settingsPages();
$groups = settingsGroups();

?>

<div class="itflow-settings">

    <div class="itflow-settings-head">
        <div class="itflow-settings-head-icon"><i class="fas fa-fw fa-sliders-h"></i></div>
        <div class="flex-grow-1 min-w-0">
            <h1 class="h4 mb-1">Settings</h1>
            <p class="text-body-secondary mb-0">How ITFlow is set up, for everyone in it. Your own preferences are under your name, top right.</p>
        </div>
    </div>

    <!-- Find a setting -->
    <div class="itflow-settings-find mb-4" data-settings-find>
        <div class="input-group input-group-lg">
            <span class="input-group-text"><i class="fas fa-fw fa-search"></i></span>
            <input type="search" class="form-control" placeholder="Find a setting - late fee, logo, two-step, timezone..." aria-label="Find a setting" autocomplete="off" data-settings-find-input autofocus>
        </div>
        <div class="list-group itflow-settings-results" data-settings-results hidden></div>
        <script type="application/json" data-settings-index><?= json_encode(settingsSearchIndex(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    </div>

    <?php if ($attention) { ?>
        <div class="mb-4" data-settings-attention>
            <?php foreach ($attention as [$tone, $icon, $title, $text, $url, $action]) { ?>
                <div class="alert alert-<?= $tone ?> d-flex flex-wrap align-items-center gap-3 py-2 mb-2">
                    <i class="fas fa-fw <?= $icon ?>"></i>
                    <div class="itflow-settings-attention-text"><strong><?= escapeHtml($title) ?></strong> - <?= escapeHtml($text) ?></div>
                    <a href="<?= escapeHtml($url) ?>" class="btn btn-sm btn-<?= $tone ?>"><?= escapeHtml($action) ?><i class="fas fa-arrow-right ms-2"></i></a>
                </div>
            <?php } ?>
        </div>
    <?php } ?>

    <?php foreach ($groups as $group_key => $group_title) { ?>
        <section class="mb-4" data-settings-group="<?= $group_key ?>">
            <h2 class="h6 text-uppercase text-body-secondary fw-semibold mb-2"><?= escapeHtml($group_title) ?></h2>
            <div class="itflow-settings-tiles">
                <?php
                $tiles_tabs_shown = [];
                foreach ($pages as $page_key => $page) {
                    // A tab of another menu entry (Log Settings, under Logs) is found by Find a setting, not here
                    if ($page['group'] !== $group_key || !empty($page['under'])) {
                        continue;
                    }
                    // Pages that are tabs of one entry (Billing) - one tile, to the first, with what each has
                    if (!empty($page['tabs'])) {
                        if (isset($tiles_tabs_shown[$page['tabs']])) {
                            continue;
                        }
                        $tiles_tabs_shown[$page['tabs']] = true;
                        $tiles_group = adminNavGroups()[$page['tabs']];
                        $tiles_keys = array_keys(array_filter($pages, function ($other) use ($page) {
                            return ($other['tabs'] ?? '') === $page['tabs'];
                        }));
                        $summaries[$page_key] = implode('<br>', array_filter(array_map(function ($key) use ($summaries, $pages) {
                            return settingsPageAvailable($pages[$key]) ? $summaries[$key] ?? '' : '';
                        }, $tiles_keys)));
                        $page = ['title' => $tiles_group['label'], 'icon' => $tiles_group['icon'], 'about' => $tiles_group['about'] ?? $page['about']]
                            + ($tiles_group['pages'] ? ['url' => $tiles_group['pages'][0]['file']] : []) + $page;
                    }
                    $available = settingsPageAvailable($page); ?>
                    <a href="<?= escapeHtml($available ? $page['url'] : 'settings_module.php') ?>" class="itflow-settings-tile<?= $available ? '' : ' is-off' ?>" data-settings-tile="<?= $page_key ?>"<?= $available ? '' : ' title="Switch it on in Modules"' ?>>
                        <span class="itflow-settings-tile-icon"><i class="fas fa-fw <?= escapeHtml($page['icon']) ?>"></i></span>
                        <span class="min-w-0">
                            <span class="itflow-settings-tile-title"><?= escapeHtml($page['title']) ?></span>
                            <span class="itflow-settings-tile-about"><?= escapeHtml($page['about']) ?></span>
                            <span class="itflow-settings-tile-now" data-settings-now><?= $available ? $summaries[$page_key] : 'Not in use - turned off in Modules' ?></span>
                        </span>
                    </a>
                <?php } ?>
            </div>
        </section>
    <?php } ?>

</div>

<?php
require_once "../includes/footer.php";
