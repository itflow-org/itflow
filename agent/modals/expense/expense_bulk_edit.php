<?php

/*
 * Bulk - the category, account, payment method, client and billable (bill
 * them on to their clients, with a markup, or not) of the ticked expenses.
 * Each field left on "No change" stays as it is (functions/bulk_edit.php).
 * Posts bulk_edit_expenses with the fields picked and expense_ids[].
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_financial', 2);

$expense_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['expense_ids'] ?? [])))));
$count = count($expense_ids);
if (!$count) {
    echo json_encode(['error' => 'Tick the expenses to change first.']);
    exit;
}

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= $count ?> expense<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($expense_ids as $expense_id) { ?>
        <input type="hidden" name="expense_ids[]" value="<?= $expense_id ?>">
    <?php } ?>
    <div class="modal-body">

        <div class="mb-3">
            <label class="form-label">Category</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                <select class="form-select select2" name="category">
                    <?= bulkEditNoChangeOption() ?>
                    <?= categoryOptionsHtml('Expense') ?>
                </select>
                <?= categoryAddButtonHtml('Expense') ?>
            </div>
        </div>

        <?php if (moduleOn('bookkeeping')) { // Bookkeeping off (Admin > Settings > Modules) - no accounts ?>
            <div class="mb-3">
                <label class="form-label">Account</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-piggy-bank"></i></span>
                    <select class="form-select select2" name="account">
                        <?= bulkEditNoChangeOption() ?>
                        <?php foreach (paymentAccounts() as $account_id => $account) { ?>
                            <option value="<?= $account_id ?>" data-icon="fas fa-piggy-bank" data-description="<?= escapeHtml(billingMoney($account['balance'], $account['account_currency_code'])) ?>"><?= escapeHtml($account['account_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
        <?php } ?>

        <div class="mb-3">
            <label class="form-label">Payment method</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-credit-card"></i></span>
                <select class="form-select select2" name="method">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="<?= BULK_EDIT_NONE ?>" data-icon="fas fa-times">- None -</option>
                    <?php foreach (paymentMethods('out') as $method) { ?>
                        <option value="<?= escapeHtml($method) ?>"><?= escapeHtml($method) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Client</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                <select class="form-select select2" name="client">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="0" data-icon="fas fa-times">- Not for a client -</option>
                    <?php
                    $sql = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients WHERE client_archived_at IS NULL" . clientNotLeadSql() . clientNotOwnSql() . clientScopeSql('clients.client_id') . " ORDER BY client_name ASC");
                    while ($row = mysqli_fetch_assoc($sql)) { ?>
                        <option value="<?= intval($row['client_id']) ?>"<?= selectOptionClient($row['client_id'], $row['client_name'], $row['client_abbreviation'] ?? '') ?>><?= escapeHtml($row['client_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="form-text">Expenses on an invoice already keep their client.</div>
        </div>

        <div class="mb-0">
            <label class="form-label">Billable</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-file-invoice-dollar"></i></span>
                <select class="form-select select2" name="billable" data-bulk-billable>
                    <?= bulkEditNoChangeOption() ?>
                    <option value="yes">Bill them on to their clients</option>
                    <option value="no">Our cost - not billed on</option>
                </select>
            </div>
            <div class="mt-3" data-bulk-markup hidden>
                <label class="form-label">Markup</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                    <input type="text" class="form-control" name="markup" inputmode="decimal" value="<?= rtrim(rtrim(number_format(expenseMarkupDefault(), 2, '.', ''), '0'), '.') ?>" aria-label="Markup">
                </div>
            </div>
            <div class="form-text">Only those for a client are billed on, and not ones already on an invoice - those stay as they are.</div>
            <script>
                (function () {
                    var value = document.querySelector('.modal.show [data-bulk-billable], [data-bulk-billable]');
                    var markup = value && value.closest('form').querySelector('[data-bulk-markup]');
                    if (!value || !markup || value.dataset.wired) {
                        return;
                    }
                    value.dataset.wired = '1';
                    value.addEventListener('change', function () {
                        markup.hidden = value.value !== 'yes';
                    });
                })();
            </script>
        </div>

    </div>
    <div class="modal-footer">
        <button type="submit" name="bulk_edit_expenses" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
