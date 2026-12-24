<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


if (isset($_GET['location_id'])) {
    // Location via ID (single)
    $id = intval($_GET['location_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM locations WHERE location_id = '$id' AND location_archived_at IS NULL AND 1=1 " . apiClientScopeSql('location_client_id') . "");

} else {
    // All locations (by client ID if given, or all in general if key permits)
    $sql = apiList('*', 'locations', "location_archived_at IS NULL" . apiChangedSql('location') . apiClientScopeSql('location_client_id'), 'location_id');
}

// Output
$api_tag_entity = 'location'; // each one's tags
require_once "../read_output.php";

