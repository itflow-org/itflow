<?php

/*
 * The fields of an expense - shared by New Expense, Edit, Copy and Refund,
 * on two tabs: Expense (who, how much, what for, where it was paid from) and
 * Client & receipt (the client it was for, billing it on, the receipt).
 * Set before including:
 *
 *   $form_mode       new | edit | copy | refund
 *   $form_row        expenseRow() for edit, copy and refund; null for new
 *   $form_vendor_id  the vendor a new one starts with (0 to pick)
 *   $form_client_id  the client a new one starts with (0 for none)
 *
 * Posts date, amount, tax_id and tax_amount (expense_tax_fields.php),
 * vendor, category, account ('personal' with paid_by when an agent paid it
 * themselves), payment_method, client_id, reference, description, billable
 * and markup, the receipt as `file`, and refund_of (refund) or
 * receipt_remove (edit). Picking a vendor on a new expense fills in the
 * category, account, payment method and tax of the last expense with them,
 * unless those were changed by hand.
 *
 * Should not be accessed directly.
 */

isset($mysqli) || die("Direct file access is not allowed");

$form_edit = $form_mode === 'edit';
$form_refund = $form_mode === 'refund';
$form_id = 'expenseForm' . ucfirst($form_mode) . ($form_row ? intval($form_row['expense_id']) : '');
$form_value = function ($column, $default = '') use ($form_row) {
    return $form_row ? (string) ($form_row[$column] ?? $default) : $default;
};

$form_defaults = expenseVendorDefaults();
$form_vendor = $form_row ? intval($form_row['expense_vendor_id']) : intval($form_vendor_id ?? 0);
$form_category = intval($form_value('expense_category_id', '0'));
$form_account = $form_row ? intval($form_row['expense_account_id']) : (intval($form_account_id ?? 0) ?: intval($config_default_expense_account));
$form_method = $form_row ? $form_value('expense_payment_method') : (string) $config_default_expense_payment_method;
if (!$form_row && $form_vendor && isset($form_defaults[$form_vendor])) {
    $form_category = $form_defaults[$form_vendor]['category'];
    $form_account = intval($form_account_id ?? 0) ?: ($form_defaults[$form_vendor]['account'] ?: $form_account);
    $form_method = $form_defaults[$form_vendor]['method'] !== '' ? $form_defaults[$form_vendor]['method'] : $form_method;
}
$form_client = $form_row ? intval($form_row['expense_client_id']) : intval($form_client_id ?? 0);

// What goes in each box to start
$form_date = $form_edit ? $form_value('expense_date') : date('Y-m-d');
if ($form_refund) {
    $form_amount = max(0, floatval($form_row['expense_amount']) - floatval($form_row['refunded_amount']));
} else {
    $form_amount = $form_row ? floatval($form_row['expense_amount']) : null;
}
$form_reference = $form_edit ? $form_value('expense_reference') : '';
$form_description = $form_value('expense_description');
if ($form_refund) {
    $form_description = 'Refund' . ($form_description !== '' ? ": $form_description" : '');
}
$form_currency = $form_row ? $form_value('expense_currency_code') : (string) $session_company_currency;

$form_vendors = expenseVendors($form_edit ? $form_vendor : 0);
$form_accounts = paymentAccounts($form_edit ? $form_account : 0);
// Cleared on a reconciled statement - its amount, date and account stay
$form_lock = $form_edit ? reconcileLock('expense', $form_row['expense_id']) : null;
$form_methods = paymentMethods('out');
if ($form_method !== '' && !in_array($form_method, $form_methods, true)) {
    $form_methods[] = $form_method;
}
$form_clients = [];
$sql = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients
    WHERE (client_archived_at IS NULL OR client_id = $form_client)" . clientNotLeadSql($form_client) . clientNotOwnSql('clients.client_id', $form_client) . clientScopeSql('clients.client_id') . " ORDER BY client_name ASC");
while ($row = mysqli_fetch_assoc($sql)) {
    $form_clients[] = $row;
}
$form_receipt = $form_edit ? $form_value('expense_receipt') : '';

// Paid personally by an agent, to be paid back - not a refund. Once paid back, who paid stays.
$form_paid_by = $form_row && !$form_refund ? intval($form_row['expense_paid_by']) : 0;
$form_reimbursed = $form_edit && !empty($form_row['expense_reimbursement_id']);
$form_payers = $form_refund ? [] : expensePayers($form_paid_by);
if ($form_refund && !$form_account) {
    $form_account = intval($config_default_expense_account);
}

// Billed on to the client - not for a refund. One already on an invoice stays billed to that client.
$form_billed = $form_edit && !empty($form_row['expense_invoice_id']);
$form_billable = $form_row && !$form_refund ? intval($form_row['expense_billable']) === 1 : false;
$form_markup = $form_row && !$form_refund ? floatval($form_row['expense_markup']) : expenseMarkupDefault();

?>
<div id="<?= $form_id ?>" data-expense-form="<?= $form_mode ?>">
    <?php if ($form_lock || $form_refund) { ?>
        <div class="row g-3 mb-3">
            <?= reconcileFormNoteHtml($form_lock) ?>

            <?php if ($form_refund) { ?>
                <input type="hidden" name="refund_of" value="<?= intval($form_row['expense_id']) ?>">
                <div class="col-12">
                    <div class="d-flex align-items-center gap-3 p-3 rounded bg-body-tertiary">
                        <?= vendorTile($form_row['vendor_name'] ?? '') ?>
                        <div class="flex-grow-1 min-w-0">
                            <div class="fw-semibold text-truncate"><?= escapeHtml($form_row['vendor_name'] ?? '') ?></div>
                            <div class="small text-body-secondary text-truncate"><?= escapeHtml(implode(' · ', array_filter([$form_row['expense_date'], $form_row['category_name'], truncate((string) $form_row['expense_description'], 60)]))) ?></div>
                        </div>
                        <div class="text-end">
                            <div class="fw-semibold itflow-money"><?= escapeHtml(billingMoney($form_row['expense_amount'], $form_currency)) ?></div>
                            <?php if (floatval($form_row['refunded_amount']) > 0) { ?>
                                <div class="small text-success-emphasis"><?= escapeHtml(billingMoney($form_row['refunded_amount'], $form_currency)) ?> back already</div>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            <?php } ?>
        </div>
    <?php } ?>

    <ul class="nav nav-pills nav-fill flex-nowrap overflow-auto mb-3 itflow-asset-form-tabs" role="tablist">
        <li class="nav-item">
            <a class="nav-link active" data-bs-toggle="pill" href="#<?= $form_id ?>Expense"><i class="fas fa-fw fa-shopping-cart me-2 d-none d-lg-inline"></i>Expense</a>
        </li>
        <li class="nav-item">
            <a class="nav-link" data-bs-toggle="pill" href="#<?= $form_id ?>Client"><i class="fas fa-fw fa-receipt me-2 d-none d-lg-inline"></i>Client &amp; receipt</a>
        </li>
    </ul>

    <div class="tab-content">

        <!-- Who was paid, how much, what for, and from where -->
        <div class="tab-pane fade show active" id="<?= $form_id ?>Expense">
            <div class="row g-3">
                <div class="col-md-7">
                    <label class="form-label">Vendor <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-building"></i></span>
                        <select class="form-select select2" name="vendor" required data-expense-vendor <?= $form_refund ? 'disabled' : '' ?>>
                            <option value="">- Select a vendor -</option>
                            <?php foreach ($form_vendors as $vendor_id => $vendor) { ?>
                                <option value="<?= $vendor_id ?>" <?= $form_vendor === $vendor_id ? 'selected' : '' ?><?= selectOptionVendor($vendor['vendor_name'], $vendor['vendor_archived_at'] ? 'Archived' : (string) $vendor['vendor_description']) ?>><?= escapeHtml($vendor['vendor_name']) ?></option>
                            <?php } ?>
                        </select>
                        <?php if ($form_refund) { ?>
                            <input type="hidden" name="vendor" value="<?= $form_vendor ?>">
                        <?php } else { ?>
                            <a class="btn btn-outline-secondary" title="Add a vendor - opens Vendors in a new tab" href="vendors.php" target="_blank" rel="noopener"><i class="fas fa-fw fa-plus"></i></a>
                        <?php } ?>
                    </div>
                    <div class="form-text" data-expense-filled hidden>Filled in from the last expense with them.</div>
                </div>

                <div class="col-md-5">
                    <label class="form-label"><?= $form_refund ? 'Amount back' : 'Amount' ?> <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                        <input type="text" class="form-control text-end fw-semibold" inputmode="decimal" pattern="-?[0-9,]*\.?[0-9]{0,2}" name="amount" placeholder="0.00" required
                            value="<?= $form_amount === null ? '' : number_format($form_amount, 2, '.', '') ?>" <?= $form_mode === 'new' ? 'autofocus' : '' ?> <?= $form_lock ? 'readonly' : '' ?>>
                        <span class="input-group-text"><?= escapeHtml($form_currency) ?></span>
                    </div>
                    <?php if ($form_refund) { ?>
                        <div class="form-text">Saved as money back - a negative expense.</div>
                    <?php } elseif ($form_edit && floatval($form_row['expense_amount']) < 0) { ?>
                        <div class="form-text">Negative - money back from the vendor.</div>
                    <?php } ?>
                </div>

                <div class="col-md-7">
                    <label class="form-label">Category <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                        <select class="form-select select2" name="category" required data-expense-category>
                            <option value="">- Select a category -</option>
                            <?= categoryOptionsHtml('Expense', $form_category) ?>
                        </select>
                        <?= categoryAddButtonHtml('Expense') ?>
                    </div>
                </div>

                <div class="col-md-5">
                    <label class="form-label">Date <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-calendar"></i></span>
                        <input type="date" class="form-control" name="date" max="2999-12-31" value="<?= escapeHtml($form_date) ?>" required <?= $form_lock ? 'readonly' : '' ?>>
                    </div>
                </div>

                <?php
                $tax_form_id = $form_id;
                $tax_selected = $form_row ? intval($form_row['expense_tax_id']) : 0;
                $tax_amount = $form_edit ? floatval($form_row['expense_tax_amount']) : null;
                $tax_currency = $form_currency;
                $tax_lock = (bool) $form_lock;
                require __DIR__ . '/expense_tax_fields.php';
                ?>

                <div class="col-md-7">
                    <label class="form-label">Paid from <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-piggy-bank"></i></span>
                        <select class="form-select select2" name="account" required data-expense-account <?= $form_reimbursed || $form_lock ? 'disabled' : '' ?>>
                            <?php if (!moduleOn('bookkeeping')) {
                                // Bookkeeping off - the business (the account it's in, or the default) or an agent personally
                                $form_business_account = $form_edit && !$form_paid_by && isset($form_accounts[$form_account]) ? $form_account : bookkeepingAccount('expense'); ?>
                                <option value="<?= $form_business_account ?>" <?= !$form_paid_by ? 'selected' : '' ?> data-icon="fas fa-building" data-description="Paid by the business">The business</option>
                            <?php } else { ?>
                            <option value="">- Select an account -</option>
                            <?php foreach ($form_accounts as $account_id => $account) { ?>
                                <option value="<?= $account_id ?>" <?= !$form_paid_by && $form_account === $account_id ? 'selected' : '' ?> data-icon="fas fa-piggy-bank"
                                    data-description="<?= escapeHtml(billingMoney($account['balance'], $account['account_currency_code'])) ?><?= $account['account_archived_at'] ? ' - archived' : '' ?>"><?= escapeHtml($account['account_name']) ?></option>
                            <?php } ?>
                            <?php } ?>
                            <?php if (!$form_refund) { ?>
                                <option value="personal" <?= $form_paid_by ? 'selected' : '' ?> data-icon="fas fa-hand-holding-usd" data-description="An agent paid it - to pay them back">Paid personally</option>
                            <?php } ?>
                        </select>
                        <?php if ($form_reimbursed) { ?>
                            <input type="hidden" name="account" value="personal">
                        <?php } elseif ($form_lock) { ?>
                            <input type="hidden" name="account" value="<?= $form_account ?>">
                        <?php } ?>
                    </div>
                </div>

                <div class="col-md-5">
                    <label class="form-label">Paid by</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-credit-card"></i></span>
                        <select class="form-select select2" name="payment_method" data-expense-method>
                            <option value="">- Select a payment method -</option>
                            <?php foreach ($form_methods as $method) { ?>
                                <option value="<?= escapeHtml($method) ?>" <?= $form_method === $method ? 'selected' : '' ?>><?= escapeHtml($method) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>

                <?php if (!$form_refund) { ?>
                    <div class="col-md-7" data-expense-payer <?= $form_paid_by ? '' : 'hidden' ?>>
                        <label class="form-label">Paid personally by <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-hand-holding-usd"></i></span>
                            <select class="form-select select2" name="paid_by" data-expense-paid-by <?= $form_reimbursed ? 'disabled' : '' ?>>
                                <option value="">- Who paid it -</option>
                                <?php foreach ($form_payers as $payer_id => $payer_name) { ?>
                                    <option value="<?= $payer_id ?>" <?= ($form_paid_by ?: intval($session_user_id)) === $payer_id ? 'selected' : '' ?>><?= escapeHtml($payer_name) ?><?= $payer_id === intval($session_user_id) ? ' (me)' : '' ?></option>
                                <?php } ?>
                            </select>
                            <?php if ($form_reimbursed) { ?>
                                <input type="hidden" name="paid_by" value="<?= $form_paid_by ?>">
                            <?php } ?>
                        </div>
                        <div class="form-text">
                            <?php if ($form_reimbursed) { ?>
                                Paid back on <?= escapeHtml(date('M j, Y', strtotime($form_row['reimbursement_date']))) ?> from <?= escapeHtml($form_row['reimbursed_account_name'] ?: 'an account') ?> - undo that reimbursement to change who paid it.
                            <?php } else { ?>
                                It counts as spent on its date, and comes out of an account when they are paid back - from To reimburse on the expenses list.
                            <?php } ?>
                        </div>
                    </div>
                    <div class="col-md-5 d-none d-md-block" data-expense-payer <?= $form_paid_by ? '' : 'hidden' ?>></div>
                <?php } ?>

                <div class="col-12">
                    <label class="form-label">Description</label>
                    <div class="input-group">
                        <span class="input-group-text align-items-start pt-2"><i class="fas fa-fw fa-align-left"></i></span>
                        <textarea class="form-control" rows="3" name="description" placeholder="What it was - 24 port switch for Ravenwood, October M365 licensing"><?= escapeHtml($form_description) ?></textarea>
                    </div>
                </div>
            </div>
        </div>

        <!-- The client it was for, whether they pay for it, and the receipt -->
        <div class="tab-pane fade" id="<?= $form_id ?>Client">
            <div class="row g-3">
                <div class="col-md-7">
                    <label class="form-label">Client</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                        <select class="form-select select2" name="client_id" data-expense-client <?= $form_billed ? 'disabled' : '' ?>>
                            <option value="0">- Not for a client -</option>
                            <?php foreach ($form_clients as $client) { ?>
                                <option value="<?= intval($client['client_id']) ?>" <?= $form_client === intval($client['client_id']) ? 'selected' : '' ?><?= selectOptionClient($client['client_id'], $client['client_name'], $client['client_abbreviation'] ?? '') ?>><?= escapeHtml($client['client_name']) ?></option>
                            <?php } ?>
                        </select>
                        <?php if ($form_billed) { ?>
                            <input type="hidden" name="client_id" value="<?= $form_client ?>">
                        <?php } ?>
                    </div>
                    <div class="form-text">A direct cost of theirs - it counts against them in Client Profitability.</div>
                </div>

                <div class="col-md-5">
                    <label class="form-label">Reference</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-hashtag"></i></span>
                        <input type="text" class="form-control" name="reference" maxlength="200" placeholder="Their invoice or order number" value="<?= escapeHtml($form_reference) ?>">
                    </div>
                </div>

                <?php if (!$form_refund) { ?>
                    <div class="col-12" data-expense-billing <?= $form_client ? '' : 'hidden' ?>>
                        <div class="d-flex flex-wrap align-items-center gap-3 p-2 px-3 rounded border bg-body-tertiary">
                            <?php if ($form_billed) { ?>
                                <i class="fas fa-check-circle text-success"></i>
                                <div class="flex-grow-1 small">
                                    Billed on <a href="invoice.php?invoice_id=<?= intval($form_row['expense_invoice_id']) ?>"><?= escapeHtml($form_row['invoice_prefix'] . $form_row['invoice_number']) ?></a><?= $form_row['billed_subtotal'] !== null ? ' at ' . escapeHtml(billingMoney($form_row['billed_subtotal'], $form_row['expense_currency_code'])) : '' ?>.
                                    <span class="text-body-secondary">Changing the amount here doesn't change the invoice - take it off the invoice to bill it again.</span>
                                </div>
                                <input type="hidden" name="billable" value="1">
                                <input type="hidden" name="markup" value="<?= number_format($form_markup, 2, '.', '') ?>">
                            <?php } else { ?>
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" role="switch" name="billable" value="1" id="<?= $form_id ?>Billable" <?= $form_billable ? 'checked' : '' ?> data-expense-billable>
                                    <label class="form-check-label" for="<?= $form_id ?>Billable">Bill it on to them</label>
                                </div>
                                <div class="input-group input-group-sm" style="max-width: 11rem;" data-expense-billable-only>
                                    <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                                    <input type="text" class="form-control text-end" name="markup" inputmode="decimal" value="<?= rtrim(rtrim(number_format($form_markup, 2, '.', ''), '0'), '.') ?>" aria-label="Markup" data-expense-markup>
                                    <span class="input-group-text">markup</span>
                                </div>
                                <div class="small text-body-secondary" data-expense-billable-only>Bills <strong data-expense-bills></strong> - it waits in Unbilled Time and on their invoices until it goes on one.</div>
                            <?php } ?>
                        </div>
                    </div>
                <?php } ?>

                <div class="col-12">
                    <label class="form-label d-block">Receipt</label>
                    <?php
                    // A photo of it, cropped in the Picture window, or a PDF as it is (js/picture_field.js)
                    $form_receipt_url = $form_receipt ? 'expense_receipt.php?expense_id=' . intval($form_row['expense_id']) . '&action=view' : '';
                    $form_receipt_shows = !$form_receipt ? picturePhotoEmpty('Add a receipt', 'fa-receipt')
                        : (expenseReceiptKind($form_receipt) === 'pdf' ? pictureFile('PDF') : picturePhoto($form_receipt_url, 'Receipt'));
                    ?>
                    <div class="d-flex align-items-center gap-3">
                        <?= pictureField('file', $form_receipt ? 'receipt_remove' : '', $form_receipt_shows, picturePhotoEmpty('Add a receipt', 'fa-receipt'),
                            ['title' => 'Receipt', 'shapes' => 'free', 'box' => 'tall', 'max' => 2400, 'accept' => 'image/*,application/pdf']) ?>
                        <div class="form-text mt-0">
                            <?php if ($form_receipt) { ?>
                                <a href="<?= escapeHtml($form_receipt_url) ?>" target="_blank" rel="noopener"><?= escapeHtml(expenseReceiptName($form_row)) ?></a><br>
                            <?php } ?>
                            Click it to <?= $form_receipt ? 'change it, or take it off' : 'add a photo or a PDF' ?> - on a phone, Take a photo opens the camera.
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>
</div>

<?php if (!$form_refund) { ?>
<script>
(function () {
    // Paid personally: who paid it, instead of an account
    var root = document.getElementById(<?= json_encode($form_id) ?>);
    if (!root || root.dataset.payerWired) {
        return;
    }
    root.dataset.payerWired = '1';
    var account = root.querySelector('[data-expense-account]');
    var paidBy = root.querySelector('[data-expense-paid-by]');
    function update() {
        var personal = account.value === 'personal';
        root.querySelectorAll('[data-expense-payer]').forEach(function (el) {
            el.hidden = !personal;
        });
        paidBy.required = personal;
    }
    account.addEventListener('change', update);
    update();
})();
</script>
<script>
(function () {
    // Billing shows once there is a client; what it bills follows the amount and markup
    var root = document.getElementById(<?= json_encode($form_id) ?>);
    if (!root || root.dataset.billingWired) {
        return;
    }
    root.dataset.billingWired = '1';
    var client = root.querySelector('[data-expense-client]');
    var block = root.querySelector('[data-expense-billing]');
    var billable = root.querySelector('[data-expense-billable]');
    var markup = root.querySelector('[data-expense-markup]');
    var bills = root.querySelector('[data-expense-bills]');
    var amount = root.querySelector('input[name="amount"]');
    function number(value) {
        var n = Number(String(value || '').replace(/[\s,$%]/g, ''));
        return isNaN(n) ? 0 : n;
    }
    function update() {
        block.hidden = !client.value || client.value === '0' || number(amount.value) < 0;
        if (!billable) {
            return;
        }
        root.querySelectorAll('[data-expense-billable-only]').forEach(function (el) {
            el.classList.toggle('d-none', !billable.checked);
        });
        var price = Math.round(number(amount.value) * (1 + number(markup.value) / 100) * 100) / 100;
        try {
            bills.textContent = new Intl.NumberFormat(<?= json_encode(str_replace('_', '-', (string) $session_company_locale)) ?>, { style: 'currency', currency: <?= json_encode($form_currency) ?> }).format(price);
        } catch (e) {
            bills.textContent = price.toFixed(2);
        }
    }
    client.addEventListener('change', update);
    [billable, markup, amount].forEach(function (el) {
        if (el) {
            el.addEventListener('input', update);
            el.addEventListener('change', update);
        }
    });
    update();
})();
</script>
<?php } ?>

<?php if (in_array($form_mode, ['new', 'copy'], true)) { ?>
<script>
(function () {
    // Picking a vendor fills in what the last expense with them used, unless changed by hand
    var root = document.getElementById(<?= json_encode($form_id) ?>);
    if (!root || root.dataset.wired) {
        return;
    }
    root.dataset.wired = '1';
    var defaults = <?= json_encode((object) $form_defaults) ?>;
    var vendor = root.querySelector('[data-expense-vendor]');
    var note = root.querySelector('[data-expense-filled]');
    var fields = {
        category: root.querySelector('[data-expense-category]'),
        account: root.querySelector('[data-expense-account]'),
        method: root.querySelector('[data-expense-method]'),
        tax: root.querySelector('[data-expense-tax-rate]')
    };
    var touched = {};
    var filling = false;
    Object.keys(fields).forEach(function (key) {
        fields[key].addEventListener('change', function () {
            if (!filling) {
                touched[key] = true;
            }
        });
    });
    vendor.addEventListener('change', function () {
        var d = defaults[vendor.value];
        var filled = false;
        if (!d) {
            note.hidden = true;
            return;
        }
        filling = true;
        Object.keys(fields).forEach(function (key) {
            var value = String(d[key] || '');
            if (touched[key] || value === '' || value === '0' || !fields[key].querySelector('option[value="' + CSS.escape(value) + '"]')) {
                return;
            }
            if (fields[key].value !== value) {
                fields[key].value = value;
                fields[key].dispatchEvent(new Event('change', { bubbles: true }));
                filled = true;
            }
        });
        filling = false;
        note.hidden = !filled;
    });
})();
</script>
<?php } ?>
