<?php

/*
 * ITFlow - Database update to version 4.6.2 (from 4.6.1)
 * Included by admin/database_updates.php - do not access directly
 *
 * A contact can work at any number of the client's locations - the office manager who covers
 * both sites, the tech who floats between branches. They are links now, in contact_locations
 * (functions/links.php), in place of contacts.contact_location_id.
 *
 * Each contact's location goes into contact_locations - only the client's own, as everywhere
 * else - and the column goes. Links already in that table stay, unless they cross to another
 * client's locations.
 *
 * Re-runnable: the table is only made when it is missing, the copy only adds what is missing,
 * and the column only goes when it is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `contact_locations` (
    `contact_id` int(11) NOT NULL,
    `location_id` int(11) NOT NULL,
    PRIMARY KEY (`contact_id`,`location_id`),
    KEY `location_id` (`location_id`),
    CONSTRAINT `contact_locations_ibfk_1` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`contact_id`) ON DELETE CASCADE,
    CONSTRAINT `contact_locations_ibfk_2` FOREIGN KEY (`location_id`) REFERENCES `locations` (`location_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$itflow_462_column = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'contact_location_id' LIMIT 1");
if ($itflow_462_column && mysqli_num_rows($itflow_462_column) > 0) {
    mysqli_query($mysqli, "INSERT IGNORE INTO contact_locations (contact_id, location_id)
        SELECT contact_id, contact_location_id FROM contacts
        JOIN locations ON location_id = contact_location_id AND location_client_id = contact_client_id
        WHERE contact_location_id > 0");
    mysqli_query($mysqli, "ALTER TABLE contacts DROP COLUMN contact_location_id");
}

// A link to another client's location - nothing ever offered one, and nothing shows it
mysqli_query($mysqli, "DELETE l FROM contact_locations l JOIN contacts c ON c.contact_id = l.contact_id
    JOIN locations s ON s.location_id = l.location_id WHERE s.location_client_id != c.contact_client_id");

unset($itflow_462_column);
