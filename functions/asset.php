<?php

/*
 * Assets - how an asset is shown: the colour of its type, the badge for its
 * status, the icon for its operating system and how its warranty and age read.
 * Shared by the assets list (agent/assets.php), the asset page
 * (agent/asset.php) and the quick-look modal (agent/modals/asset/asset.php).
 *
 * Everything here takes raw values and returns plain strings or arrays of
 * them - escape anything that came from the database before echoing it.
 */

/** The colour family an asset type is drawn in - a CSS class suffix (itflow-asset-tone-*), from assetTypes() (functions/asset_type.php). */
function assetTypeTone($asset_type) {
    return assetTypeInfo($asset_type)['tone'];
}

/**
 * Bootstrap colour for an asset status. A colour set on the status in
 * Admin > Lists > Categories wins; otherwise the built-in statuses get a sensible
 * default and anything else is grey.
 *
 * Returns ['class' => bootstrap tone or '', 'style' => inline background or '']
 */
function assetStatusBadge($status, $category_color = '') {
    $category_color = trim((string) $category_color);
    if (preg_match('/^(#[0-9a-f]{3,8}|[a-z]{3,24})$/i', $category_color)) {
        return ['class' => '', 'style' => "background-color: $category_color"];
    }

    $defaults = [
        'Deployed' => 'success',
        'Ready to Deploy' => 'info',
        'Out for Repair' => 'warning',
        'Lost' => 'danger',
        'Stolen' => 'danger',
        'Retired' => 'secondary',
    ];
    return ['class' => $defaults[(string) $status] ?? 'secondary', 'style' => ''];
}

/** Status colours from Admin > Lists > Categories, keyed by status name (raw). One query per page. */
function assetStatusColors() {
    global $mysqli;
    static $colors = null;

    if ($colors === null) {
        $colors = [];
        $sql = mysqli_query($mysqli, "SELECT category_name, category_color FROM categories WHERE category_type = 'asset_status' AND category_archived_at IS NULL");
        while ($row = mysqli_fetch_assoc($sql)) {
            $colors[$row['category_name']] = (string) $row['category_color'];
        }
    }

    return $colors;
}

/** The colour a status is drawn in, as a CSS value - the same as its badge. */
function assetStatusColor($status, $category_color = '') {
    $badge = assetStatusBadge($status, $category_color);
    return $badge['style'] ? trim(substr($badge['style'], strlen('background-color:'))) : "var(--bs-{$badge['class']})";
}

/** The status badge, ready to echo. */
function assetStatusPill($status) {
    $status = (string) $status;
    if ($status === '') {
        return '';
    }
    $badge = assetStatusBadge($status, assetStatusColors()[$status] ?? '');
    $class = $badge['class'] ? "text-bg-{$badge['class']}" : 'text-white';
    $style = $badge['style'] ? " style=\"{$badge['style']}\"" : '';
    return "<span class=\"badge rounded-pill fw-normal $class\"$style>" . escapeHtml($status) . "</span>";
}

/** OS name fragments and their brand icons (Font Awesome 5), first match wins. Also drives the asset form's OS icon. */
function assetOsIconMap() {
    return [
        'windows' => 'fab fa-windows',
        'macos' => 'fab fa-apple',
        'mac os' => 'fab fa-apple',
        'ios' => 'fab fa-apple',
        'ipados' => 'fab fa-apple',
        'android' => 'fab fa-android',
        'ubuntu' => 'fab fa-ubuntu',
        'red hat' => 'fab fa-redhat',
        'rhel' => 'fab fa-redhat',
        'centos' => 'fab fa-centos',
        'fedora' => 'fab fa-fedora',
        'suse' => 'fab fa-suse',
        'freebsd' => 'fab fa-freebsd',
        'pfsense' => 'fab fa-freebsd',
        'opnsense' => 'fab fa-freebsd',
        'truenas' => 'fab fa-freebsd',
        'raspberry' => 'fab fa-raspberry-pi',
        'linux' => 'fab fa-linux',
        'debian' => 'fab fa-linux',
        'mint' => 'fab fa-linux',
        'proxmox' => 'fab fa-linux',
        'pop!_os' => 'fab fa-linux',
        'firmware' => 'fas fa-microchip',
        'routeros' => 'fas fa-microchip',
    ];
}

/** A brand icon for the operating system, where one is recognisable (Font Awesome 5 class). */
function assetOsIcon($os) {
    $os = strtolower((string) $os);
    foreach (assetOsIconMap() as $needle => $icon) {
        if (strpos($os, $needle) !== false) {
            return $icon;
        }
    }
    return 'fas fa-compact-disc';
}

/**
 * Where the warranty stands, or null when there's no date.
 *
 * Returns ['tone' => danger|warning|success, 'short' => "Expired" / "23 days left" / "Covered",
 *          'text' => "Expired 3 months ago" / "Expires in 23 days" / "Until 2028-11-08",
 *          'days' => days left (negative once expired)]
 */
function assetWarranty($warranty_expire, $soon_days = 90) {
    $warranty_expire = trim((string) $warranty_expire);
    if ($warranty_expire === '' || strpos($warranty_expire, '0000-00-00') === 0) {
        return null;
    }
    $expires = DateTime::createFromFormat('!Y-m-d', substr($warranty_expire, 0, 10));
    if (!$expires) {
        return null;
    }
    $today = new DateTime('today');
    $days = intval($today->diff($expires)->format('%r%a'));
    $date = $expires->format('Y-m-d');

    if ($days < 0) {
        return ['tone' => 'danger', 'short' => 'Expired', 'text' => 'Expired ' . timeAgo($date), 'days' => $days, 'date' => $date];
    }
    if ($days <= $soon_days) {
        $left = $days === 0 ? 'today' : ($days === 1 ? '1 day left' : "$days days left");
        return ['tone' => 'warning', 'short' => $left, 'text' => $days === 0 ? 'Expires today' : "Expires in $days day" . ($days === 1 ? '' : 's'), 'days' => $days, 'date' => $date];
    }
    return ['tone' => 'success', 'short' => 'Covered', 'text' => 'Until ' . formatDate($date), 'days' => $days, 'date' => $date];
}

/** "3 yrs 2 mos" since a date, or '' without one. For purchase / install dates. */
function assetAge($date) {
    $date = trim((string) $date);
    if ($date === '' || strpos($date, '0000-00-00') === 0) {
        return '';
    }
    $from = DateTime::createFromFormat('!Y-m-d', substr($date, 0, 10));
    if (!$from) {
        return '';
    }
    $diff = $from->diff(new DateTime('today'));
    if ($diff->invert) {
        return '';
    }
    $parts = [];
    if ($diff->y) {
        $parts[] = $diff->y . ' yr' . ($diff->y === 1 ? '' : 's');
    }
    if ($diff->m) {
        $parts[] = $diff->m . ' mo' . ($diff->m === 1 ? '' : 's');
    }
    if (!$parts) {
        return $diff->d <= 1 ? 'new' : $diff->d . ' days';
    }
    return implode(' ', $parts);
}

/**
 * The asset's links (URI, URI 2, client URI) as [label, url] pairs, skipping
 * empty ones. Raw - escapeUrl() each url before it goes in an href.
 */
function assetLinks($uri, $uri_2, $uri_client) {
    $links = [];
    foreach ([['Open', $uri], ['Open 2', $uri_2], ['Client link', $uri_client]] as [$label, $url]) {
        $url = trim((string) $url);
        if ($url !== '') {
            $links[] = [$label, $url];
        }
    }
    return $links;
}

/** A short name for a link, by what it opens: "Web", "SSH", "RDP"... The full URL goes in its title. */
function assetLinkLabel($url) {
    $scheme = strtolower((string) parse_url((string) $url, PHP_URL_SCHEME));
    $labels = ['http' => 'Web', 'https' => 'Web', 'ssh' => 'SSH', 'telnet' => 'Telnet', 'rdp' => 'RDP', 'vnc' => 'VNC',
        'ftp' => 'FTP', 'sftp' => 'SFTP', 'smb' => 'SMB'];
    return $labels[$scheme] ?? ($scheme !== '' ? strtoupper($scheme) : 'Link');
}

/** Link schemes and their icons. Also drives the asset form's link icons. */
function assetLinkIconMap() {
    return [
        'ssh' => 'fas fa-terminal',
        'telnet' => 'fas fa-terminal',
        'rdp' => 'fas fa-desktop',
        'vnc' => 'fas fa-desktop',
        'ftp' => 'fas fa-folder-open',
        'sftp' => 'fas fa-folder-open',
        'smb' => 'fas fa-folder-open',
        'http' => 'fas fa-globe',
        'https' => 'fas fa-globe',
    ];
}

/** Icon for a link by its scheme. */
function assetLinkIcon($url) {
    $scheme = strtolower((string) parse_url((string) $url, PHP_URL_SCHEME));
    return assetLinkIconMap()[$scheme] ?? 'fas fa-external-link-alt';
}

/**
 * $id if that location / contact / vendor / network / asset belongs to the
 * client, else 0. The handlers run their picks through this so a hand-edited
 * POST can't hang another client's contact or location off an asset. A vendor
 * is one the client's records use (vendorForClientSql()); $keep is the one the
 * record has already, which stays.
 */
function assetClientOwnedId($kind, $id, $client_id, $keep = 0) {
    global $mysqli;

    $tables = [
        'location' => ['locations', 'location_id', 'location_client_id'],
        'contact' => ['contacts', 'contact_id', 'contact_client_id'],
        'vendor' => ['vendors', 'vendor_id', 'vendor_client_id'],
        'network' => ['networks', 'network_id', 'network_client_id'],
        'asset' => ['assets', 'asset_id', 'asset_client_id'],
    ];
    $id = intval($id);
    $client_id = intval($client_id);
    if (!$id || !isset($tables[$kind])) {
        return 0;
    }
    // The one the record has already stays, as it is - a vendor moved to another client, say
    if ($id === intval($keep)) {
        return $id;
    }
    [$table, $id_column, $client_column] = $tables[$kind];
    // Your own company's client record uses our vendors - it has none of its own (vendorForClientSql(), functions/vendor.php)
    $client_sql = $kind === 'vendor' ? vendorForClientSql($client_id) : "$client_column = $client_id";
    $sql = mysqli_query($mysqli, "SELECT 1 FROM $table WHERE $id_column = $id AND $client_sql LIMIT 1");
    return mysqli_num_rows($sql) ? $id : 0;
}

/*
 * Quick pickers (js/quick_pick.js) for an asset's status and location - changed
 * where they show on the assets list and the asset page instead of through Edit.
 * Wrapped in quickPick() (functions/ticket_fields.php) with the asset's client as
 * the scope, since locations are per client. Who it is assigned to - as many
 * contacts as use it - is a link (contact_assets), changed with the Link picker.
 */

/** The asset fields a quick picker can change. */
const ASSET_QUICK_FIELDS = ['asset_status', 'asset_location'];

/** The asset and what its pickers show, by id - the row assetQuickHtml() draws from. */
function assetQuickRow($asset_id) {
    global $mysqli;
    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_id, asset_name, asset_status, asset_client_id,
            asset_location_id, location_name, location_archived_at
        FROM assets
        LEFT JOIN locations ON location_id = asset_location_id
        WHERE asset_id = " . intval($asset_id))) ?: null;
}

/**
 * What a picker shows for the value it holds now. $style is 'list' (a pill,
 * on the assets list and in the asset page header) or 'detail' (a line in the
 * asset page's Where & who card and its quick look - a location there is a link
 * to it, its Change apart from it). $row is raw, as assetQuickRow() returns it.
 */
function assetQuickHtml($field, $row, $style = 'list') {
    $client_id = intval($row['asset_client_id'] ?? 0);
    $pill = 'badge rounded-pill fw-normal d-inline-flex align-items-center gap-1 itflow-asset-pill';
    $empty = "$pill itflow-asset-pill-empty";

    if ($field === 'asset_status') {
        return assetStatusPill($row['asset_status'] ?? '') ?: "<span class=\"$empty\">No status</span>";
    }

    if ($field === 'asset_location') {
        if (!intval($row['asset_location_id'] ?? 0) || (string) ($row['location_name'] ?? '') === '') {
            return $style === 'detail'
                ? '<span class="text-body-secondary">No location</span>'
                : "<span class=\"$empty\"><i class=\"fas fa-map-marker-alt\"></i>No location</span>";
        }
        $archived = !empty($row['location_archived_at']);
        $name = '<span class="text-truncate' . ($archived ? ' text-decoration-line-through' : '') . '"' . ($archived ? ' title="Archived location"' : '') . '>' . escapeHtml($row['location_name']) . '</span>';
        return $style === 'detail'
            ? '<a class="d-inline-flex mw-100' . ($archived ? ' text-danger' : '') . '" href="location.php?client_id=' . $client_id . '&amp;location_id=' . intval($row['asset_location_id']) . "\">$name</a>"
            : "<span class=\"$pill " . ($archived ? 'text-danger-emphasis bg-danger-subtle' : 'text-body-emphasis bg-body-secondary') . "\"><i class=\"fas fa-map-marker-alt text-body-secondary\"></i>$name</span>";
    }

    return '';
}

/**
 * The contacts each asset is assigned to, for a page of assets at once: [asset_id => [contact
 * rows]] - id, name, title, photo, client, email and phones - by name. Archived contacts are left
 * out, as linked records are everywhere (linkedRecords()).
 */
function assetContacts(array $asset_ids) {
    global $mysqli;
    $asset_ids = array_values(array_unique(array_filter(array_map('intval', $asset_ids))));
    $contacts = array_fill_keys($asset_ids, []);
    if (!$asset_ids) {
        return $contacts;
    }
    $sql = mysqli_query($mysqli, "SELECT l.asset_id, contacts.contact_id, contact_name, contact_title, contact_photo, contact_client_id, contact_email,
            contact_phone, contact_phone_country_code, contact_extension, contact_mobile, contact_mobile_country_code
        FROM contact_assets l
        JOIN contacts ON contacts.contact_id = l.contact_id AND contact_archived_at IS NULL
        WHERE l.asset_id IN (" . implode(',', $asset_ids) . ")
        ORDER BY contact_name ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $contacts[intval($row['asset_id'])][] = $row;
    }
    return $contacts;
}

/** SQL: the names of the contacts an asset is assigned to - "Dana Prescott, Owen Castellano" - or NULL, as a column. */
function assetContactNamesSql($asset_column = 'assets.asset_id') {
    return "(SELECT GROUP_CONCAT(c.contact_name ORDER BY c.contact_name SEPARATOR ', ') FROM contact_assets ca
        JOIN contacts c ON c.contact_id = ca.contact_id AND c.contact_archived_at IS NULL WHERE ca.asset_id = $asset_column)";
}

/** SQL: an asset is one of this contact's - assigned to them, alone or with others. */
function assetsOfContactSql($contact_id, $asset_column = 'asset_id') {
    return "$asset_column IN (SELECT asset_id FROM contact_assets WHERE contact_id = " . intval($contact_id) . ")";
}

/**
 * Who an asset is assigned to (assetContacts() rows), with the Link picker to change it for an
 * agent who may. $style 'list' (the assets list): the first two and how many more; 'detail' (the
 * asset page and quick look): each one, and on the page how to reach them.
 */
function assetContactsHtml($asset_id, $client_id, array $contacts, $style = 'list', $can_edit = false, $page = false) {
    $html = '';
    $shown = $style === 'list' ? array_slice($contacts, 0, 2) : $contacts;
    foreach ($shown as $contact) {
        $link = contactLink($client_id, $contact['contact_id'], $contact['contact_name'], $contact['contact_photo'], ['page' => $page]);
        $html .= '<div class="min-w-0">' . $link . ($page ? assetContactDetails($contact) : '') . '</div>';
    }
    if (count($contacts) > count($shown)) {
        $html .= '<div class="small text-body-secondary">+' . (count($contacts) - count($shown)) . ' more</div>';
    }
    if (!$contacts) {
        $html .= '<div class="text-body-secondary' . ($style === 'list' ? ' small' : '') . '">Nobody</div>';
    }
    $html = '<div class="d-flex flex-column row-gap-1 min-w-0">' . $html . '</div>';
    if (!$can_edit) {
        return $html;
    }
    // On the list the picker sits beside the names; on the page and quick look it is a line under them
    return $style === 'list'
        ? '<div class="d-flex align-items-start gap-2 min-w-0">' . $html . linkPickerButton('asset', $asset_id, 'contact', '', 'small text-body-secondary', 'fas fa-user-edit', 'Change who it is assigned to') . '</div>'
        : '<div class="d-flex flex-column row-gap-1 min-w-0">' . $html . linkPickerButton('asset', $asset_id, 'contact', $contacts ? 'Change' : 'Assign', 'small text-body-secondary', 'fas fa-user-edit me-1', 'Change who it is assigned to') . '</div>';
}

/** Under a contact an asset is assigned to, on the asset page: how to reach them. A contacts row, raw. */
function assetContactDetails($contact) {
    $email = escapeHtml($contact['contact_email'] ?? '');
    $phone = escapeHtml(formatPhoneNumber($contact['contact_phone'] ?? '', $contact['contact_phone_country_code'] ?? ''));
    $extension = escapeHtml($contact['contact_extension'] ?? '');
    $mobile = escapeHtml(formatPhoneNumber($contact['contact_mobile'] ?? '', $contact['contact_mobile_country_code'] ?? ''));

    $html = '';
    if ($email) {
        $html .= "<div class=\"small text-truncate\"><a href=\"mailto:$email\">$email</a><button type=\"button\" class=\"itflow-copy clipboardjs\" title=\"Copy email\" data-clipboard-text=\"$email\"><i class=\"far fa-copy\"></i></button></div>";
    }
    if ($phone) {
        $html .= "<div class=\"small\"><i class=\"fas fa-fw fa-phone text-secondary me-1\"></i>$phone" . ($extension ? " x$extension" : '') . '</div>';
    }
    if ($mobile) {
        $html .= "<div class=\"small\"><i class=\"fas fa-fw fa-mobile-alt text-secondary me-1\"></i>$mobile</div>";
    }
    return $html;
}

/**
 * The choices a picker offers, in js/quick_pick.js's option shape. Locations
 * and contacts are the client's own (null if the agent can't reach that client).
 */
function assetQuickOptions($field, $client_id) {
    global $mysqli;
    $client_id = intval($client_id);

    if ($field === 'asset_status') {
        $options = [['value' => '', 'label' => 'No status', 'icon' => 'fas fa-minus', 'none' => true]];
        $sql = mysqli_query($mysqli, "SELECT category_name, category_color FROM categories
            WHERE category_type = 'asset_status' AND category_archived_at IS NULL
            ORDER BY category_order ASC, category_name ASC");
        while ($row = mysqli_fetch_assoc($sql)) {
            $options[] = ['value' => $row['category_name'], 'label' => $row['category_name'], 'color' => assetStatusColor($row['category_name'], $row['category_color'])];
        }
        return $options;
    }

    if (!$client_id || !hasClientAccess($client_id)) {
        return null;
    }

    if ($field === 'asset_location') {
        $options = [['value' => '0', 'label' => 'No location', 'icon' => 'fas fa-ban', 'none' => true]];
        $sql = mysqli_query($mysqli, "SELECT location_id, location_name, location_primary, location_city, location_state FROM locations
            WHERE location_client_id = $client_id AND location_archived_at IS NULL
            ORDER BY location_primary DESC, location_name ASC");
        while ($row = mysqli_fetch_assoc($sql)) {
            $place = implode(', ', array_filter([trim((string) $row['location_city']), trim((string) $row['location_state'])]));
            $description = implode(' · ', array_filter([intval($row['location_primary']) ? 'Primary' : '', $place]));
            $options[] = ['value' => (string) intval($row['location_id']), 'label' => $row['location_name'], 'icon' => 'fas fa-map-marker-alt', 'description' => $description];
        }
        return $options;
    }

    return null;
}

/**
 * Change one field on one asset, as Edit Asset would - audit log and asset
 * history included. The caller checks the agent may edit assets of its
 * client. Returns [ok, plain-text message].
 */
function assetQuickSet($asset_id, $field, $value) {
    global $mysqli, $session_name;

    $asset_id = intval($asset_id);
    $row = assetQuickRow($asset_id);
    if (!$row) {
        return [false, 'That asset no longer exists.'];
    }
    $client_id = intval($row['asset_client_id']);
    $asset_name = escapeSql($row['asset_name']);
    $value = trim((string) $value);

    if ($field === 'asset_status') {
        if ($value !== '' && !isset(assetStatusColors()[$value])) {
            return [false, 'Pick one of the asset statuses.'];
        }
        if ($value === (string) $row['asset_status']) {
            return [true, ''];
        }
        $status = escapeSql($value);
        mysqli_query($mysqli, "UPDATE assets SET asset_status = '$status' WHERE asset_id = $asset_id");
        $what = $value === '' ? "cleared the status on $asset_name" : "set status to $status on $asset_name";
        $message = $value === '' ? 'Status cleared' : "Status set to $value";

    } elseif ($field === 'asset_location') {
        $location_id = assetClientOwnedId('location', $value, $client_id);
        if (intval($value) && !$location_id) {
            return [false, 'That location is not one of this client\'s.'];
        }
        if ($location_id === intval($row['asset_location_id'])) {
            return [true, ''];
        }
        $location_name = $location_id ? (string) mysqli_fetch_row(mysqli_query($mysqli, "SELECT location_name FROM locations WHERE location_id = $location_id"))[0] : '';
        $status = escapeSql($row['asset_status']);
        mysqli_query($mysqli, "UPDATE assets SET asset_location_id = $location_id WHERE asset_id = $asset_id");
        $what = $location_id ? "assigned asset $asset_name to location " . escapeSql($location_name) : "removed asset $asset_name from its location";
        $message = $location_id ? "Moved to $location_name" : 'Location removed';

    } else {
        return [false, 'Unknown field.'];
    }

    logAudit("Asset", "Edit", "$session_name $what", $client_id, $asset_id);
    mysqli_query($mysqli, "INSERT INTO asset_history SET asset_history_status = '$status', asset_history_description = '$session_name $what', asset_history_asset_id = $asset_id");

    return [true, $message];
}

/** What quick_pick.js redraws after a change: the value in both looks. */
function assetQuickRecord($asset_id, $field) {
    $row = assetQuickRow($asset_id);
    $current = [
        'asset_status' => (string) $row['asset_status'],
        'asset_location' => (string) intval($row['asset_location_id']),
    ][$field];
    return ['current' => $current, 'html' => ['list' => assetQuickHtml($field, $row, 'list'), 'detail' => assetQuickHtml($field, $row, 'detail')]];
}

/**
 * An asset's details as plain text, a "Label: value" line each, for pasting
 * into a vendor's support case or an email: what it is, its serial, OS,
 * details, address on the network, warranty and dates, and where it is down
 * to the rack. Only what is filled in. Raw text - escape it to put it in a page.
 */
function assetDetailsText($asset_id) {
    global $mysqli;
    $asset_id = intval($asset_id);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_name, asset_type, asset_description, asset_make, asset_model, asset_serial, asset_os,
            asset_purchase_date, asset_purchase_reference, asset_warranty_expire, asset_install_date, asset_physical_location, asset_client_id,
            client_name, location_name, location_address, location_city, location_state, location_zip, location_country,
            " . assetContactNamesSql() . " AS contact_name, vendor_name, interface_ip, interface_ipv6, interface_mac
        FROM assets
        LEFT JOIN clients ON client_id = asset_client_id
        LEFT JOIN locations ON location_id = asset_location_id AND location_client_id = asset_client_id
        LEFT JOIN vendors ON vendor_id = asset_vendor_id
        LEFT JOIN asset_interfaces ON interface_asset_id = asset_id AND interface_primary = 1
        WHERE asset_id = $asset_id
        LIMIT 1"));
    if (!$row) {
        return '';
    }

    $lines = [];
    $add = function ($label, $value) use (&$lines) {
        $value = trim(preg_replace('/\s+/', ' ', (string) $value));
        if ($value !== '' && strpos($value, '0000-00-00') !== 0) {
            $lines[] = "$label: $value";
        }
    };

    $lines[] = trim($row['asset_name']) . (trim($row['asset_type']) !== '' ? ' (' . trim($row['asset_type']) . ')' : '');
    $add('Description', $row['asset_description']);
    $add('Make / model', $row['asset_make'] . ' ' . $row['asset_model']);
    $add('Serial', $row['asset_serial']);
    $add(assetTypeOsLabel($row['asset_type']), $row['asset_os']);
    foreach (assetSpecRows($row['asset_type'], assetSpecs($asset_id), intval($row['asset_client_id'])) as $spec_row) {
        $add($spec_row['label'], $spec_row['text']);
    }
    $add('IP', $row['interface_ip']);
    $add('IPv6', $row['interface_ipv6']);
    $add('MAC', $row['interface_mac']);
    $warranty = assetWarranty($row['asset_warranty_expire']);
    if ($warranty) {
        $add('Warranty', ($warranty['days'] < 0 ? 'expired ' : 'until ') . $warranty['date']);
    }
    $add('Purchased', $row['asset_purchase_date']);
    $add('Order ref', $row['asset_purchase_reference']);
    $add('Installed', $row['asset_install_date']);
    $add('Vendor', $row['vendor_name']);
    $add('Client', $row['client_name']);
    $add('Site', implode(', ', array_filter(array_map('trim', [
        $row['location_name'], $row['location_address'], $row['location_city'],
        trim($row['location_state'] . ' ' . $row['location_zip']), $row['location_country'],
    ]))));
    $add('In the building', $row['asset_physical_location']);
    $rack = rackPositionForAsset($asset_id);
    if ($rack) {
        $add('Rack', $rack['rack_name'] . ', ' . html_entity_decode(rackPositionLabel($rack['unit_start_number'], $rack['unit_end_number'])) . ' (' . $rack['unit_face'] . ')' . rackSlotText($rack['holder_name'], $rack['unit_position']));
    }
    $add('Used by', $row['contact_name']);

    return implode("\n", $lines);
}
