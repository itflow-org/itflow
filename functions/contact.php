<?php

/*
 * Contacts - how a contact is shown: their picture or initials, their flags
 * (Primary, Important, Billing, Technical, portal access), their phone
 * numbers, and the quick picker for their location. The contacts list, the
 * contact page and the quick look are built from these, and so is every
 * other place a contact turns up - a ticket, an asset, a client, the pickers
 * (selectOptionContact() in functions/format.php) and the search - so a
 * person looks the same everywhere.
 *
 * Everything here takes raw values from the database and escapes what it
 * prints.
 */

/** The colour behind a contact's initials - picked by id, so it is the same on every page and in every picker. */
function contactAvatarTone($contact_id) {
    return clientInitialsTone($contact_id);
}

/**
 * Their photo, or their initials on a soft colour that stays the same for
 * them (like the client avatars on the clients list). $size is '' (2.5rem),
 * 'xs' (in front of a name in a line of text or a pill), 'sm', 'md' (beside
 * a ticket reply, the size of the agents' pictures there) or 'lg'.
 * Takes values raw or already escaped.
 */
function contactAvatar($client_id, $contact_id, $name, $photo, $size = '') {
    $class = 'itflow-contact-avatar' . ($size ? " itflow-contact-avatar-$size" : '');
    $photo = html_entity_decode((string) $photo, ENT_QUOTES, 'UTF-8');
    if ($photo !== '') {
        return '<img class="' . $class . '" src="../uploads/clients/' . intval($client_id) . '/' . escapeHtml(rawurlencode($photo)) . '" alt="" loading="lazy">';
    }
    $tone = contactAvatarTone($contact_id);
    return '<span class="' . $class . ' bg-' . $tone . '-subtle text-' . $tone . '-emphasis" aria-hidden="true">' . escapeHtml(personInitials($name) ?: '?') . '</span>';
}

/**
 * A contact wherever a page mentions one: their avatar, then their name,
 * linked to their quick look - or to their page with 'page' => true.
 * Other options: 'size' of the avatar ('xs' unless given), 'class' on the
 * link, 'archived' to strike the name through.
 * Takes values raw or already escaped.
 */
function contactLink($client_id, $contact_id, $name, $photo = '', $options = []) {
    $client_id = intval($client_id);
    $contact_id = intval($contact_id);
    $name = html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8');
    $label = escapeHtml($name !== '' ? $name : 'Unnamed contact');
    $archived = !empty($options['archived']);
    $class = trim('text-truncate ' . ($options['class'] ?? '') . ($archived ? ' text-decoration-line-through text-body-secondary' : ''));
    $title = $archived ? ' title="Archived contact"' : '';
    $link = !empty($options['page'])
        ? "<a class=\"$class\" href=\"contact.php?client_id=$client_id&amp;contact_id=$contact_id\"$title>$label</a>"
        : "<a class=\"ajax-modal $class\" href=\"#\" data-modal-size=\"lg\" data-modal-url=\"modals/contact/contact.php?id=$contact_id\"$title>$label</a>";
    return '<span class="itflow-contact-ref">' . contactAvatar($client_id, $contact_id, $name, $photo, $options['size'] ?? 'xs') . $link . '</span>';
}

/** The quieter line under a contact in a picker: their title, and Primary or Technical. */
function contactOptionDescription($row) {
    $role = !empty($row['contact_primary']) ? 'Primary' : (!empty($row['contact_technical']) ? 'Technical' : '');
    return implode(' · ', array_filter([trim(html_entity_decode((string) ($row['contact_title'] ?? ''), ENT_QUOTES, 'UTF-8')), $role]));
}

/** For JSON (pickers, search): what contactAvatar() draws - the photo's URL, or their initials and colour. */
function contactAvatarData($client_id, $contact_id, $name, $photo) {
    $photo = html_entity_decode((string) $photo, ENT_QUOTES, 'UTF-8');
    if ($photo !== '') {
        return ['image' => '/uploads/clients/' . intval($client_id) . '/' . rawurlencode($photo)];
    }
    return ['initials' => personInitials($name) ?: '?', 'tone' => contactAvatarTone($contact_id)];
}

/**
 * How they log in to the client portal, or '' with no access: 'Password'
 * or 'Identity provider' (only through one, functions/identity_provider.php).
 */
function contactPortalAccess($contact_user_id, $auth_method) {
    if (!intval($contact_user_id) || (string) $auth_method === '') {
        return '';
    }
    return $auth_method === 'azure' ? 'Identity provider' : 'Password';
}

/**
 * Their flags as pills: Primary (or Important when not primary - a primary
 * contact is always important), Billing, Technical, and Portal when they can
 * log in to the client portal.
 */
function contactFlagPills($row, $with_portal = true) {
    $pills = [];
    if (!empty($row['contact_primary'])) {
        $pills[] = ['Primary', 'text-bg-success', 'The client\'s main contact'];
    } elseif (!empty($row['contact_important'])) {
        $pills[] = ['Important', 'bg-warning-subtle text-warning-emphasis', 'Pinned to the top of the list'];
    }
    if (!empty($row['contact_billing'])) {
        $pills[] = ['Billing', 'bg-secondary-subtle text-secondary-emphasis', 'Receives invoices'];
    }
    if (!empty($row['contact_technical'])) {
        $pills[] = ['Technical', 'bg-secondary-subtle text-secondary-emphasis', 'Technical contact'];
    }
    if ($with_portal) {
        $portal = contactPortalAccess($row['contact_user_id'] ?? 0, $row['user_auth_method'] ?? '');
        if ($portal) {
            $pills[] = ['Portal', 'bg-info-subtle text-info-emphasis', "Client portal login ($portal)"];
        }
    }
    $html = '';
    foreach ($pills as [$label, $class, $title]) {
        $html .= '<span class="badge rounded-pill fw-normal ' . $class . '" title="' . escapeHtml($title) . '">' . $label . '</span> ';
    }
    return rtrim($html);
}

/** A phone number as a tel: link, with its extension. '' when there is no number. */
function contactPhoneLink($phone, $country_code, $extension = '', $class = '') {
    $phone = (string) $phone;
    if ($phone === '') {
        return '';
    }
    $display = escapeHtml(formatPhoneNumber($phone, $country_code));
    $dial = escapeHtml(phoneDialNumber($phone, $country_code));
    $extension = escapeHtml($extension);
    return '<a class="' . $class . '" href="tel:' . $dial . ($extension ? ",$extension" : '') . '">' . $display . '</a>'
        . ($extension ? ' <span class="text-body-secondary">x' . $extension . '</span>' : '');
}

/**
 * The locations each contact works at, for a page of contacts at once: [contact_id => [location
 * rows]] - id, name, whether it is the primary, its client - primary first, then by name.
 * Archived locations are left out, as linked records are everywhere (linkedRecords()).
 */
function contactLocations(array $contact_ids) {
    global $mysqli;
    $contact_ids = array_values(array_unique(array_filter(array_map('intval', $contact_ids))));
    $locations = array_fill_keys($contact_ids, []);
    if (!$contact_ids) {
        return $locations;
    }
    $sql = mysqli_query($mysqli, "SELECT l.contact_id, locations.location_id, location_name, location_primary, location_client_id
        FROM contact_locations l
        JOIN locations ON locations.location_id = l.location_id AND location_archived_at IS NULL
        WHERE l.contact_id IN (" . implode(',', $contact_ids) . ")
        ORDER BY location_primary DESC, location_name ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $locations[intval($row['contact_id'])][] = $row;
    }
    return $locations;
}

/* API read rows with the ids of the locations each contact works at added as "contact_location_ids". */
function contactLocationsApiAttach(array $rows) {
    $locations = contactLocations(array_column($rows, 'contact_id'));
    foreach ($rows as &$row) {
        $ids = array_map('intval', array_column($locations[intval($row['contact_id'] ?? 0)] ?? [], 'location_id'));
        sort($ids);
        $row['contact_location_ids'] = $ids;
    }
    unset($row);
    return $rows;
}

/** SQL: the names of the locations a contact works at - "Main Office, Warehouse" - or NULL, as a column. */
function contactLocationNamesSql($contact_column = 'contacts.contact_id') {
    return "(SELECT GROUP_CONCAT(l.location_name ORDER BY l.location_primary DESC, l.location_name SEPARATOR ', ') FROM contact_locations cl
        JOIN locations l ON l.location_id = cl.location_id AND l.location_archived_at IS NULL WHERE cl.contact_id = $contact_column)";
}

/** SQL: the one location a contact works at - its id, or 0 when they work at none or at several - as a column. */
function contactOnlyLocationSql($contact_column = 'contacts.contact_id') {
    return "(SELECT IF(COUNT(*) = 1, MIN(cl.location_id), 0) FROM contact_locations cl
        JOIN locations l ON l.location_id = cl.location_id AND l.location_archived_at IS NULL WHERE cl.contact_id = $contact_column)";
}

/**
 * Where a contact works (contactLocations() rows), each as the location pill, with the Link picker
 * to change it for an agent who may. $style 'list' (the contacts list) or 'detail' (their page
 * and quick look).
 */
function contactLocationsHtml($contact_id, $client_id, array $locations, $style = 'list', $can_edit = false) {
    $html = '';
    foreach ($locations as $location) {
        $html .= '<div class="min-w-0">' . assetQuickHtml('asset_location', ['asset_client_id' => $client_id, 'asset_location_id' => $location['location_id'],
            'location_name' => $location['location_name'], 'location_archived_at' => null], $style) . '</div>';
    }
    if (!$locations) {
        $html .= '<div>' . assetQuickHtml('asset_location', ['asset_client_id' => $client_id, 'asset_location_id' => 0], $style) . '</div>';
    }
    $html = '<div class="d-flex flex-column row-gap-1 min-w-0">' . $html . '</div>';
    if (!$can_edit) {
        return $html;
    }
    return $style === 'list'
        ? '<div class="d-flex align-items-start gap-2 min-w-0">' . $html . linkPickerButton('contact', $contact_id, 'location', '', 'small text-body-secondary', 'fas fa-map-marker-alt', 'Change where they work') . '</div>'
        : '<div class="d-flex flex-column row-gap-1 min-w-0">' . $html . linkPickerButton('contact', $contact_id, 'location', 'Change', 'small text-body-secondary', 'fas fa-map-marker-alt me-1', 'Change where they work') . '</div>';
}

/**
 * The + in a picker's input group that adds a contact, location or vendor there and then - it
 * opens the usual New Contact, New Location or New Vendor window over the form (js/quick_add.js),
 * and what is made there is picked in the picker - '' for an agent who can't add them.
 * $client_id when the window's client is fixed; otherwise the form's client_id is used. Styled
 * like the + beside a category picker (categoryAddButtonHtml()) - $class to match it where it differs.
 */
function quickAddButton($type, $client_id = 0, $class = 'btn btn-outline-secondary') {
    if (lookupUserPermission('module_client') < 2) {
        return '';
    }
    $titles = ['contact' => 'New contact', 'location' => 'New location', 'vendor' => 'New vendor'];
    return '<button type="button" class="' . escapeHtml($class) . '" data-quick-add="' . $type . '"'
        . (intval($client_id) ? ' data-quick-add-client="' . intval($client_id) . '"' : '')
        . ' title="' . $titles[$type] . '" aria-label="' . $titles[$type] . '"><i class="fas fa-fw fa-plus"></i></button>';
}

/* ------------------------------------------------------------ Alternate email (4.4.1) */

/** Whether the 4.4.1 update has run - contacts have an alternate email (contact_email_alt). */
function contactEmailAltReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        $version = defined('CURRENT_DATABASE_VERSION') ? CURRENT_DATABASE_VERSION
            : (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1"))[0] ?? '0');
        $ready = version_compare($version, '4.4.1', '>=');
    }
    return $ready;
}

/*
 * SQL for a contact whose email or alternate email is $email (raw) - for finding who an email is from. $table, a table
 * alias in front of the columns, as "c." for c.contact_email. An empty address finds nobody.
 */
function contactEmailSql($email, $table = '') {
    $email = trim((string) $email);
    if ($email === '') {
        return '0';
    }
    $email_sql = escapeSql($email);
    return contactEmailAltReady() ? "({$table}contact_email = '$email_sql' OR {$table}contact_email_alt = '$email_sql')" : "{$table}contact_email = '$email_sql'";
}

/** The alternate email as a SELECT column - '' before the 4.4.1 update. */
function contactEmailAltColumn() {
    return contactEmailAltReady() ? 'contact_email_alt' : "'' AS contact_email_alt";
}

/** " OR contact_email_alt LIKE '%...%'" for a search, $like SQL-escaped as the search's own - '' before the 4.4.1 update. */
function contactEmailAltLikeSql($like, $table = '') {
    return contactEmailAltReady() ? " OR {$table}contact_email_alt LIKE '%$like%'" : '';
}

/** Whether $email (raw) is the contact's ($row: contact_email, contact_email_alt) - their email or their alternate one, any case. */
function contactHasEmail(array $row, $email) {
    $email = strtolower(trim((string) $email));
    if ($email === '') {
        return false;
    }
    return strtolower(trim((string) ($row['contact_email'] ?? ''))) === $email || strtolower(trim((string) ($row['contact_email_alt'] ?? ''))) === $email;
}

/*
 * An alternate email as posted, trimmed - an address, at most 200 characters, and not the contact's own email ($email, in any
 * case) - or '' for none.
 */
function contactEmailAltClean($alt, $email = '') {
    $alt = trim((string) $alt);
    if ($alt === '' || mb_strlen($alt) > 200 || !filter_var($alt, FILTER_VALIDATE_EMAIL) || strtolower($alt) === strtolower(trim((string) $email))) {
        return '';
    }
    return $alt;
}

/*
 * SQL for a contact with an address that $match takes - an address, or a domain and its subdomains, as an ignored sender
 * or an email routing rule has it - by their email or their alternate one. Any case. For the warnings on saving one.
 */
function contactEmailMatchSql($match) {
    $match = strtolower(trim((string) $match));
    if ($match === '') {
        return '0';
    }
    $parts = [];
    foreach (contactEmailAltReady() ? ['contact_email', 'contact_email_alt'] : ['contact_email'] as $column) {
        if (strpos($match, '@') !== false) {
            $parts[] = "LOWER($column) = '" . escapeSql($match) . "'";
        } else {
            $like = escapeSql(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $match));
            $parts[] = "LOWER($column) LIKE '%@$like' OR LOWER($column) LIKE '%.$like'";
        }
    }
    return '(' . implode(' OR ', $parts) . ')';
}
