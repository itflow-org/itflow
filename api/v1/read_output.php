<?php

/*
 * API - read_output.php
 * Included on calls to read.php endpoints
 * Returns success & data messages
 */

if ($sql && mysqli_num_rows($sql) > 0) {
    $return_arr['success'] = "True";
    $return_arr['count'] = mysqli_num_rows($sql);
    // A list's (api/v1/read_list.php) - how many match in all, this page's or not
    if (isset($api_total)) {
        $return_arr['total'] = $api_total;
    }
    $return_arr['data'] = [];

    // Written out a few hundred records at a time, each lot with what the endpoint adds to them below - the same JSON
    // as the whole lot at once, without holding thousands of records and their JSON in memory together
    echo substr(json_encode($return_arr), 0, -2);
    $first = true;
    do {
        $rows = [];
        while (count($rows) < 500 && ($row = mysqli_fetch_assoc($sql))) {
            $rows[] = $row;
        }
        if (!$rows) {
            break;
        }

        // What the endpoint does to each lot first ($api_rows - the invoices' and quotes' tax, billingApiTaxRows())
        if (!empty($api_rows)) {
            $rows = $api_rows($rows);
        }

        // Each record's tags, when the endpoint names the kind it reads ($api_tag_entity, as in tagEntity())
        if (!empty($api_tag_entity)) {
            $rows = tagApiAttach($rows, $api_tag_entity);
        }

        // Each asset's details, as asset_specs ($api_asset_specs, set by api/v1/assets/read.php)
        if (!empty($api_asset_specs)) {
            $rows = assetSpecsApiAttach($rows);
        }

        // The ids of what each is linked to, as lists - asset_contact_ids and the like ($api_links, [from, to, field] each, set by the read.php)
        foreach ($api_links ?? [] as [$link_from, $link_to, $link_field]) {
            $rows = linkIdsApiAttach($rows, $link_from, $link_to, $link_field);
        }

        // Each asset's devices in an RMM, as asset_rmm ($api_asset_rmm, set by api/v1/assets/read.php)
        if (!empty($api_asset_rmm)) {
            $rows = rmmApiAttach($rows);
        }

        // Each ticket's CCs, as ticket_ccs ($api_ticket_ccs, set by api/v1/tickets/read.php)
        if (!empty($api_ticket_ccs)) {
            $rows = ticketCcsApiAttach($rows);
        }

        foreach ($rows as $row) {
            echo ($first ? '' : ',') . json_encode($row);
            $first = false;
        }
    } while (count($rows) === 500);
    echo ']}';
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
