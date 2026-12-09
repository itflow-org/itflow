<?php

/*
 * ITFlow - Database update to version 4.6.3 (from 4.6.2)
 * Included by admin/database_updates.php - do not access directly
 *
 * A certificate can cover any number of the client's domains - a SAN certificate for example.com
 * and example.net, a wildcard shared across a client's brands. They are links now, in
 * certificate_domains (functions/links.php), in place of certificates.certificate_domain_id.
 *
 * Each certificate's domain goes into certificate_domains - only the client's own, as everywhere
 * else - and the column goes. Links already in that table stay, unless they cross to another
 * client's domains.
 *
 * Re-runnable: the table is only made when it is missing, the copy only adds what is missing,
 * and the column only goes when it is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `certificate_domains` (
    `certificate_id` int(11) NOT NULL,
    `domain_id` int(11) NOT NULL,
    PRIMARY KEY (`certificate_id`,`domain_id`),
    KEY `domain_id` (`domain_id`),
    CONSTRAINT `certificate_domains_ibfk_1` FOREIGN KEY (`certificate_id`) REFERENCES `certificates` (`certificate_id`) ON DELETE CASCADE,
    CONSTRAINT `certificate_domains_ibfk_2` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`domain_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$itflow_463_column = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'certificates' AND COLUMN_NAME = 'certificate_domain_id' LIMIT 1");
if ($itflow_463_column && mysqli_num_rows($itflow_463_column) > 0) {
    mysqli_query($mysqli, "INSERT IGNORE INTO certificate_domains (certificate_id, domain_id)
        SELECT certificate_id, certificate_domain_id FROM certificates
        JOIN domains ON domain_id = certificate_domain_id AND domain_client_id = certificate_client_id
        WHERE certificate_domain_id > 0");
    mysqli_query($mysqli, "ALTER TABLE certificates DROP COLUMN certificate_domain_id");
}

// A link to another client's domain - nothing ever offered one, and nothing shows it
mysqli_query($mysqli, "DELETE l FROM certificate_domains l JOIN certificates c ON c.certificate_id = l.certificate_id
    JOIN domains d ON d.domain_id = l.domain_id WHERE d.domain_client_id != c.certificate_client_id");

unset($itflow_463_column);
