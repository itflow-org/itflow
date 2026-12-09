<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


// Specific contact via ID (single)
if (isset($_GET['contact_id'])) {
    $id = intval($_GET['contact_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM contacts WHERE contact_id = '$id' AND 1=1 " . apiClientScopeSql('contact_client_id') . "");

} elseif (isset($_GET['contact_email'])) {
    // Specific contact via email (single)
    // Their email, or their alternate one
    $sql = mysqli_query($mysqli, "SELECT * FROM contacts WHERE " . contactEmailSql((string) $_GET['contact_email']) . " AND 1=1 " . apiClientScopeSql('contact_client_id') . "");

} elseif (isset($_GET['contact_phone_or_mobile'])) {
    // Specific contact via phone number or mobile (single)
    $phone_or_mob = mysqli_real_escape_string($mysqli, $_GET['contact_phone_or_mobile']);
    $sql = mysqli_query($mysqli, "SELECT * FROM contacts WHERE (contact_mobile = '$phone_or_mob' OR contact_phone = '$phone_or_mob') " . apiClientScopeSql('contact_client_id') . " LIMIT 1");

} else {
    // All contacts (by client ID, or all in general if key permits)
    $sql = mysqli_query($mysqli, "SELECT * FROM contacts WHERE 1=1 " . apiClientScopeSql('contact_client_id') . " ORDER BY contact_id LIMIT $limit OFFSET $offset");
}

// Output
$api_tag_entity = 'contact'; // each one's tags
$api_links = [['contact', 'location', 'contact_location_ids']]; // and where they work
require_once "../read_output.php";

