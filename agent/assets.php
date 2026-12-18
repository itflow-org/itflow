<?php

/*
 * Assets - one client's assets, or every asset the agent can see from All
 * Client Docs. Each row reads left to right the way a tech scans for a box:
 * what it is, how to reach it (IP, links), what it is physically (make,
 * model, serial, warranty), where it is (location, rack) and its status.
 * IPs, MACs and serials copy with one click.
 */

// Default Column Sortby Filter
$sort = "asset_name";
$order = "ASC";

// If client_id is in URI then show client Side Bar and client header
if (isset($_GET['client_id'])) {
    require_once "includes/inc_all_client.php";
    $client_query = "AND asset_client_id = $client_id";
    $client_url = "client_id=$client_id&";
    // Override Filter Header Archived
    if (isset($_GET['archived']) && $_GET['archived'] == 1) {
        $archived = 1;
        $archive_query = "asset_archived_at IS NOT NULL";
    } else {
        $archived = 0;
        $archive_query = "asset_archived_at IS NULL";
    }
} else {
    require_once "includes/inc_client_overview_all.php";
    $client_query = '';
    $client_url = '';
    // Override Filter Header Archived
    if (isset($_GET['archived']) && $_GET['archived'] == 1) {
        $archived = 1;
        $archive_query = "(client_archived_at IS NOT NULL OR asset_archived_at IS NOT NULL)";
    } else {
        $archived = 0;
        $archive_query = "(client_archived_at IS NULL AND asset_archived_at IS NULL)";
    }
}

// Perms
enforceUserPermission('module_support');

$can_edit = lookupUserPermission('module_support') >= 2;
$can_delete = lookupUserPermission('module_support') >= 3;

// Asset type tabs (functions/asset_type.php)
$asset_type_tabs = assetTypeTabs();
$type_filter = (isset($_GET['type']) && isset($asset_type_tabs[$_GET['type']])) ? $_GET['type'] : '';
$_GET['type'] = $type_filter;
$type_query = $type_filter ? $asset_type_tabs[$type_filter]['query'] : "1 = 1";

$client = '';
if (!$client_url) {
    // Client Filter
    if (!empty($_GET['client'])) {
        $client = intval($_GET['client']);
        $client_query = "AND asset_client_id = $client";
    }
}

// Location Filter
if ($client_url && !empty($_GET['location'])) {
    $location_filter = intval($_GET['location']);
    $location_query = "AND asset_location_id = $location_filter";
} else {
    // Default - any
    $location_query = '';
    $location_filter = 0;
}

// Status Filter - the asset statuses (Admin > Lists > Categories), held by name
$status_filter = trim(strip_tags((string) ($_GET['status'] ?? '')));
$status_query = $status_filter !== '' ? "AND asset_status = '" . escapeSql($status_filter) . "'" : '';

// Tags Filter
if (isset($_GET['tags']) && is_array($_GET['tags']) && !empty($_GET['tags'])) {
    $tag_filter = implode(",", array_map('intval', $_GET['tags']));
    $tag_query = "AND asset_id IN (SELECT asset_tag_asset_id FROM asset_tags WHERE asset_tag_tag_id IN ($tag_filter))";
} else {
    $tag_filter = 0;
    $tag_query = '';
}

// RMM Filter - only once an RMM provider is set up (functions/rmm.php): any of its devices, online, offline or overdue, needing
// a reboot, with patches waiting or checks failing, or not one of them. With one provider it goes by its name
$rmm_set_up = (bool) rmmProviders();
$rmm_name = $rmm_set_up ? rmmListLabel() : '';
$rmm_short = $rmm_name === 'an RMM' ? 'RMM' : ($rmm_name === 'monitoring' ? 'Monitoring' : $rmm_name);
$rmm_filters = ['any' => "In $rmm_name", 'online' => "$rmm_short: online", 'offline' => "$rmm_short: offline", 'overdue' => "$rmm_short: overdue",
    'reboot' => "$rmm_short: needs a reboot", 'patches' => "$rmm_short: patches waiting", 'checks' => "$rmm_short: checks failing", 'none' => "Not in $rmm_name"];
$rmm_filter = $rmm_set_up && isset($rmm_filters[$_GET['rmm'] ?? '']) ? (string) $_GET['rmm'] : '';
$rmm_in = "SELECT rmm_device_asset_id FROM rmm_devices WHERE rmm_device_asset_id > 0 AND rmm_device_removed_at IS NULL";
$rmm_query = [
    '' => '',
    'any' => "AND asset_id IN ($rmm_in)",
    'online' => "AND asset_id IN ($rmm_in AND rmm_device_status = 'online')",
    'offline' => "AND asset_id IN ($rmm_in AND rmm_device_status = 'offline')",
    'overdue' => "AND asset_id IN ($rmm_in AND rmm_device_status = 'overdue')",
    'reboot' => "AND asset_id IN ($rmm_in AND rmm_device_needs_reboot = 1)",
    'patches' => "AND asset_id IN ($rmm_in AND rmm_device_patches_pending = 1)",
    'checks' => "AND asset_id IN ($rmm_in AND rmm_device_checks_failing > 0)",
    'none' => "AND asset_id NOT IN ($rmm_in)",
][$rmm_filter];

// Expiring In Filter
if (!empty($_GET['expire_days'])) {
    if ($_GET['expire_days'] == "expired") {
        $expire_days = "expired";
        $expire_query = "AND (asset_warranty_expire IS NOT NULL AND asset_warranty_expire != '0000-00-00' AND asset_warranty_expire < CURDATE())";
    } else {
        $expire_days = intval($_GET['expire_days']);
        $expire_query = "AND (asset_warranty_expire IS NOT NULL AND asset_warranty_expire != '0000-00-00' AND asset_warranty_expire BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $expire_days DAY))";
    }
} else {
    // Default - any
    $expire_days = '';
    $expire_query = '';
}
// How many of the filters under More filters are on - shown on its button
$more_filters = ($rmm_filter !== '' ? 1 : 0) + ($expire_days !== '' ? 1 : 0);

// Extra columns, picked from the filter bar
$extra_column_options = [
    'Mac_Address' => 'MAC address',
    'Purchase_Date' => 'Purchase date',
    'Install_Date' => 'Install date',
    'Warranty_Expire' => 'Warranty',
    'Details' => 'Details',
];
$extra_columns = array_values(array_intersect(array_keys($extra_column_options), (array) ($_GET['show_column'] ?? [])));
$show_mac = in_array('Mac_Address', $extra_columns, true);
$show_purchase = in_array('Purchase_Date', $extra_columns, true);
$show_install = in_array('Install_Date', $extra_columns, true);
$show_warranty = in_array('Warranty_Expire', $extra_columns, true);
$show_details = in_array('Details', $extra_columns, true);

// Assigned To only means something for workstations and the like - printers are shared
$show_contact = !in_array($type_filter, ['network', 'server', 'virtual', 'power', 'printer', 'other'], true);
$show_model = $type_filter !== 'virtual';

// Only these sort - filter_header.php will hand through any lowercase word, and
// an unknown column takes the page down with a mysqli exception
$sortable_columns = [
    'asset_name', 'asset_type', 'asset_make', 'interface_ip', 'interface_mac', 'asset_purchase_date',
    'asset_install_date', 'asset_warranty_expire', 'contact_name', 'location_name', 'asset_status',
    'client_name', 'asset_created_at'
];
if (!in_array($sort, $sortable_columns, true)) {
    $sort = 'asset_name';
}
// Addresses sort by value - .9 before .10 - and this works for IPv4 and IPv6 alike
$order_by = $sort === 'interface_ip' ? "INET6_ATON(interface_ip) $order, interface_ip $order" : "$sort $order";

// Tab counts - within the client, status, tag and archive scope, before the search narrows it
$row = mysqli_fetch_assoc(mysqli_query($mysqli, "
    SELECT
        COUNT(*) AS all_count" . implode('', array_map(function ($tab_key, $tab) {
            return ",\n        SUM({$tab['query']}) AS {$tab_key}_count";
        }, array_keys($asset_type_tabs), $asset_type_tabs)) . "
    FROM assets
    LEFT JOIN clients ON client_id = asset_client_id
    WHERE $archive_query
    $status_query
    $tag_query
    $rmm_query
    " . clientScopeSql('asset_client_id') . "
    $client_query
"));
$tab_counts = ['' => intval($row['all_count'])];
foreach ($asset_type_tabs as $tab_key => $tab) {
    $tab_counts[$tab_key] = intval($row[$tab_key . '_count']);
}

$sql = mysqli_query(
    $mysqli,
    "SELECT SQL_CALC_FOUND_ROWS asset_archived_at, asset_client_id, asset_description, asset_favorite,
        asset_id, asset_install_date, asset_location_id, asset_make, asset_model, asset_name, asset_os, asset_physical_location,
        asset_purchase_date, asset_serial, asset_status, asset_type, asset_uri, asset_uri_2,
        asset_uri_client, asset_warranty_expire, client_id, client_name,
        " . assetContactNamesSql() . " AS contact_name, interface_ip, interface_ipv6, interface_mac,
        location_archived_at, location_name FROM assets
    LEFT JOIN clients ON asset_client_id = client_id
    LEFT JOIN locations ON asset_location_id = location_id
    LEFT JOIN asset_interfaces ON interface_asset_id = asset_id AND interface_primary = 1
    WHERE $archive_query
    $tag_query
    AND (asset_id = " . assetLabelCodeId($_GET['q'] ?? '') . " OR asset_name LIKE '%$q%' OR asset_description LIKE '%$q%' OR asset_type LIKE '%$q%' OR interface_ip LIKE '%$q%' OR interface_ipv6 LIKE '%$q%' OR interface_mac LIKE '%$q%' OR asset_make LIKE '%$q%' OR asset_model LIKE '%$q%' OR asset_serial LIKE '%$q%' OR asset_os LIKE '%$q%' OR location_name LIKE '%$q%' OR client_name LIKE '%$q%'
        OR asset_id IN (SELECT asset_id FROM contact_assets JOIN contacts USING (contact_id) WHERE contact_name LIKE '%$q%')
        OR asset_id IN (SELECT asset_tag_asset_id FROM asset_tags JOIN tags ON tag_id = asset_tag_tag_id WHERE tag_name LIKE '%$q%'))
    AND ($type_query)
    " . clientScopeSql('asset_client_id') . "
    $status_query
    $location_query
    $expire_query
    $rmm_query
    $client_query
    GROUP BY asset_id
    ORDER BY $order_by LIMIT $record_from, $record_to"
);

$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));

$assets = [];
while ($row = mysqli_fetch_assoc($sql)) {
    $assets[intval($row['asset_id'])] = $row;
}
// Each one's details - its type's (functions/asset_type.php): a UPS battery or another flagged date due is flagged like a warranty, and Details lists them
$asset_list_specs = assetSpecsFor(array_keys($assets));

// Tags, rack positions and what its RMM says of each for the whole page in three queries, not three per row
$assets_tags = tagsForRecords('asset', array_keys($assets));
$assets_contacts = assetContacts(array_keys($assets));
$assets_linked = assetLinkedNames(array_keys($assets)); // what each is linked to - a printer's knife unit
$assets_rmm = $rmm_set_up ? rmmDevicesForAssets(array_keys($assets)) : [];
$assets_racked = [];
if ($assets) {
    $sql_racked = mysqli_query($mysqli, "SELECT unit_asset_id, unit_start_number, unit_end_number, unit_parent_id, unit_position, rack_id, rack_name FROM rack_units
        JOIN racks ON rack_id = unit_rack_id
        WHERE unit_asset_id IN (" . implode(',', array_keys($assets)) . ")");
    while ($row = mysqli_fetch_assoc($sql_racked)) {
        $assets_racked[intval($row['unit_asset_id'])] = $row;
    }
}

$search_noun = $type_filter ? $asset_type_tabs[$type_filter]['label'] : 'assets';

?>

<?= agentNavGroupTabsHtml('assets') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-desktop me-2"></i>Assets</h3>
        <div class="card-tools">
            <?php if ($can_edit) { ?>
            <div class="btn-group">
                <button type="button" class="btn btn-primary ajax-modal" data-modal-size="lg" data-modal-url="modals/asset/asset_add.php?<?= $client_url ?>&type=<?= $type_filter ?>">
                    <i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New <?= $type_filter ? $asset_type_tabs[$type_filter]['new'] : 'Asset' ?></span>
                </button>
                <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-label="More actions"></button>
                <div class="dropdown-menu">
                    <?php if ($client_url) { ?>
                    <a class="dropdown-item ajax-modal" href="#"
                        data-modal-size="lg" data-modal-url="modals/import/import.php?<?= $client_url ?>kind=assets">
                        <i class="fas fa-fw fa-upload text-secondary me-2"></i>Import
                    </a>
                    <?php } ?>
                    <?php if ($num_rows[0] > 0) { ?>
                        <?php if ($client_url) { ?>
                            <div class="dropdown-divider"></div>
                        <?php } ?>
                        <a class="dropdown-item ajax-modal" href="#"
                            data-modal-url="<?= buildExportModalUrl('modals/asset/asset_export.php', ['client_id', 'type', 'client', 'location', 'status', 'tags', 'expire_days', 'archived', 'q']) ?>">
                            <i class="fas fa-fw fa-download text-secondary me-2"></i>Export
                        </a>
                    <?php } ?>
                </div>
            </div>
            <?php } ?>
        </div>
    </div>

    <div class="card-header py-3">
        <form autocomplete="off">
            <?php if ($client_url) { ?>
            <input type="hidden" name="client_id" value="<?= $client_id ?>">
            <?php } ?>
            <input type="hidden" name="type" value="<?= $type_filter ?>">
            <input type="hidden" name="archived" value="<?= $archived ?>">
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(escapeHtml($q)); } ?>" placeholder="Search <?= strtolower($search_noun) ?>..." title="Name, IPs, serial numbers">
                        <button class="btn btn-outline-secondary<?= $more_filters ? ' itflow-filter-on' : '' ?>" title="More filters" type="button" data-bs-toggle="collapse" data-bs-target="#assetMoreFilters" aria-expanded="<?= $more_filters ? 'true' : 'false' ?>"><i class="fas fa-sliders-h"></i><?php if ($more_filters) { ?><span class="ms-1"><?= $more_filters ?></span><?php } ?></button>
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <?php if ($client_url) { ?>
                <div class="col-lg-2 col-md-6">
                    <select class="form-select select2" name="location" onchange="this.form.submit()">
                        <option value="">- Any location -</option>
                        <?php
                        $sql_locations_filter = mysqli_query($mysqli, "
                            SELECT DISTINCT location_id, location_name
                            FROM locations
                            WHERE location_client_id = $client_id
                            AND ( EXISTS (SELECT 1 FROM assets WHERE asset_location_id = location_id  AND $archive_query) OR location_id = $location_filter)
                            ORDER BY location_name ASC
                        ");
                        while ($row = mysqli_fetch_assoc($sql_locations_filter)) {
                            $location_id = intval($row['location_id']);
                            $location_name = escapeHtml($row['location_name']);
                        ?>
                            <option <?php if ($location_filter == $location_id) { echo "selected"; } ?> value="<?= $location_id ?>"><?= $location_name ?></option>
                        <?php } ?>
                    </select>
                </div>
                <?php } else { ?>
                <div class="col-lg-2 col-md-6">
                    <select class="form-select select2" name="client" onchange="this.form.submit()">
                        <option value="" <?php if ($client == "") { echo "selected"; } ?>>- Any client -</option>
                        <?php
                        $sql_clients_filter = mysqli_query($mysqli, "
                            SELECT DISTINCT client_id, client_name, client_abbreviation
                            FROM clients
                            JOIN assets ON asset_client_id = client_id
                            WHERE $archive_query
                            " . clientScopeSql('clients.client_id') . "
                            ORDER BY client_name ASC
                        ");
                        while ($row = mysqli_fetch_assoc($sql_clients_filter)) {
                            $client_id_filter = intval($row['client_id']);
                            $client_name_filter = escapeHtml($row['client_name']);
                        ?>
                            <option <?php if ($client == $client_id_filter) { echo "selected"; } ?> value="<?= $client_id_filter ?>"<?= selectOptionClient($row['client_id'], $row['client_name'], $row['client_abbreviation'] ?? '') ?>><?= $client_name_filter ?></option>
                        <?php } ?>
                    </select>
                </div>
                <?php } ?>
                <div class="col-lg-2 col-md-6">
                    <select class="form-select select2" name="status" onchange="this.form.submit()">
                        <option value="">- Any status -</option>
                        <?= categoryFilterOptionsHtml('asset_status', $status_filter, "SELECT DISTINCT asset_status FROM assets
                            LEFT JOIN clients ON client_id = asset_client_id
                            WHERE $archive_query AND asset_status IS NOT NULL AND asset_status <> ''
                            " . clientScopeSql('asset_client_id') . " $client_query") ?>
                    </select>
                </div>
                <div class="col-lg-2 col-md-6">
                    <select onchange="this.form.submit()" class="form-select select2" name="tags[]" data-placeholder="- Any tag -" multiple>
                        <?php
                        // Tags in use on assets in this scope, plus any already picked
                        $sql_tags_filter = mysqli_query($mysqli, "
                            SELECT tag_id, tag_name, tag_color, tag_icon
                            FROM tags
                            WHERE tag_type = 5 AND (tag_archived_at IS NULL OR tag_id IN ($tag_filter))
                            AND (
                                EXISTS (SELECT 1 FROM asset_tags JOIN assets ON asset_id = asset_tag_asset_id
                                    WHERE asset_tag_tag_id = tag_id " . clientScopeSql('asset_client_id') . " $client_query)
                                OR tag_id IN ($tag_filter)
                            )
                            ORDER BY tag_name ASC
                        ");
                        while ($row = mysqli_fetch_assoc($sql_tags_filter)) {
                            $tag_id = intval($row['tag_id']);
                            $tag_name = escapeHtml($row['tag_name']); ?>
                            <option value="<?= $tag_id ?>" <?php if (isset($_GET['tags']) && in_array($tag_id, $_GET['tags'])) { echo 'selected'; } ?><?= tagOptionLook($row['tag_color'] ?? '', $row['tag_icon'] ?? '') ?>><?= $tag_name ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-lg-2 col-md-12">
                    <div class="d-flex justify-content-end gap-2">
                        <a href="?<?= $client_url ?>archived=<?= $archived ? 0 : 1 ?>"
                            class="btn <?= $archived ? 'btn-dark' : 'btn-outline-dark' ?>" title="<?= $archived ? 'Back to active assets' : 'Show archived assets' ?>">
                            <i class="fas fa-fw fa-archive"></i><span class="d-lg-none ms-2">Archived</span>
                        </a>
                        <div class="dropdown" id="bulkActionButton" hidden>
                            <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                <i class="fas fa-fw fa-layer-group me-2"></i>Bulk Action (<span id="selectedCount"></span>)
                            </button>
                            <div class="dropdown-menu dropdown-menu-end">
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_labels.php"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-tag text-secondary me-2"></i>Print Labels
                                </a>
                                <?php if ($can_edit) { // the rest change them ?>
                                <div class="dropdown-divider"></div>
                                <button class="dropdown-item"
                                    type="submit" form="bulkActions" name="bulk_favorite_assets">
                                    <i class="fas fa-fw fa-star text-warning me-2"></i>Favorite
                                </button>
                                <button class="dropdown-item"
                                    type="submit" form="bulkActions" name="bulk_unfavorite_assets">
                                    <i class="far fa-fw fa-star text-secondary me-2"></i>Unfavorite
                                </button>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_edit.php?<?= $client_url ?>"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                </a>
                                <?php if ($rmm_set_up) { ?>
                                <button class="dropdown-item" title="The ones with nobody assigned get the contact signed in to them in <?= escapeHtml($rmm_short) ?>"
                                    type="submit" form="bulkActions" name="bulk_rmm_assign_contacts">
                                    <i class="fas fa-fw fa-user-check text-secondary me-2"></i>Assign Signed-in Users
                                </button>
                                <?php } ?>
                                <?php if (warrantyAnyReady()) { // Their empty warranty and purchase dates from Dell, HP and Lenovo (functions/warranty.php) ?>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_warranty.php"
                                    data-modal-size="lg"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-shield-alt text-secondary me-2"></i>Look Up Warranty
                                </a>
                                <?php } ?>
                                <a class="dropdown-item" href="#" data-tag-picker data-tag-entity="asset" data-tag-bulk data-csrf="<?= $_SESSION['csrf_token'] ?>">
                                    <i class="fas fa-fw fa-tags text-secondary me-2"></i>Tags
                                </a>
                                <div class="dropdown-divider"></div>
                                <?php if (moduleOn('ticketing')) { ?>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_add_ticket.php"
                                    data-modal-size="lg"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-life-ring text-secondary me-2"></i>Create Tickets
                                </a>
                                <?php } ?>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_transfer_client.php?<?= $client_url ?>"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-arrow-right text-secondary me-2"></i>Transfer to Client
                                </a>
                                <?php if ($archived) { ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-info"
                                        type="submit" form="bulkActions" name="bulk_restore_assets">
                                        <i class="fas fa-fw fa-redo me-2"></i>Restore
                                    </button>
                                    <?php if ($can_delete) { ?>
                                    <button class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Delete the ticked assets?"
                                        type="submit" form="bulkActions" name="bulk_delete_assets">
                                        <i class="fas fa-fw fa-trash me-2"></i>Delete
                                    </button>
                                    <?php } ?>
                                <?php } else { ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-danger"
                                        type="submit" form="bulkActions" name="bulk_archive_assets">
                                        <i class="fas fa-fw fa-archive me-2"></i>Archive
                                    </button>
                                <?php } ?>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
            <div class="collapse <?= $more_filters ? 'show' : '' ?>" id="assetMoreFilters">
                <div class="row g-2 mt-0">
                    <?php if ($rmm_set_up) { ?>
                        <div class="col-lg-3 col-md-6">
                            <select class="form-select select2" name="rmm" onchange="this.form.submit()" aria-label="<?= escapeHtml($rmm_short) ?>">
                                <option value="">- <?= escapeHtml($rmm_short) ?> -</option>
                                <?php foreach ($rmm_filters as $rmm_key => $rmm_label) { ?>
                                    <option value="<?= $rmm_key ?>" <?= $rmm_filter === $rmm_key ? 'selected' : '' ?>><?= escapeHtml($rmm_label) ?></option>
                                <?php } ?>
                            </select>
                        </div>
                    <?php } ?>
                    <div class="col-lg-3 col-md-6">
                        <select class="form-select select2" name="expire_days" onchange="this.form.submit()">
                            <option value="" <?php if ($expire_days == "") { echo "selected"; } ?>>- Any warranty -</option>
                            <option value="expired" <?php if ($expire_days === "expired") { echo "selected"; } ?>>Expired</option>
                            <?php foreach ([7, 30, 45, 60, 90] as $expire_option) { ?>
                                <option value="<?= $expire_option ?>" <?php if ($expire_days === $expire_option) { echo "selected"; } ?>>Expiring in <?= $expire_option ?> days</option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <select onchange="this.form.submit()" class="form-select select2" name="show_column[]" data-placeholder="- More columns -" multiple>
                            <?php foreach ($extra_column_options as $column_key => $column_label) { ?>
                                <option value="<?= $column_key ?>" <?php if (in_array($column_key, $extra_columns, true)) { echo 'selected'; } ?>><?= $column_label ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
            </div>
        </form>

        <!-- Kind of asset -->
        <?php if ($tab_counts['']) { ?>
            <nav class="nav nav-pills itflow-asset-tabs mt-2 flex-nowrap overflow-auto">
                <a class="nav-link text-nowrap <?= $type_filter === '' ? 'active' : '' ?>" href="?<?= $url_query_strings_sort ?>&type=">
                    All <span class="badge rounded-pill ms-1"><?= number_format(intval($tab_counts[''])) ?></span>
                </a>
                <?php foreach ($asset_type_tabs as $tab_key => $tab) {
                    if (!$tab_counts[$tab_key] && $type_filter !== $tab_key) {
                        continue;
                    } ?>
                    <a class="nav-link text-nowrap <?= $type_filter === $tab_key ? 'active' : '' ?>" href="?<?= $url_query_strings_sort ?>&type=<?= $tab_key ?>">
                        <i class="fas fa-fw <?= $tab['icon'] ?> me-1"></i><?= $tab['label'] ?> <span class="badge rounded-pill ms-1"><?= number_format(intval($tab_counts[$tab_key])) ?></span>
                    </a>
                <?php } ?>
            </nav>
        <?php } ?>
    </div>
    <form id="bulkActions" action="post.php" method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 itflow-asset-table itflow-list-stack">
                <thead class="<?php if (!$num_rows[0]) { echo "d-none"; } ?> text-nowrap table-light">
                <tr>
                    <th class="checkbox-column border-end">
                        <div class="form-check">
                            <input class="form-check-input" id="selectAllCheckbox" type="checkbox" onclick="checkAll(this)" title="Select all on this page">
                        </div>
                    </th>
                    <th>
                        <?= sortLink('asset_name', 'Name') ?>
                    </th>
                    <th>
                        <?= sortLink('asset_type', 'Type / OS') ?>
                    </th>
                    <?php if ($show_model) { ?>
                        <th>
                            <?= sortLink('asset_make', 'Model / serial') ?>
                        </th>
                    <?php } ?>
                    <th>
                        <?= sortLink('interface_ip', 'IP') ?>
                    </th>
                    <?php if ($show_mac) { ?>
                        <th>
                            <?= sortLink('interface_mac', 'MAC') ?>
                        </th>
                    <?php } ?>
                    <?php if ($show_purchase) { ?>
                        <th>
                            <?= sortLink('asset_purchase_date', 'Purchased') ?>
                        </th>
                    <?php } ?>
                    <?php if ($show_details) { ?>
                        <th>Details</th>
                    <?php } ?>
                    <?php if ($show_install) { ?>
                        <th>
                            <?= sortLink('asset_install_date', 'Installed') ?>
                        </th>
                    <?php } ?>
                    <?php if ($show_warranty) { ?>
                        <th>
                            <?= sortLink('asset_warranty_expire', 'Warranty') ?>
                        </th>
                    <?php } ?>
                    <?php if ($show_contact) { ?>
                        <th>
                            <?= sortLink('contact_name', 'Assigned to') ?>
                        </th>
                    <?php } ?>
                    <th>
                        <?= sortLink('location_name', 'Location') ?>
                    </th>
                    <th>
                        <?= sortLink('asset_status', 'Status') ?>
                    </th>
                    <?php if (!$client_url) { ?>
                    <th>
                        <?= sortLink('client_name', 'Client') ?>
                    </th>
                    <?php } ?>
                    <th></th>
                </tr>

                </thead>
                <tbody>
                <?php

                foreach ($assets as $asset_id => $row) {
                    $client_id = intval($row['client_id']);
                    $client_name = escapeHtml($row['client_name']);
                    $asset_type = escapeHtml($row['asset_type']);
                    $asset_name = escapeHtml($row['asset_name']);
                    $asset_description = escapeHtml($row['asset_description']);
                    $asset_make_model = escapeHtml(trim($row['asset_make'] . ' ' . $row['asset_model']));
                    $asset_serial = escapeHtml($row['asset_serial']);
                    $asset_os = escapeHtml($row['asset_os']);
                    $asset_os_icon = assetOsIcon($row['asset_os']);
                    $asset_ip = escapeHtml($row['interface_ip']);
                    $asset_ipv6 = escapeHtml($row['interface_ipv6']);
                    $asset_mac = escapeHtml($row['interface_mac']);
                    $asset_links = assetLinks($row['asset_uri'], $row['asset_uri_2'], $row['asset_uri_client']);
                    $asset_status_pill = assetStatusPill($row['asset_status']);
                    $asset_purchase_date = escapeHtml($row['asset_purchase_date']);
                    $asset_install_date = escapeHtml($row['asset_install_date']);
                    $asset_warranty = assetWarranty($row['asset_warranty_expire']);
                    $asset_physical_location = escapeHtml($row['asset_physical_location']);
                    $asset_favorite = intval($row['asset_favorite']);
                    $asset_archived_at = escapeHtml($row['asset_archived_at']);
                    $asset_contacts = $assets_contacts[$asset_id] ?? [];
                    $asset_tone = assetTypeTone($row['asset_type']);
                    $device_icon = getAssetIcon($row['asset_type']);
                    $asset_spec_rows = assetSpecRows($row['asset_type'], $asset_list_specs[$asset_id] ?? [], $client_id);
                    // Dates its type flags as they near - a UPS battery, or one of your own types' - each a badge once due soon or past
                    $asset_flags = array_filter($asset_spec_rows, function ($spec_row) {
                        return $spec_row['flag'] && $spec_row['flag']['tone'] !== 'success';
                    });

                    $location_name = escapeHtml($row['location_name']);
                    $location_archived = !empty($row['location_archived_at']);

                    $asset_rack = $assets_racked[$asset_id] ?? null;
                    $asset_tags = $assets_tags[$asset_id] ?? [];

                    ?>
                    <tr>
                        <td class="checkbox-column bg-light border-end">
                            <div class="form-check">
                                <input class="form-check-input bulk-select" type="checkbox" name="asset_ids[]" value="<?= $asset_id ?>" aria-label="Select <?= $asset_name ?>">
                            </div>
                        </td>
                        <!-- The whole cell opens the asset (stretched-link); the tag pills sit above it -->
                        <td class="position-relative itflow-asset-name-cell">
                            <div class="d-flex align-items-center gap-3">
                                <span class="itflow-asset-icon itflow-asset-tone-<?= $asset_tone ?>" aria-hidden="true"><i class="fas fa-fw fa-<?= $device_icon ?>"></i></span>
                                <div class="min-w-0">
                                    <a class="fw-semibold text-body stretched-link" href="asset.php?client_id=<?= $client_id ?>&asset_id=<?= $asset_id . navFromQuery('assets') ?>"><?= $asset_name ?></a>
                                    <?php if (isset($assets_rmm[$asset_id])) { ?><?= rmmDeviceStateDot($assets_rmm[$asset_id]) ?><?php } ?>
                                    <?php if ($asset_favorite) { ?><i class="fas fa-star text-warning ms-1" title="Favorite"></i><?php } ?>
                                    <?php if ($asset_archived_at) { ?><span class="badge rounded-pill text-bg-secondary fw-normal ms-1">Archived</span><?php } ?>
                                    <?php if ($asset_description) { ?>
                                        <div class="small text-body-secondary text-truncate itflow-asset-desc" title="<?= $asset_description ?>"><?= $asset_description ?></div>
                                    <?php } ?>
                                    <?php if (!empty($assets_linked[$asset_id])) { $linked_names = $assets_linked[$asset_id]; ?>
                                        <div class="small text-body-secondary text-truncate" title="Linked to <?= escapeHtml(implode(', ', $linked_names)) ?>"><i class="fas fa-fw fa-link me-1"></i><?= escapeHtml(implode(', ', array_slice($linked_names, 0, 2))) ?><?= count($linked_names) > 2 ? ' +' . (count($linked_names) - 2) : '' ?></div>
                                    <?php } ?>
                                    <?php if ($asset_tags || lookupUserPermission('module_client') >= 2) { ?>
                                        <div class="itflow-tags-row mt-1 itflow-above-stretch"><?= tagPills('asset', $asset_id, $asset_tags, "assets.php?$client_url") ?></div>
                                    <?php } ?>
                                </div>
                            </div>
                        </td>

                        <td data-label="Type">
                            <div><?= $asset_type ?></div>
                            <?php if ($asset_os) { ?>
                                <div class="small text-body-secondary text-nowrap"><i class="<?= $asset_os_icon ?> fa-fw me-1"></i><?= $asset_os ?></div>
                            <?php } ?>
                        </td>

                        <?php if ($show_model) { ?>
                            <td class="itflow-asset-model-cell" data-label="Model">
                                <div><?= $asset_make_model ?: '<span class="text-body-secondary">-</span>' ?></div>
                                <?php if ($asset_serial) { ?>
                                    <div class="small text-body-secondary text-nowrap">
                                        <span class="font-monospace"><?= $asset_serial ?></span><button type="button" class="itflow-copy clipboardjs" title="Copy serial" data-clipboard-text="<?= $asset_serial ?>"><i class="far fa-copy"></i></button>
                                    </div>
                                <?php } ?>
                                <?php if ($asset_warranty && $asset_warranty['tone'] !== 'success' && !$show_warranty) { ?>
                                    <span class="badge rounded-pill bg-<?= $asset_warranty['tone'] ?>-subtle text-<?= $asset_warranty['tone'] ?>-emphasis border border-<?= $asset_warranty['tone'] ?>-subtle fw-normal mt-1" title="Warranty <?= escapeHtml($asset_warranty['date']) ?>">
                                        <i class="fas fa-shield-alt me-1"></i>Warranty <?= strtolower($asset_warranty['short']) ?>
                                    </span>
                                <?php } ?>
                                <?php foreach ($asset_flags as $flag_key => $flag_row) {
                                    $flag = $flag_row['flag'];
                                    $battery = $flag_key === 'battery_replace'; ?>
                                    <span class="badge rounded-pill bg-<?= $flag['tone'] ?>-subtle text-<?= $flag['tone'] ?>-emphasis border border-<?= $flag['tone'] ?>-subtle fw-normal mt-1" title="<?= escapeHtml($flag_row['label']) ?> <?= escapeHtml($flag['date']) ?>"<?= $battery ? ' data-asset-battery' : '' ?>>
                                        <i class="fas <?= escapeHtml($flag_row['icon']) ?> me-1"></i><?= $battery ? 'Battery' : escapeHtml($flag_row['label']) ?> <?= strtolower(escapeHtml($flag['short'])) ?>
                                    </span>
                                <?php } ?>
                            </td>
                        <?php } ?>

                        <td class="text-nowrap" data-label="IP">
                            <?php if ($asset_ip) { ?>
                                <span class="font-monospace"><?= $asset_ip ?></span><?php if ($asset_ip !== 'DHCP') { ?><button type="button" class="itflow-copy clipboardjs" title="Copy IP" data-clipboard-text="<?= $asset_ip ?>"><i class="far fa-copy"></i></button><?php } ?>
                            <?php } else { ?>
                                <span class="text-body-secondary">-</span>
                            <?php } ?>
                            <?php if ($asset_ipv6) { ?>
                                <div class="small text-body-secondary font-monospace text-truncate" style="max-width: 14rem" title="<?= $asset_ipv6 ?>"><?= $asset_ipv6 ?></div>
                            <?php } ?>
                            <?php if ($asset_links) { ?>
                                <div class="mt-1 d-flex gap-1">
                                    <?php foreach ($asset_links as [$link_label, $link_url]) { ?>
                                        <a class="btn btn-xs btn-outline-secondary" href="<?= escapeUrl($link_url) ?>" target="_blank" rel="noopener" title="<?= $link_label ?>: <?= escapeHtml($link_url) ?>">
                                            <i class="<?= assetLinkIcon($link_url) ?> me-1"></i><?= escapeHtml(assetLinkLabel($link_url)) ?>
                                        </a>
                                    <?php } ?>
                                </div>
                            <?php } ?>
                        </td>
                        <?php if ($show_mac) { ?>
                            <td class="text-nowrap" data-label="MAC">
                                <?php if ($asset_mac) { ?>
                                    <span class="font-monospace"><?= $asset_mac ?></span><button type="button" class="itflow-copy clipboardjs" title="Copy MAC" data-clipboard-text="<?= $asset_mac ?>"><i class="far fa-copy"></i></button>
                                <?php } else { ?>
                                    <span class="text-body-secondary">-</span>
                                <?php } ?>
                            </td>
                        <?php } ?>
                        <?php if ($show_purchase) { ?>
                            <td class="text-nowrap" data-label="Purchased">
                                <?= $asset_purchase_date ?: '<span class="text-body-secondary">-</span>' ?>
                                <?php if ($asset_purchase_date) { ?><div class="small text-body-secondary"><?= assetAge($row['asset_purchase_date']) ?> old</div><?php } ?>
                            </td>
                        <?php } ?>
                        <?php if ($show_details) { ?>
                            <td class="small" data-label="Details" data-asset-details>
                                <?php if ($asset_spec_rows) { ?>
                                    <?php foreach ($asset_spec_rows as $spec_row) { ?>
                                        <div class="text-nowrap"><?= $spec_row['flag'] ? '<span class="text-body-secondary">' . escapeHtml($spec_row['label']) . '</span> <span class="text-' . $spec_row['flag']['tone'] . '-emphasis">' . escapeHtml($spec_row['flag']['date']) . '</span>' : $spec_row['brief'] ?></div>
                                    <?php } ?>
                                <?php } else { ?>
                                    <span class="text-body-secondary">-</span>
                                <?php } ?>
                            </td>
                        <?php } ?>
                        <?php if ($show_install) { ?>
                            <td class="text-nowrap" data-label="Installed"><?= $asset_install_date ?: '<span class="text-body-secondary">-</span>' ?></td>
                        <?php } ?>
                        <?php if ($show_warranty) { ?>
                            <td class="text-nowrap" data-label="Warranty">
                                <?php if ($asset_warranty) { ?>
                                    <?= escapeHtml($asset_warranty['date']) ?>
                                    <div class="small text-<?= $asset_warranty['tone'] ?>-emphasis"><?= $asset_warranty['tone'] === 'success' ? 'Covered for ' . escapeHtml(str_replace('in ', '', timeAgo($asset_warranty['date']))) : escapeHtml($asset_warranty['text']) ?></div>
                                <?php } else { ?>
                                    <span class="text-body-secondary">-</span>
                                <?php } ?>
                            </td>
                        <?php } ?>
                        <?php if ($show_contact) { ?>
                            <td data-label="Assigned">
                                <?php if ($asset_contacts || ($can_edit && assetTypeHasField($row['asset_type'], 'contact'))) { // a type that is assigned to someone (functions/asset_type.php) ?>
                                    <?= assetContactsHtml($asset_id, $client_id, $asset_contacts, 'list', $can_edit) ?>
                                <?php } else { ?>
                                    <span class="text-body-secondary">-</span>
                                <?php } ?>
                            </td>
                        <?php } ?>
                        <td data-label="Location">
                            <?php if ($can_edit) { ?>
                                <?= quickPick('asset_location', $asset_id, (string) intval($row['asset_location_id']), assetQuickHtml('asset_location', $row), 'list', 0, $client_id) ?>
                            <?php } elseif ($location_name) { ?>
                                <div class="<?= $location_archived ? 'text-danger text-decoration-line-through' : '' ?>" <?= $location_archived ? 'title="Archived location"' : '' ?>><?= $location_name ?></div>
                            <?php } elseif (!$asset_physical_location && !$asset_rack) { ?>
                                <span class="text-body-secondary">-</span>
                            <?php } ?>
                            <?php if ($asset_physical_location) { ?>
                                <div class="small text-body-secondary <?= $can_edit ? 'mt-1' : '' ?>"><?= $asset_physical_location ?></div>
                            <?php } ?>
                            <?php if ($asset_rack) { ?>
                                <a class="small text-nowrap d-inline-block <?= $can_edit && !$asset_physical_location ? 'mt-1' : '' ?>" href="rack.php?client_id=<?= $client_id ?>&rack_id=<?= intval($asset_rack['rack_id']) ?>" title="Racked">
                                    <i class="fas fa-server me-1"></i><?= escapeHtml($asset_rack['rack_name']) ?> &middot; <?= rackPositionLabel($asset_rack['unit_start_number'], $asset_rack['unit_end_number']) ?><?= $asset_rack['unit_parent_id'] ? ' &middot; slot ' . intval($asset_rack['unit_position']) : '' ?>
                                </a>
                            <?php } ?>
                        </td>
                        <td data-label="Status">
                            <?php if ($can_edit) { ?>
                                <?= quickPick('asset_status', $asset_id, (string) $row['asset_status'], assetQuickHtml('asset_status', $row), 'list', 0, $client_id) ?>
                            <?php } else { ?>
                                <?= $asset_status_pill ?: '<span class="text-body-secondary">-</span>' ?>
                            <?php } ?>
                        </td>
                        <?php if (!$client_url) { ?>
                        <td data-label="Client"><a data-client-card="<?= $client_id ?>" href="assets.php?client_id=<?= $client_id ?>"><?= $client_name ?></a></td>
                        <?php } ?>
                        <td class="text-end">
                                <div class="dropdown dropstart">
                                    <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                    <div class="dropdown-menu">
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/asset/asset.php?id=<?= $asset_id . navFromQuery('assets') ?>">
                                            <i class="fas fa-fw fa-eye text-secondary me-2"></i>Quick Look
                                        </a>
                                    <?php if ($can_edit) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/asset/asset_edit.php?id=<?= $asset_id ?>">
                                            <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                        </a>
                                        <?= tagMenuItem('asset', $asset_id) ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/asset/asset_copy.php?id=<?= $asset_id ?>">
                                            <i class="far fa-fw fa-copy text-secondary me-2"></i>Copy
                                        </a>
                                        <div class="dropdown-divider"></div>
                                        <?php if ($asset_archived_at) { ?>
                                            <a class="dropdown-item" href="post.php?restore_asset=<?= $asset_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                <i class="fas fa-fw fa-redo text-secondary me-2"></i>Restore
                                            </a>
                                            <?php if ($can_delete) { ?>
                                                <a class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Delete this asset?" href="post.php?delete_asset=<?= $asset_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                    <i class="fas fa-fw fa-trash me-2"></i>Delete
                                                </a>
                                            <?php } ?>
                                        <?php } else { ?>
                                            <a class="dropdown-item text-danger" href="post.php?archive_asset=<?= $asset_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                <i class="fas fa-fw fa-archive me-2"></i>Archive
                                            </a>
                                        <?php } ?>
                                    <?php } ?>
                                    </div>
                                </div>
                        </td>
                    </tr>

                <?php } ?>

                </tbody>
            </table>
        </div>
    </form>
    <?php
    $empty_state = [
        'thing' => $type_filter ? strtolower($asset_type_tabs[$type_filter]['label']) : 'assets',
        'icon' => $type_filter ? $asset_type_tabs[$type_filter]['icon'] : 'fa-desktop',
        'views' => ['type'],
        'text' => $type_filter ? '' : 'Their computers, servers, network gear and phones - what each is, where it is and who uses it.',
        'actions' => $can_edit ? array_merge(
            [['label' => 'New ' . ($type_filter ? rtrim($asset_type_tabs[$type_filter]['label'], 's') : 'Asset'), 'modal' => "modals/asset/asset_add.php?$client_url&type=$type_filter", 'size' => 'lg']],
            $client_url ? [['label' => 'Import', 'modal' => "modals/import/import.php?{$client_url}kind=assets", 'icon' => 'fa-upload', 'size' => 'lg']] : []
        ) : [],
    ];
    ?>
    <?php require_once "../includes/filter_footer.php"; ?>
</div>

<script src="<?= staticFileUrl('/js/bulk_actions.js') ?>"></script>

<?php
require_once "../includes/footer.php";
