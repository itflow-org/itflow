<?php

/*
 * ITFlow - GET/POST request handler for recurring invoices
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['add_invoice_recurring'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $config_recurring_invoice_prefix = escapeSql($config_recurring_invoice_prefix);
    $invoice_id = intval($_POST['invoice_id']);
    $recurring_invoice_frequency = validateRecurringFrequency($_POST['frequency']);

    $sql = mysqli_query($mysqli,"SELECT invoice_amount, invoice_category_id, invoice_client_id, invoice_currency_code,
        invoice_date, invoice_discount_amount, invoice_note, invoice_number, invoice_prefix, invoice_scope" . (billingRulesReady() ? ', invoice_discount_percent' : '') . " FROM invoices WHERE invoice_id = $invoice_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That invoice no longer exists.', 'error');
        redirect();
    }
    $invoice_prefix = escapeSql($row['invoice_prefix']);
    $invoice_number = intval($row['invoice_number']);
    $invoice_date = escapeSql(validateDate($row['invoice_date']));
    $invoice_amount = floatval($row['invoice_amount']);
    // Its discount goes with it - the amount already has it taken off
    $invoice_discount_amount = floatval($row['invoice_discount_amount']);
    $invoice_currency_code = escapeSql($row['invoice_currency_code']);
    $invoice_scope = escapeSql($row['invoice_scope']);
    $invoice_note = escapeSql($row['invoice_note']);
    $client_id = intval($row['invoice_client_id']);
    $category_id = intval($row['invoice_category_id']);

    enforceClientAccess();

    // A card fee it was paid with isn't billed again - that was for the payment
    $card_fees = billingWithoutCardFees(billingItems('invoice', $invoice_id))[1];
    $invoice_amount = round($invoice_amount - $card_fees, 2);

    // Atomically increment and get the new recurring_invoice number
    mysqli_query($mysqli, "
        UPDATE settings
        SET
            config_recurring_invoice_next_number = LAST_INSERT_ID(config_recurring_invoice_next_number),
            config_recurring_invoice_next_number = config_recurring_invoice_next_number + 1
        WHERE company_id = 1
    ");

    $recurring_invoice_number = mysqli_insert_id($mysqli);

    mysqli_query($mysqli,"INSERT INTO recurring_invoices SET recurring_invoice_prefix = '$config_recurring_invoice_prefix', recurring_invoice_number = $recurring_invoice_number, recurring_invoice_scope = '$invoice_scope', recurring_invoice_frequency = '$recurring_invoice_frequency', recurring_invoice_next_date = '" . recurringInvoiceStep($invoice_date, $recurring_invoice_frequency) . "', recurring_invoice_anchor_day = DAY('$invoice_date'), recurring_invoice_status = 1, " . billingDiscountSetSql('recurring', $invoice_discount_amount, isset($row['invoice_discount_percent']) ? floatval($row['invoice_discount_percent']) : null) . ", recurring_invoice_amount = $invoice_amount, recurring_invoice_currency_code = '$invoice_currency_code', recurring_invoice_note = '$invoice_note', recurring_invoice_category_id = $category_id, recurring_invoice_client_id = $client_id");

    $recurring_invoice_id = mysqli_insert_id($mysqli);

    mysqli_query($mysqli,"INSERT INTO history SET history_status = 'Draft', history_description = 'Recurring Invoice Created from INVOICE!', history_recurring_invoice_id = $recurring_invoice_id");

    $sql_items = mysqli_query($mysqli,"SELECT item_description, item_id, item_name, item_order, item_price, item_quantity, item_subtotal,
        item_tax, item_tax_id, item_total, item_product_id" . (billingRulesReady() ? ', item_minimum' : '') . " FROM invoice_items WHERE item_invoice_id = $invoice_id");
    while($row = mysqli_fetch_assoc($sql_items)) {
        if (billingCardFeeLine($row)) {
            continue;
        }
        $item_id = intval($row['item_id']);
        $item_name = escapeSql($row['item_name']);
        $item_description = escapeSql($row['item_description']);
        $item_quantity = floatval($row['item_quantity']);
        $item_price = floatval($row['item_price']);
        $item_subtotal = floatval($row['item_subtotal']);
        $item_tax = floatval($row['item_tax']);
        $item_total = floatval($row['item_total']);
        $item_order = intval($row['item_order']);
        $tax_id = intval($row['item_tax_id']);

        // Linked to its product, and a minimum commit line still one (functions/billing_rules.php)
        mysqli_query($mysqli,"INSERT INTO recurring_invoice_items SET item_name = '$item_name', item_description = '$item_description', item_quantity = $item_quantity, item_price = $item_price, item_subtotal = $item_subtotal, item_tax = $item_tax, item_total = $item_total, item_order = $item_order, item_tax_id = $tax_id, item_product_id = " . intval($row['item_product_id']) . billingMinimumCopySql($row) . ", item_recurring_invoice_id = $recurring_invoice_id");
    }

    logAudit("Recurring Invoice", "Create", "$session_name created recurring Invoice from Invoice $invoice_prefix$invoice_number", $client_id, $recurring_invoice_id);

    flashAlert("Invoice <strong>$invoice_prefix$invoice_number</strong> made recurring as <strong>$config_recurring_invoice_prefix$recurring_invoice_number</strong>" . ($card_fees > 0 ? ' - without its card fee' : ''));

    redirect("recurring_invoice.php?recurring_invoice_id=$recurring_invoice_id");

}

if (isset($_POST['add_recurring_invoice'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $config_recurring_invoice_prefix = escapeSql($config_recurring_invoice_prefix);
    $client_id = intval($_POST['client_id']);
    $frequency = validateRecurringFrequency($_POST['frequency']);
    $start_date = escapeSql(validateDate((string) ($_POST['start_date'] ?? '')));
    $category = intval($_POST['category']);
    $scope = escapeSql($_POST['scope']);
    // In money, or a percentage of the lines (functions/billing_rules.php)
    $recurring_discount_posted = billingDiscountPosted('recurring_invoice_discount');
    if ($recurring_discount_posted === null) {
        flashAlert('A percentage discount is a number over 0, up to 100', 'error');
        redirect();
    }
    [$recurring_invoice_discount, $recurring_invoice_discount_percent] = $recurring_discount_posted;
    $auto_send = intval($_POST['auto_send'] ?? 1) ? 1 : 0;
    // Made ahead of its date, and when one made ahead is due (functions/billing.php)
    $ahead_sql = recurringAheadReady() ? ", recurring_invoice_lead_days = " . recurringInvoiceLeadDays($_POST['lead_days'] ?? 0, $frequency)
        . ", recurring_invoice_due_mode = '" . (($_POST['due_mode'] ?? '') === 'next' ? 'next' : 'terms') . "'" : '';

    enforceClientAccess();

    // Atomically increment and get the new recurring_invoice number
    mysqli_query($mysqli, "
        UPDATE settings
        SET
            config_recurring_invoice_next_number = LAST_INSERT_ID(config_recurring_invoice_next_number),
            config_recurring_invoice_next_number = config_recurring_invoice_next_number + 1
        WHERE company_id = 1
    ");

    $recurring_invoice_number = mysqli_insert_id($mysqli);

    mysqli_query($mysqli,"INSERT INTO recurring_invoices SET recurring_invoice_prefix = '$config_recurring_invoice_prefix', recurring_invoice_number = $recurring_invoice_number, recurring_invoice_scope = '$scope', recurring_invoice_frequency = '$frequency', recurring_invoice_next_date = '$start_date', recurring_invoice_anchor_day = DAY('$start_date'), recurring_invoice_category_id = $category, recurring_invoice_status = 1, " . billingDiscountSetSql('recurring', $recurring_invoice_discount, $recurring_invoice_discount_percent) . ", recurring_invoice_amount = " . (0 - $recurring_invoice_discount) . ", recurring_invoice_auto_send = $auto_send, recurring_invoice_currency_code = '$session_company_currency', recurring_invoice_client_id = $client_id $ahead_sql");

    $recurring_invoice_id = mysqli_insert_id($mysqli);

    mysqli_query($mysqli,"INSERT INTO history SET history_status = 'Active', history_description = 'Recurring Invoice created', history_recurring_invoice_id = $recurring_invoice_id");

    logAudit("Recurring Invoice", "Create", "$session_name created recurring invoice $config_recurring_invoice_prefix$recurring_invoice_number - $scope", $client_id, $recurring_invoice_id);

    flashAlert("Recurring invoice <strong>$config_recurring_invoice_prefix$recurring_invoice_number</strong> created");

    redirect("recurring_invoice.php?recurring_invoice_id=$recurring_invoice_id");

}

/*
 * Copy a recurring invoice to another client (agent/modals/recurring_invoice/
 * recurring_invoice_copy.php) - its lines, scope, category, discount, notes,
 * how often and how it sends, starting on the day picked. Seat lines count
 * the new client's; one counting a license of the first client's keeps its
 * quantity and stops counting. Not autopay, a contract or the quote it came from.
 */
if (isset($_POST['copy_recurring_invoice'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $from = billingRow('recurring', intval($_POST['recurring_invoice_id'] ?? 0));
    if (!$from) {
        flashAlert('That recurring invoice no longer exists.', 'error');
        redirect();
    }
    $from_id = intval($from['recurring_invoice_id']);
    $client_id = intval($from['client_id']);
    enforceClientAccess();

    $client_id = intval($_POST['client_id'] ?? 0);
    enforceClientAccess();
    $client_name = getFieldById('clients', $client_id, 'client_name');
    if (!$client_id || $client_id === intval($from['client_id']) || !$client_name) {
        flashAlert('Pick the client to copy it to.', 'error');
        redirect();
    }

    $start = trim((string) ($_POST['start_date'] ?? ''));
    $start_check = DateTime::createFromFormat('!Y-m-d', $start);
    if (!$start_check || $start_check->format('Y-m-d') !== $start) {
        flashAlert('Pick the day its first invoice is made.', 'error');
        redirect();
    }
    $start_sql = escapeSql($start);

    $prefix = escapeSql($config_recurring_invoice_prefix);
    $number = billingNextNumber('recurring');
    $frequency = escapeSql($from['recurring_invoice_frequency']);
    $ahead_sql = recurringAheadReady() ? ", recurring_invoice_lead_days = " . intval($from['recurring_invoice_lead_days']) . ", recurring_invoice_due_mode = '" . escapeSql($from['recurring_invoice_due_mode']) . "'" : '';

    mysqli_query($mysqli, "INSERT INTO recurring_invoices SET recurring_invoice_prefix = '$prefix', recurring_invoice_number = $number,
        recurring_invoice_scope = '" . escapeSql($from['recurring_invoice_scope']) . "', recurring_invoice_frequency = '$frequency',
        recurring_invoice_next_date = '$start_sql', recurring_invoice_anchor_day = DAY('$start_sql'), recurring_invoice_status = 1,
        " . billingDiscountSetSql('recurring', $from['recurring_invoice_discount_amount'], isset($from['recurring_invoice_discount_percent']) ? floatval($from['recurring_invoice_discount_percent']) : null) . ", recurring_invoice_amount = 0,
        recurring_invoice_currency_code = '" . escapeSql($from['recurring_invoice_currency_code']) . "', recurring_invoice_note = '" . escapeSql($from['recurring_invoice_note']) . "',
        recurring_invoice_auto_send = " . intval($from['recurring_invoice_auto_send']) . ", recurring_invoice_email_notify = " . intval($from['recurring_invoice_email_notify']) . ",
        recurring_invoice_category_id = " . intval($from['recurring_invoice_category_id']) . ", recurring_invoice_client_id = $client_id $ahead_sql");
    $recurring_invoice_id = intval(mysqli_insert_id($mysqli));

    // The lines as they are - a license seat line keeps its quantity, as the license is the other client's
    mysqli_query($mysqli, "INSERT INTO recurring_invoice_items (item_name, item_description, item_quantity, item_price, item_subtotal, item_tax, item_total, item_order,
            item_tax_id, item_product_id, item_seat_source, item_seat_filter, item_seat_minimum" . (billingRulesReady() ? ', item_minimum' : '') . ", item_recurring_invoice_id)
        SELECT item_name, item_description, item_quantity, item_price, item_subtotal, item_tax, item_total, item_order, item_tax_id, item_product_id,
            IF(item_seat_source = 'license', NULL, item_seat_source), IF(item_seat_source = 'license', NULL, item_seat_filter), IF(item_seat_source = 'license', 0, item_seat_minimum),
            " . (billingRulesReady() ? 'item_minimum, ' : '') . "$recurring_invoice_id
        FROM recurring_invoice_items WHERE item_recurring_invoice_id = $from_id AND item_archived_at IS NULL ORDER BY item_order, item_id");

    // Seat lines counted for the new client, taxes at today's rates, and the total
    $from_number = billingNumber('recurring', $from);
    $new_number = "$config_recurring_invoice_prefix$number";
    billingLog('recurring', $recurring_invoice_id, 'Active', "Copied from $from_number ({$from['client_name']}) by " . stripslashes($session_name));
    $seat_changes = recurringInvoiceRefresh($recurring_invoice_id, stripslashes($session_name));
    billingLog('recurring', $from_id, $from['recurring_invoice_status'] ? 'Active' : 'Paused', "Copied to $client_name as $new_number by " . stripslashes($session_name));

    logAudit("Recurring Invoice", "Create", escapeSql("$session_name copied recurring invoice $from_number to $client_name as $new_number"), $client_id, $recurring_invoice_id);

    flashAlert("Recurring invoice <strong>" . escapeHtml($new_number) . "</strong> made for <strong>" . escapeHtml($client_name) . "</strong>, first billing on " . escapeHtml($start)
        . ($seat_changes ? ' - seats counted for them: ' . escapeHtml(implode('; ', $seat_changes)) : ''));

    redirect("recurring_invoice.php?client_id=$client_id&recurring_invoice_id=$recurring_invoice_id");

}

if (isset($_POST['edit_recurring_invoice'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_id = intval($_POST['recurring_invoice_id']);
    $frequency = validateRecurringFrequency($_POST['frequency']);
    $next_date = escapeSql(validateDate((string) ($_POST['next_date'] ?? '')));
    $category = intval($_POST['category']);
    $scope = escapeSql($_POST['scope']);
    $status = intval($_POST['status']);
    // In money, or a percentage of the lines (functions/billing_rules.php)
    $recurring_discount_posted = billingDiscountPosted('recurring_invoice_discount');
    if ($recurring_discount_posted === null) {
        flashAlert('A percentage discount is a number over 0, up to 100', 'error');
        redirect();
    }
    [$recurring_invoice_discount, $recurring_invoice_discount_percent] = $recurring_discount_posted;
    $auto_send = intval($_POST['auto_send']);
    // Made ahead of its date, and when one made ahead is due - kept as it is by a form without them
    $ahead_sql = recurringAheadReady() && isset($_POST['lead_days']) ? ", recurring_invoice_lead_days = " . recurringInvoiceLeadDays($_POST['lead_days'], $frequency)
        . ", recurring_invoice_due_mode = '" . (($_POST['due_mode'] ?? '') === 'next' ? 'next' : 'terms') . "'" : '';

    // Get Recurring Invoice Details and Client ID for Logging
    $sql = mysqli_query($mysqli,"SELECT recurring_invoice_prefix, recurring_invoice_number, recurring_invoice_client_id FROM recurring_invoices WHERE recurring_invoice_id = $recurring_invoice_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That recurring invoice no longer exists.', 'error');
        redirect();
    }
    $recurring_invoice_prefix = escapeSql($row['recurring_invoice_prefix']);
    $recurring_invoice_number = intval($row['recurring_invoice_number']);
    $client_id = intval($row['recurring_invoice_client_id']);

    enforceClientAccess();

    // The day of the month it bills on stays put unless the next date moves -
    // so a schedule on the 31st that is on the 28th this month keeps the 31st.
    // (Set before next_date: MySQL reads a column already set in the same
    // UPDATE as its new value.)
    mysqli_query($mysqli,"UPDATE recurring_invoices SET recurring_invoice_scope = '$scope', recurring_invoice_frequency = '$frequency', recurring_invoice_anchor_day = IF(recurring_invoice_next_date = '$next_date' AND recurring_invoice_anchor_day > 0, recurring_invoice_anchor_day, DAY('$next_date')), recurring_invoice_next_date = '$next_date', recurring_invoice_category_id = $category, " . billingDiscountSetSql('recurring', $recurring_invoice_discount, $recurring_invoice_discount_percent) . ", recurring_invoice_auto_send = $auto_send, recurring_invoice_status = $status" . (recurringPauseReady() ? ", recurring_invoice_paused_until = IF($status = 1, NULL, recurring_invoice_paused_until)" : '') . " $ahead_sql WHERE recurring_invoice_id = $recurring_invoice_id");

    billingRecalc('recurring', $recurring_invoice_id);

    mysqli_query($mysqli,"INSERT INTO history SET history_status = '" . ($status ? 'Active' : 'Paused') . "', history_description = 'Edited by $session_name', history_recurring_invoice_id = $recurring_invoice_id");

    logAudit("Recurring Invoice", "Edit", "$session_name edited recurring invoice $recurring_invoice_prefix$recurring_invoice_number - $scope", $client_id, $recurring_invoice_id);

    flashAlert("Recurring invoice <strong>$recurring_invoice_prefix$recurring_invoice_number</strong> saved");

    redirect();

}

if (isset($_GET['delete_recurring_invoice'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 3);

    $recurring_invoice_id = intval($_GET['delete_recurring_invoice']);

    // Get Recurring Invoice Details and Client ID for Logging
    $sql = mysqli_query($mysqli,"SELECT recurring_invoice_prefix, recurring_invoice_number, recurring_invoice_scope, recurring_invoice_client_id FROM recurring_invoices WHERE recurring_invoice_id = $recurring_invoice_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That recurring invoice no longer exists.', 'error');
        redirect();
    }
    $recurring_invoice_prefix = escapeSql($row['recurring_invoice_prefix']);
    $recurring_invoice_number = intval($row['recurring_invoice_number']);
    $recurring_invoice_scope = escapeSql($row['recurring_invoice_scope']);
    $client_id = intval($row['recurring_invoice_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"DELETE FROM recurring_invoices WHERE recurring_invoice_id = $recurring_invoice_id");

    // Its autopay goes with it - the nightly run would otherwise keep a card set up for nothing
    mysqli_query($mysqli,"DELETE FROM recurring_payments WHERE recurring_payment_recurring_invoice_id = $recurring_invoice_id");

    // A contract it billed is no longer linked to it
    if (contractBillingReady()) {
        mysqli_query($mysqli, "UPDATE contracts SET contract_recurring_invoice_id = 0, contract_recurring_stopped_at = NULL WHERE contract_recurring_invoice_id = $recurring_invoice_id");
    }

    // The recurring expenses it covered are only our cost again
    mysqli_query($mysqli,"UPDATE recurring_expenses SET recurring_expense_recurring_invoice_id = NULL WHERE recurring_expense_recurring_invoice_id = $recurring_invoice_id");

    //Delete Items Associated with the Recurring
    $sql = mysqli_query($mysqli,"SELECT item_id FROM recurring_invoice_items WHERE item_recurring_invoice_id = $recurring_invoice_id");
    while($row = mysqli_fetch_assoc($sql)) {
        $item_id = intval($row['item_id']);
        mysqli_query($mysqli,"DELETE FROM recurring_invoice_items WHERE item_id = $item_id");
    }

    //Delete History Associated with the Invoice
    $sql = mysqli_query($mysqli,"SELECT history_id FROM history WHERE history_recurring_invoice_id = $recurring_invoice_id");
    while($row = mysqli_fetch_assoc($sql)) {
        $history_id = intval($row['history_id']);
        mysqli_query($mysqli,"DELETE FROM history WHERE history_id = $history_id");
    }

    logAudit("Recurring Invoice", "Delete", "$session_name deleted recurring invoice $recurring_invoice_prefix$recurring_invoice_number - $recurring_invoice_scope", $client_id);

    flashAlert("Recurring invoice <strong>$recurring_invoice_prefix$recurring_invoice_number</strong> deleted", 'error');

    redirect();

}

/*
 * Invoice Now - the invoice for the next run, made today. The schedule moves
 * one period on from that run, so it takes its place rather than adding one.
 */
if (isset($_GET['force_recurring'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_id = intval($_GET['force_recurring']);
    $recurring = billingRow('recurring', $recurring_invoice_id);
    if (!$recurring) {
        flashAlert('That recurring invoice no longer exists.', 'error');
        redirect();
    }
    $client_id = intval($recurring['client_id']);

    enforceClientAccess();

    // The run the page showed - a second press (or a second tab) finds it
    // already billed instead of billing the one after
    $run = (string) ($_GET['run'] ?? '');
    $invoice_id = recurringInvoiceGenerate($recurring_invoice_id, stripslashes($session_name), true, $run !== '' ? $run : null);
    if (!$invoice_id) {
        flashAlert('The run on ' . escapeHtml($run !== '' ? $run : $recurring['recurring_invoice_next_date']) . ' was already billed - nothing more was made. It next runs on ' . escapeHtml(getFieldById('recurring_invoices', $recurring_invoice_id, 'recurring_invoice_next_date')) . '.', 'warning');
        redirect();
    }

    $invoice = billingRow('invoice', $invoice_id);
    $next = getFieldById('recurring_invoices', $recurring_invoice_id, 'recurring_invoice_next_date');
    flashAlert('<strong>' . escapeHtml(billingNumber('invoice', $invoice)) . '</strong> made from ' . escapeHtml(billingNumber('recurring', $recurring))
        . ($invoice['invoice_status'] === 'Sent' ? ' and emailed' : ' - a draft to check and send') . '. The next one is on ' . escapeHtml($next) . '.');

    redirect("invoice.php?invoice_id=$invoice_id");

}

if (isset($_POST['set_recurring_payment'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_id = intval($_POST['recurring_invoice_id']);
    $saved_payment_id = intval($_POST['saved_payment_id']);

    // Get Recurring Invoice Info for logging and alerting
    $sql = mysqli_query($mysqli, "SELECT recurring_invoice_amount, recurring_invoice_client_id, recurring_invoice_currency_code,
        recurring_invoice_number, recurring_invoice_prefix FROM recurring_invoices WHERE recurring_invoice_id = $recurring_invoice_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That recurring invoice no longer exists.', 'error');
        redirect();
    }
    $client_id = intval($row['recurring_invoice_client_id']);
    $recurring_invoice_prefix = escapeSql($row['recurring_invoice_prefix']);
    $recurring_invoice_number = intval($row['recurring_invoice_number']);
    $recurring_invoice_currency_code = escapeSql($row['recurring_invoice_currency_code']);
    $recurring_invoice_amount = floatval($row['recurring_invoice_amount']);

    enforceClientAccess();

    if ($saved_payment_id) {

        // Get Payment provider and method
        $sql = mysqli_query($mysqli, "
            SELECT payment_provider_account, payment_provider_id, payment_provider_name,
                saved_payment_description FROM payment_providers
            LEFT JOIN client_saved_payment_methods ON saved_payment_provider_id = payment_provider_id
            WHERE saved_payment_id = $saved_payment_id
            AND saved_payment_client_id = $client_id
        ");

        $row = mysqli_fetch_assoc($sql);

        if (!$row) {
            flashAlert("Payment method not found for this client.", 'error');
            redirect();
        }

        $provider_id = intval($row['payment_provider_id']);
        $provider_name = escapeSql($row['payment_provider_name']);
        $account_id = intval($row['payment_provider_account']);
        $saved_payment_description = escapeSql($row['saved_payment_description']);

        mysqli_query($mysqli, "DELETE FROM recurring_payments WHERE recurring_payment_recurring_invoice_id = $recurring_invoice_id");
        mysqli_query($mysqli,"INSERT INTO recurring_payments SET recurring_payment_currency_code = '$recurring_invoice_currency_code', recurring_payment_account_id = $account_id, recurring_payment_method = 'Credit Card', recurring_payment_recurring_invoice_id = $recurring_invoice_id, recurring_payment_saved_payment_id = $saved_payment_id");
        // Get Payment ID for reference
        $recurring_payment_id = mysqli_insert_id($mysqli);

        logAudit("Recurring Invoice", "Auto Payment", "$session_name created Auto Pay for Recurring Invoice $recurring_invoice_prefix$recurring_invoice_number in the amount of " . billingMoney($recurring_invoice_amount, $recurring_invoice_currency_code), $client_id, $recurring_invoice_id);

        flashAlert("Automatic payment with <strong>$saved_payment_description</strong> turned on for recurring invoice <strong>$recurring_invoice_prefix$recurring_invoice_number</strong>");
    } else {
        // Delete
        mysqli_query($mysqli, "DELETE FROM recurring_payments WHERE recurring_payment_recurring_invoice_id = $recurring_invoice_id");

        logAudit("Recurring Invoice", "Auto Payment", "$session_name removed Auto Pay for Recurring Invoice $recurring_invoice_prefix$recurring_invoice_number in the amount of " . billingMoney($recurring_invoice_amount, $recurring_invoice_currency_code), $client_id, $recurring_invoice_id);

        flashAlert("Automatic payment turned off for recurring invoice <strong>$recurring_invoice_prefix$recurring_invoice_number</strong>", 'error');
    }

    redirect();

}

/*
 * Whether a recurring invoice's invoices offer the client autopay while it
 * has none - its switch in the Autopay card (autopayOffer(),
 * functions/billing_pay.php).
 */
if (isset($_POST['set_recurring_offer_autopay'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_id = intval($_POST['recurring_invoice_id'] ?? 0);
    $recurring = billingRow('recurring', $recurring_invoice_id);
    if (!$recurring || !array_key_exists('recurring_invoice_offer_autopay', $recurring)) {
        flashAlert('That recurring invoice no longer exists.', 'error');
        redirect();
    }
    $client_id = intval($recurring['recurring_invoice_client_id']);

    enforceClientAccess();

    $offer = empty($_POST['offer_autopay']) ? 0 : 1;
    $number = billingNumber('recurring', $recurring);
    if ($offer !== intval($recurring['recurring_invoice_offer_autopay'])) {
        mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_offer_autopay = $offer WHERE recurring_invoice_id = $recurring_invoice_id");
        billingLog('recurring', $recurring_invoice_id, 'Autopay', ($offer ? 'Autopay offered to the client again' : 'Autopay no longer offered to the client') . ' - by ' . stripslashes($session_name));
        logAudit("Recurring Invoice", "Edit", "$session_name " . ($offer ? 'turned on' : 'turned off') . " offering autopay for recurring invoice " . escapeSql($number), $client_id, $recurring_invoice_id);
    }

    flashAlert($offer ? 'Invoices from <strong>' . escapeHtml($number) . '</strong> offer the client autopay' : 'Invoices from <strong>' . escapeHtml($number) . "</strong> no longer offer the client autopay");

    redirect();

}

if (isExportRequest('export_recurring_invoices')) {

    validateCSRFToken();

    // Exports are reads - see CONTRIBUTING.md
    enforceUserPermission('module_sales');

    $format = resolveExportFormat($_POST['export_recurring_invoices']);

    // Filters inherited from the recurring invoices page - mirrors agent/recurring_invoices.php
    $filter_summary = [];

    if (!empty($_POST['client_id'])) {
        $client_id = intval($_POST['client_id']);
        $client_query = "AND recurring_invoice_client_id = $client_id";
        $client_name = getFieldById('clients', $client_id, 'client_name');
        $file_name_prepend = "$client_name-";
        $filter_summary['Client'] = $client_name;

        enforceClientAccess();
    } else {
        $client_query = '';
        $client_id = 0; // for Logging
        $file_name_prepend = "$session_company_name-";
    }

    // Status Filter
    if (isset($_POST['status']) && $_POST['status'] === 'inactive') {
        $status_query = "AND recurring_invoice_status = 0";
        $filter_summary['Status'] = 'Inactive';
    } elseif (isset($_POST['status']) && $_POST['status'] === 'active') {
        $status_query = "AND recurring_invoice_status = 1";
        $filter_summary['Status'] = 'Active';
    } else {
        // Default - any
        $status_query = '';
    }

    // Date Filter
    $dtf = escapeSql(!empty($_POST['dtf']) ? $_POST['dtf'] : '1970-01-01');
    $dtt = escapeSql(!empty($_POST['dtt']) ? $_POST['dtt'] : '2099-12-31');
    $date_range = formatExportDateRange($dtf, $dtt);
    if ($date_range) {
        $filter_summary['Created'] = $date_range;
    }

    // Search Filter
    $q = escapeSql($_POST['q'] ?? '');
    if (!empty($q)) {
        $filter_summary['Search'] = $_POST['q'];
    }

    // Category Filter
    $category_query = '';
    if (!empty($_POST['category'])) {
        $filter_category_id = intval($_POST['category']);
        $category_query = "AND recurring_invoice_category_id = $filter_category_id";
        $filter_summary['Category'] = getFieldById('categories', $filter_category_id, 'category_name');
    }

    $sql = mysqli_query(
        $mysqli,
        "SELECT client_name, recurring_invoice_id, recurring_invoice_amount, recurring_invoice_created_at,
        recurring_invoice_frequency, recurring_invoice_number, recurring_invoice_prefix,
        recurring_invoice_scope, category_name FROM recurring_invoices
        LEFT JOIN clients ON recurring_invoice_client_id = client_id
        LEFT JOIN categories ON recurring_invoice_category_id = category_id
        WHERE (CONCAT(recurring_invoice_prefix,recurring_invoice_number) LIKE '%$q%' OR recurring_invoice_frequency LIKE '%$q%' OR recurring_invoice_scope LIKE '%$q%' OR client_name LIKE '%$q%' OR category_name LIKE '%$q%')
        AND DATE(recurring_invoice_created_at) BETWEEN '$dtf' AND '$dtt'
        $status_query
        $client_query
        $category_query
        " . clientScopeSql('recurring_invoice_client_id') . "
        ORDER BY recurring_invoice_number ASC"
    );

    $num_rows = mysqli_num_rows($sql);

    guardExportHasRows($num_rows, 'recurring invoices');

    if ($num_rows > 0) {

        guardExportPdfRowCount($format, $num_rows);

        $export = beginExport('recurring_invoices', $format, $file_name_prepend . 'RecurringInvoices', 'Recurring Invoices', summarizeExportFilters($filter_summary));

        while ($row = mysqli_fetch_assoc($sql)) {
            $row['recurring_invoice_number_display'] = $row['recurring_invoice_prefix'] . $row['recurring_invoice_number'];
            $row['recurring_invoice_frequency_display'] = recurringInvoiceFrequencies()[$row['recurring_invoice_frequency']] ?? ucfirst((string) $row['recurring_invoice_frequency']);
            if (isset($export['columns']['recurring_invoice_tax'])) {
                $row['recurring_invoice_tax'] = round(array_sum(array_column(billingItems('recurring', $row['recurring_invoice_id']), 'item_tax')), 2);
            }
            addExportRow($export, $row);
        }

        finishExport($export);
    }

    logAudit("Recurring Invoice", "Export", "$session_name exported $num_rows recurring invoice(s) to a " . strtoupper($format) . " file", $client_id);

    exit;

}

if (isset($_GET['recurring_invoice_email_notify'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_email_notify = intval($_GET['recurring_invoice_email_notify']);
    $recurring_invoice_id = intval($_GET['recurring_invoice_id'] ?? 0);

    $sql = mysqli_query($mysqli,"SELECT recurring_invoice_client_id, recurring_invoice_number, recurring_invoice_prefix FROM recurring_invoices WHERE recurring_invoice_id = $recurring_invoice_id");
    $row = mysqli_fetch_assoc($sql);
    if (!$row) {
        flashAlert('That recurring invoice no longer exists.', 'error');
        redirect();
    }
    $recurring_invoice_prefix = escapeSql($row['recurring_invoice_prefix']);
    $recurring_invoice_number = intval($row['recurring_invoice_number']);
    $client_id = intval($row['recurring_invoice_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE recurring_invoices SET recurring_invoice_email_notify = $recurring_invoice_email_notify WHERE recurring_invoice_id = $recurring_invoice_id");

    // Wording
    if ($recurring_invoice_email_notify) {
        $notify_wording = "On";
    } else {
        $notify_wording = "Off";
    }

    logAudit("Recurring Invoice", "Edit", "$session_name turned $notify_wording Email Notifications for Recurring Invoice $recurring_invoice_prefix$recurring_invoice_number", $client_id, $recurring_invoice_id);

    flashAlert("Email Notifications <strong>$notify_wording</strong>", 'error');

    redirect();

}
