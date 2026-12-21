<?php

/*
 * Vendors - who a client (or we) buy from and call for support.
 *
 * A vendor with a client is that client's: their ISP, phone provider, copier
 * company, line-of-business software maker. A tech calls them on the client's
 * behalf, so the vendor is built around making that call (support line, hours,
 * SLA, the account number and PIN they will ask for), the cases open with them
 * (tickets with their own reference), and what came from them - licenses,
 * assets, domains, services and the portal logins.
 *
 * A vendor with no client is one of ours - a distributor, the colo, the
 * accountant - what expenses and recurring expenses are booked against. Ours
 * take the Vendors permission (module_vendor, database 4.4.6) to see, change
 * and delete - a role can keep technicians out of our suppliers' numbers,
 * accounts and contacts. A client's are the client module's.
 *
 * Your own company's client record (clientIsOwn()) has no vendors of its own:
 * one added there is one of ours, and those on it are moved to ours - no client,
 * merged into the same one of ours when there is one (vendorMerge()) - when it is
 * picked, or a client is merged into it (vendorsMoveToOurs()). One list,
 * on the main menu's Vendors and on that record; vendorOursSql() still counts one
 * left on it as ours. Its assets, licenses, tickets, credentials, documents, files
 * and services use ours (vendorForClientSql()), and one of ours shows what that
 * record has from it on its page.
 */

/**
 * What can point at a vendor, by a column on its own table. 'module' is the
 * permission it takes to see them. Domains point at a vendor in four roles.
 */
const VENDOR_USES = [
    'ticket' => ['table' => 'tickets', 'id' => 'ticket_id', 'columns' => ['ticket_vendor_id'], 'client' => 'ticket_client_id', 'archived' => 'ticket_archived_at', 'module' => 'module_support', 'label' => 'case', 'plural' => 'Cases', 'icon' => 'fa-life-ring'],
    'software' => ['table' => 'software', 'id' => 'software_id', 'columns' => ['software_vendor_id'], 'client' => 'software_client_id', 'archived' => 'software_archived_at', 'module' => 'module_support', 'label' => 'license', 'plural' => 'Licenses', 'icon' => 'fa-cube'],
    'asset' => ['table' => 'assets', 'id' => 'asset_id', 'columns' => ['asset_vendor_id'], 'client' => 'asset_client_id', 'archived' => 'asset_archived_at', 'module' => 'module_support', 'label' => 'asset', 'plural' => 'Assets', 'icon' => 'fa-desktop'],
    'domain' => ['table' => 'domains', 'id' => 'domain_id', 'columns' => ['domain_registrar', 'domain_webhost', 'domain_dnshost', 'domain_mailhost'], 'client' => 'domain_client_id', 'archived' => 'domain_archived_at', 'module' => 'module_support', 'label' => 'domain', 'plural' => 'Domains', 'icon' => 'fa-globe'],
];

/** What each domain column makes the vendor - shown beside the domain. */
const VENDOR_DOMAIN_ROLES = ['domain_registrar' => 'Registrar', 'domain_webhost' => 'Web host', 'domain_dnshost' => 'DNS', 'domain_mailhost' => 'Mail'];

/**
 * Whether the database has the Vendors permission yet (4.4.6). Before it, our
 * vendors are anyone's to see and the financial module's to change, as they
 * were - an install between the new code and its database update keeps working.
 */
function vendorPermissionReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.4.6', '>=');
    }
    return $ready;
}

/** The module a vendor belongs to - a client's are the client module's, ours the Vendors permission's. */
function vendorModule($client_id) {
    return vendorClientId($client_id) ? 'module_client' : (vendorPermissionReady() ? 'module_vendor' : 'module_financial');
}

/** The client a vendor for $client_id is saved under, and whose rights it takes - none (one of ours) for your own company. */
function vendorClientId($client_id) {
    return clientIsOwn($client_id) ? 0 : intval($client_id);
}

/** SQL saying a vendor is one of ours - no client, or your own company's client record. */
function vendorOursSql($column = 'vendor_client_id') {
    $own = ownClientId();
    return $own ? "$column IN (0, $own)" : "$column = 0";
}

/** SQL for the vendors a client's records use - the client's own, or ours for your own company's client record, which has none of its own, and with no client. */
function vendorForClientSql($client_id, $column = 'vendor_client_id') {
    $client_id = intval($client_id);
    return !$client_id || clientIsOwn($client_id) ? vendorOursSql($column) : "$column = $client_id";
}

/**
 * A client's current vendors with the name of one of ours, for when they are made ours (vendorsMoveToOurs()) -
 * [client id => ['merge' => [their vendor id => [our vendor id, name]], 'twice' => [names]]]. 'merge' is the same vendor
 * there twice, so it goes into ours; 'twice' has another account number than ours - another account - and stays beside it.
 * $client_ids: only these clients.
 */
function vendorsNamedAsOurs(array $client_ids = []) {
    global $mysqli;
    $ids = array_values(array_filter(array_map('intval', $client_ids)));
    $named = [];
    $sql = mysqli_query($mysqli, "SELECT theirs.vendor_id, theirs.vendor_client_id, theirs.vendor_name, ours.vendor_id,
            theirs.vendor_account_number <> '' AND ours.vendor_account_number <> '' AND theirs.vendor_account_number <> ours.vendor_account_number AS other_account
        FROM vendors theirs
        JOIN vendors ours ON ours.vendor_client_id = 0 AND ours.vendor_archived_at IS NULL AND ours.vendor_name = theirs.vendor_name
        WHERE theirs.vendor_archived_at IS NULL AND theirs.vendor_client_id " . ($ids ? 'IN (' . implode(',', $ids) . ')' : '> 0') . "
        ORDER BY theirs.vendor_name ASC, theirs.vendor_id ASC, ours.vendor_id ASC");
    while ($row = mysqli_fetch_row($sql)) {
        $client_id = intval($row[1]);
        $name = html_entity_decode((string) $row[2], ENT_QUOTES, 'UTF-8');
        $named += [$client_id => ['merge' => [], 'twice' => []]];
        if (!intval($row[4])) {
            $named[$client_id]['merge'] += [intval($row[0]) => [intval($row[3]), $name]];
            unset($named[$client_id]['twice'][intval($row[0])]);
        } elseif (!isset($named[$client_id]['merge'][intval($row[0])])) {
            $named[$client_id]['twice'][intval($row[0])] = $name;
        }
    }
    return $named;
}

/** Names as they read in a sentence - "Apple, Google and HP", or the first three and how many more. */
function vendorNamesText(array $names) {
    $names = array_values($names);
    $more = count($names) - 3;
    $shown = array_slice($names, 0, 3);
    if ($more > 0) {
        $shown[] = "$more more";
    }
    return count($shown) > 1 ? implode(', ', array_slice($shown, 0, -1)) . ' and ' . end($shown) : (string) ($shown[0] ?? '');
}

/**
 * What moving a client's vendors to ours does with those we have already (one of vendorsNamedAsOurs()), in words - before
 * the move, "Comcast is already one of yours, so it is merged into that one"; $after it, "Comcast was already one of yours,
 * so it was merged into that one". '' with none.
 */
function vendorsSameText(array $same, $after = false) {
    $merge = array_unique(array_column($same['merge'] ?? [], 1));
    $twice = array_unique($same['twice'] ?? []);
    $says = [];
    if ($merge) {
        $says[] = vendorNamesText($merge) . (count($merge) === 1
            ? ($after ? ' was already one of yours, so it was merged into that one' : ' is already one of yours, so it is merged into that one')
            : ($after ? ' were already yours, so each was merged into the one you had' : ' are already yours, so each is merged into the one you have'));
    }
    if ($twice) {
        $says[] = vendorNamesText($twice) . (count($twice) === 1 ? ' has' : ' have') . ' another account number than yours, so ' . (count($twice) === 1 ? 'it' : 'each') . ($after ? ' was' : ' is') . ' kept separate';
    }
    return implode('; ', $says);
}

/**
 * A client's vendors made ours - no client - as your own company's client record has none of its own. One we have already is
 * merged into ours (vendorMerge()), not there twice. How many; $same - those we had (vendorsNamedAsOurs()).
 */
function vendorsMoveToOurs($client_id, &$same = null) {
    global $mysqli;
    $client_id = intval($client_id);
    $same = [];
    if (!$client_id) {
        return 0;
    }
    $same = vendorsNamedAsOurs([$client_id])[$client_id] ?? [];
    foreach ($same['merge'] ?? [] as $from_id => [$into_id]) {
        vendorMerge($from_id, $into_id);
    }
    mysqli_query($mysqli, "UPDATE vendors SET vendor_client_id = 0 WHERE vendor_client_id = $client_id");
    return max(0, mysqli_affected_rows($mysqli));
}

/** SQL saying a vendor is a client's - not one of ours. */
function vendorClientsSql($column = 'vendor_client_id') {
    return "$column > 0" . clientNotOwnSql($column);
}

/**
 * May this agent do this to a vendor of this client? 1 is to see it, 2 to
 * change it, 3 to delete it. Ours take the Vendors permission; before the
 * database has it, anyone may look one up, as they always could.
 */
function vendorCan($client_id, $level) {
    $client_id = vendorClientId($client_id);
    if (!$client_id && $level <= 1 && !vendorPermissionReady()) {
        return true;
    }
    return lookupUserPermission(vendorModule($client_id)) >= $level && (!$client_id || hasClientAccess($client_id));
}

/** Stop here unless this agent may do this to a vendor of this client. */
function vendorEnforce($client_id, $level) {
    $client_id = vendorClientId($client_id);
    if ($client_id) {
        enforceUserPermission('module_client', $level);
        enforceClientAccess($client_id);
    } elseif (vendorPermissionReady()) {
        enforceUserPermission('module_vendor', $level);
    } elseif ($level >= 2) {
        enforceUserPermission('module_financial', $level);
    }
}

/**
 * May this agent open this vendor - its page or quick look - from wherever it's
 * mentioned? A client's, on that client's records, yes; one of ours only with
 * the Vendors permission. Where it can't, the vendor's name shows without a link.
 */
function vendorCanOpen($vendor_id) {
    return vendorCan(0, 1) || !vendorIsOurs($vendor_id);
}

/** Is this one of our own vendors (vendorOursSql())? Looked up once a page. */
function vendorIsOurs($vendor_id) {
    global $mysqli;
    static $ours = null;
    if ($ours === null) {
        $ours = array_flip(array_map('intval', array_column(mysqli_fetch_all(mysqli_query($mysqli, "SELECT vendor_id FROM vendors WHERE " . vendorOursSql())), 0)));
    }
    return isset($ours[intval($vendor_id)]);
}

/** Up to two letters for a vendor's tile - "Keystone Business Fiber" is KB, "Netgate" is NE. */
function vendorInitials($name) {
    $name = trim(html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8'));
    $words = array_values(array_filter(preg_split('/[\s\-\/&,.]+/u', $name, -1, PREG_SPLIT_NO_EMPTY), function ($word) {
        return !in_array(mb_strtolower($word), ['the', 'and', 'of', 'inc', 'llc', 'ltd'], true) && preg_match('/^[\p{L}\p{N}]/u', $word);
    }));
    if (!$words) {
        return $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1));
    }
    if (count($words) === 1) {
        return mb_strtoupper(mb_substr($words[0], 0, 2));
    }
    return mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
}

/** A vendor's colour, by name - so a vendor many clients use is the same colour for all of them. */
function vendorTone($name) {
    $tones = ['primary', 'success', 'info', 'warning', 'secondary'];
    $key = mb_strtolower(trim(html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8')));
    return $tones[crc32($key) % count($tones)];
}

/** The vendor's initials on its colour, in the same rounded square as the asset and license tiles. $size 'xs' | 'sm' | '' | 'lg'. */
function vendorTile($name, $size = '') {
    $size_class = in_array($size, ['xs', 'sm', 'lg'], true) ? " itflow-asset-icon-$size itflow-vendor-tile-$size" : '';
    $tone = vendorTone($name);
    return '<span class="itflow-asset-icon itflow-vendor-tile' . $size_class . ' bg-' . $tone . '-subtle text-' . $tone . '-emphasis" aria-hidden="true">' . escapeHtml(vendorInitials($name)) . '</span>';
}

/** A vendor in a picker - its tile, and a quieter line under it. */
function selectOptionVendor($name, $description = '') {
    return selectOptionData(['initials' => vendorInitials($name), 'tone' => vendorTone($name), 'soft' => '1', 'description' => $description]);
}

/**
 * A row with a vendor in it - a client's network, license, ticket or service -
 * with that vendor's call details taken out when it is one of ours and the
 * Vendors permission keeps this agent out (vendorCanOpen()): its number,
 * account, PIN, email, website, hours and contacts. Its name stays.
 */
function vendorRedact(array $row, $vendor_id) {
    if (!intval($vendor_id) || vendorCanOpen($vendor_id)) {
        return $row;
    }
    foreach (['vendor_phone', 'vendor_phone_country_code', 'vendor_extension', 'vendor_account_number', 'vendor_code', 'vendor_email', 'vendor_website',
        'vendor_hours', 'vendor_sla', 'vendor_contact_name', 'vendor_contact_email', 'vendor_contact_phone', 'vendor_contact_phone_country_code',
        'vendor_contact_extension', 'vendor_contact_mobile', 'vendor_contact_mobile_country_code'] as $key) {
        if (array_key_exists($key, $row)) {
            $row[$key] = '';
        }
    }
    return $row;
}

/**
 * A vendor's name linking to its page - or just its name for an agent who
 * can't open it (vendorCanOpen()). Name raw; $base goes before vendor.php.
 */
function vendorNameHtml($vendor_id, $name, $class = '', $base = '') {
    $vendor_id = intval($vendor_id);
    $label = escapeHtml(html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8'));
    $class = $class !== '' ? ' class="' . $class . '"' : '';
    return vendorCanOpen($vendor_id) ? "<a$class href=\"{$base}vendor.php?vendor_id=$vendor_id\">$label</a>" : "<span$class>$label</span>";
}

/**
 * A vendor wherever a page mentions one: its tile, then its name, opening
 * its quick look - or its page with 'page' => true (then 'client_id' too).
 * 'archived' strikes the name through; 'class' goes on the link.
 * Takes the name raw or already escaped.
 */
function vendorLink($vendor_id, $name, $options = []) {
    $vendor_id = intval($vendor_id);
    $name = html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8');
    $label = escapeHtml($name !== '' ? $name : 'Unnamed vendor');
    $archived = !empty($options['archived']);
    $class = trim('text-truncate ' . ($options['class'] ?? '') . ($archived ? ' text-decoration-line-through text-body-secondary' : ''));
    $title = $archived ? ' title="Archived vendor"' : '';
    if (!vendorCanOpen($vendor_id)) {
        // One of ours, to an agent the Vendors permission keeps out - its name, nothing to open
        return '<span class="itflow-contact-ref">' . vendorTile($name, 'xs') . "<span class=\"$class\"$title>$label</span></span>";
    }
    if (!empty($options['page'])) {
        // One of ours opens as ours - its page with a client's id turned it away
        $client_id = vendorIsOurs($vendor_id) ? 0 : intval($options['client_id'] ?? 0);
        $href = 'vendor.php?' . ($client_id ? "client_id=$client_id&amp;" : '') . "vendor_id=$vendor_id";
        $link = "<a class=\"$class\" href=\"$href\"$title>$label</a>";
    } else {
        $link = "<a class=\"ajax-modal $class\" href=\"#\" data-modal-size=\"lg\" data-modal-url=\"modals/vendor/vendor.php?id=$vendor_id\"$title>$label</a>";
    }
    return '<span class="itflow-contact-ref">' . vendorTile($name, 'xs') . $link . '</span>';
}

/** The vendor's website as a link - with https:// when it was saved without a scheme. Raw in, raw out; '' without one. */
function vendorWebsiteUrl($website) {
    $website = trim(html_entity_decode((string) $website, ENT_QUOTES, 'UTF-8'));
    if ($website === '') {
        return '';
    }
    // Only a web address is a link - one saved with any other scheme isn't
    if (preg_match('#^([a-z][a-z0-9+.-]*)://#i', $website, $scheme)) {
        return in_array(strtolower($scheme[1]), ['http', 'https'], true) ? $website : '';
    }
    return "https://$website";
}

/** The website without its scheme or a trailing slash - how it reads on a page. Raw in, raw out. */
function vendorWebsiteLabel($website) {
    $website = trim(html_entity_decode((string) $website, ENT_QUOTES, 'UTF-8'));
    return rtrim(preg_replace('#^https?://#i', '', $website), '/');
}

/** The support line to dial, with the country code - for a Call button. '' without one. */
function vendorDialNumber($phone, $country_code) {
    return phoneDialNumber($phone, $country_code);
}

/**
 * A PIN or code as dots, with an eye to show it - so it is not read off a shared
 * screen. No copy button: a PIN is read out on a call, not pasted. '' when there
 * is none. Takes the value raw or already escaped.
 */
function vendorSecretHtml($value, $what = 'PIN') {
    $value = escapeHtml(trim(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8')));
    if ($value === '') {
        return '';
    }
    return '<span class="itflow-secret"><span class="itflow-secret-mask" aria-hidden="true">&bull;&bull;&bull;&bull;&bull;&bull;</span><span class="itflow-secret-value">' . $value . '</span>'
        . '<button type="button" class="itflow-secret-toggle" title="Show" aria-label="Show ' . $what . '" aria-pressed="false"><i class="fas fa-eye"></i></button></span>';
}

/** One vendor by id with its client and template names - raw, or null. */
function vendorRow($vendor_id) {
    global $mysqli;
    $vendor_id = intval($vendor_id);
    if (!$vendor_id) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT vendors.*, client_name, vendor_template_name
        FROM vendors
        LEFT JOIN clients ON client_id = vendor_client_id
        LEFT JOIN vendor_templates ON vendor_templates.vendor_template_id = vendors.vendor_template_id
        WHERE vendor_id = $vendor_id
        LIMIT 1"));
    return $row ?: null;
}

/*
 * The people at a vendor (vendor_contacts, database 4.6.4) - the account
 * manager, the support engineer who knows the client's setup, billing - each
 * with a title, phone and extension, mobile and email. One is the vendor's
 * main contact (vendor_contact_primary): the first one added, until another
 * is made it. Purchase orders go to them, and lists show them.
 */

/** A vendor's people - the main contact first, then by name. Raw rows. */
function vendorContacts($vendor_id) {
    global $mysqli;
    $vendor_id = intval($vendor_id);
    return mysqli_fetch_all(mysqli_query($mysqli, "SELECT * FROM vendor_contacts WHERE vendor_contact_vendor_id = $vendor_id
        ORDER BY vendor_contact_primary DESC, vendor_contact_name ASC"), MYSQLI_ASSOC);
}

/** One person at a vendor by id - raw, or null. */
function vendorContactRow($vendor_contact_id) {
    global $mysqli;
    $vendor_contact_id = intval($vendor_contact_id);
    $row = $vendor_contact_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM vendor_contacts WHERE vendor_contact_id = $vendor_contact_id LIMIT 1")) : null;
    return $row ?: null;
}

/**
 * A contact at a vendor (a vendorContacts() row) as it reads on the vendor's
 * page and quick look - their name with a star when they are the main
 * contact, their title, then each way to reach them.
 */
function vendorContactHtml(array $row) {
    $email = escapeHtml($row['vendor_contact_email']);
    $lines = [];
    if ($row['vendor_contact_phone']) {
        $lines[] = '<i class="fas fa-fw fa-phone text-body-secondary me-1 flex-shrink-0"></i><span>' . contactPhoneLink($row['vendor_contact_phone'], $row['vendor_contact_phone_country_code'], $row['vendor_contact_extension']) . '</span>';
    }
    if ($row['vendor_contact_mobile']) {
        $lines[] = '<i class="fas fa-fw fa-mobile-alt text-body-secondary me-1 flex-shrink-0"></i><span>' . contactPhoneLink($row['vendor_contact_mobile'], $row['vendor_contact_mobile_country_code']) . '</span>';
    }
    if ($email !== '') {
        $lines[] = '<i class="fas fa-fw fa-envelope text-body-secondary me-1 flex-shrink-0"></i><a class="text-truncate" href="mailto:' . $email . '" title="' . $email . '">' . $email . '</a>'
            . '<button type="button" class="itflow-copy clipboardjs flex-shrink-0" title="Copy email" data-clipboard-text="' . $email . '"><i class="far fa-copy"></i></button>';
    }
    return '<div class="fw-semibold text-truncate">' . escapeHtml($row['vendor_contact_name'])
        . (intval($row['vendor_contact_primary']) ? '<i class="fas fa-star text-warning small ms-1" title="Main contact"></i>' : '') . '</div>'
        . ($row['vendor_contact_title'] ? '<div class="small text-body-secondary text-truncate">' . escapeHtml($row['vendor_contact_title']) . '</div>' : '')
        . implode('', array_map(function ($line) {
            return '<div class="d-flex align-items-baseline min-w-0">' . $line . '</div>';
        }, $lines));
}

/** SQL: the join that adds a vendor's main contact - its vendor_contact_* columns - to a query with vendors in it. */
function vendorMainContactJoin($vendor_column = 'vendors.vendor_id') {
    return "LEFT JOIN vendor_contacts ON vendor_contact_vendor_id = $vendor_column AND vendor_contact_primary = 1";
}

/**
 * The fields a person's window posts - name, title, phone and mobile with
 * their country codes (digits), extension and email - as a SQL SET list. Null
 * without a name.
 */
function vendorContactFormSet($post) {
    $text = function ($field) use ($post) {
        return "'" . escapeSql(mb_substr(trim(is_scalar($post[$field] ?? null) ? (string) $post[$field] : ''), 0, 200)) . "'";
    };
    $digits = function ($field, $length = 200) use ($post) {
        return "'" . substr(preg_replace('/[^0-9]/', '', is_scalar($post[$field] ?? null) ? (string) $post[$field] : ''), 0, $length) . "'";
    };
    if (trim(is_scalar($post['name'] ?? null) ? (string) $post['name'] : '') === '') {
        return null;
    }
    $set = [];
    foreach ([
        'vendor_contact_name' => $text('name'),
        'vendor_contact_title' => $text('title'),
        'vendor_contact_phone_country_code' => $digits('phone_country_code', 10),
        'vendor_contact_phone' => $digits('phone'),
        'vendor_contact_extension' => $digits('extension'),
        'vendor_contact_mobile_country_code' => $digits('mobile_country_code', 10),
        'vendor_contact_mobile' => $digits('mobile'),
        'vendor_contact_email' => $text('email'),
    ] as $column => $value) {
        $set[] = "$column = $value";
    }
    return implode(', ', $set);
}

/** Add a person to a vendor (vendorContactFormSet() fields) - the first one is its main contact. Their id, or 0 without a name. */
function vendorContactAdd($vendor_id, $post) {
    global $mysqli;
    $vendor_id = intval($vendor_id);
    $set = vendorContactFormSet($post);
    if ($set === null || !$vendor_id) {
        return 0;
    }
    $first = !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM vendor_contacts WHERE vendor_contact_vendor_id = $vendor_id LIMIT 1"));
    mysqli_query($mysqli, "INSERT INTO vendor_contacts SET $set, vendor_contact_primary = " . ($first ? 1 : 0) . ", vendor_contact_vendor_id = $vendor_id");
    return intval(mysqli_insert_id($mysqli));
}

/** Make this person their vendor's main contact - and nobody else. */
function vendorContactMakeMain($vendor_contact_id) {
    global $mysqli;
    $row = vendorContactRow($vendor_contact_id);
    if ($row) {
        mysqli_query($mysqli, "UPDATE vendor_contacts SET vendor_contact_primary = (vendor_contact_id = " . intval($row['vendor_contact_id']) . ")
            WHERE vendor_contact_vendor_id = " . intval($row['vendor_contact_vendor_id']));
    }
}

/** After one goes: a vendor with people still has a main contact - the earliest added. */
function vendorContactsKeepMain($vendor_id) {
    global $mysqli;
    $vendor_id = intval($vendor_id);
    if (!mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM vendor_contacts WHERE vendor_contact_vendor_id = $vendor_id AND vendor_contact_primary = 1 LIMIT 1"))) {
        mysqli_query($mysqli, "UPDATE vendor_contacts SET vendor_contact_primary = 1 WHERE vendor_contact_vendor_id = $vendor_id ORDER BY vendor_contact_id ASC LIMIT 1");
    }
}

/**
 * The account manager a New vendor form, a template or an import gives -
 * contact_name, contact_phone_country_code, contact_phone and contact_email -
 * onto the vendor's main contact, or as one titled Account manager when it
 * has none. Nothing given changes nothing.
 */
function vendorAccountManagerSave($vendor_id, $fields) {
    global $mysqli;
    $vendor_id = intval($vendor_id);
    $given = function ($key) use ($fields) {
        return trim(is_scalar($fields[$key] ?? null) ? (string) $fields[$key] : '');
    };
    if (!$vendor_id || ($given('contact_name') === '' && $given('contact_phone') === '' && $given('contact_email') === '')) {
        return;
    }
    $main = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM vendor_contacts WHERE vendor_contact_vendor_id = $vendor_id AND vendor_contact_primary = 1 LIMIT 1"));
    $post = [
        'name' => $given('contact_name') ?: ($main['vendor_contact_name'] ?? '') ?: ($given('contact_email') ?: 'Account manager'),
        'title' => $main ? $main['vendor_contact_title'] : 'Account manager',
        'phone_country_code' => $given('contact_phone_country_code'),
        'phone' => $given('contact_phone'),
        'extension' => $main['vendor_contact_extension'] ?? '',
        'mobile_country_code' => $main['vendor_contact_mobile_country_code'] ?? '',
        'mobile' => $main['vendor_contact_mobile'] ?? '',
        'email' => $given('contact_email'),
    ];
    if ($main) {
        mysqli_query($mysqli, "UPDATE vendor_contacts SET " . vendorContactFormSet($post) . " WHERE vendor_contact_id = " . intval($main['vendor_contact_id']));
    } else {
        vendorContactAdd($vendor_id, $post);
    }
}

/**
 * The vendor fields a New / Edit form posts, as a SQL SET list - phone
 * numbers as digits, the website, status page and portal without their
 * scheme or a trailing slash, only a template that
 * exists. Null when there is no name. Fields missing from the post are blank.
 * The account manager a New form gives goes on as its main contact
 * (vendorAccountManagerSave()).
 */
function vendorFormSet($post) {
    global $mysqli;
    $text = function ($field, $length = 200) use ($post) {
        $value = trim((string) ($post[$field] ?? ''));
        return "'" . escapeSql($length ? mb_substr($value, 0, $length) : $value) . "'";
    };
    $digits = function ($field, $length = 200) use ($post) {
        return "'" . substr(preg_replace('/[^0-9]/', '', (string) ($post[$field] ?? '')), 0, $length) . "'";
    };

    if (trim((string) ($post['name'] ?? '')) === '') {
        return null;
    }

    $template_id = intval($post['vendor_template_id'] ?? 0);
    if ($template_id && !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM vendor_templates WHERE vendor_template_id = $template_id"))) {
        $template_id = 0;
    }
    $site = function ($field) use ($post) {
        return "'" . escapeSql(mb_substr(rtrim(preg_replace('#^https?://#i', '', trim((string) ($post[$field] ?? ''))), '/'), 0, 200)) . "'";
    };

    $fields = [
        'vendor_name' => $text('name'),
        'vendor_description' => $text('description'),
        'vendor_account_number' => $text('account_number'),
        'vendor_code' => $text('code'),
        'vendor_phone_country_code' => $digits('phone_country_code', 10),
        'vendor_phone' => $digits('phone'),
        'vendor_extension' => $digits('extension'),
        'vendor_email' => $text('email'),
        'vendor_website' => $site('website'),
        'vendor_status_page' => $site('status_page'),
        'vendor_portal' => $site('portal'),
        'vendor_hours' => $text('hours'),
        'vendor_sla' => $text('sla'),
        'vendor_notes' => $text('notes', 0),
        'vendor_favorite' => intval($post['favorite'] ?? 0) ? 1 : 0,
        'vendor_template_id' => $template_id,
    ];
    $set = [];
    foreach ($fields as $column => $value) {
        $set[] = "$column = $value";
    }
    return implode(', ', $set);
}

/** Replace a vendor's tags with these - vendor tags only, and an admin can type a new one in (tagSetForRecord()). */
function vendorSetTags($vendor_id, $tag_ids) {
    tagSetForRecord('vendor', $vendor_id, (array) $tag_ids);
}

/** A template's fields as they go on a vendor - for New from template. Raw, or null. */
function vendorTemplateRow($template_id) {
    global $mysqli;
    $template_id = intval($template_id);
    if (!$template_id) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM vendor_templates WHERE vendor_template_id = $template_id AND vendor_template_archived_at IS NULL LIMIT 1"));
    return $row ?: null;
}

/** A template as the fields of the vendor form - what New from template fills in. */
function vendorTemplateFormFields($template) {
    return [
        'name' => $template['vendor_template_name'] ?? '',
        'description' => $template['vendor_template_description'] ?? '',
        'account_number' => $template['vendor_template_account_number'] ?? '',
        'code' => $template['vendor_template_code'] ?? '',
        'contact_name' => $template['vendor_template_contact_name'] ?? '',
        'phone_country_code' => $template['vendor_template_phone_country_code'] ?? '',
        'phone' => $template['vendor_template_phone'] ?? '',
        'extension' => $template['vendor_template_extension'] ?? '',
        'email' => $template['vendor_template_email'] ?? '',
        'website' => $template['vendor_template_website'] ?? '',
        'status_page' => $template['vendor_template_status_page'] ?? '',
        'portal' => $template['vendor_template_portal'] ?? '',
        'contact_phone_country_code' => $template['vendor_template_contact_phone_country_code'] ?? '',
        'contact_phone' => $template['vendor_template_contact_phone'] ?? '',
        'contact_email' => $template['vendor_template_contact_email'] ?? '',
        'hours' => $template['vendor_template_hours'] ?? '',
        'sla' => $template['vendor_template_sla'] ?? '',
        'notes' => $template['vendor_template_notes'] ?? '',
        'vendor_template_id' => intval($template['vendor_template_id'] ?? 0),
    ];
}

/**
 * How much each vendor is used, for the list's chips and the page's tabs:
 * open cases and cases, licenses, assets, domains, services, logins,
 * documents and files, and - for our own vendors - expenses, what was spent
 * with them this year, and recurring expenses. Only what belongs to the vendor's own client counts - for one
 * of ours, your own company's client record's too - which is also what lets these use the client indexes.
 */
function vendorCounts($vendors) {
    global $mysqli;
    $counts = [];
    $clients = [];
    foreach ((array) $vendors as $vendor) {
        $id = intval($vendor['vendor_id']);
        if (!$id) {
            continue;
        }
        $counts[$id] = ['open' => 0, 'ticket' => 0, 'software' => 0, 'asset' => 0, 'domain' => 0, 'service' => 0, 'credential' => 0, 'document' => 0, 'file' => 0, 'expense' => 0, 'recurring' => 0, 'spend_year' => 0.0];
        $clients[intval($vendor['vendor_client_id'])] = true;
    }
    if (!$counts) {
        return $counts;
    }
    // One of ours counts what your own company's client record has from it too - it has no vendors of its own (vendorForClientSql())
    $own = ownClientId();
    if (isset($clients[0]) && $own && hasClientAccess($own)) {
        $clients[$own] = true;
    }
    $in = implode(',', array_keys($counts));
    $client_in = implode(',', array_keys($clients));

    $sql = mysqli_query($mysqli, "SELECT ticket_vendor_id, COUNT(*), COALESCE(SUM(ticket_resolved_at IS NULL AND ticket_closed_at IS NULL), 0)
        FROM tickets WHERE ticket_client_id IN ($client_in) AND ticket_vendor_id IN ($in) GROUP BY ticket_vendor_id");
    while ($row = mysqli_fetch_row($sql)) {
        $counts[intval($row[0])]['ticket'] = intval($row[1]);
        $counts[intval($row[0])]['open'] = intval($row[2]);
    }
    foreach (['software', 'asset'] as $kind) {
        $use = VENDOR_USES[$kind];
        $column = $use['columns'][0];
        $sql = mysqli_query($mysqli, "SELECT $column, COUNT(*) FROM {$use['table']}
            WHERE {$use['client']} IN ($client_in) AND $column IN ($in) AND {$use['archived']} IS NULL GROUP BY $column");
        while ($row = mysqli_fetch_row($sql)) {
            $counts[intval($row[0])][$kind] = intval($row[1]);
        }
    }
    // A domain counts once for a vendor however many of its roles the vendor has
    $sql = mysqli_query($mysqli, "SELECT domain_registrar, domain_webhost, domain_dnshost, domain_mailhost FROM domains
        WHERE domain_client_id IN ($client_in) AND domain_archived_at IS NULL
        AND (domain_registrar IN ($in) OR domain_webhost IN ($in) OR domain_dnshost IN ($in) OR domain_mailhost IN ($in))");
    while ($row = mysqli_fetch_row($sql)) {
        foreach (array_unique(array_map('intval', $row)) as $vendor_id) {
            if (isset($counts[$vendor_id])) {
                $counts[$vendor_id]['domain']++;
            }
        }
    }
    $joins = [
        'service' => ['service_vendors', 'services', 'service_id', 'service_client_id IN (' . $client_in . ') AND service_archived_at IS NULL'],
        'credential' => ['vendor_credentials', 'credentials', 'credential_id', 'credential_archived_at IS NULL'],
        'document' => ['vendor_documents', 'documents', 'document_id', 'document_archived_at IS NULL'],
        'file' => ['vendor_files', 'files', 'file_id', 'file_archived_at IS NULL'],
    ];
    foreach ($joins as $kind => [$link_table, $table, $id, $where]) {
        $sql = mysqli_query($mysqli, "SELECT l.vendor_id, COUNT(*) FROM $link_table l JOIN $table t ON t.$id = l.$id
            WHERE l.vendor_id IN ($in) AND $where GROUP BY l.vendor_id");
        while ($row = mysqli_fetch_row($sql)) {
            $counts[intval($row[0])][$kind] = intval($row[1]);
        }
    }
    if (isset($clients[0])) {
        $year = intval(date('Y'));
        $sql = mysqli_query($mysqli, "SELECT expense_vendor_id, COUNT(*), COALESCE(SUM(IF(YEAR(expense_date) = $year, expense_amount, 0)), 0)
            FROM expenses WHERE expense_vendor_id IN ($in) AND expense_archived_at IS NULL GROUP BY expense_vendor_id");
        while ($row = mysqli_fetch_row($sql)) {
            $counts[intval($row[0])]['expense'] = intval($row[1]);
            $counts[intval($row[0])]['spend_year'] = floatval($row[2]);
        }
        $sql = mysqli_query($mysqli, "SELECT recurring_expense_vendor_id, COUNT(*) FROM recurring_expenses WHERE recurring_expense_vendor_id IN ($in) AND recurring_expense_archived_at IS NULL GROUP BY recurring_expense_vendor_id");
        while ($row = mysqli_fetch_row($sql)) {
            $counts[intval($row[0])]['recurring'] = intval($row[1]);
        }
    }
    return $counts;
}

/**
 * Why this vendor cannot be deleted, or '' if it can. Expenses, recurring
 * expenses and a payment provider's fees are the books - those vendors are
 * archived instead, so the books keep saying who was paid.
 */
function vendorDeleteBlocker($vendor_id) {
    global $mysqli;
    $vendor_id = intval($vendor_id);
    $reasons = [];
    $expenses = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM expenses WHERE expense_vendor_id = $vendor_id"))[0]);
    if ($expenses) {
        $reasons[] = $expenses === 1 ? '1 expense' : "$expenses expenses";
    }
    $recurring = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM recurring_expenses WHERE recurring_expense_vendor_id = $vendor_id"))[0]);
    if ($recurring) {
        $reasons[] = $recurring === 1 ? '1 recurring expense' : "$recurring recurring expenses";
    }
    $providers = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM payment_providers WHERE payment_provider_expense_vendor = $vendor_id"))[0]);
    if ($providers) {
        $reasons[] = 'a payment provider\'s fees';
    }
    return $reasons ? 'it has ' . implode(' and ', $reasons) . ' booked to it - archive it instead' : '';
}

/**
 * Before a vendor is deleted for good: everything that pointed at it points
 * at no vendor instead of an id that no longer exists. Its tags, links to
 * documents, files, logins and services go with it (the link tables cascade).
 */
function vendorClearReferences($vendor_id) {
    global $mysqli;
    $vendor_id = intval($vendor_id);
    foreach (VENDOR_USES as $use) {
        foreach ($use['columns'] as $column) {
            mysqli_query($mysqli, "UPDATE {$use['table']} SET $column = 0 WHERE $column = $vendor_id");
        }
    }
}

/**
 * The same vendor at the agent's other clients - by name, or made from the
 * same template - so an outage at an ISP can be checked against every
 * client that uses it. Archived vendors and clients are left out.
 */
function vendorElsewhere($vendor, $limit = 50) {
    global $mysqli;
    $vendor_id = intval($vendor['vendor_id']);
    $name = escapeSql(mb_strtolower(trim((string) $vendor['vendor_name'])));
    $template_id = intval($vendor['vendor_template_id'] ?? 0);
    $match = "LOWER(TRIM(vendor_name)) = '$name'" . ($template_id ? " OR vendor_template_id = $template_id" : '');
    $sql = mysqli_query($mysqli, "SELECT vendor_id, vendor_name, vendor_account_number, vendor_client_id, client_name
        FROM vendors
        JOIN clients ON client_id = vendor_client_id
        WHERE vendor_id != $vendor_id AND " . vendorClientsSql() . " AND vendor_archived_at IS NULL AND client_archived_at IS NULL
        AND ($match) " . clientScopeSql('vendor_client_id') . "
        ORDER BY client_name ASC
        LIMIT " . max(1, intval($limit)));
    $rows = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $rows[] = $row;
    }
    return $rows;
}

/** What we have spent with one of our vendors: this year, last year and in all, from unarchived expenses. */
function vendorSpend($vendor_id) {
    global $mysqli;
    $vendor_id = intval($vendor_id);
    $year = intval(date('Y'));
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT
            COALESCE(SUM(IF(YEAR(expense_date) = $year, expense_amount, 0)), 0),
            COALESCE(SUM(IF(YEAR(expense_date) = " . ($year - 1) . ", expense_amount, 0)), 0),
            COALESCE(SUM(expense_amount), 0),
            COUNT(*),
            MAX(expense_date)
        FROM expenses WHERE expense_vendor_id = $vendor_id AND expense_archived_at IS NULL"));
    return ['year' => floatval($row[0]), 'last_year' => floatval($row[1]), 'total' => floatval($row[2]), 'count' => intval($row[3]), 'last' => $row[4]];
}

/*
 * ---------- merging a vendor that is there twice (agent/modals/vendor/vendor_merge.php, merge_vendors) ----------
 * Everything one has goes to the other - both ours, or both one client's - and the one left is archived, with its own
 * details still on it, as "Name (merged into Other)" - as a merged client is (functions/client.php).
 */

/**
 * Every column that keeps a vendor's id - [table, columns, the prefix of its updated-at column ('' for none), the permission
 * to see how many, what one is called and more than one] - without a name for those the window and the message leave out.
 */
function vendorKeptIn() {
    $kept = [
        ['expenses', ['expense_vendor_id'], 'expense', 'module_financial', 'expense', 'expenses'],
        ['recurring_expenses', ['recurring_expense_vendor_id'], 'recurring_expense', 'module_financial', 'recurring expense', 'recurring expenses'],
        ['purchase_orders', ['po_vendor_id'], 'po', 'module_procurement', 'purchase order', 'purchase orders'],
        ['products', ['product_vendor_id'], 'product', 'module_sales', 'product', 'products'],
    ];
    foreach (VENDOR_USES as $use) {
        $kept[] = [$use['table'], $use['columns'], substr($use['id'], 0, -3), $use['module'], $use['label'], mb_strtolower($use['plural'])];
    }
    $kept[] = ['networks', ['network_vendor_id'], 'network', 'module_support', 'network', 'networks'];
    $kept[] = ['order_items', ['order_item_vendor_id'], 'order_item', '', '', ''];
    $kept[] = ['expense_import_rules', ['import_rule_vendor_id'], 'import_rule', '', '', ''];
    $kept[] = ['payment_providers', ['payment_provider_expense_vendor'], 'payment_provider', '', '', ''];
    $kept[] = ['settings', ['config_mileage_vendor_id'], '', '', '', ''];
    return $kept;
}

/** How many of each vendorKeptIn() kind these vendors have - [vendor id => [table => how many]], a domain once however many of its roles a vendor has. */
function vendorKeptCounts(array $vendor_ids) {
    global $mysqli;
    $ids = array_values(array_filter(array_map('intval', $vendor_ids)));
    $counts = array_fill_keys($ids, []);
    if (!$ids) {
        return $counts;
    }
    $in = implode(',', $ids);
    foreach (vendorKeptIn() as [$table, $columns]) {
        $sql = mysqli_query($mysqli, "SELECT COUNT(*), " . implode(', ', $columns) . " FROM $table WHERE " . implode(" IN ($in) OR ", $columns) . " IN ($in) GROUP BY " . implode(', ', $columns));
        while ($row = mysqli_fetch_row($sql)) {
            $n = intval(array_shift($row));
            foreach (array_unique(array_map('intval', $row)) as $vendor_id) {
                if (isset($counts[$vendor_id])) {
                    $counts[$vendor_id][$table] = ($counts[$vendor_id][$table] ?? 0) + $n;
                }
            }
        }
    }
    return $counts;
}

/** One vendor's vendorKeptCounts() in words, those this agent may see - "12 expenses, 1 license". '' for nothing. */
function vendorKeptText(array $counts) {
    $has = [];
    foreach (vendorKeptIn() as [$table, , , $module, $one, $many]) {
        $n = $one !== '' && lookupUserPermission($module) >= 1 ? intval($counts[$table] ?? 0) : 0;
        if ($n) {
            $has[] = "$n " . ($n === 1 ? $one : $many);
        }
    }
    return implode(', ', $has);
}

/**
 * Merge vendor $from_id into $into_id. What was bought from it, booked to it and linked to it moves, with its contacts and
 * tags; the kept one's details stay, its blank ones filled from the other, and where the two differ the other's go in its
 * notes - but for the PIN, which stays on the archived one alone.
 */
function vendorMerge($from_id, $into_id) {
    global $mysqli;
    $from = intval($from_id);
    $into = intval($into_id);
    $gone = vendorRow($from);
    $kept = vendorRow($into);
    if (!$gone || !$kept || $from === $into) {
        return;
    }

    // Moved, not edited - what it is on keeps when it was last changed
    foreach (vendorKeptIn() as [$table, $columns, $prefix]) {
        foreach ($columns as $column) {
            mysqli_query($mysqli, "UPDATE $table SET $column = $into" . ($prefix !== '' ? ", {$prefix}_updated_at = {$prefix}_updated_at" : '') . " WHERE $column = $from");
        }
    }
    foreach (['service_vendors' => 'service_id', 'vendor_credentials' => 'credential_id', 'vendor_documents' => 'document_id', 'vendor_files' => 'file_id', 'vendor_tags' => 'tag_id'] as $table => $other) {
        mysqli_query($mysqli, "INSERT IGNORE INTO $table (vendor_id, $other) SELECT $into, $other FROM $table WHERE vendor_id = $from");
        mysqli_query($mysqli, "DELETE FROM $table WHERE vendor_id = $from");
    }

    // The people there - not someone the kept one has already - and one main contact, the kept one's
    $people = ['vendor_contact_name', 'vendor_contact_email', 'vendor_contact_phone', 'vendor_contact_mobile'];
    mysqli_query($mysqli, "DELETE theirs FROM vendor_contacts theirs JOIN vendor_contacts ours ON ours.vendor_contact_vendor_id = $into AND "
        . implode(' AND ', array_map(function ($column) { return "COALESCE(ours.$column, '') = COALESCE(theirs.$column, '')"; }, $people)) . "
        WHERE theirs.vendor_contact_vendor_id = $from");
    $has_main = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM vendor_contacts WHERE vendor_contact_vendor_id = $into AND vendor_contact_primary = 1 LIMIT 1"));
    mysqli_query($mysqli, "UPDATE vendor_contacts SET vendor_contact_vendor_id = $into" . ($has_main ? ', vendor_contact_primary = 0' : '') . " WHERE vendor_contact_vendor_id = $from");
    vendorContactsKeepMain($into);

    // Its details - blank ones filled, different ones noted
    $labels = vendorTemplateFieldLabels();
    $set = [];
    $differ = [];
    foreach (['description', 'account_number', 'phone', 'hours', 'sla', 'email', 'website', 'status_page', 'portal'] as $field) {
        $columns = array_column(vendorTemplateColumns()[$field], 1);
        $theirs = vendorTemplateCompareValue($field, $gone, 'vendor');
        $ours = vendorTemplateCompareValue($field, $kept, 'vendor');
        if ($field === 'phone') {
            // The number and extension - the country code isn't always given
            $theirs = $theirs[1] === '' ? '' : $theirs[1] . ' ' . $theirs[2];
            $ours = $ours[1] === '' ? '' : $ours[1] . ' ' . $ours[2];
        }
        if ($theirs === '' || $theirs === $ours) {
            continue;
        }
        if ($ours === '') {
            foreach ($columns as $column) {
                $set[] = "$column = '" . escapeSql((string) $gone[$column]) . "'";
            }
        } elseif ($field === 'phone') {
            $differ[] = $labels[$field]['label'] . ': ' . formatPhoneNumber($gone['vendor_phone'], $gone['vendor_phone_country_code']) . ($gone['vendor_extension'] ? ' ext. ' . $gone['vendor_extension'] : '');
        } elseif ($field !== 'description') {
            $differ[] = $labels[$field]['label'] . ': ' . $gone[$columns[0]];
        }
    }
    // A PIN is its account's
    $accounts = array_unique(array_filter([trim((string) $gone['vendor_account_number']), trim((string) $kept['vendor_account_number'])], 'strlen'));
    if (trim((string) $kept['vendor_code']) === '' && count($accounts) < 2) {
        $set[] = "vendor_code = '" . escapeSql((string) $gone['vendor_code']) . "'";
    }
    $notes = trim((string) $gone['vendor_notes']);
    if ($notes !== '' && vendorTemplateCompareValue('notes', $gone, 'vendor') !== vendorTemplateCompareValue('notes', $kept, 'vendor')) {
        $differ[] = $notes;
    }
    if ($differ) {
        $kept_notes = trim((string) $kept['vendor_notes']);
        $set[] = "vendor_notes = '" . escapeSql(($kept_notes !== '' ? "$kept_notes\n\n" : '') . "From {$gone['vendor_name']}, merged into this one:\n" . implode("\n", $differ)) . "'";
    }
    if (!intval($kept['vendor_template_id'])) {
        $set[] = 'vendor_template_id = ' . intval($gone['vendor_template_id']);
    }
    if (intval($gone['vendor_favorite'])) {
        $set[] = 'vendor_favorite = 1';
    }
    if ($set) {
        mysqli_query($mysqli, "UPDATE vendors SET " . implode(', ', $set) . " WHERE vendor_id = $into");
    }

    // What's left - archived, its name saying where it went
    $same_name = mb_strtolower(trim($gone['vendor_name'])) === mb_strtolower(trim($kept['vendor_name']));
    $left = $same_name ? ' (merged)' : " (merged into {$kept['vendor_name']})";
    mysqli_query($mysqli, "UPDATE vendors SET vendor_name = '" . escapeSql(mb_substr($gone['vendor_name'] . $left, 0, 200)) . "', vendor_template_id = 0, vendor_favorite = 0,
        vendor_archived_at = COALESCE(vendor_archived_at, NOW()) WHERE vendor_id = $from");
}

/** Which of these vendors, first added first, to keep - the one with the most, or the first added. $counts: their vendorKeptCounts(). */
function vendorToKeep(array $vendor_ids, array $counts) {
    $has = [];
    foreach ($vendor_ids as $vendor_id) {
        $has[$vendor_id] = array_sum($counts[$vendor_id] ?? []);
    }
    return array_search(max($has), $has, true);
}
