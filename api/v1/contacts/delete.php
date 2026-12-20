<?php

require_once '../validate_api_key.php';

require_once '../require_post_method.php';


// Parse ID
$contact_id = intval($_POST['contact_id']);

// Default
$delete_count = false;

if (!empty($contact_id)) {
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_name FROM contacts WHERE contact_id = $contact_id AND contact_client_id = $client_id AND contact_archived_at IS NOT NULL LIMIT 1"));
    $contact_name = escapeSql($row['contact_name'] ?? '');

    $delete_sql = mysqli_query($mysqli, "DELETE FROM contacts WHERE contact_id = $contact_id AND contact_client_id = $client_id AND contact_archived_at IS NOT NULL LIMIT 1");
    $deleted = $delete_sql ? mysqli_affected_rows($mysqli) : 0;
    // An agent's contact - no longer theirs (functions/user_contact.php)
    if ($deleted) {
        userContactUnlink([$contact_id]);
    }

    // Check delete & get affected rows
    if ($delete_sql && !empty($contact_name)) {
        $delete_count = $deleted;

        // Logging
        logAudit("Contact", "Delete", "$contact_name via API ($api_key_name)", $client_id);
    }
}

// Output
require_once '../delete_output.php';

