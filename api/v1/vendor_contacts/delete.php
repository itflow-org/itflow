<?php
/*
 * API - Vendor Contacts - Delete
 * POST /api/v1/vendor_contacts/delete.php
 *
 * Take someone off a vendor, as Delete beside them on its page does. When they were the main
 * contact, the earliest added of the rest is.
 *
 * Parameters (POST, JSON body): api_key, vendor_contact_id, client_id (the vendor's client -
 * needed when the key's user is limited to certain clients)
 */

require_once '../validate_api_key.php';
require_once '../require_post_method.php';

$delete_count = false;

unset($_POST['vendor_id']);
require_once 'vendor_contact_find.php';

if ($vendor_contact) {

    $vendor_id = intval($vendor['vendor_id']);
    mysqli_query($mysqli, "DELETE FROM vendor_contacts WHERE vendor_contact_id = " . intval($vendor_contact['vendor_contact_id']));
    $delete_count = mysqli_affected_rows($mysqli);
    vendorContactsKeepMain($vendor_id);

    $label = escapeSql($vendor_contact['vendor_contact_name'] . " from vendor " . $vendor['vendor_name']);
    logAudit("Vendor", "Edit", "Took $label via API ($api_key_name)", $client_id, $vendor_id);
    logAudit("API", "Success", "Took $label via API ($api_key_name)", $client_id, $vendor_id);
}

// Output
require_once '../delete_output.php';
