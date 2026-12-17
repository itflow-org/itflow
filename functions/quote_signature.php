<?php

/*
 * ITFlow - quotes signed as they are accepted. A client accepting a quote
 * online - from its guest link or the client portal - signs it on the pad
 * contracts use (includes/contract_signature_pad.php, checked by
 * contractSignatureFromInput()): full name, job title, the signature drawn or
 * typed, and the box to tick. billingQuoteAnswer() keeps it on the quote with
 * when, from where, the address and browser, and a fingerprint of the quote
 * as it was signed - refused when the quote changed while it was open. It
 * shows on the quote, its guest page, the portal and the PDF. Marked accepted
 * by an agent - the client said yes by phone or email - or through the API,
 * a quote has no signature.
 *
 * Columns (database 4.8.4): quotes.quote_signed_name, quote_signed_title,
 * quote_signed_image (the PNG drawn, or NULL when typed), quote_signed_at,
 * quote_signed_via (link | portal), quote_signed_contact_id, quote_signed_ip,
 * quote_signed_user_agent and quote_signed_hash.
 */

/** Whether the 4.8.4 update has run. */
function quoteSignaturesReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.8.4', '>=');
    }
    return $ready;
}

/**
 * A fingerprint of a quote as the client reads it - its number, what it is
 * for, currency, good-until date, notes, lines and totals. SHA-256, hex. The
 * signing form carries it, so a quote changed while it was open isn't
 * signed, and it is kept with the signature.
 */
function quoteSignHash(array $quote, array $items) {
    $lines = [];
    foreach ($items as $item) {
        $lines[] = [(string) $item['item_name'], (string) $item['item_description'], (string) $item['item_quantity'], (string) $item['item_price'],
            (string) ($item['tax_name'] ?? ''), (string) $item['item_tax'], (string) $item['item_total'], (string) ($item['item_frequency'] ?? '')];
    }
    return hash('sha256', json_encode([billingNumber('quote', $quote), (string) $quote['quote_scope'], (string) $quote['quote_currency_code'], (string) $quote['quote_expire'],
        (string) $quote['quote_note'], (string) $quote['quote_discount_amount'], (string) $quote['quote_amount'], $lines], JSON_UNESCAPED_UNICODE));
}

/**
 * The signature under an accepted quote - the picture drawn or the name typed,
 * the name, title and date - in the contract signature's look; '' for a quote
 * not signed. Escaped here.
 */
function quoteSignatureBlockHtml(array $quote) {
    if (empty($quote['quote_signed_at'])) {
        return '';
    }
    $name = (string) $quote['quote_signed_name'];
    $mark = !empty($quote['quote_signed_image'])
        ? '<img src="' . escapeHtml((string) $quote['quote_signed_image']) . '" alt="Signature of ' . escapeHtml($name) . '">'
        : '<span class="itflow-contract-signature-typed">' . escapeHtml($name) . '</span>';
    return '<div class="itflow-contract-signatures" data-quote-signature><div class="itflow-contract-signature is-signed">'
        . '<div class="itflow-contract-doc-label">Accepted for ' . escapeHtml((string) $quote['client_name']) . '</div>'
        . '<div class="itflow-contract-signature-mark">' . $mark . '</div>'
        . '<div class="fw-semibold">' . escapeHtml($name) . '</div>'
        . '<div class="small text-body-secondary">' . escapeHtml(implode(' · ', array_filter([(string) $quote['quote_signed_title'], date('M j, Y', strtotime((string) $quote['quote_signed_at']))]))) . '</div>'
        . '</div></div>';
}

/**
 * How a signed quote was accepted - [when, what, detail], raw text - for its
 * PDF and the line in its history. Null for a quote not signed.
 */
function quoteSignatureTrail(array $quote) {
    if (empty($quote['quote_signed_at'])) {
        return null;
    }
    $agent = (string) $quote['quote_signed_user_agent'];
    $device = trim(trim(strip_tags(getOS($agent))) . ', ' . trim(strip_tags(getWebBrowser($agent))), ' ,-');
    return [
        date('M j, Y g:i A', strtotime((string) $quote['quote_signed_at'])),
        'Accepted and signed for ' . $quote['client_name'] . ' by ' . $quote['quote_signed_name'] . (!empty($quote['quote_signed_title']) ? ', ' . $quote['quote_signed_title'] : ''),
        implode(' · ', array_filter([$quote['quote_signed_via'] === 'portal' ? 'In the client portal' : 'From the link in the email',
            !empty($quote['quote_signed_ip']) ? 'IP address ' . $quote['quote_signed_ip'] : '', $device, !empty($quote['quote_signed_image']) ? 'Signature drawn' : 'Signature typed'])),
    ];
}
