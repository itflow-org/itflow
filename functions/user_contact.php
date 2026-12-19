<?php

/*
 * ITFlow - agents and their contact
 *
 * An agent can be linked to one contact on your own company's client record (clientIsOwn(), functions/auth.php) -
 * users.user_contact_id (database 4.8.9), set with Contact on Edit User. The contact is where their title, department,
 * phones and devices are kept: the agent's quick look and profile read them through the link, and nothing is copied.
 * The agent keeps their own name, picture and sign-in, and the contact shows the agent's picture when it has none.
 *
 * A linked contact signs in as an agent, so it has no client portal access: a contact with it can't be linked, and one
 * that is linked isn't given it. The link counts only while the contact is on your own record and not archived, and
 * deleting the contact takes it off.
 *
 * An agent's signature can have {title}, {department}, {phone} and {mobile} in it, filled in from their contact when a
 * reply is emailed (userSignatureHtml()) - empty without one.
 */

/** Has the 4.8.9 update made users.user_contact_id? */
function userContactsReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.8.9', '>=');
    }
    return $ready;
}

/** The SQL that joins an agent's contact while the link counts - on your own record, not archived. '' when it can't. */
function userContactJoinSql() {
    $own = ownClientId();
    return $own && userContactsReady() ? "JOIN contacts ON contact_id = user_contact_id AND contact_client_id = $own AND contact_archived_at IS NULL" : '';
}

/** The agent's contact, while the link counts - its name, title, department, email, phones, photo and client - or null. */
function userContact($user_id) {
    global $mysqli;
    $join = userContactJoinSql();
    if ($join === '') {
        return null;
    }
    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_title, contact_department, contact_email,
            contact_phone, contact_phone_country_code, contact_extension, contact_mobile, contact_mobile_country_code, contact_photo, contact_client_id
        FROM users $join WHERE user_id = " . intval($user_id))) ?: null;
}

/** The agent a contact is linked to, while the link counts - user_id, user_name, user_avatar, user_archived_at - or null. */
function contactAgent($contact_id) {
    global $mysqli;
    $join = userContactJoinSql();
    if ($join === '') {
        return null;
    }
    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_id, user_name, user_avatar, user_archived_at FROM users $join
        WHERE user_contact_id = " . intval($contact_id) . " AND user_type = 1 LIMIT 1")) ?: null;
}

/** The devices assigned to the agent's contact - asset_id, asset_name, asset_type, asset_client_id - newest first. */
function userContactAssets($contact_id) {
    global $mysqli;
    $contact_id = intval($contact_id);
    $sql = mysqli_query($mysqli, "SELECT assets.asset_id, asset_name, asset_type, asset_client_id FROM contact_assets
        JOIN assets ON assets.asset_id = contact_assets.asset_id AND asset_archived_at IS NULL
        WHERE contact_assets.contact_id = $contact_id ORDER BY assets.asset_id DESC");
    $assets = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $assets[] = $row;
    }
    return $assets;
}

/** Contact on Edit User and an admin's own profile - one of your own company's record's contacts, with a quick add filled in with the agent's name and email. '' when there's no record set. */
function userContactField(array $user) {
    global $mysqli;
    $own = ownClientId();
    if (!$own || !userContactsReady()) {
        return '';
    }
    $user_id = intval($user['user_id']);
    // Their contact while the link counts - one that has gone, or is on another record now, is none
    $picked = intval(userContact($user_id)['contact_id'] ?? 0);
    // None yet - the contact with their email, free to link, is picked for them, so Save links them (the form says so)
    $suggested = $picked ? 0 : intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT contact_id FROM contacts
        WHERE contact_client_id = $own AND contact_archived_at IS NULL AND contact_user_id = 0 AND " . contactEmailSql($user['user_email'] ?? '') . "
        AND NOT EXISTS (SELECT 1 FROM users WHERE user_contact_id = contact_id) ORDER BY contact_id LIMIT 1"))[0] ?? 0);
    // Not one with portal access, nor another agent's - unless it is this one's already
    $sql = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_title, contact_email FROM contacts
        WHERE contact_client_id = $own AND contact_archived_at IS NULL
        AND ((contact_user_id = 0 AND NOT EXISTS (SELECT 1 FROM users WHERE user_contact_id = contact_id AND user_id <> $user_id)) OR contact_id = $picked)
        ORDER BY contact_name ASC");
    ob_start(); ?>
    <div class="col-12" data-user-contact>
        <label class="form-label">Contact</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-address-card"></i></span>
            <select class="form-select select2" name="contact_id">
                <option value="0">- None -</option>
                <?php while ($row = mysqli_fetch_assoc($sql)) { ?>
                    <option value="<?= intval($row['contact_id']) ?>" <?= intval($row['contact_id']) === ($picked ?: $suggested) ? 'selected' : '' ?> data-description="<?= escapeHtml(trim($row['contact_title'] . ($row['contact_title'] && $row['contact_email'] ? ' - ' : '') . $row['contact_email'])) ?>"><?= escapeHtml($row['contact_name']) ?></option>
                <?php } ?>
            </select>
            <?= quickAddButton('contact', $own, 'btn btn-outline-secondary', ['name' => $user['user_name'], 'email' => $user['user_email']]) ?>
        </div>
        <?php if ($suggested) { ?>
            <div class="form-text text-primary-emphasis" data-user-contact-suggested><i class="fas fa-fw fa-magic me-1"></i>Picked for you - it has their email. Save links them, or pick None.</div>
        <?php } ?>
        <div class="form-text">Who they are on your own company's client record - their title, department, phones and devices come from it. A contact who signs in to the client portal can't be picked: an agent's contact signs in as an agent.</div>
    </div>
    <?php return ob_get_clean();
}

/*
 * Save Contact from Edit User or an admin's own profile - nothing when the form didn't have it. Refused, with $error, for a contact not on
 * your own record, another agent's, or one with client portal access. What changed, for the audit log, or ''.
 */
function userContactSave($user_id, array $post, &$error = '') {
    global $mysqli;
    $own = ownClientId();
    if (!isset($post['contact_id']) || !$own || !userContactsReady()) {
        return '';
    }
    $user_id = intval($user_id);
    $contact_id = intval($post['contact_id']);
    $before = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_contact_id FROM users WHERE user_id = $user_id"))[0] ?? 0);
    if ($contact_id === $before) {
        return '';
    }
    if ($contact_id) {
        $contact = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_name, contact_user_id, contact_client_id, contact_archived_at,
            (SELECT user_name FROM users WHERE user_contact_id = contact_id AND user_id <> $user_id LIMIT 1) AS other_agent
            FROM contacts WHERE contact_id = $contact_id"));
        if (!$contact || intval($contact['contact_client_id']) !== $own || $contact['contact_archived_at']) {
            $error = "That contact isn't on your own company's client record any more - pick another.";
            return '';
        }
        $name = escapeHtml($contact['contact_name']);
        if ($contact['other_agent'] !== null) {
            $error = "<strong>$name</strong> is " . escapeHtml($contact['other_agent']) . "'s contact already - one contact for each agent.";
            return '';
        }
        if (intval($contact['contact_user_id'])) {
            $error = "<strong>$name</strong> can sign in to the client portal - an agent's contact signs in as an agent. Take away their portal access on the contact first.";
            return '';
        }
    }
    mysqli_query($mysqli, "UPDATE users SET user_contact_id = $contact_id WHERE user_id = $user_id");
    return $contact_id ? 'contact ' . getFieldById('contacts', $contact_id, 'contact_name') : 'no contact';
}

/** Deleted contacts are no agent's - their links taken off. */
function userContactUnlink(array $contact_ids) {
    global $mysqli;
    $contact_ids = array_filter(array_map('intval', $contact_ids));
    if ($contact_ids && userContactsReady()) {
        mysqli_query($mysqli, "UPDATE users SET user_contact_id = 0 WHERE user_contact_id IN (" . implode(',', $contact_ids) . ")");
    }
}

/** An agent's contact on their quick look and profile - title and department, phones, and devices. $links: the contact's page and the devices' (an agent who can open your own record). */
function userContactHtml(array $contact, $links = true) {
    $client_id = intval($contact['contact_client_id']);
    $contact_id = intval($contact['contact_id']);
    $role = trim($contact['contact_title'] . ($contact['contact_title'] && $contact['contact_department'] ? ', ' : '') . $contact['contact_department']);
    $phone = contactPhoneLink($contact['contact_phone'], $contact['contact_phone_country_code'], $contact['contact_extension']);
    $mobile = contactPhoneLink($contact['contact_mobile'], $contact['contact_mobile_country_code']);
    $assets = userContactAssets($contact_id);
    ob_start(); ?>
    <div data-user-contact-card>
        <div>
            <?php if ($links) { ?>
                <a href="/agent/contact.php?client_id=<?= $client_id ?>&contact_id=<?= $contact_id ?>"><?= escapeHtml($contact['contact_name']) ?></a>
            <?php } else { ?>
                <?= escapeHtml($contact['contact_name']) ?>
            <?php } ?>
            <?php if ($role !== '') { ?><span class="text-body-secondary"> &middot; <?= escapeHtml($role) ?></span><?php } ?>
        </div>
        <?php if ($phone || $mobile) { ?>
            <div class="small d-flex flex-wrap column-gap-3">
                <?php if ($phone) { ?><span><i class="fas fa-fw fa-phone text-body-secondary me-1"></i><?= $phone ?></span><?php } ?>
                <?php if ($mobile) { ?><span><i class="fas fa-fw fa-mobile-alt text-body-secondary me-1"></i><?= $mobile ?></span><?php } ?>
            </div>
        <?php } ?>
        <?php if ($assets) { ?>
            <div class="small d-flex flex-wrap column-gap-3">
                <?php foreach ($assets as $asset) { ?>
                    <span><i class="fas fa-fw fa-<?= escapeHtml(getAssetIcon($asset['asset_type'])) ?> text-body-secondary me-1"></i><?php if ($links) { ?><a href="/agent/asset.php?client_id=<?= intval($asset['asset_client_id']) ?>&asset_id=<?= intval($asset['asset_id']) ?>"><?= escapeHtml($asset['asset_name']) ?></a><?php } else { ?><?= escapeHtml($asset['asset_name']) ?><?php } ?></span>
                <?php } ?>
            </div>
        <?php } ?>
    </div>
    <?php return ob_get_clean();
}

/** The agent's signature, with {title}, {department}, {phone} and {mobile} filled in from their contact - empty without one. HTML. */
function userSignatureHtml($user_id) {
    $signature = (string) getFieldById('user_settings', intval($user_id), 'user_config_signature');
    if ($signature === '' || strpos($signature, '{') === false) {
        return $signature;
    }
    $contact = userContact($user_id) ?? [];
    $number = function ($number, $country_code, $extension = '') {
        $number = (string) $number;
        return $number === '' ? '' : formatPhoneNumber($number, $country_code) . ((string) $extension !== '' ? ' x' . $extension : '');
    };
    $fill = [
        '{title}' => (string) ($contact['contact_title'] ?? ''),
        '{department}' => (string) ($contact['contact_department'] ?? ''),
        '{phone}' => $number($contact['contact_phone'] ?? '', $contact['contact_phone_country_code'] ?? '', $contact['contact_extension'] ?? ''),
        '{mobile}' => $number($contact['contact_mobile'] ?? '', $contact['contact_mobile_country_code'] ?? ''),
    ];
    return str_ireplace(array_keys($fill), array_map('escapeHtml', array_values($fill)), $signature);
}
