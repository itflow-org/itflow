<?php

/*
 * API - delete_output.php
 * Included on calls to delete.php endpoints
 * Returns success/failure messages
 */

// Check if delete query was successful
if (isset($delete_count) && is_numeric($delete_count) && $delete_count > 0) {
    // Delete was successful
    $return_arr['success'] = "True";
    $return_arr['count'] = $delete_count;
}

// Delete query returned false: something went wrong, or it was declined due to required variables missing
else {
    $return_arr['success'] = "False";
    $return_arr['message'] = "Auth success but delete query failed. Ensure ALL required variables are provided and database schema is up-to-date. Most likely cause: asset/client/company ID mismatch.";

    // logApp() takes plain text and escapes it itself - the key's name as it is, not as it is shown
    logApp("API", "Error", "Delete query failed on API call to " . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) . " containing " . count($_POST) . " POST variables via API key " . html_entity_decode((string) $api_key_name, ENT_QUOTES, 'UTF-8') . " from IP " . getIP() . " with agent " . getUserAgent());

    // Log any database/schema related errors to the PHP Error log
    if (mysqli_error($mysqli)) {
        error_log("API Database Error: " . mysqli_error($mysqli));
    }
}

echo json_encode($return_arr);
exit();
