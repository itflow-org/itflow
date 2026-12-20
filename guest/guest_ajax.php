<?php

/*
 * guest_ajax.php
 * Similar to post.php/ajax.php, but for unauthenticated requests using Asynchronous JavaScript
 * Always returns data in JSON format, unless otherwise specified
 */

require_once "../config.php";

// Set Timezone
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";


/*
 * Creates & Returns a Stripe Payment Intent for a particular invoice ID
 */

if (isset($_GET['stripe_create_pi'])) {

    header('Content-Type: application/json');

    // Params from POST (guest_pay_invoice_stripe.js)
    $jsonStr = file_get_contents('php://input');
    $jsonObj = json_decode($jsonStr, true);
    $invoice_id = intval($jsonObj['invoice_id']);
    $url_key = escapeSql($jsonObj['url_key']);

    // Query invoice details
    $invoice_sql = mysqli_query(
        $mysqli,
        "SELECT client_id, client_name, invoice_amount, invoice_currency_code, invoice_number,
            invoice_prefix FROM invoices
        LEFT JOIN clients ON invoice_client_id = client_id
        WHERE invoice_id = $invoice_id
        AND invoice_url_key = '$url_key'
        AND invoice_status NOT IN ('Draft','Paid','Cancelled','Non-Billable')
        LIMIT 1"
    );
    if (!$invoice_sql || mysqli_num_rows($invoice_sql) !== 1) {
        exit(json_encode(['error' => 'This invoice is paid, or no longer open for payment']));
    }

    // The prefix, currency and name as they are - they go to Stripe, not onto a page
    $row = mysqli_fetch_assoc($invoice_sql);
    $invoice_prefix = (string) $row['invoice_prefix'];
    $invoice_number = intval($row['invoice_number']);
    $invoice_amount = floatval($row['invoice_amount']);
    $invoice_currency_code = (string) $row['invoice_currency_code'];
    $client_id = intval($row['client_id']);
    $client_name = (string) $row['client_name'];

    // Add up all the payments for the invoice and get the total amount paid to the invoice
    $sql_amount_paid = mysqli_query($mysqli, "SELECT SUM(payment_amount) AS amount_paid FROM payments WHERE payment_invoice_id = $invoice_id");
    $row_amt = mysqli_fetch_assoc($sql_amount_paid);
    $amount_paid = floatval($row_amt['amount_paid']);
    $balance_to_pay = $invoice_amount - $amount_paid;

    $balance_to_pay = round($balance_to_pay, 2);

    // In whole cents - a balance under 1.00 can still be paid, and nothing owed (or overpaid) can't
    if (intval(round($balance_to_pay * 100)) <= 0) {
        exit(json_encode(['error' => 'Nothing is owed on this invoice']));
    }

    // Setup Stripe from payment_providers
    $stripe_provider = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT payment_provider_id, payment_provider_private_key FROM payment_providers WHERE payment_provider_name = 'Stripe' AND payment_provider_active = 1 LIMIT 1"));
    if (!$stripe_provider) {
        exit(json_encode(['error' => 'Paying online is not available just now']));
    }
    // Under Stripe's limit (Admin > Integrations > Payment Providers), as the invoice's Pay button
    if (!billingOnlinePayAllowed($invoice_amount)) {
        exit(json_encode(['error' => 'This invoice is over the limit for paying online - please get in touch to pay it another way']));
    }
    $stripe_provider_id = intval($stripe_provider['payment_provider_id']);
    $stripe_secret_key = $stripe_provider['payment_provider_private_key'];

    require_once '../includes/stripe_init.php';

    // Get client's Stripe customer ID
    $stripe_customer_query = mysqli_query($mysqli, "
        SELECT payment_provider_client FROM client_payment_provider
        WHERE client_id = $client_id AND payment_provider_id = $stripe_provider_id
        LIMIT 1
    ");
    $stripe_customer = mysqli_fetch_assoc($stripe_customer_query);
    $stripe_customer_id = $stripe_customer ? escapeSql($stripe_customer['payment_provider_client']) : null;

    // The card fee, when the client pays it - as guest_pay_invoice_stripe.php showed it, and booked from itflow_fees on the way back
    $balance_cents = intval(round($balance_to_pay * 100));
    $fee_cents = billingCardFeeCents($balance_cents, billingCardFeeFor($client_id));
    $pi_metadata = [
        'itflow_client_id' => $client_id,
        'itflow_client_name' => $client_name,
        'itflow_invoice_number' => $invoice_prefix . $invoice_number,
        'itflow_invoice_id' => $invoice_id,
    ];
    if ($fee_cents > 0) {
        $pi_metadata['itflow_fees'] = "$invoice_id:$fee_cents";
    }

    $pi_description = "ITFlow: $client_name payment of $invoice_currency_code " . number_format(($balance_cents + $fee_cents) / 100, 2, '.', '')
        . ($fee_cents > 0 ? ' (with a ' . number_format($fee_cents / 100, 2, '.', '') . ' card fee)' : '') . " for $invoice_prefix$invoice_number";

    try {
        \Stripe\Stripe::setApiKey($stripe_secret_key);

        $pi_params = [
            'amount' => $balance_cents + $fee_cents, // Stripe expects cents
            'currency' => $invoice_currency_code,
            'description' => $pi_description,
            'metadata' => $pi_metadata,
            'payment_method_types' => ['card'],
            'customer' => $stripe_customer_id,
        ];
        try {
            $paymentIntent = \Stripe\PaymentIntent::create($pi_params);
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            // A customer Stripe no longer has - forgotten (next time they are set up again), and this payment goes ahead without one
            if (!$stripe_customer_id || !billingStripeCustomerGone($e)) {
                throw $e;
            }
            billingStripeCustomerForget($client_id, $stripe_customer_id);
            unset($pi_params['customer']);
            $paymentIntent = \Stripe\PaymentIntent::create($pi_params);
        }

        $output = [
            'clientSecret' => $paymentIntent->client_secret,
        ];

        echo json_encode($output);

    } catch (\Throwable $e) {
        http_response_code(500);
        error_log("Stripe PI create failed (invoice $invoice_id): " . $e->getMessage());
        echo json_encode(['error' => $e->getMessage()]);
    }

    exit;
}

/*
 * Starts setting autopay up from an invoice's link (guest_autopay.php,
 * js/guest_autopay_stripe.js) - the client secret of Stripe's form to add
 * the card (autopayCheckoutStart(), functions/billing_pay.php). Posted:
 * invoice_id, url_key, name, email and agree, and pay_past_due with
 * pay_past_due_split when they ticked to pay what is past due now too. The
 * invoice's link key is the only proof, matched exactly.
 */
// A new card in place of one on autopay running out - from the reminder's link (guest/guest_card_update.php, cardUpdateCheckoutStart())
if (isset($_GET['guest_card_update_checkout'])) {

    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    // logAudit() reads these globals - without them guest audit rows have no IP
    $session_ip = escapeSql(getIP());
    $session_user_agent = escapeSql(mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250));

    $card = cardUpdateRow($_POST['card'] ?? 0, is_string($_POST['key'] ?? null) ? $_POST['key'] : '');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$card) {
        http_response_code(404);
        echo json_encode(['error' => "This link isn't working - open it again from the email."]);
        exit;
    }
    if (empty($_POST['agree'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Tick the box to agree to autopay first.']);
        exit;
    }

    $error = '';
    $secret = cardUpdateCheckoutStart($card, is_string($_POST['name'] ?? null) ? $_POST['name'] : '', is_string($_POST['email'] ?? null) ? $_POST['email'] : '', $error);
    if ($secret === '') {
        http_response_code(400);
        echo json_encode(['error' => $error]);
        exit;
    }
    echo json_encode(['clientSecret' => $secret]);
    exit;
}

if (isset($_GET['guest_autopay_checkout'])) {

    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    // logAudit() reads these globals - without them guest audit rows have no IP
    $session_ip = escapeSql(getIP());
    $session_user_agent = escapeSql(mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250));

    $invoice = billingRow('invoice', intval($_POST['invoice_id'] ?? 0), false);
    $url_key = is_string($_POST['url_key'] ?? null) ? $_POST['url_key'] : '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$invoice || (string) $invoice['invoice_url_key'] === '' || !hash_equals((string) $invoice['invoice_url_key'], $url_key)
        || guestLinkExpired('invoice', $invoice['invoice_id'])) {
        http_response_code(404);
        echo json_encode(['error' => "This invoice link isn't working - open it again from the email."]);
        exit;
    }
    if (empty($_POST['agree'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Tick the box to agree to autopay first.']);
        exit;
    }

    $error = '';
    $pay_split = !empty($_POST['pay_past_due']) && is_string($_POST['pay_past_due_split'] ?? null) ? $_POST['pay_past_due_split'] : '';
    $secret = autopayCheckoutStart($invoice, is_string($_POST['name'] ?? null) ? $_POST['name'] : '', is_string($_POST['email'] ?? null) ? $_POST['email'] : '', $pay_split, $error);
    if ($secret === '') {
        http_response_code(400);
        echo json_encode(['error' => $error]);
        exit;
    }
    echo json_encode(['clientSecret' => $secret]);
    exit;
}
