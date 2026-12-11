<?php

/*
 * ITFlow - Database update to version 4.7.1 (from 4.7.0)
 * Included by admin/database_updates.php - do not access directly
 *
 * A managed instance's backups can be set from its manager - managed_instances gains:
 *   - managed_instance_backup_schedule: '' its own admins decide, 'nightly' or 'off'
 *   - managed_instance_backup_time: the time of the nightly one, its own (HH:MM)
 *   - managed_instance_backup_type: what the nightly one is - full or database
 *   - managed_instance_backup_keep: how many of each type it keeps
 *
 * Re-runnable: each column is added only when it's missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_471_columns = [
    'managed_instance_backup_schedule' => "varchar(10) NOT NULL DEFAULT '' AFTER `managed_instance_update_delay_days`",
    'managed_instance_backup_time' => "varchar(5) NOT NULL DEFAULT '02:00' AFTER `managed_instance_backup_schedule`",
    'managed_instance_backup_type' => "varchar(20) NOT NULL DEFAULT 'full' AFTER `managed_instance_backup_time`",
    'managed_instance_backup_keep' => "int(11) NOT NULL DEFAULT 5 AFTER `managed_instance_backup_type`",
];
foreach ($itflow_471_columns as $itflow_471_column => $itflow_471_definition) {
    $itflow_471_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'managed_instances' AND COLUMN_NAME = '$itflow_471_column' LIMIT 1");
    if ($itflow_471_has && mysqli_num_rows($itflow_471_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `managed_instances` ADD `$itflow_471_column` $itflow_471_definition");
    }
}

unset($itflow_471_columns, $itflow_471_column, $itflow_471_definition, $itflow_471_has);
