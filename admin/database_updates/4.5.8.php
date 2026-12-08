<?php

/*
 * ITFlow - Database update to version 4.5.8 (from 4.5.7)
 * Included by admin/database_updates.php - do not access directly
 *
 * Unlimited support hours on contracts (functions/contract_hours.php): contracts.contract_unlimited_hours
 * and contract_templates.contract_template_unlimited_hours - every billable ticket drawn in full, in
 * place of hours each month - and contract_blocks.contract_block_unlimited on the month's block they
 * make.
 *
 * Percentage discounts and minimum commits (functions/billing_rules.php): invoices, quotes and
 * recurring invoices take a discount_percent (NULL is a discount in money, as before), products a
 * product_never_discounted, and each kind of line an item_minimum - the amount a minimum commit
 * line tops its document up to.
 *
 * Mountaineer IT's build kept these in tables of its own: what is in them is copied here when they
 * are there (mit_billing_discounts, mit_product_no_discount, mit_billing_minimums), and its
 * unlimited contracts - 99,999 hours each month, and a month's block of as many - are marked
 * unlimited. Its tables are left as they are.
 *
 * Re-runnable: each column is added only when it is missing, and the copies only fill what is empty.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_458_has = function ($table, $column = null) use ($mysqli) {
    $sql = "SELECT 1 FROM information_schema." . ($column === null ? "TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'"
        : "COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$column'") . " LIMIT 1";
    $result = mysqli_query($mysqli, $sql);
    return $result && mysqli_num_rows($result) > 0;
};

foreach ([
    ['contracts', 'contract_unlimited_hours', "tinyint(1) NOT NULL DEFAULT 0 AFTER `contract_monthly_hours`"],
    ['contract_templates', 'contract_template_unlimited_hours', "tinyint(1) NOT NULL DEFAULT 0 AFTER `contract_template_monthly_hours`"],
    ['contract_blocks', 'contract_block_unlimited', "tinyint(1) NOT NULL DEFAULT 0 AFTER `contract_block_hours`"],
    ['invoices', 'invoice_discount_percent', "decimal(6,3) DEFAULT NULL AFTER `invoice_discount_amount`"],
    ['quotes', 'quote_discount_percent', "decimal(6,3) DEFAULT NULL AFTER `quote_discount_amount`"],
    ['recurring_invoices', 'recurring_invoice_discount_percent', "decimal(6,3) DEFAULT NULL AFTER `recurring_invoice_discount_amount`"],
    ['products', 'product_never_discounted', "tinyint(1) NOT NULL DEFAULT 0 AFTER `product_track_stock`"],
    ['invoice_items', 'item_minimum', "decimal(15,2) DEFAULT NULL AFTER `item_total`"],
    ['quote_items', 'item_minimum', "decimal(15,2) DEFAULT NULL AFTER `item_total`"],
    ['recurring_invoice_items', 'item_minimum', "decimal(15,2) DEFAULT NULL AFTER `item_total`"],
] as [$itflow_458_table, $itflow_458_column, $itflow_458_definition]) {
    if ($itflow_458_has($itflow_458_table) && !$itflow_458_has($itflow_458_table, $itflow_458_column)) {
        mysqli_query($mysqli, "ALTER TABLE `$itflow_458_table` ADD `$itflow_458_column` $itflow_458_definition");
    }
}

// Mountaineer IT's unlimited contracts and templates - 99,999 hours each month - and the months' blocks they made
mysqli_query($mysqli, "UPDATE contracts SET contract_unlimited_hours = 1, contract_monthly_hours = 0 WHERE contract_monthly_hours >= 50000");
mysqli_query($mysqli, "UPDATE contract_templates SET contract_template_unlimited_hours = 1, contract_template_monthly_hours = 0 WHERE contract_template_monthly_hours >= 50000");
mysqli_query($mysqli, "UPDATE contract_blocks SET contract_block_unlimited = 1, contract_block_hours = 0 WHERE contract_block_hours >= 50000 AND contract_block_month IS NOT NULL");

// Its percentage discounts, products never discounted and minimum commit lines
if ($itflow_458_has('mit_billing_discounts')) {
    foreach (['invoice' => ['invoices', 'invoice'], 'quote' => ['quotes', 'quote'], 'recurring' => ['recurring_invoices', 'recurring_invoice']] as $itflow_458_type => [$itflow_458_table, $itflow_458_col]) {
        mysqli_query($mysqli, "UPDATE `$itflow_458_table` JOIN mit_billing_discounts ON doc_type = '$itflow_458_type' AND doc_id = {$itflow_458_col}_id
            SET {$itflow_458_col}_discount_percent = LEAST(percent, 100) WHERE {$itflow_458_col}_discount_percent IS NULL AND percent > 0");
    }
}
if ($itflow_458_has('mit_product_no_discount')) {
    mysqli_query($mysqli, "UPDATE products JOIN mit_product_no_discount USING (product_id) SET product_never_discounted = 1");
}
if ($itflow_458_has('mit_billing_minimums')) {
    foreach (['invoice' => 'invoice_items', 'quote' => 'quote_items', 'recurring' => 'recurring_invoice_items'] as $itflow_458_type => $itflow_458_table) {
        mysqli_query($mysqli, "UPDATE `$itflow_458_table` i JOIN mit_billing_minimums m ON m.doc_type = '$itflow_458_type' AND m.item_id = i.item_id
            SET i.item_minimum = m.minimum WHERE i.item_minimum IS NULL AND m.minimum > 0");
    }
}

unset($itflow_458_has, $itflow_458_table, $itflow_458_column, $itflow_458_definition, $itflow_458_type, $itflow_458_col);
