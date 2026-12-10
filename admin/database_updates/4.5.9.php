<?php

/*
 * ITFlow - Database update to version 4.5.9 (from 4.5.8)
 * Included by admin/database_updates.php - do not access directly
 *
 * Timesheets and payroll, a module switched on in Admin > Settings > Modules (functions/timesheets.php):
 *   settings.config_module_enable_timesheets (off) and the config_timesheet_* rules - the pay period,
 *     approval and locking, reminders, how hours show, ticket time, the normal week, overtime and lost time;
 *   user_settings.user_config_timesheet_reminders - whether an agent is reminded to fill theirs in;
 *   the Timesheets permission (modules.module_timesheets);
 *   charge_codes - what hours go against besides ticket time;
 *   timesheets - one per person and pay period, with its status;
 *   timesheet_entries - hours on charge codes, and what an approved period keeps of its ticket time and pay figures;
 *   timesheet_people - each person's normal week, approver, employee ID, pay type, hire date and California rules;
 *   leave_banks, leave_ledger, leave_rates - leave balances (functions/timesheet_leave.php);
 *   timesheet_work_periods, timesheet_days, timesheet_time_changes, timesheet_attestations - California time
 *     records (functions/timesheet_california.php); timesheet_days also keeps a missed rest break on any day;
 *   an index on ticket_replies.ticket_reply_work_start - timesheets count a note's time on the day it was worked.
 *
 * Mountaineer IT's build kept timesheets in tables of its own (mit_*): what is in them is copied here, keeping
 * their ids, when they are there and these are empty - with its settings, its people's time zones and its
 * reminder choices - and the module is switched on when it was in use there. Its tables are left as they are.
 * Otherwise a starting list of charge codes and two leave banks (PTO and Sick, earning nothing until set) go in.
 *
 * Re-runnable: each column, table and index is added only when it is missing, and the copies and the starting
 * lists only go into empty tables.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_459_has = function ($table, $column = null) use ($mysqli) {
    $sql = "SELECT 1 FROM information_schema." . ($column === null ? "TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'"
        : "COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$column'") . " LIMIT 1";
    $result = mysqli_query($mysqli, $sql);
    return $result && mysqli_num_rows($result) > 0;
};
$itflow_459_empty = function ($table) use ($mysqli) {
    return intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM `$table`"))[0]) === 0;
};

foreach ([
    ['settings', 'config_module_enable_timesheets', "tinyint(1) NOT NULL DEFAULT 0 AFTER `config_module_enable_kb`"],
    ['settings', 'config_timesheet_period', "varchar(20) NOT NULL DEFAULT 'semi_monthly'"],
    ['settings', 'config_timesheet_period_anchor', "date DEFAULT NULL"],
    ['settings', 'config_timesheet_week_start', "tinyint(1) NOT NULL DEFAULT 1"],
    ['settings', 'config_timesheet_approval', "tinyint(1) NOT NULL DEFAULT 1"],
    ['settings', 'config_timesheet_future', "varchar(10) NOT NULL DEFAULT 'all'"],
    ['settings', 'config_timesheet_lock_days', "int(11) NOT NULL DEFAULT 0"],
    ['settings', 'config_timesheet_remind_due', "tinyint(1) NOT NULL DEFAULT 0"],
    ['settings', 'config_timesheet_remind_late_days', "int(11) NOT NULL DEFAULT 0"],
    ['settings', 'config_timesheet_hours_format', "varchar(10) NOT NULL DEFAULT 'decimal'"],
    ['settings', 'config_timesheet_rounding', "int(11) NOT NULL DEFAULT 0"],
    ['settings', 'config_timesheet_ticket_time', "tinyint(1) NOT NULL DEFAULT 1"],
    ['settings', 'config_timesheet_billable', "varchar(10) NOT NULL DEFAULT 'all'"],
    ['settings', 'config_timesheet_schedule', "varchar(100) DEFAULT NULL"],
    ['settings', 'config_timesheet_overtime_day', "int(11) NOT NULL DEFAULT 0"],
    ['settings', 'config_timesheet_overtime_week', "int(11) NOT NULL DEFAULT 0"],
    ['settings', 'config_timesheet_auto_lost', "tinyint(1) NOT NULL DEFAULT 0"],
    ['settings', 'config_timesheet_auto_lost_paid', "tinyint(1) NOT NULL DEFAULT 0"],
    ['settings', 'config_timesheet_unallocated_code_id', "int(11) NOT NULL DEFAULT 0"],
    ['user_settings', 'user_config_timesheet_reminders', "tinyint(1) NOT NULL DEFAULT 1"],
] as [$itflow_459_table, $itflow_459_column, $itflow_459_definition]) {
    if (!$itflow_459_has($itflow_459_table, $itflow_459_column)) {
        mysqli_query($mysqli, "ALTER TABLE `$itflow_459_table` ADD `$itflow_459_column` $itflow_459_definition");
    }
}

if (!mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM modules WHERE module_name = 'module_timesheets'"))) {
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_timesheets', module_description = 'Access to everyone''s timesheets and the payroll report - everyone keeps their own'");
}

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `charge_codes` (
    `charge_code_id` int(11) NOT NULL AUTO_INCREMENT,
    `charge_code_name` varchar(100) NOT NULL,
    `charge_code_kind` varchar(10) NOT NULL DEFAULT 'work',
    `charge_code_paid` tinyint(1) NOT NULL DEFAULT 1,
    `charge_code_color` varchar(7) DEFAULT NULL,
    `charge_code_roles` varchar(255) DEFAULT NULL,
    `charge_code_note_required` tinyint(1) NOT NULL DEFAULT 0,
    `charge_code_daily_max` int(11) DEFAULT NULL,
    `charge_code_closure_fill` tinyint(1) NOT NULL DEFAULT 0,
    `charge_code_order` int(11) NOT NULL DEFAULT 0,
    `charge_code_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `charge_code_archived_at` datetime DEFAULT NULL,
    PRIMARY KEY (`charge_code_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `timesheets` (
    `timesheet_id` int(11) NOT NULL AUTO_INCREMENT,
    `timesheet_user_id` int(11) NOT NULL,
    `timesheet_period_start` date NOT NULL,
    `timesheet_period_end` date NOT NULL,
    `timesheet_status` varchar(10) NOT NULL DEFAULT 'open',
    `timesheet_submitted_at` datetime DEFAULT NULL,
    `timesheet_decided_by` int(11) NOT NULL DEFAULT 0,
    `timesheet_decided_at` datetime DEFAULT NULL,
    `timesheet_decision_note` varchar(255) DEFAULT NULL,
    `timesheet_reminded_due_at` datetime DEFAULT NULL,
    `timesheet_reminded_late_at` datetime DEFAULT NULL,
    `timesheet_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `timesheet_updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
    PRIMARY KEY (`timesheet_id`),
    UNIQUE KEY `timesheet_user_id` (`timesheet_user_id`,`timesheet_period_start`),
    KEY `timesheet_status` (`timesheet_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// source: manual (hours typed on a code), or what an approved period keeps - see TIMESHEET_STORED_SOURCES
mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `timesheet_entries` (
    `timesheet_entry_id` int(11) NOT NULL AUTO_INCREMENT,
    `timesheet_entry_user_id` int(11) NOT NULL,
    `timesheet_entry_date` date NOT NULL,
    `timesheet_entry_charge_code_id` int(11) NOT NULL DEFAULT 0,
    `timesheet_entry_source` varchar(20) NOT NULL DEFAULT 'manual',
    `timesheet_entry_minutes` int(11) NOT NULL DEFAULT 0,
    `timesheet_entry_note` varchar(255) DEFAULT NULL,
    `timesheet_entry_updated_by` int(11) NOT NULL DEFAULT 0,
    `timesheet_entry_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `timesheet_entry_updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
    PRIMARY KEY (`timesheet_entry_id`),
    UNIQUE KEY `timesheet_entry_cell` (`timesheet_entry_user_id`,`timesheet_entry_date`,`timesheet_entry_charge_code_id`,`timesheet_entry_source`),
    KEY `timesheet_entry_date` (`timesheet_entry_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// schedule: minutes Monday..Sunday ("480,480,480,480,480,0,0"), NULL = the company's; california_from: NULL = not on the rules
mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `timesheet_people` (
    `timesheet_person_user_id` int(11) NOT NULL,
    `timesheet_person_keeps` tinyint(1) NOT NULL DEFAULT 1,
    `timesheet_person_schedule` varchar(100) DEFAULT NULL,
    `timesheet_person_approver_id` int(11) NOT NULL DEFAULT 0,
    `timesheet_person_employee_id` varchar(50) DEFAULT NULL,
    `timesheet_person_pay_type` varchar(10) NOT NULL DEFAULT 'hourly',
    `timesheet_person_hire_date` date DEFAULT NULL,
    `timesheet_person_california_from` date DEFAULT NULL,
    `timesheet_person_updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
    PRIMARY KEY (`timesheet_person_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// method: none | period | worked | yearly; carryover_max: NULL keeps everything at year end, 0 none, else the most kept (minutes)
mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `leave_banks` (
    `leave_bank_id` int(11) NOT NULL AUTO_INCREMENT,
    `leave_bank_name` varchar(100) NOT NULL,
    `leave_bank_charge_codes` varchar(255) DEFAULT NULL,
    `leave_bank_method` varchar(10) NOT NULL DEFAULT 'none',
    `leave_bank_rate` int(11) NOT NULL DEFAULT 0,
    `leave_bank_per_worked` int(11) NOT NULL DEFAULT 0,
    `leave_bank_max` int(11) DEFAULT NULL,
    `leave_bank_carryover_max` int(11) DEFAULT NULL,
    `leave_bank_year_start` varchar(10) NOT NULL DEFAULT 'jan1',
    `leave_bank_waiting_days` int(11) NOT NULL DEFAULT 0,
    `leave_bank_allow_negative` tinyint(1) NOT NULL DEFAULT 0,
    `leave_bank_order` int(11) NOT NULL DEFAULT 0,
    `leave_bank_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `leave_bank_archived_at` datetime DEFAULT NULL,
    PRIMARY KEY (`leave_bank_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// kind: accrual (ref = the pay period's first day) | grant / carryover (ref = the leave year's first day) | adjust | start
mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `leave_ledger` (
    `leave_ledger_id` int(11) NOT NULL AUTO_INCREMENT,
    `leave_ledger_user_id` int(11) NOT NULL,
    `leave_ledger_bank_id` int(11) NOT NULL,
    `leave_ledger_date` date NOT NULL,
    `leave_ledger_minutes` int(11) NOT NULL,
    `leave_ledger_kind` varchar(10) NOT NULL,
    `leave_ledger_ref` varchar(10) DEFAULT NULL,
    `leave_ledger_note` varchar(255) DEFAULT NULL,
    `leave_ledger_created_by` int(11) NOT NULL DEFAULT 0,
    `leave_ledger_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`leave_ledger_id`),
    UNIQUE KEY `leave_ledger_auto` (`leave_ledger_user_id`,`leave_ledger_bank_id`,`leave_ledger_kind`,`leave_ledger_ref`),
    KEY `leave_ledger_bank_id` (`leave_ledger_bank_id`),
    KEY `leave_ledger_user_id` (`leave_ledger_user_id`,`leave_ledger_bank_id`,`leave_ledger_date`),
    CONSTRAINT `leave_ledger_bank` FOREIGN KEY (`leave_ledger_bank_id`) REFERENCES `leave_banks` (`leave_bank_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `leave_rates` (
    `leave_rate_user_id` int(11) NOT NULL,
    `leave_rate_bank_id` int(11) NOT NULL,
    `leave_rate_minutes` int(11) DEFAULT NULL,
    `leave_rate_excluded` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`leave_rate_user_id`,`leave_rate_bank_id`),
    KEY `leave_rate_bank_id` (`leave_rate_bank_id`),
    CONSTRAINT `leave_rate_bank` FOREIGN KEY (`leave_rate_bank_id`) REFERENCES `leave_banks` (`leave_bank_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// gap_before: the time before the block - NULL a meal break, 'off' off between the shifts of a split shift
mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `timesheet_work_periods` (
    `work_period_id` int(11) NOT NULL AUTO_INCREMENT,
    `work_period_user_id` int(11) NOT NULL,
    `work_period_date` date NOT NULL,
    `work_period_start_at` datetime NOT NULL,
    `work_period_end_at` datetime NOT NULL,
    `work_period_gap_before` varchar(10) DEFAULT NULL,
    `work_period_updated_by` int(11) NOT NULL DEFAULT 0,
    `work_period_updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`work_period_id`),
    KEY `work_period_user_id` (`work_period_user_id`,`work_period_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// meal1 / meal2: NULL | chose | not_provided (premium owed)
mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `timesheet_days` (
    `timesheet_day_user_id` int(11) NOT NULL,
    `timesheet_day_date` date NOT NULL,
    `timesheet_day_meal1` varchar(20) DEFAULT NULL,
    `timesheet_day_meal2` varchar(20) DEFAULT NULL,
    `timesheet_day_rest_missed` tinyint(1) NOT NULL DEFAULT 0,
    `timesheet_day_updated_by` int(11) NOT NULL DEFAULT 0,
    `timesheet_day_updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`timesheet_day_user_id`,`timesheet_day_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `timesheet_time_changes` (
    `time_change_id` int(11) NOT NULL AUTO_INCREMENT,
    `time_change_user_id` int(11) NOT NULL,
    `time_change_date` date NOT NULL,
    `time_change_by` int(11) NOT NULL,
    `time_change_by_name` varchar(200) NOT NULL DEFAULT '',
    `time_change_at` datetime NOT NULL DEFAULT current_timestamp(),
    `time_change_before` varchar(500) NOT NULL DEFAULT '',
    `time_change_after` varchar(500) NOT NULL DEFAULT '',
    `time_change_reason` varchar(255) DEFAULT NULL,
    `time_change_acknowledged_at` datetime DEFAULT NULL,
    PRIMARY KEY (`time_change_id`),
    KEY `time_change_user_id` (`time_change_user_id`,`time_change_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `timesheet_attestations` (
    `attestation_id` int(11) NOT NULL AUTO_INCREMENT,
    `attestation_timesheet_id` int(11) NOT NULL,
    `attestation_user_id` int(11) NOT NULL,
    `attestation_period_start` date NOT NULL,
    `attestation_period_end` date NOT NULL,
    `attestation_at` datetime NOT NULL DEFAULT current_timestamp(),
    `attestation_signature_name` varchar(200) NOT NULL,
    `attestation_ip` varchar(64) NOT NULL DEFAULT '',
    `attestation_user_agent` varchar(255) NOT NULL DEFAULT '',
    `attestation_text_version` varchar(20) NOT NULL,
    `attestation_statement` text NOT NULL,
    `attestation_breaks_ok` tinyint(1) NOT NULL DEFAULT 0,
    `attestation_exceptions` text DEFAULT NULL,
    `attestation_snapshot` mediumtext NOT NULL,
    `attestation_superseded_at` datetime DEFAULT NULL,
    PRIMARY KEY (`attestation_id`),
    KEY `attestation_timesheet_id` (`attestation_timesheet_id`),
    KEY `attestation_user_id` (`attestation_user_id`,`attestation_period_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

if (!mysqli_num_rows(mysqli_query($mysqli, "SHOW INDEX FROM ticket_replies WHERE Key_name = 'ticket_reply_work_start'"))) {
    mysqli_query($mysqli, "ALTER TABLE `ticket_replies` ADD INDEX `ticket_reply_work_start` (`ticket_reply_work_start`)");
}

// Mountaineer IT's timesheets, ids kept - each table only when ours is still empty
$itflow_459_copies = [
    'mit_charge_codes' => ['charge_codes', "INSERT INTO charge_codes (charge_code_id, charge_code_name, charge_code_kind, charge_code_paid, charge_code_color, charge_code_roles,
        charge_code_note_required, charge_code_daily_max, charge_code_closure_fill, charge_code_order, charge_code_created_at, charge_code_archived_at)
        SELECT code_id, code_name, code_kind, code_paid, IF(code_color REGEXP '^#[0-9A-Fa-f]{6}$', code_color, NULL), code_roles, code_note_required, code_daily_max,
        code_closure_fill, code_sort, code_created_at, code_archived_at FROM mit_charge_codes"],
    'mit_timesheets' => ['timesheets', "INSERT INTO timesheets (timesheet_id, timesheet_user_id, timesheet_period_start, timesheet_period_end, timesheet_status, timesheet_submitted_at,
        timesheet_decided_by, timesheet_decided_at, timesheet_decision_note, timesheet_reminded_due_at, timesheet_reminded_late_at, timesheet_created_at, timesheet_updated_at)
        SELECT sheet_id, user_id, period_start, period_end, status, submitted_at, decided_by, decided_at, decision_note, reminded_due_at, reminded_late_at, created_at, updated_at
        FROM mit_timesheets"],
    'mit_time_entries' => ['timesheet_entries', "INSERT INTO timesheet_entries (timesheet_entry_id, timesheet_entry_user_id, timesheet_entry_date, timesheet_entry_charge_code_id,
        timesheet_entry_source, timesheet_entry_minutes, timesheet_entry_note, timesheet_entry_updated_by, timesheet_entry_created_at, timesheet_entry_updated_at)
        SELECT entry_id, user_id, entry_date, code_id, source, minutes, note, updated_by, created_at, updated_at FROM mit_time_entries"],
    'mit_leave_banks' => ['leave_banks', "INSERT INTO leave_banks (leave_bank_id, leave_bank_name, leave_bank_charge_codes, leave_bank_method, leave_bank_rate, leave_bank_per_worked,
        leave_bank_max, leave_bank_carryover_max, leave_bank_year_start, leave_bank_waiting_days, leave_bank_allow_negative, leave_bank_order, leave_bank_created_at, leave_bank_archived_at)
        SELECT bank_id, bank_name, bank_codes, bank_method, bank_rate, bank_per_worked, bank_max, bank_carryover_max, bank_year_start, bank_waiting_days, bank_allow_negative,
        bank_sort, bank_created_at, bank_archived_at FROM mit_leave_banks"],
    'mit_leave_ledger' => ['leave_ledger', "INSERT INTO leave_ledger (leave_ledger_id, leave_ledger_user_id, leave_ledger_bank_id, leave_ledger_date, leave_ledger_minutes, leave_ledger_kind,
        leave_ledger_ref, leave_ledger_note, leave_ledger_created_by, leave_ledger_created_at)
        SELECT ledger_id, user_id, bank_id, entry_date, minutes, kind, ref, note, created_by, created_at FROM mit_leave_ledger"],
    'mit_leave_rates' => ['leave_rates', "INSERT INTO leave_rates (leave_rate_user_id, leave_rate_bank_id, leave_rate_minutes, leave_rate_excluded)
        SELECT user_id, bank_id, rate, excluded FROM mit_leave_rates"],
    'mit_ts_work_periods' => ['timesheet_work_periods', "INSERT INTO timesheet_work_periods (work_period_id, work_period_user_id, work_period_date, work_period_start_at, work_period_end_at,
        work_period_gap_before, work_period_updated_by, work_period_updated_at)
        SELECT period_id, user_id, work_date, start_at, end_at, IF(gap_before = 'off', 'off', NULL), updated_by, updated_at FROM mit_ts_work_periods"],
    'mit_ts_days' => ['timesheet_days', "INSERT INTO timesheet_days (timesheet_day_user_id, timesheet_day_date, timesheet_day_meal1, timesheet_day_meal2, timesheet_day_rest_missed,
        timesheet_day_updated_by, timesheet_day_updated_at)
        SELECT user_id, work_date, NULLIF(meal1, ''), NULLIF(meal2, ''), rest_missed, updated_by, updated_at FROM mit_ts_days"],
    'mit_ts_changes' => ['timesheet_time_changes', "INSERT INTO timesheet_time_changes (time_change_id, time_change_user_id, time_change_date, time_change_by, time_change_by_name,
        time_change_at, time_change_before, time_change_after, time_change_reason, time_change_acknowledged_at)
        SELECT change_id, user_id, work_date, changed_by, changed_by_name, changed_at, before_text, after_text, reason, acknowledged_at FROM mit_ts_changes"],
    'mit_ts_attestations' => ['timesheet_attestations', "INSERT INTO timesheet_attestations (attestation_id, attestation_timesheet_id, attestation_user_id, attestation_period_start,
        attestation_period_end, attestation_at, attestation_signature_name, attestation_ip, attestation_user_agent, attestation_text_version, attestation_statement,
        attestation_breaks_ok, attestation_exceptions, attestation_snapshot, attestation_superseded_at)
        SELECT attest_id, sheet_id, user_id, period_start, period_end, attested_at, signature_name, ip, user_agent, text_version, statement, breaks_ok, exceptions, snapshot,
        superseded_at FROM mit_ts_attestations"],
];
$itflow_459_from_fork = $itflow_459_has('mit_timesheets');
foreach ($itflow_459_copies as $itflow_459_from => [$itflow_459_to, $itflow_459_sql]) {
    // Its split shifts came with a column of their own, added later
    if ($itflow_459_from === 'mit_ts_work_periods' && $itflow_459_has($itflow_459_from) && !$itflow_459_has($itflow_459_from, 'gap_before')) {
        $itflow_459_sql = str_replace("IF(gap_before = 'off', 'off', NULL)", 'NULL', $itflow_459_sql);
    }
    if ($itflow_459_has($itflow_459_from) && $itflow_459_empty($itflow_459_to)) {
        mysqli_query($mysqli, $itflow_459_sql);
    }
}

if ($itflow_459_from_fork) {
    $itflow_459_setting = function ($name) use ($mysqli, $itflow_459_has) {
        if (!$itflow_459_has('mit_settings')) {
            return null;
        }
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT setting_value FROM mit_settings WHERE setting_name = '" . mysqli_real_escape_string($mysqli, $name) . "'"));
        return $row ? (string) $row[0] : null;
    };

    // Its people - California rules on (theirs, or by pay type: hourly) from the day they started there
    if ($itflow_459_has('mit_timesheet_people') && $itflow_459_empty('timesheet_people')) {
        $itflow_459_ca_start = $itflow_459_setting('ts_ca_start');
        $itflow_459_ca_start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $itflow_459_ca_start) ? $itflow_459_ca_start : date('Y-m-d');
        $itflow_459_columns = [];
        foreach (['keeps_timesheet', 'hire_date', 'ca_rules'] as $itflow_459_column) {
            $itflow_459_columns[$itflow_459_column] = $itflow_459_has('mit_timesheet_people', $itflow_459_column);
        }
        mysqli_query($mysqli, "INSERT INTO timesheet_people (timesheet_person_user_id, timesheet_person_keeps, timesheet_person_schedule, timesheet_person_approver_id,
            timesheet_person_employee_id, timesheet_person_pay_type, timesheet_person_hire_date, timesheet_person_california_from)
            SELECT user_id, " . ($itflow_459_columns['keeps_timesheet'] ? 'keeps_timesheet' : '1') . ", schedule, approver_id, employee_id,
            IF(pay_type IN ('hourly', 'salary', 'contractor'), pay_type, 'hourly'), " . ($itflow_459_columns['hire_date'] ? 'hire_date' : 'NULL') . ",
            " . ($itflow_459_columns['ca_rules']
                ? "IF(pay_type <> 'contractor' AND (ca_rules = 1 OR (ca_rules IS NULL AND pay_type = 'hourly')), '$itflow_459_ca_start', NULL)"
                : 'NULL') . "
            FROM mit_timesheet_people");
        // Their own time zones, where they have none here yet
        if ($itflow_459_has('mit_timesheet_people', 'time_zone')) {
            mysqli_query($mysqli, "INSERT INTO user_settings (user_id, user_config_timezone) SELECT p.user_id, p.time_zone FROM mit_timesheet_people p JOIN users ON users.user_id = p.user_id
                WHERE p.time_zone IS NOT NULL AND p.time_zone <> ''
                ON DUPLICATE KEY UPDATE user_config_timezone = COALESCE(user_settings.user_config_timezone, VALUES(user_config_timezone))");
        }
    }

    // Its settings, where it set them
    $itflow_459_sets = [];
    foreach ([
        'timesheet_period' => ['config_timesheet_period', ['semi_monthly', 'monthly', 'biweekly', 'weekly']],
        'timesheet_anchor' => ['config_timesheet_period_anchor', 'date'],
        'ts_week_start' => ['config_timesheet_week_start', [1, 7]],
        'ts_approval' => ['config_timesheet_approval', [0, 1]],
        'ts_future' => ['config_timesheet_future', ['all', 'leave', 'none']],
        'ts_autolock_days' => ['config_timesheet_lock_days', 'int'],
        'ts_remind_due' => ['config_timesheet_remind_due', [0, 1]],
        'ts_remind_late_days' => ['config_timesheet_remind_late_days', 'int'],
        'ts_format' => ['config_timesheet_hours_format', ['decimal', 'hm']],
        'ts_rounding' => ['config_timesheet_rounding', [0, 6, 15, 30]],
        'ts_ticket_time' => ['config_timesheet_ticket_time', [0, 1]],
        'ts_billable' => ['config_timesheet_billable', ['all', 'flag', 'client']],
        'ts_schedule' => ['config_timesheet_schedule', 'schedule'],
        'ts_ot_day' => ['config_timesheet_overtime_day', 'int'],
        'ts_ot_week' => ['config_timesheet_overtime_week', 'int'],
        'ts_auto_lost' => ['config_timesheet_auto_lost', [0, 1]],
        'ts_auto_lost_paid' => ['config_timesheet_auto_lost_paid', [0, 1]],
        'ts_unallocated_code' => ['config_timesheet_unallocated_code_id', 'int'],
    ] as $itflow_459_name => [$itflow_459_column, $itflow_459_allowed]) {
        $itflow_459_value = $itflow_459_setting($itflow_459_name);
        if ($itflow_459_value === null) {
            continue;
        }
        if ($itflow_459_allowed === 'int') {
            $itflow_459_sets[] = "$itflow_459_column = " . max(0, intval($itflow_459_value));
        } elseif ($itflow_459_allowed === 'date') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $itflow_459_value)) {
                $itflow_459_sets[] = "$itflow_459_column = '$itflow_459_value'";
            }
        } elseif ($itflow_459_allowed === 'schedule') {
            if (preg_match('/^\d{1,4}(,\d{1,4}){6}$/', $itflow_459_value)) {
                $itflow_459_sets[] = "$itflow_459_column = '$itflow_459_value'";
            }
        } elseif (in_array(is_int($itflow_459_allowed[0]) ? intval($itflow_459_value) : $itflow_459_value, $itflow_459_allowed, true)) {
            $itflow_459_sets[] = "$itflow_459_column = " . (is_int($itflow_459_allowed[0]) ? intval($itflow_459_value) : "'$itflow_459_value'");
        }
    }
    // In use there unless it was switched off
    if ($itflow_459_setting('module_timesheets') !== '0') {
        $itflow_459_sets[] = 'config_module_enable_timesheets = 1';
    }
    if ($itflow_459_sets) {
        mysqli_query($mysqli, "UPDATE settings SET " . implode(', ', $itflow_459_sets) . " WHERE company_id = 1");
    }

    // People who turned its reminders off
    if ($itflow_459_has('mit_user_preferences')) {
        mysqli_query($mysqli, "INSERT INTO user_settings (user_id, user_config_timesheet_reminders) SELECT p.user_id, 0 FROM mit_user_preferences p JOIN users ON users.user_id = p.user_id
            WHERE p.preference = 'timesheet.reminders' AND p.value = '0' ON DUPLICATE KEY UPDATE user_config_timesheet_reminders = 0");
    }
}

// A starting list, for an install that had none
if ($itflow_459_empty('charge_codes')) {
    mysqli_query($mysqli, "INSERT INTO charge_codes (charge_code_name, charge_code_kind, charge_code_paid, charge_code_color, charge_code_closure_fill, charge_code_order) VALUES
        ('Admin', 'work', 1, '#0d6efd', 0, 1), ('Training', 'work', 1, '#6610f2', 0, 2), ('Travel', 'work', 1, '#20c997', 0, 3), ('Lost time', 'lost', 1, '#dc3545', 0, 4),
        ('PTO', 'leave', 1, '#fd7e14', 0, 5), ('Holiday', 'leave', 1, '#198754', 1, 6), ('Sick leave', 'leave', 1, '#d63384', 0, 7), ('Unpaid leave', 'leave', 0, '#6c757d', 0, 8),
        ('Lunch', 'break', 0, '#adb5bd', 0, 9)");
}
if ($itflow_459_empty('leave_banks')) {
    $itflow_459_code = function ($name) use ($mysqli) {
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT charge_code_id FROM charge_codes WHERE charge_code_name = '$name' AND charge_code_kind = 'leave' LIMIT 1"));
        return $row ? "'" . intval($row[0]) . "'" : 'NULL';
    };
    mysqli_query($mysqli, "INSERT INTO leave_banks (leave_bank_name, leave_bank_charge_codes, leave_bank_order) VALUES
        ('PTO', " . $itflow_459_code('PTO') . ", 1), ('Sick', " . $itflow_459_code('Sick leave') . ", 2)");
}

unset($itflow_459_has, $itflow_459_empty, $itflow_459_table, $itflow_459_column, $itflow_459_definition, $itflow_459_copies, $itflow_459_from, $itflow_459_to,
    $itflow_459_sql, $itflow_459_from_fork, $itflow_459_setting, $itflow_459_ca_start, $itflow_459_columns, $itflow_459_sets, $itflow_459_name, $itflow_459_allowed,
    $itflow_459_value, $itflow_459_code);
