<?php
/*
 * API - Vendor Contacts - Update
 * POST /api/v1/vendor_contacts/update.php
 *
 * Change someone at a vendor - only what is sent. vendor_contact_primary 1 makes them the vendor's
 * main contact (to change it, make someone else it).
 *
 * Parameters (POST, JSON body):
 *   api_key            required - Your API key
 *   vendor_contact_id  required - The contact
 *   client_id          the vendor's client - needed when the key's user is limited to certain clients
 *   vendor_contact_name, vendor_contact_title, vendor_contact_phone_country_code, vendor_contact_phone,
 *   vendor_contact_extension, vendor_contact_mobile_country_code, vendor_contact_mobile, vendor_contact_email,
 *   vendor_contact_primary   optional
 */

require_once '../validate_api_key.php';
require_once '../require_post_method.php';

$update_count = false;

unset($_POST['vendor_id']);
require_once 'vendor_contact_find.php';

if ($vendor_contact) {

    $vendor_contact_id = intval($vendor_contact['vendor_contact_id']);
    $set = vendorContactFormSet($vendor_contact_post($vendor_contact));
    if ($set === null) {
        $vendor_contact_refuse("A vendor contact needs a vendor_contact_name.");
    }
    mysqli_query($mysqli, "UPDATE vendor_contacts SET $set WHERE vendor_contact_id = $vendor_contact_id");
    $update_count = mysqli_affected_rows($mysqli);
    if (!empty($_POST['vendor_contact_primary']) && !intval($vendor_contact['vendor_contact_primary'])) {
        vendorContactMakeMain($vendor_contact_id);
        $update_count++;
    }

    $label = escapeSql(vendorContactRow($vendor_contact_id)['vendor_contact_name'] . " at vendor " . $vendor['vendor_name']);
    logAudit("Vendor", "Edit", "Edited $label via API ($api_key_name)", $client_id, intval($vendor['vendor_id']));
    logAudit("API", "Success", "Edited $label via API ($api_key_name)", $client_id, intval($vendor['vendor_id']));
}

// Output
require_once '../update_output.php';
