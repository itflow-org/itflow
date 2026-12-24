<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


if (isset($_GET['expense_id'])) {
    // Expense via ID (single)

    $id = intval($_GET['expense_id']);
    $sql = mysqli_query($mysqli, "SELECT * FROM expenses WHERE expense_id = '$id' AND 1=1 " . apiClientScopeSql('expense_client_id') . "");

} else {
    // All expenses, narrowed to those asked for

    $where = '1=1' . apiIdsSql(['expense_vendor_id', 'expense_category_id', 'expense_account_id']) . apiDaysSql('expense_date') . apiChangedSql('expense');
    $sql = apiList('*', 'expenses', $where . apiClientScopeSql('expense_client_id'), 'expense_id');
}

// Output
require_once "../read_output.php";

