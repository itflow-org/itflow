<?php

/*
 * ITFlow - two rules a document's lines are worked out by before its total (billingRecalc()), on
 * invoices, quotes and recurring invoices.
 *
 * A minimum commit line (item_minimum) tops the document up to a minimum: its quantity is 1 and its
 * price the minimum less what the other lines come to before tax and discount, never below 0.00. At
 * 0.00 it stays on, and comes back by itself when the other lines shrink. On a quote the other lines
 * are those billed as often as it is.
 *
 * A percentage discount ({col}_discount_percent) is that share of the lines that can be discounted -
 * every line but a minimum commit line and one of a product marked Never discounted
 * (products.product_never_discounted; a typed line with no product counts as the product of its name).
 * The money it comes to is kept in {col}_discount_amount, as a discount in money is, so everything that
 * reads the discount reads it. NULL is a discount in money, as before. On a quote, the part billed once
 * and each part billed each month, quarter or year take their own share (quoteLineGroups()).
 *
 * Both are worked out again while the lines can change (billingLinesOpen()) - a paid invoice or an
 * answered quote keeps what it had - and go to what is made from the document: the invoices a
 * recurring invoice makes, a quote's invoice and recurring invoices, a copy, Make Recurring.
 *
 * Database 4.5.8. Mountaineer IT's build kept them in tables of its own, which that update copies.
 */

/** Whether the 4.5.8 update has run. */
function billingRulesReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.5.8', '>=');
    }
    return $ready;
}

/** A percentage as typed - "20", "12.5". */
function billingPercentText($percent) {
    return rtrim(rtrim(number_format(floatval($percent), 3, '.', ''), '0'), '.');
}

/** The totals' Discount label - "Discount (20%)" for a percentage. */
function billingDiscountLabel($percent) {
    return $percent !== null && $percent !== '' ? 'Discount (' . billingPercentText($percent) . '%)' : 'Discount';
}

/*
 * Whether a line takes a share of a percentage discount - not a minimum commit line, nor one of a
 * product marked Never discounted. A line with no product counts as the product of its name, when
 * just one product has it.
 */
function billingLineDiscountable(array $item) {
    global $mysqli;
    static $never = null;
    if ($item['item_minimum'] ?? null) {
        return false;
    }
    if ($never === null) {
        $never = ['ids' => [], 'names' => []];
        $named = [];
        $sql = mysqli_query($mysqli, "SELECT product_id, product_name, product_never_discounted FROM products WHERE product_archived_at IS NULL OR product_never_discounted = 1");
        while ($row = mysqli_fetch_assoc($sql)) {
            if (intval($row['product_never_discounted'])) {
                $never['ids'][intval($row['product_id'])] = true;
            }
            $named[mb_strtolower(trim((string) $row['product_name']))][] = intval($row['product_never_discounted']);
        }
        foreach ($named as $name => $flags) {
            if (count($flags) === 1 && $flags[0]) {
                $never['names'][$name] = true;
            }
        }
    }
    $product_id = intval($item['item_product_id'] ?? 0);
    return $product_id ? !isset($never['ids'][$product_id]) : !isset($never['names'][mb_strtolower(trim((string) ($item['item_name'] ?? '')))]);
}

/** What a percentage of lines comes to - of those that take a share of it, never below 0.00. */
function billingPercentDiscount(array $items, $percent) {
    $base = 0.0;
    foreach ($items as $item) {
        if (billingLineDiscountable($item)) {
            $base += floatval($item['item_subtotal']);
        }
    }
    return max(0.0, round($base * floatval($percent) / 100, 2));
}

/*
 * What each minimum commit line tops up now - item id => [minimum, others, top_up]. The others are
 * the lines that aren't minimum lines, before tax and discount; on a quote, those billed as often.
 */
function billingMinimumFigures($type, array $items) {
    $group = function ($item) use ($type) {
        return $type === 'quote' ? quoteFrequency($item['item_frequency'] ?? '') : '';
    };
    $others = [];
    foreach ($items as $item) {
        if (!($item['item_minimum'] ?? null)) {
            $others[$group($item)] = ($others[$group($item)] ?? 0.0) + floatval($item['item_subtotal']);
        }
    }
    $figures = [];
    foreach ($items as $item) {
        if ($item['item_minimum'] ?? null) {
            $minimum = round(floatval($item['item_minimum']), 2);
            $other = round($others[$group($item)] ?? 0.0, 2);
            $figures[intval($item['item_id'])] = ['minimum' => $minimum, 'others' => $other, 'top_up' => max(0.0, round($minimum - $other, 2))];
        }
    }
    return $figures;
}

/*
 * Before a document is totalled, while its lines can change: each minimum commit line priced to top
 * it up, then a percentage discount worked out and kept as its discount. The discount it has now.
 */
function billingRulesApply($type, $doc_id, $discount, $percent) {
    global $mysqli;
    if (!billingRulesReady()) {
        return $discount;
    }
    $t = billingType($type);
    $c = $t['col'];
    $doc_id = intval($doc_id);
    $items = billingItems($type, $doc_id);
    foreach (billingMinimumFigures($type, $items) as $item_id => $figure) {
        foreach ($items as $i => $item) {
            if (intval($item['item_id']) !== $item_id || (round(floatval($item['item_quantity']), 2) == 1.0 && round(floatval($item['item_price']), 2) == $figure['top_up'])) {
                continue;
            }
            // Its tax at its rate - or, its rate gone, at the rate it was charged
            if (!intval($item['item_tax_id']) || taxRow($item['item_tax_id'])) {
                [$subtotal, $tax, $total] = billingLineTax(1, $figure['top_up'], $item['item_tax_id']);
            } else {
                $rate = floatval($item['item_subtotal']) != 0 ? floatval($item['item_tax']) / floatval($item['item_subtotal']) * 100 : 0;
                [$subtotal, $tax, $total] = billingLineAmounts(1, $figure['top_up'], $rate);
            }
            mysqli_query($mysqli, "UPDATE {$t['items']} SET item_quantity = 1, item_price = " . sprintf('%.2f', $figure['top_up']) . ", item_subtotal = $subtotal, item_tax = $tax, item_total = $total
                WHERE item_id = $item_id");
            $items[$i]['item_subtotal'] = $subtotal;
        }
    }
    if ($percent === null) {
        return $discount;
    }
    // A quote's is the part its discount is on - the rest take theirs as it is shown (quoteLineGroups())
    if ($type === 'quote') {
        $groups = quoteLineGroups($items, 0, $percent);
        $amount = $groups[isset($groups['']) ? '' : array_key_first($groups)]['discount'];
    } else {
        $amount = billingPercentDiscount($items, $percent);
    }
    if ($amount != floatval($discount)) {
        mysqli_query($mysqli, "UPDATE {$t['table']} SET {$c}_discount_amount = " . sprintf('%.2f', $amount) . " WHERE {$c}_id = $doc_id");
    }
    return $amount;
}

/*
 * A document's discount from its Edit window ($_POST) - a percentage (discount_type percent,
 * discount_percent), or money ($money_field). [discount, percent or null], or null for a
 * percentage that isn't over 0 and up to 100.
 */
function billingDiscountPosted($money_field) {
    if (($_POST['discount_type'] ?? '') === 'percent' && billingRulesReady()) {
        $percent = billingNumberInput(str_replace('%', '', (string) ($_POST['discount_percent'] ?? '')));
        return $percent === null || $percent <= 0 || $percent > 100 ? null : [0.0, round($percent, 3)];
    }
    return [round(floatval($_POST[$money_field] ?? 0), 2), null];
}

/** The SET for a document's discount - its money, and on a database with them its percentage. */
function billingDiscountSetSql($type, $discount, $percent) {
    $c = billingType($type)['col'];
    return "{$c}_discount_amount = " . sprintf('%.2f', floatval($discount))
        . (billingRulesReady() ? ", {$c}_discount_percent = " . ($percent === null ? 'NULL' : sprintf('%.3f', $percent)) : '');
}

/** The minimum commit SET for a line copied from another - none when $keep is false (fixed at what it came to). */
function billingMinimumCopySql(array $item, $keep = true) {
    if (!billingRulesReady()) {
        return '';
    }
    return ', item_minimum = ' . ($keep && ($item['item_minimum'] ?? null) ? sprintf('%.2f', $item['item_minimum']) : 'NULL');
}
