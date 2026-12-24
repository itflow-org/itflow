<?php

/*
 * API - what the lists behind the read.php endpoints share: a page of the records that match,
 * with how many match in all, and the filters taken from the address. Included by
 * require_get_method.php.
 *
 * A value a filter can't use is turned away with 400. Passed over, the answer would be every
 * record, to something that thinks it has the few it asked for.
 */

if (!function_exists('apiDeny')) {
    http_response_code(404);
    exit();
}

require_once __DIR__ . '/form_input.php';

/**
 * A page of a list, for read_output.php, which gives $api_total as the answer's total.
 *
 * In the order the records were added, by $id - or with order=newest, the last one added first.
 * A list with an order of its own gives that as $order instead, and one too long to count on
 * every call has $counted false, for an answer without a total.
 */
function apiList($columns, $from, $where, $id, $order = '', $counted = true) {
    global $mysqli, $limit, $offset, $api_total;

    if ($order === '') {
        $order = $id;
        if (isset($_GET['order'])) {
            if (!in_array($_GET['order'], ['newest', 'oldest'], true)) {
                apiFormRefuse('order is newest or oldest');
            }
            $order .= $_GET['order'] === 'newest' ? ' DESC' : '';
        }
    }
    $sql = mysqli_query($mysqli, "SELECT $columns FROM $from WHERE $where ORDER BY $order LIMIT $limit OFFSET $offset");

    if ($counted) {
        // Only a full page needs the count - a shorter one is the last, and says itself
        $found = $sql ? mysqli_num_rows($sql) : 0;
        $api_total = $found < $limit ? $offset + $found : intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM $from WHERE $where"))[0]);
    }
    return $sql;
}

/** Those with one of these ids, for each of these columns asked for: ticket_status=1,2. */
function apiIdsSql(array $columns) {
    $sql = '';
    foreach ($columns as $column) {
        if (!isset($_GET[$column])) {
            continue;
        }
        if (!is_string($_GET[$column]) || !preg_match('/^\s*\d+\s*(,\s*\d+\s*)*$/', $_GET[$column])) {
            apiFormRefuse("$column is an id, or several with commas between them");
        }
        $sql .= " AND $column IN (" . implode(',', array_map('intval', explode(',', $_GET[$column]))) . ")";
    }
    return $sql;
}

/** Those with one of these words in a column that has only these: invoice_status=Sent,Viewed. */
function apiWordsSql($column, array $words) {
    if (!isset($_GET[$column])) {
        return '';
    }
    $asked = is_string($_GET[$column]) ? array_map('trim', explode(',', $_GET[$column])) : [''];
    $found = array_uintersect($words, $asked, 'strcasecmp');
    if (count($found) !== count(array_unique(array_map('strtolower', $asked)))) {
        apiFormRefuse("$column is " . implode(', ', array_slice($words, 0, -1)) . ' or ' . end($words) . ', or several with commas between them');
    }
    return " AND $column IN ('" . implode("', '", $found) . "')";
}

/** Those a yes or no is true of, with 1 - and with 0, the rest. */
function apiYesNoSql($name, $condition) {
    if (!isset($_GET[$name])) {
        return '';
    }
    if (!in_array($_GET[$name], ['0', '1'], true)) {
        apiFormRefuse("$name is 1 or 0");
    }
    return $_GET[$name] === '1' ? " AND $condition" : " AND NOT $condition";
}

/** Those dated from one day to another, both counted: from=2026-12-01&to=2026-12-31, or just one of them. */
function apiDaysSql($column) {
    $sql = '';
    foreach (['from' => '>=', 'to' => '<='] as $name => $is) {
        if (isset($_GET[$name])) {
            $day = is_string($_GET[$name]) ? DateTime::createFromFormat('!Y-m-d', $_GET[$name]) : false;
            if (!$day || $day->format('Y-m-d') !== $_GET[$name]) {
                apiFormRefuse("$name is a day, such as 2026-12-24");
            }
            $sql .= " AND $column $is '" . $day->format('Y-m-d') . "'";
        }
    }
    return $sql;
}

/**
 * Those added or changed since changed_since: a day, or a day and time - in ITFlow's timezone unless
 * it names its own. $prefix is what the record's columns start with, and $also other ways it can
 * have changed, with :since for the time.
 */
function apiChangedSql($prefix, $also = '') {
    if (!isset($_GET['changed_since'])) {
        return '';
    }
    $since = is_string($_GET['changed_since']) && preg_match('/^\d{4}-\d\d-\d\d([T ]\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d:?\d\d)?)?$/', $_GET['changed_since'])
        ? date_create($_GET['changed_since']) : false;
    if (!$since) {
        apiFormRefuse('changed_since is a day, or a day and time, such as 2026-12-24 or 2026-12-24T14:00:00Z');
    }
    $since = $since->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    return " AND ({$prefix}_updated_at >= '$since' OR {$prefix}_created_at >= '$since'" . ($also !== '' ? ' OR ' . str_replace(':since', "'$since'", $also) : '') . ')';
}
