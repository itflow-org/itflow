<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


// Every list: changed since a time if asked, and only what the key can see
$and = apiChangedSql('software') . apiClientScopeSql('software_client_id');

// Specific software via ID (single)
if (isset($_GET['software_id'])) {
    $id = intval($_GET['software_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM software WHERE software_id = '$id' AND software_archived_at IS NULL AND 1=1 " . apiClientScopeSql('software_client_id') . "");

} elseif (isset($_GET['software_key'])) {
    // Specific software via key - its own, or one of its keys
    $key = mysqli_real_escape_string($mysqli, (string) $_GET['software_key']);
    $sql = apiList('*', 'software', "(software_key = '$key' OR software_id IN (SELECT software_key_software_id FROM software_keys WHERE software_key = '$key')) AND software_archived_at IS NULL " . $and, 'software_id');

} elseif (isset($_GET['software_name'])) {
    // Software by name
    $name = mysqli_real_escape_string($mysqli, $_GET['software_name']);
    $sql = apiList('*', 'software', "software_name = '$name' AND software_archived_at IS NULL " . $and, 'software_id');

} elseif (isset($_GET['software_type'])) {
    // Software via type
    $type = escapeSql($_GET['software_type']);
    $sql = apiList('*', 'software', "software_type = '$type' AND software_archived_at IS NULL " . $and, 'software_id');

} else {
    // All software(s) (by client ID if given, or all in general if key permits)
    $sql = apiList('*', 'software', "software_archived_at IS NULL" . $and, 'software_id');
}

// Output
$api_tag_entity = 'license'; // each one's tags
require_once "../read_output.php";

