<?php

/*
 * ITFlow - Database update to version 4.9.0 (from 4.8.9)
 * Included by admin/database_updates.php - do not access directly
 *
 * Offices become your own company's client record's locations (functions/offices.php):
 *   - Each office not removed is made a location there - its email, which locations don't have, put in the
 *     location's notes. The first is the record's primary location when it has none.
 *   - With offices and no own client record, the client named after your company - the one there is, not archived
 *     and not a lead - is set as your own, its tickets not invoiced yet and its recurring tickets made not billable
 *     as picking it does (4.9.1 moves its vendors). With none or more than one, one is made from Company Details.
 *   - users.user_office_id, user_invites.invite_office_id and purchase_orders.po_ship_to_office_id hold the
 *     location from now on - 0 is still the main office. A purchase order shipping to a removed office keeps
 *     its address, as one typed in (NULL).
 *   - The offices table goes.
 *
 * Re-runnable: nothing is done once the offices table is gone - and until then nothing is kept, one
 * transaction till the table goes.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_490_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'offices' LIMIT 1");
if ($itflow_490_has && mysqli_num_rows($itflow_490_has) > 0) {

    mysqli_begin_transaction($mysqli);
    $itflow_490_offices = mysqli_fetch_all(mysqli_query($mysqli, "SELECT * FROM offices WHERE office_archived_at IS NULL ORDER BY office_id"), MYSQLI_ASSOC);
    $itflow_490_map = []; // office_id => location_id

    if ($itflow_490_offices) {
        // Your own client record - with none, the client named after your company, else one made from Company Details
        $itflow_490_own = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_internal_client_id FROM settings WHERE company_id = 1"))[0] ?? 0);
        if ($itflow_490_own && !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM clients WHERE client_id = $itflow_490_own"))) {
            $itflow_490_own = 0;
        }
        $itflow_490_company = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT company_name, company_currency FROM companies WHERE company_id = 1")) ?: [];
        if (!$itflow_490_own && trim((string) ($itflow_490_company['company_name'] ?? '')) !== '') {
            // The client you already keep for your own company, by its name - when there is just the one
            $itflow_490_named = mysqli_fetch_all(mysqli_query($mysqli, "SELECT client_id FROM clients WHERE client_archived_at IS NULL AND client_lead = 0
                AND client_name = '" . mysqli_real_escape_string($mysqli, (string) $itflow_490_company['company_name']) . "' LIMIT 2"));
            if (count($itflow_490_named) === 1) {
                $itflow_490_own = intval($itflow_490_named[0][0]);
                mysqli_query($mysqli, "UPDATE settings SET config_internal_client_id = $itflow_490_own WHERE company_id = 1");
                mysqli_query($mysqli, "UPDATE tickets SET ticket_billable = 0 WHERE ticket_client_id = $itflow_490_own AND ticket_billable = 1 AND ticket_invoice_id = 0");
                mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_billable = 0 WHERE recurring_ticket_client_id = $itflow_490_own AND recurring_ticket_billable = 1");
            }
        }
        if (!$itflow_490_own) {
            mysqli_query($mysqli, "INSERT INTO clients SET client_name = '" . mysqli_real_escape_string($mysqli, (string) ($itflow_490_company['company_name'] ?? 'Our company')) . "',
                client_currency_code = '" . mysqli_real_escape_string($mysqli, (string) ($itflow_490_company['company_currency'] ?? 'USD')) . "'");
            $itflow_490_own = intval(mysqli_insert_id($mysqli));
            mysqli_query($mysqli, "UPDATE settings SET config_internal_client_id = $itflow_490_own WHERE company_id = 1");
            $itflow_490_folder = dirname(__DIR__, 2) . "/uploads/clients/$itflow_490_own";
            if (!is_dir($itflow_490_folder) && @mkdir($itflow_490_folder, 0775, true)) {
                file_put_contents("$itflow_490_folder/index.php", "");
            }
        }

        $itflow_490_primary = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM locations WHERE location_client_id = $itflow_490_own AND location_primary = 1 AND location_archived_at IS NULL")) > 0;
        foreach ($itflow_490_offices as $itflow_490_office) {
            $itflow_490_text = function ($key) use ($mysqli, $itflow_490_office) {
                return "'" . mysqli_real_escape_string($mysqli, (string) $itflow_490_office[$key]) . "'";
            };
            $itflow_490_notes = $itflow_490_office['office_email'] !== '' ? 'Email: ' . $itflow_490_office['office_email'] : '';
            mysqli_query($mysqli, "INSERT INTO locations SET location_name = " . $itflow_490_text('office_name') . ",
                location_address = " . $itflow_490_text('office_address') . ", location_city = " . $itflow_490_text('office_city') . ",
                location_state = " . $itflow_490_text('office_state') . ", location_zip = " . $itflow_490_text('office_zip') . ",
                location_country = " . $itflow_490_text('office_country') . ", location_phone_country_code = " . $itflow_490_text('office_phone_country_code') . ",
                location_phone = " . $itflow_490_text('office_phone') . ", location_notes = '" . mysqli_real_escape_string($mysqli, $itflow_490_notes) . "',
                location_primary = " . ($itflow_490_primary ? 0 : 1) . ", location_client_id = $itflow_490_own");
            $itflow_490_map[intval($itflow_490_office['office_id'])] = intval(mysqli_insert_id($mysqli));
            $itflow_490_primary = true;
        }
    }

    // Agents, invites and purchase orders follow their office to its location - a removed one's to the main office, or for an order its address as typed
    $itflow_490_case = function ($column, $else) use ($itflow_490_map) {
        $when = '';
        foreach ($itflow_490_map as $office_id => $location_id) {
            $when .= " WHEN $office_id THEN $location_id";
        }
        return $when === '' ? $else : "CASE $column$when ELSE $else END";
    };
    mysqli_query($mysqli, "UPDATE users SET user_office_id = " . $itflow_490_case('user_office_id', '0') . " WHERE user_office_id > 0");
    mysqli_query($mysqli, "UPDATE user_invites SET invite_office_id = " . $itflow_490_case('invite_office_id', '0') . " WHERE invite_office_id > 0");
    mysqli_query($mysqli, "UPDATE purchase_orders SET po_ship_to_office_id = " . $itflow_490_case('po_ship_to_office_id', 'NULL') . " WHERE po_ship_to_office_id > 0");

    mysqli_commit($mysqli);
    mysqli_query($mysqli, "DROP TABLE `offices`");

    unset($itflow_490_offices, $itflow_490_map, $itflow_490_own, $itflow_490_company, $itflow_490_named, $itflow_490_folder, $itflow_490_primary, $itflow_490_office, $itflow_490_text, $itflow_490_notes, $itflow_490_case);
}

unset($itflow_490_has);
