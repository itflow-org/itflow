<?php

/*
 * ITFlow - Database update to version 4.6.5 (from 4.6.4)
 * Included by admin/database_updates.php - do not access directly
 *
 * The OAuth tab's The app has - Microsoft Graph's mail permissions or Exchange's SMTP and IMAP
 * ones - is saved, in settings.config_mail_oauth_permissions. It only went with Connect Microsoft
 * 365, so saving the app first put it back to what the page took the app to have, and Connect
 * then asked Microsoft for the other permissions.
 *
 * Each install keeps what the page showed: Exchange's for a mailbox connected while Microsoft
 * Graph hasn't said the app has Mail.Send or Mail.ReadWrite, Graph's for the rest.
 *
 * Re-runnable: the column is only added, and set, when it is missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_465_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings' AND COLUMN_NAME = 'config_mail_oauth_permissions' LIMIT 1");

if ($itflow_465_has && mysqli_num_rows($itflow_465_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE settings ADD `config_mail_oauth_permissions` varchar(10) NOT NULL DEFAULT 'graph' AFTER `config_mail_oauth_tenant_id`");
    mysqli_query($mysqli, "UPDATE settings SET config_mail_oauth_permissions = 'exchange'
        WHERE COALESCE(config_mail_oauth_client_id, '') != '' AND COALESCE(config_mail_oauth_client_secret, '') != '' AND COALESCE(config_mail_oauth_refresh_token, '') != ''
        AND COALESCE(config_mail_graph_scopes, '') NOT REGEXP '(^|[ /])Mail[.](Send|ReadWrite)( |$)'");
}

unset($itflow_465_has);
