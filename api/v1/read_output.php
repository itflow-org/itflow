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

    // Who each asset is assigned to, as asset_contact_ids ($api_asset_contacts, set by api/v1/assets/read.php)
    if (!empty($api_asset_contacts)) {
        $return_arr['data'] = assetContactsApiAttach($return_arr['data']);
    }

    // Where each contact works, as contact_location_ids ($api_contact_locations, set by api/v1/contacts/read.php)
    if (!empty($api_contact_locations)) {
        $return_arr['data'] = contactLocationsApiAttach($return_arr['data']);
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

    // Paging past the last page is how a client finds the end - only a failed query, or nothing at the start, is logged
    if (!$sql || empty($offset)) {
        logApp("API", "Error", "Read query failed on API call to " . escapeSql(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) . " containing " . count($_GET) . " GET variables" . " via API key " . escapeSql($api_key_name) . " from IP " . escapeSql(getIP()) . " with agent " . escapeSql(getUserAgent()));
    }

    // Log any database/schema related errors to the PHP Error log
    if (mysqli_error($mysqli)) {
        error_log("API Database Error: " . mysqli_error($mysqli));
    }

    echo json_encode($return_arr);
    exit();
}
