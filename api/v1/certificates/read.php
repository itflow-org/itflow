<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


// Specific certificate via ID (single)
if (isset($_GET['certificate_id'])) {
    $id = intval($_GET['certificate_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM certificates WHERE certificate_id = '$id' AND 1=1 " . apiClientScopeSql('certificate_client_id') . "");

} elseif (isset($_GET['certificate_name'])) {
    // Certificate by name
    $name = mysqli_real_escape_string($mysqli, $_GET['certificate_name']);
    $sql = apiList('*', 'certificates', "certificate_name = '$name' " . apiClientScopeSql('certificate_client_id'), 'certificate_id');

} else {
    // All certificates (by client ID or all in general if key permits)
    $sql = apiList('*', 'certificates', "1=1 " . apiClientScopeSql('certificate_client_id'), 'certificate_id');
}

// Output
$api_links = [['certificate', 'domain', 'certificate_domain_ids']]; // with the domains each covers
require_once "../read_output.php";

