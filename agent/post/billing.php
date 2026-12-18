<?php

/*
 * ITFlow - line items on invoices, quotes and recurring invoices, and the
 * small things the billing pages do in place.
 *
 * One handler for the lines on all three - which kind is in the form's
 * "type" (invoice, quote, recurring); functions/billing.php does the work.
 * A line can only change while the document is open for it: not once an
 * invoice is paid, cancelled or non-billable, nor once a quote has been
 * answered or invoiced.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

/**
 * The document a line request is for, checked: the kind, the row (scoped to
 * the clients this agent may open) and that its lines may change. Flashes
 * and goes back when not.
 */
function billingPostDocument($type, $id) {
    global $client_id;
    $t = billingType($type);
    $row = $t ? billingRow($type, $id) : null;
    if (!$row) {
        flashAlert('That document no longer exists, or is not one you can open', 'error');
        redirect();
    }
    $client_id = intval($row['client_id']);
    enforceClientAccess();
    if (!billingCanEditItems($type, $row)) {
        flashAlert(billingNumber($type, $row) . " can't be changed now - " . ($type === 'quote' ? 'it has been answered or invoiced' : 'it is paid, cancelled or non-billable'), 'error');
        redirect();
    }
    return $row;
}

/** Back to the document, at the lines. */
function billingPostBack($type, $id, $hash = 'items') {
    $t = billingType($type);
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $path = (string) parse_url($referer, PHP_URL_PATH);
    $url = basename($path) === $t['page'] ? strtok($referer, '#') : $t['page'] . '?' . $t['param'] . '=' . intval($id);
    redirect($url . ($hash !== '' ? "#$hash" : ''));
}

/** What billing time did, for the flash - "TCK-12 and 3 more billed on INV-45 - 6.5 h on 4 lines". */
function unbilledResultText(array $result) {
    $tickets = $result['tickets'];
    $what = count($tickets) === 1 ? $tickets[0] : $tickets[0] . ' and ' . (count($tickets) - 1) . ' more';
    $text = '<strong>' . escapeHtml($what) . '</strong> billed on <strong>' . escapeHtml($result['number']) . '</strong> - ' . billingQuantity($result['hours']) . ' h'
        . ($result['lines'] > 1 ? ' on ' . $result['lines'] . ' lines' : '');
    if ($result['no_charge']) {
        $text .= '. ' . escapeHtml(implode(', ', $result['no_charge'])) . (count($result['no_charge']) === 1 ? ' had' : ' had') . ' no hours, so went on with no charge';
    }
    return $text;
}

/** What billing tickets, expenses, trips and parts together did, for the flash - the time's text, then the expenses', the trips' and the parts'. */
function unbilledBothText(array $result, $currency) {
    $parts = [];
    if ($result['time']) {
        $parts[] = unbilledResultText($result['time']);
    }
    if ($result['expenses']) {
        $e = $result['expenses'];
        $parts[] = ($result['time'] ? '' : '<strong>' . escapeHtml($e['number']) . '</strong>: ') . '<strong>' . $e['expenses'] . ' expense' . ($e['expenses'] === 1 ? '' : 's') . '</strong> billed - '
            . escapeHtml(billingMoney($e['amount'], $currency)) . ' on ' . escapeHtml(billingMoney($e['cost'], $currency)) . ' of cost';
    }
    if (!empty($result['trips'])) {
        $t = $result['trips'];
        $parts[] = ($result['time'] || $result['expenses'] ? '' : '<strong>' . escapeHtml($t['number']) . '</strong>: ') . '<strong>' . $t['trips'] . ' trip' . ($t['trips'] === 1 ? '' : 's') . '</strong> billed - '
            . escapeHtml(billingMoney($t['amount'], $currency)) . ' for ' . escapeHtml(tripDistanceText($t['miles']));
    }
    if (!empty($result['parts'])) {
        $p = $result['parts'];
        $parts[] = ($result['time'] || $result['expenses'] || !empty($result['trips']) ? '' : '<strong>' . escapeHtml($p['number']) . '</strong>: ') . '<strong>' . $p['parts'] . ' part' . ($p['parts'] === 1 ? '' : 's') . '</strong> billed - '
            . escapeHtml(billingMoney($p['amount'], $currency));
    }
    $text = implode('. ', $parts);
    if ($result['error'] !== '') {
        $text .= '. Not billed: ' . escapeHtml($result['error']);
    }
    return $text;
}

/** The ticked expenses and their prices from Unbilled Time - expense id => price; empty unless the agent can bill them. */
function unbilledPostPrices() {
    $prices = [];
    foreach (array_unique(array_filter(array_map('intval', (array) ($_POST['expense_ids'] ?? [])))) as $expense_id) {
        $prices[$expense_id] = $_POST['expense_price'][$expense_id] ?? null;
    }
    if ($prices) {
        enforceUserPermission('module_financial', 2);
    }
    return $prices;
}

/** The ticked trips and their prices from Unbilled Time - trip id => price; empty unless the agent can bill them. */
function unbilledPostTripPrices() {
    $prices = [];
    foreach (array_unique(array_filter(array_map('intval', (array) ($_POST['trip_ids'] ?? [])))) as $trip_id) {
        $prices[$trip_id] = $_POST['trip_price'][$trip_id] ?? null;
    }
    if ($prices) {
        enforceUserPermission('module_financial', 2);
    }
    return $prices;
}

/** The ticked parts used on tickets and their prices from Unbilled Time - part id => price each (functions/ticket_parts.php). */
function unbilledPostPartPrices() {
    $prices = [];
    foreach (array_unique(array_filter(array_map('intval', (array) ($_POST['part_ids'] ?? [])))) as $part_id) {
        $prices[$part_id] = $_POST['part_price'][$part_id] ?? null;
    }
    return $prices;
}

/** The audit log's name for each kind. */
function billingAuditType($type) {
    return ['invoice' => 'Invoice', 'quote' => 'Quote', 'recurring' => 'Recurring Invoice'][$type] ?? 'Invoice';
}

if (isset($_POST['billing_item_save'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $type = (string) ($_POST['type'] ?? '');
    $doc_id = intval($_POST['doc_id'] ?? 0);
    $item_id = intval($_POST['item_id'] ?? 0);
    $row = billingPostDocument($type, $doc_id);
    $number = billingNumber($type, $row);

    $saved = billingItemSave($type, $doc_id, $_POST, $item_id, $error);
    if (!$saved) {
        flashAlert(escapeHtml($error), 'error');
        billingPostBack($type, $doc_id, $item_id ? 'items' : 'add-line');
    }

    $name = trim((string) $_POST['name']);
    logAudit(billingAuditType($type), 'Edit', escapeSql("$session_name " . ($item_id ? 'edited' : 'added') . " line $name " . ($item_id ? 'on' : 'to') . " $number"), $client_id, $doc_id);

    // A quote line's picture - a new one, or taken off (functions/quote_images.php)
    $image_error = $type === 'quote' ? quoteImageSave('quote_items', $saved, $_POST, $_FILES) : '';
    if ($image_error !== '') {
        flashAlert('<strong>' . escapeHtml($name) . '</strong> ' . ($item_id ? 'saved' : 'added') . ', but its picture couldn\'t be added: ' . escapeHtml($image_error), 'warning');
        billingPostBack($type, $doc_id, "line-$saved");
    }

    flashAlert('<strong>' . escapeHtml($name) . '</strong> ' . ($item_id ? 'saved' : 'added'));

    billingPostBack($type, $doc_id, $item_id ? "line-$saved" : 'add-line');

}

/*
 * Lines written with AI (modals/billing/billing_ai_writer.php), on a quote or
 * an invoice - the ticked ones added in order, each taxed as a line of its
 * kind is (a product at its own rate, labor as time, the rest as typed-in
 * lines); then the scope and the note, when the agent kept them - the note
 * goes after any already there. A line that can't go on is said, and the rest
 * still do.
 */
if (isset($_POST['billing_ai_lines'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $type = (string) ($_POST['type'] ?? '');
    $doc_id = intval($_POST['doc_id'] ?? 0);
    if (!in_array($type, ['quote', 'invoice'], true)) {
        flashAlert('That document no longer exists, or is not one you can open', 'error');
        redirect();
    }
    $row = billingPostDocument($type, $doc_id);
    $t = billingType($type);
    $c = $t['col'];
    $number = billingNumber($type, $row);

    $added = [];
    $failed = [];
    foreach (array_slice((array) ($_POST['lines'] ?? []), 0, 25) as $line) {
        if (!is_array($line) || empty($line['include'])) {
            continue;
        }
        $name = trim((string) ($line['name'] ?? ''));
        $kind = in_array($line['kind'] ?? '', ['catalog', 'labor', 'other'], true) ? $line['kind'] : 'other';
        $product_id = $kind === 'catalog' ? intval($line['product_id'] ?? 0) : 0;
        $product_tax_id = $product_id ? getFieldById('products', $product_id, 'product_tax_id') : null;
        if ($product_tax_id === null) {
            $product_id = 0;
        }
        if (trim((string) ($line['price'] ?? '')) === '') {
            $failed[] = ($name !== '' ? $name : 'A line') . ' - it needs a price';
            continue;
        }
        $in = [
            'name' => $name,
            'description' => str_replace("\r", '', (string) ($line['description'] ?? '')),
            'qty' => $line['qty'] ?? '1',
            'price' => $line['price'],
            'tax_id' => $kind === 'labor' ? taxDefaultFor($client_id, 'time') : ($product_id ? taxDefaultFor($client_id, 'product', intval($product_tax_id)) : taxDefaultFor($client_id)),
            'product_id' => $product_id,
        ];
        if ($type === 'quote') {
            $in['frequency'] = (string) ($line['frequency'] ?? '');
        }
        if (billingItemSave($type, $doc_id, $in, 0, $error)) {
            $added[] = $name;
        } else {
            $failed[] = ($name !== '' ? $name : 'A line') . ' - ' . rtrim($error, '.');
        }
    }

    // The scope and the note, when kept
    $kept = [];
    $scope = trim((string) ($_POST['scope'] ?? ''));
    if (!empty($_POST['use_scope']) && $scope !== '') {
        mysqli_query($mysqli, "UPDATE {$t['table']} SET {$c}_scope = '" . escapeSql(mb_substr($scope, 0, 255)) . "' WHERE {$c}_id = $doc_id");
        $kept[] = 'the scope';
    }
    $note = trim(str_replace("\r", '', (string) ($_POST['note'] ?? '')));
    if (!empty($_POST['use_note']) && $note !== '') {
        $old_note = trim((string) $row["{$c}_note"]);
        $note = $old_note === '' ? $note : "$old_note\n\n$note";
        mysqli_query($mysqli, "UPDATE {$t['table']} SET {$c}_note = '" . escapeSql($note) . "' WHERE {$c}_id = $doc_id");
        $kept[] = 'the note';
    }

    $not_added = $failed ? '<br>Not added: ' . escapeHtml(implode('; ', $failed)) . '.' : '';
    if (!$added && !$kept) {
        flashAlert('Nothing was added to <strong>' . escapeHtml($number) . '</strong> - ' . ($failed ? 'none of the lines could go on.' . $not_added : 'tick the lines to add'), 'error');
        billingPostBack($type, $doc_id);
    }

    $what = $added ? count($added) . ' line' . (count($added) === 1 ? '' : 's') : '';
    $what = trim($what . ($what !== '' && $kept ? ', with ' : '') . implode(' and ', $kept));
    logAudit(billingAuditType($type), 'Edit', "$session_name added " . escapeSql($what) . ' written with AI to ' . escapeSql($number), $client_id, $doc_id);

    flashAlert('<strong>' . escapeHtml(ucfirst($what)) . '</strong> added to <strong>' . escapeHtml($number) . '</strong>' . $not_added, $failed ? 'warning' : 'success');

    billingPostBack($type, $doc_id);

}

if (isset($_GET['billing_item_delete'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $type = (string) ($_GET['type'] ?? '');
    $doc_id = intval($_GET['doc_id'] ?? 0);
    $item_id = intval($_GET['billing_item_delete']);
    $row = billingPostDocument($type, $doc_id);

    $item = billingItemDelete($type, $doc_id, $item_id);
    if (!$item) {
        flashAlert('That line was already gone', 'error');
        billingPostBack($type, $doc_id);
    }

    logAudit(billingAuditType($type), 'Edit', escapeSql("$session_name removed line {$item['item_name']} from " . billingNumber($type, $row)), $client_id, $doc_id);

    flashAlert('<strong>' . escapeHtml($item['item_name']) . '</strong> removed', 'error');

    billingPostBack($type, $doc_id);

}

/* Take the tax off every line - an exempt client's document (taxDocWarning()) */
if (isset($_GET['billing_remove_tax'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $type = (string) ($_GET['type'] ?? '');
    $doc_id = intval($_GET['billing_remove_tax']);
    $row = billingPostDocument($type, $doc_id);
    $number = billingNumber($type, $row);

    $lines = billingRemoveTax($type, $doc_id);

    logAudit(billingAuditType($type), 'Edit', escapeSql("$session_name took the tax off $lines line" . ($lines === 1 ? '' : 's') . " on $number - the client is tax exempt"), $client_id, $doc_id);

    flashAlert("Tax taken off $lines line" . ($lines === 1 ? '' : 's') . " on <strong>" . escapeHtml($number) . "</strong>");

    billingPostBack($type, $doc_id);

}

/*
 * Pause or resume a recurring invoice. Resuming one whose next date has
 * passed says so - it only runs on its next date, so that has to move first.
 */
if (isset($_GET['recurring_invoice_set_status'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_id = intval($_GET['recurring_invoice_set_status']);
    $status = intval($_GET['status'] ?? 0) ? 1 : 0;
    $row = billingRow('recurring', $recurring_invoice_id);
    if (!$row) {
        flashAlert('That recurring invoice no longer exists', 'error');
        redirect();
    }
    $client_id = intval($row['client_id']);
    enforceClientAccess();

    $number = billingNumber('recurring', $row);
    // A pause with an end date ends either way - resumed now, or paused until resumed
    mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_status = $status" . (recurringPauseReady() ? ", recurring_invoice_paused_until = NULL" : '') . " WHERE recurring_invoice_id = $recurring_invoice_id");
    billingLog('recurring', $recurring_invoice_id, $status ? 'Active' : 'Paused', ($status ? 'Resumed' : 'Paused') . " by $session_name");
    logAudit('Recurring Invoice', 'Edit', escapeSql("$session_name " . ($status ? 'resumed' : 'paused') . " recurring invoice $number"), $client_id, $recurring_invoice_id);

    if ($status && $row['recurring_invoice_next_date'] < date('Y-m-d')) {
        flashAlert("<strong>" . escapeHtml($number) . "</strong> resumed - its next date has passed, so move it on before it will run again", 'warning');
    } else {
        flashAlert("<strong>" . escapeHtml($number) . "</strong> " . ($status ? 'resumed' : 'paused'));
    }

    redirect();

}

/*
 * Recurring invoices ticked on the list (or one, from its Pause button):
 * pause - until a day, when the nightly run resumes it, or until resumed -
 * resume, change the next date, or change how often. Each is logged on the
 * recurring invoice. Only the ones the agent can reach are changed.
 */
if (isset($_POST['bulk_recurring_invoices'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $action = (string) ($_POST['bulk_action'] ?? '');
    if (!in_array($action, ['pause', 'resume', 'edit'], true)) {
        flashAlert('Pick what to do with them', 'error');
        redirect();
    }

    // What it changes to, checked once for them all
    $until = '';
    $next_date = '';
    $frequency = '';
    if ($action === 'pause') {
        $until = trim((string) ($_POST['paused_until'] ?? ''));
        if ($until !== '') {
            $until_date = DateTime::createFromFormat('!Y-m-d', $until);
            if (!$until_date || $until_date->format('Y-m-d') !== $until || $until <= date('Y-m-d')) {
                flashAlert('Pause until a day after today, or leave the day empty to pause until resumed', 'error');
                redirect();
            }
            if (!recurringPauseReady()) {
                $until = '';
            }
        }
    } elseif ($action === 'edit') {
        // The Edit window - each left empty stays as it is (functions/bulk_edit.php)
        $next_date = trim((string) ($_POST['next_date'] ?? ''));
        $next_date_check = $next_date !== '' ? DateTime::createFromFormat('!Y-m-d', $next_date) : null;
        if ($next_date !== '' && (!$next_date_check || $next_date_check->format('Y-m-d') !== $next_date)) {
            flashAlert('Pick the next date', 'error');
            redirect();
        }
        $frequency = bulkEditPicked('frequency') ? (string) $_POST['frequency'] : '';
        if ($frequency !== '' && !isset(recurringInvoiceFrequencies()[$frequency])) {
            flashAlert('Pick how often they run', 'error');
            redirect();
        }
        if ($next_date === '' && $frequency === '') {
            flashAlert('Nothing picked to change', 'warning');
            redirect();
        }
    }

    $done = [];
    $by = stripslashes($session_name);
    foreach (array_unique(array_filter(array_map('intval', (array) ($_POST['recurring_invoice_ids'] ?? [])))) as $recurring_invoice_id) {
        $row = billingRow('recurring', $recurring_invoice_id);
        if (!$row || !empty($row['recurring_invoice_archived_at'])) {
            continue;
        }
        $client_id = intval($row['client_id']);
        if (!hasClientAccess($client_id)) {
            continue;
        }
        $number = billingNumber('recurring', $row);
        $paused_until_sql = recurringPauseReady() ? ', recurring_invoice_paused_until = ' . ($until !== '' ? "'" . escapeSql($until) . "'" : 'NULL') : '';

        if ($action === 'pause') {
            mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_status = 0$paused_until_sql WHERE recurring_invoice_id = $recurring_invoice_id");
            $what = $until !== '' ? "paused until $until" : 'paused';
            billingLog('recurring', $recurring_invoice_id, 'Paused', ucfirst($what) . " by $by");
        } elseif ($action === 'resume') {
            if (intval($row['recurring_invoice_status']) === 1) {
                continue;
            }
            mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_status = 1$paused_until_sql WHERE recurring_invoice_id = $recurring_invoice_id");
            $what = 'resumed';
            billingLog('recurring', $recurring_invoice_id, 'Active', "Resumed by $by");
        } else {
            $whats = [];
            if ($next_date !== '' && $next_date !== $row['recurring_invoice_next_date']) {
                mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_next_date = '" . escapeSql($next_date) . "', recurring_invoice_anchor_day = DAY('" . escapeSql($next_date) . "') WHERE recurring_invoice_id = $recurring_invoice_id");
                $whats[] = "moved on to $next_date";
                billingLog('recurring', $recurring_invoice_id, 'Rescheduled', "Next date moved from {$row['recurring_invoice_next_date']} to $next_date by $by");
            }
            if ($frequency !== '' && $frequency !== $row['recurring_invoice_frequency']) {
                mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_frequency = '" . escapeSql($frequency) . "' WHERE recurring_invoice_id = $recurring_invoice_id");
                $whats[] = 'made ' . strtolower(recurringInvoiceFrequencies()[$frequency]);
                billingLog('recurring', $recurring_invoice_id, 'Edited', "Made " . strtolower(recurringInvoiceFrequencies()[$frequency]) . " (was " . strtolower(recurringInvoiceFrequencies()[$row['recurring_invoice_frequency']] ?? $row['recurring_invoice_frequency']) . ") by $by");
            }
            if (!$whats) {
                continue;
            }
            $what = implode(' and ', $whats);
        }
        logAudit('Recurring Invoice', 'Edit', escapeSql("$session_name $what recurring invoice $number"), $client_id, $recurring_invoice_id);
        $done[] = $number;
    }

    if (!$done) {
        flashAlert('Nothing to change - they are like that already');
        redirect();
    }
    $words = ['pause' => $until !== '' ? "paused until $until" : 'paused', 'resume' => 'resumed',
        'edit' => implode(', ', array_filter([$next_date !== '' ? "next run on $next_date" : '', $frequency !== '' ? 'billed ' . strtolower(recurringInvoiceFrequencies()[$frequency]) : '']))];
    flashAlert((count($done) === 1 ? '<strong>' . escapeHtml($done[0]) . '</strong>' : count($done) . ' recurring invoices') . ' ' . escapeHtml($words[$action]));

    redirect();

}

/*
 * Move a recurring invoice's next date on to the first one that hasn't
 * passed, skipping the runs it missed (nothing is billed for them).
 */
if (isset($_GET['recurring_invoice_catch_up'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_id = intval($_GET['recurring_invoice_catch_up']);
    $row = billingRow('recurring', $recurring_invoice_id);
    if (!$row) {
        flashAlert('That recurring invoice no longer exists', 'error');
        redirect();
    }
    $client_id = intval($row['client_id']);
    enforceClientAccess();

    $next = recurringInvoiceCatchUp($row);
    $number = billingNumber('recurring', $row);
    if ($next === $row['recurring_invoice_next_date']) {
        flashAlert("<strong>" . escapeHtml($number) . "</strong> is not behind");
        redirect();
    }
    mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_next_date = '" . escapeSql($next) . "' WHERE recurring_invoice_id = $recurring_invoice_id");
    billingLog('recurring', $recurring_invoice_id, 'Rescheduled', "Next date moved from {$row['recurring_invoice_next_date']} to $next by $session_name");
    logAudit('Recurring Invoice', 'Edit', escapeSql("$session_name moved recurring invoice $number on to " . formatDate($next)), $client_id, $recurring_invoice_id);

    flashAlert("<strong>" . escapeHtml($number) . "</strong> next runs on " . formatDate($next));

    redirect();

}

/*
 * Count a recurring invoice's seat lines again now, and take its taxes at
 * today's rates - what the nightly run does before it makes an invoice.
 */
if (isset($_GET['recurring_invoice_sync'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $recurring_invoice_id = intval($_GET['recurring_invoice_sync']);
    $row = billingRow('recurring', $recurring_invoice_id);
    if (!$row) {
        flashAlert('That recurring invoice no longer exists', 'error');
        redirect();
    }
    $client_id = intval($row['client_id']);
    enforceClientAccess();

    $changes = recurringInvoiceRefresh($recurring_invoice_id, stripslashes($session_name));
    $number = billingNumber('recurring', $row);
    if ($changes) {
        logAudit('Recurring Invoice', 'Edit', escapeSql("$session_name updated the seats on recurring invoice $number: " . implode('; ', $changes)), $client_id, $recurring_invoice_id);
        flashAlert('<strong>' . escapeHtml($number) . '</strong> seats updated - ' . escapeHtml(implode('; ', $changes)));
    } else {
        flashAlert('<strong>' . escapeHtml($number) . '</strong> already bills what the client has');
    }

    redirect();

}

/*
 * Unbilled Time, one client: bill the ticked tickets at the hours typed, and
 * the ticked expenses and trips at the prices typed, on a new draft or one
 * of the client's drafts.
 */
if (isset($_POST['unbilled_invoice'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $client_id = intval($_POST['client_id'] ?? 0);
    enforceClientAccess();

    // Each ticket's hours, and those after hours at its after-hours rate (billingTimeInvoice())
    $hours = [];
    $after_hours = [];
    foreach (array_unique(array_filter(array_map('intval', (array) ($_POST['ticket_ids'] ?? [])))) as $ticket_id) {
        $hours[$ticket_id] = $_POST['hours'][$ticket_id] ?? null;
        $after_hours[$ticket_id] = $_POST['after_hours'][$ticket_id] ?? null;
    }
    $prices = unbilledPostPrices();
    $trip_prices = unbilledPostTripPrices();
    $part_prices = unbilledPostPartPrices();
    $result = expenseBillWithTime($client_id, $hours, $prices, [
        'invoice_id' => intval($_POST['invoice_id'] ?? 0),
        'date' => (string) ($_POST['date'] ?? ''),
        'category_id' => intval($_POST['category'] ?? 0),
        'scope' => (string) ($_POST['scope'] ?? ''),
        'item_name' => (string) ($_POST['item_name'] ?? ''),
        'price' => (string) ($_POST['price'] ?? ''),
        'tax_id' => intval($_POST['tax_id'] ?? 0),
        'combine' => ($_POST['lines'] ?? '') === 'one',
        'after_hours' => $after_hours,
        'by' => stripslashes($session_name),
    ], $error, $trip_prices, $part_prices);
    if (!$result) {
        flashAlert(escapeHtml($error), 'error');
        redirect();
    }

    flashAlert(unbilledBothText($result, $session_company_currency), $result['error'] !== '' ? 'warning' : 'success');
    redirect("invoice.php?invoice_id={$result['invoice_id']}");

}

/*
 * Unbilled Time, every client: bill each ticked client's unbilled tickets at
 * the hours their time comes to, their expenses to bill at cost with the
 * markup, their trips to bill at the trip charge and rate and the parts used
 * on their tickets at their prices - on a new draft each, or each one's
 * newest draft when it has one. Expenses and trips only for agents who can
 * bill them; a part with no price yet waits, to be priced on the client's own.
 */
if (isset($_POST['unbilled_invoice_clients'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $use_draft = ($_POST['target'] ?? '') === 'draft';
    $with_expenses = lookupUserPermission('module_financial') >= 2;
    $by_client = intval($config_module_enable_ticketing) === 1 ? billingUnbilledByClient() : [];
    $by_client = $with_expenses ? tripUnbilledMerge(expenseUnbilledMerge($by_client)) : $by_client;
    $by_client = intval($config_module_enable_ticketing) === 1 && ticketPartsReady() ? ticketPartsUnbilledMerge($by_client) : $by_client;
    $made = [];
    $failed = [];
    $unpriced = 0;
    foreach (array_unique(array_map('intval', (array) ($_POST['client_ids'] ?? []))) as $bill_client_id) {
        if (!isset($by_client[$bill_client_id]) || !hasClientAccess($bill_client_id)) {
            continue;
        }
        $c = $by_client[$bill_client_id];
        $priced_parts = array_filter($c['parts'] ?? [], function ($part) {
            return $part['ticket_part_price'] !== null;
        });
        $unpriced += count($c['parts'] ?? []) - count($priced_parts);
        $result = expenseBillWithTime($bill_client_id, array_fill_keys(array_keys($c['tickets']), null), array_fill_keys(array_keys($c['expenses'] ?? []), null), [
            'invoice_id' => $use_draft && $c['drafts'] ? intval(array_key_first($c['drafts'])) : 0,
            'date' => (string) ($_POST['date'] ?? ''),
            'category_id' => intval($_POST['category'] ?? 0),
            'scope' => (string) ($_POST['scope'] ?? ''),
            'item_name' => (string) ($_POST['item_name'] ?? ''),
            'tax_id' => intval($_POST['tax_id'] ?? 0),
            'combine' => ($_POST['lines'] ?? '') === 'one',
            'by' => stripslashes($session_name),
        ], $error, array_fill_keys(array_keys($c['trips'] ?? []), null), array_fill_keys(array_keys($priced_parts), null));
        if ($result) {
            $made[] = $result;
            if ($result['error'] !== '') {
                $failed[] = $c['client_name'] . ': ' . $result['error'];
            }
        } else {
            $failed[] = $c['client_name'] . ': ' . $error;
        }
    }

    if (!$made) {
        flashAlert($failed ? escapeHtml(implode(' ', $failed)) : 'Nothing billed - tick at least one client', 'error');
        redirect('unbilled_time.php');
    }

    $tickets = array_sum(array_map(function ($r) { return $r['time'] ? count($r['time']['tickets']) : 0; }, $made));
    $hours = array_sum(array_map(function ($r) { return $r['time'] ? $r['time']['hours'] : 0; }, $made));
    $expenses = array_sum(array_map(function ($r) { return $r['expenses'] ? $r['expenses']['expenses'] : 0; }, $made));
    $trips = array_sum(array_map(function ($r) { return !empty($r['trips']) ? $r['trips']['trips'] : 0; }, $made));
    $billed_parts = array_sum(array_map(function ($r) { return !empty($r['parts']) ? $r['parts']['parts'] : 0; }, $made));
    $numbers = array_column($made, 'number');
    $what = [];
    if ($tickets) {
        $what[] = $tickets . ' ticket' . ($tickets === 1 ? '' : 's') . ', ' . billingQuantity($hours) . ' h';
    }
    if ($expenses) {
        $what[] = $expenses . ' expense' . ($expenses === 1 ? '' : 's');
    }
    if ($trips) {
        $what[] = $trips . ' trip' . ($trips === 1 ? '' : 's');
    }
    if ($billed_parts) {
        $what[] = $billed_parts . ' part' . ($billed_parts === 1 ? '' : 's');
    }
    flashAlert('<strong>' . count($made) . ' invoice' . (count($made) === 1 ? '' : 's') . '</strong> ' . (array_filter(array_column($made, 'new')) ? 'made or added to' : 'added to') . ' - '
        . (count($what) > 1 ? implode(', ', array_slice($what, 0, -1)) . ' and ' . end($what) : implode('', $what)) . ': ' . escapeHtml(implode(', ', array_slice($numbers, 0, 12)) . (count($numbers) > 12 ? ' and more' : ''))
        . ($unpriced ? '. ' . $unpriced . ' part' . ($unpriced === 1 ? ' has' : 's have') . ' no price yet, so ' . ($unpriced === 1 ? 'it waits' : 'they wait') . ' - price ' . ($unpriced === 1 ? 'it' : 'them') . ' on the client\'s Unbilled Time' : '')
        . ($failed ? '. Not billed: ' . escapeHtml(implode(' ', $failed)) : ''), $failed || $unpriced ? 'warning' : 'success');
    redirect('invoices.php?status=Draft');

}

/* Unbilled Time: the ticked tickets, expenses, trips and parts aren't billable after all - written off. */
if (isset($_POST['unbilled_write_off'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $client_id = intval($_POST['client_id'] ?? 0);
    enforceClientAccess();

    $done = billingTimeWriteOff($client_id, array_filter(array_map('intval', (array) ($_POST['ticket_ids'] ?? []))), stripslashes($session_name));
    $expense_ids = array_keys(unbilledPostPrices());
    $done_expenses = $expense_ids ? expenseWriteOff($client_id, $expense_ids, stripslashes($session_name)) : [];
    $trip_ids = array_keys(unbilledPostTripPrices());
    $done_trips = $trip_ids ? tripWriteOff($client_id, $trip_ids, stripslashes($session_name)) : [];
    $part_ids = array_keys(unbilledPostPartPrices());
    $done_parts = $part_ids ? ticketPartWriteOff($client_id, $part_ids, stripslashes($session_name)) : [];
    if (!$done && !$done_expenses && !$done_trips && !$done_parts) {
        flashAlert('Nothing changed - tick the tickets, expenses, trips or parts that are not billable', 'error');
        redirect();
    }
    if ($done) {
        logAudit('Ticket', 'Edit', escapeSql("$session_name marked " . (count($done) === 1 ? 'ticket ' : count($done) . ' tickets ') . implode(', ', array_slice($done, 0, 20)) . ' not billable'), $client_id);
    }

    $what = [];
    if ($done) {
        $what[] = count($done) === 1 ? '<strong>' . escapeHtml($done[0]) . '</strong>' : '<strong>' . count($done) . ' tickets</strong>';
    }
    if ($done_expenses) {
        $what[] = count($done_expenses) === 1 ? 'the expense <strong>' . escapeHtml($done_expenses[0]) . '</strong>' : '<strong>' . count($done_expenses) . ' expenses</strong>';
    }
    if ($done_trips) {
        $what[] = count($done_trips) === 1 ? 'the trip <strong>' . escapeHtml($done_trips[0]) . '</strong>' : '<strong>' . count($done_trips) . ' trips</strong>';
    }
    if ($done_parts) {
        $what[] = count($done_parts) === 1 ? 'the part <strong>' . escapeHtml($done_parts[0]) . '</strong>' : '<strong>' . count($done_parts) . ' parts</strong>';
    }
    flashAlert(ucfirst(implode(' and ', $what)) . (count($done) + count($done_expenses) + count($done_trips) + count($done_parts) === 1 ? ' is' : ' are') . ' not billable now');
    redirect();

}
