<?php

/*
 * Admin > Settings > Company details (admin/settings_company.php): edit_company
 * saves the company - checked first, and sent back with what is wrong beside
 * each field when anything is - with a new logo; the color, one of
 * settingsThemes(), and a new browser tab icon, a real .ico; the language,
 * currency and timezone, each one ITFlow offers; the client record that
 * stands for it; and the white-label key - one that isn't a key is refused,
 * the one in use is kept once it has run out (not in force), and on a managed
 * instance whose manager sets it, it is left as they set it. In the demo it
 * saves the color alone. remove_company_logo takes the logo off, and reset_favicon puts ITFlow's own
 * tab icon back.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_company'])) {

    validateCSRFToken();

    // The demo keeps the color alone, so visitors can try each - the rest of the company is locked there
    // (DEMO_MODE_LOCKS, functions/demo.php), and the nightly reset puts the color back
    if (demoModeOn()) {
        $theme = (string) ($_POST['config_theme'] ?? '');
        if (!isset(settingsThemes()[$theme])) {
            settingsRefuse('company', ['config_theme' => 'Pick one of the colors.']);
        }
        $before_theme = settingsCurrent(['config_theme']);
        settingsSaid('company', settingsChangeLines($before_theme, settingsWrite('settings', $before_theme, ['config_theme' => $theme])));
        redirect();
    }

    $columns = ['company_name', 'company_tax_id', 'company_address', 'company_city', 'company_state', 'company_zip', 'company_country',
        'company_phone_country_code', 'company_phone', 'company_email', 'company_website', 'company_logo', 'company_locale', 'company_currency'];
    $before = settingsCurrent($columns, 'companies');
    $before_settings = settingsCurrent(['config_internal_client_id', 'config_theme', 'config_timezone', 'config_whitelabel_enabled', 'config_whitelabel_key']);
    $localization = settingsLocalizationArrays();
    // What was sent, and what is saved for anything that wasn't
    $in = $_POST + array_map(function ($value) { return (string) $value; }, $before + $before_settings);

    $after = [];
    foreach (['company_name', 'company_tax_id', 'company_address', 'company_city', 'company_state', 'company_zip', 'company_country', 'company_email'] as $column) {
        $after[$column] = mb_substr(trim((string) ($_POST[$column] ?? '')), 0, 200);
    }
    $after['company_website'] = mb_substr(settingsWebsite($_POST['company_website'] ?? ''), 0, 200);
    $after['company_phone'] = mb_substr(preg_replace('/[^0-9]/', '', (string) ($_POST['company_phone'] ?? '')), 0, 200);
    $after['company_phone_country_code'] = $after['company_phone'] === '' ? '' : mb_substr(preg_replace('/[^0-9]/', '', (string) ($_POST['company_phone_country_code'] ?? '')), 0, 10);
    $after['company_locale'] = trim((string) $in['company_locale']);
    $after['company_currency'] = strtoupper(trim((string) $in['company_currency']));
    $theme = (string) $in['config_theme'];
    $timezone = trim((string) $in['config_timezone']);

    $errors = [];
    if ($after['company_name'] === '') {
        $errors['company_name'] = 'Your company\'s name - it goes on every invoice and email.';
    }
    if ($after['company_country'] !== '' && !in_array($after['company_country'], $localization['countries'], true)) {
        $errors['company_country'] = 'Pick the country from the list.';
    }
    if ($after['company_email'] !== '' && !filter_var($after['company_email'], FILTER_VALIDATE_EMAIL)) {
        $errors['company_email'] = 'That is not an email address.';
    }
    if ($after['company_website'] !== '' && !preg_match('/^[^\s\/]+\.[^\s\/]+(\/\S*)?$/', $after['company_website'])) {
        $errors['company_website'] = 'A website looks like company.com.';
    }
    $logo_problem = settingsImageProblem($_FILES['company_logo'] ?? null, ['jpg', 'jpeg', 'png'], [IMAGETYPE_JPEG, IMAGETYPE_PNG], 'PNG or JPG');
    if ($logo_problem !== '') {
        $errors['company_logo'] = $logo_problem;
    }
    if (!isset(settingsThemes()[$theme])) {
        $errors['config_theme'] = 'Pick one of the colors.';
    }
    $favicon_problem = settingsImageProblem($_FILES['favicon'] ?? null, ['ico'], ['ico'], '.ico', 1048576);
    if ($favicon_problem !== '') {
        $errors['favicon'] = $favicon_problem;
    }
    if (!isset($localization['locales'][$after['company_locale']])) {
        $errors['company_locale'] = 'Pick the language from the list.';
    }
    if (!isset($localization['currencies'][$after['company_currency']])) {
        $errors['company_currency'] = 'Pick the currency from the list.';
    }
    if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
        $errors['config_timezone'] = 'Pick the timezone from the list.';
    }

    // The client record standing in for this company. Verified against the clients table
    // rather than trusted from the POST, so a stale or hand-made value cannot leave the
    // sidebar pointing at a client that no longer exists. 0 clears the designation.
    $internal_client_id = intval($_POST['config_internal_client_id'] ?? 0);
    if ($internal_client_id !== 0 && !mysqli_num_rows(mysqli_query($mysqli, "SELECT client_id FROM clients WHERE client_id = $internal_client_id LIMIT 1"))) {
        $errors['config_internal_client_id'] = 'That client isn\'t there any more - pick another.';
    }

    // The white-label key (Branding) - a managed instance's is its manager's (functions/managed.php)
    $whitelabel_after = [];
    $whitelabel_key = trim((string) ($_POST['config_whitelabel_key'] ?? ''));
    if (managedLocks()['white_label'] || !array_key_exists('config_whitelabel_key', $_POST)) {
        // Not this page's to change, or not sent
    } elseif ($whitelabel_key === '') {
        $whitelabel_after = ['config_whitelabel_key' => '', 'config_whitelabel_enabled' => 0];
    } elseif (validateWhitelabelKey($whitelabel_key)) {
        $whitelabel_after = ['config_whitelabel_key' => $whitelabel_key, 'config_whitelabel_enabled' => 1];
    } elseif ($whitelabel_key === (string) $before_settings['config_whitelabel_key']) {
        // The one already in use, run out - kept, not in force
        $whitelabel_after = ['config_whitelabel_enabled' => 0];
    } else {
        $errors['config_whitelabel_key'] = 'That isn\'t a white-label key, or it has run out.';
    }

    if ($errors) {
        settingsRefuse('company', $errors);
    }

    // A new logo - in uploads/settings, the one it replaces taken away
    if (!empty($_FILES['company_logo']['tmp_name']) && ($_FILES['company_logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $new_logo = checkFileUpload($_FILES['company_logo'], ['jpg', 'jpeg', 'png']);
        if ($new_logo && move_uploaded_file($_FILES['company_logo']['tmp_name'], dirname(__DIR__, 2) . "/uploads/settings/$new_logo")) {
            $old_logo = (string) ($before['company_logo'] ?? '');
            if ($old_logo !== '' && basename($old_logo) === $old_logo && is_file(dirname(__DIR__, 2) . "/uploads/settings/$old_logo")) {
                unlink(dirname(__DIR__, 2) . "/uploads/settings/$old_logo");
            }
            $after['company_logo'] = $new_logo;
        }
    }

    // A new tab icon - always uploads/favicon.ico, which every page header looks for
    $also = [];
    if (!empty($_FILES['favicon']['tmp_name']) && ($_FILES['favicon']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($_FILES['favicon']['tmp_name'])) {
        if (move_uploaded_file($_FILES['favicon']['tmp_name'], dirname(__DIR__, 2) . '/uploads/favicon.ico')) {
            $also[] = 'Browser tab icon changed';
        }
    }

    $changed = settingsWrite('companies', $before, $after)
        + settingsWrite('settings', $before_settings, ['config_internal_client_id' => $internal_client_id, 'config_theme' => $theme, 'config_timezone' => $timezone] + $whitelabel_after);
    settingsSaid('company', array_merge(settingsChangeLines($before + $before_settings, $changed), $also));

    redirect();

}

if (isset($_GET['remove_company_logo'])) {

    validateCSRFToken();

    $logo = (string) (settingsCurrent(['company_logo'], 'companies')['company_logo'] ?? '');
    if ($logo !== '' && basename($logo) === $logo && is_file(dirname(__DIR__, 2) . "/uploads/settings/$logo")) {
        unlink(dirname(__DIR__, 2) . "/uploads/settings/$logo");
    }

    mysqli_query($mysqli, "UPDATE companies SET company_logo = NULL WHERE company_id = 1");

    logAudit("Settings", "Edit", "$session_name took the company logo off");

    flashAlert("The logo is taken off", 'error');

    redirect();

}

if (isset($_GET['reset_favicon'])) {

    validateCSRFToken();

    if (is_file(dirname(__DIR__, 2) . '/uploads/favicon.ico')) {
        unlink(dirname(__DIR__, 2) . '/uploads/favicon.ico');
    }

    logAudit("Settings", "Edit", "$session_name put the ITFlow browser tab icon back");

    flashAlert("The browser tab icon is ITFlow's own again");

    redirect();

}
