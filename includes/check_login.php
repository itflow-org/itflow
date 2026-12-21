<?php

require_once "session_init.php";
require_once "redirect_if_setup_enabled.php";
require_once "auth_check.php";
require_once "inc_set_timezone.php";
// The database's version, read with the time zone - the checks for an update having run (the *Ready() functions) take
// it from here, where load_user_session.php would have them each ask before load_global_settings.php defines it
if (!defined("CURRENT_DATABASE_VERSION") && isset($timezone_row['config_current_database_version'])) {
    define("CURRENT_DATABASE_VERSION", $timezone_row['config_current_database_version']);
}
require_once "load_user_session.php";
require_once "load_company_settings.php";
require_once "load_global_settings.php";
require_once "detect_device_type.php";

// A managed instance its manager has made read-only or suspended, and support sessions from
// the manager (functions/managed.php)
managedRequestGuard('agent');

// The demo - what visitors can't change there (functions/demo.php)
demoModeGuard();

// A page or window of a part of ITFlow that is switched off (functions/settings.php)
moduleRequestGuard();

// 2FA keys saved before they were kept encrypted - encrypted with this agent's vault, once a
// session until none are left (functions/credential.php)
credentialOtpVaultStored();
