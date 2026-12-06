<?php

/*
 * Import Statement - bring a bank or card statement in: the money out as
 * expenses, the money in as income.
 *
 * 1. Upload: the account it is for, how its charges were paid and how its
 *    deposits usually are, and the CSV the bank or card exports.
 * 2. Columns: which column is the date, the description, the amount (or
 *    money out and money in), a reference, the date format, and which way
 *    round the amounts are (agent/includes/statement_columns.php). Guessed,
 *    and remembered on the account - the next statement with the same
 *    columns goes straight to the review.
 * 3. Review, in two tabs: Money out (agent/includes/statement_review_out.php),
 *    each charge as an expense, and Money in (statement_review_in.php), each
 *    deposit as a payment on invoices, other income or a transfer. Each tab
 *    imports its own ticked lines; the statement stays for the other tab
 *    while it has lines left to bring in.
 *
 * functions/expense_import.php reads the file and matches the money out,
 * functions/income_import.php the money in; the handlers are in
 * agent/post/statement_import.php.
 */

require_once "includes/inc_all.php";

enforceUserPermission('module_financial', 2);
if (!moduleOn('bookkeeping')) {
    flashAlert(moduleOffText('bookkeeping'), 'error');
    redirect('/agent/expenses.php');
}

$import = $_SESSION['statement_import'] ?? null;
$step = (string) ($_GET['step'] ?? '');
if (!$import || !in_array($step, ['columns', 'review'], true)) {
    $step = 'upload';
} elseif ($step === 'review' && empty($import['map'])) {
    $step = 'columns';
}
$accounts = paymentAccounts();
$csrf = $_SESSION['csrf_token'];
$account = $import ? ($accounts[intval($import['account_id'])] ?? null) : null;
$currency = $account ? (string) ($account['account_currency_code'] ?: $session_company_currency) : (string) $session_company_currency;
$money = function ($amount, $code = null) use ($currency) {
    return escapeHtml(billingMoney($amount, $code ?? $currency));
};

$steps = ['upload' => 'Statement', 'columns' => 'Columns', 'review' => 'Review'];

?>

<ol class="breadcrumb d-print-none">
    <li class="breadcrumb-item"><a href="accounts.php">Accounts</a></li>
    <li class="breadcrumb-item active">Import Statement</li>
</ol>

<!-- Where it is up to -->
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <?php $i = 0; foreach ($steps as $key => $label) { $i++;
        $done = array_search($key, array_keys($steps)) < array_search($step, array_keys($steps)); ?>
        <?php if ($i > 1) { ?><i class="fas fa-chevron-right text-body-tertiary small"></i><?php } ?>
        <span class="badge rounded-pill fs-6 fw-normal <?= $key === $step ? 'text-bg-primary' : ($done ? 'bg-success-subtle text-success-emphasis' : 'bg-body-secondary text-body-secondary') ?>">
            <?= $done ? '<i class="fas fa-check me-1"></i>' : $i . '. ' ?><?= $label ?>
        </span>
    <?php } ?>
    <?php if ($import) { ?>
        <span class="ms-auto small text-body-secondary text-truncate">
            <i class="fas fa-file-csv me-1"></i><?= escapeHtml($import['file_name']) ?> &middot; <?= escapeHtml($account['account_name'] ?? 'an account since deleted') ?>
            <a class="ms-2 confirm-link" href="post.php?statement_import_discard&amp;csrf_token=<?= $csrf ?>" data-confirm-text="The statement you started is dropped - what you imported from it already stays.">Start over</a>
        </span>
    <?php } ?>
</div>

<?php if ($step === 'upload') {
    $methods_out = paymentMethods('out');
    $methods_in = paymentMethods('in');
    $merchants_remembered = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM expense_import_rules"))[0]);
    $payers_remembered = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM income_import_rules"))[0]);
    ?>

    <?php if ($import) { ?>
        <div class="alert alert-info d-flex flex-wrap align-items-center gap-2">
            <i class="fas fa-file-csv"></i>
            <span class="me-auto"><?= escapeHtml($import['file_name']) ?> is part way through.</span>
            <a class="btn btn-sm btn-primary" href="statement_import.php?step=<?= $import['map'] ? 'review' : 'columns' ?>">Carry on with It</a>
        </div>
    <?php } ?>

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header bg-dark py-2">
                    <h3 class="card-title mt-2"><i class="fas fa-fw fa-file-import me-2"></i>Import Statement</h3>
                </div>
                <form action="post.php" method="post" enctype="multipart/form-data" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label">It is the statement of <strong class="text-danger">*</strong></label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-piggy-bank"></i></span>
                                    <select class="form-select select2" name="account" required>
                                        <option value="">- Select an account -</option>
                                        <?php foreach ($accounts as $account_id => $row) { ?>
                                            <option value="<?= $account_id ?>" <?= $account_id === intval($config_default_expense_account) ? 'selected' : '' ?> data-icon="fas fa-piggy-bank"
                                                data-description="<?= escapeHtml(billingMoney($row['balance'], $row['account_currency_code'])) ?>"><?= escapeHtml($row['account_name']) ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Charges paid by</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-credit-card"></i></span>
                                    <select class="form-select select2" name="method_out">
                                        <option value="">- Select a payment method -</option>
                                        <?php foreach ($methods_out as $method) { ?>
                                            <option value="<?= escapeHtml($method) ?>" <?= $method === (string) $config_default_expense_payment_method ? 'selected' : '' ?>><?= escapeHtml($method) ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Deposits usually paid by</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-hand-holding-usd"></i></span>
                                    <select class="form-select select2" name="method_in">
                                        <option value="">- Select a payment method -</option>
                                        <?php foreach ($methods_in as $method) { ?>
                                            <option value="<?= escapeHtml($method) ?>" <?= $method === (string) $config_default_payment_method ? 'selected' : '' ?>><?= escapeHtml($method) ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                                <div class="form-text">When a deposit doesn't say - ACH, a check or a wire is read from its text.</div>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Statement <strong class="text-danger">*</strong></label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-file-csv"></i></span>
                                    <input type="file" class="form-control" name="file" accept=".csv,.txt,.tsv,text/csv" required>
                                </div>
                                <div class="form-text">The CSV your bank or card's website exports - often under Download, Export or Activity. Up to <?= EXPENSE_IMPORT_MAX_LINES ?> lines.</div>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer">
                        <button type="submit" name="statement_import_upload" class="btn btn-primary fw-bold"><i class="fas fa-upload me-2"></i>Read Statement</button>
                        <a class="btn btn-light ms-1" href="accounts.php"><i class="fas fa-times me-2"></i>Cancel</a>
                    </div>
                </form>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card">
                <div class="card-body small">
                    <h3 class="h6 fw-semibold"><i class="fas fa-fw fa-info-circle text-secondary me-1"></i>How it goes</h3>
                    <ul class="ps-3 mb-3">
                        <li>The columns are worked out for you - check them once, and the next statement from the same account goes straight to the review.</li>
                        <li><strong>Money out</strong> comes in as expenses. Each charge is matched to a vendor: what you picked for that merchant last time, or one of your vendors whose name is in it. A new vendor can be made from the line's text.</li>
                        <li><strong>Money in</strong> comes in as income. Each deposit is matched to what it pays: an invoice number in its text, the client it came from last time or whose name is in it, or the only invoice owing that much. Payouts from the payment provider and transfers from your other accounts come in as transfers.</li>
                        <li>Lines brought in before, and ones that look entered by hand already - the same amount within <?= EXPENSE_IMPORT_DUPLICATE_DAYS ?> days - are left out unless you tick them.</li>
                        <li>Nothing is imported until you press Import on a tab.</li>
                    </ul>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="text-body-secondary"><i class="fas fa-magic me-1"></i><?= $merchants_remembered ?> merchant<?= $merchants_remembered === 1 ? '' : 's' ?> remembered</span>
                        <?php if ($merchants_remembered) { ?>
                            <a href="#" class="ajax-modal" data-modal-size="lg" data-modal-url="modals/expense/expense_import_rules.php">See them</a>
                        <?php } ?>
                        <span class="text-body-secondary ms-2"><i class="fas fa-magic me-1"></i><?= $payers_remembered ?> payer<?= $payers_remembered === 1 ? '' : 's' ?> remembered</span>
                        <?php if ($payers_remembered) { ?>
                            <a href="#" class="ajax-modal" data-modal-size="lg" data-modal-url="modals/income/income_import_rules.php">See them</a>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

<?php } elseif ($step === 'columns') {
    require __DIR__ . '/includes/statement_columns.php';
    ?>

<?php } else {
    // The review - a tab for each side, each with what it still has to bring in
    $import_out = $import + ['method' => (string) ($import['method_out'] ?? '')];
    $import_in = $import + ['method' => (string) ($import['method_in'] ?? '')];
    $lines_out = expenseImportReview($import_out);
    $lines_in = incomeImportReview($import_in, $charges);
    $new_out = count(array_filter($lines_out, function ($line) { return $line['problem'] === '' && !$line['imported'] && !$line['entered'] && $line['amount'] > 0; }));
    $new_in = count(array_filter($lines_in, function ($line) { return $line['state'] === 'new'; }));
    $side = (string) ($_GET['side'] ?? '');
    if (!in_array($side, ['out', 'in'], true)) {
        $side = !$new_out && $new_in ? 'in' : 'out';
    }
    $tab_url = function ($to) {
        return 'statement_import.php?step=review&side=' . $to;
    };
    $tab_title = function ($n, $saved) {
        return $n ? "$n to bring in" : ($saved ? 'Imported' : 'Nothing new');
    };
    echo pageTabsHtml([
        ['url' => $tab_url('out'), 'icon' => 'fa-arrow-up', 'label' => 'Money out', 'active' => $side === 'out', 'count' => $new_out, 'tone' => 'text-bg-secondary', 'title' => $tab_title($new_out, !empty($import['saved']['out']))],
        ['url' => $tab_url('in'), 'icon' => 'fa-arrow-down', 'label' => 'Money in', 'active' => $side === 'in', 'count' => $new_in, 'tone' => 'text-bg-secondary', 'title' => $tab_title($new_in, !empty($import['saved']['in']))],
    ]);

    if ($side === 'out') {
        $import = $import_out;
        $lines = $lines_out;
        require __DIR__ . '/includes/statement_review_out.php';
    } else {
        $import = $import_in;
        $lines = $lines_in;
        $can_pay = incomeImportCanPay();
        require __DIR__ . '/includes/statement_review_in.php';
    }
} ?>

<?php require_once "../includes/footer.php";
