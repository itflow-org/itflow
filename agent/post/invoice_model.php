<?php
defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

$date = escapeSql($_POST['date']);
$category = intval($_POST['category']);
$scope = escapeSql($_POST['scope'] ?? '');
// In money, or a percentage of the lines (functions/billing_rules.php)
$invoice_discount_posted = billingDiscountPosted('invoice_discount');
if ($invoice_discount_posted === null) {
    flashAlert('A percentage discount is a number over 0, up to 100', 'error');
    redirect();
}
[$invoice_discount, $invoice_discount_percent] = $invoice_discount_posted;
$recurring_discount = round(floatval($_POST['recurring_discount'] ?? 0), 2);

$config_invoice_prefix = escapeSql($config_invoice_prefix);
