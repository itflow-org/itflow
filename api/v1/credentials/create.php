<?php

require_once '../validate_api_key.php';

require_once '../require_post_method.php';

// Parse info
require_once 'credential_model.php';

// Default
$insert_id = false;

// A password, or the link to the vault it is kept in
if (!empty($api_key_decrypt_password) && !empty($name) && (!empty($password) || $external_url !== '')) {

    // Add credential
    $insert_sql = mysqli_query($mysqli,"INSERT INTO credentials SET credential_name = '$name', credential_description = '$description', credential_uri = '$uri', credential_uri_2 = '$uri_2', credential_username = '$username', credential_password = '$password', credential_password_changed_at = NOW(), credential_otp_secret = '$otp_secret', credential_note = '$note', credential_favorite = $favorite, credential_client_id = $client_id"
        . (credentialExternalReady() ? ", credential_external_url = '$external_url_sql'" : ''));

    // Check insert & get insert ID
    if ($insert_sql) {
        $insert_id = mysqli_insert_id($mysqli);

        // The assets, contacts, vendor and license it is for, when sent
        linkSet('credential', $insert_id, 'asset', $asset_ids ?? []);
        linkSet('credential', $insert_id, 'contact', $contact_ids ?? []);
        if ($vendor_id) {
            mysqli_query($mysqli, "INSERT IGNORE INTO vendor_credentials SET vendor_id = $vendor_id, credential_id = $insert_id");
        }
        if ($software_id) {
            mysqli_query($mysqli, "INSERT IGNORE INTO software_credentials SET software_id = $software_id, credential_id = $insert_id");
        }

        // Logging
        logAudit("Credential", "Create", "$name via API ($api_key_name)", $client_id, $insert_id);
        logAudit("API", "Success", "Created credential $name via API ($api_key_name)", $client_id);
    }

}

// Output
require_once '../create_output.php';
