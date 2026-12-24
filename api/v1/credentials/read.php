<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';

// Defaults
$sql = false;

$api_key_decrypt_password = '';
if (isset($_POST['api_key_decrypt_password'])) {
    // Read from the request body (parsed by validate_api_key.php), NOT the query string,
    // so this decryption secret never lands in web-server access logs or browser history.
    $api_key_decrypt_password = $_POST['api_key_decrypt_password'];
}

// A wrong one used to answer success with every username and password false
if ($api_key_decrypt_password !== '' && !apiDecryptPasswordOpens($api_key_decrypt_hash, $api_key_decrypt_password)) {
    $return_arr['success'] = "False";
    $return_arr['message'] = "api_key_decrypt_password is not the one set for this API key.";
    echo json_encode($return_arr);
    exit();
}

// Specific credential/login via ID (single)
if (isset($_GET['credential_id']) && !empty($api_key_decrypt_password)) {

    $id = intval($_GET['credential_id']);

    $sql = mysqli_query($mysqli, "SELECT * FROM credentials WHERE credential_id = '$id' AND 1=1 " . apiClientScopeSql('credential_client_id') . " LIMIT 1");


} elseif (!empty($api_key_decrypt_password)) {
    // All credentials ("credentials")

    $sql = apiList('*', 'credentials', "1=1" . apiChangedSql('credential') . apiClientScopeSql('credential_client_id'), 'credential_id');

}

// Output - Not using the standard API read_output.php
// Usually we just output what is in the database, but credentials need to be decrypted first.

if ($sql && mysqli_num_rows($sql) > 0) {

    $return_arr['success'] = "True";
    $return_arr['count'] = mysqli_num_rows($sql);
    if (isset($api_total)) {
        $return_arr['total'] = $api_total;
    }

    $rows = mysqli_fetch_all($sql, MYSQLI_ASSOC);
    // The assets and contacts each is for, as lists of ids
    $links = credentialLinks(array_column($rows, 'credential_id'));
    foreach ($rows as $row) {
        $row['credential_username'] = apiDecryptCredentialEntry($row['credential_username'], $api_key_decrypt_hash, $api_key_decrypt_password);
        // None at all when it is kept in an external vault (credential_external_url)
        $row['credential_password'] = (string) $row['credential_password'] === '' ? '' : apiDecryptCredentialEntry($row['credential_password'], $api_key_decrypt_hash, $api_key_decrypt_password);
        $row['credential_otp_secret'] = apiCredentialOtpSecret($row['credential_otp_secret'], $api_key_decrypt_hash, $api_key_decrypt_password);
        foreach (['asset', 'contact'] as $type) {
            $ids = [];
            foreach ($links[intval($row['credential_id'])] ?? [] as $link) {
                if ($link[0] === $type) {
                    $ids[] = $link[1];
                }
            }
            sort($ids);
            $row["credential_{$type}_ids"] = $ids;
        }
        $return_arr['data'][] = $row;
    }
    $return_arr['data'] = tagApiAttach($return_arr['data'], 'credential');

    echo json_encode($return_arr);
    exit();
}
else {
    $return_arr['success'] = "False";
    $return_arr['message'] = "No resource (for this client and company) with the specified parameter(s).";

    // Log any database/schema related errors to the PHP Error log
    if (mysqli_error($mysqli)) {
        error_log("API Database Error: " . mysqli_error($mysqli));
    }

    echo json_encode($return_arr);
    exit();
}
