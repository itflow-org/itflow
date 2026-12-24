<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


// Every list: changed since a time if asked, and only what the key can see
$and = apiChangedSql('network') . apiClientScopeSql('network_client_id');

// Specific network via ID (single)
if (isset($_GET['network_id'])) {
    $id = intval($_GET['network_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM networks WHERE network_id = '$id' AND network_archived_at IS NULL AND 1=1 " . apiClientScopeSql('network_client_id') . "");

} elseif (isset($_GET['network_name'])) {
    // Network by name
    $name = mysqli_real_escape_string($mysqli, $_GET['network_name']);
    $sql = apiList('*', 'networks', "network_name = '$name' AND network_archived_at IS NULL " . $and, 'network_id');

} else {
    // All networks (by client ID or all in general if key permits)
    $sql = apiList('*', 'networks', "network_archived_at IS NULL" . $and, 'network_id');
}

// Output
$api_tag_entity = 'network'; // each one's tags
require_once "../read_output.php";

