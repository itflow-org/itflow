<?php

/*
 * ITFlow - importing a bank or card statement: the money out as expenses, the
 * money in as income (agent/statement_import.php; functions/expense_import.php
 * reads the file and does the money out, functions/income_import.php the money in).
 *
 * Upload reads the CSV into the session with a first guess at its columns -
 * or the columns the account's last statement used, going straight to the
 * review. Columns sets them; Import brings in one tab's ticked lines, sent
 * from the review as one JSON field (picks) so a long statement stays under
 * PHP's max_input_vars. The statement stays for the other tab while it has
 * lines left to bring in.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

// Bookkeeping switched off (Admin > Settings > Modules) - none of these until it's back on
if (!moduleOn('bookkeeping') && (array_intersect(['statement_import_upload', 'statement_import_columns', 'statement_import_save'], array_keys($_POST))
    || array_intersect(['statement_import_discard', 'expense_import_rule_delete', 'income_import_rule_delete'], array_keys($_GET)))) {
    flashAlert(moduleOffText('bookkeeping'), 'error');
    redirect();
}

if (isset($_POST['statement_import_upload'])) {

    validateCSRFToken();

    enforceUserPermission('module_financial', 2);

    $account_id = intval($_POST['account'] ?? 0);
    $accounts = paymentAccounts();
    if (!isset($accounts[$account_id])) {
        flashAlert('Pick the account the statement is for', 'error');
        redirect('statement_import.php');
    }
    $method_out = trim((string) ($_POST['method_out'] ?? ''));
    if ($method_out !== '' && !in_array($method_out, paymentMethods('out'), true)) {
        $method_out = '';
    }
    $method_in = trim((string) ($_POST['method_in'] ?? ''));
    if ($method_in !== '' && !in_array($method_in, paymentMethods('in'), true)) {
        $method_in = '';
    }
    $file = $_FILES['file'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        flashAlert(($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'That file is too big - export a month or two at a time' : 'Choose the statement file', 'error');
        redirect('statement_import.php');
    }
    if (!in_array(strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)), ['csv', 'txt', 'tsv'], true)) {
        flashAlert('Export the statement as a CSV file - that is a ' . escapeHtml(strtoupper(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) ?: 'different') . ' file', 'error');
        redirect('statement_import.php');
    }
    $read = expenseImportRead($file['tmp_name'], $error);
    if (!$read) {
        flashAlert(escapeHtml($error), 'error');
        redirect('statement_import.php');
    }

    // The columns the account's last statement used, if it looks the same
    $map = expenseImportSavedMap($account_id, $read['header']);
    $_SESSION['statement_import'] = [
        'account_id' => $account_id,
        'method_out' => $method_out,
        'method_in' => $method_in,
        'file_name' => mb_substr(basename((string) $file['name']), 0, 120),
        'header' => $read['header'],
        'rows' => $read['rows'],
        'map' => $map,
        'guess' => $map ?: expenseImportGuess($read['header'], $read['rows']),
        'remembered' => $map !== null,
        'saved' => [],
    ];

    redirect('statement_import.php?step=' . ($map ? 'review' : 'columns'));

}

if (isset($_POST['statement_import_columns'])) {

    validateCSRFToken();

    enforceUserPermission('module_financial', 2);

    $import = $_SESSION['statement_import'] ?? null;
    if (!$import) {
        flashAlert('Upload the statement again - the one you started is gone', 'error');
        redirect('statement_import.php');
    }
    $map = expenseImportMapClean($_POST, count($import['header']));
    if (!$map) {
        flashAlert('Pick the columns with the date, the description and the amount', 'error');
        redirect('statement_import.php?step=columns');
    }
    if (!array_filter(expenseImportLines($import['rows'], $map), function ($line) { return $line['problem'] === ''; })) {
        $_SESSION['statement_import']['guess'] = $map;
        flashAlert("None of the lines read with those columns - check the date format and the amount", 'error');
        redirect('statement_import.php?step=columns');
    }

    $_SESSION['statement_import']['map'] = $map;
    $_SESSION['statement_import']['guess'] = $map;
    $_SESSION['statement_import']['remembered'] = false;
    expenseImportSaveMap($import['account_id'], $import['header'], $map);

    redirect('statement_import.php?step=review');

}

if (isset($_POST['statement_import_save'])) {

    validateCSRFToken();

    enforceUserPermission('module_financial', 2);

    $import = $_SESSION['statement_import'] ?? null;
    if (!$import || !$import['map']) {
        flashAlert('Upload the statement again - the one you started is gone', 'error');
        redirect('statement_import.php');
    }
    $side = $_POST['statement_import_save'] === 'in' ? 'in' : 'out';
    $import_out = $import + ['method' => (string) ($import['method_out'] ?? '')];
    $import_in = $import + ['method' => (string) ($import['method_in'] ?? '')];
    $account_name = (string) getFieldById('accounts', intval($import['account_id']), 'account_name');
    $currency = (string) getFieldById('accounts', intval($import['account_id']), 'account_currency_code') ?: $session_company_currency;
    $picks_in = (array) json_decode((string) ($_POST['picks'] ?? ''), true);

    if ($side === 'out') {

        $picks = [];
        foreach ($picks_in as $pick) {
            if (is_array($pick) && isset($pick['n'])) {
                $picks[intval($pick['n'])] = [
                    'take' => !empty($pick['take']),
                    'vendor' => (string) ($pick['vendor'] ?? ''),
                    'new_vendor' => (string) ($pick['new_vendor'] ?? ''),
                    'category' => intval($pick['category'] ?? 0),
                    'client' => intval($pick['client'] ?? 0),
                    'billable' => !empty($pick['billable']),
                ];
            }
        }
        $result = expenseImportSave($import_out, $picks, $error);
        if (!$result) {
            flashAlert(escapeHtml($error), 'error');
            redirect('statement_import.php?step=review&side=out');
        }
        $count = $result['imported'];
        logAudit("Expense", "Import", "$session_name imported " . $result['imported'] . " expense" . ($result['imported'] === 1 ? '' : 's') . " from " . escapeSql($import['file_name'] . " for $account_name")
            . ($result['vendors'] ? ", adding " . $result['vendors'] . " vendor" . ($result['vendors'] === 1 ? '' : 's') : ''));

        $notes = [];
        if ($result['vendors']) {
            $notes[] = $result['vendors'] . ' new vendor' . ($result['vendors'] === 1 ? '' : 's');
        }
        if ($result['linked']) {
            $notes[] = $result['linked'] . ' matched to ' . ($result['linked'] === 1 ? 'an expense' : 'expenses') . ' entered already';
        }
        if ($result['skipped']) {
            $notes[] = $result['skipped'] . ' imported before';
        }
        $message = '<strong>' . $result['imported'] . ' expense' . ($result['imported'] === 1 ? '' : 's') . '</strong> imported - ' . escapeHtml(billingMoney($result['total'], $currency))
            . ($notes ? ' &middot; ' . escapeHtml(implode(', ', $notes)) : '');
        $list = 'expenses.php';

    } else {

        $picks = [];
        foreach ($picks_in as $pick) {
            if (is_array($pick) && isset($pick['n'])) {
                $picks[intval($pick['n'])] = [
                    'take' => !empty($pick['take']),
                    'action' => (string) ($pick['action'] ?? ''),
                    'client' => intval($pick['client'] ?? 0),
                    'invoices' => array_map('intval', (array) ($pick['invoices'] ?? [])),
                    'category' => intval($pick['category'] ?? 0),
                    'account' => intval($pick['account'] ?? 0),
                ];
            }
        }
        $result = incomeImportSave($import_in, $picks, ['receipts' => !empty($_POST['receipts'])], $error);
        if (!$result) {
            flashAlert(escapeHtml($error), 'error');
            redirect('statement_import.php?step=review&side=in');
        }
        $count = $result['payments'] + $result['income'] + $result['transfers'];
        logAudit("Payment", "Import", "$session_name imported deposits from " . escapeSql($import['file_name'] . " for $account_name") . ": " . $result['payments'] . " payment(s), "
            . $result['income'] . " other payment(s), " . $result['transfers'] . " transfer(s)");

        $parts = [];
        if ($result['payments']) {
            $parts[] = '<strong>' . escapeHtml(billingMoney($result['paid'], $currency)) . '</strong> paid on ' . ($result['invoices_paid'] + $result['invoices_part']) . ' invoice' . (($result['invoices_paid'] + $result['invoices_part']) === 1 ? '' : 's')
                . ($result['invoices_part'] ? ' (' . $result['invoices_part'] . ' part paid)' : '');
        }
        if ($result['income']) {
            $parts[] = '<strong>' . escapeHtml(billingMoney($result['income_total'], $currency)) . '</strong> other payments';
        }
        if ($result['transfers']) {
            $parts[] = $result['transfers'] . ' transfer' . ($result['transfers'] === 1 ? '' : 's') . ' in';
        }
        $notes = [];
        if ($result['receipts']) {
            $notes[] = $result['receipts'] . ' receipt' . ($result['receipts'] === 1 ? '' : 's') . ' emailed';
        }
        if ($result['linked']) {
            $notes[] = $result['linked'] . ' matched to what was entered already';
        }
        if ($result['skipped']) {
            $notes[] = $result['skipped'] . ' imported before';
        }
        $message = ($count ? implode(', ', $parts) . ' brought in' : 'Nothing brought in') . ($notes ? ' &middot; ' . escapeHtml(implode(', ', $notes)) : '');
        $list = 'payments.php';

    }

    // The other tab next, while it has lines to bring in
    $_SESSION['statement_import']['saved'][$side] = true;
    $other = $side === 'out' ? 'in' : 'out';
    if (empty($import['saved'][$other])) {
        if ($other === 'in') {
            $left = count(array_filter(incomeImportReview($import_in), function ($line) { return $line['state'] === 'new'; }));
        } else {
            $left = count(array_filter(expenseImportReview($import_out), function ($line) { return $line['problem'] === '' && !$line['imported'] && !$line['entered'] && $line['amount'] > 0; }));
        }
        if ($left) {
            flashAlert($message . ' &middot; now the money ' . $other);
            redirect("statement_import.php?step=review&side=$other");
        }
    }
    unset($_SESSION['statement_import']);
    flashAlert($message);

    if (!$count) {
        redirect($list);
    }
    redirect($list . '?' . http_build_query(['account' => intval($import['account_id']), 'canned_date' => 'custom', 'dtf' => $result['from'], 'dtt' => $result['to']]));

}

/* Start over - the statement in progress is dropped. What was imported from it stays. */
if (isset($_GET['statement_import_discard'])) {

    validateCSRFToken();

    unset($_SESSION['statement_import']);

    redirect('statement_import.php');

}

/* Forget what a merchant was matched to. */
if (isset($_GET['expense_import_rule_delete'])) {

    validateCSRFToken();

    enforceUserPermission('module_financial', 2);

    $rule_id = intval($_GET['expense_import_rule_delete']);
    $match = getFieldById('expense_import_rules', $rule_id, 'import_rule_match');
    mysqli_query($mysqli, "DELETE FROM expense_import_rules WHERE import_rule_id = $rule_id");
    if ($match !== null) {
        logAudit("Expense", "Import Rule Delete", "$session_name removed the statement match for " . escapeSql($match));
    }

    flashAlert($match !== null ? 'Forgotten - <strong>' . escapeHtml($match) . '</strong> will be matched afresh next time' : 'That match was already gone', $match !== null ? 'success' : 'error');

    redirect();

}

/* Forget what a payer was matched to. */
if (isset($_GET['income_import_rule_delete'])) {

    validateCSRFToken();

    enforceUserPermission('module_financial', 2);

    $rule_id = intval($_GET['income_import_rule_delete']);
    $match = getFieldById('income_import_rules', $rule_id, 'import_rule_match');
    mysqli_query($mysqli, "DELETE FROM income_import_rules WHERE import_rule_id = $rule_id");
    if ($match !== null) {
        logAudit("Payment", "Import Rule Delete", "$session_name removed the deposit match for " . escapeSql($match));
    }

    flashAlert($match !== null ? 'Forgotten - <strong>' . escapeHtml($match) . '</strong> will be matched afresh next time' : 'That match was already gone', $match !== null ? 'success' : 'error');

    redirect();

}
