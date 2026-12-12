<?php

/*
 * Bill Phase - a phase's billable tickets that are done and on no invoice,
 * at the hours their time comes to (billingUnbilledTickets()), on an invoice
 * for each of their clients - one line for the phase, or one a ticket.
 */

require_once '../../../includes/modal_header.php';

[$phase, $project] = projectPhaseForModal($_GET['id'] ?? 0, 1);
if (!projectPhaseCanBill()) {
    echo json_encode(['error' => 'Billing a phase takes Sales at Modify, with invoicing switched on.']);
    exit;
}
$phase_id = intval($phase['project_phase_id']);
$clients = projectPhaseUnbilled($phase);
$stats = projectPhaseStats($project['project_id'])[$phase_id] ?? ['open' => 0];
$one_client = count($clients) === 1 ? reset($clients) : null;
$total_hours = array_sum(array_column($clients, 'hours'));
$total_value = array_sum(array_column($clients, 'value'));
$tax_client = $one_client ? intval(array_key_first($clients)) : 0;

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-file-invoice-dollar me-2"></i>Bill Phase <span class="fw-normal text-white-50 ms-1"><?= escapeHtml(projectReference($project)) ?> &middot; <?= escapeHtml(projectPhaseLabel($phase)) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="phase_id" value="<?= $phase_id ?>">
    <div class="modal-body">
        <?php if (!$clients) { ?>
            <div class="text-body-secondary">
                Nothing to bill - its billable tickets are on an invoice already, or none is resolved or closed yet.
                <?php if ($stats['open']) { ?><?= $stats['open'] ?> of its tickets <?= $stats['open'] === 1 ? 'is' : 'are' ?> still open.<?php } ?>
            </div>
        <?php } else { ?>
            <?php foreach ($clients as $client_id => $client) { ?>
                <div class="small fw-semibold text-body-secondary text-uppercase mb-1" data-phase-bill-client="<?= intval($client_id) ?>"><?= escapeHtml($client['client_name']) ?></div>
                <div class="table-responsive mb-3">
                    <table class="table table-sm align-middle mb-0">
                        <tbody>
                        <?php foreach ($client['tickets'] as $ticket_id => $ticket) { ?>
                            <tr data-phase-bill-ticket="<?= intval($ticket_id) ?>">
                                <td class="min-w-0">
                                    <span class="font-monospace small"><?= escapeHtml($ticket['ticket_prefix'] . $ticket['ticket_number']) ?></span>
                                    <span class="text-truncate"><?= escapeHtml($ticket['ticket_subject']) ?></span>
                                </td>
                                <td class="text-end text-nowrap small"><?= billingQuantity($ticket['hours']) ?> h <span class="text-body-secondary">&times; <?= billingMoney($ticket['rate']) ?></span></td>
                                <td class="text-end text-nowrap"><?= billingMoney($ticket['value']) ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
            <div class="d-flex justify-content-between border-top pt-2 mb-3 fw-semibold">
                <span><?= billingQuantity($total_hours) ?> h<?= count($clients) > 1 ? ', ' . count($clients) . ' clients - an invoice each' : '' ?></span>
                <span><?= billingMoney($total_value) ?></span>
            </div>
            <?php if ($stats['open']) { ?>
                <div class="alert alert-info small py-2">Its <?= $stats['open'] ?> open ticket<?= $stats['open'] === 1 ? ' is' : 's are' ?> left for later - only tickets that are done go on.</div>
            <?php } ?>

            <div class="mb-3">
                <label class="form-label">Lines</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-list"></i></span>
                    <select class="form-select select2" name="lines">
                        <option value="phase">One line for the phase - "<?= escapeHtml($phase['project_phase_name']) ?>", its tickets listed</option>
                        <option value="tickets">A line for each ticket</option>
                    </select>
                </div>
            </div>
            <?php if ($one_client) { ?>
                <div class="mb-3">
                    <label class="form-label">Invoice</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-file-invoice-dollar"></i></span>
                        <select class="form-select select2" name="invoice_id">
                            <option value="0">A new draft invoice</option>
                            <?php foreach ($one_client['drafts'] as $draft_id => $draft) { ?>
                                <option value="<?= intval($draft_id) ?>">Add to <?= escapeHtml(billingNumber('invoice', $draft)) ?><?= trim((string) $draft['invoice_scope']) !== '' ? ' - ' . escapeHtml($draft['invoice_scope']) : '' ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
            <?php } ?>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label">Invoice date <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-calendar"></i></span>
                        <input type="date" class="form-control" name="date" max="2999-12-31" value="<?= date('Y-m-d') ?>" required>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Category <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                        <select class="form-select select2" name="category" required>
                            <option value="">- Select a category -</option>
                            <?= categoryOptionsHtml('Income') ?>
                        </select>
                    </div>
                </div>
            </div>
            <div class="mb-0">
                <label class="form-label">Tax</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                    <select class="form-select select2" name="tax_id">
                        <?= taxOptionsHtml(billingTaxes(), TAX_USUAL, $one_client ? "The client's usual rate for time" : "Each client's usual rate for time", $tax_client ? floatval(taxRow(taxDefaultFor($tax_client, 'time'))['tax_percent'] ?? 0) : 0) ?>
                    </select>
                </div>
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <?php if ($clients) { ?>
            <button type="submit" name="bill_project_phase" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Bill <?= billingMoney($total_value) ?></button>
        <?php } ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i><?= $clients ? 'Cancel' : 'Close' ?></button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
