<?php

/*
 * Admin > Settings > Company details - your company as it shows on invoices,
 * quotes and emails: its name and tax ID, address, phone (with its country
 * code, following the country picked), email, website and logos - wide and
 * square, each with a version for a dark background (companyLogoField(),
 * functions/picture.php) - ITFlow's own inside ITFlow until there are yours, the
 * wide one in the sidebar and the square one the browser tab's icon (faviconHtml());
 * its color (settingsThemes(), each a .theme-<name> block in css/itflow_custom.css,
 * shown across the page as it is picked - js/settings.js);
 * the language dates and numbers are written in, the currency you bill in and
 * the timezone ITFlow keeps time in, with money and the time now as they will
 * look; and the client record that stands for it. Saved by edit_company - a
 * logo taken off with it, from its Picture window (admin/post/settings_company.php).
 * The client record's locations are your other offices (functions/offices.php) -
 * an Offices tab of their own until 26.12.14. Theme and Localization were pages of their own until 26.12. Branding
 * has the white-label key (validateWhitelabelKey()), on Modules until 26.12.7, and what goes on asset
 * labels beside the asset (functions/asset_label.php).
 *
 * Its sections are on tabs - Company (name, address, contact), Branding
 * and Localization - all one form with one Save. The tab open is ?tab=, kept in
 * the address as they're clicked so a save comes back to it (js/settings.js),
 * and a field missing on a tab that isn't open opens it (js/app.js).
 */

require_once "includes/inc_all_admin.php";

$company = settingsCurrent(['company_name', 'company_tax_id', 'company_address', 'company_city', 'company_state', 'company_zip', 'company_country',
    'company_phone_country_code', 'company_phone', 'company_email', 'company_website', 'company_locale', 'company_currency'], 'companies');
$localization = settingsLocalizationArrays();

// Language, currency and timezone - each one ITFlow offers
$locales = ['' => '- Language -'] + $localization['locales'];
$currencies = ['' => '- Currency -'];
foreach ($localization['currencies'] as $code => $name) {
    $currencies[$code] = "$code - $name";
}
$timezones = ['' => '- Timezone -'];
foreach (DateTimeZone::listIdentifiers() as $timezone) {
    $timezones[$timezone] = $timezone;
}

// The color
$themes = settingsThemes();
$picked_theme = (string) settingsValue('config_theme', $config_theme);

$countries = ['' => '- Country -'];
foreach ($localization['countries'] as $country_name) {
    $countries[$country_name] = [$country_name, ' data-iso2="' . escapeHtml($localization['country_iso2'][$country_name] ?? '') . '"'];
}

// With none picked, a note under it - pick one, or Create One named after the company (ownClientCreate(),
// functions/client.php), and a client of the company's name already there, which may be it
$own_client_missing = !intval($config_internal_client_id) || !getFieldById('clients', intval($config_internal_client_id), 'client_id');
$own_client_named = $own_client_missing ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL
    AND client_name = '" . escapeSql((string) $company['company_name']) . "' ORDER BY client_id LIMIT 1")) : null;
// One picked but archived - archiving it is refused now, but it may have been archived before - with Restore
$own_client_archived = !$own_client_missing && getFieldById('clients', intval($config_internal_client_id), 'client_archived_at');

// Picking a record as your own changes what picking another won't change back - its tickets not invoiced yet and its
// recurring tickets stop being billable, and its vendors become ours (admin/post/settings_company.php) - while its
// recurring invoices and contracts go on. Each record that has any says so, for Save to ask first (js/settings.js)
$own_pick = [];
foreach ([
    'tickets' => "SELECT ticket_client_id, COUNT(*) FROM tickets WHERE ticket_client_id > 0 AND ticket_billable = 1 AND ticket_invoice_id = 0 GROUP BY ticket_client_id",
    'recurring' => "SELECT recurring_ticket_client_id, COUNT(*) FROM recurring_tickets WHERE recurring_ticket_client_id > 0 AND recurring_ticket_billable = 1 GROUP BY recurring_ticket_client_id",
    'vendors' => "SELECT vendor_client_id, COUNT(*) FROM vendors WHERE vendor_client_id > 0 GROUP BY vendor_client_id",
    'invoices' => "SELECT recurring_invoice_client_id, COUNT(*) FROM recurring_invoices WHERE recurring_invoice_status = 1 AND recurring_invoice_archived_at IS NULL GROUP BY recurring_invoice_client_id",
    'contracts' => "SELECT contract_client_id, COUNT(*) FROM contracts WHERE contract_status = 'Active' AND contract_archived_at IS NULL GROUP BY contract_client_id",
] as $kind => $query) {
    $sql_own_pick = mysqli_query($mysqli, $query);
    while ($row = mysqli_fetch_row($sql_own_pick)) {
        $own_pick[intval($row[0])][$kind] = intval($row[1]);
    }
}
$own_pick_text = function ($name, array $counts) {
    $count = function ($kind, $word) use ($counts) {
        $n = intval($counts[$kind] ?? 0);
        return $n ? "$n $word" . ($n === 1 ? '' : 's') : '';
    };
    $tickets = $count('tickets', 'ticket');
    $recurring = $count('recurring', 'recurring ticket');
    $vendors = $count('vendors', 'vendor');
    $running = array_filter([$count('invoices', 'recurring invoice'), $count('contracts', 'active contract')]);
    $does = array_filter([
        $tickets !== '' || $recurring !== '' ? 'turns Billable off on ' . implode(' and ', array_filter([$tickets !== '' ? "its $tickets not invoiced yet" : '', $recurring !== '' ? "its $recurring" : ''])) : '',
        $vendors !== '' ? "moves its $vendors to yours" : '',
    ]);
    $text = $does ? "Picking $name " . implode(', and ', $does) . ". Picking another record later won't undo this." : '';
    if ($running) {
        $sentence = 'its ' . implode(' and its ', $running) . (count($running) === 1 && intval($counts['invoices'] ?? 0) + intval($counts['contracts'] ?? 0) === 1 ? ' keeps' : ' keep') . " running, though your own client record isn't billed.";
        $text .= $text !== '' ? ' ' . ucfirst($sentence) : "Picking $name: $sentence";
    }
    return $text;
};

$internal_clients = [0 => 'None'];
$sql_internal_clients = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients WHERE client_archived_at IS NULL OR client_id = " . intval($config_internal_client_id) . " ORDER BY client_name ASC");
while ($row = mysqli_fetch_assoc($sql_internal_clients)) {
    $pick_id = intval($row['client_id']);
    $said = $pick_id !== intval($config_internal_client_id) && isset($own_pick[$pick_id]) ? $own_pick_text(html_entity_decode((string) $row['client_name'], ENT_QUOTES, 'UTF-8'), $own_pick[$pick_id]) : '';
    $internal_clients[$pick_id] = [$row['client_name'], selectOptionClient($row['client_id'], $row['client_name'], $row['client_abbreviation'] ?? '')
        . ($said !== '' ? ' data-settings-confirm-text="' . escapeHtml($said) . '"' : '')];
}

// The white-label key as it stands - good, in its week's grace after it ran out, or not a key
$whitelabel_key = trim((string) $config_whitelabel_key);
$whitelabel = $whitelabel_key !== '' ? validateWhitelabelKey($whitelabel_key) : false;
$whitelabel_expires = $whitelabel ? strtotime((string) $whitelabel['expires']) : 0;

// A managed instance whose manager sets the key, or is white-labelled itself and so makes this one so - shown, not changed here (functions/managed.php)
$whitelabel_managed = managedLocks()['white_label'];
$whitelabel_passed = managedState()['white_label_passed'];

$logos = companyLogos();

// What goes on asset labels beside the asset (functions/asset_label.php) - once the 4.8.7 update has run
$asset_labels = assetLabelsReady() ? settingsCurrent(['config_asset_label_logo', 'config_asset_label_name', 'config_asset_label_phone', 'config_asset_label_email']) : [];
$label_company = billingCompany();
$label_email = assetLabelSupportEmail();

// Its tabs - the one asked for, else the first
$company_tabs = [
    'company' => ['Company', 'fa-building'],
    'branding' => ['Branding', 'fa-palette'],
    'localization' => ['Localization', 'fa-language'],
];
$company_tab = isset($company_tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'company';
$company_pane = function ($key) use ($company_tab) {
    return '<div class="tab-pane fade' . ($company_tab === $key ? ' show active' : '') . '" id="company-tab-' . $key . '" role="tabpanel" aria-labelledby="company-tab-' . $key . '-link">';
};

// The phone, as it is shown - its number formatted for its country, its code apart
$phone_code = (string) settingsValue('company_phone_country_code', $company['company_phone_country_code']);
$phone = (string) settingsValue('company_phone', formatPhoneNumber((string) $company['company_phone'], $phone_code, false));

echo settingsPageStart('company');

?>

<form action="post.php" method="post" enctype="multipart/form-data" autocomplete="off" data-settings-form data-settings-theme-form data-settings-sample-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?php // Room above them, as Mail's have - the card itself has none, its sections bring their own ?>
            <ul class="nav nav-tabs pt-3 itflow-tabs-foldable" role="tablist">
                <?php foreach ($company_tabs as $tab_key => [$tab_label, $tab_icon]) { ?>
                    <li class="nav-item" role="presentation">
                        <button type="button" class="nav-link<?= $tab_key === $company_tab ? ' active' : '' ?>" id="company-tab-<?= $tab_key ?>-link" data-bs-toggle="tab" data-bs-target="#company-tab-<?= $tab_key ?>" data-settings-tab="<?= $tab_key ?>" role="tab" aria-controls="company-tab-<?= $tab_key ?>" aria-selected="<?= $tab_key === $company_tab ? 'true' : 'false' ?>"><i class="fas fa-fw <?= $tab_icon ?> me-1"></i><?= $tab_label ?></button>
                    </li>
                <?php } ?>
            </ul>

            <div class="tab-content">

                <?= $company_pane('company') ?>
                    <?= settingsSectionStart('company', 'Your company', 'As it is named on invoices, quotes and the emails ITFlow sends - and the client record that stands for it, if you keep one.') ?>
                        <?= settingsInput('company_name', $company['company_name'], ['icon' => 'fa-building', 'required' => true, 'maxlength' => 200, 'placeholder' => 'Company name', 'autocomplete' => 'organization']) ?>
                        <?= settingsInput('company_tax_id', $company['company_tax_id'], ['icon' => 'fa-balance-scale', 'maxlength' => 200, 'placeholder' => 'Tax ID',
                            'help' => 'Under your address on invoices, quotes and statements. Empty, there is none.']) ?>
                        <?= settingsSelect('config_internal_client_id', intval($config_internal_client_id), $internal_clients, ['icon' => 'fa-house-user', 'search' => true, 'label' => 'Your own client record',
                            'data' => ['settings-confirm' => 'Make it your own client record?', 'settings-confirm-button' => 'Pick It', 'settings-saved' => intval($config_internal_client_id)],
                            'help' => 'If you keep a client record for your own company - for internal tickets, documentation, assets and credentials - pick it. It isn\'t billed, its vendors are your own, and its tickets are your own work, never billable - picking it makes any not yet invoiced not billable. Your logo at the top of the sidebar then links straight to it, and its locations are your other offices - where agents work from (Users), trips start and orders ship to.']) ?>
                        <?php if ($own_client_missing) { ?>
                            <div class="itflow-settings-note mt-2" data-own-client-prompt>
                                <i class="fas fa-fw fa-house-user me-1 text-body-secondary"></i>None picked yet.
                                <?php if ($own_client_named) { ?>
                                    <strong><?= escapeHtml($own_client_named['client_name']) ?></strong>, in your clients, may be it - pick it above and save.
                                <?php } else { ?>
                                    If you keep a client record for your own company, pick it above and save.
                                <?php } ?>
                                Or make one named after your company:
                                <a class="btn btn-sm btn-outline-primary ms-1" href="post.php?create_own_client&csrf_token=<?= $_SESSION['csrf_token'] ?>" data-own-client-create><i class="fas fa-plus me-1"></i>Create One</a>
                            </div>
                        <?php } elseif ($own_client_archived) { ?>
                            <div class="itflow-settings-note mt-2" data-own-client-archived>
                                <i class="fas fa-fw fa-archive me-1 text-warning-emphasis"></i><strong><?= escapeHtml((string) getFieldById('clients', intval($config_internal_client_id), 'client_name')) ?></strong> is archived, but it's still your own client record - your offices, your agents' contacts and your own work are on it.
                                Restore it, or pick another above and save.
                                <a class="btn btn-sm btn-outline-primary ms-1" href="/agent/post.php?restore_client=<?= intval($config_internal_client_id) ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" data-own-client-restore><i class="fas fa-redo me-1"></i>Restore</a>
                            </div>
                        <?php } ?>
                    <?= settingsSectionEnd() ?>

                    <?= settingsSectionStart('address', 'Address', 'Where your company is - on invoices, and the country phone numbers start from.') ?>
                        <?= settingsInput('company_address', $company['company_address'], ['icon' => 'fa-map-marker-alt', 'maxlength' => 200, 'placeholder' => 'Street address', 'autocomplete' => 'street-address']) ?>
                        <div class="row g-3 mt-0">
                            <div class="col-md-5"><?= settingsInput('company_city', $company['company_city'], ['icon' => 'fa-city', 'maxlength' => 200, 'placeholder' => 'City', 'autocomplete' => 'address-level2']) ?></div>
                            <div class="col-md-4"><?= settingsInput('company_state', $company['company_state'], ['icon' => 'fa-flag', 'maxlength' => 200, 'placeholder' => 'State or province', 'autocomplete' => 'address-level1']) ?></div>
                            <div class="col-md-3"><?= settingsInput('company_zip', $company['company_zip'], ['icon' => 'fa-mail-bulk', 'maxlength' => 200, 'placeholder' => 'Postal code', 'autocomplete' => 'postal-code']) ?></div>
                        </div>
                        <div class="mt-3">
                            <?= settingsSelect('company_country', (string) $company['company_country'], $countries, ['icon' => 'fa-globe-americas', 'search' => true]) ?>
                        </div>
                    <?= settingsSectionEnd() ?>

                    <?= settingsSectionStart('contact', 'Contact', 'How clients reach you - on invoices and quotes, and in the client portal.') ?>
                        <?php
                        $phone_control = '<div class="input-group">'
                            . '<span class="input-group-text"><i class="fas fa-fw fa-phone"></i></span>'
                            . '<input type="hidden" name="company_phone_country_code" value="' . escapeHtml($phone_code) . '">'
                            . '<input type="tel" class="form-control" id="settings_company_phone" name="company_phone" value="' . escapeHtml($phone) . '" placeholder="Phone number" maxlength="200" autocomplete="tel-national" data-itflow-phone="company_phone_country_code" data-itflow-phone-country-select="company_country">'
                            . '</div>';
                        echo settingsField('company_phone', 'Phone', $phone_control, 'Its country code follows the country above until you pick another.');
                        ?>
                        <?= settingsInput('company_email', $company['company_email'], ['icon' => 'fa-envelope', 'type' => 'email', 'maxlength' => 200, 'placeholder' => 'info@company.com', 'autocomplete' => 'email']) ?>
                        <?= settingsInput('company_website', $company['company_website'], ['icon' => 'fa-globe', 'maxlength' => 200, 'placeholder' => 'company.com', 'autocomplete' => 'url',
                            'help' => 'Kept without its https://.']) ?>
                    <?= settingsSectionEnd() ?>
                </div>

                <?= $company_pane('branding') ?>
                    <?= settingsSectionStart('branding', 'Logo and branding', 'Your logos - the wide one on invoices, quotes and statements, emails, the sign-in page, the sidebar and the client portal, the square one on browser tabs, and a version of each for a dark background - ITFlow\'s inside ITFlow until you add yours; the color of the top bar, links, buttons and highlights, for everyone - pick one to see it here, Save keeps it; and white-labelling: "Powered by ITFlow" taken off with a key.') ?>
                        <?php // Each picked and cropped to its shape in the Picture window (js/picture_field.js) - Remove there takes it off when the page is saved ?>
                        <div class="row g-3 mb-2">
                            <div class="col-md-6">
                                <?= settingsField('company_logo', 'Wide logo', '<div>' . companyLogoField('company_logo', $logos['wide'], 'wide') . '</div>',
                                    'Invoices, quotes and statements, emails, the sign-in page, the sidebar and the client portal. Until you add yours, ITFlow\'s is on the sign-in page and in the sidebar, and what clients get has none.') ?>
                            </div>
                            <div class="col-md-6">
                                <?= settingsField('company_logo_dark', 'Wide logo for dark backgrounds', '<div>' . companyLogoField('company_logo_dark', $logos['wide_dark'], 'wide', true) . '</div>',
                                    'The sidebar, and the portal, help center and invoices in dark mode. Without one, the wide logo shows there on a white tile.') ?>
                            </div>
                        </div>
                        <div class="row g-3 mb-2">
                            <div class="col-md-6">
                                <?= settingsField('company_logo_square', 'Square logo', '<div>' . companyLogoField('company_logo_square', $logos['square'], 'square') . '</div>',
                                    'Browser tabs and bookmarks. Without one, ITFlow\'s paper plane is there.') ?>
                            </div>
                            <div class="col-md-6">
                                <?= settingsField('company_logo_square_dark', 'Square logo for dark backgrounds', '<div>' . companyLogoField('company_logo_square_dark', $logos['square_dark'], 'square', true) . '</div>',
                                    'Browser tabs when the browser is set to dark, in place of the one on the left.') ?>
                            </div>
                        </div>
                        <div class="form-text mb-4">Click one to add or change it - a PNG or JPG, cropped to its shape. A PNG keeps a see-through background. <strong>Back to ITFlow's Logo</strong>, in its window, puts ITFlow's back.</div>
                        <?php ob_start(); ?>
                        <div class="row row-cols-2 row-cols-sm-3 row-cols-xl-4 g-2" role="radiogroup" aria-label="Theme color">
                            <?php foreach ($themes as $theme => $theme_name) { ?>
                                <div class="col">
                                    <input type="radio" class="btn-check" id="theme-<?= $theme ?>" name="config_theme" value="<?= $theme ?>" data-settings-theme <?= $picked_theme === $theme ? 'checked' : '' ?>>
                                    <label class="itflow-theme-swatch" for="theme-<?= $theme ?>">
                                        <?php /* A miniature of the app, after AdminLTE 4's theme generator. The wrapper carries
                                                 .theme-<name>, so everything inside paints from that theme's --itflow-accent and
                                                 the preview can never drift out of step with the stylesheet. Decorative - the
                                                 name below is what the label actually announces. */ ?>
                                        <span class="itflow-theme-preview theme-<?= $theme ?>" aria-hidden="true">
                                            <span class="itflow-theme-preview-sidebar">
                                                <span class="itflow-theme-preview-brand"></span>
                                                <span class="itflow-theme-preview-item itflow-theme-preview-active"></span>
                                                <span class="itflow-theme-preview-item"></span>
                                                <span class="itflow-theme-preview-item"></span>
                                            </span>
                                            <span class="itflow-theme-preview-main">
                                                <span class="itflow-theme-preview-header">
                                                    <span class="itflow-theme-preview-item"></span>
                                                    <span class="itflow-theme-preview-avatar"></span>
                                                </span>
                                                <span class="itflow-theme-preview-body">
                                                    <span class="itflow-theme-preview-box"></span>
                                                    <span class="itflow-theme-preview-box itflow-theme-preview-box-muted"></span>
                                                    <span class="itflow-theme-preview-card"></span>
                                                </span>
                                            </span>
                                        </span>
                                        <span class="itflow-theme-name"><?= escapeHtml($theme_name) ?></span>
                                    </label>
                                </div>
                            <?php } ?>
                        </div>
                        <?= settingsField('config_theme', 'Color', ob_get_clean()) ?>

                        <div class="mt-4" id="whitelabel">
                            <?php if ($whitelabel_passed) { ?>
                                <div class="alert alert-success d-flex gap-2 py-2" data-whitelabel-state="passed">
                                    <i class="fas fa-check-circle mt-1"></i>
                                    <div><strong>White-labeled by <?= escapeHtml(managedManagerName()) ?></strong>, who manages this ITFlow - there's no key to put in here.</div>
                                </div>
                            <?php } elseif ($whitelabel && $whitelabel_expires >= time()) { ?>
                                <div class="alert alert-success d-flex gap-2 py-2" data-whitelabel-state="active">
                                    <i class="fas fa-check-circle mt-1"></i>
                                    <div>
                                        <strong>White-labeled - thank you for supporting ITFlow.</strong>
                                        <div class="small"><?= escapeHtml((string) ($whitelabel['description'] ?? '')) ?> · <?= escapeHtml((string) ($whitelabel['organisation'] ?? '')) ?> · until <?= escapeHtml(date('M j, Y', $whitelabel_expires)) ?></div>
                                    </div>
                                </div>
                            <?php } elseif ($whitelabel) { ?>
                                <div class="alert alert-warning d-flex gap-2 py-2" data-whitelabel-state="grace">
                                    <i class="fas fa-exclamation-triangle mt-1"></i>
                                    <div><strong>The key ran out on <?= escapeHtml(date('M j, Y', $whitelabel_expires)) ?>.</strong> White-labelling stops a week after - put a new key in to keep it.</div>
                                </div>
                            <?php } elseif ($whitelabel_key !== '') { ?>
                                <div class="alert alert-secondary d-flex gap-2 py-2" data-whitelabel-state="expired">
                                    <i class="fas fa-info-circle mt-1"></i>
                                    <div>The key below has run out, so "Powered by ITFlow" is back.</div>
                                </div>
                            <?php } ?>
                            <?php if ($whitelabel_managed && !$whitelabel_passed) { ?>
                                <p class="small text-body-secondary mb-0" data-whitelabel-state="managed"><i class="fas fa-fw fa-lock me-1"></i>The white-label key is set by <strong><?= escapeHtml(managedManagerName()) ?></strong>, who manages this ITFlow - it can't be changed here.</p>
                            <?php } elseif (!$whitelabel_managed) { ?>
                                <?= settingsTextarea('config_whitelabel_key', $whitelabel_key, ['rows' => 3, 'placeholder' => 'Paste the key here', 'label' => 'White-label key', 'help' => 'A key from the ITFlow project takes "Powered by ITFlow" off the sign-in page, the client portal, shared links and client exports. Left empty, it shows.']) ?>
                            <?php } ?>
                        </div>
                    <?= settingsSectionEnd() ?>

                    <?php if ($asset_labels) { ?>
                        <?= settingsSectionStart('asset_labels', 'Asset labels', 'What goes on every asset label beside the asset\'s name, serial number and QR code or barcode - printed from Print Label on an asset, or Bulk Action > Print Labels on the assets list.') ?>
                            <div class="row g-3">
                                <div class="col-md-6"><?= settingsSwitch('config_asset_label_logo', $asset_labels['config_asset_label_logo'],
                                    ['help' => $label_company['logo_path'] !== '' ? 'Your wide logo, as on invoices.' : 'There\'s none to print until you add your wide logo above.']) ?></div>
                                <div class="col-md-6"><?= settingsSwitch('config_asset_label_name', $asset_labels['config_asset_label_name'],
                                    ['help' => 'Prints ' . escapeHtml($label_company['company_name']) . '. Your logo may say it already.']) ?></div>
                                <div class="col-md-6"><?= settingsSwitch('config_asset_label_phone', $asset_labels['config_asset_label_phone'],
                                    ['help' => $label_company['phone_display'] !== '' ? 'Prints ' . escapeHtml($label_company['phone_display']) . ', your phone on the Company tab.' : 'There\'s no phone on the Company tab to print.']) ?></div>
                                <div class="col-md-6"><?= settingsSwitch('config_asset_label_email', $asset_labels['config_asset_label_email'],
                                    ['help' => $label_email === '' ? 'There\'s no email on the Company tab to print.'
                                        : 'Prints ' . escapeHtml($label_email) . ($label_email !== trim((string) $label_company['company_email']) ? ', the address tickets come in on.' : ', your email on the Company tab - or, once tickets come in by email, the address they come in on.')]) ?></div>
                            </div>
                        <?= settingsSectionEnd() ?>
                    <?php } ?>
                </div>

                <?= $company_pane('localization') ?>
                    <?= settingsSectionStart('language', 'Language, currency and timezone', 'How numbers, money and dates are written - on screen, on invoices and in emails - the currency new clients, invoices and quotes start in, and the clock ITFlow keeps: when tickets are due, when cron runs the nightly jobs, and the times on everything.') ?>
                        <div class="row g-3">
                            <div class="col-md-6"><?= settingsSelect('company_locale', (string) $company['company_locale'], $locales, ['icon' => 'fa-language', 'required' => true, 'search' => true,
                                'help' => 'Weeks start on ' . ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][calendarFirstDay()] . ' in this language - on the calendar, Dispatch and project timelines.']) ?></div>
                            <div class="col-md-6"><?= settingsSelect('company_currency', (string) $company['company_currency'], $currencies, ['icon' => 'fa-money-bill', 'required' => true, 'search' => true,
                                'help' => 'What is already entered keeps the currency it was entered in - nothing is converted.']) ?></div>
                        </div>
                        <div class="mt-3">
                            <?= settingsSelect('config_timezone', (string) $config_timezone, $timezones, ['icon' => 'fa-business-time', 'required' => true, 'search' => true]) ?>
                        </div>
                        <div class="itflow-settings-sample mt-3" data-settings-sample>
                            <span class="text-body-secondary">Looks like</span>
                            <span data-settings-sample-money><?= escapeHtml(numfmt_format_currency(numfmt_create((string) $company['company_locale'] ?: 'en_US', NumberFormatter::CURRENCY), 1234.56, (string) $company['company_currency'] ?: 'USD')) ?></span>
                            <span data-settings-sample-date><?= escapeHtml(date('l, F j, Y g:i A')) ?></span>
                        </div>
                    <?= settingsSectionEnd() ?>
                </div>

            </div>

            <?= settingsSaveBar('edit_company') ?>
        </div>
    </div>
</form>

<?php
require_once "../includes/footer.php";
