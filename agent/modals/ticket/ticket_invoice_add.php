<?php

/*
 * Invoice a ticket - its time as a line on a new draft invoice or one of the
 * client's drafts. The time logged on it (by agent), the hours that makes
 * (rounded the way Admin > Settings > Invoice says) and its rate are filled
 * in, ready to change - the rate the contract in force's, else the client's -
 * with the time worked outside business hours in hours of their own, at its
 * after-hours rate, on a line of their own. A ticket still open can be billed from
 * here too - time logged after that isn't billed. Write it (with AI, for
 * the Billing use case) says what was done in the description, from the
 * replies and notes, for the client. A new invoice's scope is the ticket's
 * reference and subject, changed on the invoice if need be. The parts used
 * on it (functions/ticket_parts.php) go on the same invoice, a line each -
 * and a ticket whose time is billed already, or isn't billable, opens here
 * for its parts alone. ?ticket_id=
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_sales', 2);

$ticket = ticketForModal($_GET['ticket_id'] ?? 0, 2);
$ticket_id = intval($ticket['ticket_id']);
$reference = ticketReference($ticket);
if (!$client_id) {
    exit(json_encode(['error' => 'Move the ticket to a client before invoicing it.']));
}
if (clientIsOwn($client_id)) {
    exit(json_encode(['error' => "It's on your own company's client record, which isn't billed."]));
}
// Its parts still to bill
$parts = array_filter(ticketPartsFor($ticket_id), function ($part) {
    return ticketPartState($part) === 'to_bill';
});

// Its time - why it can't be billed here, if it can't
$row = null;
$time_why = '';
if (intval($ticket['ticket_invoice_id'])) {
    $on = billingRow('invoice', intval($ticket['ticket_invoice_id']));
    $time_why = "$reference is already billed" . ($on ? ' on ' . billingNumber('invoice', $on) : '') . '.';
} elseif (!intval($ticket['ticket_billable'])) {
    $time_why = "$reference isn't billable - mark it billable first.";
} else {
    $unbilled = billingUnbilledTickets($client_id, [$ticket_id], true);
    $row = $unbilled[$ticket_id] ?? null;
    // All covered by a contract's prepaid hours - there is nothing to bill unless it is put back
    $prepaid_uses = !$row ? contractHoursTicketUses($ticket_id) : [];
    if ($prepaid_uses) {
        $time_why = "$reference is covered by prepaid hours on " . $prepaid_uses[0]['contract_name'] . " - put it back on the contract to bill it instead.";
    } elseif (!$row) {
        $time_why = "$reference can't be billed - it is archived.";
    }
}
if ($time_why !== '' && !$parts) {
    exit(json_encode(['error' => $time_why]));
}
$bill_time = $time_why === '';
$rules = billingTimeRules();
// Time worked outside business hours, at the after-hours rate - hours of its own
$after_field = $bill_time && $row['after_rate'] !== null && $row['after_seconds'] > 0;
$open = !in_array(intval($ticket['ticket_status']), [TICKET_STATUS_RESOLVED, TICKET_STATUS_CLOSED], true);
$currency = (string) $session_company_currency;

// The time on it, by who logged it
$agents = [];
$sql = mysqli_query($mysqli, "SELECT user_name, COUNT(*) AS entries, SUM(TIME_TO_SEC(ticket_reply_time_worked)) AS seconds FROM ticket_replies
    LEFT JOIN users ON user_id = ticket_reply_by
    WHERE ticket_reply_ticket_id = $ticket_id AND ticket_reply_archived_at IS NULL AND ticket_reply_time_worked > '00:00:00'
    GROUP BY ticket_reply_by ORDER BY seconds DESC");
while ($agent = mysqli_fetch_assoc($sql)) {
    $agents[] = $agent;
}

$drafts = [];
$sql = mysqli_query($mysqli, "SELECT invoice_id, invoice_prefix, invoice_number, invoice_scope, invoice_amount FROM invoices
    WHERE invoice_client_id = $client_id AND invoice_status = 'Draft' AND invoice_archived_at IS NULL ORDER BY invoice_date DESC, invoice_id DESC");
while ($draft = mysqli_fetch_assoc($sql)) {
    $drafts[intval($draft['invoice_id'])] = $draft;
}
$taxes = billingTaxes();
$ai_describe = aiReady('Billing');
$scope = "Ticket $reference - " . $ticket['ticket_subject'];

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-file-invoice-dollar me-2"></i>Create Invoice <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($reference) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off" id="ticketInvoiceForm">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
    <?php if ($bill_time) { ?><input type="hidden" name="bill_time" value="1"><?php } ?>

    <div class="modal-body">
        <?php if ($open && $bill_time) { ?>
            <div class="alert alert-warning small py-2">
                <i class="fas fa-exclamation-triangle me-1"></i><?= escapeHtml($reference) ?> is still open. It is billed once - time logged on it after this isn't billed.
            </div>
        <?php } ?>
        <?php if ($bill_time && intval($ticket['ticket_quote_id'] ?? 0)) { ?>
            <div class="alert alert-info small py-2">
                <i class="fas fa-comment-dollar me-1"></i>It has a quote - <a href="quote.php?quote_id=<?= intval($ticket['ticket_quote_id']) ?>">check it</a> before billing the time as well.
            </div>
        <?php } ?>

        <?php if (!$bill_time) { ?>
            <div class="alert alert-secondary small py-2">
                <i class="fas fa-info-circle me-1"></i><?= escapeHtml($time_why) ?> This bills only the parts used on it.
            </div>
        <?php } else { ?>
        <!-- The time on it -->
        <div class="d-flex flex-wrap align-items-center gap-3 p-3 mb-3 rounded bg-body-tertiary">
            <div class="me-auto">
                <div class="small text-body-secondary">Time logged</div>
                <div class="fs-5 fw-semibold"><?= $row['seconds'] ? billingDuration($row['seconds']) : 'None' ?></div>
            </div>
            <div class="small text-body-secondary flex-grow-1">
                <?php if ($agents) {
                    foreach ($agents as $agent) { ?>
                        <div><?= escapeHtml($agent['user_name'] ?: 'Someone removed') ?> - <?= billingDuration($agent['seconds']) ?> in <?= intval($agent['entries']) ?> <?= intval($agent['entries']) === 1 ? 'reply' : 'replies' ?></div>
                    <?php }
                } else { ?>
                    <div class="text-warning-emphasis">No time logged on it - type the hours to bill.</div>
                <?php } ?>
            </div>
            <div class="text-end">
                <div class="small text-body-secondary">To bill</div>
                <div class="fs-5 fw-semibold"><?= billingQuantity($row['hours']) ?> h</div>
                <?php if ($row['prepaid'] > 0) { ?>
                    <div class="small text-body-secondary" title="Prepaid hours on a contract covered part of it">less <?= escapeHtml(contractHoursText($row['prepaid'])) ?> prepaid</div>
                <?php } ?>
            </div>
        </div>
        <?php } ?>

        <div class="row g-3">
            <div class="col-12">
                <label class="form-label">Invoice</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-file-invoice-dollar"></i></span>
                    <select class="form-select select2" name="invoice_id" data-ticket-invoice-target>
                        <option value="0">A new draft invoice</option>
                        <?php foreach ($drafts as $draft_id => $draft) { ?>
                            <option value="<?= $draft_id ?>">Add to <?= escapeHtml(billingNumber('invoice', $draft)) ?><?= trim((string) $draft['invoice_scope']) !== '' ? ' - ' . escapeHtml($draft['invoice_scope']) : '' ?> (<?= escapeHtml(billingMoney($draft['invoice_amount'], $currency)) ?>)</option>
                        <?php } ?>
                    </select>
                </div>
                <!-- A new one is for the ticket - its scope can be changed on the invoice -->
                <div class="form-text" data-ticket-invoice-new>
                    <input type="hidden" name="scope" value="<?= escapeHtml($scope) ?>">
                    Its scope is <?= escapeHtml($scope) ?> - change it on the invoice.
                </div>
            </div>
            <div class="col-sm-6" data-ticket-invoice-new>
                <label class="form-label">Invoice date <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-calendar"></i></span>
                    <input type="date" class="form-control" name="date" max="2999-12-31" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>
            <div class="col-sm-6" data-ticket-invoice-new>
                <label class="form-label">Category <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                    <select class="form-select select2" name="category" required>
                        <option value="">- Select a category -</option>
                        <?= categoryOptionsHtml('Income') ?>
                    </select>
                    <?= categoryAddButtonHtml('Income') ?>
                </div>
            </div>
            <?php if ($bill_time) { ?>
            <div class="col-12">
                <label class="form-label">Line <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-cube"></i></span>
                    <input type="text" class="form-control" name="item_name" maxlength="200" value="<?= escapeHtml($rules['item_name']) ?>" required>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label">Description</label>
                <div class="input-group">
                    <span class="input-group-text align-items-start pt-2"><i class="fas fa-fw fa-align-left"></i></span>
                    <textarea class="form-control" name="item_description" rows="<?= $ai_describe ? 3 : 2 ?>" data-ticket-invoice-description><?= escapeHtml(billingTimeDescription($row)) ?></textarea>
                    <?php if ($ai_describe) { ?>
                        <button type="button" class="btn btn-outline-secondary" data-ticket-invoice-ai title="Say what was done, from the replies and notes - for the client"><i class="fas fa-fw fa-magic"></i><span class="d-none d-sm-inline ms-1">Write It</span></button>
                    <?php } ?>
                </div>
                <?php if ($ai_describe) { ?>
                    <div class="form-text" data-ticket-invoice-ai-said>Write it - AI says what was done, from the replies and notes, for the client to read.</div>
                <?php } ?>
            </div>
            <div class="col-sm-4">
                <label class="form-label">Hours <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-clock"></i></span>
                    <input type="text" class="form-control text-end" name="qty" inputmode="decimal" value="<?= billingQuantity($row['hours'] - $row['after_hours']) ?>" required data-ticket-invoice-hours>
                </div>
                <div class="form-text">Rounded <?= escapeHtml(billingTimeRulesText($rules)) ?>.</div>
            </div>
            <div class="col-sm-4">
                <label class="form-label">Rate <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                    <input type="text" class="form-control text-end" name="price" inputmode="decimal" value="<?= number_format($row['rate'], 2, '.', '') ?>" required data-ticket-invoice-rate>
                </div>
                <div class="form-text" data-ticket-invoice-rate-note><?= $row['rate'] > 0 || !$row['default_rate'] ? ($row['default_rate'] ? 'The default rate - no contract in force sets one.' : escapeHtml(ucfirst($row['rate_note'])) . '.') : 'No rate - no contract in force sets one, and there is no default.' ?></div>
            </div>
            <div class="col-sm-4">
                <label class="form-label">Tax</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                    <select class="form-select select2" name="tax_id" data-ticket-invoice-tax>
                        <?= taxOptionsHtml($taxes, taxDefaultFor($client_id, 'time')) ?>
                    </select>
                </div>
            </div>
            <?php if ($after_field) { ?>
                <div class="col-sm-4">
                    <label class="form-label">After hours</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-moon"></i></span>
                        <input type="text" class="form-control text-end" name="after_qty" inputmode="decimal" value="<?= billingQuantity($row['after_hours']) ?>" data-ticket-invoice-after-hours data-after-rate="<?= floatval($row['after_rate']) ?>">
                    </div>
                </div>
                <div class="col-sm-8 d-flex align-items-sm-end">
                    <div class="form-text mb-sm-2"><?= billingDuration($row['after_seconds']) ?> worked outside business hours, going by each note's start and end - on a line of its own at <?= escapeHtml(billingMoney($row['after_rate'], $currency)) ?>/hr, <?= escapeHtml($row['after_rate_note']) ?>.</div>
                </div>
            <?php } ?>
            <?php } ?>
        </div>
        <?php if ($bill_time) { ?>
            <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top">
                <span class="text-body-secondary">The <?= $parts || $after_field ? 'time' : 'line' ?> comes to</span>
                <span class="fs-5 fw-semibold itflow-money" data-ticket-invoice-total></span>
            </div>
        <?php } ?>

        <?php if ($parts) { ?>
            <!-- The parts used on it - a line each, at its product's tax -->
            <div class="mt-3 pt-3 border-top">
                <h6 class="fw-semibold mb-2"><i class="fas fa-fw fa-box-open text-secondary me-1"></i>Parts <span class="fw-normal small text-body-secondary ms-1">a line each - a product that tracks stock comes off the shelf</span></h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light">
                        <tr>
                            <th class="checkbox-column"><div class="form-check"><input class="form-check-input" type="checkbox" checked data-ticket-invoice-part-all title="Tick or untick them all" aria-label="All parts"></div></th>
                            <th>Part</th>
                            <th class="text-end">How many</th>
                            <th class="text-end" style="width: 9rem;">Price each</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($parts as $part_id => $part) {
                            $on_hand = intval($part['product_track_stock']) === 1 ? productOnHand($part['ticket_part_product_id']) : null; ?>
                            <tr data-ticket-invoice-part-row data-qty="<?= floatval($part['ticket_part_quantity']) ?>">
                                <td class="checkbox-column"><div class="form-check"><input class="form-check-input" type="checkbox" name="part_ids[]" value="<?= $part_id ?>" checked data-ticket-invoice-part aria-label="Bill <?= escapeHtml($part['ticket_part_name']) ?>"></div></td>
                                <td class="min-w-0">
                                    <div><?= escapeHtml($part['ticket_part_name']) ?></div>
                                    <?php if ($part['asset_name'] || $on_hand !== null) { ?>
                                        <div class="small text-body-secondary">
                                            <?= escapeHtml(implode(' · ', array_filter([$part['asset_name'] ? 'For ' . $part['asset_name'] : '']))) ?>
                                            <?php if ($on_hand !== null) { ?>
                                                <span class="<?= $on_hand < floatval($part['ticket_part_quantity']) ? 'text-danger-emphasis' : '' ?>"><?= $part['asset_name'] ? ' · ' : '' ?><?= escapeHtml(billingQuantity($on_hand)) ?> in stock</span>
                                            <?php } ?>
                                        </div>
                                    <?php } ?>
                                </td>
                                <td class="text-end text-nowrap"><?= escapeHtml(billingQuantity($part['ticket_part_quantity'])) ?></td>
                                <td class="text-end">
                                    <input type="text" class="form-control form-control-sm text-end" name="part_price[<?= $part_id ?>]" inputmode="decimal" data-ticket-invoice-part-price
                                        value="<?= $part['ticket_part_price'] === null ? '' : number_format(floatval($part['ticket_part_price']), 2, '.', '') ?>" placeholder="No price yet" <?= $part['ticket_part_price'] === null ? 'required' : '' ?>>
                                </td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-2">
                    <span class="text-body-secondary">The parts come to, before tax</span>
                    <span class="fw-semibold itflow-money" data-ticket-invoice-parts-total></span>
                </div>
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_invoice_from_ticket" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i><span data-ticket-invoice-label>Make Invoice</span></button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<script>
(function () {
    var form = document.getElementById('ticketInvoiceForm');
    if (!form || form.dataset.wired) {
        return;
    }
    form.dataset.wired = '1';
    var currency = <?= json_encode($currency) ?>;
    var target = form.querySelector('[data-ticket-invoice-target]');
    var hours = form.querySelector('[data-ticket-invoice-hours]');
    var afterHours = form.querySelector('[data-ticket-invoice-after-hours]');
    var rate = form.querySelector('[data-ticket-invoice-rate]');
    var tax = form.querySelector('[data-ticket-invoice-tax]');
    var total = form.querySelector('[data-ticket-invoice-total]');
    var label = form.querySelector('[data-ticket-invoice-label]');
    function number(value) {
        var text = String(value || '').replace(/[\s,$]/g, '');
        return text === '' ? NaN : Number(text);
    }
    function money(amount) {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: currency || 'USD' }).format(amount);
        } catch (e) {
            return amount.toFixed(2);
        }
    }
    function update() {
        var making = target.value === '0';
        form.querySelectorAll('[data-ticket-invoice-new]').forEach(function (section) {
            section.hidden = !making;
            section.querySelectorAll('input, select').forEach(function (input) {
                input.disabled = !making;
            });
        });
        label.textContent = making ? 'Make Invoice' : 'Add to Invoice';

        // The parts ticked - each needs a price, and one not ticked isn't sent
        var partsTotal = form.querySelector('[data-ticket-invoice-parts-total]');
        if (partsTotal) {
            var sum = 0;
            var bad = false;
            form.querySelectorAll('[data-ticket-invoice-part-row]').forEach(function (row) {
                var pick = row.querySelector('[data-ticket-invoice-part]');
                var price = row.querySelector('[data-ticket-invoice-part-price]');
                price.disabled = !pick.checked;
                price.required = pick.checked && price.value.trim() === '';
                if (!pick.checked) {
                    return;
                }
                var each = number(price.value);
                if (isNaN(each)) {
                    bad = true;
                    return;
                }
                sum += Math.round(Number(row.getAttribute('data-qty')) * each * 100) / 100;
            });
            partsTotal.textContent = bad ? 'Needs a price' : money(sum);
        }

        if (!hours) {
            return;
        }
        var h = number(hours.value);
        var r = number(rate.value);
        // After hours at its after-hours rate, whatever the rate typed
        var a = afterHours ? (afterHours.value.trim() === '' ? 0 : number(afterHours.value)) : 0;
        if (isNaN(h) || isNaN(r) || isNaN(a)) {
            total.textContent = 'Not a number';
            return;
        }
        var option = tax.options[tax.selectedIndex];
        var amount = Math.round((h * r + a * (afterHours ? Number(afterHours.getAttribute('data-after-rate')) : 0)) * 100) / 100;
        amount += Math.round(amount * Number(option ? option.getAttribute('data-percent') || 0 : 0)) / 100;
        total.textContent = money(amount);
    }
    var allParts = form.querySelector('[data-ticket-invoice-part-all]');
    if (allParts) {
        allParts.addEventListener('change', function () {
            form.querySelectorAll('[data-ticket-invoice-part]').forEach(function (pick) {
                pick.checked = allParts.checked;
            });
        });
    }
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();

    // Write it - the work done, from the replies and notes, in place of the description
    var ai = form.querySelector('[data-ticket-invoice-ai]');
    if (ai) {
        var description = form.querySelector('[data-ticket-invoice-description]');
        var said = form.querySelector('[data-ticket-invoice-ai-said]');
        var before = null;
        ai.addEventListener('click', function () {
            ai.disabled = true;
            said.className = 'form-text';
            said.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>AI is reading the ticket...';
            fetch('/agent/ajax.php?ai_ticket_invoice_description', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                credentials: 'same-origin',
                body: new URLSearchParams({ ticket_id: form.querySelector('[name="ticket_id"]').value }).toString()
            })
                .then(function (response) {
                    return response.json().catch(function () {
                        throw new Error('');
                    });
                })
                .then(function (answer) {
                    if (answer.error || !answer.text) {
                        throw new Error(answer.error || '');
                    }
                    if (before === null) {
                        before = description.value;
                    }
                    description.value = answer.text;
                    description.rows = Math.min(8, answer.text.split('\n').length + 1);
                    said.textContent = 'Written by AI from the replies and notes - check it before billing. ';
                    var undo = document.createElement('a');
                    undo.href = '#';
                    undo.textContent = 'Put back what was there';
                    undo.setAttribute('data-ticket-invoice-ai-undo', '');
                    undo.addEventListener('click', function (e) {
                        e.preventDefault();
                        description.value = before;
                        description.rows = 3;
                        before = null;
                        said.textContent = 'Put back.';
                    });
                    said.appendChild(undo);
                })
                .catch(function (error) {
                    said.className = 'form-text text-danger-emphasis';
                    said.textContent = error && error.message ? error.message : 'Could not write it - try again.';
                })
                .then(function () {
                    ai.disabled = false;
                });
        });
    }
})();
</script>

<?php
require_once '../../../includes/modal_footer.php';
