<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


if (isset($_GET['invoice_id'])) {
    // Invoice via ID (single)
    $id = intval($_GET['invoice_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM invoices WHERE invoice_id = '$id' AND 1=1 " . apiClientScopeSql('invoice_client_id') . "");

} else {
    // All invoices (by client ID if given, or all in general if key permits), narrowed to those asked for
    $where = '1=1' . apiWordsSql('invoice_status', ['Draft', 'Sent', 'Viewed', 'Partial', 'Paid', 'Cancelled', 'Non-Billable'])
        . apiYesNoSql('overdue', "(invoice_status IN ('" . implode("', '", invoiceOpenStatuses()) . "') AND invoice_due < CURDATE())")
        . apiDaysSql('invoice_date') . apiChangedSql('invoice');
    $sql = apiList('*', 'invoices', $where . apiClientScopeSql('invoice_client_id'), 'invoice_id');
}

// Each with its subtotal, tax, tax by part and registration numbers (billingApiTaxRows())
$api_rows = function (array $rows) {
    return billingApiTaxRows('invoice', $rows);
};

// Output
require_once "../read_output.php";

