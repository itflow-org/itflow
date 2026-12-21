<?php

/*
 * ITFlow - GET/POST request handler for vendors
 *
 * A client's vendors are the client module's; ours (no client) are the
 * financial module's - vendorEnforce() (functions/vendor.php) checks the right
 * one, and the client access, for the vendor a request names rather than for
 * whatever the form says. Documents, files and portal logins are linked to a
 * vendor through post/link.php; the notes save through ajax.php. The people
 * at a vendor are added, changed and taken off here, by anyone who may change
 * the vendor.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

/** The vendor a request names, once the agent may do this to it - or back with an error if it is gone. */
function vendorForRequest($vendor_id, $level) {
    global $client_id;
    $row = vendorRow($vendor_id);
    if (!$row) {
        flashAlert('That vendor no longer exists', 'error');
        redirect();
    }
    $client_id = intval($row['vendor_client_id']);
    vendorEnforce($client_id, $level);
    return $row;
}

/** Back to the list a vendor was on - its own page is gone once it is deleted. */
function vendorRedirectAfterDelete($client_id) {
    if (strpos($_SERVER['HTTP_REFERER'] ?? '', '/vendor.php') !== false) {
        redirect($client_id ? "vendors.php?client_id=$client_id&archived=1" : 'vendors.php?archived=1');
    }
    redirect();
}

/**
 * Insert a vendor from a form's fields for this client - one of ours for your own company (vendorClientId()) - with the
 * account manager it gives as its main contact. The new id, or 0 without a name.
 */
function vendorCreate($fields, $client_id) {
    global $mysqli;
    $set = vendorFormSet($fields);
    if ($set === null) {
        return 0;
    }
    mysqli_query($mysqli, "INSERT INTO vendors SET $set, vendor_client_id = " . vendorClientId($client_id));
    $vendor_id = intval(mysqli_insert_id($mysqli));
    vendorAccountManagerSave($vendor_id, $fields);
    return $vendor_id;
}

/** A contact at a vendor a request names, with their vendor, once the agent may change that vendor - or back with an error. */
function vendorContactForRequest($vendor_contact_id) {
    $person = vendorContactRow($vendor_contact_id);
    if (!$person) {
        flashAlert('That contact is no longer on the vendor', 'error');
        redirect();
    }
    return [$person, vendorForRequest($person['vendor_contact_vendor_id'], 2)];
}

if (isset($_POST['add_vendor'])) {

    validateCSRFToken();

    $client_id = intval($_POST['client_id'] ?? 0);
    vendorEnforce($client_id, 2);
    if ($client_id && !getFieldById('clients', $client_id, 'client_name')) {
        inlineSaveAnswer(['ok' => false, 'error' => 'That client no longer exists.']);
        flashAlert('That client no longer exists', 'error');
        redirect();
    }

    $vendor_id = vendorCreate($_POST, $client_id);
    if (!$vendor_id) {
        inlineSaveAnswer(['ok' => false, 'error' => 'A vendor needs a name.']);
        flashAlert('A vendor needs a name', 'error');
        redirect();
    }

    vendorSetTags($vendor_id, $_POST['tags'] ?? []);

    $name = trim($_POST['name']);
    $template_note = intval($_POST['vendor_template_id'] ?? 0) ? ' from a template' : '';
    logAudit("Vendor", "Create", "$session_name created vendor " . escapeSql($name) . $template_note, $client_id, $vendor_id);

    inlineSaveAnswer(['ok' => true, 'value' => (string) $vendor_id, 'label' => $name, 'message' => "Vendor $name created"]);

    flashAlert("Vendor <strong>$name</strong> created");

    redirect();

}

// Kept for anything still posting the old New from Template form - the vendor form now does both
if (isset($_POST['add_vendor_from_template'])) {

    validateCSRFToken();

    $client_id = intval($_POST['client_id'] ?? 0);
    vendorEnforce($client_id, 2);

    $template = vendorTemplateRow($_POST['vendor_template_id'] ?? 0);
    if (!$template) {
        flashAlert('That template no longer exists', 'error');
        redirect();
    }

    $vendor_id = vendorCreate(vendorTemplateFormFields($template), $client_id);

    logAudit("Vendor", "Create", "$session_name created vendor " . escapeSql($template['vendor_template_name']) . " from a template", $client_id, $vendor_id);

    flashAlert("Vendor <strong>{$template['vendor_template_name']}</strong> created from template");

    redirect();

}

/*
 * One template, added as a vendor to several clients at once - a new standard
 * vendor rolled out everywhere. A client that already has a vendor made from
 * this template is left alone.
 */
if (isset($_POST['add_vendor_template_to_clients'])) {

    validateCSRFToken();

    enforceUserPermission('module_client', 2);

    $template = vendorTemplateRow($_POST['vendor_template_id'] ?? 0);
    if (!$template) {
        flashAlert('That template no longer exists', 'error');
        redirect();
    }
    $template_id = intval($template['vendor_template_id']);
    $fields = vendorTemplateFormFields($template);

    $added = $already = 0;
    foreach (array_unique(array_filter(array_map('intval', (array) ($_POST['client_ids'] ?? [])))) as $target_client_id) {
        // Your own company's vendors are ours - not a client's to roll a template out to
        if (clientIsOwn($target_client_id) || !hasClientAccess($target_client_id) || !getFieldById('clients', $target_client_id, 'client_name')) {
            continue;
        }
        if (mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM vendors WHERE vendor_client_id = $target_client_id AND vendor_template_id = $template_id AND vendor_archived_at IS NULL LIMIT 1"))) {
            $already++;
            continue;
        }
        $vendor_id = vendorCreate($fields, $target_client_id);
        logAudit("Vendor", "Create", "$session_name created vendor " . escapeSql($template['vendor_template_name']) . " from a template", $target_client_id, $vendor_id);
        $added++;
    }

    flashAlert("Added <strong>{$template['vendor_template_name']}</strong> to <strong>$added</strong> client" . ($added === 1 ? '' : 's') . ($already ? " - $already already had it" : ''));

    redirect();

}

/* The vendors a request names that this agent may change - vendor id => row. */
function vendorsForRequest(array $vendor_ids) {
    $vendors = [];
    foreach (array_unique(array_filter(array_map('intval', array_filter($vendor_ids, 'is_scalar')))) as $vendor_id) {
        $row = vendorRow($vendor_id);
        if ($row && vendorCan($row['vendor_client_id'], 2)) {
            $vendors[$vendor_id] = $row;
        }
    }
    return $vendors;
}

/*
 * Vendors made from a template brought in line with it - the fields picked,
 * where they differ (vendorTemplateBringInLine()). Their account number, PIN
 * and account manager are never touched. From the template's page, the
 * vendor's page, or the window either opens.
 */
if (isset($_POST['update_vendors_from_template'])) {

    validateCSRFToken();

    $template = vendorTemplateInfo($_POST['vendor_template_id'] ?? 0);
    if (!$template) {
        flashAlert('That template no longer exists', 'error');
        redirect();
    }
    $vendors = vendorsForRequest((array) ($_POST['vendor_ids'] ?? []));
    $keys = array_map('strval', array_filter((array) ($_POST['fields'] ?? []), 'is_scalar'));
    if (!$vendors || !$keys) {
        flashAlert(!$vendors ? 'Pick the vendors to bring in line' : 'Tick the fields to take from the template', 'error');
        redirect();
    }

    $changed = vendorTemplateBringInLine($template['vendor_template_id'], array_keys($vendors), $keys);
    foreach ($changed as $vendor_id => $vendor) {
        logAudit("Vendor", "Edit", "$session_name brought vendor " . escapeSql($vendor['name']) . " in line with template " . escapeSql($template['vendor_template_name']) . " - " . escapeSql(mb_strtolower(implode(', ', $vendor['fields']))), $vendor['client_id'], $vendor_id);
    }

    flashAlert($changed ? "Brought " . count($changed) . " vendor" . (count($changed) === 1 ? '' : 's') . " in line with <strong>" . escapeHtml($template['vendor_template_name']) . "</strong>" : 'Nothing to change - they already say what the template says', $changed ? 'success' : 'warning');

    redirect();

}

/*
 * Vendors made by hand linked to a template, as if made from it - so they
 * count as made from it, and are kept in step with it. With bring, every
 * field they differ in is taken from it too.
 */
if (isset($_POST['link_vendors_to_template'])) {

    validateCSRFToken();

    $template = vendorTemplateInfo($_POST['vendor_template_id'] ?? 0);
    if (!$template || $template['vendor_template_archived_at']) {
        flashAlert($template ? 'That template is archived - restore it to link vendors to it' : 'That template no longer exists', 'error');
        redirect();
    }
    $vendors = vendorsForRequest((array) ($_POST['vendor_ids'] ?? []));
    $linked = vendorTemplateLink($template['vendor_template_id'], array_keys($vendors));
    foreach ($linked as $vendor_id => $vendor) {
        logAudit("Vendor", "Edit", "$session_name linked vendor " . escapeSql($vendor['name']) . " to template " . escapeSql($template['vendor_template_name']), $vendor['client_id'], $vendor_id);
    }
    $changed = !empty($_POST['bring']) && $linked ? vendorTemplateBringInLine($template['vendor_template_id'], array_keys($linked), VENDOR_TEMPLATE_SHARED) : [];
    foreach ($changed as $vendor_id => $vendor) {
        logAudit("Vendor", "Edit", "$session_name brought vendor " . escapeSql($vendor['name']) . " in line with template " . escapeSql($template['vendor_template_name']) . " - " . escapeSql(mb_strtolower(implode(', ', $vendor['fields']))), $vendor['client_id'], $vendor_id);
    }

    flashAlert($linked ? "Linked " . count($linked) . " vendor" . (count($linked) === 1 ? '' : 's') . " to <strong>" . escapeHtml($template['vendor_template_name']) . "</strong>" . ($changed ? ", bringing " . count($changed) . " in line" : '')
        : 'Nothing to link - they are made from a template already', $linked ? 'success' : 'warning');

    redirect();

}

/* A vendor no longer made from its template - it stays as it is, and is no longer kept in step. */
if (isset($_GET['unlink_vendor_template'])) {

    validateCSRFToken();

    $row = vendorForRequest($_GET['unlink_vendor_template'], 2);
    $vendor_id = intval($row['vendor_id']);
    if (intval($row['vendor_template_id'])) {
        mysqli_query($mysqli, "UPDATE vendors SET vendor_template_id = 0 WHERE vendor_id = $vendor_id");
        logAudit("Vendor", "Edit", "$session_name unlinked vendor " . escapeSql($row['vendor_name']) . " from template " . escapeSql((string) $row['vendor_template_name']), $client_id, $vendor_id);
        flashAlert("<strong>" . escapeHtml($row['vendor_name']) . "</strong> is no longer linked to <strong>" . escapeHtml((string) $row['vendor_template_name']) . "</strong>");
    }

    redirect();

}

if (isset($_POST['edit_vendor'])) {

    validateCSRFToken();

    $row = vendorForRequest($_POST['vendor_id'] ?? 0, 2);
    $vendor_id = intval($row['vendor_id']);

    $set = vendorFormSet($_POST);
    if ($set === null) {
        flashAlert('A vendor needs a name', 'error');
        redirect();
    }

    mysqli_query($mysqli, "UPDATE vendors SET $set WHERE vendor_id = $vendor_id");

    // Only a form that showed the tags changes them
    if (isset($_POST['tags_form'])) {
        vendorSetTags($vendor_id, $_POST['tags'] ?? []);
    }

    $name = trim($_POST['name']);
    logAudit("Vendor", "Edit", "$session_name edited vendor " . escapeSql($name), $client_id, $vendor_id);

    flashAlert("Vendor <strong>$name</strong> saved");

    redirect();

}

if (isset($_POST['add_vendor_contact'])) {

    validateCSRFToken();

    $row = vendorForRequest($_POST['vendor_id'] ?? 0, 2);
    $vendor_id = intval($row['vendor_id']);

    $vendor_contact_id = vendorContactAdd($vendor_id, $_POST);
    if (!$vendor_contact_id) {
        flashAlert('A contact needs a name', 'error');
        redirect();
    }
    if (!empty($_POST['primary'])) {
        vendorContactMakeMain($vendor_contact_id);
    }

    $name = trim($_POST['name']);
    logAudit("Vendor", "Edit", "$session_name added " . escapeSql($name) . " to vendor " . escapeSql($row['vendor_name']), $client_id, $vendor_id);

    flashAlert("<strong>$name</strong> added to <strong>{$row['vendor_name']}</strong>");

    redirect();

}

if (isset($_POST['edit_vendor_contact'])) {

    validateCSRFToken();

    [$person, $row] = vendorContactForRequest($_POST['vendor_contact_id'] ?? 0);
    $vendor_contact_id = intval($person['vendor_contact_id']);

    $set = vendorContactFormSet($_POST);
    if ($set === null) {
        flashAlert('A contact needs a name', 'error');
        redirect();
    }
    mysqli_query($mysqli, "UPDATE vendor_contacts SET $set WHERE vendor_contact_id = $vendor_contact_id");
    if (!empty($_POST['primary'])) {
        vendorContactMakeMain($vendor_contact_id);
    }

    $name = trim($_POST['name']);
    logAudit("Vendor", "Edit", "$session_name edited " . escapeSql($name) . " at vendor " . escapeSql($row['vendor_name']), $client_id, intval($row['vendor_id']));

    flashAlert("<strong>$name</strong> saved");

    redirect();

}

if (isset($_GET['main_vendor_contact'])) {

    validateCSRFToken();

    [$person, $row] = vendorContactForRequest($_GET['main_vendor_contact']);
    vendorContactMakeMain($person['vendor_contact_id']);

    logAudit("Vendor", "Edit", "$session_name made " . escapeSql($person['vendor_contact_name']) . " the main contact at vendor " . escapeSql($row['vendor_name']), $client_id, intval($row['vendor_id']));

    flashAlert("<strong>{$person['vendor_contact_name']}</strong> is the main contact at <strong>{$row['vendor_name']}</strong>");

    redirect();

}

if (isset($_GET['delete_vendor_contact'])) {

    validateCSRFToken();

    [$person, $row] = vendorContactForRequest($_GET['delete_vendor_contact']);
    $vendor_id = intval($row['vendor_id']);

    mysqli_query($mysqli, "DELETE FROM vendor_contacts WHERE vendor_contact_id = " . intval($person['vendor_contact_id']));
    vendorContactsKeepMain($vendor_id);

    logAudit("Vendor", "Edit", "$session_name took " . escapeSql($person['vendor_contact_name']) . " off vendor " . escapeSql($row['vendor_name']), $client_id, $vendor_id);

    flashAlert("<strong>{$person['vendor_contact_name']}</strong> taken off <strong>{$row['vendor_name']}</strong>", 'error');

    redirect();

}

if (isset($_GET['favorite_vendor']) || isset($_GET['unfavorite_vendor'])) {

    validateCSRFToken();

    $favorite = isset($_GET['favorite_vendor']) ? 1 : 0;
    $row = vendorForRequest($favorite ? $_GET['favorite_vendor'] : $_GET['unfavorite_vendor'], 2);
    $vendor_id = intval($row['vendor_id']);

    mysqli_query($mysqli, "UPDATE vendors SET vendor_favorite = $favorite WHERE vendor_id = $vendor_id");

    logAudit("Vendor", "Edit", "$session_name " . ($favorite ? 'favorited' : 'unfavorited') . " vendor " . escapeSql($row['vendor_name']), $client_id, $vendor_id);

    redirect();

}

if (isset($_GET['archive_vendor'])) {

    validateCSRFToken();

    $row = vendorForRequest($_GET['archive_vendor'], 2);
    $vendor_id = intval($row['vendor_id']);

    $undo = undoArchiveBefore('vendor', $vendor_id); // for Undo on the message
    mysqli_query($mysqli, "UPDATE vendors SET vendor_archived_at = NOW() WHERE vendor_id = $vendor_id");

    logAudit("Vendor", "Archive", "$session_name archived vendor " . escapeSql($row['vendor_name']), $client_id, $vendor_id);

    flashAlert("Vendor <strong>{$row['vendor_name']}</strong> archived", 'error');
    undoOfferArchive($undo);

    redirect();

}

if (isset($_GET['restore_vendor'])) {

    validateCSRFToken();

    $row = vendorForRequest($_GET['restore_vendor'], 2);
    $vendor_id = intval($row['vendor_id']);

    mysqli_query($mysqli, "UPDATE vendors SET vendor_archived_at = NULL WHERE vendor_id = $vendor_id");

    logAudit("Vendor", "Restore", "$session_name restored vendor " . escapeSql($row['vendor_name']), $client_id, $vendor_id);

    flashAlert("Vendor <strong>{$row['vendor_name']}</strong> restored");

    redirect();

}

if (isset($_GET['delete_vendor'])) {

    validateCSRFToken();

    $row = vendorForRequest($_GET['delete_vendor'], 3);
    $vendor_id = intval($row['vendor_id']);

    $blocker = vendorDeleteBlocker($vendor_id);
    if ($blocker) {
        flashAlert("<strong>{$row['vendor_name']}</strong> was not deleted - $blocker", 'error');
        redirect();
    }

    // What came from them stays, from no vendor; tags and links go with it
    vendorClearReferences($vendor_id);
    mysqli_query($mysqli, "DELETE FROM vendors WHERE vendor_id = $vendor_id");

    logAudit("Vendor", "Delete", "$session_name deleted vendor " . escapeSql($row['vendor_name']), $client_id);

    flashAlert("Vendor <strong>{$row['vendor_name']}</strong> deleted", 'error');

    vendorRedirectAfterDelete($client_id);

}

/*
 * Vendors merged into the one to keep (agent/modals/vendor/vendor_merge.php, functions/vendor.php vendorMerge()) - all
 * ours, or all one client's. It takes what deleting one does.
 */
if (isset($_POST['merge_vendors'])) {

    validateCSRFToken();

    $into = vendorForRequest($_POST['into_vendor_id'] ?? 0, 3);
    $into_id = intval($into['vendor_id']);
    $merging = [];
    foreach (array_unique(array_map('intval', array_filter((array) ($_POST['vendor_ids'] ?? []), 'is_scalar'))) as $from_id) {
        if ($from_id !== $into_id && ($from = vendorRow($from_id)) && vendorClientId($from['vendor_client_id']) === vendorClientId($into['vendor_client_id'])) {
            $merging[] = $from;
        }
    }
    if (!$merging || $into['vendor_archived_at']) {
        flashAlert('Pick another vendor on the same list to merge into', 'error');
        redirect();
    }

    foreach ($merging as $from) {
        $from_id = intval($from['vendor_id']);
        $moved = vendorKeptText(vendorKeptCounts([$from_id])[$from_id]);
        vendorMerge($from_id, $into_id);
        logAudit("Vendor", "Merge", "$session_name merged vendor " . escapeSql($from['vendor_name']) . ", added " . formatDate($from['vendor_created_at']) . ", into " . escapeSql($into['vendor_name']) . ($moved !== '' ? " - $moved" : ''), $client_id, $into_id);
    }

    $name = '<strong>' . escapeHtml($into['vendor_name']) . '</strong>';
    if (count($merging) > 1) {
        flashAlert('Merged <strong>' . count($merging) . "</strong> vendors into $name");
    } elseif (mb_strtolower(trim($from['vendor_name'])) === mb_strtolower(trim($into['vendor_name']))) {
        flashAlert("Merged the two $name vendors" . ($moved !== '' ? " - $moved moved" : ''));
    } else {
        flashAlert('<strong>' . escapeHtml($from['vendor_name']) . "</strong> merged into $name" . ($moved !== '' ? " - $moved moved" : ''));
    }

    redirect('vendor.php?' . ($client_id ? "client_id=$client_id&" : '') . "vendor_id=$into_id");

}

if (isset($_POST['bulk_archive_vendors'])) {

    validateCSRFToken();

    $undo = undoArchiveBefore('vendor', $_POST['vendor_ids'] ?? []); // for Undo on the message
    $count = 0;
    foreach (array_unique(array_map('intval', (array) ($_POST['vendor_ids'] ?? []))) as $vendor_id) {
        $row = vendorRow($vendor_id);
        if (!$row || $row['vendor_archived_at']) {
            continue;
        }
        $client_id = intval($row['vendor_client_id']);
        vendorEnforce($client_id, 2);
        mysqli_query($mysqli, "UPDATE vendors SET vendor_archived_at = NOW() WHERE vendor_id = $vendor_id");
        logAudit("Vendor", "Archive", "$session_name archived vendor " . escapeSql($row['vendor_name']), $client_id, $vendor_id);
        $count++;
    }

    flashAlert("Archived <strong>$count</strong> vendor" . ($count === 1 ? '' : 's'), 'error');
    undoOfferArchive($undo);

    redirect();

}

if (isset($_POST['bulk_restore_vendors'])) {

    validateCSRFToken();

    $count = 0;
    foreach (array_unique(array_map('intval', (array) ($_POST['vendor_ids'] ?? []))) as $vendor_id) {
        $row = vendorRow($vendor_id);
        if (!$row || !$row['vendor_archived_at']) {
            continue;
        }
        $client_id = intval($row['vendor_client_id']);
        vendorEnforce($client_id, 2);
        mysqli_query($mysqli, "UPDATE vendors SET vendor_archived_at = NULL WHERE vendor_id = $vendor_id");
        logAudit("Vendor", "Restore", "$session_name restored vendor " . escapeSql($row['vendor_name']), $client_id, $vendor_id);
        $count++;
    }

    flashAlert("Restored <strong>$count</strong> vendor" . ($count === 1 ? '' : 's'));

    redirect();

}

if (isset($_POST['bulk_delete_vendors'])) {

    validateCSRFToken();

    $count = 0;
    $kept = [];
    foreach (array_unique(array_map('intval', (array) ($_POST['vendor_ids'] ?? []))) as $vendor_id) {
        $row = vendorRow($vendor_id);
        if (!$row) {
            continue;
        }
        $client_id = intval($row['vendor_client_id']);
        vendorEnforce($client_id, 3);
        if (vendorDeleteBlocker($vendor_id)) {
            $kept[] = $row['vendor_name'];
            continue;
        }
        vendorClearReferences($vendor_id);
        mysqli_query($mysqli, "DELETE FROM vendors WHERE vendor_id = $vendor_id");
        logAudit("Vendor", "Delete", "$session_name deleted vendor " . escapeSql($row['vendor_name']), $client_id);
        $count++;
    }

    flashAlert("Deleted <strong>$count</strong> vendor" . ($count === 1 ? '' : 's') . ($kept ? ' - kept <strong>' . implode(', ', $kept) . '</strong>, which have expenses booked to them' : ''), 'error');

    redirect();

}

if (isExportRequest('export_vendors')) {

    validateCSRFToken();

    $format = resolveExportFormat($_POST['export_vendors']);

    // Filters inherited from the vendors page - mirrors agent/vendors.php
    $filter_summary = [];

    // Archived Filter
    $archived = (isset($_POST['archived']) && $_POST['archived'] == 1);
    if ($archived) {
        $filter_summary['Archived'] = 'Archived only';
    }
    $archive_query = $archived ? "vendor_archived_at IS NOT NULL" : "vendor_archived_at IS NULL";

    if (!empty($_POST['client_id'])) {
        // One client's vendors - ours, on your own company's record
        $client_id = intval($_POST['client_id']);
        if (clientIsOwn($client_id)) {
            vendorEnforce(0, 1);
            $client_query = "AND " . vendorOursSql();
        } else {
            enforceUserPermission('module_client');
            enforceClientAccess();
            $client_query = "AND vendor_client_id = $client_id";
        }
        $client_name = getFieldById('clients', $client_id, 'client_name');
        $file_name_prepend = "$client_name-";
        $filter_summary['Client'] = $client_name;
    } elseif (($_POST['view'] ?? '') === 'clients') {
        // Every client's vendors this agent may see
        enforceUserPermission('module_client');
        $client_id = 0; // for Logging
        $client_query = "AND " . vendorClientsSql();
        $file_name_prepend = "$session_company_name-Client-";
        $filter_summary['Vendors'] = 'Client vendors';
        if (!empty($_POST['client'])) {
            $filter_client_id = intval($_POST['client']);
            $client_query = "AND vendor_client_id = $filter_client_id";
            $filter_summary['Client'] = exportClientName($filter_client_id);
        }
        $archive_query = $archived ? "(client_archived_at IS NOT NULL OR vendor_archived_at IS NOT NULL)" : "(client_archived_at IS NULL AND vendor_archived_at IS NULL)";
    } else {
        // Ours, same as the vendors page
        vendorEnforce(0, 1);
        $client_id = 0; // for Logging
        $client_query = "AND " . vendorOursSql();
        $file_name_prepend = "$session_company_name-";
    }

    // Tags Filter - a vendor with any of them
    $tag_query = '';
    if (isset($_POST['tags']) && is_array($_POST['tags']) && !empty($_POST['tags'])) {
        $tag_filter = implode(",", array_map('intval', $_POST['tags']));
        $tag_query = "AND vendors.vendor_id IN (SELECT vendor_id FROM vendor_tags WHERE tag_id IN ($tag_filter))";

        $tag_names = [];
        $sql_tags = mysqli_query($mysqli, "SELECT tag_name FROM tags WHERE tag_id IN ($tag_filter) ORDER BY tag_name ASC");
        while ($tag_row = mysqli_fetch_assoc($sql_tags)) {
            $tag_names[] = $tag_row['tag_name'];
        }
        $filter_summary['Tags'] = implode(', ', $tag_names);
    }

    // Search Filter
    $q = escapeSql($_POST['q'] ?? '');
    if (!empty($q)) {
        $filter_summary['Search'] = $_POST['q'];
    }

    $sql = mysqli_query(
        $mysqli,
        "SELECT vendors.*, client_name, vendor_contact_name, vendor_contact_phone, vendor_contact_phone_country_code, vendor_contact_email,
            (SELECT GROUP_CONCAT(tag_name ORDER BY tag_name SEPARATOR ', ') FROM vendor_tags JOIN tags ON tags.tag_id = vendor_tags.tag_id WHERE vendor_tags.vendor_id = vendors.vendor_id) AS vendor_tags,
            (SELECT COUNT(*) FROM tickets WHERE ticket_client_id = vendor_client_id AND ticket_vendor_id = vendors.vendor_id AND ticket_resolved_at IS NULL AND ticket_closed_at IS NULL) AS open_case_count
        FROM vendors
        LEFT JOIN clients ON client_id = vendor_client_id
        " . vendorMainContactJoin() . "
        WHERE $archive_query
        AND (vendor_name LIKE '%$q%' OR vendor_description LIKE '%$q%' OR vendor_account_number LIKE '%$q%' OR vendor_website LIKE '%$q%'
            OR vendor_status_page LIKE '%$q%' OR vendor_portal LIKE '%$q%' OR vendor_email LIKE '%$q%' OR vendor_phone LIKE '%$q%' OR vendor_notes LIKE '%$q%'
            OR vendors.vendor_id IN (SELECT vendor_contact_vendor_id FROM vendor_contacts WHERE vendor_contact_name LIKE '%$q%' OR vendor_contact_email LIKE '%$q%'))
        $client_query
        $tag_query
        " . clientScopeSql('vendor_client_id') . "
        ORDER BY client_name ASC, vendor_name ASC"
    );

    $num_rows = mysqli_num_rows($sql);

    guardExportHasRows($num_rows, 'vendors');

    if ($num_rows > 0) {

        guardExportPdfRowCount($format, $num_rows);

        $export = beginExport('vendors', $format, $file_name_prepend . 'Vendors', 'Vendors', summarizeExportFilters($filter_summary));

        while ($row = mysqli_fetch_assoc($sql)) {
            addExportRow($export, $row);
        }

        finishExport($export);
    }

    logAudit("Vendor", "Export", "$session_name exported $num_rows vendor(s) to a " . strtoupper($format) . " file", $client_id);

    exit;

}
