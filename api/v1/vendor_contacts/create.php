<?php
/*
 * API - Vendor Contacts - Create
 * POST /api/v1/vendor_contacts/create.php
 *
 * Add someone at a vendor, as New Contact on the vendor's page does. The vendor's first contact is
 * its main contact; vendor_contact_primary 1 makes this one it.
 *
 * Parameters (POST, JSON body):
 *   api_key              required - Your API key
 *   vendor_id            required - The vendor
 *   client_id            the vendor's client - needed when the key's user is limited to certain clients
 *   vendor_contact_name  required
 *   vendor_contact_title, vendor_contact_phone_country_code, vendor_contact_phone, vendor_contact_extension,
 *   vendor_contact_mobile_country_code, vendor_contact_mobile, vendor_contact_email, vendor_contact_primary   optional
 */

require_once '../validate_api_key.php';
require_once '../require_post_method.php';

$insert_id = false;

unset($_POST['vendor_contact_id']);
require_once 'vendor_contact_find.php';

if ($vendor) {

    $vendor_id = intval($vendor['vendor_id']);
    $insert_id = vendorContactAdd($vendor_id, $vendor_contact_post()) ?: false;
    if (!$insert_id) {
        $vendor_contact_refuse("A vendor contact needs a vendor_contact_name.");
    }
    if (!empty($_POST['vendor_contact_primary'])) {
        vendorContactMakeMain($insert_id);
    }

    $label = escapeSql(trim((string) $_POST['vendor_contact_name']) . " to vendor " . $vendor['vendor_name']);
    logAudit("Vendor", "Edit", "Added $label via API ($api_key_name)", $client_id, $vendor_id);
    logAudit("API", "Success", "Added $label via API ($api_key_name)", $client_id, $vendor_id);
}

// Output
require_once '../create_output.php';
