<?php
define('number_regex', '/[^0-9]/');

// Variable assignment from POST (or: blank/from DB is updating)

// create.php has no row to fall back on
$contact_row = $contact_row ?? null;

if (isset($_POST['contact_name'])) {
    $name = escapeSql($_POST['contact_name']);
} elseif ($contact_row) {
    $name = mysqli_real_escape_string($mysqli, $contact_row['contact_name']);
} else {
    $name = '';
}

if (isset($_POST['contact_title'])) {
    $title = escapeSql($_POST['contact_title']);
} elseif ($contact_row) {
    $title = mysqli_real_escape_string($mysqli, $contact_row['contact_title']);
} else {
    $title = '';
}

if (isset($_POST['contact_department'])) {
    $department = escapeSql($_POST['contact_department']);
} elseif ($contact_row) {
    $department = mysqli_real_escape_string($mysqli, $contact_row['contact_department']);
} else {
    $department = '';
}

if (isset($_POST['contact_email'])) {
    $email = escapeSql($_POST['contact_email']);
} elseif ($contact_row) {
    $email = mysqli_real_escape_string($mysqli, $contact_row['contact_email']);
} else {
    $email = '';
}

// The alternate email - an address, not the same as the email (functions/contact.php); kept as it was when not posted
$email_alt_sql = '';
if (contactEmailAltReady() && isset($_POST['contact_email_alt'])) {
    $email_alt_sql = ", contact_email_alt = '" . escapeSql(contactEmailAltClean($_POST['contact_email_alt'], stripslashes($email))) . "'";
}

// Phone and mobile, each with its dial code - contact_phone_country_code and
// contact_mobile_country_code (353 for Ireland), or the one a number sent as
// +353 87 000 0001 or 00353 87 000 0001 starts with (importPhone()). A number
// with neither keeps the dial code it had - none, for a new contact.
$contact_number = function ($field) use ($contact_row) {
    if (isset($_POST["contact_$field"])) {
        [$found, $number] = importPhone((string) $_POST["contact_$field"]);
        $number = preg_replace(number_regex, '', $number);
    } else {
        $found = '';
        $number = (string) ($contact_row["contact_$field"] ?? '');
    }
    if (isset($_POST["contact_{$field}_country_code"])) {
        $code = preg_replace('/\D/', '', (string) $_POST["contact_{$field}_country_code"]);
    } elseif ($found !== '') {
        $code = $found;
    } else {
        $code = (string) ($contact_row["contact_{$field}_country_code"] ?? '');
    }
    return [escapeSql(mb_substr($number, 0, 200)), escapeSql(substr($code, 0, 10))];
};

[$phone, $phone_country_code] = $contact_number('phone');

if (isset($_POST['contact_extension'])) {
    $extension = preg_replace(number_regex, '', $_POST['contact_extension']);
} elseif ($contact_row) {
    $extension = mysqli_real_escape_string($mysqli, $contact_row['contact_extension']);
} else {
    $extension = '';
}

[$mobile, $mobile_country_code] = $contact_number('mobile');

if (isset($_POST['contact_notes'])) {
    $notes = escapeSql($_POST['contact_notes']);
} elseif ($contact_row) {
    $notes = mysqli_real_escape_string($mysqli, $contact_row['contact_notes']);
} else {
    $notes = '';
}

if (isset($_POST['contact_primary'])) {
    $primary = intval($_POST['contact_primary']);
} elseif ($contact_row) {
    $primary = $contact_row['contact_primary'];
} else {
    $primary = '0';
}

if (isset($_POST['contact_important'])) {
    $important = intval($_POST['contact_important']);
} elseif ($contact_row) {
    $important = $contact_row['contact_important'];
} else {
    $important = '0';
}

if (isset($_POST['contact_billing'])) {
    $billing = intval($_POST['contact_billing']);
} elseif ($contact_row) {
    $billing = $contact_row['contact_billing'];
} else {
    $billing = '0';
}

if (isset($_POST['contact_technical'])) {
    $technical = intval($_POST['contact_technical']);
} elseif ($contact_row) {
    $technical = $contact_row['contact_technical'];
} else {
    $technical = '0';
}

// Where they work, when sent - an array, or ids separated by commas - is the whole list: create.php
// and update.php link exactly these (linkSet()), the client's own only. Left out, an update leaves them.
$location_ids = array_key_exists('contact_location_ids', $_POST)
    ? array_values(array_filter(array_map('intval', is_array($_POST['contact_location_ids']) ? $_POST['contact_location_ids'] : explode(',', (string) $_POST['contact_location_ids']))))
    : null;
