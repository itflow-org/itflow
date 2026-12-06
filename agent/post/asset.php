<?php

/*
 * ITFlow - GET/POST request handler for client assets
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['add_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    require_once 'asset_model.php';

    $client_id = intval($_POST['client_id']);

    enforceClientAccess();

    // The picks have to be this client's own
    $location = assetClientOwnedId('location', $location, $client_id);
    $contact = assetClientOwnedId('contact', $contact, $client_id);
    $vendor = assetClientOwnedId('vendor', $vendor, $client_id);
    $network = assetClientOwnedId('network', $network, $client_id);

    // Only the two credential fields this handler writes - name/description/uri here
    // belong to the asset, not the credential, and have their own column widths.
    // Checked before the asset is created, so an overlong credential can't leave a
    // half-built asset behind. Form maxlength doesn't reach a hand-rolled POST.
    if ($credential_field_too_long = checkCredentialLengths([
        'username' => $_POST['username'] ?? null,
        'password' => $_POST['password'] ?? null,
    ])) {
        flashAlert("Credential <strong>$credential_field_too_long</strong> is too long to store", 'error');
        redirect();
        exit;
    }

    $alert_extended = "";

    mysqli_query($mysqli,"INSERT INTO assets SET asset_name = '$name', asset_description = '$description', asset_type = '$type', asset_make = '$make', asset_model = '$model', asset_serial = '$serial', asset_os = '$os', asset_uri = '$uri', asset_uri_2 = '$uri_2', asset_uri_client = '$uri_client', asset_location_id = $location, asset_vendor_id = $vendor, asset_contact_id = $contact, asset_status = '$status', asset_purchase_reference = '$purchase_reference', asset_purchase_date = $purchase_date, asset_warranty_expire = $warranty_expire, asset_install_date = $install_date, asset_physical_location = '$physical_location', asset_notes = '$notes', asset_favorite = $favorite, asset_client_id = $client_id");

    $asset_id = mysqli_insert_id($mysqli);

    // Tags - asset tags only, and an admin can type a new one in (functions/tags.php)
    tagSetForRecord('asset', $asset_id, (array) ($_POST['tags'] ?? []));

    // Add Photo
    if (isset($_FILES['file']['tmp_name'])) {
        if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

            $file_tmp_path = $_FILES['file']['tmp_name'];

            // directory in which the uploaded file will be moved
            if (!file_exists("../uploads/clients/$client_id")) {
                mkdir("../uploads/clients/$client_id");
            }
            $upload_file_dir = "../uploads/clients/$client_id/";
            $dest_path = $upload_file_dir . $new_file_name;
            move_uploaded_file($file_tmp_path, $dest_path);

            mysqli_query($mysqli,"UPDATE assets SET asset_photo = '$new_file_name' WHERE asset_id = $asset_id");
        }
    }

    // Add Primary Interface
    mysqli_query($mysqli,"INSERT INTO asset_interfaces SET interface_name = '01', interface_mac = '$mac', interface_ip = '$ip', interface_nat_ip = '$nat_ip', interface_ipv6 = '$ipv6', interface_primary = 1, interface_network_id = $network, interface_asset_id = $asset_id");

    // Its type's details, and the ports they count (functions/asset_type.php)
    [$spec_note, $spec_problems] = assetSpecsFromPost($asset_id, $_POST['type'] ?? '', $_POST['spec'] ?? [], $client_id);
    $alert_extended .= $spec_note;

    // A username or a password on its own is enough to keep
    if (trim((string) ($_POST['username'] ?? '')) !== '' || trim((string) ($_POST['password'] ?? '')) !== '') {
        $username = encryptCredentialEntry(trim((string) ($_POST['username'] ?? '')));
        $password = encryptCredentialEntry(trim((string) ($_POST['password'] ?? '')));

        // A vault session that didn't open encrypts to nothing - better no login than one that can never be read
        if ($username === false || $password === false) {
            $alert_extended = ", but not its login - your vault session has expired, so sign in again and add it from the asset";
        } else {
            $username = escapeSql($username);
            $password = escapeSql($password);

            mysqli_query($mysqli,"INSERT INTO credentials SET credential_name = '$name', credential_username = '$username', credential_password = '$password', credential_password_changed_at = NOW(), credential_asset_id = $asset_id, credential_client_id = $client_id");

            $credential_id = mysqli_insert_id($mysqli);

            logAudit("Credential", "Create", "$session_name created login credential for asset $name", $client_id, $credential_id);

            $alert_extended = " along with login credentials";
        }

    }

    // Add to History
    mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = '$status', asset_history_description = '$session_name created $name', asset_history_asset_id = $asset_id");

    logAudit("Asset", "Create", "$session_name created asset $name", $client_id, $asset_id);

    flashAlert("Asset <strong>" . stripslashes($name) . "</strong> created$alert_extended" . ($spec_problems ? ' - not kept: ' . escapeHtml(implode('; ', $spec_problems)) : ''), $spec_problems ? 'warning' : 'success');

    redirect();

}

if (isset($_POST['edit_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    require_once 'asset_model.php';

    $asset_id = intval($_POST['asset_id']);

    // Get Existing Photo and assigned client_id
    $sql = mysqli_query($mysqli,"SELECT asset_photo, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That asset no longer exists.', 'error');
        redirect();
    }
    $existing_file_name = $row['asset_photo'] ?? '';
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    // The picks have to be this client's own
    $location = assetClientOwnedId('location', $location, $client_id);
    $contact = assetClientOwnedId('contact', $contact, $client_id);
    $vendor = assetClientOwnedId('vendor', $vendor, $client_id);
    $network = assetClientOwnedId('network', $network, $client_id);

    mysqli_query($mysqli,"UPDATE assets SET asset_name = '$name', asset_description = '$description', asset_type = '$type', asset_make = '$make', asset_model = '$model', asset_serial = '$serial', asset_os = '$os', asset_uri = '$uri', asset_uri_2 = '$uri_2', asset_uri_client = '$uri_client', asset_location_id = $location, asset_vendor_id = $vendor, asset_contact_id = $contact, asset_status = '$status', asset_purchase_reference = '$purchase_reference', asset_purchase_date = $purchase_date, asset_warranty_expire = $warranty_expire, asset_install_date = $install_date, asset_physical_location = '$physical_location', asset_notes = '$notes', asset_favorite = $favorite WHERE asset_id = $asset_id");

    $sql_interfaces = mysqli_query($mysqli, "SELECT 1 FROM asset_interfaces WHERE interface_asset_id = $asset_id AND interface_primary = 1");

    if(mysqli_num_rows($sql_interfaces) == 0 ) {
        // Add Primary Interface
        mysqli_query($mysqli,"INSERT INTO asset_interfaces SET interface_name = '01', interface_mac = '$mac', interface_ip = '$ip', interface_nat_ip = '$nat_ip', interface_ipv6 = '$ipv6', interface_primary = 1, interface_network_id = $network, interface_asset_id = $asset_id");
    } else {
        // Update Primary Interface
        mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_mac = '$mac', interface_ip = '$ip', interface_nat_ip = '$nat_ip', interface_ipv6 = '$ipv6', interface_network_id = $network WHERE interface_asset_id = $asset_id AND interface_primary = 1");
    }

    // Its type's details, and the ports they count (functions/asset_type.php) - a post without them keeps what it has, less what its type doesn't take
    [$spec_note, $spec_problems] = assetSpecsFromPost($asset_id, $_POST['type'] ?? '', $_POST['spec'] ?? assetSpecs($asset_id), $client_id);

    // Photo - a new upload replaces the old file; Remove only counts when nothing new came in
    $existing_photo_path = $existing_file_name !== '' ? "../uploads/clients/$client_id/" . basename($existing_file_name) : '';
    if (isset($_FILES['file']) && $new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

        if (!is_dir("../uploads/clients/$client_id")) {
            mkdir("../uploads/clients/$client_id", 0755, true);
        }
        move_uploaded_file($_FILES['file']['tmp_name'], "../uploads/clients/$client_id/$new_file_name");

        if ($existing_photo_path && is_file($existing_photo_path)) {
            unlink($existing_photo_path);
        }

        mysqli_query($mysqli,"UPDATE assets SET asset_photo = '$new_file_name' WHERE asset_id = $asset_id");
    } elseif (!empty($_POST['remove_photo']) && $existing_photo_path) {
        if (is_file($existing_photo_path)) {
            unlink($existing_photo_path);
        }
        mysqli_query($mysqli,"UPDATE assets SET asset_photo = NULL WHERE asset_id = $asset_id");
    }

    // Tags - asset tags only, and an admin can type a new one in (functions/tags.php)
    tagSetForRecord('asset', $asset_id, (array) ($_POST['tags'] ?? []));

    // Add to History
    mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = '$status', asset_history_description = '$session_name updated $name', asset_history_asset_id = $asset_id");

    logAudit("Asset", "Edit", "$session_name edited asset $name", $client_id, $asset_id);

    flashAlert("Asset <strong>" . stripslashes($name) . "</strong> saved$spec_note" . ($spec_problems ? ' - not kept: ' . escapeHtml(implode('; ', $spec_problems)) : ''), $spec_problems ? 'warning' : 'success');

    redirect();

}

if (isset($_GET['archive_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_GET['archive_asset']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That asset no longer exists.', 'error');
        redirect();
    }
    $asset_name = escapeSql($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    $undo = undoArchiveBefore('asset', $asset_id); // for Undo on the message
    mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NOW() WHERE asset_id = $asset_id");

    // Add to History
    mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Archived', asset_history_description = '$session_name archived $asset_name', asset_history_asset_id = $asset_id");

    logAudit("Asset", "Archive", "$session_name archived asset $asset_name", $client_id, $asset_id);

    flashAlert("Asset <strong>" . stripslashes($asset_name) . "</strong> archived", 'error');
    undoOfferArchive($undo);

    redirect();

}

if (isset($_GET['restore_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_GET['restore_asset']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That asset no longer exists.', 'error');
        redirect();
    }
    $asset_name = escapeSql($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NULL WHERE asset_id = $asset_id");

    // Add to History
    mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Restored', asset_history_description = '$session_name restored $asset_name', asset_history_asset_id = $asset_id");

    logAudit("Asset", "Restore", "$session_name restored asset $asset_name", $client_id, $asset_id);

    flashAlert("Asset <strong>" . stripslashes($asset_name) . "</strong> restored");

    redirect();

}

if (isset($_GET['delete_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 3);

    $asset_id = intval($_GET['delete_asset']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That asset no longer exists.', 'error');
        redirect();
    }
    $asset_name = escapeSql($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"DELETE FROM assets WHERE asset_id = $asset_id");

    // Out of whatever rack it was in - an item pointing at a deleted asset draws as nothing
    mysqli_query($mysqli,"DELETE FROM rack_units WHERE unit_asset_id = $asset_id");

    // Its logins stay with the client, no longer pointing at an asset that is gone
    credentialsForget('asset', $asset_id);

    // Its device in an RMM keeps no asset - Bring back on its client's row brings it in again (functions/rmm.php)
    $in_rmm = rmmAssetsDeleted([$asset_id]);

    logAudit("Asset", "Delete", "$session_name deleted asset $asset_name", $client_id);

    flashAlert("Asset <strong>" . stripslashes($asset_name) . "</strong> deleted" . ($in_rmm ? ' - the next sync won\'t bring it in again. Bring back on its client\'s row in Admin > Integrations > RMM Providers does.' : ''), 'error');

    redirect();

}

// Link a device from an RMM to another of its client's assets (modals/asset/asset_rmm_link.php)
if (isset($_POST['rmm_link_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $device = rmmDeviceById(intval($_POST['device_id'] ?? 0));
    if (!$device) {
        flashAlert('That device is no longer in its RMM.', 'error');
        redirect();
    }
    $client_id = intval($device['rmm_device_client_id']);

    enforceClientAccess();

    $asset_id = intval($_POST['asset_id'] ?? 0);
    $had = intval($device['rmm_device_asset_id']);
    $had_row = $had ? rmmAssetCurrent($had) : null;
    $problem = rmmDeviceLinkAsset($device, $asset_id);
    if ($problem !== '') {
        flashAlert(escapeHtml($problem), 'error');
        redirect();
    }

    // What the asset picked is missing comes in now
    set_time_limit(180);
    $provider = rmmProviderRow($device['rmm_device_provider_id']);
    $sync = $provider ? rmmWithoutSession(function () use ($provider, $device) {
        return rmmSync($provider, intval($device['rmm_device_rmm_client_id']), 60);
    }) : ['ok' => false, 'note' => ''];

    $message = '<strong>' . escapeHtml($device['rmm_device_hostname']) . '</strong> in ' . escapeHtml(rmmProviderName($device)) . ' linked to <strong>' . escapeHtml((string) getFieldById('assets', $asset_id, 'asset_name')) . '</strong>';
    if (!$sync['ok'] && $sync['note'] !== '') {
        $message .= '. What it is missing comes in at the next sync - ' . escapeHtml($sync['note']);
    }

    // And the asset it had archived, when asked - with Undo
    $undo = null;
    if (!empty($_POST['archive_old']) && $had_row && getFieldById('assets', $had, 'asset_archived_at') === null) {
        $undo = undoArchiveBefore('asset', $had);
        $had_name = escapeSql($had_row['name']);
        mysqli_query($mysqli, "UPDATE assets SET asset_archived_at = NOW() WHERE asset_id = $had");
        mysqli_query($mysqli, "INSERT INTO asset_history SET asset_history_status = 'Archived', asset_history_description = '$session_name archived $had_name', asset_history_asset_id = $had");
        logAudit("Asset", "Archive", "$session_name archived asset $had_name", $client_id, $had);
        $message .= ' - <strong>' . escapeHtml($had_row['name']) . '</strong> archived';
    }

    flashAlert($message, $undo ? 'error' : 'success');
    if ($undo) {
        undoOfferArchive($undo);
    }

    redirect("asset.php?client_id=$client_id&asset_id=$asset_id");

}

// An asset's contact from who is signed in to its device in an RMM (the card on the asset page)
if (isset($_POST['rmm_assign_contact'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_POST['asset_id'] ?? 0);
    $contact_id = intval($_POST['contact_id'] ?? 0);
    $client_id = intval(getFieldById('assets', $asset_id, 'asset_client_id'));
    if (!$client_id || !$contact_id) {
        flashAlert('That asset no longer exists.', 'error');
        redirect();
    }

    enforceClientAccess();

    [$ok, $message] = assetQuickSet($asset_id, 'asset_contact', (string) $contact_id);
    flashAlert(escapeHtml($message !== '' ? $message : 'Assigned'), $ok ? 'success' : 'error');

    redirect();

}

// Assets' contacts from who is signed in to their devices - the ones with nobody assigned (the assets list's Bulk Action)
if (isset($_POST['bulk_rmm_assign_contacts'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['asset_ids'] ?? [])))));
    foreach ($asset_ids as $asset_id) {
        $client_id = intval(getFieldById('assets', $asset_id, 'asset_client_id'));
        enforceClientAccess();
    }

    $counts = rmmAssignUserContacts($asset_ids);
    $assigned = $counts['assigned'];
    $message = $assigned ? "Assigned <strong>$assigned</strong> asset" . ($assigned === 1 ? '' : 's') . ' to who is signed in' : 'Nobody assigned';
    if ($counts['had']) {
        $message .= ". {$counts['had']} already had a contact";
    }
    if ($counts['none']) {
        $message .= ". {$counts['none']} " . ($counts['none'] === 1 ? 'has' : 'have') . " nobody signed in who is one of the client's contacts";
    }
    if ($assigned) {
        logAudit("Asset", "Bulk Edit", "$session_name assigned $assigned assets to their signed-in users");
    }
    flashAlert($message, $assigned ? 'success' : 'info');

    redirect();

}

if (isset($_POST['add_asset_note'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_POST['asset_id']);
    $type = escapeSql($_POST['type']);
    $note = escapeSql($_POST['note']);

    // Get Asset details for logging and alerting
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That asset no longer exists.', 'error');
        redirect();
    }
    $asset_name = escapeSql($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli, "INSERT INTO asset_notes SET asset_note_type = '$type', asset_note = '$note', asset_note_created_by = $session_user_id, asset_note_asset_id = $asset_id");

    $asset_note_id = mysqli_insert_id($mysqli);

    //Logging
    logAudit("Asset", "Edit", "$session_name created a $type note for asset $asset_name", $client_id, $asset_id);

    flashAlert("Note <strong>" . escapeHtml(stripslashes($type)) . "</strong> created for <strong>" . escapeHtml($row['asset_name']) . "</strong>");

    redirect();

}

if (isset($_GET['archive_asset_note'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_note_id = intval($_GET['archive_asset_note']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_note_type, asset_id, asset_name, asset_client_id FROM asset_notes LEFT JOIN assets ON asset_id = asset_note_asset_id WHERE asset_note_id = $asset_note_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That note no longer exists.', 'error');
        redirect();
    }
    $asset_note_type = escapeSql($row['asset_note_type']);
    $asset_name = escapeSql($row['asset_name']);
    $client_id = intval($row['asset_client_id']);
    $asset_id = intval($row['asset_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE asset_notes SET asset_note_archived_at = NOW() WHERE asset_note_id = $asset_note_id");

    logAudit("Asset", "Edit", "$session_name archived note $asset_note_type for $asset_name", $client_id, $asset_id);

    flashAlert("Note <strong>$asset_note_type</strong> archived", 'error');

    redirect();

}

if (isset($_GET['restore_asset_note'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_note_id = intval($_GET['restore_asset_note']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_note_type, asset_id, asset_name, asset_client_id FROM asset_notes LEFT JOIN assets ON asset_id = asset_note_asset_id WHERE asset_note_id = $asset_note_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That note no longer exists.', 'error');
        redirect();
    }
    $asset_note_type = escapeSql($row['asset_note_type']);
    $asset_name = escapeSql($row['asset_name']);
    $client_id = intval($row['asset_client_id']);
    $asset_id = intval($row['asset_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE asset_notes SET asset_note_archived_at = NULL WHERE asset_note_id = $asset_note_id");

    logAudit("Asset", "Edit", "$session_name restored note $asset_note_type for $asset_name", $client_id, $asset_id);

    flashAlert("Note <strong>$asset_note_type</strong> restored");

    redirect();

}

if (isset($_GET['delete_asset_note'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 3);

    $asset_note_id = intval($_GET['delete_asset_note']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_note_type, asset_id, asset_name, asset_client_id FROM asset_notes LEFT JOIN assets ON asset_id = asset_note_asset_id WHERE asset_note_id = $asset_note_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That note no longer exists.', 'error');
        redirect();
    }
    $asset_note_type = escapeSql($row['asset_note_type']);
    $asset_name = escapeSql($row['asset_name']);
    $client_id = intval($row['asset_client_id']);
    $asset_id = intval($row['asset_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"DELETE FROM asset_notes WHERE asset_note_id = $asset_note_id");

    logAudit("Asset", "Edit", "$session_name deleted $asset_note_type note for $asset_name", $client_id, $asset_id);

    flashAlert("Note <strong>$asset_note_type</strong> deleted", 'error');

    redirect();

}

if (isset($_POST['bulk_assign_asset_location'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $location_id = intval($_POST['bulk_location_id']);

    // Get Location name and client id for logging and alert
    $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id FROM locations WHERE location_id = $location_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('Pick a location to move them to.', 'error');
        redirect();
    }
    $location_name = escapeSql($row['location_name']);
    $client_id = intval($row['location_client_id']);
    $location_client_id = $client_id;

    enforceClientAccess();

    // Assign Location to Selected Assets
    $undo = undoSnapshot('assets', 'asset_id', $_POST['asset_ids'] ?? [], ['asset_location_id'], 'asset_client_id'); // for Undo on the message
    if (isset($_POST['asset_ids'])) {

        // Only the assets of the location's client are moved
        $asset_count = 0;

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            // Get Asset Details for Logging
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name'] ?? '');
            $client_id = intval($row['asset_client_id'] ?? 0);

            if (!$row || $client_id !== $location_client_id) {
                continue;
            }

            enforceClientAccess();

            $asset_count++;

            mysqli_query($mysqli,"UPDATE assets SET asset_location_id = $location_id WHERE asset_id = $asset_id");

            logAudit("Asset", "Edit", "$session_name assigned asset $asset_name to location $location_name", $client_id, $asset_id);

        } // End Assign Location Loop

        logAudit("Asset", "Bulk Edit", "$session_name assigned $asset_count assets to location $location_name", $location_client_id);

        flashAlert("<strong>$asset_count</strong> asset" . ($asset_count === 1 ? '' : 's') . " assigned to location <strong>" . stripslashes($location_name) . "</strong>");
        undoOfferChanges($undo, "Location put back on <strong>{n}</strong> asset{s}", 'module_support');
    }

    redirect();

}

if (isset($_POST['bulk_assign_asset_physical_location'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $physical_location = escapeSql($_POST['physical_location']);

    // Assign Physical Location to Selected Assets
    $undo = undoSnapshot('assets', 'asset_id', $_POST['asset_ids'] ?? [], ['asset_physical_location'], 'asset_client_id'); // for Undo on the message
    if (isset($_POST['asset_ids'])) {

        // Get Selected Assets Count
        $asset_count = count($_POST['asset_ids']);

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            // Get Asset Details for Logging
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_physical_location = '$physical_location' WHERE asset_id = $asset_id");

            logAudit("Asset", "Edit", "$session_name set asset $asset_name to physical location $physical_location", $client_id, $asset_id);

        } // End Assign Location Loop

        logAudit("Asset", "Bulk Edit", "$session_name set $asset_count assets to physical location $physical_location", $client_id);

        flashAlert("Physical location of <strong>$asset_count</strong> asset" . ($asset_count === 1 ? '' : 's') . " set to <strong>" . stripslashes($physical_location) . "</strong>");
        undoOfferChanges($undo, "Physical location put back on <strong>{n}</strong> asset{s}", 'module_support');
    }

    redirect();

}

if (isset($_POST['bulk_transfer_client_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $new_client_id = intval($_POST['bulk_client_id'] ?? 0);
    if (!$new_client_id || !getFieldById('clients', $new_client_id, 'client_name')) {
        flashAlert('Pick the client to move them to.', 'error');
        redirect();
    }

    enforceClientAccess($new_client_id);

    // Transfer selected asset to new client
    if (isset($_POST['asset_ids'])) {

        // Get Count
        $asset_count = count($_POST['asset_ids']);
        $transferred = []; // old asset ID => new

        foreach($_POST['asset_ids'] as $current_asset_id) {
            $current_asset_id = intval($current_asset_id);

            // Get Asset details and current client ID/Name for logging
            $row = mysqli_fetch_assoc(mysqli_query($mysqli,"SELECT asset_name, asset_notes, asset_client_id, client_name
                FROM assets
                LEFT JOIN clients ON client_id = asset_client_id
                WHERE asset_id = $current_asset_id")
            );
            $asset_name = escapeSql($row['asset_name']);
            $asset_notes = escapeSql($row['asset_notes']);
            $current_client_id = intval($row['asset_client_id']);
            $current_client_name = escapeSql($row['client_name']);

            enforceClientAccess($current_client_id);

            // Get new client name for logging
            $new_client_name = escapeSql(getFieldById('clients', $new_client_id, 'client_name'));

            // Create new asset
            mysqli_query($mysqli, "
                INSERT INTO assets (asset_type, asset_name, asset_description, asset_make, asset_model, asset_serial, asset_os, asset_status, asset_purchase_date, asset_warranty_expire, asset_install_date, asset_notes, asset_favorite)
                SELECT asset_type, asset_name, asset_description, asset_make, asset_model, asset_serial, asset_os, asset_status, asset_purchase_date, asset_warranty_expire, asset_install_date, asset_notes, asset_favorite
                FROM assets
                WHERE asset_id = $current_asset_id
            ");
            $new_asset_id = mysqli_insert_id($mysqli);
            $transferred[$current_asset_id] = $new_asset_id;

            // Transfer all Interfaces over too - with their type, so a port stays a port and an SFP cage a cage
            $sql_interfaces = mysqli_query($mysqli, "SELECT interface_mac, interface_name, interface_type, interface_primary FROM asset_interfaces WHERE interface_asset_id = $current_asset_id");

            while ($row = mysqli_fetch_assoc($sql_interfaces)) {
                $interface_name = escapeSql($row['interface_name']);
                $interface_mac = escapeSql($row['interface_mac']);
                $interface_type = $row['interface_type'] === null ? 'NULL' : "'" . escapeSql($row['interface_type']) . "'";
                $interface_primary = intval($row['interface_primary']);

                mysqli_query($mysqli,"INSERT INTO asset_interfaces SET interface_name = '$interface_name', interface_mac = '$interface_mac', interface_type = $interface_type, interface_primary = $interface_primary, interface_asset_id = $new_asset_id");

            }

            // And its details (functions/asset_type.php) - all but a VM's host, which is the old client's
            if (assetSpecsReady()) {
                mysqli_query($mysqli, "INSERT INTO asset_specs (asset_spec_asset_id, asset_spec_key, asset_spec_value)
                    SELECT $new_asset_id, asset_spec_key, asset_spec_value FROM asset_specs WHERE asset_spec_asset_id = $current_asset_id AND asset_spec_key != 'vm_host'");
            }

            mysqli_query($mysqli, "UPDATE assets SET asset_client_id = $new_client_id WHERE asset_id = $new_asset_id");

            // Archive/log the current asset
            $notes = $asset_notes . "\r\n\r\n---\r\n* " . date('Y-m-d H:i:s') . ": Transferred asset $asset_name (old asset ID: $current_asset_id) from $current_client_name to $new_client_name (new asset ID: $new_asset_id)";
            mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NOW() WHERE asset_id = $current_asset_id");
            // It belongs to another client now, so it is no longer in this client's rack
            mysqli_query($mysqli,"DELETE FROM rack_units WHERE unit_asset_id = $current_asset_id");
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Transferred', asset_history_description = '$session_name transferred $asset_name to $new_client_name', asset_history_asset_id = $current_asset_id");

            // Log Archive
            logAudit("Asset", "Archive", "$session_name archived asset $asset_name (via transfer)", $current_client_id, $current_asset_id);

            // Log Transfer
            logAudit("Asset", "Transfer", "$session_name Transferred asset $asset_name (old asset ID: $current_asset_id) from $current_client_name to $new_client_name (new asset ID: $new_asset_id)", $current_client_id, $current_asset_id);
            mysqli_query($mysqli, "UPDATE assets SET asset_notes = '$notes' WHERE asset_id = $current_asset_id");

            // Log the new asset
            $notes = $asset_notes . "\r\n\r\n---\r\n* " . date('Y-m-d H:i:s') . ": Transferred asset $asset_name (old asset ID: $current_asset_id) from $current_client_name to $new_client_name (new asset ID: $new_asset_id)";
            logAudit("Asset", "Create", "$session_name created asset $asset_name (via transfer)", $new_client_id, $new_asset_id);
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Transferred', asset_history_description = '$session_name created asset via transfer from $current_client_name', asset_history_asset_id = $new_asset_id");

            logAudit("Asset", "Transfer", "$session_name Transferred asset $asset_name (old asset ID: $current_asset_id) from $current_client_name to $new_client_name (new asset ID: $new_asset_id)", $new_client_id, $new_asset_id);

            mysqli_query($mysqli, "UPDATE assets SET asset_notes = '$notes' WHERE asset_id = $new_asset_id");

        } // End Transfer to Client Loop

        // Assets moved together stay linked to each other (functions/asset_link.php) - a link to one
        // left behind stays with the old, archived asset
        if (count($transferred) > 1 && assetLinksReady()) {
            $old_ids = implode(',', array_keys($transferred));
            $sql_links = mysqli_query($mysqli, "SELECT asset_id, linked_asset_id FROM asset_links WHERE asset_id IN ($old_ids) AND linked_asset_id IN ($old_ids)");
            while ($row = mysqli_fetch_row($sql_links)) {
                mysqli_query($mysqli, "INSERT IGNORE INTO asset_links (asset_id, linked_asset_id, asset_link_created_by)
                    VALUES (" . $transferred[intval($row[0])] . ", " . $transferred[intval($row[1])] . ", " . intval($session_user_id) . ")");
            }
        }

        logAudit("Asset", "Bulk Transfer", "$session_name transferred $asset_count assets to $new_client_name", $new_client_id);

        flashAlert("Transferred <strong>$asset_count</strong> asset" . ($asset_count === 1 ? '' : 's') . " to <strong>" . stripslashes($new_client_name) . "</strong>");
    }

    redirect();

}

if (isset($_POST['bulk_assign_asset_contact'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $contact_id = intval($_POST['bulk_contact_id']);

    // Get Contact name and client id for logging and Notification
    $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('Pick a contact to assign them to.', 'error');
        redirect();
    }
    $contact_name = escapeSql($row['contact_name']);
    $client_id = intval($row['contact_client_id']);

    enforceClientAccess();

    // Assign Contact to Selected Assets
    $undo = undoSnapshot('assets', 'asset_id', $_POST['asset_ids'] ?? [], ['asset_contact_id'], 'asset_client_id'); // for Undo on the message
    if (isset($_POST['asset_ids'])) {

        // Only the assets of the contact's client are assigned
        $asset_count = 0;

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            // Get Asset Details for Logging
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name'] ?? '');

            if (!$row || intval($row['asset_client_id']) !== $client_id) {
                continue;
            }

            $asset_count++;

            mysqli_query($mysqli,"UPDATE assets SET asset_contact_id = $contact_id WHERE asset_id = $asset_id");

            logAudit("Asset", "Edit", "$session_name assigned asset $asset_name to contact $contact_name", $client_id, $asset_id);

        } // End Assign Contact Loop

        logAudit("Asset", "Bulk Edit", "$session_name assigned $asset_count assets to contact $contact_name", $client_id);

        flashAlert("<strong>$asset_count</strong> asset" . ($asset_count === 1 ? '' : 's') . " assigned to <strong>" . stripslashes($contact_name) . "</strong>");
        undoOfferChanges($undo, "Contact put back on <strong>{n}</strong> asset{s}", 'module_support');
    }

    redirect();

}

if (isset($_POST['bulk_edit_asset_status'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $status = escapeSql($_POST['bulk_status']);

    $undo = undoSnapshot('assets', 'asset_id', $_POST['asset_ids'] ?? [], ['asset_status'], 'asset_client_id'); // for Undo on the message
    if (isset($_POST['asset_ids'])) {

        $asset_count = count($_POST['asset_ids']);

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            // Get Asset Details for Logging
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_status = '$status' WHERE asset_id = $asset_id");

            logAudit("Asset", "Edit", "$session_name set status to $status on $asset_name", $client_id, $asset_id);

            // Add to History
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = '$status', asset_history_description = '$session_name updated $asset_name', asset_history_asset_id = $asset_id");

        }

        logAudit("Asset", "Bulk Edit", "$session_name set status to $status on $asset_count assets", $client_id);

        flashAlert("Status set to <strong>" . stripslashes($status) . "</strong> on <strong>$asset_count</strong> asset" . ($asset_count === 1 ? '' : 's'));
        undoOfferChanges($undo, "Status put back on <strong>{n}</strong> asset{s}", 'module_support', 2, 's', 'asset_status');
    }

    redirect();

}

if (isset($_POST['bulk_favorite_assets'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_favorite = 1 WHERE asset_id = $asset_id");

            logAudit("Asset", "Edit", "$session_name marked asset $asset_name a favorite", $client_id, $asset_id);

        }

        logAudit("Asset", "Bulk Edit", "$session_name favorited $count assets", $client_id);

        flashAlert("Favorited <strong>$count</strong> asset" . ($count === 1 ? '' : 's'));

    }

    redirect();

}

if (isset($_POST['bulk_unfavorite_assets'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_favorite = 0 WHERE asset_id = $asset_id");

            logAudit("Asset", "Edit", "$session_name unfavorited asset $asset_name", $client_id, $asset_id);

        }

        logAudit("Asset", "Bulk Edit", "$session_name unfavorited $count assets", $client_id);

        flashAlert("Unfavorited <strong>$count</strong> asset" . ($count === 1 ? '' : 's'));

    }

    redirect();

}

if (isset($_POST['bulk_archive_assets'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $undo = undoArchiveBefore('asset', $_POST['asset_ids'] ?? []); // for Undo on the message
    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NOW() WHERE asset_id = $asset_id");

            logAudit("Asset", "Archive", "$session_name archived asset $asset_name", $client_id, $asset_id);

            // Add to History
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Archived', asset_history_description = '$session_name archived $asset_name', asset_history_asset_id = $asset_id");

        }

        logAudit("Asset", "Bulk Archive", "$session_name archived $count assets", $client_id);

        flashAlert("Archived <strong>$count</strong> asset" . ($count === 1 ? '' : 's'), 'error');
        undoOfferArchive($undo);

    }

    redirect();

}

if (isset($_POST['bulk_restore_assets'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NULL WHERE asset_id = $asset_id");

            // Individual Asset logging
            logAudit("Asset", "Restore", "$session_name restored asset $asset_name", $client_id, $asset_id);

            // Add to History
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Restored', asset_history_description = '$session_name restored $asset_name', asset_history_asset_id = $asset_id");

        }

        logAudit("Asset", "Bulk Restore", "$session_name restored $count assets");

        flashAlert("Restored <strong>$count</strong> asset" . ($count === 1 ? '' : 's'));

    }

    redirect();

}

if (isset($_POST['bulk_delete_assets'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 3);

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = escapeSql($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"DELETE FROM assets WHERE asset_id = $asset_id");
            mysqli_query($mysqli,"DELETE FROM rack_units WHERE unit_asset_id = $asset_id");
            credentialsForget('asset', $asset_id);

            logAudit("Asset", "Delete", "$session_name deleted asset $asset_name", $client_id, $asset_id);
        }

        logAudit("Asset", "Bulk Delete", "$session_name deleted $count assets");

        flashAlert("Deleted <strong>$count</strong> asset" . ($count === 1 ? '' : 's'), 'error');
    }

    redirect();

}

// BEGIN LINKING

// Licenses are linked in post/link.php (link_software_to_asset)

/*
 * Linked assets (functions/asset_link.php) - unlinking one from the asset's page, and moving one
 * of two linked assets to the other's site: what the Move menu beside it offers, never done on
 * its own.
 */
if (isset($_GET['unlink_asset_link'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_GET['asset_id'] ?? 0);
    $other_id = intval($_GET['other'] ?? 0);
    $row = linkRecord('asset', $asset_id);
    if (!$row) {
        flashAlert('That asset no longer exists.', 'error');
        redirect();
    }
    $client_id = intval($row['client_id']);
    enforceClientAccess();

    $name = assetLinkRemove($asset_id, $other_id);
    flashAlert($name !== '' ? 'Unlinked <strong>' . escapeHtml($name) . '</strong> from <strong>' . escapeHtml($row['name']) . '</strong>' : 'They weren\'t linked.', $name !== '' ? 'error' : 'info');
    redirect();

}

if (isset($_GET['move_linked_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $move_id = intval($_GET['move'] ?? 0);
    $with_id = intval($_GET['with'] ?? 0);
    $move = assetQuickRow($move_id);
    $with = assetQuickRow($with_id);
    if (!$move || !$with) {
        flashAlert('That asset no longer exists.', 'error');
        redirect();
    }
    $client_id = intval($move['asset_client_id']);
    enforceClientAccess();
    if (intval($with['asset_client_id']) !== $client_id || !assetLinkedTo($move_id, $with_id)) {
        flashAlert('Those two aren\'t linked.', 'error');
        redirect();
    }

    [$ok, $message] = assetQuickSet($move_id, 'asset_location', intval($with['asset_location_id']));
    flashAlert($ok ? '<strong>' . escapeHtml($move['asset_name']) . '</strong>: ' . escapeHtml($message ?: 'already there') : escapeHtml($message), $ok ? 'success' : 'error');
    redirect();

}

if (isset($_GET['unlink_credential_from_asset'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);
    enforceUserPermission('module_credential', 2);

    $asset_id = intval($_GET['asset_id'] ?? 0);
    $credential_id = intval($_GET['credential_id'] ?? 0);

    // Get credential Name and Client ID for logging
    $sql_credential = mysqli_query($mysqli,"SELECT credential_name, credential_client_id FROM credentials WHERE credential_id = $credential_id");
    $row = mysqli_fetch_assoc($sql_credential);
    if (!$row) {
        flashAlert('That credential no longer exists.', 'error');
        redirect();
    }
    $credential_name = escapeSql($row['credential_name']);
    $client_id = intval($row['credential_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging
    $asset_name = escapeSql(assetClientOwnedId('asset', $asset_id, $client_id) ? getFieldById('assets', $asset_id, 'asset_name') : 'its asset');

    // Only if it is this asset's - an old link can't unpick a newer one
    mysqli_query($mysqli,"UPDATE credentials SET credential_asset_id = 0 WHERE credential_id = $credential_id AND credential_asset_id = $asset_id");

    logAudit("Credential", "Unlink", "$session_name unlinked asset $asset_name from credential $credential_name", $client_id, $credential_id);

    flashAlert("Credential <strong>" . stripslashes($credential_name) . "</strong> unlinked from asset <strong>" . stripslashes($asset_name) . "</strong>", 'error');

    redirect();

}

// END LINKING

if (isExportRequest('export_assets')) {

    validateCSRFToken();

    enforceUserPermission('module_support');

    $format = resolveExportFormat($_POST['export_assets']);

    // Filters inherited from the assets page - mirrors agent/assets.php
    $filter_summary = [];

    if (!empty($_POST['client_id'])) {
        $client_id = intval($_POST['client_id']);
        $client_query = "AND asset_client_id = $client_id";

        $client_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = $client_id"));
        $client_name = $client_row['client_name'];
        $file_name_prepend = "$client_name-";
        $filter_summary['Client'] = $client_name;

        enforceClientAccess();
    } else {
        $client_query = '';
        $client_id = 0; // for Logging
        $file_name_prepend = "$session_company_name-";

        // Client Filter
        if (!empty($_POST['client'])) {
            $filter_client_id = intval($_POST['client']);
            $client_query = "AND (asset_client_id = $filter_client_id)";
            $client_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = $filter_client_id"));
            $filter_summary['Client'] = $client_row['client_name'] ?? '';
        }
    }

    // Archived Filter
    if (isset($_POST['archived']) && $_POST['archived'] == 1) {
        $archive_query = $client_id ? "asset_archived_at IS NOT NULL" : "(client_archived_at IS NOT NULL OR asset_archived_at IS NOT NULL)";
        $filter_summary['Archived'] = 'Archived only';
    } else {
        $archive_query = $client_id ? "asset_archived_at IS NULL" : "(client_archived_at IS NULL AND asset_archived_at IS NULL)";
    }

    // Type Filter - the assets list's tabs (functions/asset_type.php)
    $type_tabs = assetTypeTabs();
    $type = (string) ($_POST['type'] ?? '');
    if (isset($type_tabs[$type])) {
        $type_query = $type_tabs[$type]['query'];
        $filter_summary['Type'] = $type_tabs[$type]['label'];
    } else {
        // Default - any
        $type = '';
        $type_query = "asset_type LIKE '%'";
    }

    // Location Filter
    if (!empty($_POST['location'])) {
        $filter_location_id = intval($_POST['location']);
        $location_query = "AND (asset_location_id = $filter_location_id)";
        $filter_summary['Location'] = exportRecordName('locations', $filter_location_id, 'location_name', 'location_client_id');
    } else {
        // Default - any
        $location_query = '';
    }

    // Status Filter
    $status_filter = trim(strip_tags((string) ($_POST['status'] ?? '')));
    if ($status_filter !== '') {
        $status_query = "AND asset_status = '" . escapeSql($status_filter) . "'";
        $filter_summary['Status'] = $status_filter;
    } else {
        // Default - any
        $status_query = '';
    }

    // Tags Filter
    if (isset($_POST['tags']) && is_array($_POST['tags']) && !empty($_POST['tags'])) {
        $tag_filter = implode(",", array_map('intval', $_POST['tags']));
        $tag_query = "AND tag_id IN ($tag_filter)";

        $tag_names = [];
        $sql_tags = mysqli_query($mysqli, "SELECT tag_name FROM tags WHERE tag_id IN ($tag_filter) ORDER BY tag_name ASC");
        while ($tag_row = mysqli_fetch_assoc($sql_tags)) {
            $tag_names[] = $tag_row['tag_name'];
        }
        $filter_summary['Tags'] = implode(', ', $tag_names);
    } else {
        // Default - any
        $tag_query = '';
    }

    // Expiring In Filter
    if (!empty($_POST['expire_days'])) {
        if ($_POST['expire_days'] == "expired") {
            $expire_query = "AND (asset_warranty_expire IS NOT NULL AND asset_warranty_expire != '0000-00-00' AND asset_warranty_expire < CURDATE())";
            $filter_summary['Warranty'] = 'Expired';
        } else {
            $expire_days = intval($_POST['expire_days']);
            $expire_query = "AND (asset_warranty_expire IS NOT NULL AND asset_warranty_expire != '0000-00-00' AND asset_warranty_expire BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $expire_days DAY))";
            $filter_summary['Warranty'] = "Expiring within $expire_days days";
        }
    } else {
        // Default - any
        $expire_query = '';
    }

    // Search Filter
    $q = escapeSql($_POST['q'] ?? '');
    if (!empty($q)) {
        $filter_summary['Search'] = $_POST['q'];
    }

    // Get records from database - same shape as the assets page list query
    $sql = mysqli_query(
        $mysqli,
        "SELECT * FROM assets
        LEFT JOIN clients ON asset_client_id = client_id
        LEFT JOIN contacts ON asset_contact_id = contact_id
        LEFT JOIN locations ON asset_location_id = location_id
        LEFT JOIN asset_interfaces ON interface_asset_id = asset_id AND interface_primary = 1
        LEFT JOIN asset_tags ON asset_tag_asset_id = asset_id
        LEFT JOIN tags ON tag_id = asset_tag_tag_id
        WHERE $archive_query
        $tag_query
        AND (asset_name LIKE '%$q%' OR asset_description LIKE '%$q%' OR asset_type LIKE '%$q%' OR interface_ip LIKE '%$q%' OR interface_ipv6 LIKE '%$q%' OR interface_mac LIKE '%$q%' OR asset_make LIKE '%$q%' OR asset_model LIKE '%$q%' OR asset_serial LIKE '%$q%' OR asset_os LIKE '%$q%' OR contact_name LIKE '%$q%' OR location_name LIKE '%$q%' OR client_name LIKE '%$q%' OR tag_name LIKE '%$q%')
        AND ($type_query)
        " . clientScopeSql('asset_client_id') . "
        $status_query
        $location_query
        $expire_query
        $client_query
        GROUP BY asset_id
        ORDER BY asset_name ASC"
    );
    $num_rows = mysqli_num_rows($sql);

    guardExportHasRows($num_rows, 'assets');

    if ($num_rows > 0) {

        guardExportPdfRowCount($format, $num_rows);

        $export = beginExport('assets', $format, $file_name_prepend . 'Assets', 'Assets', summarizeExportFilters($filter_summary));

        // Each with its details, should any of their columns be picked (functions/asset_type.php)
        $export_rows = [];
        while ($row = mysqli_fetch_assoc($sql)) {
            $export_rows[] = $row;
        }
        foreach (assetSpecsExportAttach($export_rows) as $row) {
            addExportRow($export, $row);
        }

        finishExport($export);
    }

    logAudit("Asset", "Export", "$session_name exported $num_rows asset(s) to a " . strtoupper($format) . " file", $client_id);

    exit;

}
