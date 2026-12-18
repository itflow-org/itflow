<?php

/*
 * Add Unbilled Work to an invoice - the client's work waiting for an invoice,
 * a tab each: Tickets (billable, resolved or closed, with the hours their
 * time bills, rounded the way Admin > Settings > Invoice says - or with Bill
 * their time off, on without a line, for work already on the invoice),
 * Expenses (at cost with their markup), Travel (at what the trip charge
 * and rate make them) and Parts (used on its tickets, at their prices -
 * functions/ticket_parts.php). Each tab adds its own, prices ready to change.
 * ?invoice_id=, and ?tab=tickets|expenses|trips|parts for the card's Add
 * that opened it.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_sales', 2);

$invoice_id = intval($_GET['invoice_id'] ?? 0);
$invoice = billingRow('invoice', $invoice_id);
if (!$invoice) {
    exit(json_encode(['error' => 'That invoice no longer exists.']));
}
$client_id = intval($invoice['client_id']);
enforceClientAccess();
if (!billingCanEditItems('invoice', $invoice)) {
    exit(json_encode(['error' => billingNumber('invoice', $invoice) . " can't take more lines - it is paid, cancelled or non-billable."]));
}

// The tabs this agent can add from - expenses and trips take Financial at Modify
$can_financial = lookupUserPermission('module_financial') >= 2;
$tabs = array_filter([
    'tickets' => moduleOn('ticketing') ? ['Tickets', 'fa-life-ring'] : null,
    'expenses' => $can_financial ? ['Expenses', 'fa-shopping-cart'] : null,
    'trips' => $can_financial && moduleOn('trips') ? ['Travel', 'fa-route'] : null,
    'parts' => moduleOn('ticketing') && ticketPartsReady() ? ['Parts', 'fa-box-open'] : null,
]);
if (!$tabs) {
    exit(json_encode(['error' => 'There is nothing here you can add to an invoice.']));
}
$currency = (string) $invoice['invoice_currency_code'];
$taxes = billingTaxes();

// Tickets
$tickets = isset($tabs['tickets']) ? billingUnbilledTickets($client_id) : [];
$rules = billingTimeRules();
// One rate for them all, or each its own - a contract's after-hours rate, or a change of contract, makes more than one
$rates = array_unique(array_map(function ($t) { return sprintf('%.2f', $t['rate']); }, $tickets));
$rate = count($rates) === 1 ? floatval(reset($rates)) : ($tickets ? null : contractClientRate($client_id)['rate']);

// Expenses
$expenses = isset($tabs['expenses']) ? expenseUnbilled($client_id) : [];
$markup_text = function ($markup) {
    return rtrim(rtrim(number_format(floatval($markup), 2, '.', ''), '0'), '.') . '%';
};

// Trips
$trips = isset($tabs['trips']) ? tripUnbilled($client_id) : [];

// Parts used on the client's tickets that are done
$parts = isset($tabs['parts']) ? ticketPartsUnbilled($client_id) : [];

$counts = ['tickets' => count($tickets), 'expenses' => count($expenses), 'trips' => count($trips), 'parts' => count($parts)];
// The tab asked for, else the first with something in it
$tab = (string) ($_GET['tab'] ?? '');
if (!isset($tabs[$tab])) {
    $with_work = array_filter(array_intersect_key($counts, $tabs));
    $tab = $with_work ? array_key_first($with_work) : array_key_first($tabs);
}

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-receipt me-2"></i>Add Unbilled Work <span class="fw-normal text-white-50 ms-1"><?= escapeHtml(billingNumber('invoice', $invoice)) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<?php if (count($tabs) > 1) { ?>
    <ul class="nav nav-pills nav-fill flex-nowrap overflow-auto px-3 pt-3 itflow-asset-form-tabs" role="tablist">
        <?php foreach ($tabs as $key => [$label, $icon]) { ?>
            <li class="nav-item" role="presentation">
                <a class="nav-link <?= $key === $tab ? 'active' : '' ?>" data-bs-toggle="pill" href="#addUnbilled-<?= $key ?>" role="tab">
                    <i class="fas fa-fw <?= $icon ?> me-2 d-none d-lg-inline"></i><?= $label ?>
                    <span class="badge rounded-pill <?= $counts[$key] ? 'text-bg-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?> ms-1"><?= $counts[$key] ?></span>
                </a>
            </li>
        <?php } ?>
    </ul>
<?php } ?>

<div class="tab-content">

<?php if (isset($tabs['tickets'])) { ?>
<div class="tab-pane fade <?= $tab === 'tickets' ? 'show active' : '' ?>" id="addUnbilled-tickets" role="tabpanel">
<form action="post.php" method="post" autocomplete="off" id="invoiceAddTickets">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="invoice_id" value="<?= $invoice_id ?>">

    <div class="modal-body p-0">
        <?php if ($tickets) { ?>
            <div class="px-3 py-2 small text-body-secondary border-bottom">
                <?= escapeHtml($invoice['client_name']) ?>'s billable tickets, resolved or closed, that aren't on an invoice. The hours are the time logged, rounded <?= escapeHtml(billingTimeRulesText($rules)) ?> - change them before adding.
            </div>
            <div class="list-group list-group-flush" style="max-height: 20rem; overflow-y: auto;">
                <?php foreach ($tickets as $ticket_id => $ticket) {
                    // Time worked outside business hours, at the after-hours rate - an hours box of its own
                    $after_field = $ticket['after_rate'] !== null && $ticket['after_seconds'] > 0; ?>
                    <div class="list-group-item d-flex align-items-center gap-3" data-rate="<?= floatval($ticket['rate']) ?>"<?= $after_field ? ' data-after-rate="' . floatval($ticket['after_rate']) . '"' : '' ?>>
                        <input class="form-check-input flex-shrink-0 mt-0" type="checkbox" name="ticket_ids[]" value="<?= $ticket_id ?>" id="addTicket<?= $ticket_id ?>" data-add-ticket>
                        <label class="flex-grow-1 min-w-0 mb-0" for="addTicket<?= $ticket_id ?>">
                            <span class="d-block text-truncate"><span class="font-monospace small text-body-secondary me-2"><?= escapeHtml($ticket['ticket_prefix'] . $ticket['ticket_number']) ?></span><?= escapeHtml($ticket['ticket_subject']) ?></span>
                            <span class="small text-body-secondary">
                                <i class="far fa-clock me-1"></i><?= $ticket['seconds'] ? billingDuration($ticket['seconds']) . ' logged' : '<span class="text-warning-emphasis">No time logged</span>' ?>
                                &middot; done <?= escapeHtml(date('M j, Y', strtotime((string) ($ticket['ticket_resolved_at'] ?: $ticket['ticket_closed_at'])))) ?>
                                <?= $ticket['prepaid'] > 0 ? '&middot; less ' . escapeHtml(contractHoursText($ticket['prepaid'])) . ' prepaid' : '' ?>
                                <?php if ($rate === null) { ?>
                                    &middot; <span title="<?= escapeHtml(ucfirst($ticket['rate_note'])) ?>"><?= escapeHtml(billingMoney($ticket['rate'], $currency)) ?>/hr</span>
                                <?php } ?>
                                <?php if ($after_field) { ?>
                                    &middot; <span title="<?= escapeHtml(ucfirst($ticket['after_rate_note'])) ?>"><i class="fas fa-moon me-1"></i><?= billingDuration($ticket['after_seconds']) ?> after hours, at <?= escapeHtml(billingMoney($ticket['after_rate'], $currency)) ?>/hr</span>
                                <?php } ?>
                            </span>
                        </label>
                        <div class="d-flex flex-column gap-1 flex-shrink-0" style="width: 6.5rem;">
                            <div class="input-group input-group-sm" data-add-ticket-hours>
                                <input type="text" class="form-control text-end" name="hours[<?= $ticket_id ?>]" value="<?= billingQuantity($ticket['hours'] - $ticket['after_hours']) ?>" inputmode="decimal" aria-label="Hours to bill">
                                <span class="input-group-text">h</span>
                            </div>
                            <?php if ($after_field) { ?>
                                <div class="input-group input-group-sm" title="Hours to bill after hours, at <?= escapeHtml(billingMoney($ticket['after_rate'], $currency)) ?>" data-add-ticket-after-hours>
                                    <span class="input-group-text px-2"><i class="fas fa-moon"></i></span>
                                    <input type="text" class="form-control text-end" name="after_hours[<?= $ticket_id ?>]" value="<?= billingQuantity($ticket['after_hours']) ?>" inputmode="decimal" aria-label="Hours to bill after hours">
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                <?php } ?>
            </div>
            <div class="p-3 border-top">
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" name="bill_time" value="1" id="addTicketsBill" checked data-add-ticket-bill>
                    <label class="form-check-label" for="addTicketsBill">Bill their time - add lines at the hourly rate</label>
                </div>
                <div class="row g-3" data-add-ticket-lines>
                    <div class="col-12">
                        <label class="form-label">Line <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-cube"></i></span>
                            <input type="text" class="form-control" name="item_name" maxlength="200" value="<?= escapeHtml($rules['item_name']) ?>" required>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label">Rate</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                            <input type="text" class="form-control text-end" name="price" inputmode="decimal" value="<?= $rate !== null ? number_format($rate, 2, '.', '') : '' ?>" placeholder="Each its own" data-add-ticket-rate>
                        </div>
                        <?php if ($rate === null) { ?>
                            <div class="form-text">Each ticket at its own rate - a contract's sets some. Type one to bill them all at it.</div>
                        <?php } ?>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label">Tax</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                            <select class="form-select select2" name="tax_id" data-add-ticket-tax>
                                <?= taxOptionsHtml($taxes, taxDefaultFor($client_id, 'time')) ?>
                            </select>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label">Lines</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-list"></i></span>
                            <select class="form-select select2" name="lines">
                                <option value="each">One each</option>
                                <option value="one">One for all</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="form-text" data-add-ticket-nolines hidden>The tickets go on the invoice and stop being unbilled - nothing is added to its lines. For work already billed on it by hand.</div>
            </div>
        <?php } else { ?>
            <div class="itflow-asset-empty">
                <i class="fas fa-life-ring fa-2x mb-2 opacity-50"></i>
                <div>No unbilled tickets - <?= escapeHtml($invoice['client_name']) ?>'s billable tickets are all on an invoice, or still open.</div>
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <?php if ($tickets) { ?>
            <span class="me-auto small text-body-secondary" data-add-ticket-summary></span>
            <button type="submit" name="add_ticket_to_invoice" class="btn btn-primary fw-bold" disabled data-add-ticket-submit><i class="fas fa-check me-2"></i>Add</button>
        <?php } ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i><?= $tickets ? 'Cancel' : 'Close' ?></button>
    </div>
</form>
</div>
<?php } ?>

<?php if (isset($tabs['expenses'])) { ?>
<div class="tab-pane fade <?= $tab === 'expenses' ? 'show active' : '' ?>" id="addUnbilled-expenses" role="tabpanel">
<form action="post.php" method="post" autocomplete="off" id="invoiceAddExpenses">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="invoice_id" value="<?= $invoice_id ?>">

    <div class="modal-body p-0">
        <?php if ($expenses) { ?>
            <div class="px-3 py-2 small text-body-secondary border-bottom">
                What we paid for <?= escapeHtml($invoice['client_name']) ?> to bill on to them, at its cost (less any refund) with its markup. Change a price before adding - each goes on as a line of its own.
            </div>
            <div class="list-group list-group-flush" style="max-height: 22rem; overflow-y: auto;">
                <?php foreach ($expenses as $expense_id => $expense) {
                    [$line_name] = expenseBillLine($expense); ?>
                    <div class="list-group-item d-flex align-items-center gap-3" data-add-expense-row data-cost="<?= $expense['cost'] ?>">
                        <input class="form-check-input flex-shrink-0 mt-0" type="checkbox" name="expense_ids[]" value="<?= $expense_id ?>" id="addExpense<?= $expense_id ?>" checked data-add-expense>
                        <label class="flex-grow-1 min-w-0 mb-0" for="addExpense<?= $expense_id ?>">
                            <span class="d-block text-truncate"><?= escapeHtml($line_name) ?></span>
                            <span class="small text-body-secondary d-block text-truncate">
                                <?= escapeHtml($expense['vendor_name']) ?> &middot; <?= formatDate($expense['expense_date']) ?>
                                &middot; cost <?= escapeHtml(billingMoney($expense['cost'], $currency)) ?> + <?= $markup_text($expense['expense_markup']) ?>
                            </span>
                        </label>
                        <div class="text-end flex-shrink-0" style="width: 8rem;">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                                <input type="text" class="form-control text-end" name="expense_price[<?= $expense_id ?>]" value="<?= number_format($expense['price'], 2, '.', '') ?>" inputmode="decimal" aria-label="Price to bill" data-add-expense-price>
                            </div>
                            <div class="small text-body-secondary mt-1" data-add-expense-margin></div>
                        </div>
                    </div>
                <?php } ?>
            </div>
            <div class="p-3 border-top">
                <div class="row g-3">
                    <div class="col-sm-6">
                        <label class="form-label">Tax</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                            <select class="form-select select2" name="tax_id" data-add-expense-tax>
                                <?= taxOptionsHtml($taxes, taxDefaultFor($client_id, 'expense')) ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
        <?php } else { ?>
            <div class="itflow-asset-empty">
                <i class="fas fa-shopping-cart fa-2x mb-2 opacity-50"></i>
                <div>No expenses to bill - <?= escapeHtml($invoice['client_name']) ?>'s billable expenses are all on an invoice.</div>
                <div class="small mt-1">Mark one billable from its Edit window, or several at once with Bulk Action &rsaquo; Edit on <a href="expenses.php?client=<?= $client_id ?>">their expenses</a>.</div>
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <?php if ($expenses) { ?>
            <span class="me-auto small text-body-secondary" data-add-expense-summary></span>
            <button type="submit" name="invoice_add_expenses" class="btn btn-primary fw-bold" data-add-expense-submit><i class="fas fa-check me-2"></i>Add</button>
        <?php } ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i><?= $expenses ? 'Cancel' : 'Close' ?></button>
    </div>
</form>
</div>
<?php } ?>

<?php if (isset($tabs['trips'])) { ?>
<div class="tab-pane fade <?= $tab === 'trips' ? 'show active' : '' ?>" id="addUnbilled-trips" role="tabpanel">
<form action="post.php" method="post" autocomplete="off" id="invoiceAddTrips">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="invoice_id" value="<?= $invoice_id ?>">

    <div class="modal-body p-0">
        <?php if ($trips) { ?>
            <div class="px-3 py-2 small text-body-secondary border-bottom">
                The driving out to <?= escapeHtml($invoice['client_name']) ?> to bill, <?= tripBillingOn() ? 'at ' . escapeHtml(tripBillRuleText()) : 'with no trip charge or rate set' ?>. Change a price before adding - each goes on as a line of its own.
            </div>
            <div class="list-group list-group-flush" style="max-height: 22rem; overflow-y: auto;">
                <?php foreach ($trips as $trip_id => $trip) { ?>
                    <div class="list-group-item d-flex align-items-center gap-3" data-add-trip-row>
                        <input class="form-check-input flex-shrink-0 mt-0" type="checkbox" name="trip_ids[]" value="<?= $trip_id ?>" id="addTrip<?= $trip_id ?>" checked data-add-trip>
                        <label class="flex-grow-1 min-w-0 mb-0" for="addTrip<?= $trip_id ?>">
                            <span class="d-block text-truncate"><?= escapeHtml($trip['trip_purpose']) ?></span>
                            <span class="small text-body-secondary d-block text-truncate">
                                <?= formatDate($trip['trip_date']) ?> &middot; <?= escapeHtml($trip['location_name'] ?? $trip['trip_destination']) ?> &middot; <?= escapeHtml(tripMilesText($trip['trip_miles'])) ?><?= intval($trip['round_trip']) ? ' round trip' : '' ?>
                            </span>
                        </label>
                        <div class="flex-shrink-0" style="width: 8rem;">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                                <input type="text" class="form-control text-end" name="trip_price[<?= $trip_id ?>]" value="<?= number_format($trip['price'], 2, '.', '') ?>" inputmode="decimal" aria-label="Price to bill" data-add-trip-price>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>
            <div class="p-3 border-top">
                <div class="row g-3">
                    <div class="col-sm-6">
                        <label class="form-label">Tax</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                            <select class="form-select select2" name="tax_id" data-add-trip-tax>
                                <?= taxOptionsHtml($taxes, taxDefaultFor($client_id, 'trip')) ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
        <?php } else { ?>
            <div class="itflow-asset-empty">
                <i class="fas fa-route fa-2x mb-2 opacity-50"></i>
                <div>No trips to bill - <?= escapeHtml($invoice['client_name']) ?>'s billable trips are all on an invoice.</div>
                <div class="small mt-1">Switch on Bill the client in a trip's Edit window, or several at once with Bulk Action &rsaquo; Edit on <a href="trips.php?client_id=<?= $client_id ?>">their trips</a>.</div>
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <?php if ($trips) { ?>
            <span class="me-auto small text-body-secondary" data-add-trip-summary></span>
            <button type="submit" name="invoice_add_trips" class="btn btn-primary fw-bold" data-add-trip-submit><i class="fas fa-check me-2"></i>Add</button>
        <?php } ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i><?= $trips ? 'Cancel' : 'Close' ?></button>
    </div>
</form>
</div>
<?php } ?>

<?php if (isset($tabs['parts'])) { ?>
<div class="tab-pane fade <?= $tab === 'parts' ? 'show active' : '' ?>" id="addUnbilled-parts" role="tabpanel">
<form action="post.php" method="post" autocomplete="off" id="invoiceAddParts">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="invoice_id" value="<?= $invoice_id ?>">

    <div class="modal-body p-0">
        <?php if ($parts) { ?>
            <div class="px-3 py-2 small text-body-secondary border-bottom">
                The parts used on <?= escapeHtml($invoice['client_name']) ?>'s tickets, at their price each - one with none yet needs one. Each goes on as a line of its own, and a product that tracks stock comes off the shelf.
            </div>
            <div class="list-group list-group-flush" style="max-height: 22rem; overflow-y: auto;">
                <?php foreach ($parts as $part_id => $part) { ?>
                    <div class="list-group-item d-flex align-items-center gap-3" data-add-part-row data-qty="<?= floatval($part['ticket_part_quantity']) ?>">
                        <input class="form-check-input flex-shrink-0 mt-0" type="checkbox" name="part_ids[]" value="<?= $part_id ?>" id="addPart<?= $part_id ?>" checked data-add-part>
                        <label class="flex-grow-1 min-w-0 mb-0" for="addPart<?= $part_id ?>">
                            <span class="d-block text-truncate"><?= escapeHtml(ticketPartLabel($part)) ?></span>
                            <span class="small text-body-secondary d-block text-truncate">
                                <span class="font-monospace"><?= escapeHtml(ticketReference($part)) ?></span><?= $part['asset_name'] ? ' &middot; For ' . escapeHtml($part['asset_name']) : '' ?>
                            </span>
                        </label>
                        <div class="flex-shrink-0" style="width: 8rem;">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                                <input type="text" class="form-control text-end" name="part_price[<?= $part_id ?>]" value="<?= $part['ticket_part_price'] === null ? '' : number_format(floatval($part['ticket_part_price']), 2, '.', '') ?>" inputmode="decimal" placeholder="No price" aria-label="Price each" data-add-part-price>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>
            <div class="p-3 border-top">
                <div class="row g-3">
                    <div class="col-sm-6">
                        <label class="form-label">Tax</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                            <select class="form-select select2" name="tax_id">
                                <?= taxOptionsHtml($taxes, TAX_USUAL, "Each part's usual rate") ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
        <?php } else { ?>
            <div class="itflow-asset-empty">
                <i class="fas fa-box-open fa-2x mb-2 opacity-50"></i>
                <div>No parts to bill - the parts used on <?= escapeHtml($invoice['client_name']) ?>'s tickets that are done are all on an invoice.</div>
                <div class="small mt-1">Add them on the ticket, with Add a Part in its menu.</div>
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <?php if ($parts) { ?>
            <span class="me-auto small text-body-secondary" data-add-part-summary></span>
            <button type="submit" name="invoice_add_parts" class="btn btn-primary fw-bold" data-add-part-submit><i class="fas fa-check me-2"></i>Add</button>
        <?php } ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i><?= $parts ? 'Cancel' : 'Close' ?></button>
    </div>
</form>
</div>
<?php } ?>

</div>

<script>
(function () {
    var form = document.getElementById('invoiceAddTickets');
    if (!form || form.dataset.wired) {
        return;
    }
    form.dataset.wired = '1';
    var currency = <?= json_encode($currency) ?>;
    var bill = form.querySelector('[data-add-ticket-bill]');
    var lines = form.querySelector('[data-add-ticket-lines]');
    var noLines = form.querySelector('[data-add-ticket-nolines]');
    var rate = form.querySelector('[data-add-ticket-rate]');
    var tax = form.querySelector('[data-add-ticket-tax]');
    var summary = form.querySelector('[data-add-ticket-summary]');
    var submit = form.querySelector('[data-add-ticket-submit]');
    if (!bill) {
        return;
    }
    function number(value) {
        var n = Number(String(value || '').replace(/[\s,$]/g, ''));
        return isNaN(n) ? 0 : n;
    }
    function money(amount) {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: currency || 'USD' }).format(amount);
        } catch (e) {
            return amount.toFixed(2);
        }
    }
    function update() {
        var count = 0;
        var hours = 0;
        var amount = 0;
        var typed = rate.value.trim() !== '';
        form.querySelectorAll('[data-add-ticket]').forEach(function (box) {
            var row = box.closest('.list-group-item');
            var input = row.querySelector('[data-add-ticket-hours] input');
            var afterInput = row.querySelector('[data-add-ticket-after-hours] input');
            input.disabled = !bill.checked;
            if (afterInput) {
                afterInput.disabled = !bill.checked;
            }
            if (box.checked) {
                count++;
                var after = afterInput ? number(afterInput.value) : 0;
                hours += number(input.value) + after;
                // The rate typed, or the ticket's own - and after hours, its after-hours rate either way
                amount += Math.round((number(input.value) * (typed ? number(rate.value) : Number(row.getAttribute('data-rate') || 0))
                    + after * Number(row.getAttribute('data-after-rate') || 0)) * 100) / 100;
            }
        });
        lines.hidden = !bill.checked;
        lines.querySelectorAll('input, select').forEach(function (input) {
            input.disabled = !bill.checked;
        });
        noLines.hidden = bill.checked;
        var option = tax.options[tax.selectedIndex];
        amount += Math.round(amount * Number(option ? option.getAttribute('data-percent') || 0 : 0)) / 100;
        hours = Math.round(hours * 100) / 100;
        summary.textContent = count ? count + ' ticket' + (count === 1 ? '' : 's') + (bill.checked ? ' · ' + hours + ' h · ' + money(amount) : '') : 'Tick the tickets to add';
        submit.disabled = count === 0;
    }
    form.addEventListener('change', update);
    form.addEventListener('input', update);
    update();
})();
</script>

<script>
(function () {
    var form = document.getElementById('invoiceAddExpenses');
    if (!form || form.dataset.wired || !form.querySelector('[data-add-expense]')) {
        return;
    }
    form.dataset.wired = '1';
    var currency = <?= json_encode($currency) ?>;
    var tax = form.querySelector('[data-add-expense-tax]');
    var summary = form.querySelector('[data-add-expense-summary]');
    var submit = form.querySelector('[data-add-expense-submit]');
    function number(value) {
        var n = Number(String(value || '').replace(/[\s,$]/g, ''));
        return isNaN(n) ? 0 : n;
    }
    function money(amount) {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: currency || 'USD' }).format(amount);
        } catch (e) {
            return amount.toFixed(2);
        }
    }
    function update() {
        var count = 0;
        var price = 0;
        var cost = 0;
        form.querySelectorAll('[data-add-expense-row]').forEach(function (row) {
            var box = row.querySelector('[data-add-expense]');
            var input = row.querySelector('[data-add-expense-price]');
            var margin = row.querySelector('[data-add-expense-margin]');
            var p = number(input.value);
            var c = Number(row.getAttribute('data-cost'));
            input.disabled = !box.checked;
            margin.textContent = p > 0 ? Math.round((p - c) / p * 100) + '% margin' : 'no charge';
            if (box.checked) {
                count++;
                price += p;
                cost += c;
            }
        });
        var option = tax.options[tax.selectedIndex];
        price = Math.round(price * 100) / 100;
        var total = price + Math.round(price * Number(option ? option.getAttribute('data-percent') || 0 : 0)) / 100;
        summary.textContent = count ? count + ' expense' + (count === 1 ? '' : 's') + ' · ' + money(total) + (price > 0 ? ' · ' + Math.round((price - cost) / price * 100) + '% margin' : '') : 'Tick the expenses to add';
        submit.disabled = count === 0;
    }
    form.addEventListener('change', update);
    form.addEventListener('input', update);
    update();
})();
</script>

<script>
(function () {
    var form = document.getElementById('invoiceAddTrips');
    if (!form || form.dataset.wired || !form.querySelector('[data-add-trip]')) {
        return;
    }
    form.dataset.wired = '1';
    var currency = <?= json_encode($currency) ?>;
    var tax = form.querySelector('[data-add-trip-tax]');
    var summary = form.querySelector('[data-add-trip-summary]');
    var submit = form.querySelector('[data-add-trip-submit]');
    function number(value) {
        var n = Number(String(value || '').replace(/[\s,$]/g, ''));
        return isNaN(n) ? 0 : n;
    }
    function money(amount) {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: currency || 'USD' }).format(amount);
        } catch (e) {
            return amount.toFixed(2);
        }
    }
    function update() {
        var count = 0;
        var price = 0;
        form.querySelectorAll('[data-add-trip-row]').forEach(function (row) {
            var box = row.querySelector('[data-add-trip]');
            var input = row.querySelector('[data-add-trip-price]');
            input.disabled = !box.checked;
            if (box.checked) {
                count++;
                price += number(input.value);
            }
        });
        var option = tax.options[tax.selectedIndex];
        price = Math.round(price * 100) / 100;
        var total = price + Math.round(price * Number(option ? option.getAttribute('data-percent') || 0 : 0)) / 100;
        summary.textContent = count ? count + ' trip' + (count === 1 ? '' : 's') + ' · ' + money(total) : 'Tick the trips to add';
        submit.disabled = count === 0;
    }
    form.addEventListener('change', update);
    form.addEventListener('input', update);
    update();
})();

(function () {
    var form = document.getElementById('invoiceAddParts');
    if (!form || form.dataset.wired || !form.querySelector('[data-add-part]')) {
        return;
    }
    form.dataset.wired = '1';
    var currency = <?= json_encode($currency) ?>;
    var summary = form.querySelector('[data-add-part-summary]');
    var submit = form.querySelector('[data-add-part-submit]');
    function money(amount) {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: currency || 'USD' }).format(amount);
        } catch (e) {
            return amount.toFixed(2);
        }
    }
    // Each ticked one needs a price; the total is before tax, as each has its product's
    function update() {
        var count = 0;
        var total = 0;
        var unpriced = 0;
        form.querySelectorAll('[data-add-part-row]').forEach(function (row) {
            var box = row.querySelector('[data-add-part]');
            var input = row.querySelector('[data-add-part-price]');
            input.disabled = !box.checked;
            input.required = box.checked;
            if (!box.checked) {
                return;
            }
            count++;
            var each = Number(String(input.value).replace(/[\s,$]/g, ''));
            if (input.value.trim() === '' || isNaN(each)) {
                unpriced++;
                return;
            }
            total += Math.round(Number(row.getAttribute('data-qty')) * each * 100) / 100;
        });
        summary.textContent = count ? count + ' part' + (count === 1 ? '' : 's') + ' · ' + (unpriced ? unpriced + (unpriced === 1 ? ' needs' : ' need') + ' a price' : money(total) + ' before tax') : 'Tick the parts to add';
        submit.disabled = count === 0;
    }
    form.addEventListener('change', update);
    form.addEventListener('input', update);
    update();
})();
</script>

<?php
require_once '../../../includes/modal_footer.php';
