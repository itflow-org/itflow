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

/*
 * Every settings page, in the order the menu and the overview show them - its
 * title, icon, address, what it is for, and the module it belongs to (hidden
 * from the menu while that is off). The pages had groups, each a heading on
 * the overview (settingsGroups()), until 26.12.7. One with
 * 'under' is a tab of that admin menu entry (adminNavGroups()) instead - or,
 * for 'update', a card on Maintenance > Update, for 'maintenance' a page
 * under that menu heading, and for 'support' a page under Support in the main
 * menu (its url from admin/) - not in the Settings menu or overview, but still
 * found by Find a setting. Pages with the same 'tabs' are
 * one Settings menu entry and one overview tile, a tab each - Tickets' Ticket
 * Statuses, SLAs and Email Rules, and Billing's Invoices and Billing, Quotes,
 * Purchase Orders, Taxes and Payment Methods (adminNavGroups()). 'when' is
 * the name of a function that says whether the page is there at all (Managed
 * Instances, only where config.php turns it on). Pages that are not settings
 * pages of their own (Ticket Statuses, SLAs, Cron and the rest) are here for
 * the settings on them that Find a setting finds (settingsFields()).
 */
function settingsPages() {
    return [
        'company' => ['title' => 'Company Details', 'icon' => 'fa-briefcase', 'url' => 'settings_company.php',
            'about' => 'Your company as it shows on invoices, quotes and emails - its name, address, contact details and logo - its color and tab icon, and its language, currency and timezone.'],
        'ticket' => ['title' => 'Tickets', 'icon' => 'fa-life-ring', 'url' => 'settings_ticket.php', 'module' => 'ticketing', 'tabs' => 'tickets',
            'about' => 'How tickets and projects are numbered, and how tickets are made from email, worked, billed and closed.'],
        'ticket_status' => ['title' => 'Ticket Statuses', 'icon' => 'fa-info-circle', 'url' => 'ticket_statuses.php', 'module' => 'ticketing', 'tabs' => 'tickets',
            'about' => 'The statuses a ticket moves through - your own beside the five built in - and whether each stops the SLA clock.'],
        'sla' => ['title' => 'SLAs', 'icon' => 'fa-stopwatch', 'url' => 'sla.php', 'module' => 'ticketing', 'tabs' => 'tickets',
            'about' => 'Response and resolution targets by priority, the business hours and closure days their clocks run in, and who is warned.'],
        'email_rule' => ['title' => 'Email Rules', 'icon' => 'fa-route', 'url' => 'email_rules.php', 'module' => 'ticketing', 'tabs' => 'tickets',
            'about' => 'Where an address\'s or a domain\'s email goes - a client, a category, a priority or a template - or set aside, with no ticket.'],
        'invoice' => ['title' => 'Invoices and Billing', 'icon' => 'fa-file-invoice-dollar', 'url' => 'settings_invoice.php', 'module' => 'accounting', 'tabs' => 'billing',
            'about' => 'Invoice numbering, the rates and terms a client is billed on without a contract, late fees, who hears of a payment or a quote answered, reminders and statements, how time, expenses and trips are billed, and the accounts payments and expenses start in.'],
        'quote' => ['title' => 'Quotes', 'icon' => 'fa-comment-dollar', 'url' => 'settings_quote.php', 'module' => 'accounting', 'tabs' => 'billing',
            'about' => 'How quotes are numbered, what goes at the foot of them, and how a line is priced from its cost.'],
        'purchase_order' => ['title' => 'Purchase Orders', 'icon' => 'fa-file-signature', 'url' => 'settings_purchase_order.php', 'module' => 'purchasing', 'tabs' => 'billing',
            'about' => 'How purchase orders are numbered, and whether one needs approving before it is ordered.'],
        'tax' => ['title' => 'Taxes', 'icon' => 'fa-balance-scale', 'url' => 'tax_rates.php', 'module' => 'accounting', 'tabs' => 'billing',
            'about' => 'Sales tax, VAT or GST rates, the one new lines get, and whether time, trips and expenses are taxed and discounts come off first.'],
        'payment_method' => ['title' => 'Payment Methods', 'icon' => 'fa-hand-holding-usd', 'url' => 'payment_methods.php', 'module' => 'accounting', 'tabs' => 'billing',
            'about' => 'The ways you are paid and pay, and the one a payment and an expense start with.'],
        'timesheet' => ['title' => 'Timesheets', 'icon' => 'fa-business-time', 'url' => 'settings_timesheet.php', 'module' => 'timesheets', 'tabs' => 'timesheets',
            'about' => 'The pay period, approving and locking timesheets, reminders, how ticket time is counted, the normal week, overtime and lost time.'],
        'charge_code' => ['title' => 'Charge Codes', 'icon' => 'fa-tags', 'url' => 'charge_codes.php', 'module' => 'timesheets', 'tabs' => 'timesheets',
            'about' => 'What people put hours against besides ticket time - work, lost time, leave and breaks - paid or not, and the one closure days are filled in with.'],
        'leave_bank' => ['title' => 'Leave Banks', 'icon' => 'fa-umbrella-beach', 'url' => 'leave_banks.php', 'module' => 'timesheets', 'tabs' => 'timesheets',
            'about' => 'PTO, sick time and the like - the codes that use them up, how they are earned, their maximum and what happens at year end.'],
        'timesheet_people' => ['title' => 'Timesheet People', 'icon' => 'fa-user-clock', 'url' => 'timesheet_people.php', 'module' => 'timesheets', 'tabs' => 'timesheets',
            'about' => 'Who keeps a timesheet, each person\'s normal week, approver, employee ID, pay type, hire date, California rules and leave balances.'],
        'mail' => ['title' => 'Mail', 'icon' => 'fa-envelope', 'url' => 'settings_mail.php',
            'about' => 'The mailbox ITFlow sends from, with the addresses and names emails come from, the one it reads tickets from, a test of each, and a preview of every email.'],
        'security' => ['title' => 'Security', 'icon' => 'fa-shield-alt', 'url' => 'settings_security.php',
            'about' => 'The sign-in page, two-step sign-in for agents and client contacts, passkeys, failed sign-ins and shared links.'],
        'module' => ['title' => 'Modules', 'icon' => 'fa-cube', 'url' => 'settings_module.php',
            'about' => 'The parts of ITFlow in use - IT documentation, ticketing, invoicing, the calendar, the Knowledge Base and its public help center, timesheets, and the client portal and signing up to it.'],
        'text' => ['title' => 'Text Messaging', 'icon' => 'fa-sms', 'url' => 'text_messaging.php', 'under' => 'integrations',
            'about' => 'The texting service ITFlow texts through, and what it texts clients by itself.'],
        'logs' => ['title' => 'Log Settings', 'icon' => 'fa-scroll', 'url' => 'settings_logs.php', 'under' => 'logs',
            'about' => 'How long the audit log is kept, and sending log entries on to a syslog server or SIEM.'],
        'warranty' => ['title' => 'Warranty Lookup', 'icon' => 'fa-shield-alt', 'url' => 'settings_warranty.php', 'under' => 'integrations', 'module' => 'itdoc',
            'about' => 'An asset\'s warranty and purchase dates filled in from its serial number - asked of Dell, HP and Lenovo.'],
        'calendar_sync' => ['title' => 'Calendar Sync', 'icon' => 'fa-calendar-check', 'url' => 'settings_calendar_sync.php', 'under' => 'integrations', 'module' => 'calendar',
            'about' => 'The calendars agents can connect, kept in step with their bookings and calendar entries - Microsoft 365 and CalDAV.'],
        'telemetry' => ['title' => 'Nightly Report', 'icon' => 'fa-satellite-dish', 'url' => 'update.php', 'under' => 'update',
            'about' => 'Whether ITFlow tells the ITFlow project, each night, how it is being used.'],
        'users' => ['title' => 'Users', 'icon' => 'fa-users', 'url' => 'users.php', 'under' => 'users',
            'about' => 'Who signs in to ITFlow, their roles, and what an hour of their time costs.'],
        'cron' => ['title' => 'Cron', 'icon' => 'fa-clock', 'url' => 'cron.php', 'under' => 'maintenance',
            'about' => 'The jobs ITFlow runs by itself, when, whether they are running, and who is emailed when one fails.'],
        'backup' => ['title' => 'Backup', 'icon' => 'fa-cloud-upload-alt', 'url' => 'backup.php', 'under' => 'maintenance',
            'about' => 'Backups made each night or by hand, what they hold and how many are kept.'],
        'managed' => ['title' => 'Managed Instances', 'icon' => 'fa-network-wired', 'url' => '../agent/managed_instances.php', 'under' => 'support', 'when' => 'managerEnabled',
            'about' => 'The ITFlow installs this one looks after, and which of their problems open tickets here.'],
    ];
}

/* Whether a page's module is in use - a page for one that is off is hidden from the menu, and shown faded on the overview. */
function settingsPageAvailable(array $page) {
    return (empty($page['module']) || moduleOn($page['module'])) && settingsPageThere($page);
}

/* Whether a page is there at all - one with 'when' only while that says so (Managed Instances, where config.php turns it on). */
function settingsPageThere(array $page) {
    return empty($page['when']) || (function_exists($page['when']) && call_user_func($page['when']));
}

/*
 * Where a page is, from the admin menu, as Find a setting says it - Tickets,
 * Billing › Quotes, Integrations › Text Messaging, Maintenance › Cron, Update.
 * A Settings page leaves Settings out; its tab is named when it isn't the
 * entry's own name. A list of names.
 */
function settingsPagePlace(array $page) {
    $key = $page['under'] ?? $page['tabs'] ?? '';
    if ($key === '') {
        return [$page['title']];
    }
    $group = adminNavGroups()[$key] ?? null;
    if ($group === null) {
        $headings = ['maintenance' => 'Maintenance', 'support' => 'Support'];
        return [$headings[$key] ?? ucfirst($key), $page['title']];
    }
    $tab = '';
    foreach ($group['pages'] as $group_page) {
        if ($group_page['file'] === $page['url']) {
            $tab = $group_page['label'];
        }
    }
    // A card on a page rather than a tab - the nightly report, on Update
    if ($tab === '' && !empty($page['tabs'])) {
        $tab = $page['title'];
    }
    return $tab !== '' && $tab !== $group['label'] ? [$group['label'], $tab] : [$group['label']];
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
        case 'timesheets':
            // Off until switched on - and before database 4.5.9 adds it
            return intval($GLOBALS['config_module_enable_timesheets'] ?? 0) === 1;
    }
    return $on("config_module_enable_$module");
}

/*
 * What a page, window or API call says when its module is off - or, for one
 * that comes with another, when that one is off.
 */
function moduleOffText($module) {
    $names = ['dispatch' => 'Dispatch is', 'bookkeeping' => 'Bookkeeping is', 'trips' => 'Trips are', 'calendar' => 'The calendar is', 'purchasing' => 'Purchasing is', 'kb' => 'The Knowledge Base is', 'timesheets' => 'Timesheets are',
        'itdoc' => 'IT documentation is', 'ticketing' => 'Ticketing is', 'accounting' => 'Invoicing and accounting are', 'portal' => 'The client portal is'];
    $comes_with = ['dispatch' => 'ticketing', 'bookkeeping' => 'accounting', 'trips' => 'accounting', 'purchasing' => 'accounting'];
    $parent = $comes_with[$module] ?? '';
    if ($parent && !moduleOn($parent)) {
        return preg_replace('/ (is|are)$/', '', $names[$module]) . ' come' . ($module === 'trips' ? '' : 's') . ' with ' . ($parent === 'ticketing' ? 'ticketing' : 'invoicing')
            . ', which is switched off - an admin switches it on in Admin > Settings > Modules.';
    }
    return ($names[$module] ?? 'That is') . ' switched off - an admin switches ' . (in_array($module, ['trips', 'accounting', 'timesheets'], true) ? 'them' : 'it') . ' on in Admin > Settings > Modules.';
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
            'agent/modals/kb/kb_article_from_ticket.php',
            'admin/ticket_statuses.php', 'admin/ticket_templates.php', 'admin/ticket_template.php', 'admin/project_templates.php', 'admin/project_template.php',
            'admin/settings_ticket.php', 'admin/sla.php', 'admin/canned_responses.php', 'admin/email_rules.php',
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
            'admin/vendor_templates.php', 'admin/vendor_template.php', 'admin/network_platforms.php', 'admin/settings_warranty.php', 'admin/browser_addons.php',
            'admin/modals/asset_type/', 'admin/modals/document_template/', 'admin/modals/software_template/', 'admin/modals/vendor_template/',
            'client/assets.php', 'client/asset.php', 'client/licenses.php', 'client/domains.php', 'client/certificates.php', 'client/documents.php',
            'client/document.php', 'client/document_add.php', 'client/file.php',
            'guest/share.php', 'guest/guest_view_item.php',
        ],
        'accounting' => [
            'agent/quotes.php', 'agent/quote.php', 'agent/invoices.php', 'agent/invoice.php', 'agent/recurring_invoices.php', 'agent/recurring_invoice.php',
            'agent/payments.php', 'agent/statement_import.php', 'agent/expenses.php', 'agent/expense_receipt.php', 'agent/recurring_expenses.php',
            'agent/products.php', 'agent/product.php', 'agent/products_count.php', 'agent/products_reprice.php', 'agent/unbilled_time.php',
            'agent/contracts.php', 'agent/contract.php', 'agent/contract_document.php',
            'agent/modals/quote/', 'agent/modals/invoice/', 'agent/modals/recurring_invoice/', 'agent/modals/payment/', 'agent/modals/revenue/', 'agent/modals/income/',
            'agent/modals/expense/', 'agent/modals/recurring_expense/', 'agent/modals/product/', 'agent/modals/billing/', 'agent/modals/contract/',
            'agent/modals/client/client_bulk_add_contract.php', 'agent/modals/client/client_contract_pick.php', 'agent/modals/client/client_credit_add.php',
            'agent/modals/client/client_statement.php',
            'admin/payment_methods.php', 'admin/payment_providers.php', 'admin/tax_rates.php', 'admin/settings_invoice.php',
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
        'bookkeeping' => ['agent/accounts.php', 'agent/reconcile.php', 'agent/transactions.php', 'agent/statement_import.php',
            'agent/modals/account/', 'agent/modals/transfer/', 'agent/modals/transaction/', 'agent/modals/statement/'],
        'trips' => ['agent/trips.php', 'agent/modals/trip/'],
        'calendar' => ['agent/calendar.php', 'agent/modals/calendar/'],
        'kb' => ['agent/kb.php', 'agent/kb_article.php', 'agent/kb_file.php', 'agent/modals/kb/',
            'client/kb.php', 'client/kb_article.php', 'client/kb_file.php'],
        'portal' => ['admin/modals/portal_user/'],
        'timesheets' => ['agent/timesheet.php', 'agent/timesheets.php', 'agent/modals/timesheet/',
            'admin/settings_timesheet.php', 'admin/charge_codes.php', 'admin/leave_banks.php', 'admin/timesheet_people.php', 'admin/modals/timesheet/'],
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
        modalRefuse($message, 'Switched Off', 'fa-power-off');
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
        flashAlert('That part of the portal isn\'t available', 'error');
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
 * lit) and a count for its badge (count, title, tone). A page for a module
 * that is off is left out, and a group with none left has no entry. Users,
 * Lists, Ticket Workflow and Update became groups in 26.12.7 - each page kept
 * its own address; Integrations, with an overview of its own (admin/integrations.php,
 * integrationsOverview()), and API Keys under Users, in 26.12.7 too. Ticket
 * Workflow's pages became tabs of Settings > Tickets, and Taxes and Payment
 * Methods of Settings > Billing, in 26.12.7 as well - those two groups are
 * Settings menu entries (settingsPages()' 'tabs'), with no entry of their own.
 */
function adminNavGroups() {
    global $config_module_enable_ticketing, $config_module_enable_accounting, $config_module_enable_itdoc, $config_module_enable_calendar;
    static $groups = null; // the side menu and the page's tabs both ask
    if ($groups !== null) {
        return $groups;
    }
    $ticketing = !empty($config_module_enable_ticketing);
    $accounting = !empty($config_module_enable_accounting);
    $itdoc = !empty($config_module_enable_itdoc);
    $calendar = intval($config_module_enable_calendar ?? 1) === 1;
    // A provider's clients page is its family's tab - an RMM's clients, or a network platform's sites
    $rmm_clients = basename($_SERVER['PHP_SELF'] ?? '') === 'rmm_clients.php' && function_exists('rmmFamily') && function_exists('rmmProviderRow')
        ? rmmFamily(rmmProviderRow($_GET['provider_id'] ?? 0) ?? '') : '';
    return $groups = [
        'users' => ['label' => 'Users', 'icon' => 'fa-users', 'pages' => array_values(array_filter([
            ['file' => 'users.php', 'icon' => 'fa-users', 'label' => 'Users'],
            ['file' => 'roles.php', 'icon' => 'fa-user-shield', 'label' => 'Roles'],
            ['file' => 'api_keys.php', 'icon' => 'fa-key', 'label' => 'API Keys'],
            $itdoc ? ['file' => 'browser_addons.php', 'icon' => 'fa-puzzle-piece', 'label' => 'Browser Add-on'] : null,
        ]))],
        'lists' => ['label' => 'Lists', 'icon' => 'fa-list', 'pages' => array_values(array_filter([
            ['file' => 'tags.php', 'icon' => 'fa-tags', 'label' => 'Tags'],
            ['file' => 'categories.php', 'icon' => 'fa-list-ul', 'label' => 'Categories'],
            $itdoc ? ['file' => 'asset_types.php', 'icon' => 'fa-layer-group', 'label' => 'Asset Types'] : null,
            ['file' => 'custom_links.php', 'icon' => 'fa-external-link-alt', 'label' => 'Custom Links'],
        ]))],
        'tickets' => ['label' => 'Tickets', 'icon' => 'fa-life-ring', 'about' => 'How tickets and projects are numbered and made from email, how a ticket is worked, billed and closed - and its statuses, SLAs and business hours, and the rules for where email goes.',
            'pages' => array_values(array_filter([
                $ticketing ? ['file' => 'settings_ticket.php', 'icon' => 'fa-life-ring', 'label' => 'Tickets'] : null,
                $ticketing ? ['file' => 'ticket_statuses.php', 'icon' => 'fa-info-circle', 'label' => 'Statuses'] : null,
                $ticketing ? ['file' => 'sla.php', 'icon' => 'fa-stopwatch', 'label' => 'SLAs'] : null,
                $ticketing && (mailRouteReady() || mailIgnoreReady()) ? ['file' => 'email_rules.php', 'icon' => 'fa-route', 'label' => 'Email Rules'] : null,
            ]))],
        'billing' => ['label' => 'Billing', 'icon' => 'fa-file-invoice-dollar', 'about' => 'Invoices, quotes and purchase orders - their numbering, the rates and terms a client is billed on, reminders and late fees, how time, expenses and trips are billed and quote lines priced - and taxes and payment methods.',
            'pages' => array_values(array_filter([
                $accounting ? ['file' => 'settings_invoice.php', 'icon' => 'fa-file-invoice-dollar', 'label' => 'Invoices and Billing'] : null,
                $accounting ? ['file' => 'settings_quote.php', 'icon' => 'fa-comment-dollar', 'label' => 'Quotes'] : null,
                $accounting && moduleOn('purchasing') ? ['file' => 'settings_purchase_order.php', 'icon' => 'fa-file-signature', 'label' => 'Purchase Orders'] : null,
                $accounting ? ['file' => 'tax_rates.php', 'icon' => 'fa-balance-scale', 'label' => 'Taxes'] : null,
                $accounting ? ['file' => 'payment_methods.php', 'icon' => 'fa-hand-holding-usd', 'label' => 'Payment Methods'] : null,
            ]))],
        'timesheets' => ['label' => 'Timesheets', 'icon' => 'fa-business-time', 'about' => 'The pay period, approving, reminders and how hours are counted - and charge codes, leave banks and each person\'s timesheet details.',
            'pages' => moduleOn('timesheets') ? [
                ['file' => 'settings_timesheet.php', 'icon' => 'fa-business-time', 'label' => 'Timesheets'],
                ['file' => 'charge_codes.php', 'icon' => 'fa-tags', 'label' => 'Charge Codes'],
                ['file' => 'leave_banks.php', 'icon' => 'fa-umbrella-beach', 'label' => 'Leave Banks'],
                ['file' => 'timesheet_people.php', 'icon' => 'fa-user-clock', 'label' => 'People'],
            ] : []],
        'update' => ['label' => 'Update', 'icon' => 'fa-download', 'pages' => [
            ['file' => 'update.php', 'icon' => 'fa-download', 'label' => 'Update'],
            ['file' => 'debug.php', 'icon' => 'fa-bug', 'label' => 'Debug'],
        ]],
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
            $itdoc ? ['file' => 'software_templates.php', 'icon' => 'fa-cube', 'label' => 'Licenses', 'also' => ['software_template.php']] : null,
            $itdoc ? ['file' => 'document_templates.php', 'icon' => 'fa-file-alt', 'label' => 'Documents', 'also' => ['document_template.php']] : null,
        ]))],
        'integrations' => ['label' => 'Integrations', 'icon' => 'fa-plug', 'pages' => array_values(array_filter([
            ['file' => 'integrations.php', 'icon' => 'fa-th-large', 'label' => 'Overview'],
            $accounting ? ['file' => 'payment_providers.php', 'icon' => 'fa-credit-card', 'label' => 'Payment Providers', 'also' => ['saved_payment_methods.php']] : null,
            ['file' => 'ai_providers.php', 'icon' => 'fa-robot', 'label' => 'AI Providers', 'also' => ['ai_models.php', 'ai_usage.php']],
            ['file' => 'text_messaging.php', 'icon' => 'fa-sms', 'label' => 'Text Messaging', 'also' => ['text_messages.php'],
                'count' => smsProvider() ? smsFailedRecently() : 0, 'title' => 'Texts that failed to send in the last week', 'tone' => 'text-bg-danger'],
            ['file' => 'rmm_providers.php', 'icon' => 'fa-laptop-medical', 'label' => 'RMM Providers', 'also' => $rmm_clients === 'rmm' ? ['rmm_clients.php'] : []],
            $itdoc ? ['file' => 'network_platforms.php', 'icon' => 'fa-network-wired', 'label' => 'Network Platforms', 'also' => $rmm_clients === 'network' ? ['rmm_clients.php'] : []] : null,
            ['file' => 'phone_systems.php', 'icon' => 'fa-phone-volume', 'label' => 'Phone Systems', 'also' => ['phone_domains.php']],
            $itdoc ? ['file' => 'settings_warranty.php', 'icon' => 'fa-shield-alt', 'label' => 'Warranty Lookup'] : null,
            $calendar ? ['file' => 'settings_calendar_sync.php', 'icon' => 'fa-calendar-check', 'label' => 'Calendar Sync'] : null,
            ['file' => 'identity_providers.php', 'icon' => 'fa-id-badge', 'label' => 'Identity Providers'],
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

/*
 * Admin > Integrations' cards - each other page of the group (adminNavGroups()), with what it connects to
 * and whether it is set up: ['file', 'icon', 'label', 'about', 'state' ('on', 'off' - set up but turned off -
 * or 'none'), 'now' (what with, '' for none)]. A table that isn't there yet - its database update still to run - reads as none.
 */
function integrationsOverview() {
    global $mysqli;
    $names = function ($sql) use ($mysqli) {
        try {
            return array_column(mysqli_fetch_all(mysqli_query($mysqli, $sql)), 0);
        } catch (Throwable $e) {
            return [];
        }
    };
    $list = function (array $names) {
        $names = array_values(array_unique(array_filter(array_map('trim', $names))));
        return count($names) > 2 ? $names[0] . ', ' . $names[1] . ' and ' . (count($names) - 2) . ' more' : implode(' and ', $names);
    };
    $state = function (array $on, array $all) use ($list) {
        return $on ? ['on', $list($on)] : ($all ? ['off', $list($all) . ' - turned off'] : ['none', '']);
    };
    $rmm_kinds = function ($family) {
        $kinds = function_exists('rmmProviderKinds') ? array_keys(rmmProviderKinds($family)) : [];
        return $kinds ? "rmm_provider_kind IN ('" . implode("','", array_map('escapeSql', $kinds)) . "')" : '0';
    };
    $about = [
        'payment_providers.php' => 'Clients pay invoices by card, save a card and pay by autopay - Stripe.',
        'ai_providers.php' => 'AI for ticket summaries, triage, rewording and more - OpenAI, Anthropic, Ollama or any compatible service.',
        'text_messaging.php' => 'Texts from clients open tickets, agents reply by text, and clients are texted about their tickets and invoices.',
        'rmm_providers.php' => 'Devices come in as assets, and alerts can open tickets - Tactical RMM.',
        'network_platforms.php' => 'Gateways, switches and access points come in as assets - UniFi.',
        'phone_systems.php' => 'Calls pop up with who is calling, and calls are logged on clients - FusionPBX.',
        'settings_warranty.php' => 'An asset\'s warranty and purchase dates from its serial number - Dell, HP and Lenovo.',
        'settings_calendar_sync.php' => 'Agents\' own calendars kept in step with their bookings, and their appointments shown as busy - Microsoft 365, Nextcloud and other CalDAV.',
        'identity_providers.php' => 'Agents and client contacts sign in with Microsoft 365, Google Workspace, Nextcloud or their mail password.',
    ];
    $cards = [];
    foreach (adminNavGroups()['integrations']['pages'] as $page) {
        $file = $page['file'];
        if (!isset($about[$file])) {
            continue;
        }
        switch ($file) {
            case 'payment_providers.php':
                [$st, $now] = $state($names("SELECT payment_provider_name FROM payment_providers WHERE payment_provider_active = 1"), $names("SELECT payment_provider_name FROM payment_providers"));
                break;
            case 'ai_providers.php':
                $all = $names("SELECT ai_provider_name FROM ai_providers");
                [$st, $now] = $all ? ['on', $list($all)] : ['none', ''];
                break;
            case 'text_messaging.php':
                $provider = smsProvider();
                [$st, $now] = $provider ? ['on', $provider['sms_provider_name'] . (smsReady() ? '' : ', receive only')] : $state([], $names("SELECT sms_provider_name FROM sms_providers"));
                break;
            case 'rmm_providers.php':
            case 'network_platforms.php':
                $kind_sql = $rmm_kinds($file === 'rmm_providers.php' ? 'rmm' : 'network');
                [$st, $now] = $state($names("SELECT rmm_provider_name FROM rmm_providers WHERE rmm_provider_active = 1 AND $kind_sql"), $names("SELECT rmm_provider_name FROM rmm_providers WHERE $kind_sql"));
                break;
            case 'phone_systems.php':
                [$st, $now] = $state($names("SELECT phone_system_name FROM phone_systems WHERE phone_system_active = 1"), $names("SELECT phone_system_name FROM phone_systems"));
                break;
            case 'settings_warranty.php':
                $ready = array_keys(array_filter(warrantySettings()['ready']));
                $makers = array_map(function ($maker) {
                    return $maker === 'hp' ? 'HP' : ucfirst($maker);
                }, $ready);
                [$st, $now] = $ready ? ['on', $list($makers) . (count($ready) < 3 ? ' - ' . (count($ready) === 1 ? 'add keys for the others' : 'add a key for the other') : '')] : ['none', ''];
                break;
            case 'identity_providers.php':
                [$st, $now] = $state(array_column(identityProvidersOn(), 'identity_provider_name'), $names("SELECT identity_provider_name FROM identity_providers"));
                break;
            case 'settings_calendar_sync.php':
                $ready = array_column(calendarSyncKindsReady(), 'name');
                $connected = count($names("SELECT calendar_connection_user_id FROM calendar_connections"));
                [$st, $now] = $ready ? ['on', $list($ready) . ' - ' . $connected . ' agent' . ($connected === 1 ? '' : 's') . ' connected'] : ['none', ''];
                break;
        }
        $cards[] = $page + ['about' => $about[$file], 'state' => $st, 'now' => $now];
    }
    return $cards;
}

/* The tabs atop a group's pages, the one open lit - nothing when the group has just one page. HTML. */
function adminNavGroupTabsHtml($key) {
    $group = adminNavGroups()[$key] ?? null;
    if (!$group || count($group['pages']) < 2) {
        return '';
    }
    $here = basename($_SERVER['PHP_SELF'] ?? '');
    return pageTabsHtml(array_map(function ($page) use ($here) {
        return ['url' => $page['file'], 'icon' => $page['icon'], 'label' => $page['label'], 'active' => $here === $page['file'] || in_array($here, $page['also'] ?? [], true),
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
        'company_tax_id' => ['page' => 'company', 'section' => 'Your company', 'label' => 'Tax ID', 'words' => 'vat ein abn gst tax number show on invoice'],
        'config_internal_client_id' => ['page' => 'company', 'section' => 'Your company', 'label' => 'Your own client record', 'kind' => 'client',
            'words' => 'internal client own company msp internal tickets office offices branch location site other offices second office where agents work'],
        'company_address' => ['page' => 'company', 'section' => 'Address', 'label' => 'Street address', 'words' => 'address street'],
        'company_city' => ['page' => 'company', 'section' => 'Address', 'label' => 'City', 'words' => 'town'],
        'company_state' => ['page' => 'company', 'section' => 'Address', 'label' => 'State / province', 'words' => 'state province county region'],
        'company_zip' => ['page' => 'company', 'section' => 'Address', 'label' => 'Postal code', 'words' => 'zip postcode'],
        'company_country' => ['page' => 'company', 'section' => 'Address', 'label' => 'Country', 'words' => 'nation'],
        'company_phone_country_code' => ['page' => 'company', 'section' => 'Contact', 'label' => 'Phone country code', 'search' => false],
        'company_phone' => ['page' => 'company', 'section' => 'Contact', 'label' => 'Phone', 'words' => 'telephone number call'],
        'company_email' => ['page' => 'company', 'section' => 'Contact', 'label' => 'Email', 'words' => 'email address contact'],
        'company_website' => ['page' => 'company', 'section' => 'Contact', 'label' => 'Website', 'words' => 'web site url domain'],
        'company_logo' => ['page' => 'company', 'section' => 'Logo and branding', 'label' => 'Wide logo', 'kind' => 'file', 'words' => 'logo image picture branding invoice email portal sign in sidebar'],
        'company_logo_dark' => ['page' => 'company', 'section' => 'Logo and branding', 'label' => 'Wide logo for dark backgrounds', 'kind' => 'file',
            'words' => 'logo dark mode dark theme white logo inverted branding portal sidebar'],
        'company_logo_square' => ['page' => 'company', 'section' => 'Logo and branding', 'label' => 'Square logo', 'kind' => 'file', 'words' => 'logo icon mark branding favicon browser tab icon bookmark'],
        'company_logo_square_dark' => ['page' => 'company', 'section' => 'Logo and branding', 'label' => 'Square logo for dark backgrounds', 'kind' => 'file',
            'words' => 'logo icon mark favicon browser tab dark mode dark theme white logo'],

        // Company details - branding, and language, currency and timezone (Theme and Localization until 26.12)
        'config_theme' => ['page' => 'company', 'section' => 'Logo and branding', 'label' => 'Theme color', 'kind' => 'select', 'options' => 'themes',
            'words' => 'theme color colour accent top bar branding'],
        'company_locale' => ['page' => 'company', 'section' => 'Language, currency and timezone', 'label' => 'Language', 'kind' => 'select', 'options' => 'locales',
            'words' => 'locale localization language number date format week start first day calendar sunday monday'],
        'company_currency' => ['page' => 'company', 'section' => 'Language, currency and timezone', 'label' => 'Currency', 'kind' => 'select', 'options' => 'currencies',
            'words' => 'currency localization money usd eur gbp'],
        'config_timezone' => ['page' => 'company', 'section' => 'Language, currency and timezone', 'label' => 'Timezone', 'words' => 'time zone localization clock utc'],

        // Tickets
        'config_ticket_prefix' => ['page' => 'ticket', 'section' => 'Numbering', 'label' => 'Ticket prefix', 'words' => 'ticket number tck prefix'],
        'config_ticket_next_number' => ['page' => 'ticket', 'section' => 'Numbering', 'label' => 'Next ticket number', 'words' => 'ticket number counter'],
        'config_ticket_email_parse' => ['page' => 'ticket', 'section' => 'Email to ticket', 'label' => 'Turn emails into tickets', 'words' => 'email to ticket parser parse inbound imap mailbox'] + $on_off,
        'config_ticket_email_parse_unknown_senders' => ['page' => 'ticket', 'section' => 'Email to ticket', 'label' => 'From unknown senders too', 'words' => 'unknown senders domains anyone email'] + $on_off,
        'config_ticket_email_copy' => ['page' => 'ticket', 'section' => 'Emails about a ticket', 'label' => 'One email, with the CCs copied in',
            'words' => 'cc ccs copy copied watchers one email each separate recipients reply all'] + $on_off,
        'config_ticket_email_relay' => ['page' => 'ticket', 'section' => 'Emails about a ticket', 'label' => 'Pass a client\'s reply on to the CCs',
            'words' => 'relay forward client reply cc ccs watchers copied notify pass on'] + $on_off,
        'config_ticket_client_general_notifications' => ['page' => 'ticket', 'section' => 'Emails about a ticket', 'label' => 'Email clients about their tickets', 'words' => 'ticket notification client email opened closed'] + $on_off,
        'config_ticket_sms_parse' => ['page' => 'ticket', 'section' => 'Text to ticket', 'label' => 'Turn texts into tickets', 'words' => 'text sms message mobile phone skyetel to ticket'] + $on_off,
        'config_ticket_sms_unknown_senders' => ['page' => 'ticket', 'section' => 'Text to ticket', 'label' => 'From unknown numbers too', 'words' => 'text sms unknown numbers anyone'] + $on_off,
        'config_ticket_reply_assigns' => ['page' => 'ticket', 'section' => 'Working a ticket', 'label' => 'Assign an unassigned ticket to the first agent to reply',
            'words' => 'assign assigned first reply respond responder take own technician unassigned automatic'] + $on_off,
        'config_ticket_default_billable' => ['page' => 'ticket', 'section' => 'Working a ticket', 'label' => 'New tickets are billable', 'words' => 'billable default bill'] + $on_off,
        'config_ticket_autoclose_hours' => ['page' => 'ticket', 'section' => 'Working a ticket', 'label' => 'Close resolved tickets after', 'words' => 'auto close autoclose resolved hours'],
        'config_ticket_new_ticket_notification_email' => ['page' => 'ticket', 'section' => 'New tickets', 'label' => 'Email new tickets to', 'words' => 'new ticket notification email distribution list alert'],
        'config_ticket_ai_triage' => ['page' => 'ticket', 'section' => 'New tickets', 'label' => 'Triage new tickets with AI', 'kind' => 'select', 'options' => 'ai_triage',
            'words' => 'ai artificial intelligence triage category priority automatic sort'],
        'config_project_prefix' => ['page' => 'ticket', 'section' => 'Projects', 'label' => 'Project prefix', 'words' => 'project number prj prefix'],
        'config_project_next_number' => ['page' => 'ticket', 'section' => 'Projects', 'label' => 'Next project number', 'words' => 'project number counter'],
        'config_project_tickets_apart' => ['page' => 'ticket', 'section' => 'Projects', 'label' => 'Keep project tickets apart', 'kind' => 'switch', 'words' => 'project tickets sla service desk queue separate apart'],

        // Purchase orders
        'config_po_prefix' => ['page' => 'purchase_order', 'section' => 'Numbering', 'label' => 'Purchase order prefix', 'words' => 'po number prefix purchasing'],
        'config_po_next_number' => ['page' => 'purchase_order', 'section' => 'Numbering', 'label' => 'Next purchase order number', 'words' => 'po number counter purchasing'],
        'config_po_approval_over' => ['page' => 'purchase_order', 'section' => 'Approval', 'label' => 'Approve purchase orders over', 'words' => 'po approval approve approver sign off amount threshold limit purchasing'],

        // Quotes
        'config_quote_prefix' => ['page' => 'quote', 'section' => 'Numbering', 'label' => 'Quote prefix', 'words' => 'quote number quo prefix estimate'],
        'config_quote_next_number' => ['page' => 'quote', 'section' => 'Numbering', 'label' => 'Next quote number', 'words' => 'quote number counter'],
        'config_quote_footer' => ['page' => 'quote', 'section' => 'Footer', 'label' => 'Quote footer', 'kind' => 'long', 'words' => 'quote footer terms text'],
        'config_quote_price_method' => ['page' => 'quote', 'section' => 'Pricing', 'label' => 'Price lines by', 'kind' => 'select', 'words' => 'markup margin cost price profit'],
        'config_quote_price_percent' => ['page' => 'quote', 'section' => 'Pricing', 'label' => 'Markup or margin %', 'words' => 'markup margin percent percentage cost'],

        // Invoices and billing
        'config_invoice_prefix' => ['page' => 'invoice', 'section' => 'Numbering', 'label' => 'Invoice prefix', 'words' => 'invoice number inv prefix'],
        'config_invoice_next_number' => ['page' => 'invoice', 'section' => 'Numbering', 'label' => 'Next invoice number', 'words' => 'invoice number counter'],
        'config_recurring_invoice_prefix' => ['page' => 'invoice', 'section' => 'Numbering', 'label' => 'Recurring invoice prefix', 'words' => 'recurring invoice number rec prefix'],
        'config_recurring_invoice_next_number' => ['page' => 'invoice', 'section' => 'Numbering', 'label' => 'Next recurring invoice number', 'words' => 'recurring invoice number'],
        'config_default_net_terms' => ['page' => 'invoice', 'section' => 'Rates and terms', 'label' => 'Net terms', 'kind' => 'select', 'options' => 'net_terms',
            'words' => 'payment terms due days net 30 client contract default defaults'],
        'config_default_hourly_rate' => ['page' => 'invoice', 'section' => 'Rates and terms', 'label' => 'Hourly rate', 'words' => 'rate per hour labour labor billing client contract default defaults'],
        'config_default_after_hours_rate' => ['page' => 'invoice', 'section' => 'Rates and terms', 'label' => 'After-hours rate', 'words' => 'after hours rate evening weekend overtime out of hours billing contract default'],
        'config_invoice_footer' => ['page' => 'invoice', 'section' => 'On the invoice', 'label' => 'Invoice footer', 'kind' => 'long', 'words' => 'invoice footer terms bank details text'],
        'config_invoice_offer_autopay' => ['page' => 'invoice', 'section' => 'Payments and answers', 'label' => 'Offer autopay on recurring invoices', 'words' => 'autopay automatic payment recurring card offer set up'] + $on_off,
        'config_billing_notification_email' => ['page' => 'invoice', 'section' => 'Payments and answers', 'label' => 'Email billing notices to',
            'words' => 'paid notification email stripe payment quote accepted declined answers notify'],
        'reminder_before' => ['page' => 'invoice', 'section' => 'Reminders, late fees and statements', 'label' => 'Remind before it is due', 'words' => 'payment reminders days before due dunning'],
        'reminder_after' => ['page' => 'invoice', 'section' => 'Reminders, late fees and statements', 'label' => 'Remind after it is due', 'words' => 'payment reminders days late overdue dunning'],
        'config_invoice_reminder_days' => ['page' => 'invoice', 'section' => 'Reminders, late fees and statements', 'label' => 'Reminder days', 'search' => false],
        'config_invoice_late_fee_percent' => ['page' => 'invoice', 'section' => 'Reminders, late fees and statements', 'label' => 'Each late fee', 'words' => 'late fees percent overdue charge penalty'],
        'config_statement_monthly' => ['page' => 'invoice', 'section' => 'Reminders, late fees and statements', 'label' => 'Monthly statements', 'words' => 'statement balance monthly'] + $on_off,
        'config_time_increment' => ['page' => 'invoice', 'section' => 'Time and expenses', 'label' => 'Round time', 'kind' => 'select',
            'options' => [6 => '6 minutes', 12 => '12 minutes', 15 => '15 minutes', 30 => '30 minutes', 60 => 'an hour'], 'words' => 'round time rounding round up nearest increment minutes billable time'],
        // One Round time list with the increment, from 26.12.7 - named here for the audit log's words
        'config_time_rounding' => ['page' => 'invoice', 'section' => 'Time and expenses', 'label' => 'Rounding', 'kind' => 'select', 'options' => ['nearest' => 'to the nearest', 'up' => 'always up'],
            'search' => false],
        'config_time_minimum' => ['page' => 'invoice', 'section' => 'Time and expenses', 'label' => 'Least a ticket bills', 'kind' => 'select',
            'options' => [0 => 'no minimum', 15 => '15 minutes', 30 => '30 minutes', 60 => '1 hour', 120 => '2 hours'], 'words' => 'minimum time billable'],
        'config_time_item_name' => ['page' => 'invoice', 'section' => 'Time and expenses', 'label' => 'Invoice line for time', 'words' => 'support hourly line item name'],
        'config_expense_markup' => ['page' => 'invoice', 'section' => 'Time and expenses', 'label' => 'Expense markup', 'words' => 'markup billable expenses percent'],
        'config_mileage_unit' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Distance in', 'kind' => 'select', 'options' => ['mi' => 'miles', 'km' => 'kilometers'],
            'words' => 'miles kilometres km mileage unit'],
        'config_mileage_rate' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Paid back a mile', 'words' => 'mileage reimbursement rate irs'],
        'config_trip_charge' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Trip charge', 'words' => 'trip charge travel fee call out'],
        'config_trip_bill_rate' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Trips billed a mile', 'words' => 'trip billing rate mile'],
        'config_trip_included' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'The trip charge covers the first', 'words' => 'trip included distance'],
        'config_trip_item_name' => ['page' => 'invoice', 'section' => 'Trips and mileage', 'label' => 'Invoice line for trips', 'words' => 'trip travel line item name'],
        'config_default_payment_account' => ['page' => 'invoice', 'section' => 'Accounts', 'label' => 'Payments go into', 'kind' => 'account', 'words' => 'payment account bank deposit default defaults'],
        'config_default_expense_account' => ['page' => 'invoice', 'section' => 'Accounts', 'label' => 'Expenses come out of', 'kind' => 'account', 'words' => 'expense account default defaults'],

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
        'config_mail_oauth_permissions' => ['page' => 'mail', 'tab' => 'oauth', 'section' => 'OAuth', 'label' => 'The app has', 'kind' => 'select',
            'options' => ['graph' => 'Microsoft Graph\'s Mail.Send and Mail.ReadWrite', 'exchange' => 'Exchange\'s SMTP.Send and IMAP.AccessAsUser.All'],
            'words' => 'oauth microsoft 365 permissions graph exchange smtp imap shared mailbox connect'],
        'config_mail_oauth_refresh_token' => ['page' => 'mail', 'tab' => 'oauth', 'section' => 'OAuth', 'label' => 'Refresh token', 'kind' => 'secret', 'words' => 'oauth token connect consent'],
        'config_mail_from_email' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sent from', 'label' => 'System emails come from', 'words' => 'from address sender noreply'],
        'config_mail_from_name' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sent from', 'label' => 'System emails\' sender name', 'words' => 'from name sender'],
        'config_invoice_from_email' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sent from', 'label' => 'Billing emails come from', 'words' => 'billing invoice quote sales from address sender'],
        'config_invoice_from_name' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sent from', 'label' => 'Billing emails\' sender name', 'words' => 'billing invoice quote sales from name sender'],
        'config_ticket_from_email' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sent from', 'label' => 'Ticket emails come from', 'words' => 'support from address sender'],
        'config_ticket_from_name' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Sent from', 'label' => 'Ticket emails\' sender name', 'words' => 'support from name sender'],
        'test_email' => ['page' => 'mail', 'tab' => 'sending', 'section' => 'Send a test', 'label' => 'Send a test email', 'words' => 'test email check smtp working'],

        // Text Messaging - Texts to clients
        'config_sms_client_tickets' => ['page' => 'text', 'section' => 'Texts to clients', 'label' => 'Text them about their tickets', 'kind' => 'select',
            'options' => [0 => 'No', 1 => 'When one is opened and resolved', 2 => 'When one is opened and resolved, and each emailed reply'], 'words' => 'text sms ticket opened resolved reply notification'],
        'config_sms_client_visits' => ['page' => 'text', 'section' => 'Texts to clients', 'label' => 'Text them when a visit or call is booked', 'words' => 'text sms schedule scheduled visit onsite remote booked appointment'] + $on_off,
        'config_sms_client_invoices' => ['page' => 'text', 'section' => 'Texts to clients', 'label' => 'Text invoices and payment reminders, with a link to pay', 'words' => 'text sms invoice pay link reminder overdue'] + $on_off,

        // Security
        'config_login_message' => ['page' => 'security', 'section' => 'The sign-in page', 'label' => 'Sign-in page message', 'kind' => 'long', 'words' => 'login message banner notice'],
        'config_login_remember_me_expire' => ['page' => 'security', 'section' => 'Two-step sign-in', 'label' => 'Remember a browser for', 'words' => '2fa mfa remember me days trusted device'],
        'config_share_max_hours' => ['page' => 'security', 'section' => 'Links', 'label' => 'Longest a shared link can last', 'kind' => 'select', 'options' => 'share_max', 'words' => 'share link expiry guest'],
        'config_guest_link_days' => ['page' => 'security', 'section' => 'Links', 'label' => 'Links in emails stop working', 'kind' => 'select', 'options' => GUEST_LINK_DAYS_CHOICES,
            'words' => 'guest link url key expire expiry old email ticket invoice quote public link stop working days'],
        'config_share_require_protection' => ['page' => 'security', 'section' => 'Links', 'label' => 'Shared passwords need a passphrase or code', 'words' => 'share passphrase code protect'] + $on_off,

        'config_client_portal_require_mfa' => ['page' => 'security', 'section' => 'Two-step sign-in', 'label' => 'Client contacts must use it', 'words' => 'client portal mfa 2fa two factor contacts require'] + $on_off,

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
        'config_module_enable_timesheets' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Timesheets', 'words' => 'module timesheets payroll hours leave pto overtime'] + $on_off,
        'config_kb_public_enable' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Public help center', 'words' => 'knowledge base kb public help center articles guest anyone'] + $on_off,
        'config_kb_public_search' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Let search engines list it', 'words' => 'knowledge base kb public help center search engines google bing index seo robots.txt'] + $on_off,
        'config_client_portal_enable' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Client portal', 'words' => 'module portal clients'] + $on_off,
        'config_client_portal_signup' => ['page' => 'module', 'section' => 'Modules', 'label' => 'Let people sign up', 'words' => 'client portal sign up register registration self create account domain'] + $on_off,
        'config_whitelabel_key' => ['page' => 'company', 'section' => 'Logo and branding', 'label' => 'White-label key', 'kind' => 'secret', 'words' => 'whitelabel white label powered by banner'],
        'config_asset_label_logo' => ['page' => 'company', 'section' => 'Asset labels', 'label' => 'Your logo', 'words' => 'asset labels tags stickers print qr code barcode logo'] + $on_off,
        'config_asset_label_name' => ['page' => 'company', 'section' => 'Asset labels', 'label' => 'Your company name', 'words' => 'asset labels tags stickers print qr code barcode company name'] + $on_off,
        'config_asset_label_phone' => ['page' => 'company', 'section' => 'Asset labels', 'label' => 'Your phone number', 'words' => 'asset labels tags stickers print qr code barcode support phone'] + $on_off,
        'config_asset_label_email' => ['page' => 'company', 'section' => 'Asset labels', 'label' => 'Your support email', 'words' => 'asset labels tags stickers print qr code barcode support email'] + $on_off,
        // Timesheets
        'config_timesheet_period' => ['page' => 'timesheet', 'section' => 'Pay period', 'label' => 'Timesheets cover', 'kind' => 'select', 'options' => TIMESHEET_PERIODS,
            'words' => 'pay period semi-monthly monthly biweekly weekly payroll'],
        'config_timesheet_period_anchor' => ['page' => 'timesheet', 'section' => 'Pay period', 'label' => 'First day of a pay period', 'words' => 'biweekly every two weeks start anchor'],
        'config_timesheet_week_start' => ['page' => 'timesheet', 'section' => 'Pay period', 'label' => 'Weeks start on', 'kind' => 'select', 'options' => [1 => 'Monday', 7 => 'Sunday'],
            'words' => 'week start monday sunday weekly overtime'],
        'config_timesheet_approval' => ['page' => 'timesheet', 'section' => 'Approving and locking', 'label' => 'Timesheets are submitted and approved', 'words' => 'approve approval submit manager'] + $on_off,
        'config_timesheet_future' => ['page' => 'timesheet', 'section' => 'Approving and locking', 'label' => 'Hours on days still to come', 'kind' => 'select',
            'options' => ['all' => 'Any code', 'leave' => 'Leave only', 'none' => 'None'], 'words' => 'future days ahead book leave pto'],
        'config_timesheet_lock_days' => ['page' => 'timesheet', 'section' => 'Approving and locking', 'label' => 'Lock a period after it ends', 'words' => 'lock close period days after'],
        'config_timesheet_remind_due' => ['page' => 'timesheet', 'section' => 'Reminders', 'label' => 'Remind on a pay period\'s last day', 'words' => 'remind reminder last day due'] + $on_off,
        'config_timesheet_remind_late_days' => ['page' => 'timesheet', 'section' => 'Reminders', 'label' => 'Remind when still not submitted', 'words' => 'remind reminder late overdue not submitted'],
        'config_timesheet_hours_format' => ['page' => 'timesheet', 'section' => 'Hours', 'label' => 'Hours shown as', 'kind' => 'select',
            'options' => ['decimal' => 'Decimal - 7.5', 'hm' => 'Hours and minutes - 7:30'], 'words' => 'hours format decimal minutes'],
        'config_timesheet_schedule' => ['page' => 'timesheet', 'section' => 'Hours', 'label' => 'Normal week', 'kind' => 'long', 'words' => 'normal week schedule hours a day expected part time'],
        'config_timesheet_ticket_time' => ['page' => 'timesheet', 'section' => 'Ticket time', 'label' => 'Fill in ticket time', 'words' => 'ticket time replies time worked automatic'] + $on_off,
        'config_timesheet_billable' => ['page' => 'timesheet', 'section' => 'Ticket time', 'label' => 'Billable is', 'kind' => 'select',
            'options' => ['all' => 'All ticket time', 'flag' => 'Tickets marked billable', 'client' => 'Every ticket for a client'], 'words' => 'billable share utilization'],
        'config_timesheet_rounding' => ['page' => 'timesheet', 'section' => 'Ticket time', 'label' => 'Round each day\'s ticket time to', 'kind' => 'select',
            'options' => [0 => 'No rounding', 6 => 'Nearest 6 minutes', 15 => 'Nearest 15 minutes', 30 => 'Nearest 30 minutes'], 'words' => 'round rounding increment'],
        'config_timesheet_overtime_day' => ['page' => 'timesheet', 'section' => 'Overtime and lost time', 'label' => 'Overtime over hours a day', 'kind' => 'hours', 'words' => 'overtime daily limit'],
        'config_timesheet_overtime_week' => ['page' => 'timesheet', 'section' => 'Overtime and lost time', 'label' => 'Overtime over hours a week', 'kind' => 'hours', 'words' => 'overtime weekly limit 40'],
        'config_timesheet_auto_lost' => ['page' => 'timesheet', 'section' => 'Overtime and lost time', 'label' => 'Normal hours nothing accounts for are lost time', 'words' => 'unaccounted lost time automatic'] + $on_off,
        'config_timesheet_auto_lost_paid' => ['page' => 'timesheet', 'section' => 'Overtime and lost time', 'label' => 'Pay unaccounted time', 'words' => 'unaccounted lost time paid'] + $on_off,
        'config_timesheet_unallocated_code_id' => ['page' => 'timesheet', 'section' => 'California rules', 'label' => 'Time not on a code goes on', 'words' => 'california unallocated not on a code default charge code'],
        // Warranty lookup
        'config_warranty_dell_client_id' => ['page' => 'warranty', 'section' => 'Dell', 'label' => 'Dell client ID', 'words' => 'dell techdirect warranty api key service tag'],
        'config_warranty_dell_client_secret' => ['page' => 'warranty', 'section' => 'Dell', 'label' => 'Dell client secret', 'kind' => 'secret', 'words' => 'dell techdirect warranty api secret'],
        'config_warranty_hp_client_id' => ['page' => 'warranty', 'section' => 'HP', 'label' => 'HP client ID', 'words' => 'hp hewlett packard warranty api key'],
        'config_warranty_hp_client_secret' => ['page' => 'warranty', 'section' => 'HP', 'label' => 'HP client secret', 'kind' => 'secret', 'words' => 'hp hewlett packard warranty api secret'],
        // Calendar sync
        'config_calendar_sync_microsoft_tenant' => ['page' => 'calendar_sync', 'section' => 'Microsoft 365', 'label' => 'Microsoft 365 directory (tenant) ID', 'words' => 'outlook calendar sync entra azure tenant'],
        'config_calendar_sync_microsoft_client_id' => ['page' => 'calendar_sync', 'section' => 'Microsoft 365', 'label' => 'Microsoft 365 client ID', 'words' => 'outlook calendar sync entra azure app registration application id'],
        'config_calendar_sync_microsoft_client_secret' => ['page' => 'calendar_sync', 'section' => 'Microsoft 365', 'label' => 'Microsoft 365 client secret', 'kind' => 'secret', 'words' => 'outlook calendar sync entra azure app secret'],
        'config_calendar_sync_caldav' => ['page' => 'calendar_sync', 'section' => 'CalDAV', 'label' => 'Agents can connect a CalDAV calendar', 'words' => 'caldav nextcloud stalwart fastmail icloud calendar sync'] + $on_off,
        'config_calendar_sync_caldav_url' => ['page' => 'calendar_sync', 'section' => 'CalDAV', 'label' => 'CalDAV server', 'words' => 'caldav nextcloud server address calendar sync'],
        'config_whitelabel_enabled' => ['page' => 'company', 'section' => 'Logo and branding', 'label' => 'White-label', 'search' => false] + $on_off,

        // Kept on admin pages of their own - the tabs of Tickets and Billing, Users, Cron, Backup, Managed Instances - and found here
        'config_business_days' => ['page' => 'sla', 'section' => 'Business hours and alerts', 'label' => 'Business days', 'words' => 'business days week working weekend open sla clock'],
        'config_business_hours_start' => ['page' => 'sla', 'section' => 'Business hours and alerts', 'label' => 'Business hours', 'words' => 'business hours open close start end working day sla clock after hours'],
        'config_sla_notification_email' => ['page' => 'sla', 'section' => 'Business hours and alerts', 'label' => 'Also email SLA warnings to', 'words' => 'sla warning missed breach target email notify dispatch shared'],
        'config_tax_default_id' => ['page' => 'tax', 'section' => 'How lines are taxed', 'label' => 'Default tax rate', 'words' => 'default tax rate vat gst sales tax new lines'],
        'config_tax_time' => ['page' => 'tax', 'section' => 'How lines are taxed', 'label' => 'Tax billed time', 'words' => 'tax labor labour time hours tickets taxable'] + $on_off,
        'config_tax_trips' => ['page' => 'tax', 'section' => 'How lines are taxed', 'label' => 'Tax trips', 'words' => 'tax trips mileage travel taxable'] + $on_off,
        'config_tax_expenses' => ['page' => 'tax', 'section' => 'How lines are taxed', 'label' => 'Tax expenses billed to clients', 'words' => 'tax billable expenses taxable'] + $on_off,
        'config_tax_discount_before' => ['page' => 'tax', 'section' => 'How lines are taxed', 'label' => 'Take discounts off before tax', 'words' => 'discount before after tax'] + $on_off,
        'config_default_payment_method' => ['page' => 'payment_method', 'section' => 'Defaults', 'label' => 'Default payment method for payments', 'words' => 'default payment method check cash card how paid'],
        'config_default_expense_payment_method' => ['page' => 'payment_method', 'section' => 'Defaults', 'label' => 'Default payment method for expenses', 'words' => 'default expense payment method credit card how pay'],
        'config_labor_cost_default' => ['page' => 'users', 'section' => 'Labor cost', 'label' => 'Default labor cost an hour', 'words' => 'labor labour cost hourly wage profit margin technician'],
        'config_enable_cron' => ['page' => 'cron', 'section' => 'Turning cron off', 'label' => 'Turn cron on or off', 'words' => 'cron off on stop all jobs pause restore test copy scheduler'] + $on_off,
        'config_cron_alert_to' => ['page' => 'cron', 'section' => 'Alerts', 'label' => 'Send cron alerts to', 'words' => 'cron alerts failed stuck job email watch monitor'],
        'config_backup_cron_type' => ['page' => 'backup', 'section' => 'Schedule and retention', 'label' => 'The scheduled backup is a', 'words' => 'backup nightly scheduled full database files type'],
        'config_backup_retention_count' => ['page' => 'backup', 'section' => 'Schedule and retention', 'label' => 'Keep at most', 'words' => 'backup retention keep how many old delete'],
        'config_manager_ticket_level' => ['page' => 'managed', 'section' => 'Problem tickets', 'label' => 'Problems that open tickets', 'words' => 'managed instance problem alert ticket category offline'],

        // Logs
        'config_log_retention' => ['page' => 'logs', 'section' => 'Keeping logs', 'label' => 'Keep the audit log for', 'words' => 'audit log retention days keep'],
        'config_log_forward_host' => ['page' => 'logs', 'section' => 'Sending logs on', 'label' => 'Syslog server', 'words' => 'syslog host siem graylog splunk wazuh sentinel forward send logs'],
        'config_log_forward_port' => ['page' => 'logs', 'section' => 'Sending logs on', 'label' => 'Syslog port', 'words' => 'syslog port 514 6514'],
        'config_log_forward_protocol' => ['page' => 'logs', 'section' => 'Sending logs on', 'label' => 'Syslog over UDP, TCP or TLS', 'words' => 'syslog protocol udp tcp tls encrypted'],
        'config_log_forward_tls_verify' => ['page' => 'logs', 'section' => 'Sending logs on', 'label' => 'Check the syslog server\'s certificate', 'words' => 'syslog tls certificate verify self-signed'] + $on_off,
        'config_log_forward_format' => ['page' => 'logs', 'section' => 'Sending logs on', 'label' => 'Syslog format', 'words' => 'syslog format rfc 5424 3164 cef json'],

        // The nightly report - on Maintenance > Update (Settings > Telemetry until 26.12)
        'config_telemetry' => ['page' => 'telemetry', 'section' => 'Nightly report', 'label' => 'Send the ITFlow project a nightly report', 'words' => 'telemetry statistics usage data privacy'] + $on_off,
    ];
    return $fields;
}

/* What Find a setting searches - every page and setting, with where it is. */
function settingsSearchIndex() {
    $pages = array_filter(settingsPages(), 'settingsPageThere');
    $index = [];
    // Where each is, from the menu - "Billing › Quotes", "Integrations › Text Messaging", "Maintenance › Cron" (settingsPagePlace())
    foreach ($pages as $key => $page) {
        $place = settingsPagePlace($page);
        $under = !empty($page['under']);
        // The page is the last of where it is, unless that is the entry it is a card of - the nightly report, on Update
        if (count($place) > 1 || end($place) === $page['title']) {
            array_pop($place);
        }
        $index[] = ['label' => $page['title'], 'where' => $place ? implode(' › ', $place) : ($under ? 'Admin' : 'Settings'), 'url' => $page['url'], 'icon' => $page['icon'],
            'words' => strtolower($page['about']), 'page' => true] + ($under ? ['under' => true] : []);
    }
    foreach (settingsFields() as $name => $field) {
        if (($field['search'] ?? true) === false || !isset($pages[$field['page']])) {
            continue;
        }
        $page = $pages[$field['page']];
        $url = $page['url'] . (isset($field['tab']) ? '?tab=' . $field['tab'] : '') . '#setting=' . $name;
        $index[] = ['label' => $field['label'], 'where' => implode(' › ', settingsPagePlace($page)) . ' › ' . $field['section'], 'url' => $url, 'icon' => $page['icon'],
            'words' => strtolower($field['words'] ?? '')] + (!empty($page['under']) ? ['under' => true] : []);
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
    // A tab of another menu entry - its tabs above it, as its other pages have them - or one of a page's tabs, as Billing's
    if (!empty($page['under']) || !empty($page['tabs'])) {
        echo adminNavGroupTabsHtml($page['under'] ?? $page['tabs']);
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
        <button type="reset" class="btn btn-link text-decoration-none" data-settings-undo>Undo Changes</button>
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
    // Minutes, as hours
    if ($kind === 'hours') {
        return intval($value) ? rtrim(rtrim(number_format(intval($value) / 60, 2, '.', ''), '0'), '.') . ' h' : 'off';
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
        } elseif ($options === 'share_max') {
            $options = shareMaxOptions();
        } elseif ($options === 'mail_providers') {
            $options = settingsMailProviders();
        } elseif ($options === 'mail_encryption') {
            $options = settingsMailEncryption();
        } elseif ($options === 'ai_triage') {
            $options = [0 => 'off', 1 => 'suggest', 2 => 'fill in'];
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
 * A picture sent as a logo - '' when it is all right or nothing was sent, else
 * what is wrong. $types are IMAGETYPE_* constants.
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

/* The currency a country uses (intl knows) - when it is one ITFlow offers, or ''. */
function settingsSuggestCurrency($iso2, array $currencies) {
    $iso2 = strtoupper((string) $iso2);
    if (!preg_match('/^[A-Z]{2}$/', $iso2) || !class_exists('NumberFormatter')) {
        return '';
    }
    $code = (new NumberFormatter("en_$iso2", NumberFormatter::CURRENCY))->getTextAttribute(NumberFormatter::CURRENCY_CODE);
    return isset($currencies[$code]) ? $code : '';
}

/*
 * The language for a country - the browser's own language there when ITFlow
 * has it (fr_CA for a French browser in Canada), then English there, then any
 * language of that country; failing those the browser's language, then en_US.
 */
function settingsSuggestLocale($iso2, $accept_language, array $locales) {
    $iso2 = strtoupper((string) $iso2);
    $browser = '';
    if ($accept_language !== '' && function_exists('locale_accept_from_http')) {
        $browser = (string) locale_accept_from_http($accept_language);
    }
    $language = $browser !== '' ? strtolower(strtok(str_replace('-', '_', $browser), '_')) : '';

    $candidates = [];
    if (preg_match('/^[A-Z]{2}$/', $iso2)) {
        if ($language !== '') {
            $candidates[] = "{$language}_$iso2";
        }
        $candidates[] = "en_$iso2";
        foreach (array_keys($locales) as $locale) {
            if (substr($locale, -3) === "_$iso2") {
                $candidates[] = $locale;
            }
        }
    }
    if ($browser !== '') {
        $candidates[] = str_replace('-', '_', $browser);
        $candidates[] = $language;
    }
    $candidates[] = 'en_US';
    foreach ($candidates as $candidate) {
        if (isset($locales[$candidate])) {
            return $candidate;
        }
    }
    return '';
}

/*
 * A country's timezone, when it has only the one - as the UK has, and Canada has not; for the
 * United States, Canada and Australia, the one most of its state or province keeps, given the
 * state as an address has it (PA or Pennsylvania). Asked to guess, '' never: else the zone most
 * of a country with several keeps - the capital's, mostly.
 */
function settingsSuggestTimezone($iso2, $state = '', $guess = false) {
    $iso2 = strtoupper((string) $iso2);
    if (!preg_match('/^[A-Z]{2}$/', $iso2)) {
        return '';
    }
    $zones = @DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $iso2) ?: [];
    if (count($zones) === 1) {
        return $zones[0];
    }

    $by_state = [
        'US' => [
            'America/New_York' => 'CT Connecticut DE Delaware DC District-of-Columbia FL Florida GA Georgia KY Kentucky ME Maine MD Maryland MA Massachusetts NH New-Hampshire NJ New-Jersey NY New-York NC North-Carolina OH Ohio PA Pennsylvania RI Rhode-Island SC South-Carolina VT Vermont VA Virginia WV West-Virginia',
            'America/Detroit' => 'MI Michigan',
            'America/Indiana/Indianapolis' => 'IN Indiana',
            'America/Chicago' => 'AL Alabama AR Arkansas IL Illinois IA Iowa KS Kansas LA Louisiana MN Minnesota MS Mississippi MO Missouri NE Nebraska ND North-Dakota OK Oklahoma SD South-Dakota TN Tennessee TX Texas WI Wisconsin',
            'America/Denver' => 'CO Colorado MT Montana NM New-Mexico UT Utah WY Wyoming',
            'America/Boise' => 'ID Idaho',
            'America/Phoenix' => 'AZ Arizona',
            'America/Los_Angeles' => 'CA California NV Nevada OR Oregon WA Washington',
            'America/Anchorage' => 'AK Alaska',
            'Pacific/Honolulu' => 'HI Hawaii',
        ],
        'CA' => [
            'America/St_Johns' => 'NL Newfoundland Newfoundland-and-Labrador',
            'America/Halifax' => 'NS Nova-Scotia PE PEI Prince-Edward-Island',
            'America/Moncton' => 'NB New-Brunswick',
            'America/Toronto' => 'ON Ontario QC Quebec Québec',
            'America/Iqaluit' => 'NU Nunavut',
            'America/Winnipeg' => 'MB Manitoba',
            'America/Regina' => 'SK Saskatchewan',
            'America/Edmonton' => 'AB Alberta NT Northwest-Territories',
            'America/Vancouver' => 'BC British-Columbia',
            'America/Whitehorse' => 'YT Yukon',
        ],
        'AU' => [
            'Australia/Sydney' => 'NSW New-South-Wales ACT Australian-Capital-Territory',
            'Australia/Melbourne' => 'VIC Victoria',
            'Australia/Brisbane' => 'QLD Queensland',
            'Australia/Adelaide' => 'SA South-Australia',
            'Australia/Perth' => 'WA Western-Australia',
            'Australia/Hobart' => 'TAS Tasmania',
            'Australia/Darwin' => 'NT Northern-Territory',
        ],
    ];
    $state = strtolower(str_replace([' ', '.'], ['-', ''], trim((string) $state)));
    if ($state !== '' && isset($by_state[$iso2])) {
        foreach ($by_state[$iso2] as $zone => $names) {
            if (in_array($state, explode(' ', strtolower($names)), true)) {
                return $zone;
            }
        }
    }

    $main = ['US' => 'America/New_York', 'CA' => 'America/Toronto', 'AU' => 'Australia/Sydney', 'BR' => 'America/Sao_Paulo', 'MX' => 'America/Mexico_City',
        'AR' => 'America/Argentina/Buenos_Aires', 'CL' => 'America/Santiago', 'EC' => 'America/Guayaquil', 'GL' => 'America/Nuuk', 'ES' => 'Europe/Madrid',
        'PT' => 'Europe/Lisbon', 'DE' => 'Europe/Berlin', 'UA' => 'Europe/Kyiv', 'RU' => 'Europe/Moscow', 'CY' => 'Asia/Nicosia', 'KZ' => 'Asia/Almaty',
        'UZ' => 'Asia/Tashkent', 'MN' => 'Asia/Ulaanbaatar', 'CN' => 'Asia/Shanghai', 'MY' => 'Asia/Kuala_Lumpur', 'ID' => 'Asia/Jakarta',
        'NZ' => 'Pacific/Auckland', 'PG' => 'Pacific/Port_Moresby', 'CD' => 'Africa/Kinshasa'];
    return $guess && isset($main[$iso2]) && in_array($main[$iso2], $zones, true) ? $main[$iso2] : '';
}

/* A website as it is kept - without its http:// and a trailing slash. */
function settingsWebsite($website) {
    return rtrim(preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim((string) $website)), '/');
}
