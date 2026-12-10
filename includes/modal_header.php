<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';

header('Content-Type: application/json');

// A window - permissionRefuse() (functions/auth.php) answers in one too
define('ITFLOW_MODAL', true);

// A bulk window's ticked records come posted (js/ajax_modal.js) - hundreds don't fit in its address -
// and are read as the rest of what it was opened with
foreach ($_POST as $name => $value) {
    if (is_array($value) && substr($name, -4) === '_ids') {
        $_GET[$name] = $value;
    }
}

// Check for the 'id' parameter
//if (!isset($_GET['id'])) {
//    echo json_encode(['error' => 'ID missing.']);
//    exit;
//}
