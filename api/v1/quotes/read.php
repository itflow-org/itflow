<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


if (isset($_GET['quote_id'])) {
    // quote via ID (single)
    $id = intval($_GET['quote_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM quotes WHERE quote_id LIKE '$id' AND 1=1 " . apiClientScopeSql('quote_client_id') . "");

} else {
    // All quotes (by client ID if given, or all in general if key permits), narrowed to those asked for
    $where = '1=1' . apiWordsSql('quote_status', ['Draft', 'Sent', 'Viewed', 'Accepted', 'Declined', 'Invoiced']) . apiDaysSql('quote_date') . apiChangedSql('quote');
    $sql = apiList('*', 'quotes', $where . apiClientScopeSql('quote_client_id'), 'quote_id');
}

// Each with its subtotal, tax, tax by part and registration numbers (billingApiTaxRows()),
// and who signed it - without the signature picture itself, as contracts leave theirs out
$api_rows = function (array $rows) {
    foreach ($rows as &$row) {
        unset($row['quote_signed_image']);
    }
    unset($row);
    return billingApiTaxRows('quote', $rows);
};

// Output
require_once "../read_output.php";

