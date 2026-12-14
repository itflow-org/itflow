<?php
/*
 * Client Portal
 * A recurring invoice - what it bills each month, quarter or year, line by
 * line, when the next invoice comes, autopay for it, and the invoices it
 * has made. What is past due from it autopay won't pay: turning autopay on
 * offers to pay it now too, and with autopay on it says so (autopayPastDue()).
 *
 * SCOPING: it must be the session's client's, and active.
 */

header("Content-Security-Policy: default-src 'self'");

require_once "includes/inc_all.php";

portalBillingGate();

$recurring = billingRow('recurring', intval($_GET['id'] ?? 0), false);
if (!$recurring || intval($recurring['client_id']) !== $session_client_id || intval($recurring['recurring_invoice_status']) !== 1) { ?>
    <a class="itflow-portal-back" href="recurring_invoices.php"><i class="fas fa-chevron-left"></i>Recurring Invoices</a>
    <section class="itflow-portal-panel">
        <?= emptyStateHtml(['title' => "That recurring invoice isn't here", 'text' => 'It may have ended, or the link is not quite right.', 'icon' => 'fa-redo-alt', 'filtered' => false,
            'actions' => [['label' => 'Recurring Invoices', 'href' => 'recurring_invoices.php', 'icon' => 'fa-arrow-left']]]) ?>
    </section>
    <?php
    require_once "includes/footer.php";
    exit;
}

$recurring_id = intval($recurring['recurring_invoice_id']);
$currency = (string) $recurring['recurring_invoice_currency_code'];
$title = trim((string) $recurring['recurring_invoice_scope']) !== '' ? $recurring['recurring_invoice_scope'] : billingNumber('recurring', $recurring);
$items = billingItems('recurring', $recurring_id);
$totals = billingTotals('recurring', $recurring, $items);
$company = billingCompany();
$cards_on = billingStripeProvider() !== null;
$cards = $cards_on ? billingSavedCards($session_client_id) : [];
$usable = array_filter($cards, function ($card) {
    return !$card['card']['expired'];
});
$autopay = intval($recurring['recurring_payment_saved_payment_id']);
$past_due = $cards_on ? autopayPastDue($recurring) : null;
// Turning autopay on with something past due takes a button, so the box to pay it too can be ticked first
$with_past_due = $past_due && !$autopay && $usable;
$fee_rates = $cards_on ? billingCardFeeFor($session_client_id) : null;
$made = array_filter(recurringInvoiceGenerated($recurring_id, 8), function ($row) {
    return $row['invoice_status'] !== 'Draft';
});

$paper = [
    'type' => 'recurring',
    'row' => $recurring,
    'items' => $items,
    'totals' => $totals,
    'logo_url' => $company['logo_url'],
    'client' => true,
];
?>

<a class="itflow-portal-back" href="recurring_invoices.php"><i class="fas fa-chevron-left"></i>Recurring Invoices</a>

<div class="itflow-portal-page-head">
    <div>
        <h1><?= escapeHtml($title) ?></h1>
        <p><?= escapeHtml(recurringInvoiceFrequencies()[$recurring['recurring_invoice_frequency']] ?? ucfirst((string) $recurring['recurring_invoice_frequency'])) ?> · <?= escapeHtml(billingNumber('recurring', $recurring)) ?></p>
    </div>
</div>

<div class="row g-4">

    <div class="col-lg-4 order-lg-2">

        <section class="itflow-portal-panel mb-4">
            <div class="itflow-portal-panel-body">
                <div class="itflow-billing-stat-label">Each <?= escapeHtml(recurringInvoicePeriodWord($recurring['recurring_invoice_frequency'])) ?></div>
                <div class="itflow-portal-big-amount itflow-money"><?= escapeHtml(billingMoney($recurring['recurring_invoice_amount'], $currency)) ?></div>
                <p class="small text-body-secondary mb-0">The next invoice comes <?= escapeHtml(date('M j, Y', strtotime($recurring['recurring_invoice_next_date']))) ?>.</p>
            </div>
            <?php if ($cards_on) { ?>
                <div class="itflow-portal-panel-body border-top">
                    <form action="post.php" method="post">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <input type="hidden" name="set_recurring_payment" value="1">
                        <input type="hidden" name="recurring_invoice_id" value="<?= $recurring_id ?>">
                        <label class="form-label fw-semibold" for="autopayCard">Autopay</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-credit-card"></i></span>
                            <select class="form-select select2" id="autopayCard" name="saved_payment_id"<?= $with_past_due ? '' : ' data-autosubmit' ?><?= !$usable && !$autopay ? ' disabled' : '' ?>>
                                <?php if (!$with_past_due) { ?>
                                    <option value="0">Off - I'll pay each invoice</option>
                                <?php } ?>
                                <?php foreach ($cards as $card) {
                                    if ($card['card']['expired'] && intval($card['saved_payment_id']) !== $autopay) {
                                        continue;
                                    } ?>
                                    <option value="<?= intval($card['saved_payment_id']) ?>"<?= intval($card['saved_payment_id']) === $autopay ? ' selected' : '' ?>>Pay with <?= escapeHtml($card['card']['label']) ?><?= $card['card']['expired'] ? ' (expired)' : '' ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="form-text">
                            <?php if ($usable) { ?>
                                Charged on each invoice's due date, with a receipt by email.<?php if ($fee_rates) { ?> Each charge has a card fee added: <?= escapeHtml(billingCardFeeTerms($fee_rates, $currency)) ?>.<?php } ?>
                            <?php } else { ?>
                                <a href="saved_payment_methods.php">Add a card</a> to have these paid automatically.
                            <?php } ?>
                        </div>
                        <?php if ($with_past_due) { ?>
                            <?= autopayPastDueCheckHtml($past_due, 'autopayPastDue') ?>
                            <button type="submit" class="btn btn-primary w-100 mt-3"><i class="fas fa-sync-alt me-2"></i>Turn On Autopay</button>
                        <?php } elseif ($past_due && $autopay) { ?>
                            <div class="itflow-portal-note mt-3">
                                <i class="fas fa-exclamation-triangle fa-fw text-warning"></i>
                                <span><?= escapeHtml(implode(', ', $past_due['numbers'])) ?> <?= count($past_due['numbers']) === 1 ? 'is' : 'are' ?> past due, and autopay only charges invoices on their due date. <a href="unpaid_invoices.php?select=<?= escapeHtml(implode(',', array_keys($past_due['cents']))) ?>">Pay <?= count($past_due['numbers']) === 1 ? 'it' : 'them' ?> now</a></span>
                            </div>
                        <?php } ?>
                    </form>
                </div>
            <?php } ?>
        </section>

        <section class="itflow-portal-panel mb-4">
            <div class="itflow-portal-panel-head">
                <h2><i class="fas fa-file-invoice-dollar"></i>Invoices from it</h2>
            </div>
            <?php if (!$made) { ?>
                <?= emptyStateHtml(['title' => 'None yet', 'text' => 'The first one comes ' . escapeHtml(date('M j, Y', strtotime($recurring['recurring_invoice_next_date']))) . '.', 'icon' => 'fa-file-invoice-dollar', 'filtered' => false]) ?>
            <?php } else { ?>
                <ul class="itflow-portal-list">
                    <?php foreach ($made as $row) {
                        $state = portalInvoiceState($row, $row['paid']); ?>
                        <li>
                            <a class="itflow-portal-todo" href="invoice.php?id=<?= intval($row['invoice_id']) ?>">
                                <span class="itflow-portal-todo-main">
                                    <div><?= escapeHtml($row['invoice_prefix'] . $row['invoice_number']) ?></div>
                                    <div><?= escapeHtml(date('M j, Y', strtotime($row['invoice_date']))) ?> · <?= escapeHtml(billingMoney($row['invoice_amount'], $row['invoice_currency_code'])) ?></div>
                                </span>
                                <?= portalStateBadge($state) ?>
                            </a>
                        </li>
                    <?php } ?>
                </ul>
            <?php } ?>
        </section>

        <p class="small text-body-secondary px-1">
            Something to change? <a href="<?= escapeHtml(portalAskUrl("Change to $title")) ?>">Ask us</a><?php if (!empty($company['phone_display'])) { ?> or call <?= escapeHtml($company['phone_display']) ?><?php } ?>.
        </p>

    </div>

    <div class="col-lg-8 order-lg-1 itflow-paper-col">
        <?php require $_SERVER['DOCUMENT_ROOT'] . '/includes/billing_paper.php'; ?>
    </div>

</div>

<?php
require_once "includes/footer.php";
