<?php

/*
 * ITFlow - Database update to version 4.8.9 (from 4.8.8)
 * Included by admin/database_updates.php - do not access directly
 *
 *   users.user_contact_id - the agent's contact on your own company's client record (Edit User > Contact,
 *     functions/user_contact.php): where their title, department, phones and devices are kept. 0 is none.
 *
 * Re-runnable: the column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_489_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'user_contact_id' LIMIT 1");
if ($itflow_489_has && mysqli_num_rows($itflow_489_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `users` ADD `user_contact_id` int(11) NOT NULL DEFAULT 0 AFTER `user_office_id`");
}

unset($itflow_489_has);
