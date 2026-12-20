<?php

// Default Column Sortby/Order Filter
$sort = "client_accessed_at";
$order = "DESC";

require_once "includes/inc_all.php";

// Perms
enforceUserPermission('module_client');

$can_edit = lookupUserPermission("module_client") >= 2;
$show_tickets = $config_module_enable_ticketing == 1 && lookupUserPermission("module_support") >= 1;
$can_add_ticket = $config_module_enable_ticketing == 1 && lookupUserPermission("module_support") >= 2;
// Same gate as the Billing card on a client's own pages (inc_client_top_head.php)
$show_billing = $config_module_enable_accounting == 1 && lookupUserPermission("module_financial") >= 1;
// The contract in force for each client - the Contracts pages' gate (agent/contracts.php), with accounting on
$show_contracts = $config_module_enable_accounting == 1 && contractsReady() && lookupUserPermission("module_sales") >= 1;
// Starting one - New Contract for a client without one, or from a template for several at once
$can_start_contract = $show_contracts && lookupUserPermission("module_sales") >= 2;
$can_add_contract = $can_edit && $can_start_contract && contractTemplates();

/**
 * Builds a link to this page with filter overrides applied. Pass null to drop
 * a filter. Paging always resets - a page number from the previous filter set
 * means nothing once the result set changes.
 */
function clientsFilterUrl($overrides = [])
{
    $params = $_GET;
    foreach ($overrides as $name => $value) {
        if ($value === null) {
            unset($params[$name]);
        } else {
            $params[$name] = $value;
        }
    }
    unset($params['page']);

    return escapeHtml('?' . http_build_query($params));
}

// Leads Filter
if (isset($_GET['leads']) && $_GET['leads'] == 1) {
    $leads_filter = 1;
    $leads_query = "AND client_lead = 1";
} else {
    $leads_filter = 0;
    $leads_query = "AND client_lead = 0";
}

// Tags Filter
if (isset($_GET['tags']) && is_array($_GET['tags']) && !empty($_GET['tags'])) {
    $tag_filter = implode(",", array_map('intval', $_GET['tags']));
    $tag_query = "AND clients.client_id IN (SELECT client_tags.client_id FROM client_tags WHERE client_tags.tag_id IN ($tag_filter))";

} else {
    $tag_filter = 0;
    $tag_query = '';
}

// Industry Filter
if (!empty($_GET['industry'])) {
    $industry_query = "AND clients.client_type = '" . escapeSql($_GET['industry']) . "'";
    $industry_filter = escapeHtml($_GET['industry']);
} else {
    $industry_query = '';
    $industry_filter = '';
}

// Referral Filter
if (!empty($_GET['referral'])) {
    $referral_query = "AND clients.client_referral = '" . escapeSql($_GET['referral']) . "'";
    $referral_filter = escapeHtml($_GET['referral']);
} else {
    $referral_query = '';
    $referral_filter = '';
}

// Contract Filter - in force today: any, none, or one started from a template
$contract_query = '';
$contract_filter = $show_contracts ? (string) ($_GET['contract'] ?? '') : '';
if ($contract_filter !== '') {
    $contract_in_force = contractInForceSql('cf');
    if ($contract_filter === 'none') {
        $contract_query = "AND NOT EXISTS (SELECT 1 FROM contracts cf WHERE cf.contract_client_id = clients.client_id AND $contract_in_force)";
    } elseif ($contract_filter === 'any') {
        $contract_query = "AND EXISTS (SELECT 1 FROM contracts cf WHERE cf.contract_client_id = clients.client_id AND $contract_in_force)";
    } elseif (ctype_digit($contract_filter) && contractTemplateRow(intval($contract_filter))) {
        $contract_query = "AND EXISTS (SELECT 1 FROM contracts cf WHERE cf.contract_client_id = clients.client_id AND cf.contract_template_id = " . intval($contract_filter) . " AND $contract_in_force)";
    } else {
        $contract_filter = '';
    }
}

// Created date
$date_filter_active = $dtf !== '1970-01-01' || $dtt !== '2099-12-31';

// How many of the collapsed panel's filters are set - shown on the filter button
$hidden_filter_count = count(array_filter([$industry_query, $referral_query, $contract_query, $date_filter_active]));

/*
 * Sorting. Only these keys are accepted; anything else falls back to the
 * page default instead of reaching ORDER BY as an unknown column. Balance and
 * open tickets are worked out per client, so they sort on an expression.
 */
$balance_sql = "(SELECT COALESCE(SUM(invoice_amount), 0) FROM invoices
        WHERE invoice_client_id = clients.client_id AND invoice_status NOT IN ('Draft', 'Cancelled', 'Non-Billable'))
    - (SELECT COALESCE(SUM(payment_amount), 0) FROM payments JOIN invoices ON payment_invoice_id = invoice_id
        WHERE invoice_client_id = clients.client_id)";
$open_tickets_sql = "(SELECT COUNT(ticket_id) FROM tickets WHERE ticket_client_id = clients.client_id AND ticket_resolved_at IS NULL)";

$sortable = [
    'client_name' => 'client_name',
    'contact_name' => 'contact_name',
    'location_city' => 'location_city',
    'client_accessed_at' => 'client_accessed_at',
    'client_created_at' => 'client_created_at',
];
if ($show_billing) {
    $sortable['balance'] = $balance_sql;
}
if ($show_tickets) {
    $sortable['open_tickets'] = $open_tickets_sql;
}
if ($show_contracts) {
    // The name of the one in force that started last
    $sortable['contract'] = "(SELECT cs.contract_name FROM contracts cs WHERE cs.contract_client_id = clients.client_id AND " . contractInForceSql('cs') . " ORDER BY cs.contract_start_date DESC, cs.contract_id DESC LIMIT 1)";
}
if (!isset($sortable[$sort])) {
    $sort = 'client_accessed_at';
}
$order_by = $sortable[$sort];

// Sort link for a column header, plus the arrow when it is the active sort
function clientsSortLink($column, $label)
{
    global $sort, $disp, $order_icon;
    $url = clientsFilterUrl(['sort' => $column, 'order' => $sort === $column ? $disp : (in_array($column, ['client_name', 'contact_name', 'location_city', 'contract'], true) ? 'ASC' : 'DESC')]);
    return '<a class="text-reset text-decoration-none" href="' . $url . '">' . $label . ($sort === $column ? " $order_icon" : '') . '</a>';
}

$client_scope = clientScopeSql('clients.client_id');

/*
 * One row per client. The primary contact and location are picked by id
 * rather than joined on the primary flag, so a client with two "primary"
 * contacts still lists once - which used to need a GROUP BY over every
 * column of three tables.
 */
$sql = mysqli_query(
    $mysqli,
    "
    SELECT SQL_CALC_FOUND_ROWS
        clients.client_id, client_name, client_type, client_abbreviation, client_currency_code,
        client_lead, client_archived_at,
        contact_id, contact_name, contact_phone, contact_phone_country_code, contact_extension,
        contact_mobile, contact_mobile_country_code, contact_email, contact_photo,
        location_id, location_address, location_city, location_state, location_zip, location_country
    FROM clients
    LEFT JOIN contacts ON contact_id = (
        SELECT c.contact_id FROM contacts c WHERE c.contact_client_id = clients.client_id AND c.contact_primary = 1 ORDER BY c.contact_id LIMIT 1
    )
    LEFT JOIN locations ON location_id = (
        SELECT l.location_id FROM locations l WHERE l.location_client_id = clients.client_id AND l.location_primary = 1 ORDER BY l.location_id LIMIT 1
    )
    WHERE (client_name LIKE '%$q%' OR client_abbreviation LIKE '%$q%' OR client_type LIKE '%$q%' OR client_referral LIKE '%$q%'
           OR contact_email LIKE '%$q%'" . contactEmailAltLikeSql($q) . " OR contact_name LIKE '%$q%' OR contact_phone LIKE '%$phone_query%'
           OR contact_mobile LIKE '%$phone_query%' OR location_address LIKE '%$q%'
           OR location_city LIKE '%$q%' OR location_state LIKE '%$q%' OR location_zip LIKE '%$q%' OR location_country LIKE '%$q%'
           OR client_tax_id_number LIKE '%$q%'
           OR clients.client_id IN (SELECT client_tags.client_id FROM client_tags JOIN tags ON tags.tag_id = client_tags.tag_id WHERE tag_name LIKE '%$q%'))
      AND client_$archive_query
      AND DATE(client_created_at) BETWEEN '$dtf' AND '$dtt'
      $leads_query
      $client_scope
      $tag_query
      $industry_query
      $referral_query
      $contract_query
    ORDER BY $order_by $order, client_name ASC
    LIMIT $record_from, $record_to
");

$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));

$clients = [];
while ($row = mysqli_fetch_assoc($sql)) {
    $clients[intval($row['client_id'])] = $row;
}

/*
 * Everything else a row shows, fetched for the whole page at once - a query
 * per lookup, not a query per lookup per row.
 */
$client_tags = [];
$client_money = [];
$client_tickets = [];
$client_rates = [];
$client_contracts = [];
$client_onboarding_open = [];
$can_onboard = $can_edit && clientOnboardingCan();

if ($clients) {
    $page_ids = implode(',', array_keys($clients));

    // Onboarding begun and not finished - Carry On Onboarding in the row's menu (functions/client_onboarding.php)
    if ($can_onboard) {
        $sql_onboarding = mysqli_query($mysqli, "SELECT onboarding_client_id FROM client_onboardings
            WHERE onboarding_client_id IN ($page_ids) AND onboarding_finished_at IS NULL AND onboarding_dismissed_at IS NULL");
        while ($row = mysqli_fetch_row($sql_onboarding)) {
            $client_onboarding_open[intval($row[0])] = true;
        }
    }

    $sql_tags = mysqli_query($mysqli, "SELECT client_tags.client_id, tags.tag_id, tag_name, tag_description, tag_color, tag_icon
        FROM client_tags JOIN tags ON tags.tag_id = client_tags.tag_id
        WHERE client_tags.client_id IN ($page_ids)
        ORDER BY tag_name");
    while ($row = mysqli_fetch_assoc($sql_tags)) {
        $client_tags[intval($row['client_id'])][] = $row;
    }

    if ($show_billing) {
        foreach (array_keys($clients) as $id) {
            $client_money[$id] = ['invoiced' => 0, 'paid' => 0, 'overdue' => 0, 'recurring' => 0];
        }

        // Balance the way the client's own Billing card works it out: invoiced minus paid
        $sql_money = mysqli_query($mysqli, "SELECT invoice_client_id AS id, SUM(invoice_amount) AS v FROM invoices
            WHERE invoice_client_id IN ($page_ids) AND invoice_status NOT IN ('Draft', 'Cancelled', 'Non-Billable')
            GROUP BY invoice_client_id");
        while ($row = mysqli_fetch_assoc($sql_money)) {
            $client_money[intval($row['id'])]['invoiced'] = floatval($row['v']);
        }

        $sql_money = mysqli_query($mysqli, "SELECT invoice_client_id AS id, SUM(payment_amount) AS v FROM payments
            JOIN invoices ON payment_invoice_id = invoice_id
            WHERE invoice_client_id IN ($page_ids)
            GROUP BY invoice_client_id");
        while ($row = mysqli_fetch_assoc($sql_money)) {
            $client_money[intval($row['id'])]['paid'] = floatval($row['v']);
        }

        // What is still owed on unpaid invoices past their due date
        $sql_money = mysqli_query($mysqli, "SELECT invoice_client_id AS id,
                SUM(invoice_amount - COALESCE((SELECT SUM(payment_amount) FROM payments WHERE payment_invoice_id = invoice_id), 0)) AS v
            FROM invoices
            WHERE invoice_client_id IN ($page_ids) AND invoice_status IN ('Sent', 'Viewed', 'Partial') AND invoice_due < CURDATE()
            GROUP BY invoice_client_id");
        while ($row = mysqli_fetch_assoc($sql_money)) {
            $client_money[intval($row['id'])]['overdue'] = floatval($row['v']);
        }

        // Monthly recurring - quarterly ones count as a third, yearly as a twelfth
        $sql_money = mysqli_query($mysqli, "SELECT recurring_invoice_client_id AS id,
                SUM(" . recurringInvoiceMonthlySql() . ") AS v
            FROM recurring_invoices
            WHERE recurring_invoice_client_id IN ($page_ids) AND recurring_invoice_status = 1
            AND recurring_invoice_frequency IN ('month', 'quarter', 'year')
            GROUP BY recurring_invoice_client_id");
        while ($row = mysqli_fetch_assoc($sql_money)) {
            $client_money[intval($row['id'])]['recurring'] = floatval($row['v']);
        }

        // The hourly rate the contract in force sets - a client has none of its own (functions/contract_billing.php)
        if (contractsReady()) {
            $rate_today = date('Y-m-d');
            $sql_rates = mysqli_query($mysqli, "SELECT contract_client_id AS id, contract_rate_standard AS rate, contract_name FROM contracts
                WHERE contract_client_id IN ($page_ids) AND contract_status IN ('Active', 'Ended', 'Cancelled') AND contract_archived_at IS NULL AND contract_rate_standard IS NOT NULL
                    AND contract_start_date IS NOT NULL AND contract_start_date <= '$rate_today'
                    AND (contract_end_date IS NULL OR contract_end_date >= '$rate_today' OR (contract_status = 'Active' AND contract_auto_renew = 1))
                ORDER BY contract_start_date DESC, contract_id DESC");
            while ($row = mysqli_fetch_assoc($sql_rates)) {
                $client_rates[intval($row['id'])] = $client_rates[intval($row['id'])] ?? [floatval($row['rate']), contractPossessive($row['contract_name']) . ' rate'];
            }
        }
        // Else the client's own, before the 3.5.0 update - else the default rate
        $default_rate = billingDefaults()['rate'];
        foreach (array_keys($clients) as $id) {
            if (isset($client_rates[$id])) {
                continue;
            }
            $legacy = billingClientLegacyTerms($id);
            if ($legacy && $legacy['rate'] !== null) {
                $client_rates[$id] = [$legacy['rate'], "The client's rate"];
            } elseif ($default_rate > 0) {
                $client_rates[$id] = [$default_rate, 'The default rate, from Admin > Settings > Billing - no contract in force sets one', true];
            }
        }
    }

    // Each client's contracts - the one in force that started last, how many more are, and failing that the next to start or a draft
    if ($show_contracts) {
        $contract_today = date('Y-m-d');
        $sql_contracts = mysqli_query($mysqli, "SELECT contract_id, contract_client_id, contract_name, contract_type, contract_status, contract_start_date, contract_end_date,
                contract_auto_renew, contract_notice_days, contract_term_months, contract_cancelled_at
            FROM contracts
            WHERE contract_client_id IN ($page_ids) AND contract_archived_at IS NULL AND contract_status IN ('Active', 'Draft', 'Ended', 'Cancelled')
            ORDER BY contract_start_date DESC, contract_id DESC");
        while ($row = mysqli_fetch_assoc($sql_contracts)) {
            $id = intval($row['contract_client_id']);
            $client_contracts[$id] = $client_contracts[$id] ?? ['current' => null, 'more' => 0, 'next' => null];
            if ($row['contract_status'] !== 'Draft' && contractInForceOn($row, $contract_today)) {
                if ($client_contracts[$id]['current']) {
                    $client_contracts[$id]['more']++;
                } else {
                    $client_contracts[$id]['current'] = $row;
                }
            } elseif ($row['contract_status'] === 'Draft' || ($row['contract_status'] === 'Active' && (string) $row['contract_start_date'] > $contract_today)) {
                // The soonest to start, else a draft - rows come latest start first
                $next = $client_contracts[$id]['next'];
                if (!$next || $row['contract_status'] === 'Active' || $next['contract_status'] === 'Draft') {
                    $client_contracts[$id]['next'] = $row;
                }
            }
        }
    }

    if ($show_tickets) {
        $sql_tickets = mysqli_query($mysqli, "SELECT ticket_client_id AS id, COUNT(ticket_id) AS open,
                SUM(" . ticketSlaBreachedSql() . ") AS breached
            FROM tickets
            WHERE ticket_client_id IN ($page_ids) AND ticket_resolved_at IS NULL
            GROUP BY ticket_client_id");
        while ($row = mysqli_fetch_assoc($sql_tickets)) {
            $client_tickets[intval($row['id'])] = ['open' => intval($row['open']), 'breached' => intval($row['breached'])];
        }
    }
}

// Clients / Leads counts for the switch beside Archived, in the archive state being shown
$row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COALESCE(SUM(client_lead = 0), 0) AS clients, COALESCE(SUM(client_lead = 1), 0) AS leads
    FROM clients WHERE client_$archive_query $client_scope"));
$total_clients = intval($row['clients']);
$total_leads = intval($row['leads']);

?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-users me-2"></i>Clients</h3>
        <?php if ($can_edit) { ?>
            <div class="card-tools">
                <div class="btn-group">
                    <button type="button" class="btn btn-primary ajax-modal" data-modal-url="modals/client/client_add.php<?php if ($leads_filter) { echo "?lead=1"; } ?>">
                        <i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New <?= $leads_filter ? 'Lead' : 'Client' ?></span>
                    </button>
                    <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" title="More actions"></button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <?php if ($can_onboard) { ?>
                            <a class="dropdown-item" href="<?= clientOnboardingUrl() ?>" data-onboard-new>
                                <i class="fas fa-fw fa-route text-secondary me-2"></i>Onboard a Client
                            </a>
                            <div class="dropdown-divider"></div>
                        <?php } ?>
                        <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/import/import.php?kind=clients">
                            <i class="fas fa-fw fa-upload text-secondary me-2"></i>Import
                        </a>
                        <a class="dropdown-item ajax-modal" href="#"
                            data-modal-url="<?= buildExportModalUrl('modals/client/client_export.php', ['leads', 'tags', 'industry', 'referral', 'q', 'archived'], ['dtf' => $dtf, 'dtt' => $dtt]) ?>">
                            <i class="fas fa-fw fa-download text-secondary me-2"></i>Export
                        </a>
                    </div>
                </div>
            </div>
        <?php } ?>
    </div>

    <div class="card-header py-3">
        <form autocomplete="off">
            <input type="hidden" name="leads" value="<?= $leads_filter ?>">
            <input type="hidden" name="archived" value="<?= $archived ?>">
            <input type="hidden" name="sort" value="<?= escapeHtml($sort) ?>">
            <input type="hidden" name="order" value="<?= escapeHtml($order) ?>">

            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?= stripslashes(escapeHtml($q)) ?>" placeholder="Search <?= $leads_filter ? 'leads' : 'clients' ?>..." title="Name, contacts, addresses, tags">
                        <button class="btn btn-outline-secondary<?= $hidden_filter_count ? ' itflow-filter-on' : '' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#advancedFilter" title="More filters" aria-expanded="<?= $hidden_filter_count ? 'true' : 'false' ?>">
                            <i class="fas fa-sliders-h"></i><?php if ($hidden_filter_count) { ?><span class="ms-1"><?= $hidden_filter_count ?></span><?php } ?>
                        </button>
                        <button class="btn btn-dark" title="Search" type="submit"><i class="fas fa-search"></i></button>
                    </div>
                </div>

                <div class="col-lg-3 col-md-6">
                    <select onchange="this.form.submit()" class="form-select select2" name="tags[]" data-placeholder="- Any tag -" multiple>
                        <?php
                        $sql_tags_filter = mysqli_query($mysqli, "
                            SELECT tags.tag_id, tags.tag_name, MAX(tags.tag_color) AS tag_color, MAX(tags.tag_icon) AS tag_icon
                            FROM tags
                            LEFT JOIN client_tags ON client_tags.tag_id = tags.tag_id
                            WHERE tag_type = 1 AND (tags.tag_archived_at IS NULL OR tags.tag_id IN ($tag_filter))
                            GROUP BY tags.tag_id, tags.tag_name
                            HAVING COUNT(client_tags.client_id) > 0 OR tags.tag_id IN ($tag_filter)
                            ORDER BY tags.tag_name
                        ");
                        while ($row = mysqli_fetch_assoc($sql_tags_filter)) {
                            $filter_tag_id = intval($row['tag_id']);
                            $filter_tag_name = escapeHtml($row['tag_name']); ?>
                            <option value="<?= $filter_tag_id ?>" <?php if (isset($_GET['tags']) && is_array($_GET['tags']) && in_array($filter_tag_id, array_map('intval', $_GET['tags']), true)) { echo 'selected'; } ?><?= tagOptionLook($row['tag_color'] ?? '', $row['tag_icon'] ?? '') ?>><?= $filter_tag_name ?></option>
                        <?php } ?>
                    </select>
                </div>

                <div class="col-lg-auto col-md-6 ms-auto">
                    <div class="d-flex justify-content-end gap-2">
                        <div class="dropdown" id="bulkActionButton" hidden>
                            <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                <i class="fas fa-fw fa-layer-group"></i><span class="d-none d-sm-inline ms-2">Bulk Action</span> (<span id="selectedCount">0</span>)
                            </button>
                            <div class="dropdown-menu dropdown-menu-end">
                                <?php if ($can_add_ticket) { ?>
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/client/client_bulk_add_ticket.php" data-modal-size="lg" data-bulk="true">
                                    <i class="fas fa-fw fa-life-ring text-secondary me-2"></i>Open Tickets
                                </a>
                                <?php } ?>
                                <?php if ($can_edit) { ?>
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/client/client_bulk_email.php" data-modal-size="lg" data-bulk="true">
                                    <i class="fas fa-fw fa-paper-plane text-secondary me-2"></i>Send Email
                                </a>
                                <?php } ?>
                                <?php if ($can_edit) { ?>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item" href="#" data-tag-picker data-tag-entity="client" data-tag-bulk data-csrf="<?= $_SESSION['csrf_token'] ?>">
                                    <i class="fas fa-fw fa-tags text-secondary me-2"></i>Tags
                                </a>
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/client/client_bulk_edit.php" data-bulk="true">
                                    <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                </a>
                                <?php if ($can_add_contract) { ?>
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/client/client_bulk_add_contract.php" data-bulk="true">
                                        <i class="fas fa-fw fa-file-contract text-secondary me-2"></i>Start Contract
                                    </a>
                                <?php } ?>
                                <div class="dropdown-divider"></div>
                                <?php if ($archived) { ?>
                                    <button class="dropdown-item text-info" type="submit" form="bulkActions" name="bulk_unarchive_clients">
                                        <i class="fas fa-fw fa-redo me-2"></i>Restore
                                    </button>
                                <?php } else { ?>
                                    <button class="dropdown-item text-danger" type="submit" form="bulkActions" name="bulk_archive_clients">
                                        <i class="fas fa-fw fa-archive me-2"></i>Archive
                                    </button>
                                <?php } ?>
                                <?php } // can_edit ?>
                            </div>
                        </div>
                        <!-- Clients or leads - in the archive state being shown -->
                        <div class="btn-group text-nowrap" role="group" aria-label="Clients or leads">
                            <a href="<?= clientsFilterUrl(['leads' => null, 'industry' => null, 'referral' => null]) ?>" class="btn <?= $leads_filter ? 'btn-outline-dark' : 'btn-dark' ?>" title="Clients">
                                <i class="fas fa-fw fa-users"></i><span class="d-none d-xl-inline ms-1">Clients</span>
                                <span class="badge rounded-pill <?= $leads_filter ? 'bg-secondary' : 'bg-white' ?> bg-opacity-25 text-reset ms-1"><?= number_format($total_clients) ?></span>
                            </a>
                            <a href="<?= clientsFilterUrl(['leads' => 1, 'industry' => null, 'referral' => null]) ?>" class="btn <?= $leads_filter ? 'btn-dark' : 'btn-outline-dark' ?>" title="Leads">
                                <i class="fas fa-fw fa-bullseye"></i><span class="d-none d-xl-inline ms-1">Leads</span>
                                <span class="badge rounded-pill <?= $leads_filter ? 'bg-white' : 'bg-secondary' ?> bg-opacity-25 text-reset ms-1"><?= number_format($total_leads) ?></span>
                            </a>
                        </div>
                        <a href="<?= clientsFilterUrl(['archived' => $archived ? null : 1]) ?>" class="btn <?= $archived ? 'btn-dark' : 'btn-outline-dark' ?>" title="<?= $archived ? 'Back to active ' . ($leads_filter ? 'leads' : 'clients') : 'Show archived ' . ($leads_filter ? 'leads' : 'clients') ?>">
                            <i class="fas fa-fw fa-archive"></i><span class="d-lg-none ms-2">Archived</span>
                        </a>
                    </div>
                </div>
            </div>

            <div class="collapse <?= $hidden_filter_count ? 'show' : '' ?>" id="advancedFilter">
                <div class="row g-2 mt-1">
                    <div class="col-lg-3 col-md-6">
                        <label class="form-label small text-body-secondary mb-1">Industry</label>
                        <select class="form-select select2" name="industry" onchange="this.form.submit()">
                            <option value="">- Any industry -</option>
                            <?php
                            $sql_industries_filter = mysqli_query($mysqli, "SELECT DISTINCT client_type FROM clients WHERE client_$archive_query AND client_type != '' $leads_query ORDER BY client_type ASC");
                            while ($row = mysqli_fetch_assoc($sql_industries_filter)) {
                                $industry_name = escapeHtml($row['client_type']); ?>
                                <option <?php if ($industry_name == $industry_filter) { echo "selected"; } ?>><?= $industry_name ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <label class="form-label small text-body-secondary mb-1">Referral</label>
                        <select class="form-select select2" name="referral" onchange="this.form.submit()">
                            <option value="">- Any referral -</option>
                            <?= categoryFilterOptionsHtml('Referral', (string) ($_GET['referral'] ?? ''), "SELECT DISTINCT client_referral FROM clients WHERE client_$archive_query AND client_referral != '' $leads_query") ?>
                        </select>
                    </div>
                    <?php if ($show_contracts) { ?>
                        <div class="col-lg-3 col-md-6">
                            <label class="form-label small text-body-secondary mb-1">Contract</label>
                            <select class="form-select select2" name="contract" onchange="this.form.submit()" data-client-contract-filter>
                                <option value="">- Any contract or none -</option>
                                <option value="any"<?= $contract_filter === 'any' ? ' selected' : '' ?>>One in force</option>
                                <option value="none"<?= $contract_filter === 'none' ? ' selected' : '' ?>>None in force - billed on the defaults</option>
                                <?php foreach (contractTemplates() as $filter_template_id => $filter_template) { ?>
                                    <option value="<?= intval($filter_template_id) ?>"<?= $contract_filter === (string) $filter_template_id ? ' selected' : '' ?>>From <?= escapeHtml($filter_template['contract_template_name']) ?></option>
                                <?php } ?>
                            </select>
                        </div>
                    <?php } ?>
                    <div class="col-lg-3 col-md-6">
                        <label class="form-label small text-body-secondary mb-1">Added</label>
                        <input type="text" id="dateFilter" value="<?= escapeHtml(dateFilterLabel($dtf ?? '', $dtt ?? '')) ?>" class="form-control" autocomplete="off">
                        <input type="hidden" name="canned_date" id="canned_date" value="<?= escapeHtml($_GET['canned_date'] ?? '') ?>">
                        <input type="hidden" name="dtf" id="dtf" value="<?= escapeHtml($dtf ?? '') ?>">
                        <input type="hidden" name="dtt" id="dtt" value="<?= escapeHtml($dtt ?? '') ?>">
                    </div>
                </div>
            </div>
        </form>
    </div>

    <form id="bulkActions" action="post.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
        <!-- position-relative keeps the visually-hidden labels inside the scroll box on narrow screens -->
        <div class="table-responsive position-relative">
            <table class="table table-hover align-middle mb-0 itflow-clients">
                <thead class="<?php if ($num_rows[0] == 0) { echo "d-none"; } ?> text-nowrap table-light">
                <tr>
                    <th class="checkbox-column border-end">
                        <div class="form-check">
                            <input class="form-check-input" id="selectAllCheckbox" type="checkbox" title="Select all on this page">
                        </div>
                    </th>
                    <th><?= clientsSortLink('client_name', $leads_filter ? 'Lead' : 'Client') ?></th>
                    <th class="d-none d-md-table-cell"><?= clientsSortLink('contact_name', 'Primary contact') ?></th>
                    <th class="d-none d-xl-table-cell"><?= clientsSortLink('location_city', 'Location') ?></th>
                    <?php if ($show_tickets) { ?>
                        <th class="text-center d-none d-sm-table-cell"><?= clientsSortLink('open_tickets', 'Tickets') ?></th>
                    <?php } ?>
                    <?php if ($show_contracts) { ?>
                        <th class="d-none d-lg-table-cell"><?= clientsSortLink('contract', 'Contract') ?></th>
                    <?php } ?>
                    <?php if ($show_billing) { ?>
                        <th class="text-end"><?= clientsSortLink('balance', 'Balance') ?></th>
                        <th class="text-end d-none d-lg-table-cell">Recurring</th>
                    <?php } ?>
                    <?php if ($can_edit) { ?>
                        <th class="text-end"><span class="visually-hidden">Actions</span></th>
                    <?php } ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($clients as $client_id => $row) {
                    $client_name = escapeHtml($row['client_name']);
                    $client_type = escapeHtml($row['client_type']);
                    $client_archived_at = escapeHtml($row['client_archived_at']);
                    $client_currency_code = escapeHtml($row['client_currency_code'] ?: $session_company_currency);

                    $client_initials = escapeHtml(clientInitials($row['client_abbreviation'], $row['client_name']));
                    $client_tone = clientInitialsTone($client_id);
                    // Your own company's - it isn't billed, so no contract, balance or rate (clientIsOwn())
                    $client_is_own = clientIsOwn($client_id);

                    $contact_id = intval($row['contact_id']);
                    $contact_name = escapeHtml($row['contact_name']);
                    $contact_phone = escapeHtml(formatPhoneNumber($row['contact_phone'], $row['contact_phone_country_code']));
                    $contact_phone_digits = phoneDialNumber($row['contact_phone'], $row['contact_phone_country_code']);
                    $contact_extension = escapeHtml($row['contact_extension']);
                    $contact_mobile = escapeHtml(formatPhoneNumber($row['contact_mobile'], $row['contact_mobile_country_code']));
                    $contact_mobile_digits = phoneDialNumber($row['contact_mobile'], $row['contact_mobile_country_code']);
                    $contact_email = escapeHtml($row['contact_email']);

                    $location_id = intval($row['location_id']);
                    $location_street = escapeHtml($row['location_address']);
                    $location_place = escapeHtml(formatAddress('', $row['location_city'], $row['location_state'], '', ''));
                    $location_full = escapeHtml(formatAddress($row['location_address'], $row['location_city'], $row['location_state'], $row['location_zip'], $row['location_country'], ', '));

                    $tickets_open = $client_tickets[$client_id]['open'] ?? 0;
                    $tickets_breached = $client_tickets[$client_id]['breached'] ?? 0;

                    if ($show_billing) {
                        $money = $client_money[$client_id];
                        $balance = $money['invoiced'] - $money['paid'];
                    }
                    ?>
                    <tr>
                        <td class="checkbox-column bg-light border-end">
                            <div class="form-check">
                                <input class="form-check-input bulk-select" type="checkbox" name="client_ids[]" value="<?= $client_id ?>" aria-label="Select <?= $client_name ?>">
                            </div>
                        </td>

                        <!-- The whole cell opens the client (stretched-link); the tag pills and + sit above it -->
                        <td class="position-relative itflow-clients-client">
                            <div class="d-flex align-items-center gap-3">
                                <span class="itflow-client-avatar d-none d-sm-inline-flex bg-<?= $client_tone ?>-subtle text-<?= $client_tone ?>-emphasis" aria-hidden="true"><?= $client_initials ?></span>
                                <div class="overflow-hidden">
                                    <a class="fw-semibold stretched-link text-body" href="client_overview.php?client_id=<?= $client_id ?>"><?= $client_name ?></a>
                                    <?php if ($client_is_own) { ?>
                                        <span class="badge rounded-pill text-bg-primary fw-normal ms-1" title="Your own company's client record, set in Admin &gt; Settings &gt; Company details - it isn't billed">Your company</span>
                                    <?php } ?>
                                    <?php if ($client_type) { ?>
                                        <div class="small text-body-secondary"><?= $client_type ?></div>
                                    <?php } ?>
                                    <?php if (!empty($client_tags[$client_id]) || $can_edit) { ?>
                                        <div class="itflow-tags-row mt-1"><?= tagPills('client', $client_id, $client_tags[$client_id] ?? [], $leads_filter ? 'clients.php?leads=1&' : 'clients.php?') ?></div>
                                    <?php } ?>
                                </div>
                            </div>
                        </td>

                        <td class="d-none d-md-table-cell">
                            <?php if ($contact_id) { ?>
                                <?= contactLink($client_id, $contact_id, $row['contact_name'], $row['contact_photo'], ['class' => 'text-reset']) ?>
                                <!-- The phone, then the email on a line of its own -->
                                <div class="small text-body-secondary mt-1">
                                    <?php if ($contact_phone) { ?>
                                        <div><a class="text-reset text-decoration-none text-nowrap" href="tel:<?= escapeHtml($contact_phone_digits) ?>"><i class="fas fa-fw fa-phone me-1" aria-hidden="true"></i><?= $contact_phone ?><?php if ($contact_extension) { echo " x$contact_extension"; } ?></a></div>
                                    <?php } elseif ($contact_mobile) { ?>
                                        <div><a class="text-reset text-decoration-none text-nowrap" href="tel:<?= escapeHtml($contact_mobile_digits) ?>"><i class="fas fa-fw fa-mobile-alt me-1" aria-hidden="true"></i><?= $contact_mobile ?></a></div>
                                    <?php } ?>
                                    <?php if ($contact_email) { ?>
                                        <div class="d-flex align-items-center gap-2">
                                            <a class="text-reset text-decoration-none text-truncate itflow-clients-email" href="mailto:<?= $contact_email ?>" title="<?= $contact_email ?>"><i class="far fa-fw fa-envelope me-1" aria-hidden="true"></i><?= $contact_email ?></a>
                                            <button type="button" class="itflow-copy clipboardjs" title="Copy email" data-clipboard-text="<?= $contact_email ?>"><i class="far fa-copy"></i></button>
                                        </div>
                                    <?php } ?>
                                </div>
                            <?php } elseif ($can_edit) { ?>
                                <a class="ajax-modal small text-body-secondary" href="#" data-modal-size="lg" data-modal-url="modals/contact/contact_add.php?client_id=<?= $client_id ?>&primary=1">
                                    <i class="fas fa-fw fa-plus me-1" aria-hidden="true"></i>Add primary contact
                                </a>
                            <?php } else { ?>
                                <span class="text-body-tertiary">-</span>
                            <?php } ?>
                        </td>

                        <td class="d-none d-xl-table-cell">
                            <?php if ($location_id && $location_full) { ?>
                                <div title="<?= $location_full ?>">
                                    <div class="text-nowrap"><?= $location_place ?: $location_street ?></div>
                                    <?php if ($location_place && $location_street) { ?>
                                        <div class="small text-body-secondary text-truncate itflow-clients-street"><?= $location_street ?></div>
                                    <?php } ?>
                                </div>
                            <?php } elseif (!$location_id && $can_edit) { ?>
                                <a class="ajax-modal small text-body-secondary" href="#" data-modal-size="lg" data-modal-url="modals/location/location_add.php?client_id=<?= $client_id ?>&primary=1">
                                    <i class="fas fa-fw fa-plus me-1" aria-hidden="true"></i>Add primary location
                                </a>
                            <?php } else { ?>
                                <span class="text-body-tertiary">-</span>
                            <?php } ?>
                        </td>

                        <?php if ($show_tickets) { ?>
                            <td class="text-center d-none d-sm-table-cell">
                                <?php if ($tickets_open) { ?>
                                    <a href="tickets.php?client_id=<?= $client_id ?>" class="badge rounded-pill <?= $tickets_breached ? 'text-bg-danger' : 'text-bg-primary' ?>"
                                        title="<?= $tickets_open ?> open ticket<?= $tickets_open === 1 ? '' : 's' ?><?= $tickets_breached ? ", $tickets_breached past SLA" : '' ?>"><?= $tickets_open ?></a>
                                <?php } else { ?>
                                    <span class="text-body-tertiary" title="No open tickets">-</span>
                                <?php } ?>
                            </td>
                        <?php } ?>

                        <?php if ($show_contracts) {
                            $contract_info = $client_contracts[$client_id] ?? ['current' => null, 'more' => 0, 'next' => null];
                            $contract_current = $contract_info['current'];
                            $contract_next = $contract_info['next']; ?>
                            <td class="d-none d-lg-table-cell" data-client-contract>
                                <?php if ($client_is_own) { ?>
                                    <span class="text-body-tertiary">-</span>
                                <?php } elseif ($contract_current) {
                                    $contract_state = contractState($contract_current); ?>
                                    <a href="contract.php?client_id=<?= $client_id ?>&contract_id=<?= intval($contract_current['contract_id']) ?>" class="text-reset fw-semibold" title="<?= escapeHtml(contractTypeLabel($contract_current['contract_type'])) ?> - in force now"><?= escapeHtml($contract_current['contract_name']) ?></a>
                                    <div class="small <?= $contract_state['key'] === 'ending' ? 'text-warning-emphasis' : 'text-body-secondary' ?>">
                                        <span class="text-nowrap"><?= escapeHtml($contract_state['when']) ?></span><?php if ($contract_info['more']) { ?> · <a href="contracts.php?client_id=<?= $client_id ?>" class="text-reset text-nowrap" title="More contracts in force - the one that started last comes first">+<?= intval($contract_info['more']) ?> more</a><?php } ?>
                                    </div>
                                <?php } else { ?>
                                    <span class="text-body-tertiary" title="No contract in force - the client is billed on the defaults">None</span>
                                    <?php if ($contract_next) {
                                        $contract_state = contractState($contract_next); ?>
                                        <div class="small text-body-secondary">
                                            <a href="contract.php?client_id=<?= $client_id ?>&contract_id=<?= intval($contract_next['contract_id']) ?>" class="text-reset"><?= escapeHtml($contract_next['contract_name']) ?></a>
                                            - <?= $contract_state['key'] === 'draft' ? 'a draft' : escapeHtml(lcfirst($contract_state['when'])) ?>
                                        </div>
                                    <?php } elseif ($can_start_contract) { ?>
                                        <div>
                                            <a class="ajax-modal small text-body-secondary" href="#" data-modal-size="lg" data-modal-url="modals/contract/contract_add.php?client_id=<?= $client_id ?>">
                                                <i class="fas fa-fw fa-plus me-1" aria-hidden="true"></i>Start a contract
                                            </a>
                                        </div>
                                    <?php } ?>
                                <?php } ?>
                            </td>
                        <?php } ?>

                        <?php if ($show_billing && $client_is_own) { ?>
                            <td class="text-end"><span class="text-body-tertiary">-</span></td>
                            <td class="text-end d-none d-lg-table-cell"><span class="text-body-tertiary">-</span></td>
                        <?php } elseif ($show_billing) { ?>
                            <td class="text-end text-nowrap">
                                <?php if ($balance > 0.004) { ?>
                                    <a href="invoices.php?client_id=<?= $client_id ?>&status=Unpaid" class="fw-semibold text-decoration-none <?= $money['overdue'] > 0.004 ? 'text-danger-emphasis' : 'text-reset' ?>"><?= billingMoney($balance, $client_currency_code) ?></a>
                                    <?php if ($money['overdue'] > 0.004) { ?>
                                        <div class="small text-danger-emphasis"><?= billingMoney($money['overdue'], $client_currency_code) ?> overdue</div>
                                    <?php } ?>
                                <?php } else { ?>
                                    <span class="text-body-tertiary"><?= billingMoney(max(0, $balance), $client_currency_code) ?></span>
                                <?php } ?>
                            </td>
                            <td class="text-end text-nowrap d-none d-lg-table-cell">
                                <?php if ($money['recurring'] > 0.004) { ?>
                                    <a href="recurring_invoices.php?client_id=<?= $client_id ?>" class="text-reset text-decoration-none"><?= billingMoney($money['recurring'], $client_currency_code) ?><span class="small text-body-secondary">/mo</span></a>
                                <?php } ?>
                                <?php if (isset($client_rates[$client_id])) { ?>
                                    <div class="small text-body-secondary" title="<?= escapeHtml($client_rates[$client_id][1]) ?>" data-client-rate><?= billingMoney($client_rates[$client_id][0], $client_currency_code) ?>/hr<?= !empty($client_rates[$client_id][2]) ? ' <span class="text-body-tertiary" data-client-rate-default>(default)</span>' : '' ?></div>
                                <?php } elseif ($money['recurring'] <= 0.004) { ?>
                                    <span class="text-body-tertiary">-</span>
                                <?php } ?>
                            </td>
                        <?php } ?>

                        <?php if ($can_edit) { ?>
                            <td class="text-end">
                                <div class="dropdown dropstart">
                                    <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown">
                                        <i class="fas fa-fw fa-ellipsis-v"></i>
                                    </button>
                                    <div class="dropdown-menu">
                                        <?php if ($can_add_ticket && !$client_archived_at) { ?>
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_add.php?client_id=<?= $client_id ?>" data-modal-size="lg">
                                                <i class="fas fa-fw fa-life-ring text-secondary me-2"></i>New Ticket
                                            </a>
                                        <?php } ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/client/client_edit.php?id=<?= $client_id ?>">
                                            <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                        </a>
                                        <?= tagMenuItem('client', $client_id) ?>
                                        <?php if ($can_onboard && !$client_archived_at && !$client_is_own && (intval($row['client_lead']) || isset($client_onboarding_open[$client_id]))) { ?>
                                            <a class="dropdown-item" href="<?= clientOnboardingUrl($client_id) ?>" data-onboard="<?= $client_id ?>">
                                                <i class="fas fa-fw fa-route text-secondary me-2"></i><?= isset($client_onboarding_open[$client_id]) ? 'Carry On Onboarding' : 'Onboard' ?>
                                            </a>
                                        <?php } ?>
                                        <div class="dropdown-divider"></div>
                                        <?php if ($client_archived_at) { ?>
                                            <a class="dropdown-item" href="post.php?restore_client=<?= $client_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                <i class="fas fa-fw fa-redo text-secondary me-2"></i>Restore
                                            </a>
                                        <?php } elseif (!$client_is_own) { ?>
                                            <a class="dropdown-item text-danger ajax-modal" href="#" data-modal-url="modals/client/client_offboard.php?client_id=<?= $client_id ?>">
                                                <i class="fas fa-fw fa-archive me-2"></i>Archive
                                            </a>
                                        <?php } ?>
                                    </div>
                                </div>
                            </td>
                        <?php } ?>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </form>

    <?php
    $empty_state = [
        'thing' => $leads_filter ? 'leads' : 'clients',
        'icon' => 'fa-users',
        'views' => ['leads'],
        'text' => $leads_filter ? 'Prospects you are talking to, kept apart from your clients.' : 'Add the companies you look after, or import them all at once.',
        'actions' => $can_edit ? array_merge(
            [['label' => $leads_filter ? 'New Lead' : 'New Client', 'modal' => 'modals/client/client_add.php' . ($leads_filter ? '?lead=1' : '')]],
            $leads_filter || !$can_onboard ? [] : [['label' => 'Onboard a Client', 'href' => clientOnboardingUrl(), 'icon' => 'fa-route']],
            $leads_filter ? [] : [['label' => 'Import', 'modal' => 'modals/import/import.php?kind=clients', 'icon' => 'fa-upload', 'size' => 'lg']]
        ) : [],
    ];
    ?>
    <?php require_once "../includes/filter_footer.php"; ?>
</div>

<script src="<?= staticFileUrl('/js/bulk_actions.js') ?>"></script>

<?php
require_once "../includes/footer.php";
