<?php

/*
 * ITFlow - parts and materials used on a ticket (ticket_parts, database 4.8.5).
 *
 * What went into the work - a product from Products or something written in, how many, and the asset it
 * went into - is kept with the ticket and billed with it: Invoice on the ticket, Unbilled Time and Add
 * Unbilled Work put each part on the invoice as a line of its own, beside the ticket's time. A product
 * that tracks stock comes off the shelf as its line goes on the invoice (billingItemSave()), the way an
 * invoice's own lines do. A part from Products takes the product's price when it is added; one written in
 * has none until someone with Sales access prices it, so a technician can add parts without seeing prices.
 * As with the ticket's time, a part waits in Unbilled Time once the ticket is resolved or closed. One left
 * off the bill (Not Billable) writes off what it took from the shelf, and is put back if it is removed.
 */

/** Whether the 4.8.5 update has run - ticket_parts. */
function ticketPartsReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.8.5', '>=');
    }
    return $ready;
}

/** May this agent see parts' prices (1), or set them (2)? Sales access - a technician without it adds parts all the same. */
function ticketPartCanPrice($level = 1) {
    global $config_module_enable_accounting;
    return !empty($config_module_enable_accounting) && intval(lookupUserPermission('module_sales')) >= $level;
}

/*
 * Parts with their ticket, client, product, asset and invoice - $where in SQL, over ticket_parts and tickets.
 * Each with 'value' (quantity times price, null when it has no price yet) and 'waiting' (days since the
 * ticket was done). Keyed by part id.
 */
function ticketPartsSelect($where, $order = 'ticket_part_id ASC') {
    global $mysqli;
    $rows = [];
    if (!ticketPartsReady()) {
        return $rows;
    }
    $sql = mysqli_query($mysqli, "SELECT ticket_parts.*, ticket_prefix, ticket_number, ticket_subject, ticket_status, ticket_client_id, ticket_resolved_at, ticket_closed_at,
            client_name, client_abbreviation, asset_name, asset_type, product_code, product_track_stock, product_tax_id, invoice_prefix, invoice_number, invoice_status,
            DATEDIFF(CURDATE(), COALESCE(ticket_resolved_at, ticket_closed_at, ticket_part_created_at)) AS waiting
        FROM ticket_parts
        JOIN tickets ON ticket_id = ticket_part_ticket_id
        LEFT JOIN clients ON client_id = ticket_client_id
        LEFT JOIN assets ON ticket_part_asset_id > 0 AND asset_id = ticket_part_asset_id
        LEFT JOIN products ON ticket_part_product_id > 0 AND product_id = ticket_part_product_id
        LEFT JOIN invoices ON ticket_part_invoice_id > 0 AND invoice_id = ticket_part_invoice_id
        WHERE $where
        ORDER BY $order");
    while ($row = mysqli_fetch_assoc($sql)) {
        $row['waiting'] = max(0, intval($row['waiting']));
        $row['value'] = $row['ticket_part_price'] === null ? null : round(floatval($row['ticket_part_quantity']) * floatval($row['ticket_part_price']), 2);
        $rows[intval($row['ticket_part_id'])] = $row;
    }
    return $rows;
}

/** A ticket's parts, first added first. */
function ticketPartsFor($ticket_id) {
    return ticketPartsSelect('ticket_part_ticket_id = ' . intval($ticket_id));
}

/** One part, or null. */
function ticketPartRow($part_id) {
    $rows = ticketPartsSelect('ticket_part_id = ' . intval($part_id));
    return $rows ? reset($rows) : null;
}

/** Where a part stands - billed (on an invoice), not_billed (left off the bill) or to_bill. */
function ticketPartState(array $part) {
    if (intval($part['ticket_part_invoice_id'])) {
        return 'billed';
    }
    return intval($part['ticket_part_billable']) ? 'to_bill' : 'not_billed';
}

/** A part as words - "2 x Samsung 870 EVO 1TB SSD". Raw. */
function ticketPartLabel(array $part) {
    return billingQuantity($part['ticket_part_quantity']) . ' x ' . $part['ticket_part_name'];
}

/** A ticket's parts in figures - count, to_bill (still to bill), value (of those, priced), unpriced (of those, with no price yet). */
function ticketPartsTotals($ticket_id) {
    global $mysqli;
    $none = ['count' => 0, 'to_bill' => 0, 'value' => 0.0, 'unpriced' => 0];
    if (!ticketPartsReady()) {
        return $none;
    }
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*),
            COALESCE(SUM(ticket_part_billable = 1 AND ticket_part_invoice_id = 0), 0),
            COALESCE(SUM(IF(ticket_part_billable = 1 AND ticket_part_invoice_id = 0, ROUND(ticket_part_quantity * ticket_part_price, 2), 0)), 0),
            COALESCE(SUM(ticket_part_billable = 1 AND ticket_part_invoice_id = 0 AND ticket_part_price IS NULL), 0)
        FROM ticket_parts WHERE ticket_part_ticket_id = " . intval($ticket_id)));
    return ['count' => intval($row[0]), 'to_bill' => intval($row[1]), 'value' => round(floatval($row[2]), 2), 'unpriced' => intval($row[3])];
}

/*
 * Add a part to a ticket, or change one still to bill. $in: product_id (0 for one written in), name, description,
 * quantity, price (taken only from an agent who may set prices - ticketPartCanPrice(2); empty is the product's
 * price, or none for one written in), asset_id (one of the ticket's client's). Someone without Sales access gets
 * the product's price, and keeps the price a part had. The part's id, or 0 with $error.
 */
function ticketPartSave($ticket_id, array $in, $part_id = 0, &$error = '') {
    global $mysqli, $session_name, $session_user_id;
    $error = '';
    if (!ticketPartsReady()) {
        $error = 'Parts on tickets come with the database update to 4.8.5 - run it first.';
        return 0;
    }
    $ticket = ticketRow($ticket_id);
    if (!$ticket) {
        $error = 'That ticket no longer exists.';
        return 0;
    }
    $ticket_id = intval($ticket['ticket_id']);
    $client_id = intval($ticket['ticket_client_id']);
    $reference = ticketReference($ticket);
    if (!$client_id) {
        $error = "Parts are billed to the ticket's client - move $reference to a client first.";
        return 0;
    }
    $old = null;
    if ($part_id) {
        $old = ticketPartRow($part_id);
        if (!$old || intval($old['ticket_part_ticket_id']) !== $ticket_id) {
            $error = 'That part is no longer on the ticket.';
            return 0;
        }
        if (ticketPartState($old) !== 'to_bill') {
            $error = ticketPartState($old) === 'billed' ? 'It is billed on ' . $old['invoice_prefix'] . $old['invoice_number'] . " - change it there." : "It was left off the bill, so it can't be changed - remove it and add it again.";
            return 0;
        }
    }

    // From Products - an archived one only when it is the part's already
    $product_id = intval($in['product_id'] ?? 0);
    $product = $product_id ? productRow($product_id) : null;
    if ($product_id && (!$product || ($product['product_archived_at'] && intval($old['ticket_part_product_id'] ?? 0) !== $product_id))) {
        $error = 'That product is no longer in Products.';
        return 0;
    }
    $name = trim((string) ($in['name'] ?? ''));
    $name = $name !== '' ? $name : (string) ($product['product_name'] ?? '');
    if ($name === '') {
        $error = 'Pick a product, or say what the part is.';
        return 0;
    }
    if (mb_strlen($name) > 200) {
        $error = 'That name is too long - keep it under 200 characters, and put the rest in the description.';
        return 0;
    }
    $description = mb_substr(trim((string) ($in['description'] ?? '')), 0, 2000);
    $quantity = billingNumberInput($in['quantity'] ?? '1');
    if ($quantity === null || $quantity <= 0 || $quantity >= 100000) {
        $error = 'How many has to be a number above zero.';
        return 0;
    }
    $quantity = round($quantity, 2);

    // The price - typed by someone who may set it, else the product's, else what it had
    $price = $old ? $old['ticket_part_price'] : null;
    $typed = trim((string) ($in['price'] ?? ''));
    if (ticketPartCanPrice(2) && $typed !== '') {
        $price = billingNumberInput($typed);
        if ($price === null || $price < 0 || $price >= 1e9) {
            $error = 'The price has to be a number, zero or more.';
            return 0;
        }
    } elseif (!$old || intval($old['ticket_part_product_id']) !== $product_id || (ticketPartCanPrice(2) && $typed === '')) {
        $price = $product ? floatval($product['product_price']) : null;
    }

    // The asset it went into - one of the client's
    $asset_id = intval($in['asset_id'] ?? 0);
    if ($asset_id && $asset_id !== intval($old['ticket_part_asset_id'] ?? 0)
        && !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM assets WHERE asset_id = $asset_id AND asset_client_id = $client_id AND asset_archived_at IS NULL LIMIT 1"))) {
        $error = "That asset isn't one of " . $ticket['client_name'] . "'s.";
        return 0;
    }

    $set = "ticket_part_product_id = $product_id, ticket_part_name = '" . escapeSql($name) . "', ticket_part_description = " . ($description === '' ? 'NULL' : "'" . escapeSql($description) . "'")
        . ", ticket_part_quantity = $quantity, ticket_part_price = " . ($price === null ? 'NULL' : round(floatval($price), 2)) . ", ticket_part_asset_id = $asset_id";
    $label = billingQuantity($quantity) . " x $name";
    $by = stripslashes((string) $session_name);
    if ($old) {
        $part_id = intval($old['ticket_part_id']);
        mysqli_query($mysqli, "UPDATE ticket_parts SET $set WHERE ticket_part_id = $part_id AND ticket_part_invoice_id = 0 AND ticket_part_billable = 1");
        $was = ticketPartLabel($old);
        logTicketHistory($ticket_id, escapeSql($was === $label ? "Part $label changed" : "Part $was changed to $label"));
        logAudit('Ticket', 'Edit', escapeSql("$by changed the part $label on ticket $reference"), $client_id, $ticket_id);
    } else {
        mysqli_query($mysqli, "INSERT INTO ticket_parts SET ticket_part_ticket_id = $ticket_id, $set, ticket_part_created_by = " . intval($session_user_id));
        $part_id = intval(mysqli_insert_id($mysqli));
        logTicketHistory($ticket_id, escapeSql("Part added - $label"));
        logAudit('Ticket', 'Edit', escapeSql("$by added the part $label to ticket $reference"), $client_id, $ticket_id);
    }
    return $part_id;
}

/* Take a part off its ticket - one still to bill, or left off the bill (what that took from the shelf goes back). True, or false with $error. */
function ticketPartDelete($part_id, &$error = '') {
    global $mysqli, $session_name;
    $error = '';
    $part = ticketPartRow($part_id);
    if (!$part) {
        $error = 'That part is no longer on the ticket.';
        return false;
    }
    if (ticketPartState($part) === 'billed') {
        $error = 'It is billed on ' . $part['invoice_prefix'] . $part['invoice_number'] . ' - take its line off the invoice first.';
        return false;
    }
    $part_id = intval($part['ticket_part_id']);
    mysqli_query($mysqli, "DELETE FROM ticket_parts WHERE ticket_part_id = $part_id AND ticket_part_invoice_id = 0");
    if (mysqli_affected_rows($mysqli) !== 1) {
        $error = 'It was billed just now.';
        return false;
    }
    $reference = ticketReference($part);
    if (floatval($part['ticket_part_stock_taken']) > 0) {
        productStockMove(intval($part['ticket_part_product_id']), floatval($part['ticket_part_stock_taken']), 'returned', ['note' => "$reference - part taken off the ticket"]);
    }
    logTicketHistory(intval($part['ticket_part_ticket_id']), escapeSql('Part removed - ' . ticketPartLabel($part)));
    logAudit('Ticket', 'Edit', escapeSql(stripslashes((string) $session_name) . ' removed the part ' . ticketPartLabel($part) . " from ticket $reference"), intval($part['ticket_client_id']), intval($part['ticket_part_ticket_id']));
    return true;
}

/*
 * The SQL that makes a part to bill: billable, on no invoice, its ticket a client's - not your own company's - and not
 * archived - and, as its time is, done (resolved or closed) unless $include_open. Over ticket_parts and tickets.
 */
function ticketPartsUnbilledSql($include_open = false) {
    return "ticket_part_billable = 1 AND ticket_part_invoice_id = 0 AND ticket_archived_at IS NULL AND ticket_client_id > 0" . clientNotOwnSql('ticket_client_id')
        . ($include_open ? '' : ' AND ticket_status IN (' . TICKET_STATUS_RESOLVED . ', ' . TICKET_STATUS_CLOSED . ')');
}

/** Parts to bill - one client's, or every client the agent can open (0) - optionally only $ids, and those on open tickets too. */
function ticketPartsUnbilled($client_id = 0, array $ids = [], $include_open = false) {
    $client_id = intval($client_id);
    $ids = array_filter(array_map('intval', $ids));
    return ticketPartsSelect(ticketPartsUnbilledSql($include_open && $ids) . ($client_id ? " AND ticket_client_id = $client_id" : '')
        . ($ids ? ' AND ticket_part_id IN (' . implode(',', $ids) . ')' : '') . ' ' . clientScopeSql('ticket_client_id'),
        'client_name ASC, ticket_number ASC, ticket_part_id ASC');
}

/**
 * How many parts are waiting to be billed, what the priced ones come to and how many have no price - every client the
 * agent can see, or one - for the menu, the dashboard and the client's overview, which ask in the same request, so once a request.
 */
function ticketPartsUnbilledCount($client_id = 0) {
    global $mysqli;
    static $counts = [];
    if (!ticketPartsReady()) {
        return ['count' => 0, 'value' => 0.0, 'unpriced' => 0];
    }
    $client_id = intval($client_id);
    $sql = "SELECT COUNT(*), COALESCE(SUM(ROUND(ticket_part_quantity * ticket_part_price, 2)), 0), COALESCE(SUM(ticket_part_price IS NULL), 0)
        FROM ticket_parts JOIN tickets ON ticket_id = ticket_part_ticket_id
        WHERE " . ticketPartsUnbilledSql() . ($client_id ? " AND ticket_client_id = $client_id" : '') . ' ' . clientScopeSql('ticket_client_id');
    if (!isset($counts[$sql])) {
        $row = mysqli_fetch_row(mysqli_query($mysqli, $sql));
        $counts[$sql] = ['count' => intval($row[0]), 'value' => round(floatval($row[1]), 2), 'unpriced' => intval($row[2])];
    }
    return $counts[$sql];
}

/*
 * Unbilled Time's clients with their parts to bill as well: each gets parts, part_value and part_unpriced, a
 * client with only parts waiting is added, and the oldest counts the parts too. Sorted by what it all comes to.
 */
function ticketPartsUnbilledMerge(array $clients, $client_id = 0) {
    global $mysqli;
    $blank = ['expenses' => [], 'expense_cost' => 0.0, 'expense_value' => 0.0, 'trips' => [], 'trip_value' => 0.0, 'trip_miles' => 0.0, 'parts' => [], 'part_value' => 0.0, 'part_unpriced' => 0];
    foreach ($clients as $id => $c) {
        $clients[$id] += $blank;
    }
    $added = [];
    foreach (ticketPartsUnbilled($client_id) as $part_id => $part) {
        $id = intval($part['ticket_client_id']);
        if (!isset($clients[$id])) {
            $client_rate = contractClientRate($id);
            $clients[$id] = ['client_id' => $id, 'client_name' => $part['client_name'], 'client_abbreviation' => $part['client_abbreviation'],
                'rate' => $client_rate['rate'], 'default_rate' => $client_rate['source'] === 'default', 'rate_note' => $client_rate['note'], 'rate_source' => $client_rate['source'],
                'rates' => [], 'tickets' => [], 'seconds' => 0, 'hours' => 0.0, 'value' => 0.0, 'oldest' => 0, 'no_time' => 0, 'drafts' => []] + $blank;
            $added[] = $id;
        }
        $clients[$id]['parts'][$part_id] = $part;
        if ($part['value'] === null) {
            $clients[$id]['part_unpriced']++;
        } else {
            $clients[$id]['part_value'] = round($clients[$id]['part_value'] + $part['value'], 2);
        }
        $clients[$id]['oldest'] = max($clients[$id]['oldest'], $part['waiting']);
    }
    if ($added) {
        $sql = mysqli_query($mysqli, "SELECT invoice_id, invoice_prefix, invoice_number, invoice_scope, invoice_date, invoice_amount, invoice_client_id FROM invoices
            WHERE invoice_status = 'Draft' AND invoice_archived_at IS NULL AND invoice_client_id IN (" . implode(',', array_unique($added)) . ")
            ORDER BY invoice_date DESC, invoice_id DESC");
        while ($row = mysqli_fetch_assoc($sql)) {
            $clients[intval($row['invoice_client_id'])]['drafts'][intval($row['invoice_id'])] = $row;
        }
    }
    $total = function ($c) {
        return $c['value'] + $c['expense_value'] + $c['trip_value'] + $c['part_value'];
    };
    $count = function ($c) {
        return count($c['tickets']) + count($c['expenses']) + count($c['trips']) + count($c['parts']);
    };
    uasort($clients, function ($a, $b) use ($total, $count) {
        return $total($b) <=> $total($a) ?: $count($b) <=> $count($a);
    });
    return $clients;
}

/** The invoice line a part goes on as - [name, description]: its own description, then its ticket and the asset it went into. Raw. */
function ticketPartBillLine(array $part) {
    $for = ticketReference($part) . (trim((string) $part['asset_name']) !== '' ? ' - ' . $part['asset_name'] : '');
    $description = trim((string) $part['ticket_part_description']);
    return [mb_substr((string) $part['ticket_part_name'], 0, 200), $description !== '' ? "$description\n$for" : $for];
}

/*
 * Bill parts on an invoice, a line each - its product's, so a product that tracks stock comes off the shelf. $prices is
 * part id => price (null or '': the part's own - one with none has to be given one). Only the client's parts still to
 * bill are taken, each claimed first; include_open in $opts takes those on tickets not done yet. $opts as
 * billingTimeInvoice() takes them: invoice_id (or 0 for a new draft with date, category_id and scope), by and tax_id - one
 * for them all, or (left out, or TAX_USUAL) each line its product's tax for the client, or the client's usual rate for
 * goods. Returns [invoice_id, number, new, parts (count), amount, error (what didn't go on)], or null with $error.
 */
function ticketPartsBillInvoice($client_id, array $prices, array $opts, &$error = '') {
    global $mysqli;
    $error = '';
    $client_id = intval($client_id);
    $by = (string) ($opts['by'] ?? 'ITFlow');
    $parts = $prices ? ticketPartsUnbilled($client_id, array_keys($prices), !empty($opts['include_open'])) : [];
    if (!$client_id || !$parts) {
        $error = 'Nothing to bill - those parts are already on an invoice, or no longer billable.';
        return null;
    }

    $bill = [];
    foreach ($parts as $id => $part) {
        $value = $prices[$id] ?? null;
        $price = ($value === null || trim((string) $value) === '') ? $part['ticket_part_price'] : billingNumberInput($value);
        if ($price === null || $price < 0 || $price >= 1e9) {
            $error = ticketPartLabel($part) . ' on ' . ticketReference($part) . ' needs a price - zero or more.';
            return null;
        }
        $bill[$id] = round(floatval($price), 2);
    }
    $tax_choice = intval($opts['tax_id'] ?? TAX_USUAL);
    if ($tax_choice > 0 && !taxRow($tax_choice)) {
        $error = 'That tax no longer exists.';
        return null;
    }

    $invoice_id = intval($opts['invoice_id'] ?? 0);
    $new = false;
    if ($invoice_id) {
        $invoice = billingRow('invoice', $invoice_id);
        if (!$invoice || intval($invoice['client_id']) !== $client_id || !billingCanEditItems('invoice', $invoice)) {
            $error = "That invoice isn't one of the client's you can still add to.";
            return null;
        }
    } else {
        $invoice_id = billingInvoiceCreate($client_id, $opts['date'] ?? '', $opts['category_id'] ?? 0, $opts['scope'] ?? '', $by);
        if (!$invoice_id) {
            $error = "The invoice couldn't be made.";
            return null;
        }
        $new = true;
    }
    $number = billingNumber('invoice', billingRow('invoice', $invoice_id, false));

    // Claim them - only those still to bill go on
    $in = implode(',', array_keys($bill));
    mysqli_query($mysqli, "UPDATE ticket_parts JOIN tickets ON ticket_id = ticket_part_ticket_id SET ticket_part_invoice_id = $invoice_id
        WHERE ticket_part_id IN ($in) AND ticket_client_id = $client_id AND " . ticketPartsUnbilledSql(true));
    $claimed = [];
    $sql = mysqli_query($mysqli, "SELECT ticket_part_id FROM ticket_parts WHERE ticket_part_invoice_id = $invoice_id AND ticket_part_id IN ($in) AND ticket_part_invoice_item_id = 0");
    while ($row = mysqli_fetch_row($sql)) {
        $claimed[intval($row[0])] = true;
    }
    if (!$claimed) {
        if ($new) {
            mysqli_query($mysqli, "DELETE FROM history WHERE history_invoice_id = $invoice_id");
            mysqli_query($mysqli, "DELETE FROM invoices WHERE invoice_id = $invoice_id");
        }
        $error = 'Nothing to bill - someone else billed those parts just now.';
        return null;
    }

    $lines = 0;
    $amount = 0.0;
    $left_off = [];
    $by_ticket = [];
    $invoice = billingRow('invoice', $invoice_id, false);
    $currency = (string) $invoice['invoice_currency_code'];
    foreach ($bill as $id => $price) {
        if (!isset($claimed[$id])) {
            continue;
        }
        $part = $parts[$id];
        [$name, $description] = ticketPartBillLine($part);
        // Its product's line, while the product is still there
        $product_id = intval($part['ticket_part_product_id']) && $part['product_track_stock'] !== null ? intval($part['ticket_part_product_id']) : 0;
        $tax_id = $tax_choice !== TAX_USUAL ? max(0, $tax_choice) : ($product_id ? taxDefaultFor($client_id, 'product', intval($part['product_tax_id'])) : taxDefaultFor($client_id, 'goods'));
        $item_id = billingItemSave('invoice', $invoice_id, ['name' => $name, 'description' => $description, 'qty' => $part['ticket_part_quantity'], 'price' => $price,
            'tax_id' => $tax_id, 'product_id' => $product_id], 0, $line_error);
        if (!$item_id) {
            // Not enough on the shelf, say - it waits to be billed
            mysqli_query($mysqli, "UPDATE ticket_parts SET ticket_part_invoice_id = 0 WHERE ticket_part_id = $id AND ticket_part_invoice_id = $invoice_id");
            $left_off[] = $line_error;
            continue;
        }
        mysqli_query($mysqli, "UPDATE ticket_parts SET ticket_part_invoice_item_id = " . intval($item_id) . ", ticket_part_price = $price WHERE ticket_part_id = $id");
        $lines++;
        $amount += round(floatval($part['ticket_part_quantity']) * $price, 2);
        $by_ticket[intval($part['ticket_part_ticket_id'])][] = ticketPartLabel($part);
    }
    if (!$lines) {
        if ($new) {
            mysqli_query($mysqli, "DELETE FROM history WHERE history_invoice_id = $invoice_id");
            mysqli_query($mysqli, "DELETE FROM invoices WHERE invoice_id = $invoice_id");
        }
        $error = implode(' ', array_unique($left_off)) ?: 'Nothing to bill.';
        return null;
    }
    billingRecalc('invoice', $invoice_id);
    foreach ($by_ticket as $ticket_id => $labels) {
        logTicketHistory($ticket_id, escapeSql('Billed on invoice ' . $number . " by $by - " . implode(', ', $labels)));
    }

    $invoice = billingRow('invoice', $invoice_id, false);
    $what = $lines === 1 ? '1 part' : "$lines parts";
    billingLog('invoice', $invoice_id, $invoice['invoice_status'], ucfirst($what) . " from tickets billed by $by - " . billingMoney($amount, $currency));
    logAudit('Invoice', $new ? 'Create' : 'Edit', escapeSql("$by billed $what from tickets on invoice $number - " . billingMoney($amount, $currency)), $client_id, $invoice_id);
    if ($new) {
        triggerCustomAction('invoice_create', $invoice_id);
    }
    return ['invoice_id' => $invoice_id, 'number' => $number, 'new' => $new, 'parts' => $lines, 'amount' => round($amount, 2), 'error' => implode(' ', array_unique($left_off))];
}

/*
 * The client's ticked parts to bill aren't billable after all - left off the bill. What a product that tracks stock
 * took is written off the shelf, as it was used. Their labels.
 */
function ticketPartWriteOff($client_id, array $part_ids, $by) {
    global $mysqli;
    $parts = $part_ids ? ticketPartsUnbilled($client_id, $part_ids, true) : [];
    $done = [];
    foreach ($parts as $part_id => $part) {
        mysqli_query($mysqli, "UPDATE ticket_parts SET ticket_part_billable = 0 WHERE ticket_part_id = $part_id AND ticket_part_invoice_id = 0 AND ticket_part_billable = 1");
        if (mysqli_affected_rows($mysqli) !== 1) {
            continue;
        }
        $reference = ticketReference($part);
        if (intval($part['product_track_stock']) === 1) {
            if (productStockMove(intval($part['ticket_part_product_id']), -floatval($part['ticket_part_quantity']), 'written_off', ['note' => "Used on $reference - not billed"])) {
                mysqli_query($mysqli, "UPDATE ticket_parts SET ticket_part_stock_taken = " . floatval($part['ticket_part_quantity']) . " WHERE ticket_part_id = $part_id");
            }
        }
        logTicketHistory(intval($part['ticket_part_ticket_id']), escapeSql('Part ' . ticketPartLabel($part) . " marked not billable by $by"));
        logAudit('Ticket', 'Edit', escapeSql("$by marked the part " . ticketPartLabel($part) . " on ticket $reference not billable"), intval($client_id), intval($part['ticket_part_ticket_id']));
        $done[] = ticketPartLabel($part) . " ($reference)";
    }
    return $done;
}
