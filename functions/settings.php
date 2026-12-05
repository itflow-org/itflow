<?php

/*
 * Admin > Settings - every settings page, every setting on them, and the
 * frame the pages are drawn in.
 *
 * settingsPages() is the list of pages: the Settings menu, the overview
 * (admin/settings.php) and each page's header come from it. settingsFields()
 * is every setting on them - its label, page and what else it might be
 * searched for by - which Find a setting searches, and which the audit log
 * names a change by. A page draws its fields with the settings*() helpers
 * below, so a field has its label, its place to say what is wrong, and an
 * anchor (#setting=<name>, js/settings.js) the search can take you to.
 *
 * Saving: a handler checks what it was sent; with something wrong it calls
 * settingsRefuse(), which sends the page back with what was typed and what is
 * wrong beside each field. All right, settingsSave() writes only what changed
 * and logs it - "Next number 4021 -> 4100" - and says so.
 */

/* The groups the pages are shown in, in order. */
function settingsGroups() {
    return [
        'company' => 'Your company',
        'work' => 'Work',
        'email' => 'Email and notifications',
        'access' => 'Sign-in and access',
        'system' => 'System',
    ];
}

/*
 * Every settings page - its group, title, icon, address, what it is for, and
 * the module it belongs to (hidden from the menu while that is off). One with
 * 'under' is a tab of that admin menu entry (adminNavGroups()) instead - not
 * in the Settings menu or overview, but still found by Find a setting.
 */
function settingsPages() {
    return [
        'company' => ['group' => 'company', 'title' => 'Company Details', 'icon' => 'fa-briefcase', 'url' => 'settings_company.php',
            'about' => 'Your company as it shows on invoices, quotes and emails - its name, address, contact details and logo.'],
        'localization' => ['group' => 'company', 'title' => 'Localization', 'icon' => 'fa-globe', 'url' => 'settings_localization.php',
            'about' => 'The language dates and numbers are written in, the currency you bill in, and your timezone.'],
        'theme' => ['group' => 'company', 'title' => 'Theme', 'icon' => 'fa-paint-brush', 'url' => 'settings_theme.php',
            'about' => 'The color of the top bar, links, buttons and highlights, and the icon on the browser tab.'],
        'default' => ['group' => 'work', 'title' => 'Defaults', 'icon' => 'fa-cogs', 'url' => 'settings_default.php',
            'about' => 'Where ITFlow opens, what a client is billed on without a contract, and what new payments, expenses and transfers start with.'],
        'ticket' => ['group' => 'work', 'title' => 'Tickets', 'icon' => 'fa-life-ring', 'url' => 'settings_ticket.php', 'module' => 'ticketing',
            'about' => 'How tickets are numbered, made from email, timed, billed and closed.'],
        'project' => ['group' => 'work', 'title' => 'Projects', 'icon' => 'fa-project-diagram', 'url' => 'settings_project.php', 'module' => 'ticketing',
            'about' => 'How projects are numbered.'],
        'quote' => ['group' => 'work', 'title' => 'Quotes', 'icon' => 'fa-comment-dollar', 'url' => 'settings_quote.php', 'module' => 'accounting',
            'about' => 'How quotes are numbered, what goes at the foot of them, and who hears when one is answered.'],
        'invoice' => ['group' => 'work', 'title' => 'Invoices and Billing', 'icon' => 'fa-file-invoice-dollar', 'url' => 'settings_invoice.php', 'module' => 'accounting',
            'about' => 'Invoice numbering, late fees, reminders and statements, and how time, expenses and trips are billed.'],
        'purchase_order' => ['group' => 'work', 'title' => 'Purchase Orders', 'icon' => 'fa-file-signature', 'url' => 'settings_purchase_order.php', 'module' => 'purchasing',
            'about' => 'How purchase orders are numbered, and whether one needs approving before it is ordered.'],
        'kb' => ['group' => 'work', 'title' => 'Knowledge Base', 'icon' => 'fa-book', 'url' => 'settings_kb.php', 'module' => 'kb',
            'about' => 'Whether the public help center is open - the articles anyone can read, for anyone with the link.'],
        'mail' => ['group' => 'email', 'title' => 'Mail', 'icon' => 'fa-envelope', 'url' => 'settings_mail.php',
            'about' => 'The mailboxes ITFlow sends from and reads tickets from, the names emails come from, and tests.'],
        'notification' => ['group' => 'email', 'title' => 'Notifications', 'icon' => 'fa-bell', 'url' => 'settings_notification.php',
            'about' => 'Which alerts ITFlow raises, what it tells your agents about their tickets, and which emails and texts clients get.'],
        'security' => ['group' => 'access', 'title' => 'Security', 'icon' => 'fa-shield-alt', 'url' => 'settings_security.php',
            'about' => 'The sign-in page, two-step sign-in, passkeys, failed sign-ins, API keys and shared links.'],
        'client_portal' => ['group' => 'access', 'title' => 'Client Portal', 'icon' => 'fa-user-shield', 'url' => 'settings_client_portal.php', 'module' => 'portal',
            'about' => 'How your clients\' contacts sign in to the portal, and the announcements they see there.'],
        'module' => ['group' => 'system', 'title' => 'Modules', 'icon' => 'fa-cube', 'url' => 'settings_module.php',
            'about' => 'The parts of ITFlow in use - IT documentation, ticketing, invoicing, the calendar, the Knowledge Base and the client portal, and the parts that come with them - and white-labelling.'],
        'logs' => ['group' => 'system', 'title' => 'Log Settings', 'icon' => 'fa-scroll', 'url' => 'settings_logs.php', 'under' => 'logs',
            'about' => 'How long the audit log and app logs are kept, and sending them on to a syslog server or SIEM.'],
        'warranty' => ['group' => 'system', 'title' => 'Warranty Lookup', 'icon' => 'fa-shield-alt', 'url' => 'settings_warranty.php', 'under' => 'warranty', 'module' => 'itdoc',
            'about' => 'An asset\'s warranty and purchase dates filled in from its serial number - asked of Dell, HP and Lenovo.'],
        'telemetry' => ['group' => 'system', 'title' => 'Telemetry', 'icon' => 'fa-satellite-dish', 'url' => 'settings_telemetry.php',
            'about' => 'Whether ITFlow tells the ITFlow project, each night, how it is being used.'],
    ];
}

/* Whether a page's module is in use - a page for one that is off is hidden from the menu, and shown faded on the overview. */
function settingsPageAvailable(array $page) {
    return empty($page['module']) || moduleOn($page['module']);
}

/*
 * Whether a part of ITFlow is in use (Admin > Settings > Modules) - itdoc,
 * ticketing, accounting, portal, and purchasing, bookkeeping, dispatch, trips,
 * calendar and kb (the Knowledge Base). Purchasing, bookkeeping and trips come with invoicing and
 * dispatch with ticketing, so each is off while that is. Before the database
 * update that adds a switch, what it switches is on, as it was.
 */
function moduleOn($module) {
    $on = function ($column) {
        return intval($GLOBALS[$column] ?? 1) === 1;
    };
    switch ($module) {
        case 'portal':
            return $on('config_client_portal_enable');
        case 'dispatch':
            return $on('config_module_enable_ticketing') && $on('config_module_enable_dispatch');
        case 'purchasing':
        case 'bookkeeping':
        case 'trips':
            return $on('config_module_enable_accounting') && $on("config_module_enable_$module");
    }
    return $on("config_module_enable_$module");
}

/*
 * What a page, window or API call says when its module is off - or, for one
 * that comes with another, when that one is off.
 */
function moduleOffText($module) {
    $names = ['dispatch' => 'Dispatch is', 'bookkeeping' => 'Bookkeeping is', 'trips' => 'Trips are', 'calendar' => 'The calendar is', 'purchasing' => 'Purchasing is', 'kb' => 'The Knowledge Base is',
        'itdoc' => 'IT documentation is', 'ticketing' => 'Ticketing is', 'accounting' => 'Invoicing and accounting are', 'portal' => 'The client portal is'];
    $comes_with = ['dispatch' => 'ticketing', 'bookkeeping' => 'accounting', 'trips' => 'accounting', 'purchasing' => 'accounting'];
    $parent = $comes_with[$module] ?? '';
    if ($parent && !moduleOn($parent)) {
        return preg_replace('/ (is|are)$/', '', $names[$module]) . ' come' . ($module === 'trips' ? '' : 's') . ' with ' . ($parent === 'ticketing' ? 'ticketing' : 'invoicing')
            . ', which is switched off - an admin switches it on in Admin > Settings > Modules.';
    }
    return ($names[$module] ?? 'That is') . ' switched off - an admin switches ' . (in_array($module, ['trips', 'accounting'], true) ? 'them' : 'it') . ' on in Admin > Settings > Modules.';
}

/*
 * The pages, windows, portal pages and guest pages of each part of ITFlow that can be
 * switched off, from the app's folder - one ending in / is a whole folder. Asked for
 * while its part is off, any of them is turned away (moduleRequestGuard()), whatever
 * led there: a bookmark, an old email, a link left on another page. A report's parts
 * are its 'feature's in reportCatalog().
 */
function modulePaths() {
    return [
        'ticketing' => [
            'agent/tickets.php', 'agent/ticket.php', 'agent/ticket_attachment.php',
            'agent/recurring_tickets.php', 'agent/projects.php', 'agent/project.php', 'agent/email_unprocessed.php', 'agent/canned_response_file.php',
            'agent/modals/ticket/', 'agent/modals/recurring_ticket/', 'agent/modals/project/', 'agent/modals/email_unprocessed/', 'agent/modals/phone/phone_call_ticket.php',
            'agent/modals/asset/asset_bulk_add_ticket.php', 'agent/modals/client/client_bulk_add_ticket.php', 'agent/modals/sms/sms_ticket_open.php',
            'agent/modals/invoice/invoice_add_ticket.php', 'agent/modals/kb/kb_article_from_ticket.php',
            'agent/modals/top_nav_tickets_modal.php',
            'admin/ticket_statuses.php', 'admin/ticket_templates.php', 'admin/ticket_template.php', 'admin/project_templates.php', 'admin/project_template.php',
            'admin/settings_ticket.php', 'admin/settings_project.php', 'admin/sla.php', 'admin/canned_responses.php', 'admin/email_routing_rules.php',
            'admin/email_ignored_senders.php',
            'admin/modals/ticket_status/', 'admin/modals/ticket_template/', 'admin/modals/project_template/', 'admin/modals/sla/', 'admin/modals/canned_response/',
            'admin/modals/email_routing_rule/', 'admin/modals/email_ignored_sender/', 'admin/modals/ticket_mail/',
            'client/tickets.php', 'client/ticket.php', 'client/ticket_add.php', 'client/ticket_view_all.php', 'client/ticket_attachment.php',
            'guest/guest_view_ticket.php', 'guest/guest_ticket_attachment.php', 'guest/guest_approve_ticket_task.php',
        ],
        'dispatch' => ['agent/dispatch.php'],
        'itdoc' => [
            'agent/assets.php', 'agent/asset.php', 'agent/credentials.php', 'agent/networks.php', 'agent/network.php', 'agent/racks.php', 'agent/rack.php',
            'agent/certificates.php', 'agent/domains.php', 'agent/software.php', 'agent/license.php', 'agent/services.php', 'agent/service.php',
            'agent/files.php', 'agent/document.php', 'agent/document_edit.php', 'agent/shares.php', 'agent/modals/share/',
            'agent/modals/invoice/invoice_assets.php',
            'agent/modals/asset/', 'agent/modals/credential/', 'agent/modals/network/', 'agent/modals/rack/', 'agent/modals/certificate/', 'agent/modals/domain/',
            'agent/modals/software/', 'agent/modals/service/', 'agent/modals/document/', 'agent/modals/file/', 'agent/modals/folder/',
            'admin/asset_types.php', 'admin/document_templates.php', 'admin/document_template.php', 'admin/software_templates.php', 'admin/software_template.php',
            'admin/vendor_templates.php', 'admin/vendor_template.php', 'admin/network_platforms.php', 'admin/settings_warranty.php',
            'admin/modals/asset_type/', 'admin/modals/document_template/', 'admin/modals/software_template/', 'admin/modals/vendor_template/',
            'client/assets.php', 'client/asset.php', 'client/licenses.php', 'client/domains.php', 'client/certificates.php', 'client/documents.php',
            'client/document.php', 'client/document_add.php', 'client/file.php',
            'guest/share.php', 'guest/guest_view_item.php',
        ],
        'accounting' => [
            'agent/quotes.php', 'agent/quote.php', 'agent/invoices.php', 'agent/invoice.php', 'agent/recurring_invoices.php', 'agent/recurring_invoice.php',
            'agent/income.php', 'agent/income_import.php', 'agent/expenses.php', 'agent/expense_import.php', 'agent/expense_receipt.php', 'agent/recurring_expenses.php',
            'agent/products.php', 'agent/product.php', 'agent/products_count.php', 'agent/products_reprice.php', 'agent/unbilled_time.php',
            'agent/contracts.php', 'agent/contract.php', 'agent/contract_document.php',
            'agent/modals/quote/', 'agent/modals/invoice/', 'agent/modals/recurring_invoice/', 'agent/modals/payment/', 'agent/modals/revenue/', 'agent/modals/income/',
            'agent/modals/expense/', 'agent/modals/recurring_expense/', 'agent/modals/product/', 'agent/modals/billing/', 'agent/modals/contract/',
            'agent/modals/client/client_bulk_add_contract.php', 'agent/modals/client/client_contract_pick.php', 'agent/modals/client/client_credit_add.php',
            'agent/modals/client/client_statement.php',
            'admin/payment_methods.php', 'admin/payment_providers.php', 'admin/tax_rates.php', 'admin/labor_costs.php', 'admin/settings_invoice.php',
            'admin/settings_quote.php', 'admin/saved_payment_methods.php', 'admin/contract_templates.php',
            'admin/modals/payment_method/', 'admin/modals/payment_provider/', 'admin/modals/tax/', 'admin/modals/labor_cost/', 'admin/modals/contract_template/',
            'client/invoices.php', 'client/invoice.php', 'client/unpaid_invoices.php', 'client/pay.php', 'client/quotes.php', 'client/quote.php',
            'client/recurring_invoices.php', 'client/recurring_invoice.php', 'client/contracts.php', 'client/contract.php', 'client/payments.php',
            'client/receipt.php', 'client/statement.php', 'client/saved_payment_methods.php', 'client/pdf.php',
            'guest/guest_view_invoice.php', 'guest/guest_view_quote.php', 'guest/guest_view_contract.php', 'guest/guest_pay_invoice_stripe.php',
            'guest/guest_pay_setup_stripe_customer.php', 'guest/guest_autopay.php', 'guest/guest_card_update.php',
        ],
        'purchasing' => ['agent/to_order.php', 'agent/purchase_orders.php', 'agent/purchase_order.php', 'agent/receiving.php', 'agent/modals/purchasing/',
            'admin/settings_purchase_order.php'],
        'bookkeeping' => ['agent/accounts.php', 'agent/reconcile.php', 'agent/transactions.php', 'agent/transfers.php',
            'agent/modals/account/', 'agent/modals/transfer/', 'agent/modals/transaction/'],
        'trips' => ['agent/trips.php', 'agent/modals/trip/'],
        'calendar' => ['agent/calendar.php', 'agent/modals/calendar/'],
        'kb' => ['agent/kb.php', 'agent/kb_article.php', 'agent/kb_file.php', 'agent/modals/kb/', 'admin/settings_kb.php',
            'client/kb.php', 'client/kb_article.php', 'client/kb_file.php'],
        'portal' => ['admin/settings_client_portal.php', 'admin/modals/portal_announcement/', 'admin/modals/portal_user/'],
    ];
}

/*
 * The parts of ITFlow a file (its path from the app's folder) belongs to - none, one,
 * or several (the Mileage report is accounting's and trips'). A report's are its
 * 'feature's in reportCatalog().
 */
function moduleForPath($path) {
    $path = ltrim(str_replace('\\', '/', (string) $path), '/');
    $found = [];
    foreach (modulePaths() as $module => $paths) {
        foreach ($paths as $own) {
            if ($path === $own || (str_ends_with($own, '/') && str_starts_with($path, $own))) {
                $found[] = $module;
                break;
            }
        }
    }
    if (preg_match('#^agent/reports/([a-z0-9_]+)\.php$#', $path, $m) && function_exists('reportFind') && ($report = reportFind($m[1]))) {
        $found = array_merge($found, $report['feature'] ?? []);
    }
    return array_values(array_unique($found));
}

/*
 * A link to a record of a part of ITFlow - an <a> while it is on, the same words in a <span> while it is
 * switched off, so a page that mentions a ticket or an invoice still names it but has nothing to open.
 * $href and $attrs (class, title) are HTML already; $inner_html is the link's content.
 */
function moduleLink($module, $href, $inner_html, $attrs = '') {
    $attrs = trim((string) $attrs);
    if (!moduleOn($module)) {
        return '<span' . ($attrs !== '' ? " $attrs" : '') . '>' . $inner_html . '</span>';
    }
    return '<a href="' . $href . '"' . ($attrs !== '' ? " $attrs" : '') . '>' . $inner_html . '</a>';
}

/*
 * The module switches, for what runs without includes/load_global_settings.php - the API, the sign-in page.
 * Read from the settings row once; a page that loaded the settings has them already.
 */
function moduleSwitchesLoad() {
    global $mysqli;
    if (isset($GLOBALS['config_module_enable_itdoc'])) {
        return;
    }
    foreach (mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM settings WHERE company_id = 1")) ?: [] as $column => $value) {
        if (str_starts_with($column, 'config_module_enable_') || $column === 'config_client_portal_enable') {
            $GLOBALS[$column] = intval($value);
        }
    }
}

/** Is that file in a part of ITFlow that is switched off? */
function modulePathOff($path) {
    foreach (moduleForPath($path) as $module) {
        if (!moduleOn($module)) {
            return true;
        }
    }
    return false;
}

/*
 * Turn away a request for a page or window of a part of ITFlow that is switched off
 * (modulePaths()). Every agent, admin and report page and window passes through it in
 * includes/check_login.php, the portal's in client/includes/check_login.php, and the
 * guest pages in guest/includes/inc_all_guest.php.
 */
function moduleRequestGuard($path = null) {
    $path = ltrim(str_replace('\\', '/', (string) ($path ?? ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    foreach (moduleForPath($path) as $module) {
        if (!moduleOn($module)) {
            moduleRefuse($module, $path);
        }
    }
}

/*
 * Say a part of ITFlow is switched off in the shape that was asked for, and stop - in
 * the window for a window, on the page the agent came from (or the dashboard, or for an
 * admin page the Modules settings) for a page, on the portal's home for a contact, and
 * a plain page for someone with a link. As permissionRefuse() (functions/auth.php) does
 * for a role.
 */
function moduleRefuse($module, $path = '') {
    $message = moduleOffText($module);
    $path = ltrim((string) $path, '/');

    // A window (agent/modals/, admin/modals/) - its own window says so
    if (str_contains($path, '/modals/')) {
        while (ob_get_level()) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['content' => '<div class="modal-header bg-dark"><h5 class="modal-title"><i class="fas fa-fw fa-power-off me-2"></i>Switched off</h5>'
            . '<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            . '<div class="modal-body"><p class="mb-0">' . escapeHtml($message) . '</p></div>'
            . '<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button></div>']);
        exit;
    }

    // Someone with a link - an invoice, quote or ticket sent to a client - no settings talk
    if (str_starts_with($path, 'guest/')) {
        http_response_code(404);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Not available</title></head>'
            . '<body style="font-family: system-ui, sans-serif; max-width: 34rem; margin: 15vh auto; padding: 0 1rem; text-align: center; color: #333">'
            . '<h1 style="font-size: 1.4rem">This link isn\'t available</h1><p>Get in touch with us if you need what it was for.</p></body></html>';
        exit;
    }

    // A client's contact in the portal - its home
    if (str_starts_with($path, 'client/')) {
        flashAlert('That part of the portal isn\'t available.', 'error');
        redirect('/client/index.php');
    }

    // An agent - back where they came from when that is still on, else the dashboard (an admin page: Modules)
    flashAlert($message, 'error');
    $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $back_path = (string) parse_url($back, PHP_URL_PATH);
    $here = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $back_ok = $back !== '' && parse_url($back, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)
        && $back_path !== $here && !modulePathOff(ltrim($back_path, '/'));
    redirect($back_ok ? $back : (str_starts_with($path, 'admin/') ? '/admin/settings_module.php' : '/agent/dashboard.php'));
}

/*
 * Admin pages that share one side menu entry, with tabs across their tops
 * (pageTabsHtml()), by group: the entry's label and icon, and each page there
 * is - its file, icon, label, the files of its records (they keep the entry
 * lit) and a count for its badge (count, title, tone).
 */
function adminNavGroups() {
    global $config_module_enable_ticketing, $config_module_enable_accounting, $config_module_enable_itdoc;
    static $groups = null; // the side menu and the page's tabs both ask
    if ($groups !== null) {
        return $groups;
    }
    $ticketing = !empty($config_module_enable_ticketing);
    $accounting = !empty($config_module_enable_accounting);
    $itdoc = !empty($config_module_enable_itdoc);
    return $groups = [
        'logs' => ['label' => 'Logs', 'icon' => 'fa-history', 'pages' => [
            ['file' => 'audit_logs.php', 'icon' => 'fa-history', 'label' => 'Audit Logs'],
            ['file' => 'sign_ins.php', 'icon' => 'fa-sign-in-alt', 'label' => 'Sign-ins'],
            ['file' => 'app_logs.php', 'icon' => 'fa-clipboard-list', 'label' => 'App Logs'],
            ['file' => 'settings_logs.php', 'icon' => 'fa-sliders-h', 'label' => 'Settings'],
        ]],
        'templates' => ['label' => 'Templates', 'icon' => 'fa-copy', 'pages' => array_values(array_filter([
            $ticketing ? ['file' => 'ticket_templates.php', 'icon' => 'fa-life-ring', 'label' => 'Tickets', 'also' => ['ticket_template.php']] : null,
            $ticketing ? ['file' => 'project_templates.php', 'icon' => 'fa-project-diagram', 'label' => 'Projects', 'also' => ['project_template.php']] : null,
            $ticketing ? ['file' => 'canned_responses.php', 'icon' => 'fa-comment-dots', 'label' => 'Canned Responses'] : null,
            $accounting ? ['file' => 'contract_templates.php', 'icon' => 'fa-file-contract', 'label' => 'Contracts'] : null,
            $itdoc ? ['file' => 'vendor_templates.php', 'icon' => 'fa-building', 'label' => 'Vendors', 'also' => ['vendor_template.php']] : null,
            $itdoc ? ['file' => 'software_templates.php', 'icon' => 'fa-box-open', 'label' => 'Licenses', 'also' => ['software_template.php']] : null,
            $itdoc ? ['file' => 'document_templates.php', 'icon' => 'fa-file-alt', 'label' => 'Documents', 'also' => ['document_template.php']] : null,
        ]))],
        'warranty' => ['label' => 'Warranty Lookup', 'icon' => 'fa-shield-alt', 'pages' => $itdoc ? [
            ['file' => 'settings_warranty.php', 'icon' => 'fa-shield-alt', 'label' => 'Warranty Lookup'],
        ] : []],
        'text' => ['label' => 'Text Messaging', 'icon' => 'fa-sms', 'pages' => array_values(array_filter([
            ['file' => 'text_messaging.php', 'icon' => 'fa-sms', 'label' => 'Setup'],
            smsProvider() ? ['file' => 'text_messages.php', 'icon' => 'fa-comment-dots', 'label' => 'Messages', 'count' => smsFailedRecently(), 'title' => 'Failed to send in the last week', 'tone' => 'text-bg-danger'] : null,
        ]))],
    ];
}

/* A group's side menu entry - to its first page, lit on any of them, with its pages' counts as one badge. '' when none of its pages is there. HTML. */
function adminNavGroupItemHtml($key) {
    $group = adminNavGroups()[$key] ?? null;
    if (!$group || !$group['pages']) {
        return '';
    }
    $here = basename($_SERVER['PHP_SELF'] ?? '');
    $active = false;
    $count = 0;
    $titles = [];
    $tone = 'text-light';
    foreach ($group['pages'] as $page) {
        $active = $active || $here === $page['file'] || in_array($here, $page['also'] ?? [], true);
        if (!empty($page['count'])) {
            $count += intval($page['count']);
            $titles[] = $page['title'] ?? '';
            $tone = $page['tone'] ?? $tone;
        }
    }
    return '<li class="nav-item"><a href="/admin/' . escapeHtml($group['pages'][0]['file']) . '" class="nav-link' . ($active ? ' active' : '') . '">'
        . '<i class="nav-icon fas ' . escapeHtml($group['icon']) . '"></i><p>' . escapeHtml($group['label'])
        . ($count ? ' <span class="right badge ' . escapeHtml($tone) . '" title="' . escapeHtml(implode(' - ', array_filter($titles))) . '">' . $count . '</span>' : '')
        . '</p></a></li>';
}

/* The tabs atop a group's pages, the one open lit - nothing when the group has just one page. HTML. */
function adminNavGroupTabsHtml($key) {
    $group = adminNavGroups()[$key] ?? null;
    if (!$group || count($group['pages']) < 2) {
        return '';
    }
    $here = basename($_SERVER['PHP_SELF'] ?? '');
    return pageTabsHtml(array_map(function ($page) use ($here) {
        return ['url' => $page['file'], 'icon' => $page['icon'], 'label' => $page['label'], 'active' => $here === $page['file'],
            'count' => $page['count'] ?? 0, 'title' => $page['title'] ?? '', 'tone' => $page['tone'] ?? ''];
    }, $group['pages']));
}

/* The theme colours there are - each has its .theme-<name> block in css/itflow_custom.css. */
function settingsThemes() {
    return ['lightblue' => 'Light blue', 'blue' => 'Blue', 'navy' => 'Navy', 'indigo' => 'Indigo', 'purple' => 'Purple', 'fuchsia' => 'Fuchsia', 'pink' => 'Pink',
        'maroon' => 'Maroon', 'red' => 'Red', 'orange' => 'Orange', 'yellow' => 'Yellow', 'olive' => 'Olive', 'green' => 'Green', 'teal' => 'Teal', 'cyan' => 'Cyan',
        'gray' => 'Gray', 'black' => 'Black'];
}

/*
 * Every setting - by the name its field is sent as: its page, label, the
 * section it is in, what else it might be looked for by, and its kind -
 * switch (on/off), select (with its options), secret (never written to the
 * log), long (logged as changed, not by value), client, file, or text.
 * A field on a tab of its page names the tab.
 */
function settingsFields() {
    static $fields = null;
    if ($fields !== null) {
        return $fields;
    }
    $on_off = ['kind' => 'switch'];
    $fields = [
        // Company details
        'company_name' => ['page' => 'company', 'section' => 'Your company', 'label' => 'Company name', 'words' => 'business organisation organization'],
        'company_tax_id' => ['page' => 'company', 'section' => 'Your company', 'label' => 'Tax ID', 'words' => 'vat ein abn gst tax number'],
        'company_address' => ['page' => 'company', 'section' => 'Address', 'label' => 'Street address', 'words' => 'address street'],
        'company_city' => ['page' => 'company', 'section' => 'Address', 'label' => 'City', 'words' => 'town'],
        'company_state' => ['page' => 'company', 'section' => 'Address', 'label' => 'State / province', 'words' => 'state province county region'],
        'company_zip' => ['page' => 'company', 'section' => 'Address', 'label' => 'Postal code', 'words' => 'zip postcode'],
        'company_country' => ['page' => 'company', 'section' => 'Address', 'label' => 'Country', 'words' => 'nation'],
        'company_phone_country_code' => ['page' => 'company', 'section' => 'Contact', 'label' => 'Phone country code', 'search' => false],
        'company_phone' => ['page' => 'company', 'section' => 'Contact', 'label' => 'Phone', 'words' => 'telephone number call'],
        'company_email' => ['page' => 'company', 'section' => 'Contact', 'label' => 'Email', 'words' => 'email address contact'],
        'company_website' => ['page' => 'company', 'section' => 'Contact', 'label' => 'Website', 'words' => 'web site url domain'],
        'offices' => ['page' => 'company', 'section' => 'Offices', 'label' => 'Offices', 'words' => 'office branch location site other offices second office where agents work'],
        'company_logo' => ['page' => 'company', 'section' => 'Logo', 'label' => 'Logo', 'kind' => 'file', 'words' => 'logo image picture branding invoice'],
        'config_internal_client_id' => ['page' => 'company', 'section' => 'Your own client record', 'label' => 'Your company\'s client record', 'kind' => 'client',
            'words' => 'internal client own company msp internal tickets'],

        // Localization
        'company_locale' => ['page' => 'localization', 'section' => 'Language and currency', 'label' => 'Language', 'kind' => 'select', 'options' => 'locales',
            'words' => 'locale language number date format'],
        'company_currency' => ['page' => 'localization', 'section' => 'Language and currency', 'label' => 'Currency', 'kind' => 'select', 'options' => 'currencies',
            'words' => 'currency money usd eur gbp'],
        'config_timezone' => ['page' => 'localization', 'section' => 'Timezone', 'label' => 'Timezone', 'words' => 'time zone clock utc'],

        // Theme
        'config_theme' => ['page' => 'theme', 'section' => 'Color', 'label' => 'Theme color', 'kind' => 'select', 'options' => 'themes',
            'words' => 'theme color colour accent top bar branding'],
        'favicon' => ['page' => 'theme', 'section' => 'Browser tab icon', 'label' => 'Browser tab icon', 'kind' => 'file', 'words' => 'favicon ico icon tab'],

        // Defaults
        'config_start_page' => ['page' => 'default', 'section' => 'Opening ITFlow', 'label' => 'Start page', 'kind' => 'select', 'options' => 'start_pages',
            'words' => 'home dashboard landing start page'],
        'config_default_calendar' => ['page' => 'default', 'section' => 'Opening ITFlow', 'label' => 'Calendar', 'kind' => 'calendar', 'words' => 'default calendar events'],
        'config_default_net_terms' => ['page' => 'default', 'section' => 'Rates and terms', 'label' => 'Net terms', 'kind' => 'select', 'options' => 'net_terms',
            'words' => 'payment terms due days net 30 client contract'],
        'config_default_hourly_rate' => ['page' => 'default', 'section' => 'Rates and terms', 'label' => 'Hourly rate', 'words' => 'rate per hour labour labor billing client contract'],
        'config_default_after_hours_rate' => ['page' => 'default', 'section' => 'Rates and terms', 'label' => 'After-hours rate', 'words' => 'after hours rate evening weekend overtime out of hours billing contract'],
        'config_default_payment_account' => ['page' => 'default', 'section' => 'Accounts', 'label' => 'Payments go into', 'kind' => 'account', 'words' => 'payment account bank deposit'],
        'config_default_payment_method' => ['page' => 'default', 'section' => 'Accounts', 'label' => 'Payment method', 'words' => 'payment method check card cash'],
        'config_default_expense_account' => ['page' => 'default', 'section' => 'Accounts', 'label' => 'Expenses come out of', 'kind' => 'account', 'words' => 'expense account'],
        'config_default_expense_payment_method' => ['page' => 'default', 'section' => 'Accounts', 'label' => 'Expense payment method', 'words' => 'expense payment method'],
        'config_default_transfer_from_account' => ['page' => 'default', 'section' => 'Accounts', 'label' => 'Transfers from', 'kind' => 'account', 'words' => 'transfer account'],
        'config_default_transfer_to_account' => ['page' => 'default', 'section' => 'Accounts', 'label' => 'Transfers to', 'kind' => 'account', 'words' => 'transfer account'],

        // Tickets
        'config_ticket_prefix' => ['page' => 'ticket', 'section' => 'Numbering', 'label' => 'Ticket prefix', 'words' => 'ticket number tck prefix'],
        'config_ticket_next_number' => ['page' => 'ticket', 'section' => 'Numbering', 'label' => 'Next ticket number', 'words' => 'ticket number counter'],
        'config_ticket_email_parse' => ['page' => 'ticket', 'section' => 'Email to ticket', 'label' => 'Turn emails into tickets', 'words' => 'email to ticket parser parse inbound imap mailbox'] + $on_off,
        'config_ticket_email_parse_unknown_senders' => ['page' => 'ticket', 'section' => 'Email to ticket', 'label' => 'From unknown senders too', 'words' => 'unknown senders domains anyone email'] + $on_off,
        'config_ticket_email_copy' => ['page' => 'ticket', 'section' => 'Emails about a ticket', 'label' => 'One email, with the CCs copied in',
            'words' => 'cc ccs copy copied watchers one email each separate recipients reply all'] + $on_off,
        'config_ticket_email_relay' => ['page' => 'ticket', 'section' => 'Emails about a ticket', 'label' => 'Pass a client\'s reply on to the CCs',
            'words' => 'relay forward client reply cc ccs watchers copied notify pass on'] + $on_off,
        'config_ticket_reply_undo_seconds' => ['page' => 'ticket', 'section' => 'Emails about a ticket', 'label' => 'Undo send', 'kind' => 'select', 'options' => TICKET_REPLY_UNDO_CHOICES,
            'words' => 'undo send delay hold back cancel recall unsend reply email text seconds'],
        'config_ticket_reply_to_read' => ['page' => 'ticket', 'section' => 'Emails about a ticket', 'label' => 'Replies come to the mailbox ITFlow reads',
            'words' => 'reply-to reply to replies mailbox read alias from address lost'] + $on_off,
        'config_ticket_sms_parse' => ['page' => 'ticket', 'section' => 'Text to ticket', 'label' => 'Turn texts into tickets', 'words' => 'text sms message mobile phone skyetel to ticket'] + $on_off,
        'config_ticket_sms_unknown_senders' => ['page' => 'ticket', 'section' => 'Text to ticket', 'label' => 'From unknown numbers too', 'words' => 'text sms unknown numbers anyone'] + $on_off,
        'config_ticket_sms_acknowledge' => ['page' => 'ticket', 'section' => 'Text to ticket', 'label' => 'Text back the ticket number', 'words' => 'text sms acknowledge reply confirm number'] + $on_off,
        'config_quick_ticket_on' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Show the Quick ticket button', 'words' => 'quick ticket top bar plus call walk-up button'] + $on_off,
        'config_quick_ticket_assign' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Quick ticket goes to', 'kind' => 'select', 'options' => 'quick_ticket_assign',
            'words' => 'quick ticket assign agent technician'],
        'config_quick_ticket_status' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Quick ticket starts in', 'kind' => 'select', 'options' => 'quick_ticket_status',
            'words' => 'quick ticket status'],
        'config_quick_ticket_priority' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Quick ticket priority', 'words' => 'quick ticket priority'],
        'config_quick_ticket_category' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Quick ticket category', 'kind' => 'category', 'words' => 'quick ticket category'],
        'config_quick_ticket_billable' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Quick ticket billing', 'kind' => 'select', 'options' => 'quick_ticket_billable',
            'words' => 'quick ticket billable bill'],
        'config_quick_ticket_timer' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Start a quick ticket\'s timer', 'kind' => 'select', 'options' => 'quick_ticket_timer',
            'words' => 'quick ticket timer time tracking call'],
        'config_quick_ticket_primary' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Start on the client\'s primary contact', 'words' => 'quick ticket primary contact'] + $on_off,
        'config_quick_ticket_open_tickets' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Show the contact\'s open tickets', 'words' => 'quick ticket open tickets duplicate'] + $on_off,
        'config_quick_ticket_email_client' => ['page' => 'ticket', 'section' => 'Quick tickets', 'label' => 'Email the contact that it was opened', 'words' => 'quick ticket email contact created'] + $on_off,
        'config_ticket_reply_assigns' => ['page' => 'ticket', 'section' => 'Assigning', 'label' => 'Assign an unassigned ticket to the first agent to reply',
            'words' => 'assign assigned first reply respond responder take own technician unassigned automatic'] + $on_off,
        'config_ticket_default_billable' => ['page' => 'ticket', 'section' => 'Time and billing', 'label' => 'New tickets are billable', 'words' => 'billable default bill'] + $on_off,
        'config_ticket_timer_autostart' => ['page' => 'ticket', 'section' => 'Time and billing', 'label' => 'Start the timer on opening a ticket', 'words' => 'timer autostart time tracking'] + $on_off,
        'config_ticket_autoclose_hours' => ['page' => 'ticket', 'section' => 'Closing', 'label' => 'Close resolved tickets after', 'words' => 'auto close autoclose resolved hours'],
        'config_ticket_assigned_message' => ['page' => 'ticket', 'section' => 'Messages to clients', 'label' => '"Ticket assigned" message', 'kind' => 'long',
            'words' => 'ticket assigned message email first response sla status template'],
        'config_ticket_no_response_message' => ['page' => 'ticket', 'section' => 'Messages to clients', 'label' => '"Resolve - no response" message', 'kind' => 'long',
            'words' => 'no response resolve unresponsive client message email template'],
        'config_ticket_new_ticket_notification_email' => ['page' => 'ticket', 'section' => 'New tickets', 'label' => 'Email new tickets to', 'words' => 'new ticket notification email distribution list alert'],
        'config_ticket_ai_triage' => ['page' => 'ticket', 'section' => 'New tickets', 'label' => 'Triage new tickets with AI', 'kind' => 'select', 'options' => 'ai_triage',
            'words' => 'ai artificial intelligence triage category priority automatic sort'],
        'config_ticket_default_view' => ['page' => 'ticket', 'section' => 'The tickets page', 'label' => 'Tickets open as', 'kind' => 'select', 'options' => [0 => 'A list', 1 => 'A compact list', 2 => 'A board (kanban)'],
            'words' => 'default view list compact kanban board'],
        'config_ticket_ordering' => ['page' => 'ticket', 'section' => 'The tickets page', 'label' => 'Order tickets by hand on the board', 'words' => 'kanban ordering drag order'] + $on_off,
        'config_ticket_moving_columns' => ['page' => 'ticket', 'section' => 'The tickets page', 'label' => 'Rearrange the board\'s columns', 'words' => 'kanban columns move'] + $on_off,

        // Projects
        'config_po_prefix' => ['page' => 'purchase_order', 'section' => 'Numbering', 'label' => 'Purchase order prefix', 'words' => 'po number prefix purchasing'],
        'config_po_next_number' => ['page' => 'purchase_order', 'section' => 'Numbering', 'label' => 'Next purchase order number', 'words' => 'po number counter purchasing'],
        'config_kb_public_enable' => ['page' => 'kb', 'section' => 'Public help center', 'label' => 'Public help center', 'words' => 'knowledge base kb public help center articles guest anyone'] + $on_off,
        'config_po_approval' => ['page' => 'purchase_order', 'section' => 'Approval', 'label' => 'Purchase orders need approval', 'words' => 'po approve approver sign off purchasing'] + $on_off,
        'config_po_approval_over' => ['page' => 'purchase_order', 'section' => 'Approval', 'label' => 'Approve purchase orders over', 'words' => 'po approval amount threshold limit purchasing'],
        'config_project_prefix' => ['page' => 'project', 'section' => 'Numbering', 'label' => 'Project prefix', 'words' => 'project number prj prefix'],
        'config_project_next_number' => ['page' => 'project', 'section' => 'Numbering', 'label' => 'Next project number', 'words' => 'project number counter'],
        'config_project_tickets_apart' => ['page' => 'project', 'section' => 'Project tickets', 'label' => 'Keep project tickets apart', 'kind' => 'switch', 'words' => 'project tickets sla service desk queue separate apart'],
        'config_project_ticket_color' => ['page' => 'project', 'section' => 'Project tickets', 'label' => 'Project tickets\' calendar color', 'words' => 'project ticket colour color calendar dispatch'],

        // Quotes
        'config_quote_prefix' => ['page' => 'quote', 'section' => 'Numbering', 'label' => 'Quote prefix', 'words' => 'quote number quo prefix estimate'],
        'config_quote_next_number' => ['page' => 'quote', 'section' => 'Numbering', 'label' => 'Next quote number', 'words' => 'quote number counter'],
        'config_quote_footer' => ['page' => 'quote', 'section' => 'Footer', 'label' => 'Quote footer', 'kind' => 'long', 'words' => 'quote footer terms text'],
        'config_quote_notification_email' => ['page' => 'quote', 'section' => 'Answers', 'label' => 'Email quote answers to', 'words' => 'accepted declined notification email'],
        'config_quote_price_method' => ['page' => 'quote', 'section' => 'Pricing', 'label' => 'Price lines by', 'kind' => 'select', 'words' => 'markup margin cost price profit'],
        'config_quote_price_percent' => ['page' => 'quote', 'section' => 'Pricing', 'label' => 'Markup or margin %', 'words' => 'markup margin percent percentage cost'],
        'config_quote_show_images' => ['page' => 'quote', 'section' => 'Pictures', 'label' => 'Show pictures on quotes', 'kind' => 'switch', 'words' => 'image picture photo product quote line'],
        'config_quote_price_presets' => ['page' => 'quote', 'section' => 'Pricing', 'label' => 'Quick picks', 'words' => 'markup margin presets buttons percent'],

        // Invoices and billing
        'config_invoice_prefix' => ['page' => 'invoice', 'section' => 'Numbering', 'label' => 'Invoice prefix', 'words' => 'invoice number inv prefix'],
        'config_invoice_next_number' => ['page' => 'invoice', 'section' => 'Numbering', 'label' => 'Next invoice number', 'words' => 'invoice number counter'],
        'config_recurring_invoice_prefix' => ['page' => 'invoice', 'section' => 'Numbering', 'label' => 'Recurring invoice prefix', 'words' => 'recurring invoice number rec prefix'],
        'config_recurring_invoice_next_number' => ['page' => 'invoice', 'section' => 'Numbering', 'label' => 'Next recurring invoice number', 'words' => 'recurring invoice number'],
        'config_invoice_footer' => ['page' => 'invoice', 'section' => 'On the invoice', 'label' => 'Invoice footer', 'kind' => 'long', 'words' => 'invoice footer terms bank details text'],
        'config_invoice_show_tax_id' => ['page' => 'invoice', 'section' => 'On the invoice', 'label' => 'Show your tax ID', 'words' => 'tax id vat number on invoice'] + $on_off,
        'config_invoice_late_fee_enable' => ['page' => 'invoice', 'section' => 'Late fees', 'label' => 'Late fees', 'words' => 'late fee overdue charge penalty'] + $on_off,
        'config_invoice_late_fee_percent' => ['page' => 'invoice', 'section' => 'Late fees', 'label' => 'Late fee %', 'words' => 'late fee percent'],
        'config_invoice_paid_notification_email' => ['page' => 'invoice', 'section' => 'Paid online', 'label' => 'Email invoices paid online to', 'words' => 'paid notification email stripe payment'],
        'config_invoice_paid_lead_to_client' => ['page' => 'invoice', 'section' => 'Paid online', 'label' => 'A lead that pays an invoice becomes a client', 'words' => 'lead client convert paid payment'] + $on_off,
        'config_invoice_offer_autopay' => ['page' => 'invoice', 'section' => 'Paid online', 'label' => 'Offer autopay on recurring invoices', 'words' => 'autopay automatic payment recurring card offer set up'] + $on_off,
        'config_invoice_card_expiry_reminders' => ['page' => 'invoice', 'section' => 'Paid online', 'label' => 'Email clients before their autopay card expires', 'words' => 'card expiry expires expiring autopay reminder saved card update'] + $on_off,
        'config_send_invoice_reminders' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Email payment reminders', 'words' => 'overdue reminder dunning past due'] + $on_off,
        'reminder_before' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Remind before it is due', 'words' => 'reminder days before due'],
        'reminder_after' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Remind after it is due', 'words' => 'reminder days late overdue'],
        'reminder_repeat' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Then remind every', 'words' => 'reminder repeat'],
        'config_invoice_reminder_days' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Reminder days', 'search' => false],
        'config_invoice_reminder_repeat' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Reminders repeat every (days)', 'search' => false],
        'config_statement_monthly' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Monthly statements', 'words' => 'statement balance monthly'] + $on_off,
        'config_statement_day' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Statement day', 'words' => 'statement day of the month'],
        'config_billing_email_attach_pdf' => ['page' => 'invoice', 'section' => 'Reminders and statements', 'label' => 'Attach the PDF to billing emails', 'words' => 'pdf attachment attach'] + $on_off,
        'config_time_increment' => ['page' => 'invoice', 'section' => 'Billing time', 'label' => 'Round time to', 'kind' => 'select',
            'options' => [6 => '6 minutes', 12 => '12 minutes', 15 => '15 minutes', 30 => '30 minutes', 60 => 'an hour'], 'words' => 'time rounding increment minutes billable time'],
        'config_time_rounding' => ['page' => 'invoice', 'section' => 'Billing time', 'label' => 'Rounding', 'kind' => 'select', 'options' => ['nearest' => 'to the nearest', 'up' => 'always up'],
            'words' => 'round up nearest'],
        'config_time_minimum' => ['page' => 'invoice', 'section' => 'Billing time', 'label' => 'Least a ticket bills', 'kind' => 'select',
            'options' => [0 => 'no minimum', 15 => '15 minutes', 30 => '30 minutes', 60 => '1 hour', 120 => '2 hours'], 'words' => 'minimum time billable'],
        'config_time_item_name' => ['page' => 'invoice', 'section' => 'Billing time', 'label' => 'Invoice line for time', 'words' => 'support hourly line item name'],
        'config_expense_markup' => ['page' => 'invoice', 'section' => 'Billable expenses', 'label' => 'Expense markup', 'words' => 'markup billable expenses percent'],
        'config_mileage_unit' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Distance in', 'kind' => 'select', 'options' => ['mi' => 'miles', 'km' => 'kilometers'],
            'words' => 'miles kilometres km mileage unit'],
        'config_mileage_rate' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Paid back a mile', 'words' => 'mileage reimbursement rate irs'],
        'config_mileage_category_id' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Mileage goes under', 'kind' => 'category', 'words' => 'mileage category travel expense'],
        'config_trip_charge' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Trip charge', 'words' => 'trip charge travel fee call out'],
        'config_trip_bill_rate' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Trips billed a mile', 'words' => 'trip billing rate mile'],
        'config_trip_included' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'The trip charge covers the first', 'words' => 'trip included distance'],
        'config_trip_item_name' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Invoice line for trips', 'words' => 'trip travel line item name'],

        // Mail - the section is the tab it is on
        'config_smtp_provider' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sending', 'label' => 'Sending provider', 'kind' => 'select', 'options' => 'mail_providers',
            'words' => 'smtp outbound send email server provider google workspace microsoft 365 office'],
        'config_smtp_host' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sending', 'label' => 'SMTP host', 'words' => 'smtp server host'],
        'config_smtp_port' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sending', 'label' => 'SMTP port', 'words' => 'smtp port 587 465 25'],
        'config_smtp_encryption' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sending', 'label' => 'SMTP encryption', 'kind' => 'select', 'options' => 'mail_encryption',
            'words' => 'smtp tls ssl starttls secure'],
        'config_smtp_username' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sending', 'label' => 'SMTP username', 'words' => 'smtp user login sign in'],
        'config_smtp_password' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sending', 'label' => 'SMTP password', 'kind' => 'secret', 'words' => 'smtp password app password'],
        'config_mail_send_per_minute' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sending', 'label' => 'Emails a minute', 'words' => 'pace rate limit throttle per minute speed queue bulk'],
        'config_imap_provider' => ['page' => 'mail', 'tab' => 'receiving', 'section' => 'Receiving', 'label' => 'Receiving provider', 'kind' => 'select', 'options' => 'mail_providers',
            'words' => 'imap inbound receive mailbox email to ticket inbox'],
        'config_imap_host' => ['page' => 'mail', 'tab' => 'receiving', 'section' => 'Receiving', 'label' => 'IMAP host', 'words' => 'imap server host'],
        'config_imap_port' => ['page' => 'mail', 'tab' => 'receiving', 'section' => 'Receiving', 'label' => 'IMAP port', 'words' => 'imap port 993 143'],
        'config_imap_encryption' => ['page' => 'mail', 'tab' => 'receiving', 'section' => 'Receiving', 'label' => 'IMAP encryption', 'kind' => 'select', 'options' => 'mail_encryption',
            'words' => 'imap tls ssl starttls secure'],
        'config_imap_username' => ['page' => 'mail', 'tab' => 'receiving', 'section' => 'Receiving', 'label' => 'IMAP username', 'words' => 'imap user login mailbox address'],
        'config_imap_password' => ['page' => 'mail', 'tab' => 'receiving', 'section' => 'Receiving', 'label' => 'IMAP password', 'kind' => 'secret', 'words' => 'imap password app password'],
        'config_mail_oauth_client_id' => ['page' => 'mail', 'tab' => 'oauth', 'section' => 'OAuth', 'label' => 'OAuth client ID', 'words' => 'oauth microsoft 365 google workspace app registration entra'],
        'config_mail_oauth_client_secret' => ['page' => 'mail', 'tab' => 'oauth', 'section' => 'OAuth', 'label' => 'OAuth client secret', 'kind' => 'secret', 'words' => 'oauth secret'],
        'config_mail_oauth_tenant_id' => ['page' => 'mail', 'tab' => 'oauth', 'section' => 'OAuth', 'label' => 'Tenant ID', 'words' => 'oauth microsoft 365 entra tenant directory'],
        'config_mail_oauth_refresh_token' => ['page' => 'mail', 'tab' => 'oauth', 'section' => 'OAuth', 'label' => 'Refresh token', 'kind' => 'secret', 'words' => 'oauth token connect consent'],
        'config_mail_from_email' => ['page' => 'mail', 'tab' => 'from', 'section' => 'From addresses', 'label' => 'System emails come from', 'words' => 'from address sender noreply'],
        'config_mail_from_name' => ['page' => 'mail', 'tab' => 'from', 'section' => 'From addresses', 'label' => 'System emails\' sender name', 'words' => 'from name sender'],
        'config_invoice_from_email' => ['page' => 'mail', 'tab' => 'from', 'section' => 'From addresses', 'label' => 'Invoices come from', 'words' => 'billing from address sender'],
        'config_invoice_from_name' => ['page' => 'mail', 'tab' => 'from', 'section' => 'From addresses', 'label' => 'Invoices\' sender name', 'words' => 'billing from name sender'],
        'config_quote_from_email' => ['page' => 'mail', 'tab' => 'from', 'section' => 'From addresses', 'label' => 'Quotes come from', 'words' => 'sales from address sender'],
        'config_quote_from_name' => ['page' => 'mail', 'tab' => 'from', 'section' => 'From addresses', 'label' => 'Quotes\' sender name', 'words' => 'sales from name sender'],
        'config_ticket_from_email' => ['page' => 'mail', 'tab' => 'from', 'section' => 'From addresses', 'label' => 'Ticket emails come from', 'words' => 'support from address sender'],
        'config_ticket_from_name' => ['page' => 'mail', 'tab' => 'from', 'section' => 'From addresses', 'label' => 'Ticket emails\' sender name', 'words' => 'support from name sender'],
        'test_email' => ['page' => 'mail', 'tab' => 'tests', 'section' => 'Tests', 'label' => 'Send a test email', 'words' => 'test email check smtp working'],

        // Notifications
        'config_enable_alert_domain_expire' => ['page' => 'notification', 'section' => 'Alerts for your team', 'label' => 'Domains about to expire', 'words' => 'domain expiry expiration alert'] + $on_off,
        'config_notify_assigned_app' => ['page' => 'notification', 'section' => 'Emails and notices to your team', 'label' => 'Ticket assigned - in the bell', 'words' => 'assigned notification bell agent tech notice'] + $on_off,
        'config_notify_assigned_email' => ['page' => 'notification', 'section' => 'Emails and notices to your team', 'label' => 'Ticket assigned - by email', 'words' => 'assigned email agent tech notification'] + $on_off,
        'config_notify_helper_replies' => ['page' => 'notification', 'section' => 'Emails and notices to your team', 'label' => 'Client replies to agents helping', 'words' => 'helper additional agents client reply copy email'] + $on_off,
        'config_weekly_summary' => ['page' => 'notification', 'section' => 'Weekly summary', 'label' => 'Email a summary of the week', 'words' => 'weekly summary report digest owner email week stats'] + $on_off,
        'config_weekly_summary_day' => ['page' => 'notification', 'section' => 'Weekly summary', 'label' => 'On', 'kind' => 'select', 'options' => WEEKLY_SUMMARY_DAYS, 'words' => 'weekly summary day'],
        'config_weekly_summary_to' => ['page' => 'notification', 'section' => 'Weekly summary', 'label' => 'Send it to', 'words' => 'weekly summary recipients owner email'],
        'config_recurring_auto_send_invoice' => ['page' => 'notification', 'section' => 'Emails to clients', 'label' => 'Email the invoices recurring invoices make', 'words' => 'recurring invoice auto send email'] + $on_off,
        'config_ticket_client_general_notifications' => ['page' => 'notification', 'section' => 'Emails to clients', 'label' => 'Email clients about their tickets', 'words' => 'ticket notification client email opened closed'] + $on_off,
        'config_sms_client_tickets' => ['page' => 'notification', 'section' => 'Texts to clients', 'label' => 'Text them about their tickets', 'kind' => 'select',
            'options' => [0 => 'No', 1 => 'When one is opened and resolved', 2 => 'When one is opened and resolved, and each emailed reply'], 'words' => 'text sms ticket opened resolved reply notification'],
        'config_sms_client_visits' => ['page' => 'notification', 'section' => 'Texts to clients', 'label' => 'Text them when a visit or call is booked', 'words' => 'text sms schedule scheduled visit onsite remote booked appointment'] + $on_off,
        'config_sms_visit_reminder_hours' => ['page' => 'notification', 'section' => 'Texts to clients', 'label' => 'Remind them of a visit or call', 'kind' => 'select',
            'options' => smsReminderChoices(), 'words' => 'text sms reminder appointment visit hours before'],
        'config_sms_client_invoices' => ['page' => 'notification', 'section' => 'Texts to clients', 'label' => 'Text invoices and payment reminders, with a link to pay', 'words' => 'text sms invoice pay link reminder overdue'] + $on_off,

        // Security
        'config_login_message' => ['page' => 'security', 'section' => 'The sign-in page', 'label' => 'Sign-in page message', 'kind' => 'long', 'words' => 'login message banner notice'],
        'config_login_key_required' => ['page' => 'security', 'section' => 'The sign-in page', 'label' => 'Require a login key', 'words' => 'login key secret url hide sign in'] + $on_off,
        'config_login_key_secret' => ['page' => 'security', 'section' => 'The sign-in page', 'label' => 'Login key', 'quiet' => true, 'words' => 'login key secret url address'],
        'config_login_remember_me_expire' => ['page' => 'security', 'section' => 'Two-step sign-in', 'label' => 'Remember a browser for', 'words' => '2fa mfa remember me days trusted device'],
        'config_login_passkeys' => ['page' => 'security', 'section' => 'Passkeys', 'label' => 'Sign in with passkeys', 'words' => 'passkey passkeys webauthn fido2 fingerprint face pin passwordless security key yubikey'] + $on_off,
        'config_login_alert_failures' => ['page' => 'security', 'section' => 'Failed sign-ins', 'label' => 'Tell admins', 'kind' => 'select', 'options' => 'sign_in_alerts', 'words' => 'failed login brute force lockout alert'],
        'config_api_key_in_address' => ['page' => 'security', 'section' => 'API keys', 'label' => 'Take API keys in the address', 'words' => 'api key address url query string api_key header x-api-key access log'] + $on_off,
        'config_share_max_hours' => ['page' => 'security', 'section' => 'Shared links', 'label' => 'Longest a shared link can last', 'kind' => 'select', 'options' => 'share_max', 'words' => 'share link expiry guest'],
        'config_guest_link_days' => ['page' => 'security', 'section' => 'Links in emails', 'label' => 'Links stop working', 'kind' => 'select', 'options' => GUEST_LINK_DAYS_CHOICES,
            'words' => 'guest link url key expire expiry old email ticket invoice quote public link stop working days'],
        'config_share_require_protection' => ['page' => 'security', 'section' => 'Shared links', 'label' => 'Shared passwords need a passphrase or code', 'words' => 'share passphrase code protect'] + $on_off,

        // Client portal
        'config_client_portal_require_mfa' => ['page' => 'client_portal', 'section' => 'Signing in', 'label' => 'Require two-step sign-in', 'words' => 'portal mfa 2fa two factor contacts'] + $on_off,
        'config_client_portal_signup' => ['page' => 'client_portal', 'section' => 'Signing up', 'label' => 'Let people sign up', 'words' => 'portal sign up register registration self create account domain'] + $on_off,

        // Modules
        'config_module_enable_itdoc' => ['page' => 'module', 'section' => 'Modules', 'label' => 'IT documentation', 'words' => 'module itdoc documentation assets credentials'] + $on_off,
        'config_module_enable_ticketing' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Ticketing', 'words' => 'module tickets support'] + $on_off,
        'config_module_enable_accounting' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Invoicing and accounting', 'words' => 'module accounting invoices billing financial'] + $on_off,
        'config_module_enable_dispatch' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Dispatch', 'words' => 'module dispatch board schedule technicians'] + $on_off,
        'config_module_enable_bookkeeping' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Bookkeeping', 'words' => 'module bookkeeping accounts transactions transfers reconcile statements'] + $on_off,
        'config_module_enable_purchasing' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Purchasing', 'words' => 'module purchasing purchase orders procurement receiving'] + $on_off,
        'config_module_enable_trips' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Trips', 'words' => 'module trips mileage driving'] + $on_off,
        'config_module_enable_calendar' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Calendar', 'words' => 'module calendar events feed'] + $on_off,
        'config_module_enable_kb' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Knowledge Base', 'words' => 'module knowledge base kb articles how-to help'] + $on_off,
        'config_client_portal_enable' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Client portal', 'words' => 'module portal clients'] + $on_off,
        'config_whitelabel_key' => ['page' => 'module', 'section' => 'White-label', 'label' => 'White-label key', 'kind' => 'secret', 'words' => 'whitelabel white label powered by banner'],
        // Warranty lookup
        'config_warranty_dell_client_id' => ['page' => 'warranty', 'section' => 'Dell', 'label' => 'Dell client ID', 'words' => 'dell techdirect warranty api key service tag'],
        'config_warranty_dell_client_secret' => ['page' => 'warranty', 'section' => 'Dell', 'label' => 'Dell client secret', 'kind' => 'secret', 'words' => 'dell techdirect warranty api secret'],
        'config_warranty_hp_client_id' => ['page' => 'warranty', 'section' => 'HP', 'label' => 'HP client ID', 'words' => 'hp hewlett packard warranty api key'],
        'config_warranty_hp_client_secret' => ['page' => 'warranty', 'section' => 'HP', 'label' => 'HP client secret', 'kind' => 'secret', 'words' => 'hp hewlett packard warranty api secret'],
        'config_warranty_lenovo' => ['page' => 'warranty', 'section' => 'Lenovo', 'label' => 'Lenovo lookups', 'kind' => 'switch', 'words' => 'lenovo thinkpad warranty lookup support site'],
        'config_whitelabel_enabled' => ['page' => 'module', 'section' => 'White-label', 'label' => 'White-label', 'search' => false] + $on_off,

        // Logs
        'config_log_retention' => ['page' => 'logs', 'section' => 'Keeping logs', 'label' => 'Keep the audit log for', 'words' => 'audit log retention days keep'],
        'config_app_log_retention' => ['page' => 'logs', 'section' => 'Keeping logs', 'label' => 'Keep the app logs for', 'words' => 'app log retention days'],
        'config_log_forward_enabled' => ['page' => 'logs', 'section' => 'Sending logs on', 'label' => 'Send log entries to a syslog server', 'words' => 'syslog siem graylog splunk wazuh sentinel forward'] + $on_off,
        'config_log_forward_host' => ['page' => 'logs', 'section' => 'Sending logs on', 'label' => 'Syslog server', 'words' => 'syslog host'],

        // Telemetry
        'config_telemetry' => ['page' => 'telemetry', 'section' => 'Nightly report', 'label' => 'Send the ITFlow project a nightly report', 'words' => 'telemetry statistics usage data privacy'] + $on_off,
    ];
    return $fields;
}

/* What Find a setting searches - every page and setting, with where it is. */
function settingsSearchIndex() {
    $pages = settingsPages();
    $index = [];
    // A tab of another menu entry is where it is - "Logs", "Logs › Settings" - rather than under Settings
    $under = function ($page) {
        return empty($page['under']) ? '' : (adminNavGroups()[$page['under']]['label'] ?? '');
    };
    foreach ($pages as $key => $page) {
        $index[] = ['label' => $page['title'], 'where' => $under($page) ?: 'Settings', 'url' => $page['url'], 'icon' => $page['icon'], 'words' => strtolower($page['about']), 'page' => true]
            + ($under($page) ? ['under' => true] : []);
    }
    foreach (settingsFields() as $name => $field) {
        if (($field['search'] ?? true) === false || !isset($pages[$field['page']])) {
            continue;
        }
        $page = $pages[$field['page']];
        $url = $page['url'] . (isset($field['tab']) ? '?tab=' . $field['tab'] : '') . '#setting=' . $name;
        $where = $under($page) ? $under($page) . ' › Settings' : $page['title'];
        $index[] = ['label' => $field['label'], 'where' => $where . ' › ' . $field['section'], 'url' => $url, 'icon' => $page['icon'], 'words' => strtolower($field['words'] ?? '')]
            + ($under($page) ? ['under' => true] : []);
    }
    return $index;
}

/*
 * The settings that match what was typed - for the search window in the top
 * bar (agent/ajax.php?global_search), admins only. Scored as Find a setting
 * scores them (js/settings.js): every word has to be in the name, where it
 * is, or what else it is searched by; a name starting with it first. Pages
 * for a module that is off are left out. The best $limit, as title,
 * subtitle (where it is) and url.
 */
function settingsSearch($raw_query, $limit = 3) {
    $terms = preg_split('/\s+/', mb_strtolower(trim((string) $raw_query)), -1, PREG_SPLIT_NO_EMPTY);
    if (!$terms || mb_strlen(implode(' ', $terms)) < 2) {
        return [];
    }
    $pages = settingsPages();
    $off = [];
    foreach ($pages as $key => $page) {
        if (!settingsPageAvailable($page)) {
            $off[$page['url']] = true;
        }
    }
    $scored = [];
    foreach (settingsSearchIndex() as $order => $entry) {
        if (isset($off[strtok($entry['url'], '?#')])) {
            continue;
        }
        $label = mb_strtolower($entry['label']);
        $where = mb_strtolower($entry['where']);
        $total = 0;
        foreach ($terms as $term) {
            if (strpos($label, $term) === 0) {
                $total += 6;
            } elseif (strpos($label, ' ' . $term) !== false) {
                $total += 5;
            } elseif (strpos($label, $term) !== false) {
                $total += 4;
            } elseif (strpos($where, $term) !== false) {
                $total += 2;
            } elseif (strpos($entry['words'], $term) !== false) {
                $total += 1;
            } else {
                $total = 0;
                break;
            }
        }
        if ($total > 0) {
            $scored[] = [$total + (!empty($entry['page']) ? 0.5 : 0), $order, $entry];
        }
    }
    usort($scored, function ($a, $b) {
        return $b[0] <=> $a[0] ?: $a[1] <=> $b[1];
    });
    $items = [];
    foreach (array_slice($scored, 0, $limit) as [, , $entry]) {
        $subtitle = !empty($entry['under']) ? $entry['where'] : ($entry['where'] === 'Settings' ? 'Settings page' : 'Settings › ' . $entry['where']);
        $items[] = ['title' => $entry['label'], 'subtitle' => $subtitle, 'url' => '/admin/' . $entry['url']];
    }
    return $items;
}

/*
 * ---------- Drawing a settings page ----------
 */

/*
 * The top of a settings page - back to the overview, its icon, title and what
 * it is for - and what a save that was refused sent back, for the fields.
 */
function settingsPageStart($page_key, $actions_html = '') {
    global $settings_kept;
    $page = settingsPages()[$page_key];
    $settings_kept = [];
    // Only straight after the refused save - not on coming back to the page later
    if (($_SESSION['settings_kept']['page'] ?? '') === $page_key && time() - ($_SESSION['settings_kept']['at'] ?? 0) < 300) {
        $settings_kept = $_SESSION['settings_kept'];
    }
    unset($_SESSION['settings_kept']);
    ob_start();
    // A tab of another menu entry - its tabs above it, as its other pages have them
    if (!empty($page['under'])) {
        echo adminNavGroupTabsHtml($page['under']);
    } ?>
    <div class="itflow-settings-head" data-settings-page="<?= escapeHtml($page_key) ?>">
        <div class="itflow-settings-head-icon"><i class="fas fa-fw <?= escapeHtml($page['icon']) ?>"></i></div>
        <div class="flex-grow-1 min-w-0">
            <?php if (empty($page['under'])) { ?>
                <a href="settings.php" class="small text-body-secondary text-decoration-none"><i class="fas fa-sliders-h me-1"></i>Settings</a>
            <?php } ?>
            <h1 class="h4 mb-1"><?= escapeHtml($page['title']) ?></h1>
            <p class="text-body-secondary mb-0"><?= escapeHtml($page['about']) ?></p>
        </div>
        <?php if ($actions_html !== '') { ?>
            <div class="flex-shrink-0"><?= $actions_html ?></div>
        <?php } ?>
    </div>
    <?php return ob_get_clean();
}

/* A section of a settings page - its title and what it is for beside its fields, on a wide screen. Closed by settingsSectionEnd(). */
function settingsSectionStart($id, $title, $about = '', $anchor = '') {
    ob_start(); ?>
    <section class="itflow-settings-section" id="<?= escapeHtml($anchor !== '' ? $anchor : "section-$id") ?>">
        <div class="row g-3 g-lg-4">
            <div class="col-lg-4 itflow-settings-section-about">
                <h2 class="h6 fw-semibold mb-1"><?= escapeHtml($title) ?></h2>
                <?php if ($about !== '') { ?>
                    <p class="small text-body-secondary mb-0"><?= $about ?></p>
                <?php } ?>
            </div>
            <div class="col-lg-8">
    <?php return ob_get_clean();
}

function settingsSectionEnd() {
    return "            </div>\n        </div>\n    </section>\n";
}

/* What a field shows - what was sent back with a refused save, or what is saved. */
function settingsValue($name, $saved) {
    global $settings_kept;
    if (!empty($settings_kept) && array_key_exists($name, $settings_kept['values'])) {
        return $settings_kept['values'][$name];
    }
    return $saved;
}

/* Whether a switch shows on - as it was sent back with a refused save, or as saved. */
function settingsChecked($name, $saved) {
    global $settings_kept;
    if (!empty($settings_kept)) {
        return !empty($settings_kept['values'][$name]);
    }
    return !empty($saved);
}

/* What is wrong with a field, from a refused save - '' when nothing. */
function settingsError($name) {
    global $settings_kept;
    return (string) ($settings_kept['errors'][$name] ?? '');
}

/* A field's label - from settingsFields(), unless given. */
function settingsLabel($name, $label = null) {
    return $label ?? (settingsFields()[$name]['label'] ?? $name);
}

/*
 * One field: its label, the control, what is wrong with it and what it is for.
 * $control is the input-group (or switch) already drawn.
 */
function settingsField($name, $label_html, $control, $help = '', $label_for = null) {
    $error = settingsError($name);
    ob_start(); ?>
    <div class="itflow-settings-field" data-setting="<?= escapeHtml($name) ?>" id="setting-<?= escapeHtml($name) ?>">
        <?php if ($label_html !== '') { ?>
            <label class="form-label" for="<?= escapeHtml($label_for ?? "settings_$name") ?>"><?= $label_html ?></label>
        <?php } ?>
        <?= $control ?>
        <?php if ($error !== '') { ?>
            <div class="invalid-feedback d-block" data-field-error="<?= escapeHtml($name) ?>"><?= escapeHtml($error) ?></div>
        <?php } ?>
        <?php if ($help !== '') { ?>
            <div class="form-text"><?= $help ?></div>
        <?php } ?>
    </div>
    <?php return ob_get_clean();
}

/* The attributes a field's options add to its control - required, maxlength, placeholder and the rest, by name. */
function settingsAttributes(array $options) {
    $html = '';
    foreach (['placeholder', 'maxlength', 'min', 'max', 'step', 'pattern', 'title', 'autocomplete', 'inputmode', 'accept', 'rows'] as $attribute) {
        if (isset($options[$attribute]) && $options[$attribute] !== '') {
            $html .= ' ' . $attribute . '="' . escapeHtml((string) $options[$attribute]) . '"';
        }
    }
    foreach (['required', 'disabled', 'readonly', 'autofocus'] as $flag) {
        if (!empty($options[$flag])) {
            $html .= " $flag";
        }
    }
    foreach ($options['data'] ?? [] as $key => $value) {
        $html .= ' data-' . escapeHtml($key) . '="' . escapeHtml((string) $value) . '"';
    }
    return $html;
}

/*
 * A text, email, number or other input - its icon in front, anything after
 * it (a unit) at the end. $options: icon, type, label, help, suffix, and the
 * attributes settingsAttributes() takes.
 */
function settingsInput($name, $saved, array $options = []) {
    $id = $options['id'] ?? "settings_$name";
    $invalid = settingsError($name) !== '' ? ' is-invalid' : '';
    $value = settingsValue($name, $saved);
    $control = '<div class="input-group has-validation">'
        . '<span class="input-group-text"><i class="fas fa-fw ' . escapeHtml($options['icon'] ?? 'fa-pen') . '"></i></span>'
        . '<input type="' . escapeHtml($options['type'] ?? 'text') . '" class="form-control' . $invalid . (isset($options['class']) ? ' ' . escapeHtml($options['class']) : '') . '" id="' . escapeHtml($id) . '" name="' . escapeHtml($name) . '" value="' . escapeHtml((string) $value) . '"' . settingsAttributes($options) . '>'
        . (isset($options['suffix']) ? '<span class="input-group-text">' . $options['suffix'] . '</span>' : '')
        . '</div>';
    return settingsField($name, escapeHtml(settingsLabel($name, $options['label'] ?? null)) . (!empty($options['required']) ? ' <strong class="text-danger">*</strong>' : ''), $control, $options['help'] ?? '', $id);
}

/* A textarea - no icon, as elsewhere. */
function settingsTextarea($name, $saved, array $options = []) {
    $id = $options['id'] ?? "settings_$name";
    $invalid = settingsError($name) !== '' ? ' is-invalid' : '';
    $control = '<textarea class="form-control' . $invalid . '" id="' . escapeHtml($id) . '" name="' . escapeHtml($name) . '"' . settingsAttributes($options + ['rows' => 3]) . '>' . escapeHtml((string) settingsValue($name, $saved)) . '</textarea>';
    return settingsField($name, escapeHtml(settingsLabel($name, $options['label'] ?? null)), $control, $options['help'] ?? '', $id);
}

/*
 * A select - $choices value => label, or value => [label, extra option
 * attributes html]. Searchable (.select2) when there are many. $options also
 * take append (html after it - a + button) and options_html (the options
 * ready made, as categoryOptionsHtml() makes them, in place of $choices).
 */
function settingsSelect($name, $saved, array $choices, array $options = []) {
    $id = $options['id'] ?? "settings_$name";
    $invalid = settingsError($name) !== '' ? ' is-invalid' : '';
    $value = (string) settingsValue($name, $saved);
    $html = '';
    foreach ($choices as $choice_value => $choice) {
        [$choice_label, $choice_attributes] = is_array($choice) ? $choice : [$choice, ''];
        $html .= '<option value="' . escapeHtml((string) $choice_value) . '"' . ((string) $choice_value === $value ? ' selected' : '') . $choice_attributes . '>' . escapeHtml((string) $choice_label) . '</option>';
    }
    if (isset($options['options_html'])) {
        $html = $options['options_html'];
    }
    $select2 = ($options['search'] ?? count($choices) > 12) ? ' select2' : '';
    $control = '<div class="input-group has-validation">'
        . '<span class="input-group-text"><i class="fas fa-fw ' . escapeHtml($options['icon'] ?? 'fa-list') . '"></i></span>'
        . '<select class="form-select' . $select2 . $invalid . '" id="' . escapeHtml($id) . '" name="' . escapeHtml($name) . '"' . settingsAttributes($options) . '>' . $html . '</select>'
        . ($options['append'] ?? '')
        . '</div>';
    return settingsField($name, escapeHtml(settingsLabel($name, $options['label'] ?? null)) . (!empty($options['required']) ? ' <strong class="text-danger">*</strong>' : ''), $control, $options['help'] ?? '', $id);
}

/* An on/off switch, its label beside it and what it does under it. $options: label, help, disabled, value (sent when on, 1), id. */
function settingsSwitch($name, $saved, array $options = []) {
    $id = $options['id'] ?? "settings_$name";
    $checked = settingsChecked($name, $saved);
    $control = '<div class="form-check form-switch mb-0">'
        . '<input type="checkbox" class="form-check-input" role="switch" id="' . escapeHtml($id) . '" name="' . escapeHtml($name) . '" value="' . escapeHtml((string) ($options['value'] ?? 1)) . '"' . ($checked ? ' checked' : '') . settingsAttributes($options) . '>'
        . '<label class="form-check-label" for="' . escapeHtml($id) . '">' . escapeHtml(settingsLabel($name, $options['label'] ?? null)) . '</label>'
        . '</div>';
    return settingsField($name, '', $control, $options['help'] ?? '');
}

/*
 * The bar at the foot of a settings form - Save, and Undo changes, which
 * js/settings.js shows with "Unsaved changes" once something is changed.
 */
function settingsSaveBar($button_name, $label = 'Save', $extra_html = '') {
    ob_start(); ?>
    <div class="itflow-settings-savebar" data-settings-savebar>
        <span class="itflow-settings-savebar-note text-body-secondary small me-auto" data-settings-dirty-note><i class="fas fa-circle text-warning me-2"></i>Unsaved changes</span>
        <?= $extra_html ?>
        <button type="reset" class="btn btn-link text-decoration-none" data-settings-undo>Undo changes</button>
        <button type="submit" name="<?= escapeHtml($button_name) ?>" class="btn btn-primary"><i class="fas fa-check me-2"></i><?= escapeHtml($label) ?></button>
    </div>
    <?php return ob_get_clean();
}

/*
 * What Enter in a field presses, in a form with another button before Save -
 * Connect, Save and send a test: Save, put first and out of sight.
 */
function settingsEnterSaves($button_name) {
    return '<button type="submit" name="' . escapeHtml($button_name) . '" class="visually-hidden" tabindex="-1" aria-hidden="true">Save</button>';
}

/*
 * ---------- Saving ----------
 */

/* The saved values of these columns - settings, or the company's row in companies. */
function settingsCurrent(array $columns, $table = 'settings') {
    global $mysqli;
    $table = $table === 'companies' ? 'companies' : 'settings';
    $list = implode(', ', array_map(function ($column) {
        return '`' . preg_replace('/[^a-z0-9_]/', '', $column) . '`';
    }, $columns));
    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT $list FROM $table WHERE company_id = 1")) ?: array_fill_keys($columns, null);
}

/*
 * Whether two values are the same setting - 30 and '30', 0.7 and '0.70' are,
 * NULL and 0, and text saved with Windows line ends (as a form sends them)
 * and without.
 */
function settingsSame($a, $b) {
    if ($a === null || $b === null) {
        // Nothing saved yet is the same as none picked - 0, or empty
        $a = (string) $a;
        $b = (string) $b;
        return $a === $b || (in_array($a, ['', '0'], true) && in_array($b, ['', '0'], true));
    }
    if (is_numeric($a) && is_numeric($b)) {
        return floatval($a) === floatval($b);
    }
    return rtrim(str_replace("\r\n", "\n", (string) $a)) === rtrim(str_replace("\r\n", "\n", (string) $b));
}

/* A value, as the audit log says it - on/off, an option's name, a client's name. */
function settingsLogValue($name, $value) {
    global $mysqli;
    $field = settingsFields()[$name] ?? [];
    $kind = $field['kind'] ?? 'text';
    if ($kind === 'switch') {
        return intval($value) ? 'on' : 'off';
    }
    if ($kind === 'client') {
        if (!intval($value)) {
            return 'none';
        }
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = " . intval($value)));
        return $row ? $row['client_name'] : '#' . intval($value);
    }
    if ($kind === 'account' || $kind === 'calendar') {
        if (!intval($value)) {
            return 'none';
        }
        $row = mysqli_fetch_row(mysqli_query($mysqli, $kind === 'account'
            ? "SELECT account_name FROM accounts WHERE account_id = " . intval($value)
            : "SELECT calendar_name FROM calendars WHERE calendar_id = " . intval($value)));
        return $row ? $row[0] : '#' . intval($value);
    }
    if ($kind === 'category') {
        if (!intval($value)) {
            return 'none';
        }
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT category_name FROM categories WHERE category_id = " . intval($value)));
        return $row ? $row['category_name'] : '#' . intval($value);
    }
    if ($kind === 'select' && isset($field['options'])) {
        $options = $field['options'];
        if ($options === 'themes') {
            $options = settingsThemes();
        } elseif ($options === 'start_pages') {
            $options = settingsStartPages();
        } elseif ($options === 'net_terms') {
            $options = settingsNetTerms();
        } elseif ($options === 'sign_in_alerts') {
            $options = signInAlertOptions();
        } elseif ($options === 'share_max') {
            $options = shareMaxOptions();
        } elseif ($options === 'mail_providers') {
            $options = settingsMailProviders();
        } elseif ($options === 'mail_encryption') {
            $options = settingsMailEncryption();
        } elseif ($options === 'ai_triage') {
            $options = [0 => 'off', 1 => 'suggest', 2 => 'fill in'];
        } elseif ($options === 'quick_ticket_assign') {
            $options = quickTicketAssignChoices();
        } elseif ($options === 'quick_ticket_status') {
            $options = quickTicketStatusChoices();
        } elseif ($options === 'quick_ticket_billable') {
            $options = QUICK_TICKET_BILLABLE;
        } elseif ($options === 'quick_ticket_timer') {
            $options = QUICK_TICKET_TIMER;
        } elseif (is_string($options)) {
            $options = settingsLocalizationArrays()[$options] ?? [];
        }
        if (isset($options[$value])) {
            return $options[$value];
        }
    }
    $value = (string) $value;
    if ($value === '') {
        return 'blank';
    }
    if (is_numeric($value) && strpos($value, '.') !== false) {
        $value = rtrim(rtrim($value, '0'), '.');
    }
    return mb_strlen($value) > 60 ? mb_substr($value, 0, 57) . '...' : $value;
}

/* What changed, a line each - "Next ticket number 4021 → 4100", "Late fees off → on", "Invoice footer changed". */
function settingsChangeLines(array $before, array $changed) {
    $fields = settingsFields();
    $lines = [];
    foreach ($changed as $name => $value) {
        $label = $fields[$name]['label'] ?? $name;
        $kind = $fields[$name]['kind'] ?? 'text';
        if (in_array($kind, ['secret', 'long', 'file'], true) || !empty($fields[$name]['quiet'])) {
            $lines[] = "$label changed";
        } else {
            $lines[] = $label . ' ' . settingsLogValue($name, $before[$name] ?? '') . ' → ' . settingsLogValue($name, $value);
        }
    }
    return $lines;
}

/*
 * Write the settings that changed - settings, or the company's row in
 * companies - each value as given: a number as a number, null as NULL, a
 * password or secret exactly as typed. The changed ones, by name. $before is
 * what settingsCurrent() read.
 */
function settingsWrite($table, array $before, array $after) {
    global $mysqli;
    $table = $table === 'companies' ? 'companies' : 'settings';
    $fields = settingsFields();
    $changed = [];
    foreach ($after as $column => $value) {
        $secret = ($fields[$column]['kind'] ?? '') === 'secret';
        if (!array_key_exists($column, $before) || ($secret ? (string) $before[$column] !== (string) $value : !settingsSame($before[$column], $value))) {
            $changed[$column] = $value;
        }
    }
    if ($changed) {
        $sets = [];
        foreach ($changed as $column => $value) {
            $column_sql = '`' . preg_replace('/[^a-z0-9_]/', '', $column) . '`';
            if ($value === null) {
                $sets[] = "$column_sql = NULL";
            } elseif (is_int($value) || is_float($value)) {
                $sets[] = "$column_sql = " . (is_float($value) ? rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') : $value);
            } elseif (($fields[$column]['kind'] ?? '') === 'secret') {
                // escapeSql() would trim it and take out anything that looks like a tag - a password can have both. The mail
                // passwords and OAuth secrets encrypted (functions/mail_secret.php)
                $value = in_array($column, MAIL_SECRET_COLUMNS, true) && mailSecretReady() ? mailSecretSeal((string) $value) : (string) $value;
                $sets[] = "$column_sql = '" . mysqli_real_escape_string($mysqli, $value) . "'";
            } else {
                $sets[] = "$column_sql = '" . escapeSql((string) $value) . "'";
            }
        }
        mysqli_query($mysqli, "UPDATE $table SET " . implode(', ', $sets) . " WHERE company_id = 1");
    }
    return $changed;
}

/* Save a page's settings in one table, log what changed and say so - the changed ones, by name. */
function settingsSave($page_key, array $before, array $after, $table = 'settings', array $also_changed = []) {
    $changed = settingsWrite($table, $before, $after);
    settingsSaid($page_key, array_merge(settingsChangeLines($before, $changed), $also_changed));
    return $changed;
}

/* Log and say what a save changed - or that it changed nothing. */
function settingsSaid($page_key, array $lines) {
    global $session_name;
    $title = settingsPages()[$page_key]['title'] ?? 'Settings';
    if (!$lines) {
        flashAlert("Nothing changed on " . escapeHtml($title), 'info');
        return;
    }
    logAudit("Settings", "Edit", escapeSql("$session_name changed $title: " . implode('; ', $lines)));
    flashAlert("<strong>" . escapeHtml($title) . "</strong> saved - " . escapeHtml(count($lines) === 1 ? $lines[0] : count($lines) . ' changes'));
}

/*
 * A save with something wrong: back to the page (or $url - a page's tab) with
 * what was typed (bar secrets and files) and what is wrong beside each field -
 * nothing is saved.
 */
function settingsRefuse($page_key, array $errors, $url = null) {
    $fields = settingsFields();
    $values = [];
    foreach ($_POST as $name => $value) {
        if ($name === 'csrf_token' || in_array($fields[$name]['kind'] ?? '', ['secret', 'file'], true) || is_array($value)) {
            continue;
        }
        $values[$name] = (string) $value;
    }
    $_SESSION['settings_kept'] = ['page' => $page_key, 'values' => $values, 'errors' => $errors, 'at' => time()];
    flashAlert('Not saved - ' . (count($errors) === 1 ? 'one thing' : count($errors) . ' things') . ' to put right', 'error');
    redirect($url);
}

/*
 * A picture sent as the logo or favicon - '' when it is all right or nothing
 * was sent, else what is wrong. $types are IMAGETYPE_* constants; an ICO is
 * known by its first four bytes, as getimagesize() reads it but not reliably.
 */
function settingsImageProblem($file, array $extensions, array $types, $kinds, $max_bytes = 5242880) {
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || empty($file['name'])) {
        return '';
    }
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($file['size'] ?? 0) > $max_bytes) {
        return 'That file is too large - up to ' . round($max_bytes / 1048576) . ' MB.';
    }
    if (!checkFileUpload($file, $extensions)) {
        return "That isn't a $kinds file.";
    }
    if ($types === ['ico']) {
        $head = (string) @file_get_contents($file['tmp_name'], false, null, 0, 4);
        return $head === "\x00\x00\x01\x00" ? '' : "That isn't a $kinds file.";
    }
    $image = @getimagesize($file['tmp_name']);
    return $image && in_array($image[2], $types, true) ? '' : "That isn't a $kinds picture.";
}

/* What a numbered record's prefix and number are kept in - the next one's setting names, and the table. */
function settingsNumbering($kind) {
    $numbering = [
        'ticket' => ['prefix' => 'config_ticket_prefix', 'number' => 'config_ticket_next_number', 'table' => 'tickets', 'column' => 'ticket', 'what' => 'ticket'],
        'project' => ['prefix' => 'config_project_prefix', 'number' => 'config_project_next_number', 'table' => 'projects', 'column' => 'project', 'what' => 'project'],
        'quote' => ['prefix' => 'config_quote_prefix', 'number' => 'config_quote_next_number', 'table' => 'quotes', 'column' => 'quote', 'what' => 'quote'],
        'invoice' => ['prefix' => 'config_invoice_prefix', 'number' => 'config_invoice_next_number', 'table' => 'invoices', 'column' => 'invoice', 'what' => 'invoice'],
        'purchase_order' => ['prefix' => 'config_po_prefix', 'number' => 'config_po_next_number', 'table' => 'purchase_orders', 'column' => 'po', 'what' => 'purchase order'],
        'recurring_invoice' => ['prefix' => 'config_recurring_invoice_prefix', 'number' => 'config_recurring_invoice_next_number', 'table' => 'recurring_invoices', 'column' => 'recurring_invoice', 'what' => 'recurring invoice'],
    ];
    return $numbering[$kind];
}

/* The highest number already used with this prefix - 0 when none is. */
function settingsNumberInUse($kind, $prefix) {
    global $mysqli;
    $numbering = settingsNumbering($kind);
    $column = $numbering['column'];
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT MAX({$column}_number) FROM {$numbering['table']} WHERE {$column}_prefix = '" . escapeSql((string) $prefix) . "'"));
    return intval($row[0] ?? 0);
}

/*
 * A prefix and next number, checked - [prefix, number, errors by field]. The
 * prefix is needed (a ticket's only letters and hyphens, as replies by email
 * find their ticket by it); the number has to be past the last one used with
 * that prefix, or two would share it. Left as saved ($saved: prefix and
 * number setting => value), the numbering is not what is being changed, so a
 * clash already there (the page warns of it) doesn't stop the rest saving.
 */
function settingsNumberingCheck($kind, array $post, array $saved = []) {
    $numbering = settingsNumbering($kind);
    $prefix = mb_substr(trim((string) ($post[$numbering['prefix']] ?? '')), 0, 200);
    $number_text = trim((string) ($post[$numbering['number']] ?? ''));
    $number = ctype_digit($number_text) ? intval($number_text) : -1;
    $errors = [];
    if ($prefix === '') {
        $errors[$numbering['prefix']] = 'Every ' . $numbering['what'] . ' number starts with one - TCK-, INV- or the like.';
    } elseif ($kind === 'ticket' && !preg_match('/^[A-Za-z-]+$/', $prefix)) {
        $errors[$numbering['prefix']] = 'Only letters and hyphens - replies by email find their ticket by it.';
    } elseif (preg_match('/\s/', $prefix)) {
        $errors[$numbering['prefix']] = 'No spaces in it.';
    }
    if ($number < 1 || $number > 2000000000) {
        $errors[$numbering['number']] = 'A whole number, 1 or more.';
    } elseif (!isset($errors[$numbering['prefix']])
        && !($saved && $prefix === (string) $saved[$numbering['prefix']] && $number === intval($saved[$numbering['number']]))) {
        $in_use = settingsNumberInUse($kind, $prefix);
        if ($number <= $in_use) {
            $errors[$numbering['number']] = $prefix . $in_use . ' is already in use - the next one has to be ' . ($in_use + 1) . ' or more.';
        }
    }
    return [$prefix, $number, $errors];
}

/*
 * Sending (smtp) or Receiving (imap), checked - [settings after, errors by
 * field]. Off keeps the server and sign-in as they were, for turning it back
 * on. A server takes its name, port and encryption, and a username and
 * password - no username, no password (an SMTP server that takes email
 * without signing in). Google and Microsoft have one server each, so what
 * was saved for one is cleared, the password with it - they sign in with the
 * OAuth app. $post is what the form sent - Admin > Mail's tabs, and the
 * Email step of Get started (functions/getting_started.php).
 */
function settingsMailServerCheck($server, array $before, array $post) {
    $p = "config_{$server}_";
    $standard = "standard_$server";
    $example = $server === 'smtp' ? 'smtp.example.com' : 'imap.example.com';
    $ports = $server === 'smtp' ? '587, 465 or 25' : '993 or 143';
    $provider = (string) ($post[$p . 'provider'] ?? '');
    $username = mb_substr(trim((string) ($post[$p . 'username'] ?? $before[$p . 'username'])), 0, 200);
    $errors = [];
    $after = $before;
    $after[$p . 'provider'] = $provider;

    if (!in_array($provider, ['', $standard, 'google_oauth', 'microsoft_oauth'], true)) {
        $errors[$p . 'provider'] = 'Pick one of these.';

    } elseif ($provider === $standard) {
        $host = trim((string) ($post[$p . 'host'] ?? ''));
        $port = trim((string) ($post[$p . 'port'] ?? ''));
        $encryption = (string) ($post[$p . 'encryption'] ?? '');
        $password = (string) ($post[$p . 'password'] ?? '');

        if ($host === '') {
            $errors[$p . 'host'] = "The server's name - $example, or the like.";
        } elseif (mb_strlen($host) > 200 || !(preg_match('/^[A-Za-z0-9]([A-Za-z0-9._-]*[A-Za-z0-9])?$/', $host) || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP))) {
            $errors[$p . 'host'] = "Only the server's name or IP address - $example. The port and encryption have their own fields.";
        }
        if (!ctype_digit($port) || intval($port) < 1 || intval($port) > 65535) {
            $errors[$p . 'port'] = "A port number - $ports.";
        }
        if (!in_array($encryption, ['', 'tls', 'ssl'], true) && $encryption !== (string) $before[$p . 'encryption']) {
            $errors[$p . 'encryption'] = 'Pick one of these.';
        }
        if (mb_strlen($password) > 200) {
            $errors[$p . 'password'] = 'Up to 200 characters.';
        }
        $password = $username === '' ? '' : ($password !== '' ? $password : (string) $before[$p . 'password']);
        if ($server === 'imap' && $username === '') {
            $errors[$p . 'username'] = 'The mailbox to read - usually its address.';
        } elseif ($username !== '' && $password === '' && !isset($errors[$p . 'password'])) {
            $errors[$p . 'password'] = $server === 'smtp' ? 'And its password - or no username, if the server takes email without signing in.' : 'And its password.';
        }
        $after[$p . 'host'] = $host;
        $after[$p . 'port'] = intval($port);
        $after[$p . 'encryption'] = $encryption;
        $after[$p . 'username'] = $username;
        $after[$p . 'password'] = $password;

    } elseif ($provider !== '') {
        if ($server === 'imap' && $username === '') {
            $errors[$p . 'username'] = 'The mailbox to read - its address.';
        }
        $after[$p . 'host'] = '';
        $after[$p . 'port'] = null;
        $after[$p . 'encryption'] = '';
        $after[$p . 'username'] = $username;
        $after[$p . 'password'] = '';
    }
    return [$after, $errors];
}

/* What is wrong with an email address that may be left empty - '' when nothing is. */
function settingsEmailProblem($email) {
    return $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL) ? 'That is not an email address.' : '';
}

/*
 * The prefix and next number fields, side by side, and the number the next
 * one will get as they are typed (js/settings.js) - with the last one in use.
 */
function settingsNumberingFields($kind, $prefix, $number) {
    $numbering = settingsNumbering($kind);
    $in_use = settingsNumberInUse($kind, (string) $prefix);
    $prefix_shown = (string) settingsValue($numbering['prefix'], $prefix);
    $number_shown = (string) settingsValue($numbering['number'], $number);
    ob_start(); ?>
    <div class="row g-3">
        <div class="col-sm-5"><?= settingsInput($numbering['prefix'], $prefix, ['icon' => 'fa-barcode', 'required' => true, 'maxlength' => 200, 'label' => 'Prefix',
            'pattern' => $kind === 'ticket' ? '[A-Za-z\\-]+' : '[^\s]+', 'title' => $kind === 'ticket' ? 'Only letters and hyphens' : 'No spaces']) ?></div>
        <div class="col-sm-7"><?= settingsInput($numbering['number'], $number, ['icon' => 'fa-hashtag', 'type' => 'number', 'required' => true, 'min' => 1, 'label' => 'Next number']) ?></div>
    </div>
    <div class="itflow-settings-sample itflow-settings-next mt-3" data-settings-next="<?= $numbering['prefix'] ?>,<?= $numbering['number'] ?>"
        data-settings-in-use-prefix="<?= escapeHtml((string) $prefix) ?>" data-settings-in-use-number="<?= $in_use ?>">
        <span class="text-body-secondary">The next <?= escapeHtml($numbering['what']) ?> is</span>
        <span data-settings-next-number><?= escapeHtml($prefix_shown . $number_shown) ?></span>
        <?php if ($in_use) { ?>
            <span class="text-body-secondary fw-normal" data-settings-in-use>- <?= escapeHtml($prefix . $in_use) ?> is the last one made</span>
            <div class="text-danger small fw-normal mt-1" data-settings-clash<?= $prefix_shown !== (string) $prefix || intval($number_shown) > $in_use || settingsError($numbering['number']) !== '' ? ' hidden' : '' ?>>
                <i class="fas fa-exclamation-triangle me-1"></i>That one is already in use - the next one has to be <?= $in_use + 1 ?> or more.
            </div>
        <?php } ?>
    </div>
    <?php return ob_get_clean();
}

/* The pages ITFlow can open on, as page => name - any other page of /agent/ can be typed. */
function settingsStartPages() {
    $pages = ['dashboard.php' => 'Dashboard', 'clients.php' => 'Clients', 'tickets.php' => 'Tickets', 'calendar.php' => 'Calendar', 'projects.php' => 'Projects',
        'invoices.php' => 'Invoices', 'quotes.php' => 'Quotes', 'assets.php' => 'Assets'];
    // Not a page of a part of ITFlow switched off (Admin > Settings > Modules)
    return array_filter($pages, function ($page) {
        return !modulePathOff("agent/$page");
    }, ARRAY_FILTER_USE_KEY);
}

/*
 * What is wrong with a start page - '' when nothing is. It is a page of
 * /agent/ (dashboard.php, reports/income_summary.php?year=2026), as it is put
 * after /agent/ wherever ITFlow opens.
 */
function settingsStartPageProblem($page) {
    if (!preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*\.php(\?[A-Za-z0-9_=&%.+-]*)?$#', $page)) {
        return 'A page of ITFlow, as it is after /agent/ in its address - dashboard.php, or tickets.php?status=Open.';
    }
    if (!is_file(dirname(__DIR__) . '/agent/' . strtok($page, '?'))) {
        return 'There is no such page.';
    }
    return '';
}

/* How mail is sent or read, as the audit log names it - off, a server ITFlow signs in to, or Google or Microsoft by OAuth. */
function settingsMailProviders() {
    return ['' => 'off', 'standard_smtp' => 'SMTP server', 'standard_imap' => 'IMAP server', 'google_oauth' => 'Google Workspace', 'microsoft_oauth' => 'Microsoft 365'];
}

/* A mail server's encryption, as the audit log names it - tls is STARTTLS, ssl is a connection encrypted from the start. */
function settingsMailEncryption() {
    return ['' => 'none', 'tls' => 'STARTTLS', 'ssl' => 'SSL/TLS'];
}

/* The net terms a contract or the default can be, as days => name. */
function settingsNetTerms() {
    return [0 => 'On receipt', 7 => '7 days', 10 => '10 days', 15 => '15 days', 30 => '30 days', 45 => '45 days', 60 => '60 days', 90 => '90 days'];
}

/* The countries, currencies and languages ITFlow offers (includes/settings_localization_array.php), wherever this is called from. */
function settingsLocalizationArrays() {
    static $arrays = null;
    if ($arrays === null) {
        include dirname(__DIR__) . '/includes/settings_localization_array.php';
        $arrays = ['countries' => $countries_array, 'currencies' => $currencies_array, 'locales' => $locales_array, 'country_iso2' => $country_iso2_array];
    }
    return $arrays;
}

/* A website as it is kept - without its http:// and a trailing slash. */
function settingsWebsite($website) {
    return rtrim(preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim((string) $website)), '/');
}
