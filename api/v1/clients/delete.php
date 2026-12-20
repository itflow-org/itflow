<?php

require_once '../validate_api_key.php';

require_once '../require_post_method.php';

// Default
$delete_count = false;

// Not your own company's client record (clientIsOwn(), functions/auth.php)
if (!empty($client_id) && clientIsOwn($client_id)) {
    apiDeny("That is your own company's client record - pick another in Admin > Settings > Company details first, then delete it.");
}

if (!empty($client_id)) {
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = $client_id AND client_archived_at IS NOT NULL LIMIT 1"));
    $client_name = escapeSql($row['client_name'] ?? '');

    // Their payments and other income go with them - not once any has cleared on a reconciled statement
    if (!empty($client_name) && reconcileClientLock($client_id)) {
        echo json_encode(['success' => 'False', 'message' => 'Money from this client cleared on a reconciled bank statement - keep the client archived, or undo that reconciliation in ITFlow first.']);
        exit();
    }

    // Not while their tickets' time is on a timesheet waiting for approval (functions/timesheets.php)
    if (!empty($client_name) && ($timesheet_held = timesheetDeleteBlocked(0, $client_id)) !== '') {
        echo json_encode(['success' => 'False', 'message' => $timesheet_held]);
        exit();
    }

    if (!empty($client_name)) {
        // Everything that was only theirs goes with them, as from the client's page (functions/client.php)
        $delete_count = clientDeleteForGood($client_id);

        if ($delete_count) {
            // Logging
            logAudit("Client", "Delete", "$client_name and all associated data via API ($api_key_name)", $client_id);
        }
    }
}

// Output
require_once '../delete_output.php';