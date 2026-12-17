<?php

/*
 * ITFlow - Database update to version 4.8.5 (from 4.8.4)
 * Included by admin/database_updates.php - do not access directly
 *
 *   ticket_parts - the parts and materials used on a ticket (functions/ticket_parts.php): from Products
 *     (product_id) or written in, how many, the price (NULL until someone with Sales access prices it), the
 *     asset it went into, and where it was billed - the invoice and its line, 0 until then. Not billable (0)
 *     is one left off the bill, and stock_taken what that took off the shelf. Goes with its ticket.
 *
 * Re-runnable: the table is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `ticket_parts` (
    `ticket_part_id` int(11) NOT NULL AUTO_INCREMENT,
    `ticket_part_ticket_id` int(11) NOT NULL,
    `ticket_part_product_id` int(11) NOT NULL DEFAULT 0,
    `ticket_part_name` varchar(200) NOT NULL,
    `ticket_part_description` text DEFAULT NULL,
    `ticket_part_quantity` decimal(15,2) NOT NULL DEFAULT 1.00,
    `ticket_part_price` decimal(15,2) DEFAULT NULL,
    `ticket_part_asset_id` int(11) NOT NULL DEFAULT 0,
    `ticket_part_billable` tinyint(1) NOT NULL DEFAULT 1,
    `ticket_part_stock_taken` decimal(15,2) NOT NULL DEFAULT 0.00,
    `ticket_part_invoice_id` int(11) NOT NULL DEFAULT 0,
    `ticket_part_invoice_item_id` int(11) NOT NULL DEFAULT 0,
    `ticket_part_created_by` int(11) NOT NULL DEFAULT 0,
    `ticket_part_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `ticket_part_updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
    PRIMARY KEY (`ticket_part_id`),
    KEY `ticket_part_ticket_id` (`ticket_part_ticket_id`),
    KEY `ticket_part_invoice_id` (`ticket_part_invoice_id`),
    KEY `ticket_part_product_id` (`ticket_part_product_id`),
    CONSTRAINT `ticket_parts_ibfk_1` FOREIGN KEY (`ticket_part_ticket_id`) REFERENCES `tickets` (`ticket_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
