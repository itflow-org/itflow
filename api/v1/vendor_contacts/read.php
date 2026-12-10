<?php
/*
 * API - Vendor Contacts - Read
 * GET /api/v1/vendor_contacts/read.php
 *
 * The people at a vendor - the account manager, support engineers, billing - the main contact
 * (vendor_contact_primary 1) first, then by name.
 *
 *   vendor_id          This vendor's contacts - this or vendor_contact_id is needed
 *   vendor_contact_id  Just this contact
 *   client_id          optional - Only if the vendor is this client's (0 for one of ours)
 *   limit, offset      optional - Paging
 */

require_once '../validate_api_key.php';
require_once '../require_get_method.php';

require_once 'vendor_contact_find.php';

if (!$vendor) {
    $vendor_contact_refuse("vendor_contacts/read.php needs the vendor_id of a vendor you can see, or a vendor_contact_id.");
}

$sql = mysqli_query($mysqli, "SELECT vendor_contacts.* FROM vendor_contacts
    WHERE " . ($vendor_contact ? "vendor_contact_id = " . intval($vendor_contact['vendor_contact_id']) : "vendor_contact_vendor_id = " . intval($vendor['vendor_id'])) . "
    ORDER BY vendor_contact_primary DESC, vendor_contact_name ASC LIMIT $limit OFFSET $offset");

// Output
require_once "../read_output.php";
