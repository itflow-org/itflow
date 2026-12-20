<?php

/*
 * ITFlow - Payment providers (Admin > Integrations > Payment Providers)
 *
 * The services clients pay invoices by card through - Stripe, for now. Each
 * has its keys (live or test, as the keys say), whether it is on, the account
 * its payments go into, the invoices it is too small for (the card limit),
 * whether its fees are recorded as expenses - every few minutes, by
 * cron/payment_provider_fees.php - and whether clients pay a card fee to cover
 * them. Paying through one is functions/billing_pay.php.
 *
 * A provider is saved only once it is right: its keys look like that
 * provider's, come from the same mode, and - when they are new or changed -
 * the provider takes the secret one. The Add and Edit window asks first
 * (check_payment_provider), so what is wrong is said beside it while the
 * window stays open.
 */

/* The providers ITFlow can take payments through - by name, what their keys look like and where they are. */
function paymentProviderKinds() {
    return [
        'Stripe' => [
            'icon' => 'fab fa-stripe-s',
            'public' => '/^pk_(live|test)_[A-Za-z0-9]{8,}$/',
            'secret' => '/^(sk|rk)_(live|test)_[A-Za-z0-9]{8,}$/',
            'public_example' => 'pk_live_...',
            'secret_example' => 'sk_live_...',
            'keys_url' => 'https://dashboard.stripe.com/apikeys',
        ],
    ];
}

/* Live or test, as a key says - '' when it says neither. */
function paymentProviderMode($key) {
    return preg_match('/^[a-z]{2}_(live|test)_/', (string) $key, $m) ? $m[1] : '';
}

/* One provider's row, with its account, vendor and category names - null when there is none. */
function paymentProviderRow($provider_id) {
    global $mysqli;
    $provider_id = intval($provider_id);
    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT payment_providers.*, account_name, account_archived_at, vendor_name, category_name
        FROM payment_providers
        LEFT JOIN accounts ON account_id = payment_provider_account
        LEFT JOIN vendors ON vendor_id = payment_provider_expense_vendor AND payment_provider_expense_vendor > 0
        LEFT JOIN categories ON category_id = payment_provider_expense_category AND payment_provider_expense_category > 0
        WHERE payment_provider_id = $provider_id LIMIT 1")) ?: null;
}

/* What goes with a provider when it is deleted - its saved cards, the recurring invoices that autopay with them, and the clients it knows. */
function paymentProviderTies($provider_id) {
    global $mysqli;
    $provider_id = intval($provider_id);
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT
        (SELECT COUNT(*) FROM client_saved_payment_methods WHERE saved_payment_provider_id = $provider_id),
        (SELECT COUNT(*) FROM recurring_payments JOIN client_saved_payment_methods ON saved_payment_id = recurring_payment_saved_payment_id WHERE saved_payment_provider_id = $provider_id),
        (SELECT COUNT(*) FROM client_payment_provider WHERE payment_provider_id = $provider_id)"));
    return ['cards' => intval($row[0]), 'autopay' => intval($row[1]), 'clients' => intval($row[2])];
}

/* "3 saved cards, autopay on 2 recurring invoices" - what paymentProviderTies() counted, in words ('' when nothing). */
function paymentProviderTiesText(array $ties) {
    $parts = [];
    if ($ties['cards']) {
        $parts[] = $ties['cards'] . ' saved card' . ($ties['cards'] === 1 ? '' : 's');
    }
    if ($ties['autopay']) {
        $parts[] = 'autopay on ' . $ties['autopay'] . ' recurring invoice' . ($ties['autopay'] === 1 ? '' : 's');
    }
    if ($ties['clients']) {
        $parts[] = 'the link to ' . $ties['clients'] . ' client' . ($ties['clients'] === 1 ? '' : 's') . ' as its customers';
    }
    if (count($parts) > 1) {
        $last = array_pop($parts);
        return implode(', ', $parts) . ' and ' . $last;
    }
    return $parts[0] ?? '';
}

/* The card fee clients pay as it reads - "2.9% + $0.30", or "Off". */
function paymentProviderCardFeeText($row) {
    $rates = billingCardFeeRates($row);
    return $rates ? billingCardFeeText($rates) : 'Off';
}

/* A card limit as it reads - "Under $1,000.00", or "No limit". */
function paymentProviderLimitText($threshold) {
    $threshold = round(floatval($threshold), 2);
    return $threshold > 0 ? 'Under ' . billingMoney($threshold) : 'No limit';
}

/*
 * What a provider's form sent, checked against what is saved ($before, null
 * for a new one) - [the columns to save, errors by field]. Keys: one that
 * isn't that provider's shape, or one live and one test, is wrong; a secret
 * left empty stays as saved. Fees are recorded with a vendor and a category,
 * or not at all. The card fee clients pay is a percent and a fixed part, at
 * least one of them more than nothing; turned off, both stay as saved.
 */
function paymentProviderCheck(array $post, $before = null) {
    global $mysqli;
    $errors = [];
    $kinds = paymentProviderKinds();
    $name = $before ? (string) $before['payment_provider_name'] : trim((string) ($post['provider'] ?? ''));
    $kind = $kinds[$name] ?? null;
    if (!$before) {
        if (!$kind) {
            $errors['provider'] = 'Pick one of these.';
        } elseif (mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM payment_providers WHERE payment_provider_name = '" . escapeSql($name) . "' LIMIT 1"))) {
            $errors['provider'] = "$name is set up already - edit it instead.";
        }
    }

    $description = trim(preg_replace('/\s+/u', ' ', (string) ($post['description'] ?? '')));
    if (mb_strlen($description) > 250) {
        $errors['description'] = 'Up to 250 characters.';
    }

    // The keys - the secret one left empty stays as saved
    $public_key = trim((string) ($post['public_key'] ?? ''));
    $secret_typed = trim((string) ($post['private_key'] ?? ''));
    $secret_key = $secret_typed !== '' ? $secret_typed : (string) ($before['payment_provider_private_key'] ?? '');
    if ($kind) {
        if ($public_key === '') {
            $errors['public_key'] = "The publishable key - it starts {$kind['public_example']}";
        } elseif (mb_strlen($public_key) > 250 || !preg_match($kind['public'], $public_key)) {
            $errors['public_key'] = "That isn't a publishable key - it starts {$kind['public_example']}";
        }
        if ($secret_key === '') {
            $errors['private_key'] = "The secret key - it starts {$kind['secret_example']}";
        } elseif ($secret_typed !== '' && (mb_strlen($secret_typed) > 250 || !preg_match($kind['secret'], $secret_typed))) {
            $errors['private_key'] = "That isn't a secret key - it starts {$kind['secret_example']}, or rk_ for a restricted key.";
        }
        if (!isset($errors['public_key']) && !isset($errors['private_key']) && paymentProviderMode($secret_key) === '') {
            $errors['private_key'] = "The saved secret key doesn't say whether it is live or test - type it in again.";
        } elseif (!isset($errors['public_key']) && !isset($errors['private_key']) && paymentProviderMode($public_key) !== paymentProviderMode($secret_key)) {
            $errors['private_key'] = 'One key is a ' . paymentProviderMode($public_key) . ' key and the other a ' . paymentProviderMode($secret_key) . ' one - both have to be live, or both test.';
        }
    }

    // Where payments go - an open account, or the one it is set to
    $account_id = intval($post['account'] ?? 0);
    $account = $account_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT account_id, account_archived_at FROM accounts WHERE account_id = $account_id LIMIT 1")) : null;
    if (!$account || ($account['account_archived_at'] && $account_id !== intval($before['payment_provider_account'] ?? 0))) {
        $errors['account'] = 'Pick the account its payments go into.';
    }

    // The card limit - empty, or 0, for none
    $threshold_text = str_replace([',', ' '], '', trim((string) ($post['threshold'] ?? '')));
    $threshold = 0.0;
    if ($threshold_text !== '') {
        if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/', $threshold_text)) {
            $errors['threshold'] = 'A sum of money, as 1000 or 1000.50 - or empty for no limit.';
        } else {
            $threshold = round(floatval($threshold_text), 2);
        }
    }

    // Its fees - recorded under a vendor of yours and an expense category, or not at all
    $vendor_id = 0;
    $category_id = 0;
    if (!empty($post['record_fees'])) {
        $vendor_id = intval($post['expense_vendor'] ?? 0);
        $category_id = intval($post['expense_category'] ?? 0);
        $vendor = $vendor_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT vendor_id, vendor_archived_at FROM vendors WHERE vendor_id = $vendor_id AND " . vendorOursSql() . " LIMIT 1")) : null;
        if (!$vendor || ($vendor['vendor_archived_at'] && $vendor_id !== intval($before['payment_provider_expense_vendor'] ?? 0))) {
            $errors['expense_vendor'] = 'Pick the vendor its fees are paid to - one of your own, as ' . ($name !== '' ? $name : 'Stripe') . '.';
        }
        $category = $category_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT category_id, category_archived_at FROM categories WHERE category_id = $category_id AND category_type = 'Expense' LIMIT 1")) : null;
        if (!$category || ($category['category_archived_at'] && $category_id !== intval($before['payment_provider_expense_category'] ?? 0))) {
            $errors['expense_category'] = 'Pick the expense category they go under, as Processing Fee.';
        }
    }

    // The card fee clients pay - what the provider charges on a card payment. Off, its rates stay as they were for next time.
    $card_fee = !empty($post['card_fee']) ? 1 : 0;
    $card_fee_percent = round(floatval($before['payment_provider_card_fee_percent'] ?? 0), 2);
    $card_fee_fixed = round(floatval($before['payment_provider_card_fee_fixed'] ?? 0), 2);
    if ($card_fee) {
        $percent_text = str_replace(['%', ' '], '', trim((string) ($post['card_fee_percent'] ?? '')));
        $fixed_text = str_replace([',', ' '], '', trim((string) ($post['card_fee_fixed'] ?? '')));
        if ($percent_text !== '' && (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $percent_text) || floatval($percent_text) > 15)) {
            $errors['card_fee_percent'] = 'A percent from 0 to 15, as 2.9.';
        } else {
            $card_fee_percent = round(floatval($percent_text), 2);
        }
        if ($fixed_text !== '' && (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $fixed_text) || floatval($fixed_text) > 100)) {
            $errors['card_fee_fixed'] = 'A sum up to 100, as 0.30.';
        } else {
            $card_fee_fixed = round(floatval($fixed_text), 2);
        }
        if (!isset($errors['card_fee_percent']) && !isset($errors['card_fee_fixed']) && $card_fee_percent <= 0 && $card_fee_fixed <= 0) {
            $errors['card_fee_percent'] = "What $name charges on a card payment - a percent, a fixed part or both.";
        }
    }

    $after = [
        'payment_provider_name' => $name,
        'payment_provider_description' => $description,
        'payment_provider_public_key' => $public_key,
        'payment_provider_private_key' => $secret_key,
        'payment_provider_threshold' => $threshold,
        'payment_provider_active' => $before ? (!empty($post['active']) ? 1 : 0) : 1,
        'payment_provider_account' => $account_id,
        'payment_provider_expense_vendor' => $vendor_id,
        'payment_provider_expense_category' => $category_id,
        'payment_provider_card_fee' => $card_fee,
        'payment_provider_card_fee_percent' => $card_fee_percent,
        'payment_provider_card_fee_fixed' => $card_fee_fixed,
    ];
    return [$after, $errors];
}

/* Whether the keys are new or changed - only then is the provider asked about them. */
function paymentProviderKeysChanged(array $after, $before = null) {
    return !$before || $after['payment_provider_public_key'] !== (string) $before['payment_provider_public_key']
        || $after['payment_provider_private_key'] !== (string) $before['payment_provider_private_key'];
}

/*
 * Ask the provider whether it takes the secret key - ['ok' => bool, 'error'
 * => what is wrong, for the secret key field, 'account' => its name, email
 * and country, as it gives them].
 */
function paymentProviderAsk($name, $secret_key) {
    if ($name !== 'Stripe') {
        return ['ok' => true, 'error' => '', 'account' => []];
    }
    require_once __DIR__ . '/../includes/stripe_init.php';
    try {
        $stripe = new \Stripe\StripeClient((string) $secret_key);
        $account = $stripe->accounts->retrieve();
    } catch (\Stripe\Exception\AuthenticationException $e) {
        return ['ok' => false, 'error' => 'Stripe doesn\'t know that secret key - copy it again from Developers > API keys.', 'account' => []];
    } catch (\Stripe\Exception\PermissionException $e) {
        return ['ok' => false, 'error' => 'That restricted key can\'t read the account - give it Read on Account, or use the secret key.', 'account' => []];
    } catch (\Stripe\Exception\ApiConnectionException $e) {
        return ['ok' => false, 'error' => 'Stripe couldn\'t be reached to check the key - ' . $e->getMessage(), 'account' => []];
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'Stripe turned the key away - ' . $e->getMessage(), 'account' => []];
    }
    $display = (string) ($account->settings->dashboard->display_name ?? '');
    if ($display === '') {
        $display = (string) ($account->business_profile->name ?? '');
    }
    return ['ok' => true, 'error' => '', 'account' => [
        'name' => $display,
        'email' => (string) ($account->email ?? ''),
        'country' => (string) ($account->country ?? ''),
        'id' => (string) ($account->id ?? ''),
    ]];
}

/* What changed on a provider, a line each - "Card limit Under $1,000.00 -> No limit", "Secret key changed", "Turned off". */
function paymentProviderChangeLines(array $before, array $after) {
    global $mysqli;
    $name_of = function ($table, $id) use ($mysqli) {
        $id = intval($id);
        if (!$id) {
            return 'none';
        }
        $column = ['accounts' => ['account_name', 'account_id'], 'vendors' => ['vendor_name', 'vendor_id'], 'categories' => ['category_name', 'category_id']][$table];
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT {$column[0]} FROM $table WHERE {$column[1]} = $id"));
        return $row ? $row[0] : "#$id";
    };
    $lines = [];
    if ((string) $before['payment_provider_description'] !== $after['payment_provider_description']) {
        $lines[] = 'Description ' . ((string) $before['payment_provider_description'] !== '' ? $before['payment_provider_description'] : 'blank') . ' → ' . ($after['payment_provider_description'] !== '' ? $after['payment_provider_description'] : 'blank');
    }
    $was_mode = paymentProviderMode($before['payment_provider_private_key']);
    $now_mode = paymentProviderMode($after['payment_provider_private_key']);
    if ($was_mode !== $now_mode) {
        $lines[] = "Mode $was_mode → $now_mode";
    }
    if ((string) $before['payment_provider_public_key'] !== $after['payment_provider_public_key']) {
        $lines[] = 'Publishable key changed';
    }
    if ((string) $before['payment_provider_private_key'] !== $after['payment_provider_private_key']) {
        $lines[] = 'Secret key changed';
    }
    if (intval($before['payment_provider_account']) !== $after['payment_provider_account']) {
        $lines[] = 'Payments go into ' . $name_of('accounts', $before['payment_provider_account']) . ' → ' . $name_of('accounts', $after['payment_provider_account']);
    }
    if (round(floatval($before['payment_provider_threshold']), 2) !== round($after['payment_provider_threshold'], 2)) {
        $lines[] = 'Card limit ' . paymentProviderLimitText($before['payment_provider_threshold']) . ' → ' . paymentProviderLimitText($after['payment_provider_threshold']);
    }
    $fees = function ($vendor_id, $category_id) use ($name_of) {
        return intval($vendor_id) && intval($category_id) ? $name_of('vendors', $vendor_id) . ', ' . $name_of('categories', $category_id) : 'not recorded';
    };
    $fees_before = $fees($before['payment_provider_expense_vendor'], $before['payment_provider_expense_category']);
    $fees_after = $fees($after['payment_provider_expense_vendor'], $after['payment_provider_expense_category']);
    if ($fees_before !== $fees_after) {
        $lines[] = "Fees $fees_before → $fees_after";
    }
    $card_fee_before = paymentProviderCardFeeText($before);
    $card_fee_after = paymentProviderCardFeeText($after);
    if ($card_fee_before !== $card_fee_after) {
        $lines[] = "Card fee clients pay $card_fee_before → $card_fee_after";
    }
    if (intval($before['payment_provider_active']) !== $after['payment_provider_active']) {
        $lines[] = $after['payment_provider_active'] ? 'Turned on' : 'Turned off';
    }
    return $lines;
}

/* Save a provider's columns - new ($provider_id 0) or changed. Its id. */
function paymentProviderWrite(array $after, $provider_id = 0) {
    global $mysqli;
    $sets = [];
    foreach ($after as $column => $value) {
        $column_sql = '`' . preg_replace('/[^a-z_]/', '', $column) . '`';
        if (is_int($value)) {
            $sets[] = "$column_sql = $value";
        } elseif (is_float($value)) {
            $sets[] = "$column_sql = " . sprintf('%.2F', $value);
        } else {
            // Keys exactly as given - escapeSql() would trim them and take out anything like a tag
            $sets[] = "$column_sql = '" . mysqli_real_escape_string($mysqli, (string) $value) . "'";
        }
    }
    $provider_id = intval($provider_id);
    if ($provider_id) {
        mysqli_query($mysqli, "UPDATE payment_providers SET " . implode(', ', $sets) . " WHERE payment_provider_id = $provider_id");
        return $provider_id;
    }
    mysqli_query($mysqli, "INSERT INTO payment_providers SET " . implode(', ', $sets));
    return intval(mysqli_insert_id($mysqli));
}

/* ------------------------------------------------------------- Saved cards */

/*
 * A saved card's expiry as yyyymm, in SQL - from its description ("visa -
 * 4242 | Exp 9/2028", as billingCardParts() reads it), NULL when it doesn't
 * say. A card is good to the end of the month it runs out.
 */
function paymentCardExpirySql($column = 'saved_payment_description') {
    $exp = "REGEXP_SUBSTR($column, '[0-9]{1,2}/[0-9]{2,4}$')";
    $year = "CAST(SUBSTRING_INDEX($exp, '/', -1) AS UNSIGNED)";
    return "(CASE WHEN $exp IS NULL OR $exp = '' THEN NULL ELSE (IF($year < 100, 2000 + $year, $year) * 100 + CAST(SUBSTRING_INDEX($exp, '/', 1) AS UNSIGNED)) END)";
}

/*
 * The recurring invoices that autopay with each of these saved cards - saved
 * id => list of id, reference (REC-12), amount, currency, frequency, next
 * date, client and whether it is active.
 */
function paymentCardAutopay(array $saved_ids) {
    global $mysqli;
    $saved_ids = array_filter(array_map('intval', $saved_ids));
    if (!$saved_ids) {
        return [];
    }
    $by_card = [];
    $sql = mysqli_query($mysqli, "SELECT recurring_payment_saved_payment_id, recurring_invoice_id, recurring_invoice_prefix, recurring_invoice_number, recurring_invoice_amount,
            recurring_invoice_currency_code, recurring_invoice_frequency, recurring_invoice_next_date, recurring_invoice_status, recurring_invoice_archived_at, recurring_invoice_client_id
        FROM recurring_payments JOIN recurring_invoices ON recurring_invoice_id = recurring_payment_recurring_invoice_id
        WHERE recurring_payment_saved_payment_id IN (" . implode(',', $saved_ids) . ")
        ORDER BY recurring_invoice_number ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $by_card[intval($row['recurring_payment_saved_payment_id'])][] = [
            'id' => intval($row['recurring_invoice_id']),
            'reference' => $row['recurring_invoice_prefix'] . $row['recurring_invoice_number'],
            'amount' => floatval($row['recurring_invoice_amount']),
            'currency' => (string) $row['recurring_invoice_currency_code'],
            'frequency' => strtolower(recurringInvoiceFrequencies()[$row['recurring_invoice_frequency']] ?? (string) $row['recurring_invoice_frequency']),
            'next' => (string) $row['recurring_invoice_next_date'],
            'active' => intval($row['recurring_invoice_status']) === 1 && !$row['recurring_invoice_archived_at'],
            'client_id' => intval($row['recurring_invoice_client_id']),
        ];
    }
    return $by_card;
}

/*
 * Take a client's saved card off - at the provider first (Stripe forgets it),
 * then in ITFlow, where the autopay on it goes with it and each recurring
 * invoice that paid with it says so in its history. The card's row, its
 * label, the recurring invoices that stopped, and whether the provider was
 * told ('told' - false when it couldn't be, with 'provider_error') - or null
 * with $error when there is no such card.
 */
function paymentCardRemove($saved_payment_id, $by, &$error = '') {
    global $mysqli;
    $saved_payment_id = intval($saved_payment_id);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT saved_payment_id, saved_payment_client_id, saved_payment_provider_id, saved_payment_provider_method, saved_payment_description,
            payment_provider_name, payment_provider_private_key, client_name
        FROM client_saved_payment_methods
        LEFT JOIN payment_providers ON payment_provider_id = saved_payment_provider_id
        LEFT JOIN clients ON client_id = saved_payment_client_id
        WHERE saved_payment_id = $saved_payment_id LIMIT 1"));
    if (!$row) {
        $error = 'That card is no longer saved - it may have been removed already.';
        return null;
    }
    $card = billingCardParts($row['saved_payment_description']);
    $label = $card['label'] . ($card['exp'] !== '' ? ' (exp ' . $card['exp'] . ')' : '');

    // The provider forgets it - a card it no longer has is gone already
    $told = true;
    $provider_error = '';
    if ($row['payment_provider_name'] === 'Stripe' && trim((string) $row['payment_provider_private_key']) !== '' && trim((string) $row['saved_payment_provider_method']) !== '') {
        require_once __DIR__ . '/../includes/stripe_init.php';
        try {
            $stripe = new \Stripe\StripeClient((string) $row['payment_provider_private_key']);
            $stripe->paymentMethods->detach((string) $row['saved_payment_provider_method'], []);
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            // No such payment method, or not attached to a customer - nothing left there to forget
            if (!in_array($e->getStripeCode(), ['resource_missing', 'payment_method_unexpected_state'], true) && stripos($e->getMessage(), 'not attached') === false) {
                $told = false;
                $provider_error = $e->getMessage();
            }
        } catch (\Throwable $e) {
            $told = false;
            $provider_error = $e->getMessage();
        }
        if (!$told) {
            logApp("Stripe", "error", "Couldn't detach payment method " . $row['saved_payment_provider_method'] . " on removing it: $provider_error");
        }
    }

    // Its autopay stops - each recurring invoice says why
    $stopped = paymentCardAutopay([$saved_payment_id])[$saved_payment_id] ?? [];
    foreach ($stopped as $recurring) {
        logHistory('Autopay stopped', escapeSql("Autopay stopped - the card it paid with, $label, was removed by $by"), 0, 0, $recurring['id']);
    }

    // The autopay on it cascades with it
    mysqli_query($mysqli, "DELETE FROM client_saved_payment_methods WHERE saved_payment_id = $saved_payment_id");

    return ['row' => $row, 'label' => $label, 'stopped' => $stopped, 'told' => $told, 'provider_error' => $provider_error];
}

/* ------------------------------------------------------------- What goes through it */

/*
 * The card payments a provider's fee hasn't been recorded for yet, in SQL -
 * its payments in the last 30 days (one card payment over several invoices
 * is a payment row each, with the same reference, and one fee) with no
 * expense of that reference. FROM and WHERE, for Stripe.
 */
function paymentProviderUnrecordedSql() {
    return "FROM payments LEFT JOIN invoices ON payment_invoice_id = invoice_id
        WHERE payment_reference LIKE 'Stripe - pi\\_%'
        AND payment_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        AND NOT EXISTS (SELECT 1 FROM expenses WHERE LOCATE(payments.payment_reference, expenses.expense_reference) = 1)";
}

/*
 * Record the provider's fee on its recent card payments that have none yet,
 * from what it actually charged - every few minutes (cron/payment_provider_fees.php),
 * or now from Payment Providers. A payment it hasn't settled yet waits for the
 * next run. Only while its fees are recorded, under a vendor and a category.
 * ['recorded' => how many, 'amount' => their fees by currency, 'waiting' =>
 * how many not settled yet, 'failed' => how many it wouldn't say, 'error' =>
 * the last thing it said, 'busy' => another run had it in hand, so nothing was done].
 *
 * One run at a time: "has no fee yet" is read before the fee is written, so two runs
 * at once - the job, and someone pressing Record fees now - would each record it.
 */
function paymentProviderRecordFees(array $provider, $limit = 50) {
    global $mysqli;
    $result = ['recorded' => 0, 'amount' => [], 'waiting' => 0, 'failed' => 0, 'error' => '', 'busy' => false];
    $private_key = (string) ($provider['payment_provider_private_key'] ?? '');
    $vendor_id = intval($provider['payment_provider_expense_vendor'] ?? 0);
    $category_id = intval($provider['payment_provider_expense_category'] ?? 0);
    $account_id = intval($provider['payment_provider_account'] ?? 0);
    if (($provider['payment_provider_name'] ?? '') !== 'Stripe' || $private_key === '' || !$vendor_id || !$category_id) {
        return $result;
    }

    $lock = mysqli_fetch_row(mysqli_query($mysqli, "SELECT GET_LOCK('itflow_payment_provider_fees', 0)"));
    if (intval($lock[0] ?? 0) !== 1) {
        $result['busy'] = true;
        return $result;
    }
    try {
        return paymentProviderRecordFeesLocked($provider, $limit, $result);
    } finally {
        mysqli_query($mysqli, "SELECT RELEASE_LOCK('itflow_payment_provider_fees')");
    }
}

/* paymentProviderRecordFees(), with its lock held. */
function paymentProviderRecordFeesLocked(array $provider, $limit, array $result) {
    global $mysqli;
    $private_key = (string) $provider['payment_provider_private_key'];
    $vendor_id = intval($provider['payment_provider_expense_vendor']);
    $category_id = intval($provider['payment_provider_expense_category']);
    $account_id = intval($provider['payment_provider_account'] ?? 0);

    $sql = mysqli_query($mysqli, "SELECT payment_reference, MIN(payment_date) AS payment_date, SUM(payment_amount) AS payment_amount,
            GROUP_CONCAT(CONCAT(invoice_prefix, invoice_number) ORDER BY invoice_number SEPARATOR ', ') AS invoice_numbers,
            MIN(invoice_client_id) AS invoice_client_id
        " . paymentProviderUnrecordedSql() . "
        GROUP BY payment_reference
        LIMIT " . intval($limit));
    if (!$sql || !mysqli_num_rows($sql)) {
        return $result;
    }

    require_once __DIR__ . '/../includes/stripe_init.php';
    $stripe = new \Stripe\StripeClient($private_key);

    while ($missing = mysqli_fetch_assoc($sql)) {
        $pi_id = str_replace('Stripe - ', '', $missing['payment_reference']);
        try {
            $payment_intent = $stripe->paymentIntents->retrieve($pi_id, ['expand' => ['latest_charge.balance_transaction']]);
        } catch (\Throwable $e) {
            logApp("Stripe", "warning", "Fee reconciliation - could not retrieve $pi_id: " . $e->getMessage());
            $result['failed']++;
            $result['error'] = $e->getMessage();
            continue;
        }

        // Its actual fee, from the balance transaction - none until Stripe settles it, then the next run
        $balance_transaction = $payment_intent->latest_charge->balance_transaction ?? null;
        if (!$balance_transaction || is_string($balance_transaction)) {
            $result['waiting']++;
            continue;
        }
        $fee = round($balance_transaction->fee / 100, 2);
        $currency = strtoupper((string) $balance_transaction->currency);
        $payment_amount = floatval($missing['payment_amount']);
        $reference = escapeSql($missing['payment_reference']);
        mysqli_query($mysqli, "INSERT INTO expenses SET expense_date = '" . escapeSql($missing['payment_date']) . "', expense_amount = $fee, expense_currency_code = '" . escapeSql($currency) . "',
            expense_account_id = $account_id, expense_vendor_id = $vendor_id, expense_client_id = " . intval($missing['invoice_client_id']) . ", expense_category_id = $category_id,
            expense_description = '" . escapeSql("Stripe fee for Invoice {$missing['invoice_numbers']} payment of $payment_amount") . "', expense_reference = '$reference'");
        logApp("Stripe", "info", "Fee reconciliation - recorded Stripe fee of $fee for $pi_id");
        $result['recorded']++;
        $result['amount'][$currency] = round(($result['amount'][$currency] ?? 0) + $fee, 2);
    }
    return $result;
}

/*
 * What has gone through a provider in the last 30 days - 'payments' (card
 * payments, a split one once), 'paid' and 'fees' (by currency), and, while
 * its fees are recorded, 'waiting' (payments with no fee recorded yet) and
 * 'stale' (of those, the ones more than two days old - the Payment
 * Provider Fees job should have had them).
 */
function paymentProviderActivity(array $provider) {
    global $mysqli;
    $name = (string) $provider['payment_provider_name'];
    $prefix = mysqli_real_escape_string($mysqli, str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $name) . ' - ') . '%';
    $activity = ['payments' => 0, 'paid' => [], 'fees' => [], 'waiting' => 0, 'stale' => 0];
    $sql = mysqli_query($mysqli, "SELECT payment_currency_code, COUNT(DISTINCT payment_reference), SUM(payment_amount) FROM payments
        WHERE payment_archived_at IS NULL AND payment_reference LIKE '$prefix' AND payment_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        GROUP BY payment_currency_code");
    while ($row = mysqli_fetch_row($sql)) {
        $activity['payments'] += intval($row[1]);
        $activity['paid'][(string) $row[0]] = round(floatval($row[2]), 2);
    }
    $sql = mysqli_query($mysqli, "SELECT expense_currency_code, SUM(expense_amount) FROM expenses
        WHERE expense_archived_at IS NULL AND expense_reference LIKE '$prefix' AND expense_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        GROUP BY expense_currency_code");
    while ($row = mysqli_fetch_row($sql)) {
        $activity['fees'][(string) $row[0]] = round(floatval($row[1]), 2);
    }
    if ($name === 'Stripe' && intval($provider['payment_provider_expense_vendor']) && intval($provider['payment_provider_expense_category'])) {
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(DISTINCT payment_reference), COUNT(DISTINCT CASE WHEN payment_date < DATE_SUB(CURDATE(), INTERVAL 2 DAY) THEN payment_reference END) "
            . paymentProviderUnrecordedSql()));
        $activity['waiting'] = intval($row[0] ?? 0);
        $activity['stale'] = intval($row[1] ?? 0);
    }
    return $activity;
}

/* Sums by currency, as they read - "$4,210.00", or "$4,210.00 and €120.00". */
function paymentProviderMoneyText(array $by_currency) {
    $parts = [];
    foreach ($by_currency as $currency => $amount) {
        $parts[] = billingMoney($amount, $currency);
    }
    return $parts ? implode(' and ', $parts) : billingMoney(0);
}

/*
 * What is wrong with taking card payments, for the Settings overview - each
 * [level, icon, title, what it means, where to put it right, button]: a
 * provider on with test keys, or paying into an account that is archived or
 * gone, or whose fees haven't been recorded for days.
 */
function paymentProviderProblems() {
    global $mysqli;
    $problems = [];
    $sql = mysqli_query($mysqli, "SELECT payment_provider_id FROM payment_providers ORDER BY payment_provider_name ASC");
    while ($id = mysqli_fetch_row($sql)) {
        $provider = paymentProviderRow($id[0]);
        $name = $provider['payment_provider_name'];
        if (intval($provider['payment_provider_active'])) {
            if (paymentProviderMode($provider['payment_provider_private_key']) === 'test') {
                $problems[] = ['warning', 'fa-credit-card', "Card payments are in test mode", "$name has test keys, so card payments move no real money. Put in its live keys when you are ready.", 'payment_providers.php', 'Payment Providers'];
            }
            if (!$provider['account_name'] || $provider['account_archived_at']) {
                $problems[] = ['danger', 'fa-piggy-bank', "Card payments go into an account that is " . ($provider['account_name'] ? 'archived' : 'gone'),
                    "$name's payments are recorded into " . ($provider['account_name'] ? $provider['account_name'] . ', which is archived' : 'an account that no longer exists') . ' - pick another for them.', 'payment_providers.php', 'Payment Providers'];
            }
        }
        $activity = paymentProviderActivity($provider);
        if ($activity['stale']) {
            $problems[] = ['warning', 'fa-receipt', "$name's fees aren't being recorded",
                $activity['stale'] . ' card payment' . ($activity['stale'] === 1 ? '' : 's') . ' more than two days old ' . ($activity['stale'] === 1 ? 'has' : 'have') . ' no fee recorded. The Payment Provider Fees job in Maintenance > Cron records them - check it is on, or record them now.', 'payment_providers.php', 'Payment Providers'];
        }
    }
    return $problems;
}

/*
 * How card payments stand, in a sentence for Settings > Billing
 * (Paid online) - escaped HTML: none set up, turned off, or on - live or
 * test, where they go, the card limit and how many in the last 30 days.
 */
function paymentProviderSummaryHtml() {
    global $mysqli;
    $id = mysqli_fetch_row(mysqli_query($mysqli, "SELECT payment_provider_id FROM payment_providers ORDER BY payment_provider_active DESC, payment_provider_name ASC LIMIT 1"));
    if (!$id) {
        return '<i class="fas fa-fw fa-info-circle me-1"></i>No payment provider is set up, so clients can\'t pay by card. <a href="payment_providers.php">Set up Stripe</a>.';
    }
    $provider = paymentProviderRow($id[0]);
    $name = escapeHtml($provider['payment_provider_name']);
    if (!intval($provider['payment_provider_active'])) {
        return '<i class="fas fa-fw fa-toggle-off me-1"></i>' . $name . ' is turned off, so clients can\'t pay by card. <a href="payment_providers.php">Payment Providers</a>.';
    }
    $mode = paymentProviderMode($provider['payment_provider_private_key']);
    $activity = paymentProviderActivity($provider);
    $limit = round(floatval($provider['payment_provider_threshold']), 2);
    return ($mode === 'test' ? '<i class="fas fa-fw fa-exclamation-triangle text-warning me-1"></i>' : '<i class="fas fa-fw fa-check-circle text-success me-1"></i>')
        . $name . ' is on, with ' . ($mode === 'test' ? '<strong>test keys</strong> - no real money moves' : 'live keys')
        . ' - payments go into ' . escapeHtml((string) ($provider['account_name'] ?? 'no account'))
        . ($limit > 0 ? ', for invoices under ' . escapeHtml(billingMoney($limit)) : '') . '. '
        . ($activity['payments'] ? $activity['payments'] . ' card payment' . ($activity['payments'] === 1 ? '' : 's') . ' in the last 30 days.' : 'No card payments in the last 30 days.')
        . ' <a href="payment_providers.php">Payment Providers</a>.';
}
