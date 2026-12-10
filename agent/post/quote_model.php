<?php
defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

$date = escapeSql($_POST['date']);
$expire = escapeSql($_POST['expire']);
$category = intval($_POST['category']);
$scope = escapeSql($_POST['scope'] ?? '');
// In money, or a percentage of the lines (functions/billing_rules.php)
$quote_discount_posted = billingDiscountPosted('quote_discount');
if ($quote_discount_posted === null) {
    flashAlert('A percentage discount is a number over 0, up to 100', 'error');
    redirect();
}
[$quote_discount, $quote_discount_percent] = $quote_discount_posted;

$config_quote_prefix = escapeSql($config_quote_prefix);
