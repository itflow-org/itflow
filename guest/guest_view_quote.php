<?php

/*
 * A quote as the client opens it from its link - the quote on the left, as
 * it prints; on the right what it comes to (up front, and each month,
 * quarter or year for its recurring lines), how long it is good for, and
 * Accept and Decline while it waits for an answer - accepting is signing it,
 * in a window with the signing pad (includes/contract_signature_pad.php).
 * Once accepted, the client can send back a purchase order. Opening it marks
 * a sent quote viewed and tells the agents.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/guest/includes/inc_all_guest.php';

$quote = billingRow('quote', intval($_GET['quote_id'] ?? 0), false);
$url_key = (string) ($_GET['url_key'] ?? '');

if (!$quote || (string) $quote['quote_url_key'] === '' || !hash_equals((string) $quote['quote_url_key'], $url_key)) {
    echo guestDeadEndHtml('fa-comment-dollar', "This quote link isn't working", "It may have been mistyped or replaced. Ask whoever sent it for a new link.");
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
    exit();
}

// Answered, or ran out, long enough ago - its link has stopped working (functions/guest_link.php)
if (guestLinkExpired('quote', $quote['quote_id'])) {
    echo guestLinkExpiredHtml('quote');
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
    exit();
}

$quote_id = intval($quote['quote_id']);
$number = billingNumber('quote', $quote);
$status = (string) $quote['quote_status'];
$currency = (string) $quote['quote_currency_code'];

billingGuestViewed('quote', $quote);

$items = billingItems('quote', $quote_id);
$totals = billingTotals('quote', $quote, $items);
$company = billingCompany();
$expired = quoteExpired($quote);
$awaiting = in_array($status, ['Sent', 'Viewed'], true) && !$expired;
$query_key = rawurlencode($url_key);
$days_left = intval(round((strtotime((string) $quote['quote_expire']) - strtotime(date('Y-m-d'))) / 86400));

$paper = [
    'type' => 'quote',
    'row' => $quote,
    'items' => $items,
    'totals' => $totals,
];

// Accepting is signing - the pad, and what the quote says as it is open
$signing = $awaiting && quoteSignaturesReady();
$signature_pad = [
    'id' => 'quoteSign',
    'agree' => 'I have read this quote and accept it for ' . $quote['client_name'] . ', and agree to signing it electronically',
];

?>

<div class="row g-3 my-1">

    <div class="col-lg-8 itflow-paper-col">
        <?php require $_SERVER['DOCUMENT_ROOT'] . '/includes/billing_paper.php'; ?>
    </div>

    <div class="col-lg-4 d-print-none">

        <div class="card mb-3">
            <div class="card-body">
                <?php if ($totals['recurring']) { ?>
                    <div class="d-flex flex-wrap gap-4 mb-3">
                        <?php foreach ($totals['groups'] as $frequency => $group) {
                            if ($frequency === '' && !$group['items'] && $group['discount'] == 0) {
                                continue;
                            } ?>
                            <div>
                                <div class="itflow-billing-stat-label"><?= $frequency === '' ? 'Up front' : escapeHtml($group['label']) ?></div>
                                <div class="itflow-billing-stat-value"><?= escapeHtml(billingMoney($group['total'], $currency)) ?></div>
                            </div>
                        <?php } ?>
                    </div>
                <?php } else { ?>
                    <div class="itflow-billing-stat-label">Quote total</div>
                    <div class="itflow-billing-stat-value mb-3"><?= escapeHtml(billingMoney($totals['total'], $currency)) ?></div>
                <?php } ?>

                <?php if ($awaiting) { ?>
                    <p class="small text-body-secondary mb-3">
                        Good until <?= formatDate($quote['quote_expire']) ?><?= $days_left === 0 ? ' - today is the last day' : ' - ' . $days_left . ' day' . ($days_left === 1 ? '' : 's') . ' left' ?>.
                        Let us know whether to go ahead.
                    </p>
                    <?php /* Buttons that post, not links - a mail scanner or link preview opening links on the page must not answer the quote */ ?>
                    <form class="d-grid gap-2 mb-3" action="guest_post.php" method="post">
                        <input type="hidden" name="quote_id" value="<?= $quote_id ?>">
                        <input type="hidden" name="url_key" value="<?= escapeHtml($url_key) ?>">
                        <?php if ($signing) { ?>
                            <button type="button" class="btn btn-success btn-lg" data-bs-toggle="modal" data-bs-target="#acceptQuoteModal">
                                <i class="fas fa-file-signature me-2"></i>Accept and Sign
                            </button>
                        <?php } else { ?>
                            <button type="submit" name="accept_quote" value="1" class="btn btn-success btn-lg confirm-link"
                                data-confirm-title="Accept <?= escapeHtml($number) ?>?" data-confirm-text="<?= $totals['recurring'] ? 'That is ' . escapeHtml(quoteAmountText($totals['groups'], $currency)) . '. ' : '' ?>We'll be told straight away and be in touch to get started." data-confirm-button="Accept">
                                <i class="fas fa-thumbs-up me-2"></i>Accept
                            </button>
                        <?php } ?>
                        <button type="submit" name="decline_quote" value="1" class="btn btn-outline-danger confirm-link"
                            data-confirm-title="Decline <?= escapeHtml($number) ?>?" data-confirm-text="We'll be told. If something needs changing, a reply to our email gets you a new quote." data-confirm-button="Decline">
                            <i class="fas fa-thumbs-down me-2"></i>Decline
                        </button>
                    </form>
                <?php } elseif ($expired) { ?>
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <span class="itflow-asset-icon bg-warning-subtle text-warning-emphasis" aria-hidden="true"><i class="fas fa-hourglass-end"></i></span>
                        <div>
                            <div class="fw-semibold">This quote has run out</div>
                            <div class="small text-body-secondary">It was good until <?= formatDate($quote['quote_expire']) ?> - ask us for an updated one.</div>
                        </div>
                    </div>
                <?php } elseif (in_array($status, ['Accepted', 'Invoiced'], true)) { ?>
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <span class="itflow-asset-icon bg-success-subtle text-success-emphasis" aria-hidden="true"><i class="fas fa-check"></i></span>
                        <div>
                            <div class="fw-semibold">Accepted - thank you</div>
                            <div class="small text-body-secondary">
                                <?php if (!empty($quote['quote_signed_at'])) { ?>Signed by <?= escapeHtml($quote['quote_signed_name']) ?> <?= escapeHtml(date('M j, Y', strtotime($quote['quote_signed_at']))) ?>. <?php } ?>
                                We'll be in touch to get started.
                            </div>
                        </div>
                    </div>
                    <?php if ($status === 'Accepted') { ?>
                        <button type="button" class="btn btn-outline-success w-100 mb-3" data-bs-toggle="modal" data-bs-target="#uploadFileModal">
                            <i class="fas fa-file-upload me-2"></i>Send a Purchase Order
                        </button>
                    <?php } ?>
                <?php } elseif ($status === 'Declined') { ?>
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <span class="itflow-asset-icon bg-secondary-subtle text-secondary-emphasis" aria-hidden="true"><i class="fas fa-times"></i></span>
                        <div>
                            <div class="fw-semibold">Declined</div>
                            <div class="small text-body-secondary">If something needs changing, let us know and we'll send a new one.</div>
                        </div>
                    </div>
                <?php } else { ?>
                    <p class="small text-body-secondary mb-3">This quote is still being put together and may change.</p>
                <?php } ?>

                <div class="d-flex gap-2">
                    <a class="btn btn-outline-primary flex-fill" href="guest_post.php?export_quote_pdf=<?= $quote_id ?>&url_key=<?= $query_key ?>"><i class="fas fa-file-pdf me-2"></i>Download PDF</a>
                    <button type="button" class="btn btn-outline-secondary" onclick="window.print();" title="Print"><i class="fas fa-print"></i></button>
                </div>
            </div>
        </div>

        <?php if (!empty($company['company_email']) || !empty($company['phone_display'])) { ?>
            <div class="small text-body-secondary px-1">
                Questions about this quote? Contact <?= escapeHtml($company['company_name']) ?>
                <?php if (!empty($company['company_email'])) { ?> at <a href="mailto:<?= escapeHtml($company['company_email']) ?>?subject=<?= rawurlencode("Quote $number") ?>"><?= escapeHtml($company['company_email']) ?></a><?php } ?>
                <?php if (!empty($company['phone_display'])) { ?> or <?= escapeHtml($company['phone_display']) ?><?php } ?>.
            </div>
        <?php } ?>

    </div>
</div>

<?php if ($signing) { ?>
    <!-- Accepting is signing it -->
    <div class="modal fade" id="acceptQuoteModal" tabindex="-1" aria-labelledby="acceptQuoteTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" action="guest_post.php" method="post" autocomplete="off">
                <input type="hidden" name="quote_id" value="<?= $quote_id ?>">
                <input type="hidden" name="url_key" value="<?= escapeHtml($url_key) ?>">
                <input type="hidden" name="quote_hash" value="<?= escapeHtml(quoteSignHash($quote, $items)) ?>">
                <div class="modal-header bg-dark">
                    <h5 class="modal-title" id="acceptQuoteTitle"><i class="fas fa-fw fa-file-signature me-2"></i>Accept and Sign <?= escapeHtml($number) ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3">
                        That is <strong><?= escapeHtml($totals['recurring'] ? quoteAmountText($totals['groups'], $currency) : billingMoney($totals['total'], $currency)) ?></strong>.
                        Sign below to accept it - we'll be told straight away and be in touch to get started.
                    </p>
                    <div class="mb-3">
                        <label class="form-label" for="acceptNote">A note for us</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-comment"></i></span>
                            <textarea class="form-control" id="acceptNote" name="note" rows="2" maxlength="2000" placeholder="Optional - a PO number, when to start, who to talk to"></textarea>
                        </div>
                    </div>
                    <?php require $_SERVER['DOCUMENT_ROOT'] . '/includes/contract_signature_pad.php'; ?>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="accept_quote" value="1" class="btn btn-success fw-bold"><i class="fas fa-file-signature me-2"></i>Accept and Sign</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
                </div>
            </form>
        </div>
    </div>
    <script src="<?= staticFileUrl('/js/signature_pad.js') ?>"></script>
<?php } ?>

<?php if ($status === 'Accepted') { ?>
    <!-- A purchase order, back to us -->
    <div class="modal fade" id="uploadFileModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-dark">
                    <h5 class="modal-title"><i class="fas fa-fw fa-file-upload me-2"></i>Send a Purchase Order</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form action="guest_post.php" method="post" enctype="multipart/form-data" autocomplete="off">
                    <input type="hidden" name="quote_id" value="<?= $quote_id ?>">
                    <input type="hidden" name="url_key" value="<?= escapeHtml($url_key) ?>">
                    <div class="modal-body">
                        <label class="form-label" for="quoteUploadFile">PDF file</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-file-pdf"></i></span>
                            <input type="file" class="form-control" name="file[]" id="quoteUploadFile" accept=".pdf" required>
                        </div>
                        <div class="form-text">A purchase order, or anything else for us with <?= escapeHtml($number) ?> - it goes straight to us.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" name="guest_quote_upload_file" class="btn btn-primary fw-bold"><i class="fas fa-upload me-2"></i>Send</button>
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php } ?>

<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
