<?php

/*
 * API - read_output.php
 * Included on calls to read.php endpoints
 * Returns success & data messages
 */

if ($sql && mysqli_num_rows($sql) > 0) {
    $return_arr['success'] = "True";
    $return_arr['count'] = mysqli_num_rows($sql);

    $row = array();
    while ($row = mysqli_fetch_assoc($sql)) {
        $return_arr['data'][] = $row;
    }

    // Each record's tags, when the endpoint names the kind it reads ($api_tag_entity, as in tagEntity())
    if (!empty($api_tag_entity)) {
        $return_arr['data'] = tagApiAttach($return_arr['data'], $api_tag_entity);
    }

    // Each asset's details, as asset_specs ($api_asset_specs, set by api/v1/assets/read.php)
    if (!empty($api_asset_specs)) {
        $return_arr['data'] = assetSpecsApiAttach($return_arr['data']);
    }

    // The ids of what each is linked to, as lists - asset_contact_ids and the like ($api_links, [from, to, field] each, set by the read.php)
    foreach ($api_links ?? [] as [$link_from, $link_to, $link_field]) {
        $return_arr['data'] = linkIdsApiAttach($return_arr['data'], $link_from, $link_to, $link_field);
    }

    // Each asset's devices in an RMM, as asset_rmm ($api_asset_rmm, set by api/v1/assets/read.php)
    if (!empty($api_asset_rmm)) {
        $return_arr['data'] = rmmApiAttach($return_arr['data']);
    }

    // Each ticket's CCs, as ticket_ccs ($api_ticket_ccs, set by api/v1/tickets/read.php)
    if (!empty($api_ticket_ccs)) {
        $return_arr['data'] = ticketCcsApiAttach($return_arr['data']);
    }

    echo json_encode($return_arr);
    exit();
}
else {
    $return_arr['success'] = "False";
    $return_arr['message'] = "No resource (for this client and company) with the specified parameter(s).";

    // Only a query that failed is logged - finding nothing (a ticket with no replies yet, a page past the end) is a normal answer,
    // and integrations that poll every minute would otherwise fill App Logs (and anything forwarding them) with errors.
    // Some endpoints set $sql = false themselves for a record that isn't there - that's not a failure either, so go by the database's error
    $db_error = mysqli_error($mysqli);
    if (!$sql && $db_error) {
        // logApp() takes plain text and escapes it itself - the key's name as it is, not as it is shown
        logApp("API", "Error", "Read query failed on API call to " . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) . " containing " . count($_GET) . " GET variables via API key " . html_entity_decode((string) $api_key_name, ENT_QUOTES, 'UTF-8') . " from IP " . getIP() . " with agent " . getUserAgent() . ": " . $db_error);

        // And to the PHP error log
        error_log("API Database Error: " . $db_error);
    }

    echo json_encode($return_arr);
    exit();
}
