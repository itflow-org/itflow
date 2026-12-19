<?php

/*
 * Bulk - the category, account, payment method and client of the ticked
 * Income rows, with income_ids[] as payment-12 / revenue-7. Each field left
 * on "No change" stays as it is (functions/bulk_edit.php). A payment's
 * category is its invoice's, so the invoice takes it; its client is the
 * invoice's, so the client changes only the other income. Changing a payment
 * takes the invoice's own rights. Posts bulk_edit_income with the fields
 * picked and income_ids[].
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_financial', 2);

$ids = incomeBulkIds($_GET['income_ids'] ?? []);
$payments = count($ids['payment']);
$others = count($ids['revenue']);
$count = $payments + $others;
if (!$count) {
    echo json_encode(['error' => 'Tick the payments to change first.']);
    exit;
}
$can_payments = incomeCanEditPayments();
// A payment's category is its invoice's - setting it changes the invoice
$can_payment_category = $can_payments && lookupUserPermission('module_sales') >= 2;

// What the ticked rows are, in words - and what of it each field leaves alone
$ticked = implode(' and ', array_filter([
    $payments ? $payments . ' invoice payment' . ($payments === 1 ? '' : 's') : '',
    $others ? $others . ' other payment' . ($others === 1 ? '' : 's') : '',
]));
$stay = ' - the ' . ($payments === 1 ? 'payment stays' : "$payments payments stay") . ' as ' . ($payments === 1 ? 'it is' : 'they are') . '.';
$notes = ['category' => [], 'account' => ['The currency stays as it was entered.'], 'method' => [], 'client' => []];
if ($payments) {
    if (!$can_payments) {
        $notes['account'][] = $notes['method'][] = 'Changing a payment takes write access to Financial' . $stay;
    }
    $notes['category'][] = $can_payment_category
        ? "A payment's category is its invoice's - the invoice" . ($payments === 1 ? '' : 's') . ' behind the ' . ($payments === 1 ? 'payment takes' : 'payments take') . ' it, and with it every payment on ' . ($payments === 1 ? 'it' : 'them') . '.'
        : "A payment's category is its invoice's, and changing the invoice takes write access to Sales" . $stay;
    $notes['client'][] = "A payment's client is its invoice's" . $stay;
}

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($ticked) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach (['payment', 'revenue'] as $type) {
        foreach ($ids[$type] as $id) { ?>
            <input type="hidden" name="income_ids[]" value="<?= "$type-$id" ?>">
        <?php }
    } ?>
    <div class="modal-body">

        <div class="mb-3">
            <label class="form-label">Category</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                <select class="form-select select2" name="category">
                    <?= bulkEditNoChangeOption() ?>
                    <?= categoryOptionsHtml('Income', null, ['exclude' => ['Account Transfer']]) ?>
                </select>
                <?= categoryAddButtonHtml('Income') ?>
            </div>
            <?php foreach ($notes['category'] as $note) { ?>
                <div class="form-text"><?= escapeHtml($note) ?></div>
            <?php } ?>
        </div>

        <?php if (moduleOn('bookkeeping')) { // Bookkeeping off (Admin > Settings > Modules) - no accounts ?>
            <div class="mb-3">
                <label class="form-label">Account</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-piggy-bank"></i></span>
                    <select class="form-select select2" name="account">
                        <?= bulkEditNoChangeOption() ?>
                        <?php foreach (paymentAccounts() as $option_id => $account) { ?>
                            <option value="<?= $option_id ?>"><?= escapeHtml($account['account_name']) ?><?= $account['account_currency_code'] ? ' (' . escapeHtml($account['account_currency_code']) . ')' : '' ?></option>
                        <?php } ?>
                    </select>
                </div>
                <?php foreach ($notes['account'] as $note) { ?>
                    <div class="form-text"><?= escapeHtml($note) ?></div>
                <?php } ?>
            </div>
        <?php } ?>

        <div class="mb-3">
            <label class="form-label">Payment method</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-credit-card"></i></span>
                <select class="form-select select2" name="method">
                    <?= bulkEditNoChangeOption() ?>
                    <?php foreach (paymentMethods('in') as $method) { ?>
                        <option><?= escapeHtml($method) ?></option>
                    <?php } ?>
                </select>
            </div>
            <?php foreach ($notes['method'] as $note) { ?>
                <div class="form-text"><?= escapeHtml($note) ?></div>
            <?php } ?>
        </div>

        <div class="mb-0">
            <label class="form-label">Client</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                <select class="form-select select2" name="client">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="0" data-icon="fas fa-times">- Not from a client -</option>
                    <?php
                    $sql = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients WHERE client_archived_at IS NULL" . clientNotLeadSql() . clientNotOwnSql() . clientScopeSql('clients.client_id') . " ORDER BY client_name ASC");
                    while ($row = mysqli_fetch_assoc($sql)) { ?>
                        <option value="<?= intval($row['client_id']) ?>"<?= selectOptionClient($row['client_id'], $row['client_name'], $row['client_abbreviation'] ?? '') ?>><?= escapeHtml($row['client_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
            <?php foreach ($notes['client'] as $note) { ?>
                <div class="form-text"><?= escapeHtml($note) ?></div>
            <?php } ?>
        </div>

    </div>
    <div class="modal-footer">
        <button type="submit" name="bulk_edit_income" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
