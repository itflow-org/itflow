<?php
/*
 * API - update_output.php
 * Included on calls to update.php endpoints
 * Checks the status of the update SQL query ($update_sql)
 * Returns success data / fail messages
 */

// Check if the insert query was successful
if (isset($update_count) && is_numeric($update_count) && $update_count > 0) {
    // Insert successful
    $return_arr['success'] = "True";
    $return_arr['count'] = $update_count;
}

// Query returned false: something went wrong, or it was declined due to required variables missing
else {
    $return_arr['success'] = "False";
    $return_arr['message'] = "Auth success but update query failed/returned no results. Ensure ALL required variables are provided and database schema is up-to-date. Most likely cause: non-existent module ID (i.e. bad contact ID/ticket ID/etc) or no rows changed.";

    // logApp() takes plain text and escapes it itself - the key's name as it is, not as it is shown
    logApp("API", "Error", "Update query failed on API call to " . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) . " containing " . count($_POST) . " POST variables via API key " . html_entity_decode((string) $api_key_name, ENT_QUOTES, 'UTF-8') . " from IP " . getIP() . " with agent " . getUserAgent());

    // Log any database/schema related errors to the PHP Error log
    if (mysqli_error($mysqli)) {
        error_log("API Database Error: " . mysqli_error($mysqli));
    }
}

echo json_encode($return_arr);
exit();
