<?php
/*
 * API - create_output.php
 * Included on calls to create.php endpoints
 * Checks the status of the insert SQL query ($insert_sql)
 * Returns success data / fail messages
 */

// Check if the insert query was successful
if (isset($insert_id) && is_numeric($insert_id)) {
    // Insert successful
    $return_arr['success'] = "True";
    $return_arr['count'] = '1';
    $return_arr['data'][] = [
        'insert_id' => $insert_id
    ];
}

// Query returned false: something went wrong, or it was declined due to required variables missing
else {
    $return_arr['success'] = "False";
    $return_arr['message'] = "Auth success but insert query failed, ensure ALL required variables are provided (and aren't duplicates where applicable) and database schema is up-to-date. Turn on error logging and look for 'undefined index'.";

    // logApp() takes plain text and escapes it itself - the key's name as it is, not as it is shown
    logApp("API", "Error", "Create query failed on API call to " . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) . " containing " . count($_POST) . " POST variables via API key " . html_entity_decode((string) $api_key_name, ENT_QUOTES, 'UTF-8') . " from IP " . getIP() . " with agent " . getUserAgent());

    // Log any database/schema related errors to the PHP Error log
    if (mysqli_error($mysqli)) {
        error_log("API Database Error: " . mysqli_error($mysqli));
    }
}

echo json_encode($return_arr);
exit();
