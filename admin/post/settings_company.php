<?php

/*
 * Admin > Settings > Company details (admin/settings_company.php): edit_company
 * saves the company - checked first, and sent back with what is wrong beside
 * each field when anything is - with its logos, each new one in uploads/settings
 * and each taken off (its Remove) gone from there; the color, one of
 * settingsThemes(); the language,
 * currency and timezone, each one ITFlow offers; the client record that
 * stands for it; and the white-label key - one that isn't a key is refused,
 * the one in use is kept once it has run out (not in force), and on a managed
 * instance whose manager sets it, it is left as they set it. In the demo it
 * saves the color alone.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

// Your own company's client record, made from Company details when none is picked (ownClientCreate(), functions/client.php)
if (isset($_GET['create_own_client'])) {

    validateCSRFToken();

    $had = ownClientId() && getFieldById('clients', ownClientId(), 'client_id');
    $client_id = ownClientCreate();
    $client_name = (string) getFieldById('clients', $client_id, 'client_name');
    if ($had) {
        flashAlert('<strong>' . escapeHtml($client_name) . '</strong> is your own client record already', 'error');
        redirect('settings_company.php');
    }

    logAudit("Client", "Create", "$session_name made " . escapeSql($client_name) . ", your own company's client record, from Company details", $client_id, $client_id);
    flashAlert('<strong>' . escapeHtml($client_name) . '</strong> is your own client record now - it is in Clients, and the logo at the top of the sidebar opens it');
    redirect('settings_company.php');
}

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

    $logo_columns = ['company_logo', 'company_logo_dark', 'company_logo_square', 'company_logo_square_dark'];
    $columns = array_merge(['company_name', 'company_tax_id', 'company_address', 'company_city', 'company_state', 'company_zip', 'company_country',
        'company_phone_country_code', 'company_phone', 'company_email', 'company_website', 'company_locale', 'company_currency'], $logo_columns);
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
    foreach ($logo_columns as $column) {
        $logo_problem = settingsImageProblem($_FILES[$column] ?? null, ['jpg', 'jpeg', 'png'], [IMAGETYPE_JPEG, IMAGETYPE_PNG], 'PNG or JPG');
        if ($logo_problem !== '') {
            $errors[$column] = $logo_problem;
        }
    }
    if (!isset(settingsThemes()[$theme])) {
        $errors['config_theme'] = 'Pick one of the colors.';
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
    } elseif ($internal_client_id !== 0 && $internal_client_id !== intval($before_settings['config_internal_client_id'])
        && !mysqli_num_rows(mysqli_query($mysqli, "SELECT client_id FROM clients WHERE client_id = $internal_client_id AND client_archived_at IS NULL AND client_lead = 0 LIMIT 1"))) {
        // As the picker offers - one newly picked is a client, not a lead or an archived one
        $errors['config_internal_client_id'] = 'Pick a client - not a lead or an archived one.';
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

    // The logos - a new one in uploads/settings, or one taken off (its Remove), and the one it replaces taken away
    foreach ($logo_columns as $column) {
        $old_logo = (string) ($before[$column] ?? '');
        if (!empty($_FILES[$column]['tmp_name']) && ($_FILES[$column]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $new_logo = checkFileUpload($_FILES[$column], ['jpg', 'jpeg', 'png']);
            if (!$new_logo || !move_uploaded_file($_FILES[$column]['tmp_name'], dirname(__DIR__, 2) . "/uploads/settings/$new_logo")) {
                continue;
            }
            $after[$column] = $new_logo;
        } elseif (($_POST["{$column}_remove"] ?? '') === '1' && $old_logo !== '') {
            $after[$column] = null;
        } else {
            continue;
        }
        if ($old_logo !== '' && basename($old_logo) === $old_logo && is_file(dirname(__DIR__, 2) . "/uploads/settings/$old_logo")) {
            unlink(dirname(__DIR__, 2) . "/uploads/settings/$old_logo");
        }
    }

    // What goes on asset labels - its switches there once the 4.8.7 update has run
    $label_after = [];
    if (assetLabelsReady()) {
        foreach (['config_asset_label_logo', 'config_asset_label_name', 'config_asset_label_phone', 'config_asset_label_email'] as $column) {
            $label_after[$column] = empty($_POST[$column]) ? 0 : 1;
        }
        $before_settings += settingsCurrent(array_keys($label_after));
    }

    $changed = settingsWrite('companies', $before, $after)
        + settingsWrite('settings', $before_settings, ['config_internal_client_id' => $internal_client_id, 'config_theme' => $theme, 'config_timezone' => $timezone] + $whitelabel_after + $label_after);
    $lines = settingsChangeLines($before + $before_settings, $changed);
    // A record newly picked as yours - its tickets are our own work: those not yet invoiced, and its recurring tickets, stop being billable (functions/ticket_internal.php),
    // and its vendors become ours (functions/vendor.php)
    if ($internal_client_id && array_key_exists('config_internal_client_id', $changed)) {
        $unbilled = ticketOwnWorkUnbill($internal_client_id);
        if ($unbilled) {
            $lines[] = "$unbilled " . ($unbilled === 1 ? 'ticket' : 'tickets') . ' on it not billable any more';
        }
        // Its vendors are ours now - one list (functions/vendor.php)
        $moved = vendorsMoveToOurs($internal_client_id, $twice);
        if ($moved) {
            $lines[] = "$moved " . ($moved === 1 ? 'vendor' : 'vendors') . ' on it your own now' . ($twice ? ' - ' . vendorsTwiceText($twice, true) : '');
        }
    }
    settingsSaid('company', $lines);

    redirect();

}
