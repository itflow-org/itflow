<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';

// Your own company's client record has no vendors of its own - asked for by its client_id, they are yours, as in the app (functions/vendor.php)
$vendor_scope = !empty($client_id_supplied) && clientIsOwn($client_id) ? clientScopeSql('vendor_client_id') . ' AND ' . vendorOursSql() : apiClientScopeSql('vendor_client_id');

// Specific vendor via their ID (single)
if (isset($_GET['vendor_id'])) {
    $id = intval($_GET['vendor_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM vendors WHERE vendor_id = '$id' AND vendor_archived_at IS NULL AND 1=1 $vendor_scope");

} else {
    // All Vendors (by client ID or all in general if key permits)
    $sql = mysqli_query($mysqli, "SELECT * FROM vendors WHERE vendor_archived_at IS NULL AND 1=1 $vendor_scope ORDER BY vendor_id LIMIT $limit OFFSET $offset");
}

// Output
$api_tag_entity = 'vendor'; // each one's tags
require_once "../read_output.php";

