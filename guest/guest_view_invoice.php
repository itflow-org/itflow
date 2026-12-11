<?php

/*
 * An invoice as the client opens it from its link - the invoice on the
 * left, as it prints; on the right what is owed and by when, that autopay
 * pays it on its due date when it does, Pay Now when it can be paid online, the PDF, Set up autopay when the recurring
 * invoice it came from offers it, the payments made, and everything else
 * they owe with a link to each. Opening it marks a sent invoice viewed and
 * tells the agents.
 */

require_once "includes/inc_all_guest.php";

$invoice = billingRow('invoice', intval($_GET['invoice_id'] ?? 0), false);
$url_key = (string) ($_GET['url_key'] ?? '');

if (!$invoice || (string) $invoice['invoice_url_key'] === '' || !hash_equals((string) $invoice['invoice_url_key'], $url_key)) {
    echo guestDeadEndHtml('fa-file-invoice-dollar', "This invoice link isn't working", "It may have been mistyped or replaced. Ask whoever sent it for a new link.");
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
    exit();
}

// Paid long enough ago - its link has stopped working (functions/guest_link.php)
if (guestLinkExpired('invoice', $invoice['invoice_id'])) {
    echo guestLinkExpiredHtml('invoice');
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
    exit();
}

$invoice_id = intval($invoice['invoice_id']);
$client_id = intval($invoice['client_id']);
$number = billingNumber('invoice', $invoice);
$status = (string) $invoice['invoice_status'];
$currency = (string) $invoice['invoice_currency_code'];
$money = function ($amount) use ($currency) {
    return escapeHtml(billingMoney($amount, $currency));
};

billingGuestViewed('invoice', $invoice);

$items = billingItems('invoice', $invoice_id);
$totals = billingTotals('invoice', $invoice, $items);
$payments = invoicePayments($invoice_id);
$state = invoiceState($invoice, invoicePaid($invoice_id));
$company = billingCompany();
$open_invoices = billingClientOpenInvoices($client_id);
$open_total = 0;
foreach ($open_invoices as $open) {
    $open_total += floatval($open['invoice_amount']) - floatval($open['paid']);
}
$query_key = rawurlencode($url_key);

// Paying online - through Stripe, under its limit, when there is something to pay
$stripe = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT payment_provider_id, payment_provider_threshold FROM payment_providers WHERE payment_provider_active = 1 AND payment_provider_name = 'Stripe' LIMIT 1"));
$pay_url = '';
if ($stripe && invoiceCanPay($invoice, $state) && (floatval($stripe['payment_provider_threshold']) == 0 || floatval($stripe['payment_provider_threshold']) > floatval($invoice['invoice_amount']))) {
    $stripe_customer = mysqli_fetch_row(mysqli_query($mysqli, "SELECT payment_provider_client FROM client_payment_provider WHERE client_id = $client_id AND payment_provider_id = " . intval($stripe['payment_provider_id']) . " LIMIT 1"));
    $pay_url = ($stripe_customer ? 'guest_pay_invoice_stripe.php' : 'guest_pay_setup_stripe_customer.php') . "?invoice_id=$invoice_id&url_key=$query_key";
}
// The card fee on paying by card, when the client pays one (functions/billing_pay.php)
$card_fee = $pay_url ? billingCardFeeCents(intval(round($state['balance'] * 100)), billingCardFeeFor($client_id)) / 100 : 0;
// Paid by its recurring invoice's autopay on the due date - said, so it isn't paid twice, while that will go through
$autopay = $state['state'] === 'open' ? invoiceAutopay($invoice) : null;
if ($autopay && !invoiceAutopayWillPay($invoice, $autopay)) {
    $autopay = null;
}
// Autopay on, but this is past its due date - autopay only charges on the day
$autopay_missed = !$autopay && invoiceCanPay($invoice, $state) && invoiceAutopay($invoice) && !invoiceAutopayWillPay($invoice, ['problem' => '', 'failed' => null]);
// No autopay on the recurring invoice it came from - offered, to set up from here (functions/billing_pay.php)
$autopay_offer = autopayOffer($invoice);

$paper = [
    'type' => 'invoice',
    'row' => $invoice,
    'items' => $items,
    'totals' => $totals,
    'paid' => $state['paid'],
    'balance' => $state['balance'],
    'logo_url' => $company['logo_url'],
];

?>

<div class="row g-3 my-1">

    <div class="col-lg-8 itflow-paper-col">
        <?php require $_SERVER['DOCUMENT_ROOT'] . '/includes/billing_paper.php'; ?>
    </div>

    <div class="col-lg-4 d-print-none">

        <!-- What is owed, and paying it -->
        <div class="card mb-3">
            <div class="card-body">
                <?php if ($state['state'] === 'paid') { ?>
                    <div class="d-flex align-items-center gap-3">
                        <span class="itflow-asset-icon bg-success-subtle text-success-emphasis" aria-hidden="true"><i class="fas fa-check"></i></span>
                        <div>
                            <div class="fw-semibold">Paid in full</div>
                            <div class="small text-body-secondary"><?= $payments ? 'On ' . formatDate($payments[0]['payment_date']) . ' - thank you.' : 'Thank you.' ?></div>
                        </div>
                    </div>
                <?php } elseif (in_array($state['state'], ['cancelled', 'nonbillable'], true)) { ?>
                    <div class="d-flex align-items-center gap-3">
                        <span class="itflow-asset-icon bg-secondary-subtle text-secondary-emphasis" aria-hidden="true"><i class="fas fa-ban"></i></span>
                        <div>
                            <div class="fw-semibold"><?= $state['state'] === 'cancelled' ? 'Cancelled' : 'Nothing to pay' ?></div>
                            <div class="small text-body-secondary">Nothing is owed on this invoice.</div>
                        </div>
                    </div>
                <?php } else { ?>
                    <div class="itflow-billing-stat-label">Amount due</div>
                    <div class="itflow-billing-stat-value mb-1 <?= $state['state'] === 'overdue' ? 'text-danger-emphasis' : '' ?>"><?= $money($state['balance']) ?></div>
                    <div class="mb-3"><?= invoiceDuePill($state) ?: '<span class="small text-body-secondary">Due ' . formatDate($invoice['invoice_due']) . '</span>' ?></div>
                    <?php if ($autopay) { ?>
                        <div class="alert alert-success py-2 small d-flex align-items-start gap-2 mb-3">
                            <i class="<?= escapeHtml($autopay['icon']) ?> fa-fw mt-1"></i>
                            <span><?= $autopay['card'] ? 'Autopay will charge ' . escapeHtml($autopay['method']) . ($card_fee > 0 ? ' ' . $money($state['balance'] + $card_fee) . ', with a ' . $money($card_fee) . ' card fee,' : '') : 'This is paid automatically by ' . escapeHtml($autopay['method']) ?>
                                on <?= escapeHtml(date('M j', strtotime($invoice['invoice_due']))) ?> - nothing to do, unless you would rather pay now.</span>
                        </div>
                    <?php } elseif ($autopay_missed) { ?>
                        <div class="alert alert-warning py-2 small d-flex align-items-start gap-2 mb-3">
                            <i class="fas fa-exclamation-triangle fa-fw mt-1"></i>
                            <span>Autopay only charges invoices on their due date, so it won't pay this one<?= $pay_url ? ' - pay it here' : '' ?>.</span>
                        </div>
                    <?php } ?>
                    <?php if ($pay_url) { ?>
                        <a class="btn btn-success btn-lg w-100 mb-2" href="<?= escapeHtml($pay_url) ?>"><i class="fas fa-credit-card me-2"></i>Pay Now</a>
                        <div class="small text-body-secondary text-center mb-3"><i class="fas fa-lock me-1"></i>Securely, by card<?= $card_fee > 0 ? ' - plus a ' . $money($card_fee) . ' card fee' : '' ?></div>
                    <?php } ?>
                <?php } ?>
                <div class="d-flex gap-2 <?= $state['state'] === 'paid' || in_array($state['state'], ['cancelled', 'nonbillable'], true) ? 'mt-3' : '' ?>">
                    <a class="btn btn-outline-primary flex-fill" href="guest_post.php?export_invoice_pdf=<?= $invoice_id ?>&url_key=<?= $query_key ?>"><i class="fas fa-file-pdf me-2"></i>Download PDF</a>
                    <button type="button" class="btn btn-outline-secondary" onclick="window.print();" title="Print"><i class="fas fa-print"></i></button>
                </div>
            </div>
        </div>

        <?php if ($autopay_offer) { ?>
            <div class="card mb-3 border-primary-subtle" data-autopay-offer>
                <div class="card-body d-flex align-items-start gap-3">
                    <span class="itflow-asset-icon bg-primary-subtle text-primary-emphasis" aria-hidden="true"><i class="fas fa-sync-alt"></i></span>
                    <div>
                        <div class="fw-semibold">Pay automatically from now on</div>
                        <p class="small text-body-secondary mb-2">Set up autopay once, and the invoice for <?= escapeHtml($autopay_offer['title']) ?> each <?= escapeHtml($autopay_offer['period']) ?> is charged to your card on its due date<?= $autopay_offer['this_invoice'] ? ' - this one too' : '' ?>. It takes a minute, with no sign-in.</p>
                        <a class="btn btn-outline-primary btn-sm" href="guest_autopay.php?invoice_id=<?= $invoice_id ?>&url_key=<?= $query_key ?>"><i class="fas fa-sync-alt me-2"></i>Set up autopay</a>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if ($payments) { ?>
            <div class="card mb-3">
                <div class="card-header"><h3 class="card-title mb-0"><i class="fas fa-fw fa-receipt text-secondary me-2"></i>Payments</h3></div>
                <div class="list-group list-group-flush">
                    <?php foreach ($payments as $payment) { ?>
                        <div class="list-group-item d-flex justify-content-between align-items-center">
                            <div>
                                <div class="fw-semibold itflow-money"><?= escapeHtml(billingMoney($payment['payment_amount'], $payment['payment_currency_code'])) ?></div>
                                <div class="small text-body-secondary"><?= escapeHtml(implode(' · ', array_filter([$payment['payment_method'], $payment['payment_reference']]))) ?></div>
                            </div>
                            <span class="small text-body-secondary"><?= formatDate($payment['payment_date']) ?></span>
                        </div>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>

        <?php if ($open_invoices && !(count($open_invoices) === 1 && intval($open_invoices[0]['invoice_id']) === $invoice_id)) { ?>
            <!-- Everything else they owe -->
            <div class="card mb-3">
                <div class="card-header d-flex align-items-center">
                    <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-file-alt text-secondary me-2"></i>Your account</h3>
                    <span class="fw-semibold itflow-money"><?= escapeHtml(billingMoney($open_total, $currency)) ?></span>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($open_invoices as $open) {
                        $open_id = intval($open['invoice_id']);
                        $open_state = invoiceState($open, $open['paid']); ?>
                        <a class="list-group-item list-group-item-action d-flex align-items-center gap-2 <?= $open_id === $invoice_id ? 'active' : '' ?>"
                            href="guest_view_invoice.php?invoice_id=<?= $open_id ?>&url_key=<?= rawurlencode((string) $open['invoice_url_key']) ?>">
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-semibold"><?= escapeHtml($open['invoice_prefix'] . $open['invoice_number']) ?></div>
                                <div class="small text-truncate <?= $open_id === $invoice_id ? '' : 'text-body-secondary' ?>"><?= escapeHtml($open['invoice_scope']) ?: 'Dated ' . formatDate($open['invoice_date']) ?></div>
                            </div>
                            <div class="text-end">
                                <div class="itflow-money small fw-semibold"><?= escapeHtml(billingMoney($open_state['balance'], $open['invoice_currency_code'])) ?></div>
                                <?php if ($open_id !== $invoice_id) { ?><?= invoiceDuePill($open_state) ?><?php } ?>
                            </div>
                        </a>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>

        <?php if (!empty($company['company_email']) || !empty($company['phone_display'])) { ?>
            <div class="small text-body-secondary px-1">
                Questions about this invoice? Contact <?= escapeHtml($company['company_name']) ?>
                <?php if (!empty($company['company_email'])) { ?> at <a href="mailto:<?= escapeHtml($company['company_email']) ?>?subject=<?= rawurlencode("Invoice $number") ?>"><?= escapeHtml($company['company_email']) ?></a><?php } ?>
                <?php if (!empty($company['phone_display'])) { ?> or <?= escapeHtml($company['phone_display']) ?><?php } ?>.
            </div>
        <?php } ?>

    </div>
</div>

<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
