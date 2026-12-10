<?php

// The vendor a request names (vendor_id) or the contact at one (vendor_contact_id) - one the key's
// user may see (read) or change (the rest): a client's takes the client module and that client,
// one of ours the Vendors permission (vendorModule()) - and client_id's when it is sent. As $vendor
// and $vendor_contact (null when not found or not theirs). $client_id becomes the vendor's client.

if (!function_exists('apiDeny')) {
    http_response_code(404);
    exit();
}

$vendor_contact = !empty($_POST['vendor_contact_id'] ?? $_GET['vendor_contact_id'] ?? null) ? vendorContactRow($_POST['vendor_contact_id'] ?? $_GET['vendor_contact_id']) : null;
$vendor_id_given = intval($_POST['vendor_id'] ?? $_GET['vendor_id'] ?? 0);
$vendor = $vendor_contact ? vendorRow($vendor_contact['vendor_contact_vendor_id']) : ($vendor_id_given ? vendorRow($vendor_id_given) : null);
if ($vendor) {
    $vendor_client_id = intval($vendor['vendor_client_id']);
    if (lookupUserPermission(vendorModule($vendor_client_id)) < $required_level) {
        apiDeny(apiPermissionText(vendorModule($vendor_client_id), $required_level));
    }
    if (($vendor_client_id && !apiUserCanAccessClient($vendor_client_id)) || (!empty($client_id_supplied) && $vendor_client_id !== intval($client_id))) {
        $vendor = null;
        $vendor_contact = null;
    } else {
        $client_id = $vendor_client_id;
    }
}

// What the window posts for a contact, from the API's names - with what they have now for those not sent, on an update
$vendor_contact_post = function ($row = null) {
    $post = [];
    foreach (['name', 'title', 'phone_country_code', 'phone', 'extension', 'mobile_country_code', 'mobile', 'email'] as $key) {
        $field = "vendor_contact_$key";
        $post[$key] = array_key_exists($field, $_POST) ? (is_scalar($_POST[$field]) ? (string) $_POST[$field] : '') : (string) ($row[$field] ?? '');
    }
    return $post;
};

$vendor_contact_refuse = function ($message) use (&$return_arr) {
    http_response_code(400);
    $return_arr['success'] = "False";
    $return_arr['message'] = $message;
    echo json_encode($return_arr);
    exit();
};
