<?php

/*
 * ITFlow - Database update to version 4.8.6 (from 4.8.5)
 * Included by admin/database_updates.php - do not access directly
 *
 *   ticket_contacts - the people at the client a ticket is about (the new starter, everyone the outage hit),
 *     linked like its documents and files (LINK_RELATIONS, functions/links.php). Not its contact or CCs:
 *     nobody here is emailed. Goes with the ticket or the contact.
 *
 * Re-runnable: the table is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `ticket_contacts` (
    `ticket_id` int(11) NOT NULL,
    `contact_id` int(11) NOT NULL,
    PRIMARY KEY (`ticket_id`,`contact_id`),
    KEY `contact_id` (`contact_id`),
    CONSTRAINT `ticket_contacts_ibfk_1` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`ticket_id`) ON DELETE CASCADE,
    CONSTRAINT `ticket_contacts_ibfk_2` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`contact_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
