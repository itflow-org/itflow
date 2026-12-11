<?php

require_once '../validate_api_key.php';

require_once '../require_post_method.php';

// Parse ID
$credential_id = intval($_POST['credential_id']);

// Default
$update_count = false;

if (!empty($_POST['api_key_decrypt_password']) && !empty($credential_id)) {

    $credential_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM credentials WHERE credential_id = '$credential_id' AND credential_client_id = $client_id LIMIT 1"));

    // Variable assignment from POST - assigning the current database value if a value is not provided
    require_once 'credential_model.php';

    $update_sql = mysqli_query($mysqli,"UPDATE credentials SET credential_name = '$name', credential_description = '$description', credential_uri = '$uri', credential_uri_2 = '$uri_2', credential_username = '$username', credential_password = '$password', credential_otp_secret = '$otp_secret', credential_note = '$note', credential_favorite = $favorite, credential_client_id = $client_id"
        . (credentialExternalReady() ? ", credential_external_url = '$external_url_sql'" : '') . " WHERE credential_id = '$credential_id' AND credential_client_id = $client_id LIMIT 1");

    // Check insert & get insert ID
    if ($update_sql && $credential_row) {
        $update_count = mysqli_affected_rows($mysqli);

        // Its password went to an external vault - none of it stays here, earlier ones included
        if ($external_url !== '' && credentialExternal($credential_row) === '') {
            credentialPasswordHistoryForget($credential_id);
        }

        if ($password_changed) {
            mysqli_query($mysqli, "UPDATE credentials SET credential_password_changed_at = NOW() WHERE credential_id = $credential_id LIMIT 1");

            // The password it had goes under Earlier passwords, when this changed it
            $old_password = apiDecryptCredentialEntry((string) $credential_row['credential_password'], $api_key_decrypt_hash, $api_key_decrypt_password);
            if (is_string($old_password) && $old_password !== '' && $old_password !== (string) $_POST['credential_password']) {
                credentialPasswordKeep($credential_row);
            }
        }

        // The assets, contacts, vendor and license it is for, when sent - a change of links alone is an update too
        if ($asset_ids !== null) {
            $update_count += linkSet('credential', $credential_id, 'asset', $asset_ids);
        }
        if ($contact_ids !== null) {
            $update_count += linkSet('credential', $credential_id, 'contact', $contact_ids);
        }
        if ($vendor_id) {
            mysqli_query($mysqli, "INSERT IGNORE INTO vendor_credentials SET vendor_id = $vendor_id, credential_id = $credential_id");
        }
        if ($software_id) {
            mysqli_query($mysqli, "INSERT IGNORE INTO software_credentials SET software_id = $software_id, credential_id = $credential_id");
        }

        // Logging
        logAudit("Credential", "Edit", "$name via API ($api_key_name)", $client_id, $credential_id);
        logAudit("API", "Success", "Updated credential $name via API ($api_key_name)", $client_id);
    }

}

// Output
require_once '../update_output.php';
