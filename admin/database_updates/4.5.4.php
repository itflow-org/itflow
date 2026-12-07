<?php

/*
 * ITFlow - Database update to version 4.5.4 (from 4.5.3)
 * Included by admin/database_updates.php - do not access directly
 *
 * Project phases (functions/project_phase.php): project_phases holds a project's
 * phases in order, each with its dates, budget and when it was completed, and
 * tickets.ticket_project_phase_id the one a ticket is in (0 for none). A project
 * template's phases are project_template_phases, and
 * project_template_ticket_templates.project_template_phase_id the one each of
 * its ticket templates is raised in.
 *
 * Re-runnable: each table is made only when it isn't there, each column added
 * only when it is missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `project_phases` (
    `project_phase_id` int(11) NOT NULL AUTO_INCREMENT,
    `project_phase_project_id` int(11) NOT NULL,
    `project_phase_name` varchar(200) NOT NULL,
    `project_phase_order` int(11) NOT NULL DEFAULT 0,
    `project_phase_start` date DEFAULT NULL,
    `project_phase_due` date DEFAULT NULL,
    `project_phase_budget_hours` decimal(8,2) DEFAULT NULL,
    `project_phase_completed_at` datetime DEFAULT NULL,
    `project_phase_completed_by` int(11) NOT NULL DEFAULT 0,
    `project_phase_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `project_phase_updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
    PRIMARY KEY (`project_phase_id`),
    KEY `project_phase_project_id` (`project_phase_project_id`,`project_phase_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `project_template_phases` (
    `project_template_phase_id` int(11) NOT NULL AUTO_INCREMENT,
    `project_template_phase_template_id` int(11) NOT NULL,
    `project_template_phase_name` varchar(200) NOT NULL,
    `project_template_phase_order` int(11) NOT NULL DEFAULT 0,
    `project_template_phase_days` int(11) NOT NULL DEFAULT 0,
    `project_template_phase_budget_hours` decimal(8,2) DEFAULT NULL,
    PRIMARY KEY (`project_template_phase_id`),
    KEY `project_template_phase_template_id` (`project_template_phase_template_id`,`project_template_phase_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

foreach ([
    ['tickets', 'ticket_project_phase_id', "ADD `ticket_project_phase_id` int(11) NOT NULL DEFAULT 0 AFTER `ticket_project_id`"],
    ['project_template_ticket_templates', 'project_template_phase_id', "ADD `project_template_phase_id` int(11) NOT NULL DEFAULT 0"],
] as [$itflow_454_table, $itflow_454_column, $itflow_454_add]) {
    $itflow_454_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$itflow_454_table'
        AND COLUMN_NAME = '$itflow_454_column' LIMIT 1");
    if ($itflow_454_has && mysqli_num_rows($itflow_454_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `$itflow_454_table` $itflow_454_add");
    }
}
