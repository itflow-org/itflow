<?php

/*
 * ITFlow - offices: the places your agents work from. The main office is the
 * company itself, as Admin > Settings > Company Details has it (office 0); the
 * others are the locations of your own company's client record (ownClientId(),
 * functions/auth.php), added and changed there like any client's. Contact
 * details only - name, address and phone. The company name, logo, invoices,
 * quotes and contracts stay the main company's.
 *
 * Each agent works from one (users.user_office_id - a location_id, 0 is the main
 * one), picked in Admin > Users - an invite carries it until it is accepted
 * (user_invites.invite_office_id). Where it shows:
 *   - Trips: a new trip starts From the driver's office, From offers every
 *     office, and on a new trip changing the driver moves an untouched From to
 *     theirs (agent/modals/trip/trip_form.php).
 *   - Ticket emails: the foot shows the address and phone of the office of the
 *     agent on the ticket - the one assigned, else the one sending it ('office'
 *     on the email, read by emailHtml in functions/email.php).
 *   - Purchase orders: one ships to an office (purchase_orders.po_ship_to_office_id,
 *     NULL for an address typed in) - the orderer's, to start with.
 * An office archived, deleted, or no longer on your own record is the main one
 * again, and a location at the main office's address is the main office - not
 * offered twice. With no own record, or no locations on it, everything is as it was.
 * Until database 4.9.0 offices were a list of their own, in Company Details.
 */

/** What is read once a request - the offices, and who works where. officesForget() after a change. */
function &officesCache() {
    static $cache = [];
    return $cache;
}

function officesForget() {
    $cache = &officesCache();
    $cache = [];
}

/** The other offices - your own client record's locations but one at the main office's address, office_id (its location_id) => office, by name. */
function offices() {
    global $mysqli;
    $cache = &officesCache();
    if (!isset($cache['offices'])) {
        $cache['offices'] = [];
        $own = ownClientId();
        if ($own) {
            $line = function (array $office) {
                return mb_strtolower(preg_replace('/\s+/', ' ', trim(officeAddressLine($office))));
            };
            $main = $line(officeMain());
            $sql = mysqli_query($mysqli, "SELECT location_id, location_name, location_address, location_city, location_state, location_zip,
                location_country, location_phone_country_code, location_phone, location_phone_extension FROM locations
                WHERE location_client_id = $own AND location_archived_at IS NULL ORDER BY location_name");
            while ($row = mysqli_fetch_assoc($sql)) {
                $office = officeShape($row);
                if ($main === '' || $line($office) !== $main) {
                    $cache['offices'][intval($row['location_id'])] = $office;
                }
            }
        }
    }
    return $cache['offices'];
}

/** An office in one shape - a locations row, or the company for the main one (office_id 0). */
function officeShape(array $row) {
    $office = [
        'office_id' => intval($row['location_id'] ?? 0),
        'name' => (string) ($row['location_name'] ?? ''),
        'address' => (string) ($row['location_address'] ?? ''),
        'city' => (string) ($row['location_city'] ?? ''),
        'state' => (string) ($row['location_state'] ?? ''),
        'zip' => (string) ($row['location_zip'] ?? ''),
        'country' => (string) ($row['location_country'] ?? ''),
        'phone_country_code' => (string) ($row['location_phone_country_code'] ?? ''),
        'phone' => (string) ($row['location_phone'] ?? ''),
        'extension' => (string) ($row['location_phone_extension'] ?? ''),
    ];
    $office['phone_display'] = $office['phone'] !== '' ? formatPhoneNumber($office['phone'], $office['phone_country_code']) . ($office['extension'] !== '' ? ' x' . $office['extension'] : '') : '';
    return $office;
}

/** The main office - the company, as Company Details has it. */
function officeMain() {
    $company = billingCompany();
    return officeShape([
        'location_id' => 0,
        'location_name' => 'Main office',
        'location_address' => $company['company_address'] ?? '',
        'location_city' => $company['company_city'] ?? '',
        'location_state' => $company['company_state'] ?? '',
        'location_zip' => $company['company_zip'] ?? '',
        'location_country' => $company['company_country'] ?? '',
        'location_phone_country_code' => $company['company_phone_country_code'] ?? '',
        'location_phone' => $company['company_phone'] ?? '',
    ]);
}

/** An office by id (0 is the main one) - null when it isn't one. */
function office($office_id) {
    $office_id = intval($office_id);
    return $office_id === 0 ? officeMain() : (offices()[$office_id] ?? null);
}

/** Every office, the main one first - office_id => office. */
function officesAll() {
    return [0 => officeMain()] + offices();
}

/** An office's address on one line, without the country. */
function officeAddressLine(array $office, $separator = ' ') {
    return formatAddress($office['address'], $office['city'], $office['state'], $office['zip'], '', $separator);
}

/** The office an agent works from - 0 for the main one, and when theirs isn't an office any more. */
function officeIdForUser($user_id) {
    global $mysqli;
    $cache = &officesCache();
    if (!isset($cache['users'])) {
        $cache['users'] = [];
        $sql = mysqli_query($mysqli, "SELECT user_id, user_office_id FROM users WHERE user_office_id > 0");
        while ($row = mysqli_fetch_row($sql)) {
            $cache['users'][intval($row[0])] = intval($row[1]);
        }
    }
    return officeIdFrom($cache['users'][intval($user_id)] ?? 0);
}

/** The office an agent works from - the main one when none. */
function officeForUser($user_id) {
    return office(officeIdForUser($user_id)) ?? officeMain();
}

/** An office picked in a form - its id when it is one (0 for the main one), else 0. */
function officeIdFrom($value) {
    $office_id = intval($value);
    return $office_id && isset(offices()[$office_id]) ? $office_id : 0;
}

/** Put an agent in an office (0 is the main one). */
function officeSetUser($user_id, $office_id) {
    global $mysqli;
    $user_id = intval($user_id);
    if (!$user_id) {
        return;
    }
    mysqli_query($mysqli, "UPDATE users SET user_office_id = " . officeIdFrom($office_id) . " WHERE user_id = $user_id");
    officesForget();
}

/*
 * ---------- Admin > Users ----------
 */

/** The Office picker in the New / Edit user window - only once your own record has a location. $office_id is theirs. */
function officeUserField($office_id) {
    if (!offices()) {
        return '';
    }
    $office_id = officeIdFrom($office_id);
    ob_start(); ?>
    <div class="col-12" data-user-office>
        <label class="form-label">Office</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-map-marker-alt"></i></span>
            <select class="form-select select2" name="office_id">
                <?php foreach (officesAll() as $id => $office) { ?>
                    <option value="<?= $id ?>" <?= $id === $office_id ? 'selected' : '' ?>><?= escapeHtml($office['name']) ?></option>
                <?php } ?>
            </select>
        </div>
        <div class="form-text">Where they work from - the main office, or one of the <a href="/agent/locations.php?client_id=<?= ownClientId() ?>" target="_blank">locations on your own company's client record</a>. Their trips start there, and the emails about their tickets show its address and phone.</div>
    </div>
    <?php return ob_get_clean();
}

/** Save the Office picker for an agent - nothing when the form didn't have it. What changed, for the audit log, or ''. */
function officeUserSave($user_id, array $post) {
    if (!isset($post['office_id'])) {
        return '';
    }
    $before = officeIdForUser($user_id);
    $after = officeIdFrom($post['office_id']);
    if ($before === $after) {
        return '';
    }
    officeSetUser($user_id, $after);
    return 'office ' . office($after)['name'];
}

/*
 * ---------- Trips ----------
 */

/** Where a new trip by this driver starts - their office's address, '' when they work from the main one. */
function officeTripStart($driver_id) {
    $office_id = officeIdForUser($driver_id);
    return $office_id ? officeAddressLine(office($office_id)) : '';
}

/** Every office's address, for the trip form's From list - the main one first. */
function officeTripPlaces() {
    $places = [];
    foreach (officesAll() as $office) {
        $line = officeAddressLine($office);
        if ($line !== '' && !in_array($line, $places, true)) {
            $places[] = $line;
        }
    }
    return $places;
}

/** Each driver's office address - driver id => address - for a new trip's From to follow the driver. Empty with no other office. */
function officeTripStarts(array $driver_ids) {
    if (!offices()) {
        return [];
    }
    $starts = [];
    foreach ($driver_ids as $driver_id) {
        $starts[intval($driver_id)] = officeAddressLine(officeForUser($driver_id));
    }
    return $starts;
}

/*
 * ---------- Ticket emails ----------
 */

/**
 * The foot of an email about a ticket, when the agent on it works from another
 * office - the one assigned, else the agent sending it: ['address', 'contact'],
 * the office's phone standing in for the company's (the company's when it has
 * none), with the support address. null for the main office - the company's foot then.
 */
function officeTicketFoot($row) {
    global $session_user_id;
    if (!is_array($row) || !offices()) {
        return null;
    }
    $user_id = intval($row['ticket_assigned_to'] ?? 0) ?: intval($session_user_id ?? 0);
    $office_id = $user_id ? officeIdForUser($user_id) : 0;
    if (!$office_id) {
        return null;
    }
    $office = office($office_id);
    $company = billingCompany();
    return [
        'address' => formatAddress($office['address'], $office['city'], $office['state'], $office['zip'], $office['country'] !== '' ? $office['country'] : (string) ($company['company_country'] ?? ''), ', '),
        'contact' => implode('  ·  ', array_filter([
            $office['phone_display'] !== '' ? $office['phone_display'] : (string) ($company['phone_display'] ?? ''),
            (string) (ticketEmailFrom()['email'] ?? ''),
            (string) ($company['company_website'] ?? ''),
        ])),
    ];
}
