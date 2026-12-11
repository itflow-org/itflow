<?php

/*
 * ITFlow - Paying online
 *
 * Paying invoices by card through Stripe from the client portal, and the
 * cards a client has saved for it.
 *
 * One card payment can pay several invoices. The PaymentIntent carries the
 * split in its metadata - itflow_invoices, "invoice_id:cents,...", and the
 * card fee each carries in itflow_fees when the client pays one - and
 * billingStripeBook() books it as one payment per invoice, all with the same
 * date and reference ("Stripe - pi_..."). That is how the portal's receipt
 * and payment history, the agent pages and the nightly Stripe fee
 * reconciliation all see it as the one payment it was.
 */

/** Most invoices one card payment can pay - the split has to fit in Stripe's metadata. */
const BILLING_PAY_MAX_INVOICES = 25;

/**
 * Stripe as set up under Admin > Integrations > Payment Providers, when it is turned on and
 * has its keys - id, keys, threshold, the account payments go to and the card
 * fee. Null when clients can't pay by card.
 */
function billingStripeProvider() {
    global $mysqli;
    static $provider = false;
    if ($provider === false) {
        $provider = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT payment_provider_id, payment_provider_public_key, payment_provider_private_key,
                payment_provider_threshold, payment_provider_account, payment_provider_card_fee, payment_provider_card_fee_percent, payment_provider_card_fee_fixed
            FROM payment_providers WHERE payment_provider_name = 'Stripe' AND payment_provider_active = 1 LIMIT 1")) ?: null;
        if ($provider && (trim((string) $provider['payment_provider_public_key']) === '' || trim((string) $provider['payment_provider_private_key']) === '')) {
            $provider = null;
        }
    }
    return $provider;
}

/** A Stripe client on the provider's secret key, or null when Stripe isn't set up. */
function billingStripeClient() {
    $provider = billingStripeProvider();
    if (!$provider) {
        return null;
    }
    require_once __DIR__ . '/../includes/stripe_init.php';
    return new \Stripe\StripeClient((string) $provider['payment_provider_private_key']);
}

/** The client's Stripe customer id ('' when they have none yet). */
function billingStripeCustomer($client_id) {
    global $mysqli;
    $provider = billingStripeProvider();
    if (!$provider) {
        return '';
    }
    $client_id = intval($client_id);
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT payment_provider_client FROM client_payment_provider
        WHERE client_id = $client_id AND payment_provider_id = " . intval($provider['payment_provider_id']) . " LIMIT 1"));
    return (string) ($row[0] ?? '');
}

/**
 * Whether Stripe turned a call down because the customer it named isn't there -
 * deleted in Stripe's dashboard, or made under other keys (test and live mode,
 * and each Stripe account, keep customers of their own). Stripe answers
 * resource_missing on the customer parameter, "No such customer: 'cus_...'".
 */
function billingStripeCustomerGone(\Throwable $e) {
    return $e instanceof \Stripe\Exception\InvalidRequestException
        && $e->getStripeCode() === 'resource_missing'
        && ($e->getStripeParam() === 'customer' || stripos($e->getMessage(), 'No such customer') !== false);
}

/**
 * Forget a client's Stripe customer that Stripe no longer has, so the next
 * card payment or saved card starts by setting them up again - as a client
 * with no customer does - rather than every one failing on it. The cards
 * saved on it go too, as Stripe dropped them with the customer, and so does
 * the autopay on them, each recurring invoice saying why (paymentCardRemove(),
 * functions/payment_provider.php). Only while the client still has
 * $customer_id, so a customer made since stays. Logged, and agents are told.
 * True when it was forgotten here.
 */
function billingStripeCustomerForget($client_id, $customer_id) {
    global $mysqli;
    $provider = billingStripeProvider();
    $customer_id = stripslashes((string) $customer_id);
    if (!$provider || !preg_match('/^cus_[A-Za-z0-9]+$/', $customer_id)) {
        return false;
    }
    $client_id = intval($client_id);
    $provider_id = intval($provider['payment_provider_id']);
    mysqli_query($mysqli, "DELETE FROM client_payment_provider WHERE client_id = $client_id AND payment_provider_id = $provider_id AND payment_provider_client = '$customer_id'");
    if (mysqli_affected_rows($mysqli) < 1) {
        return false;
    }
    $cards = 0;
    $sql = mysqli_query($mysqli, "SELECT saved_payment_id FROM client_saved_payment_methods WHERE saved_payment_client_id = $client_id AND saved_payment_provider_id = $provider_id");
    while ($row = mysqli_fetch_row($sql)) {
        if (paymentCardRemove($row[0], "ITFlow - the client's Stripe customer is no longer in Stripe")) {
            $cards++;
        }
    }
    $client_name = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = $client_id"))[0] ?? '');
    $cards_text = $cards ? " and the $cards saved " . ($cards === 1 ? 'card' : 'cards') . ' on it' : '';
    logApp("Stripe", "warning", "Stripe has no customer $customer_id for client $client_id - forgotten$cards_text");
    logAudit("Stripe", "Delete", "Stripe customer $customer_id for $client_name is no longer in Stripe - ITFlow forgot it$cards_text, so card payments are set up again next time", $client_id);
    appNotify("Stripe", "$client_name's Stripe customer is no longer in Stripe - deleted there, or made under other Stripe keys. ITFlow forgot it$cards_text; card payments and autopay need a card added again.", "/agent/recurring_invoices.php?client_id=$client_id", $client_id);
    return true;
}

/**
 * Whether an amount can be paid by card - Stripe's threshold (Admin > Payment
 * Providers) caps what is offered at checkout; none set means no cap.
 */
function billingOnlinePayAllowed($amount) {
    $provider = billingStripeProvider();
    if (!$provider) {
        return false;
    }
    $threshold = floatval($provider['payment_provider_threshold']);
    return $threshold == 0 || $threshold > round(floatval($amount), 2);
}

/* ---------------------------------------------------------------- Card fee */

/** The name of the line a card fee goes on the invoice as. */
const BILLING_CARD_FEE_NAME = 'Card Fee';

/** Is it a card fee line ITFlow put on the invoice (billingCardFeeAdd()) - not one typed in with the same name? */
function billingCardFeeLine(array $item) {
    return (string) ($item['item_name'] ?? '') === BILLING_CARD_FEE_NAME
        && strpos((string) ($item['item_description'] ?? ''), 'For paying by card on ') === 0
        && !intval($item['item_product_id'] ?? 0);
}

/**
 * An invoice's lines without the card fees ITFlow put on - the fee was for
 * that one payment, so Copy Invoice and Make Recurring leave it off.
 * [the lines, what the fees came to].
 */
function billingWithoutCardFees(array $items) {
    $kept = [];
    $fees = 0.0;
    foreach ($items as $item) {
        if (billingCardFeeLine($item)) {
            $fees += floatval($item['item_total']);
        } else {
            $kept[] = $item;
        }
    }
    return [$kept, round($fees, 2)];
}

/**
 * The card fee clients pay, when Stripe is set to have them pay it (Admin >
 * Payment Providers) - ['percent', 'fixed'] as Stripe charges them, or null.
 * The fee is worked out so Stripe's own fee on everything charged comes out
 * of it, and what is left is what was owed (billingCardFeeCents()).
 */
function billingCardFeeRates($provider = null) {
    $provider = $provider ?? billingStripeProvider();
    if (!$provider || !intval($provider['payment_provider_card_fee'] ?? 0)) {
        return null;
    }
    $percent = round(floatval($provider['payment_provider_card_fee_percent'] ?? 0), 2);
    $fixed = round(floatval($provider['payment_provider_card_fee_fixed'] ?? 0), 2);
    if ($percent <= 0 && $fixed <= 0) {
        return null;
    }
    return ['percent' => $percent, 'fixed' => $fixed];
}

/** The card fee a client pays - billingCardFeeRates(), unless they are let off it (No card fee, on the client's Billing tab). */
function billingCardFeeFor($client_id) {
    global $mysqli;
    static $exempt = [];
    $rates = billingCardFeeRates();
    $client_id = intval($client_id);
    if (!$rates || !$client_id) {
        return $rates;
    }
    if (!isset($exempt[$client_id])) {
        $exempt[$client_id] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT client_card_fee_exempt FROM clients WHERE client_id = $client_id"))[0] ?? 0) === 1;
    }
    return $exempt[$client_id] ? null : $rates;
}

/**
 * The card fee on paying $cents by card, in cents - 0 without $rates. It is
 * the percent of everything charged plus the fixed part: (cents + fixed) /
 * (1 - percent), rounded up to the cent, less cents. Worked in whole numbers
 * so it comes out the same as the portal's script (js/portal.js).
 */
function billingCardFeeCents($cents, $rates) {
    $cents = intval($cents);
    if (!$rates || $cents <= 0) {
        return 0;
    }
    $keep = 10000 - intval(round(floatval($rates['percent']) * 100));   // what Stripe leaves, in hundredths of a percent
    $fixed = intval(round(floatval($rates['fixed']) * 100));
    if ($keep <= 0) {
        return 0;
    }
    $charge = intdiv(($cents + $fixed) * 10000 + $keep - 1, $keep);
    return max(0, $charge - $cents);
}

/**
 * One card fee shared over the invoices one payment pays, in proportion to
 * what each comes to - [invoice_id => cents], adding up to $fee_cents.
 */
function billingCardFeeShares(array $cents, $fee_cents) {
    $fee_cents = intval($fee_cents);
    $pool = array_sum(array_map('intval', $cents));
    $shares = array_fill_keys(array_keys($cents), 0);
    if ($fee_cents <= 0 || $pool <= 0) {
        return $shares;
    }
    $remainders = [];
    $given = 0;
    foreach ($cents as $id => $amount) {
        $exact = $fee_cents * intval($amount) / $pool;
        $shares[$id] = intval(floor($exact));
        $remainders[$id] = $exact - $shares[$id];
        $given += $shares[$id];
    }
    arsort($remainders);
    foreach (array_keys($remainders) as $id) {
        if ($given >= $fee_cents) {
            break;
        }
        $shares[$id]++;
        $given++;
    }
    return $shares;
}

/** The card fee as it reads - "2.9% + $0.30", "3%" or "$0.50". */
function billingCardFeeText($rates, $currency = '') {
    if (!$rates) {
        return '';
    }
    $parts = [];
    if ($rates['percent'] > 0) {
        $parts[] = rtrim(rtrim(number_format($rates['percent'], 2, '.', ''), '0'), '.') . '%';
    }
    if ($rates['fixed'] > 0) {
        $parts[] = billingMoney($rates['fixed'], $currency);
    }
    return implode(' + ', $parts);
}

/**
 * The card fee as it is put to a client - "2.9% of what is charged, plus
 * $0.30", "3% of what is charged" or "$0.50 a payment". Of what is charged,
 * fee and all, because that is what the provider takes its percent of.
 */
function billingCardFeeTerms($rates, $currency = '') {
    if (!$rates) {
        return '';
    }
    $percent = $rates['percent'] > 0 ? rtrim(rtrim(number_format($rates['percent'], 2, '.', ''), '0'), '.') . '% of what is charged' : '';
    $fixed = $rates['fixed'] > 0 ? billingMoney($rates['fixed'], $currency) : '';
    if ($percent !== '' && $fixed !== '') {
        return "$percent, plus $fixed";
    }
    return $percent !== '' ? $percent : "$fixed a payment";
}

/**
 * Put a card fee on an invoice, as a line of its own with no tax, and its
 * total up by as much - as a payment that carries it is booked. The invoice's
 * other lines are left as they are, so the payment pays it to the cent. The
 * line's id, or 0 when there is no fee.
 */
function billingCardFeeAdd($invoice_id, $fee, $date = '') {
    global $mysqli;
    $invoice_id = intval($invoice_id);
    $fee = round(floatval($fee), 2);
    if (!$invoice_id || $fee <= 0) {
        return 0;
    }
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) ? $date : date('Y-m-d');
    $order = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(item_order), 0) + 1 FROM invoice_items WHERE item_invoice_id = $invoice_id"))[0]);
    mysqli_query($mysqli, "INSERT INTO invoice_items SET item_name = '" . escapeSql(BILLING_CARD_FEE_NAME) . "', item_description = '" . escapeSql("For paying by card on $date") . "',
        item_quantity = 1, item_price = $fee, item_subtotal = $fee, item_tax = 0, item_total = $fee, item_tax_id = 0, item_product_id = 0, item_order = $order, item_invoice_id = $invoice_id");
    $item_id = intval(mysqli_insert_id($mysqli));
    mysqli_query($mysqli, "UPDATE invoices SET invoice_amount = invoice_amount + $fee WHERE invoice_id = $invoice_id");
    return $item_id;
}

/**
 * Take a card fee back off an invoice - the payment that carried it was
 * refunded. The latest Card Fee line of that amount goes, and the total comes
 * down by as much. Whether there was one.
 */
function billingCardFeeRemove($invoice_id, $fee) {
    global $mysqli;
    $invoice_id = intval($invoice_id);
    $fee = round(floatval($fee), 2);
    if (!$invoice_id || $fee <= 0) {
        return false;
    }
    $item = mysqli_fetch_row(mysqli_query($mysqli, "SELECT item_id FROM invoice_items
        WHERE item_invoice_id = $invoice_id AND item_name = '" . escapeSql(BILLING_CARD_FEE_NAME) . "' AND item_total = $fee
        ORDER BY item_id DESC LIMIT 1"));
    if (!$item) {
        return false;
    }
    mysqli_query($mysqli, "DELETE FROM invoice_items WHERE item_id = " . intval($item[0]));
    mysqli_query($mysqli, "UPDATE invoices SET invoice_amount = invoice_amount - $fee WHERE invoice_id = $invoice_id");
    return true;
}

/** The card fee each invoice a payment paid carried - [invoice_id => cents] from its metadata (itflow_fees), [] when none. */
function billingCardFeeSplit($metadata) {
    $metadata = (array) $metadata;
    return isset($metadata['itflow_fees']) && (string) $metadata['itflow_fees'] !== '' ? billingPaySplitParse($metadata['itflow_fees']) : [];
}

/* ------------------------------------------------------------- Saved cards */

/**
 * A saved card's description ("visa - 4242 | Exp 9/2028", as saved) in
 * parts: brand, last4, exp ("09/28"), expires (202809, 0 when it doesn't
 * say), expired, icon and label ("Visa •••• 4242"). One saved some other
 * way keeps its description as the label.
 */
function billingCardParts($description) {
    $description = trim((string) $description);
    $brands = [
        'visa' => ['Visa', 'fab fa-cc-visa'],
        'mastercard' => ['Mastercard', 'fab fa-cc-mastercard'],
        'amex' => ['American Express', 'fab fa-cc-amex'],
        'american express' => ['American Express', 'fab fa-cc-amex'],
        'discover' => ['Discover', 'fab fa-cc-discover'],
        'diners' => ['Diners Club', 'fab fa-cc-diners-club'],
        'jcb' => ['JCB', 'fab fa-cc-jcb'],
        'unionpay' => ['UnionPay', 'fas fa-credit-card'],
    ];
    if (!preg_match('/^(.+?)\s*-\s*(\d{4})\s*\|\s*Exp\s*(\d{1,2})\/(\d{2,4})$/i', $description, $m)) {
        return ['brand' => '', 'last4' => '', 'exp' => '', 'expires' => 0, 'expired' => false, 'icon' => 'fas fa-credit-card', 'label' => $description !== '' ? $description : 'Card'];
    }
    $key = strtolower(trim($m[1]));
    [$brand, $icon] = $brands[$key] ?? [ucwords($key), 'fas fa-credit-card'];
    $month = intval($m[3]);
    $year = intval($m[4]);
    $year = $year < 100 ? 2000 + $year : $year;
    // A card is good to the end of the month it runs out
    $expired = $year * 100 + $month < intval(date('Ym'));
    return [
        'brand' => $brand,
        'last4' => $m[2],
        'exp' => sprintf('%02d/%02d', $month, $year % 100),
        'expires' => $year * 100 + $month,
        'expired' => $expired,
        'icon' => $icon,
        'label' => "$brand •••• {$m[2]}",
    ];
}

/**
 * The client's cards saved with Stripe, oldest first - each row with its
 * billingCardParts() under 'card' and how many active recurring invoices
 * pay with it under 'autopay'.
 */
function billingSavedCards($client_id) {
    global $mysqli;
    $provider = billingStripeProvider();
    if (!$provider) {
        return [];
    }
    $client_id = intval($client_id);
    $rows = [];
    $sql = mysqli_query($mysqli, "SELECT saved_payment_id, saved_payment_description, saved_payment_provider_method, saved_payment_created_at,
            (SELECT COUNT(*) FROM recurring_payments
                JOIN recurring_invoices ON recurring_invoice_id = recurring_payment_recurring_invoice_id
                WHERE recurring_payment_saved_payment_id = saved_payment_id AND recurring_invoice_status = 1) AS autopay
        FROM client_saved_payment_methods
        WHERE saved_payment_client_id = $client_id AND saved_payment_provider_id = " . intval($provider['payment_provider_id']) . "
        ORDER BY saved_payment_id ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $row['card'] = billingCardParts($row['saved_payment_description']);
        $row['autopay'] = intval($row['autopay']);
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Save a card the client just added with Stripe ($pm, its payment method, on
 * their $customer) - its saved_payment_id. Stripe makes a new payment method
 * each time a card is entered, the same card or not, so the same card is
 * known by its fingerprint: one saved already stays the one saved card,
 * taking the new payment method and its expiry, and every recurring invoice
 * it pays carries on with it. The payment methods it replaces are detached
 * at Stripe, and any other copies of it merged in (billingStripeCardMerge()).
 * Every way a client adds a card comes here - autopay from an invoice's link,
 * a new card from the expiry reminder's link and the client portal.
 */
function billingStripeCardSave($stripe, $client_id, $customer, $pm) {
    global $mysqli;
    $provider = billingStripeProvider();
    $client_id = intval($client_id);
    $provider_id = intval($provider['payment_provider_id'] ?? 0);
    $pm_id = (string) $pm->id;
    $pm_sql = escapeSql($pm_id);
    $description = cardDescription($pm->card ?? null);
    $checked = cardExpiryReady() ? ', saved_payment_checked_at = NOW()' : '';

    // Two cards added at once take turns here
    $lock = "itflow_stripe_cards_$client_id";
    mysqli_query($mysqli, "SELECT GET_LOCK('$lock', 15)");
    try {
        $saved_id = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT saved_payment_id FROM client_saved_payment_methods
            WHERE saved_payment_client_id = $client_id AND saved_payment_provider_id = $provider_id AND saved_payment_provider_method = '$pm_sql' LIMIT 1"))[0] ?? 0);
        if ($saved_id) {
            return $saved_id;
        }

        // The same card saved before, by its fingerprint - oldest first
        $twins = [];
        $fingerprint = (string) ($pm->card->fingerprint ?? '');
        if ($fingerprint !== '' && $customer !== '') {
            $twins = billingStripeCardTwins($stripe, $client_id, $customer)[$fingerprint] ?? [];
        }
        if (!$twins) {
            mysqli_query($mysqli, "INSERT INTO client_saved_payment_methods SET saved_payment_provider_method = '$pm_sql', saved_payment_description = '" . escapeSql($description) . "',
                saved_payment_client_id = $client_id, saved_payment_provider_id = $provider_id, saved_payment_created_at = NOW()$checked");
            return intval(mysqli_insert_id($mysqli));
        }

        $keep = array_shift($twins);
        $keep_id = intval($keep['saved_payment_id']);
        // A new expiry is a fresh start for the expiry reminders, as cardRefresh() has it
        $restart = cardExpiryReady() && billingCardParts($description)['expires'] !== billingCardParts($keep['saved_payment_description'])['expires'] ? ', saved_payment_update_key = NULL' : '';
        mysqli_query($mysqli, "UPDATE client_saved_payment_methods SET saved_payment_provider_method = '$pm_sql', saved_payment_description = '" . escapeSql($description) . "'$checked$restart
            WHERE saved_payment_id = $keep_id");
        billingStripeCardDetach($stripe, (string) $keep['saved_payment_provider_method']);
        if ($twins) {
            billingStripeCardMerge($stripe, $client_id, $keep_id, $twins);
        }
        $label = billingCardParts($description)['label'];
        logAudit("Client", "Edit", "$label was added again with Stripe - it stays one saved card, with the details just entered", $client_id);
        return $keep_id;
    } finally {
        mysqli_query($mysqli, "SELECT RELEASE_LOCK('$lock')");
    }
}

/**
 * The client's saved cards by the fingerprint of the card each is - from the
 * cards on their Stripe customer, one call. fingerprint => saved rows
 * (saved_payment_id, saved_payment_provider_method,
 * saved_payment_description), oldest first. Empty when Stripe can't say.
 */
function billingStripeCardTwins($stripe, $client_id, $customer) {
    global $mysqli;
    $provider = billingStripeProvider();
    try {
        $fingerprints = [];
        foreach ($stripe->customers->allPaymentMethods($customer, ['type' => 'card', 'limit' => 100])->data as $method) {
            if (!empty($method->card->fingerprint)) {
                $fingerprints[(string) $method->id] = (string) $method->card->fingerprint;
            }
        }
    } catch (\Throwable $e) {
        logApp("Stripe", "warning", "The cards on Stripe customer $customer couldn't be read: " . $e->getMessage());
        return [];
    }
    $by = [];
    $sql = mysqli_query($mysqli, "SELECT saved_payment_id, saved_payment_provider_method, saved_payment_description FROM client_saved_payment_methods
        WHERE saved_payment_client_id = " . intval($client_id) . " AND saved_payment_provider_id = " . intval($provider['payment_provider_id'] ?? 0) . "
        ORDER BY saved_payment_id ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $fingerprint = $fingerprints[(string) $row['saved_payment_provider_method']] ?? '';
        if ($fingerprint !== '') {
            $by[$fingerprint][] = $row;
        }
    }
    return $by;
}

/**
 * Merge copies of one saved card into the one kept ($keep_id): the recurring
 * invoices they pay move to it, their payment methods are detached at Stripe
 * and the copies go. Logged.
 */
function billingStripeCardMerge($stripe, $client_id, $keep_id, array $twins) {
    global $mysqli;
    $client_id = intval($client_id);
    $keep_id = intval($keep_id);
    foreach ($twins as $twin) {
        $twin_id = intval($twin['saved_payment_id']);
        if ($twin_id === $keep_id) {
            continue;
        }
        mysqli_query($mysqli, "UPDATE recurring_payments SET recurring_payment_saved_payment_id = $keep_id WHERE recurring_payment_saved_payment_id = $twin_id");
        billingStripeCardDetach($stripe, (string) $twin['saved_payment_provider_method']);
        mysqli_query($mysqli, "DELETE FROM client_saved_payment_methods WHERE saved_payment_id = $twin_id AND saved_payment_client_id = $client_id");
    }
    $label = billingCardParts((string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT saved_payment_description FROM client_saved_payment_methods WHERE saved_payment_id = $keep_id"))[0] ?? ''))['label'];
    $copies = count($twins);
    logAudit("Client", "Edit", "$label was saved " . ($copies + 1) . " times - merged into one saved card, and the autopay on the " . ($copies === 1 ? 'copy' : 'copies') . " moved to it", $client_id);
}

/** Detach a payment method from its Stripe customer - one Stripe no longer has, or that is detached already, is fine. */
function billingStripeCardDetach($stripe, $pm_id) {
    if ($pm_id === '') {
        return;
    }
    try {
        $stripe->paymentMethods->detach($pm_id, []);
    } catch (\Stripe\Exception\InvalidRequestException $e) {
        if (!in_array($e->getStripeCode(), ['resource_missing', 'payment_method_unexpected_state'], true) && stripos($e->getMessage(), 'not attached') === false) {
            logApp("Stripe", "warning", "Couldn't detach payment method $pm_id: " . $e->getMessage());
        }
    } catch (\Throwable $e) {
        logApp("Stripe", "warning", "Couldn't detach payment method $pm_id: " . $e->getMessage());
    }
}

/**
 * The night's tidy (cron/nightly_tasks.php): a card saved more than once by
 * the same client - each time it was entered, before billingStripeCardSave()
 * knew it - kept once. Only clients with two saved cards of the same brand
 * and last four digits are asked about, their cards' fingerprints read from
 * Stripe; the copy that runs out last is kept (the oldest of those), the
 * others merged into it. The number of copies merged.
 */
function billingStripeCardTwinsNightly() {
    global $mysqli;
    $provider = billingStripeProvider();
    if (!$provider || devModeOn()) {
        return 0;
    }
    $stripe = billingStripeClient();
    $provider_id = intval($provider['payment_provider_id']);
    $merged = 0;
    $sql = mysqli_query($mysqli, "SELECT DISTINCT saved_payment_client_id FROM client_saved_payment_methods
        WHERE saved_payment_provider_id = $provider_id
        GROUP BY saved_payment_client_id, SUBSTRING_INDEX(saved_payment_description, ' | ', 1) HAVING COUNT(*) > 1 LIMIT 200");
    while ($row = mysqli_fetch_row($sql)) {
        $client_id = intval($row[0]);
        $customer = billingStripeCustomer($client_id);
        if ($customer === '') {
            continue;
        }
        foreach (billingStripeCardTwins($stripe, $client_id, $customer) as $twins) {
            if (count($twins) < 2) {
                continue;
            }
            // The one that runs out last, then the oldest
            usort($twins, function ($a, $b) {
                return [billingCardParts($b['saved_payment_description'])['expires'], intval($a['saved_payment_id'])]
                    <=> [billingCardParts($a['saved_payment_description'])['expires'], intval($b['saved_payment_id'])];
            });
            $keep = array_shift($twins);
            billingStripeCardMerge($stripe, $client_id, $keep['saved_payment_id'], $twins);
            $merged += count($twins);
        }
    }
    return $merged;
}

/*
 * The autopay on an invoice - the recurring invoice's it came from, which
 * cron/nightly_tasks.php charges on its due date while it is sent and still
 * owed - or null when nothing pays it by itself. ['method' => what pays it,
 * in words: the card ("Visa •••• 4242") or the payment method it records,
 * 'icon', 'card' => whether it is a card, 'problem' => why it won't go
 * through, or '' (the card's payment provider is turned off, or the card
 * runs out before the due date), 'failed' => the last time it couldn't
 * charge this invoice, ['at', 'why'], or null, 'since' => when it was set
 * up].
 */
function invoiceAutopay(array $invoice) {
    global $mysqli;
    $recurring_id = intval($invoice['invoice_recurring_invoice_id'] ?? 0);
    if ($recurring_id <= 0) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT recurring_payment_method, recurring_payment_saved_payment_id, recurring_payment_created_at, saved_payment_description, payment_provider_name, payment_provider_active
        FROM recurring_payments
        LEFT JOIN client_saved_payment_methods ON saved_payment_id = recurring_payment_saved_payment_id
        LEFT JOIN payment_providers ON payment_provider_id = saved_payment_provider_id
        WHERE recurring_payment_recurring_invoice_id = $recurring_id LIMIT 1"));
    if (!$row) {
        return null;
    }
    $card = intval($row['recurring_payment_saved_payment_id']) > 0;
    $parts = $card ? billingCardParts($row['saved_payment_description']) : null;
    $problem = '';
    if ($card && !intval($row['payment_provider_active'])) {
        $problem = ($row['payment_provider_name'] ?: 'Its payment provider') . ' is turned off';
    } elseif ($parts && $parts['exp'] !== '') {
        // A card is good to the end of the month it runs out
        [$month, $year] = array_map('intval', explode('/', $parts['exp']));
        if (date('Y-m-d', mktime(0, 0, 0, $month + 1, 0, 2000 + $year)) < (string) $invoice['invoice_due']) {
            $problem = 'the card runs out ' . $parts['exp'] . ', before it is due';
        }
    }
    $failed = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT history_description, history_created_at FROM history
        WHERE history_invoice_id = " . intval($invoice['invoice_id']) . " AND history_description LIKE 'Stripe autopay failed%' ORDER BY history_id DESC LIMIT 1"));
    return [
        'method' => $card ? $parts['label'] : (string) $row['recurring_payment_method'],
        'icon' => $card ? $parts['icon'] : 'fas fa-wallet',
        'card' => $card,
        'problem' => $problem,
        'failed' => $failed ? ['at' => $failed['history_created_at'], 'why' => trim(preg_replace('/^Stripe autopay failed:?\s*/i', '', $failed['history_description']))] : null,
        'since' => (string) $row['recurring_payment_created_at'],
    ];
}

/*
 * Whether autopay will pay $invoice - what the invoice email, its page and the
 * portal promise the client. $autopay is invoiceAutopay($invoice). It will
 * while nothing stands in the way: nothing is wrong with what pays it, no
 * charge for it has failed, it is due today or later, and cron is on. Due
 * today, only while that night's run is still to come or under way - the run
 * (cron/nightly_tasks.php) charges what is due that day, after making the
 * day's invoices, so one it makes due today is paid in the same run.
 */
function invoiceAutopayWillPay(array $invoice, $autopay) {
    global $mysqli;
    if (!$autopay || $autopay['problem'] !== '' || $autopay['failed'] !== null) {
        return false;
    }
    $due = substr((string) ($invoice['invoice_due'] ?? ''), 0, 10);
    $today = date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $due < $today) {
        return false;
    }
    $cron = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_enable_cron FROM settings WHERE company_id = 1"));
    if (!intval($cron[0] ?? 0)) {
        return false;
    }
    if ($due > $today) {
        return true;
    }
    $job = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT cron_job_last_run_at, cron_job_last_status FROM cron_jobs WHERE cron_job_name = 'nightly_tasks' LIMIT 1"));
    return !$job || substr((string) $job['cron_job_last_run_at'], 0, 10) < $today || $job['cron_job_last_status'] === 'Running';
}

/*
 * Where an invoice's autopay stands (invoiceAutopay()), for its page - or
 * null when there is none to speak of: none on it, or nothing owed.
 * ['tone' => success, secondary, warning or danger, 'short' => a few words
 * ("Autopay Nov 30"), 'text' => a sentence, 'detail' => the sentence without
 * what pays it, to go under it]. Autopay charges on the due
 * date, so one still owed after it didn't go through - unless autopay was
 * set up after that.
 */
function invoiceAutopayStatus(array $invoice, array $state, $autopay) {
    if (!$autopay || !in_array($state['state'], ['draft', 'open', 'overdue'], true)) {
        return null;
    }
    $how = $autopay['card'] ? "charges {$autopay['method']}" : "records it as paid by {$autopay['method']}";
    $done = $autopay['card'] ? 'Charged' : 'Recorded as paid';
    $due = date('M j, Y', strtotime($invoice['invoice_due']));
    if ($state['state'] === 'overdue') {
        if (substr($autopay['since'], 0, 10) > (string) $invoice['invoice_due']) {
            return null;
        }
        $why = $autopay['failed'] ? $autopay['failed']['why'] . ' on ' . date('M j', strtotime($autopay['failed']['at'])) : $autopay['problem'];
        $then = ($why !== '' ? " - $why" : '') . '. Take the payment another way, or check the card.';
        return ['tone' => 'danger', 'short' => "Autopay didn't pay it", 'text' => "Autopay didn't pay it on its due date$then", 'detail' => "Didn't pay it on its due date$then"];
    }
    if ($autopay['problem'] !== '') {
        return ['tone' => 'warning', 'short' => "Autopay won't charge", 'text' => "Autopay is on, but it won't go through on $due - {$autopay['problem']}.", 'detail' => "Won't go through on $due - {$autopay['problem']}."];
    }
    if ($state['state'] === 'draft') {
        return ['tone' => 'secondary', 'short' => 'Autopay once sent', 'text' => "Autopay $how on its due date, $due, once it's sent.", 'detail' => "$done on its due date, $due, once it's sent."];
    }
    return ['tone' => 'success', 'short' => 'Autopay ' . date('M j', strtotime($invoice['invoice_due'])), 'text' => "Autopay $how on its due date, $due - for what is still owed then.",
        'detail' => "$done on its due date, $due - for what is still owed then."];
}

/* -------------------------------------------------------- Offering autopay */

/*
 * An invoice from a recurring invoice with no autopay offers it - a Set up
 * autopay button in its email and on its page that opens
 * guest/guest_autopay.php from the invoice's own link, so no sign-in is
 * needed: the client agrees, adds a card through Stripe's form, and autopay
 * is on for that recurring invoice. Settings > Billing turns the offer off
 * for everyone, and a recurring invoice's page for one.
 */

/** Whether invoices offer autopay - Settings > Billing > Paid online (DB 4.3.7). */
function autopayOfferOn() {
    global $mysqli;
    static $on = null;
    if ($on === null) {
        $on = settingsColumnExists($mysqli, 'config_invoice_offer_autopay')
            && intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_invoice_offer_autopay FROM settings WHERE company_id = 1"))[0] ?? 0) === 1;
    }
    return $on;
}

/**
 * Why a recurring invoice's client isn't offered autopay - '' when they are,
 * or would be once an invoice from it is sent. Its autopay is already on,
 * cards are off, the offer is off here or in Settings > Billing, it is
 * paused or archived, or it bills more than a card can take. $recurring is
 * billingRow('recurring').
 */
function autopayOfferBlocked(array $recurring) {
    if (intval($recurring['recurring_payment_id'] ?? 0) > 0) {
        return 'Autopay is on';
    }
    if (!billingStripeProvider()) {
        return "Card payments are off - Stripe isn't set up in Payment Providers";
    }
    if (!autopayOfferOn()) {
        return 'Offering autopay is off in Settings > Billing';
    }
    if (intval($recurring['recurring_invoice_offer_autopay'] ?? 1) !== 1) {
        return 'Turned off for this recurring invoice';
    }
    if (intval($recurring['recurring_invoice_status']) !== 1 || !empty($recurring['recurring_invoice_archived_at'])) {
        return "It isn't active";
    }
    if (!billingOnlinePayAllowed($recurring['recurring_invoice_amount'])) {
        return 'It bills more than the card limit in Payment Providers';
    }
    return '';
}

/**
 * The autopay an invoice offers for the recurring invoice it came from - or
 * null when it offers none (autopayOfferBlocked(), or the invoice is
 * cancelled or not billed). autopayOfferDetails() says what is in it.
 */
function autopayOffer(array $invoice) {
    $recurring_id = intval($invoice['invoice_recurring_invoice_id'] ?? 0);
    if ($recurring_id <= 0 || in_array((string) $invoice['invoice_status'], ['Cancelled', 'Non-Billable'], true) || (string) ($invoice['invoice_url_key'] ?? '') === '') {
        return null;
    }
    $recurring = billingRow('recurring', $recurring_id, false);
    if (!$recurring || intval($recurring['recurring_invoice_client_id']) !== intval($invoice['invoice_client_id']) || autopayOfferBlocked($recurring) !== '') {
        return null;
    }
    return autopayOfferDetails($invoice, $recurring);
}

/**
 * What autopay for $recurring, offered from $invoice, comes to - ['recurring'
 * => its row, 'number', 'title' => its scope, else its number, 'amount',
 * 'currency', 'period' => month, quarter or year, 'fee' => the card fee's
 * terms, or '', 'this_invoice' => whether $invoice is charged too - still
 * owed, and due after today, 'url' => the setup page].
 */
function autopayOfferDetails(array $invoice, array $recurring) {
    $currency = (string) $recurring['recurring_invoice_currency_code'];
    $owed = in_array((string) $invoice['invoice_status'], ['Draft', 'Sent', 'Viewed', 'Partial'], true)
        && round(floatval($invoice['invoice_amount']) - invoicePaid($invoice['invoice_id']), 2) > 0;
    $number = billingNumber('recurring', $recurring);
    return [
        'recurring' => $recurring,
        'number' => $number,
        'title' => trim((string) $recurring['recurring_invoice_scope']) !== '' ? trim((string) $recurring['recurring_invoice_scope']) : $number,
        'amount' => floatval($recurring['recurring_invoice_amount']),
        'currency' => $currency,
        'period' => recurringInvoicePeriodWord($recurring['recurring_invoice_frequency']),
        'fee' => billingCardFeeTerms(billingCardFeeFor($invoice['invoice_client_id']), $currency),
        'this_invoice' => $owed && (string) $invoice['invoice_due'] > date('Y-m-d'),
        'url' => autopayOfferUrl($invoice),
    ];
}

/** The page that sets autopay up from an invoice's link. */
function autopayOfferUrl(array $invoice) {
    global $config_base_url;
    return "https://$config_base_url/guest/guest_autopay.php?invoice_id=" . intval($invoice['invoice_id']) . '&url_key=' . rawurlencode((string) $invoice['invoice_url_key']);
}

/**
 * What the client agrees to, raw - the charges, the card fee when they pay
 * one, and until when. Kept in the recurring invoice's history.
 */
function autopayConsentText(array $offer) {
    $company = billingCompany();
    return 'I authorize ' . ($company['company_name'] ?? 'you') . " to charge the card I add for each invoice from recurring invoice {$offer['number']}"
        . ($offer['title'] !== $offer['number'] ? " ({$offer['title']})" : '') . ' on its due date'
        . ($offer['fee'] !== '' ? ", plus a card fee of {$offer['fee']}" : '') . ', until autopay is turned off.';
}

/*
 * What is past due from a recurring invoice - its invoices still owed that
 * autopay won't charge, their due date gone (invoiceAutopayWillPay()) - as a
 * payment for them all (billingPaySelection()), or null when there are none,
 * or they can't go on one card payment. Wherever autopay is turned on, a box
 * ticked to start with offers to pay them now too (autopayPastDueCheckHtml(),
 * autopayPayPastDue()). $recurring is billingRow('recurring').
 */
function autopayPastDue(array $recurring) {
    global $mysqli;
    $recurring_id = intval($recurring['recurring_invoice_id']);
    $client_id = intval($recurring['recurring_invoice_client_id']);
    if (!billingStripeProvider()) {
        return null;
    }
    $from = [];
    $sql = mysqli_query($mysqli, "SELECT invoice_id FROM invoices WHERE invoice_recurring_invoice_id = $recurring_id AND invoice_client_id = $client_id");
    while ($row = mysqli_fetch_row($sql)) {
        $from[intval($row[0])] = true;
    }
    $ids = [];
    foreach (billingClientOpenInvoices($client_id) as $row) {
        if (isset($from[intval($row['invoice_id'])]) && !invoiceAutopayWillPay($row, ['problem' => '', 'failed' => null])) {
            $ids[] = intval($row['invoice_id']);
        }
    }
    return $ids ? billingPaySelection($client_id, $ids) : null;
}

/**
 * The box that pays what is past due (autopayPastDue()) along with turning
 * autopay on - ticked to start with, saying what it charges and why autopay
 * won't, and carrying what the client saw, so autopayPayPastDue() charges
 * nothing if it has changed since. $id: the checkbox's id.
 */
function autopayPastDueCheckHtml(array $selection, $id) {
    $count = count($selection['numbers']);
    $what = $count === 1 ? 'the past-due invoice ' . $selection['numbers'][0] : "the $count past-due invoices (" . implode(', ', $selection['numbers']) . ')';
    $text = "Pay $what now too - " . billingMoney($selection['charge'], $selection['currency']) . ($selection['fee'] > 0 ? ', with the card fee' : '')
        . ". Autopay only charges invoices on their due date, so it won't pay " . ($count === 1 ? 'this one.' : 'these.');
    return '<div class="form-check mt-2" data-autopay-past-due>'
        . '<input type="hidden" name="pay_past_due_split" value="' . escapeHtml(billingPaySplit($selection)) . '">'
        . '<input type="hidden" name="pay_token" value="' . bin2hex(random_bytes(16)) . '">'
        . '<input class="form-check-input" type="checkbox" id="' . escapeHtml($id) . '" name="pay_past_due" value="1" checked>'
        . '<label class="form-check-label small" for="' . escapeHtml($id) . '">' . escapeHtml($text) . '</label></div>';
}

/**
 * Pay what was past due with the card autopay was just turned on with - only
 * while it is what the client saw and ticked ($split, from
 * autopayPastDueCheckHtml()): one paid or changed meanwhile, and nothing is
 * charged. $key keeps it to one charge; $by as billingStripeBook() takes it.
 * ['ok' => true, 'text' => what was paid, 'payment_id'] or ['ok' => false,
 * 'error' => for the client].
 */
function autopayPayPastDue(array $recurring, $saved_payment_id, $split, $key, array $by) {
    $client_id = intval($recurring['recurring_invoice_client_id']);
    $selection = autopayPastDue($recurring);
    if (!$selection || billingPaySplit($selection) !== (string) $split) {
        return ['ok' => false, 'error' => 'What was past due changed before it could be paid, so nothing was charged for it - pay it from the invoice'];
    }
    $charge = billingStripeChargeSaved($selection, $client_id, $saved_payment_id, $key, $by);
    if (!$charge['ok']) {
        return ['ok' => false, 'error' => $charge['error']];
    }
    $money = billingMoney($selection['charge'], $selection['currency']);
    $booked = billingStripeBook($charge['pi'], $client_id, $by + ['how' => 'Saved card']);
    if (!$booked['ok']) {
        $pi_id = (string) $charge['pi']->id;
        logApp("Stripe", "error", "Past-due payment $pi_id for client $client_id went through as autopay was turned on, but could not be booked: " . $booked['error']);
        appNotify("Invoice Payment", escapeSql("A card payment of $money from {$recurring['client_name']} went through as autopay was turned on, but could not be recorded - $pi_id"),
            "/agent/invoices.php?client_id=$client_id", $client_id);
        return ['ok' => false, 'error' => 'Your card was charged for what was past due, but we could not record the payment here - we have been told and will put it right'];
    }
    return ['ok' => true, 'text' => "$money for " . implode(', ', $selection['numbers']), 'payment_id' => intval($booked['payment_id'])];
}

/**
 * Start setting autopay up from an invoice's link: the client's Stripe
 * customer, made now when they have none, and a Checkout Session that saves
 * a card to it - Stripe's own form, on the page. Who agreed and to what goes
 * in its metadata, for autopayCheckoutFinish() when Stripe sends them back -
 * with what was past due when they ticked to pay it now too ($pay_split,
 * from autopayPastDueCheckHtml(), or ''). Its client secret, or '' with
 * $error for the client. $name and $email raw.
 */
function autopayCheckoutStart(array $invoice, $name, $email, $pay_split, &$error = '') {
    global $mysqli, $config_base_url;
    $offer = autopayOffer($invoice);
    $name = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) $name) ?? '', 0, 80));
    $email = trim(mb_substr((string) $email, 0, 120));
    if (!$offer) {
        $error = "Autopay can't be set up from this invoice just now - get in touch and we'll help.";
        return '';
    }
    $pay_split = (string) $pay_split;
    if ($pay_split !== '') {
        $past_due = autopayPastDue($offer['recurring']);
        if (!$past_due || billingPaySplit($past_due) !== $pay_split) {
            $error = 'What is past due has changed - reload this page to see it.';
            return '';
        }
    }
    if ($name === '') {
        $error = 'Enter your name.';
        return '';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter your email address, for the confirmation.';
        return '';
    }
    $provider = billingStripeProvider();
    $stripe = billingStripeClient();
    $client_id = intval($invoice['invoice_client_id']);
    $provider_id = intval($provider['payment_provider_id']);
    $invoice_id = intval($invoice['invoice_id']);
    $invoice_number = billingNumber('invoice', $invoice);
    $recurring_id = intval($offer['recurring']['recurring_invoice_id']);
    $ids = ['itflow_autopay_invoice_id' => $invoice_id, 'itflow_recurring_invoice_id' => $recurring_id, 'itflow_client_id' => $client_id];

    for ($try = 0; $try < 2; $try++) {
        $customer = billingStripeCustomer($client_id);
        try {
            if ($customer === '') {
                // One customer a client - two setups at once take turns here
                $lock = "itflow_stripe_customer_$client_id";
                mysqli_query($mysqli, "SELECT GET_LOCK('$lock', 15)");
                try {
                    $customer = billingStripeCustomer($client_id);
                    if ($customer === '') {
                        $made = $stripe->customers->create([
                            'name' => (string) $offer['recurring']['client_name'],
                            'email' => $email,
                            'metadata' => ['itflow_client_id' => $client_id, 'consent_by' => $name],
                        ]);
                        $customer = (string) $made->id;
                        mysqli_query($mysqli, "INSERT INTO client_payment_provider SET client_id = $client_id, payment_provider_id = $provider_id,
                            payment_provider_client = '" . escapeSql($customer) . "', client_payment_provider_created_at = NOW()");
                        logAudit("Stripe", "Create", "Guest $name ($email) created Stripe customer for {$offer['recurring']['client_name']} as $customer, setting up autopay from invoice $invoice_number", $client_id);
                    }
                } finally {
                    mysqli_query($mysqli, "SELECT RELEASE_LOCK('$lock')");
                }
            }
            $session = $stripe->checkout->sessions->create([
                'mode' => 'setup',
                'ui_mode' => 'embedded_page',
                'currency' => strtolower($offer['currency']),
                'customer' => $customer,
                'payment_method_types' => ['card'],
                'return_url' => "https://$config_base_url/guest/guest_post.php?guest_autopay_done=1&invoice_id=$invoice_id&url_key=" . rawurlencode((string) $invoice['invoice_url_key']) . '&checkout={CHECKOUT_SESSION_ID}',   // not session_id - see client/post.php
                'metadata' => $ids + [
                    'itflow_consent_name' => $name,
                    'itflow_consent_email' => $email,
                    'itflow_consent' => mb_substr(autopayConsentText($offer), 0, 500),
                ] + ($pay_split !== '' ? ['itflow_pay_past_due' => mb_substr($pay_split, 0, 500)] : []),
                'setup_intent_data' => ['description' => "Autopay for recurring invoice {$offer['number']}", 'metadata' => $ids],
            ]);
            return (string) $session->client_secret;
        } catch (\Throwable $e) {
            // A customer Stripe no longer has - forgotten, and made again once
            if ($try === 0 && $customer !== '' && billingStripeCustomerGone($e)) {
                billingStripeCustomerForget($client_id, $customer);
                continue;
            }
            logApp("Stripe", "error", "Setting up autopay from invoice $invoice_number couldn't start: " . $e->getMessage());
            break;
        }
    }
    $error = "Card details can't be taken just now - try again in a few minutes.";
    return '';
}

/**
 * Finish setting autopay up once Stripe sends the client back from
 * autopayCheckoutStart()'s form: the session checked with Stripe - complete,
 * and for this invoice, its recurring invoice and the client's customer -
 * the card saved, and autopay on for the recurring invoice with it, in place
 * of any it had. Kept in its history with what they agreed to, logged, the
 * agents told and the client sent a confirmation. When they ticked to pay
 * what was past due now too, the card is charged for it (autopayPayPastDue()).
 * Coming back to the same address again changes nothing. ['ok' => bool,
 * 'again' => true when it was done already, 'card' => "Visa •••• 4242",
 * 'emailed' => whether the confirmation went, 'error' => for the client,
 * 'paid' => what was paid that was past due, or '', 'pay_error' => why it
 * wasn't, or ''].
 */
function autopayCheckoutFinish(array $invoice, $session_id) {
    global $mysqli;
    $fail = function ($error) {
        return ['ok' => false, 'again' => false, 'emailed' => false, 'card' => '', 'error' => $error, 'paid' => '', 'pay_error' => ''];
    };
    $session_id = (string) $session_id;
    $provider = billingStripeProvider();
    $stripe = billingStripeClient();
    $recurring = intval($invoice['invoice_recurring_invoice_id'] ?? 0) ? billingRow('recurring', $invoice['invoice_recurring_invoice_id'], false) : null;
    $client_id = intval($invoice['invoice_client_id']);
    if (!$provider || !$stripe || !$recurring || intval($recurring['recurring_invoice_client_id']) !== $client_id || !preg_match('/^cs_[A-Za-z0-9_]{8,250}$/', $session_id)) {
        return $fail("Autopay couldn't be set up from that link - get in touch and we'll help.");
    }
    $recurring_id = intval($recurring['recurring_invoice_id']);
    $invoice_id = intval($invoice['invoice_id']);
    $invoice_number = billingNumber('invoice', $invoice);

    // The same return twice at once - a double click, a reload - takes turns, and the second finds it done
    $lock = "itflow_autopay_$recurring_id";
    mysqli_query($mysqli, "SELECT GET_LOCK('$lock', 15)");
    try {
        $done = mysqli_fetch_row(mysqli_query($mysqli, "SELECT history_description FROM history WHERE history_recurring_invoice_id = $recurring_id
            AND history_status = 'Autopay' AND history_description LIKE '%" . escapeSql(addcslashes($session_id, '%_\\')) . "%' LIMIT 1"));
        if ($done) {
            return ['ok' => true, 'again' => true, 'emailed' => false, 'card' => preg_match('/ with (.+?) by /u', (string) $done[0], $m) ? $m[1] : '', 'error' => '', 'paid' => '', 'pay_error' => ''];
        }
        if (intval($recurring['recurring_invoice_status']) !== 1 || !empty($recurring['recurring_invoice_archived_at'])) {
            return $fail("This recurring invoice has ended, so autopay wasn't set up. Nothing will be charged.");
        }
        $offer = autopayOfferDetails($invoice, $recurring);
        $customer = billingStripeCustomer($client_id);
        try {
            $session = $stripe->checkout->sessions->retrieve($session_id, []);
            $meta = $session->metadata ? $session->metadata->toArray() : [];
            if ((string) $session->mode !== 'setup' || intval($meta['itflow_autopay_invoice_id'] ?? 0) !== $invoice_id
                || intval($meta['itflow_recurring_invoice_id'] ?? 0) !== $recurring_id || $customer === '' || (string) $session->customer !== $customer) {
                return $fail("That card setup isn't for this invoice - nothing has changed.");
            }
            if ((string) $session->status !== 'complete' || empty($session->setup_intent)) {
                return $fail("Your card wasn't added, so autopay isn't on yet - try again.");
            }
            $setup_intent = $stripe->setupIntents->retrieve(is_string($session->setup_intent) ? $session->setup_intent : $session->setup_intent->id, []);
            $pm_id = is_string($setup_intent->payment_method) ? $setup_intent->payment_method : (string) ($setup_intent->payment_method->id ?? '');
            if ((string) $setup_intent->status !== 'succeeded' || $pm_id === '') {
                return $fail("Your card wasn't added, so autopay isn't on yet - try again.");
            }
            $pm = $stripe->paymentMethods->retrieve($pm_id, []);
        } catch (\Throwable $e) {
            logApp("Stripe", "error", "Setting up autopay from invoice $invoice_number couldn't be confirmed ($session_id): " . $e->getMessage());
            return $fail("We couldn't confirm your card with Stripe just now - reload this page in a minute, or get in touch.");
        }

        // The card - saved once, however often it comes back, and however often it's entered
        $description = cardDescription($pm->card ?? null);
        $saved_id = billingStripeCardSave($stripe, $client_id, $customer, $pm);
        $currency = escapeSql($recurring['recurring_invoice_currency_code']);
        mysqli_query($mysqli, "DELETE FROM recurring_payments WHERE recurring_payment_recurring_invoice_id = $recurring_id");
        mysqli_query($mysqli, "INSERT INTO recurring_payments SET recurring_payment_currency_code = '$currency', recurring_payment_account_id = " . intval($provider['payment_provider_account']) . ",
            recurring_payment_method = 'Credit Card', recurring_payment_recurring_invoice_id = $recurring_id, recurring_payment_saved_payment_id = $saved_id");

        $card = billingCardParts($description)['label'];
        $name = trim((string) ($meta['itflow_consent_name'] ?? '')) ?: 'The client';
        $email = trim((string) ($meta['itflow_consent_email'] ?? ''));
        $who = $email !== '' ? "$name ($email)" : $name;
        $consent = trim((string) ($meta['itflow_consent'] ?? ''));
        $pay_split = trim((string) ($meta['itflow_pay_past_due'] ?? ''));
        billingLog('recurring', $recurring_id, 'Autopay', "Autopay turned on with $card by $who from invoice $invoice_number's link" . ($consent !== '' ? ", agreeing: \"$consent\"" : '')
            . ($pay_split !== '' ? ', and ticked to pay what was past due now' : '') . " - Stripe $session_id");
        logAudit("Recurring Invoice", "Auto Payment", "Guest $who turned on Auto Pay with $card for Recurring Invoice {$offer['number']} from invoice $invoice_number's link", $client_id, $recurring_id);
        appNotify("Autopay", "$name set up autopay for {$recurring['client_name']}'s recurring invoice {$offer['number']} with $card, from invoice $invoice_number's link",
            "/agent/recurring_invoice.php?recurring_invoice_id=$recurring_id", $client_id, $recurring_id);
        $emailed = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && billingEmailReady() && billingMailAutopayOn($email, $name, $offer, $card, $invoice);
        $paid = $pay_split !== '' ? autopayPayPastDue($recurring, $saved_id, $pay_split, "autopay-$session_id", ['name' => $name, 'via' => "setting up autopay from invoice $invoice_number's link"]) : null;
        return ['ok' => true, 'again' => false, 'card' => $card, 'emailed' => $emailed, 'error' => '', 'paid' => $paid && $paid['ok'] ? $paid['text'] : '', 'pay_error' => $paid && !$paid['ok'] ? $paid['error'] : ''];
    } finally {
        mysqli_query($mysqli, "SELECT RELEASE_LOCK('$lock')");
    }
}

/*
 * Tell the team an autopay charge didn't go through (cron/nightly_tasks.php) - the invoice, the client and why,
 * in words. The invoice stays owed, and its reminders carry on as for any other.
 */
function autopayFailedNotify($invoice_id, $number, $client_id, $client_name, $why) {
    appNotify("Autopay Failed", escapeSql("Autopay didn't go through for invoice $number ($client_name) - $why. The invoice is still owed."),
        "/agent/invoice.php?invoice_id=" . intval($invoice_id), intval($client_id), intval($invoice_id));
}

/* ------------------------------------------------------- Choosing and paying */

/**
 * The invoices a client chose to pay, checked: theirs, still open with
 * something left on them, in one currency, no more than a card payment can
 * carry. ['invoices' => [id => row, with balance], 'cents' => [id =>
 * cents], 'total', 'currency', 'numbers', and the card fee when the client
 * pays it - 'fees' => [id => cents], 'fee', 'charge' (total and fee),
 * 'fee_rates'] - or null, with $error for the client. The card limit is on
 * what the invoices come to, without the fee.
 */
function billingPaySelection($client_id, array $invoice_ids, &$error = '') {
    $invoice_ids = array_values(array_unique(array_filter(array_map('intval', $invoice_ids))));
    if (!$invoice_ids) {
        $error = 'Tick the invoices you want to pay';
        return null;
    }
    if (count($invoice_ids) > BILLING_PAY_MAX_INVOICES) {
        $error = 'Pay up to ' . BILLING_PAY_MAX_INVOICES . ' invoices at a time';
        return null;
    }
    $open = [];
    foreach (billingClientOpenInvoices($client_id) as $row) {
        $open[intval($row['invoice_id'])] = $row;
    }
    $selection = ['invoices' => [], 'cents' => [], 'total' => 0.0, 'currency' => '', 'numbers' => []];
    foreach ($invoice_ids as $id) {
        if (!isset($open[$id])) {
            $error = 'One of those invoices has been paid or changed since the page loaded - check the list and try again';
            return null;
        }
        $row = $open[$id];
        $cents = intval(round((floatval($row['invoice_amount']) - floatval($row['paid'])) * 100));
        $currency = strtoupper((string) $row['invoice_currency_code']);
        if ($selection['currency'] !== '' && $currency !== $selection['currency']) {
            $error = 'Those invoices are in different currencies - pay each currency on its own';
            return null;
        }
        $selection['currency'] = $currency;
        $row['balance'] = $cents / 100;
        $selection['invoices'][$id] = $row;
        $selection['cents'][$id] = $cents;
        $selection['numbers'][] = billingNumber('invoice', $row);
    }
    $selection['total'] = array_sum($selection['cents']) / 100;
    if (!billingOnlinePayAllowed($selection['total'])) {
        $error = 'Card payments are limited to under ' . billingMoney(floatval(billingStripeProvider()['payment_provider_threshold'] ?? 0), $selection['currency'])
            . ' at a time - pay fewer invoices at once, or pay another way';
        return null;
    }
    // The card fee - one on the whole payment, shared over the invoices it pays
    $selection['fee_rates'] = billingCardFeeFor($client_id);
    $fee_cents = billingCardFeeCents(array_sum($selection['cents']), $selection['fee_rates']);
    $selection['fees'] = $fee_cents ? billingCardFeeShares($selection['cents'], $fee_cents) : [];
    $selection['fee'] = $fee_cents / 100;
    $selection['charge'] = (array_sum($selection['cents']) + $fee_cents) / 100;
    return $selection;
}

/** A selection's split, as it goes in the payment's metadata - "id:cents,id:cents". */
function billingPaySplit(array $selection) {
    $parts = [];
    foreach ($selection['cents'] as $id => $cents) {
        $parts[] = intval($id) . ':' . intval($cents);
    }
    return implode(',', $parts);
}

/** A split back from a payment's metadata - [invoice_id => cents], or [] when it doesn't read. */
function billingPaySplitParse($split) {
    $out = [];
    foreach (explode(',', (string) $split) as $part) {
        if (!preg_match('/^(\d+):(\d+)$/', trim($part), $m)) {
            return [];
        }
        $out[intval($m[1])] = intval($m[2]);
    }
    return $out;
}

/**
 * What every PaymentIntent for a selection carries - amount (with the card
 * fee), currency, description and the metadata billingStripeBook() books
 * from: itflow_invoices, what each invoice was owed, and itflow_fees, the card
 * fee each carries. $by: the contact paying (name).
 */
function billingStripeIntentParams(array $selection, $client_id, array $by = []) {
    global $mysqli;
    $client_id = intval($client_id);
    $client_name = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = $client_id"))[0] ?? '');
    $numbers = implode(', ', $selection['numbers']);
    $metadata = [
        'itflow_client_id' => $client_id,
        'itflow_client_name' => mb_substr($client_name, 0, 450),
        'itflow_invoices' => billingPaySplit($selection),
        'itflow_invoice_number' => mb_substr($numbers, 0, 450),
        'itflow_paid_by' => mb_substr((string) ($by['name'] ?? ''), 0, 200),
        'itflow_source' => 'client_portal',
    ];
    if (count($selection['cents']) === 1) {
        // The one-invoice key the guest and autopay payments carry
        $metadata['itflow_invoice_id'] = intval(array_key_first($selection['cents']));
    }
    $fee_cents = array_sum($selection['fees'] ?? []);
    if ($fee_cents > 0) {
        $metadata['itflow_fees'] = billingPaySplit(['cents' => $selection['fees']]);
    }
    $charge = (array_sum($selection['cents']) + $fee_cents) / 100;
    return [
        'amount' => array_sum($selection['cents']) + $fee_cents,
        'currency' => strtolower($selection['currency']),
        'description' => mb_substr("ITFlow: $client_name payment of {$selection['currency']} " . number_format($charge, 2, '.', '')
            . ($fee_cents > 0 ? ' (with a ' . number_format($fee_cents / 100, 2, '.', '') . ' card fee)' : '') . " for $numbers", 0, 1000),
        'metadata' => $metadata,
        'payment_method_types' => ['card'],
    ];
}

/**
 * Charge one of the client's saved cards for a selection, there and then.
 * $idempotency_key keeps a form sent twice to one charge. ['ok' => true,
 * 'pi' => the PaymentIntent] or ['ok' => false, 'error' => for the client].
 */
function billingStripeChargeSaved(array $selection, $client_id, $saved_payment_id, $idempotency_key, array $by = []) {
    global $mysqli;
    $provider = billingStripeProvider();
    $client_id = intval($client_id);
    $saved_payment_id = intval($saved_payment_id);
    $customer = billingStripeCustomer($client_id);
    $card = $provider ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT saved_payment_provider_method, saved_payment_description FROM client_saved_payment_methods
        WHERE saved_payment_id = $saved_payment_id AND saved_payment_client_id = $client_id AND saved_payment_provider_id = " . intval($provider['payment_provider_id']) . " LIMIT 1")) : null;
    if (!$provider || !$card || $customer === '') {
        return ['ok' => false, 'error' => 'That card is no longer saved - choose another'];
    }
    // Expired as it was saved - Stripe may have the card the bank sent in its place (cardRefresh())
    if (billingCardParts($card['saved_payment_description'])['expired']
        && billingCardParts(cardRefresh(['saved_payment_id' => $saved_payment_id, 'saved_payment_client_id' => $client_id] + $card) ?? $card['saved_payment_description'])['expired']) {
        return ['ok' => false, 'error' => 'That card has expired - choose another or pay with a new card'];
    }
    $params = billingStripeIntentParams($selection, $client_id, $by) + [
        'customer' => $customer,
        'payment_method' => (string) $card['saved_payment_provider_method'],
        'off_session' => true,
        'confirm' => true,
    ];
    try {
        $pi = billingStripeClient()->paymentIntents->create($params, ['idempotency_key' => 'itflow-portal-' . $idempotency_key]);
    } catch (\Stripe\Exception\CardException $e) {
        $code = (string) $e->getStripeCode();
        logApp("Stripe", "warning", "Saved card payment declined for client $client_id: " . $e->getMessage());
        return ['ok' => false, 'error' => $code === 'authentication_required'
            ? 'Your bank wants to confirm this payment - choose A new card and enter the card details to approve it'
            : 'Your card was declined: ' . rtrim($e->getMessage(), '.') . '. Try another card'];
    } catch (\Throwable $e) {
        if (billingStripeCustomerGone($e)) {
            billingStripeCustomerForget($client_id, $customer);
            return ['ok' => false, 'error' => 'Your saved cards are no longer with Stripe - nothing was charged. Pay with a new card, and save it again if you want one on file'];
        }
        logApp("Stripe", "error", "Saved card payment failed for client $client_id: " . $e->getMessage());
        return ['ok' => false, 'error' => 'The payment could not be made just now - nothing was charged. Try again in a moment'];
    }
    if ($pi->status !== 'succeeded') {
        return ['ok' => false, 'error' => 'The payment did not go through - nothing was charged. Try another card'];
    }
    return ['ok' => true, 'pi' => $pi];
}

/**
 * The PaymentIntent the checkout page takes a new card with - $reuse_id's,
 * when it is still waiting for a card and asks for the same amount and
 * split, else a new one (and the old one cancelled). Throws on Stripe errors.
 */
function billingStripeCheckoutIntent(array $selection, $client_id, array $by = [], $reuse_id = '') {
    $stripe = billingStripeClient();
    $params = billingStripeIntentParams($selection, $client_id, $by);
    $customer = billingStripeCustomer($client_id);
    if ($customer !== '') {
        $params['customer'] = $customer;
    }
    if (preg_match('/^pi_[A-Za-z0-9_]+$/', (string) $reuse_id)) {
        try {
            $old = $stripe->paymentIntents->retrieve($reuse_id);
            $waiting = in_array($old->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true);
            if ($waiting && intval($old->amount) === intval($params['amount']) && ($old->metadata['itflow_invoices'] ?? '') === $params['metadata']['itflow_invoices']
                && (string) ($old->metadata['itflow_fees'] ?? '') === (string) ($params['metadata']['itflow_fees'] ?? '')
                && intval($old->metadata['itflow_client_id'] ?? 0) === intval($client_id)) {
                return $old;
            }
            if ($waiting) {
                $stripe->paymentIntents->cancel($reuse_id);
            }
        } catch (\Throwable $e) {
            // Gone or not cancellable - a new one is made below either way
        }
    }
    try {
        return $stripe->paymentIntents->create($params);
    } catch (\Stripe\Exception\InvalidRequestException $e) {
        // A customer Stripe no longer has - forgotten, and this payment goes ahead without one
        if (!isset($params['customer']) || !billingStripeCustomerGone($e)) {
            throw $e;
        }
        billingStripeCustomerForget($client_id, $params['customer']);
        unset($params['customer']);
        return $stripe->paymentIntents->create($params);
    }
}

/* ------------------------------------------------------------------ Booking */

/**
 * Book a card payment that went through: one payment per invoice in its
 * split, dated the day it was made, into Stripe's account, referenced
 * "Stripe - pi_...", and each invoice's status from its payments. A card fee
 * it carried goes on each invoice as a line first (billingCardFeeAdd()), and
 * the invoice's payment is what it was owed and its fee. The money
 * has been taken, so an invoice paid some other way meanwhile (now overpaid)
 * or no longer open is booked all the same and flagged to the agents. Booked
 * once: another call for the same payment finds it and books nothing.
 *
 * $pi: the PaymentIntent (or the same as an array). $client_id: whose it
 * must be. $by: name (who paid), how ('Online card', 'Saved card'), via
 * (words for the history - "in the client portal").
 *
 * ['ok', 'error', 'applied' => [['invoice' => billingRow(), 'amount']],
 *  'payment_id' (the first), 'already' (booked before)]
 */
function billingStripeBook($pi, $client_id, array $by = []) {
    global $mysqli;
    $pi = $pi instanceof \Stripe\StripeObject ? $pi->toArray() : (array) json_decode(json_encode($pi), true);
    $client_id = intval($client_id);
    $pi_id = (string) ($pi['id'] ?? '');
    $fail = function ($error) {
        return ['ok' => false, 'error' => $error, 'applied' => [], 'payment_id' => 0, 'already' => false];
    };
    if (!preg_match('/^pi_[A-Za-z0-9_]+$/', $pi_id)) {
        return $fail('not a payment');
    }
    if (($pi['status'] ?? '') !== 'succeeded') {
        return $fail('not succeeded');
    }
    $received = intval($pi['amount_received'] ?? 0);
    if ($received <= 0 || $received !== intval($pi['amount'] ?? -1)) {
        return $fail('amount not received in full');
    }
    $metadata = (array) ($pi['metadata'] ?? []);
    if (intval($metadata['itflow_client_id'] ?? 0) !== $client_id) {
        return $fail('not this client');
    }
    $fees = billingCardFeeSplit($metadata);
    if (isset($metadata['itflow_fees']) && (string) $metadata['itflow_fees'] !== '' && !$fees) {
        return $fail('card fee does not read');
    }
    $split = billingPaySplitParse($metadata['itflow_invoices'] ?? '');
    if (!$split && intval($metadata['itflow_invoice_id'] ?? 0)) {
        $split = [intval($metadata['itflow_invoice_id']) => $received - array_sum($fees)];
    }
    if (!$split || array_sum($split) + array_sum($fees) !== $received || array_diff_key($fees, $split)) {
        return $fail('split does not add up');
    }

    $currency = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($pi['currency'] ?? '')));
    $invoices = [];
    foreach ($split as $invoice_id => $cents) {
        $invoice = billingRow('invoice', $invoice_id, false);
        if (!$invoice || intval($invoice['client_id']) !== $client_id || strtoupper((string) $invoice['invoice_currency_code']) !== $currency || $cents <= 0) {
            return $fail("invoice $invoice_id does not fit");
        }
        $invoices[$invoice_id] = $invoice;
    }

    $reference = escapeSql("Stripe - $pi_id");
    $lock = escapeSql('itflow_pi_' . $pi_id);
    if (intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT GET_LOCK('$lock', 15)"))[0] ?? 0) !== 1) {
        return $fail('busy');
    }

    $booked = mysqli_fetch_row(mysqli_query($mysqli, "SELECT payment_id FROM payments
        JOIN invoices ON invoice_id = payment_invoice_id
        WHERE payment_reference = '$reference' AND invoice_client_id = $client_id ORDER BY payment_id ASC LIMIT 1"));
    if ($booked) {
        mysqli_query($mysqli, "SELECT RELEASE_LOCK('$lock')");
        $applied = [];
        foreach ($invoices as $invoice_id => $invoice) {
            $applied[] = ['invoice' => billingRow('invoice', $invoice_id, false), 'amount' => ($split[$invoice_id] + ($fees[$invoice_id] ?? 0)) / 100];
        }
        return ['ok' => true, 'error' => '', 'applied' => $applied, 'payment_id' => intval($booked[0]), 'already' => true];
    }

    $provider = billingStripeProvider();
    $account_id = intval($provider['payment_provider_account'] ?? 0);
    $date = date('Y-m-d', intval($pi['created'] ?? time()) ?: time());
    $total = $received / 100;
    $name = trim((string) ($by['name'] ?? ''));
    $via = trim((string) ($by['via'] ?? ''));
    $many = count($invoices) > 1;
    $dev = empty($pi['livemode']) ? ' (DEV MODE)' : '';
    $applied = [];
    $first_payment_id = 0;

    foreach ($invoices as $invoice_id => $invoice) {
        $fee = ($fees[$invoice_id] ?? 0) / 100;
        $amount = ($split[$invoice_id] + ($fees[$invoice_id] ?? 0)) / 100;
        $status_before = (string) $invoice['invoice_status'];
        billingCardFeeAdd($invoice_id, $fee, $date);
        mysqli_query($mysqli, "INSERT INTO payments SET payment_date = '$date', payment_amount = $amount, payment_currency_code = '" . escapeSql($currency) . "',
            payment_account_id = $account_id, payment_method = 'Stripe', payment_reference = '$reference', payment_invoice_id = $invoice_id");
        $first_payment_id = $first_payment_id ?: intval(mysqli_insert_id($mysqli));
        $status = updateInvoiceStatusFromPayments($invoice_id);
        $invoice = billingRow('invoice', $invoice_id, false);
        $number = billingNumber('invoice', $invoice);
        $money = billingMoney($amount, $currency);

        billingLog('invoice', $invoice_id, $status, "Paid $money online by card" . ($fee > 0 ? ', with a ' . billingMoney($fee, $currency) . ' card fee' : '') . ($name !== '' ? " - $name" : '') . ($via !== '' ? " $via" : '')
            . ($many ? ', in one payment of ' . billingMoney($total, $currency) . ' for ' . count($invoices) . ' invoices' : ''));

        $state = invoiceState($invoice, invoicePaid($invoice_id));
        if (!in_array($status_before, invoiceOpenStatuses(), true) || $state['balance'] < 0) {
            appNotify("Invoice Payment", escapeSql("Check $number for {$invoice['client_name']}: a card payment of $money went on it"
                . ($state['balance'] < 0 ? ' and it is now overpaid by ' . billingMoney(-$state['balance'], $currency) : " while it was $status_before")),
                "/agent/invoice.php?invoice_id=$invoice_id", $client_id);
        }
        if ($status === 'Paid') {
            triggerCustomAction('invoice_pay', $invoice_id);
        }
        logAudit("Invoice", "Payment", escapeSql(($name !== '' ? $name : 'Client') . " paid $money on invoice $number by card" . ($fee > 0 ? ', with a ' . billingMoney($fee, $currency) . ' card fee' : '') . ($via !== '' ? " $via" : '') . " - $pi_id$dev"), $client_id, $invoice_id);
        $applied[] = ['invoice' => $invoice, 'amount' => $amount];
    }

    mysqli_query($mysqli, "SELECT RELEASE_LOCK('$lock')");

    $client_name = (string) $applied[0]['invoice']['client_name'];
    $who = $name !== '' ? " ($name" . ($via !== '' ? ", $via" : '') . ')' : '';
    if ($many) {
        appNotify("Invoice Paid", escapeSql("$client_name paid " . count($applied) . ' invoices online - ' . billingMoney($total, $currency) . $who), "/agent/invoices.php?client_id=$client_id", $client_id);
    } else {
        $number = billingNumber('invoice', $applied[0]['invoice']);
        appNotify("Invoice Paid", escapeSql("Invoice $number has been paid by $client_name$who"), "/agent/invoice.php?invoice_id=" . intval($applied[0]['invoice']['invoice_id']), $client_id);
    }

    if (billingEmailReady()) {
        billingPaymentReceiptSend($applied, ['date' => $date, 'method' => 'Card', 'reference' => "Stripe - $pi_id", 'how' => $by['how'] ?? 'Online card'], true);
    }

    return ['ok' => true, 'error' => '', 'applied' => $applied, 'payment_id' => $first_payment_id, 'already' => false];
}

/* --------------------------------------------------------- Payment history */

/** SQL that keys the payments made together - one card payment over several invoices shares a date, method and reference. */
function billingPaymentGroupKeySql() {
    return "IF(COALESCE(payment_reference, '') <> '', CONCAT(payment_date, '|', payment_method, '|', payment_reference, '|', payment_currency_code), CONCAT('#', payment_id))";
}

/**
 * A client's payments, newest first, the parts of one payment together:
 * id (the first), date, method, reference, currency, total, count and
 * numbers (the invoices). ['rows' => ..., 'total' => how many payments].
 */
function billingClientPayments($client_id, $limit = 20, $offset = 0) {
    global $mysqli;
    $client_id = intval($client_id);
    $limit = max(1, intval($limit));
    $offset = max(0, intval($offset));
    $key = billingPaymentGroupKeySql();
    $from = "FROM payments JOIN invoices ON invoice_id = payment_invoice_id
        WHERE invoice_client_id = $client_id AND payment_archived_at IS NULL";
    $total = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(DISTINCT $key) $from"))[0] ?? 0);
    $rows = [];
    $sql = mysqli_query($mysqli, "SELECT MIN(payment_id) AS payment_id, MAX(payment_date) AS payment_date, MAX(payment_method) AS payment_method,
            MAX(payment_reference) AS payment_reference, MAX(payment_currency_code) AS payment_currency_code, SUM(payment_amount) AS amount, COUNT(*) AS invoices,
            GROUP_CONCAT(CONCAT(invoice_prefix, invoice_number) ORDER BY invoice_date, invoice_number SEPARATOR ', ') AS numbers
        $from
        GROUP BY $key
        ORDER BY MAX(payment_date) DESC, MIN(payment_id) DESC
        LIMIT $limit OFFSET $offset");
    while ($row = mysqli_fetch_assoc($sql)) {
        $rows[] = $row;
    }
    return ['rows' => $rows, 'total' => $total];
}

/**
 * One payment as a receipt - the payment $payment_id belongs to, with the
 * other invoices it paid: date, method, reference, currency, total and
 * lines (each payment with its invoice). Null when it isn't the client's.
 */
function billingPaymentReceipt($payment_id, $client_id) {
    global $mysqli;
    $payment_id = intval($payment_id);
    $client_id = intval($client_id);
    $key = billingPaymentGroupKeySql();
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT $key AS group_key FROM payments JOIN invoices ON invoice_id = payment_invoice_id
        WHERE payment_id = $payment_id AND invoice_client_id = $client_id AND payment_archived_at IS NULL"));
    if (!$row) {
        return null;
    }
    $group = escapeSql($row['group_key']);
    $lines = [];
    $sql = mysqli_query($mysqli, "SELECT payment_id, payment_date, payment_amount, payment_currency_code, payment_method, payment_reference, payment_created_at,
            invoice_id, invoice_prefix, invoice_number, invoice_scope, invoice_date, invoice_amount, invoice_status, invoice_due, invoice_currency_code,
            (SELECT COALESCE(SUM(p2.payment_amount), 0) FROM payments p2 WHERE p2.payment_invoice_id = invoice_id) AS paid
        FROM payments JOIN invoices ON invoice_id = payment_invoice_id
        WHERE invoice_client_id = $client_id AND payment_archived_at IS NULL AND $key = '$group'
        ORDER BY invoice_date ASC, invoice_number ASC");
    while ($line = mysqli_fetch_assoc($sql)) {
        $lines[] = $line;
    }
    if (!$lines) {
        return null;
    }
    return [
        'id' => intval($lines[0]['payment_id']),
        'date' => $lines[0]['payment_date'],
        'method' => (string) $lines[0]['payment_method'],
        'reference' => (string) $lines[0]['payment_reference'],
        'currency' => (string) $lines[0]['payment_currency_code'],
        'total' => round(array_sum(array_map('floatval', array_column($lines, 'payment_amount'))), 2),
        'lines' => $lines,
    ];
}

/** How a payment was made, in words for the client - "Card", "Check", "Bank transfer". */
function billingPaymentMethodText($method, $reference = '') {
    $method = trim((string) $method);
    if (strcasecmp($method, 'Stripe') === 0 || stripos((string) $reference, 'Stripe - pi_') === 0) {
        return 'Card';
    }
    return $method !== '' ? $method : 'Payment';
}
