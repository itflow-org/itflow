<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';

// Archived ones only when asked for (?archived=1)
$archived_query = intval($_GET['archived'] ?? 0) === 1 ? '' : 'AND service_archived_at IS NULL';

// Every list: changed since a time if asked, and only what the key can see
$and = apiChangedSql('service') . apiClientScopeSql('service_client_id');

if (isset($_GET['service_id'])) {
    // Specific service via ID (single)
    $id = intval($_GET['service_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM services WHERE service_id = $id " . apiClientScopeSql('service_client_id'));

} elseif (isset($_GET['service_name'])) {
    // Service by name
    $name = mysqli_real_escape_string($mysqli, $_GET['service_name']);
    $sql = apiList('*', 'services', "service_name = '$name' $archived_query " . $and, 'service_id');

} elseif (isset($_GET['review_due'])) {
    // Due for review in the next 30 days, or overdue
    $sql = apiList('*', 'services', serviceReviewDueSql() . ' AND service_archived_at IS NULL' . $and, 'service_id', 'service_review_due');

} else {
    // All services (by client ID or all in general if key permits)
    $sql = apiList('*', 'services', "1=1 $archived_query" . $and, 'service_id');
}

// Output
$api_tag_entity = 'service'; // each one's tags
require_once "../read_output.php";
