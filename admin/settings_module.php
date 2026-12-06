<?php

/*
 * Admin > Settings > Modules - the parts of ITFlow in use: IT documentation,
 * ticketing with Dispatch, invoicing with Bookkeeping, Purchasing and Trips,
 * the calendar, the Knowledge Base with its public help center, and the client
 * portal with whether people can sign up themselves (functions/portal_invite.php)
 * - each switched off hiding it (nothing is deleted; moduleOn() in
 * functions/settings.php); and white-labelling the client portal with a key.
 * Saved by edit_module_settings (admin/post/settings_module.php). The help
 * center and signing up had pages of their own until 26.12.
 */

require_once "includes/inc_all_admin.php";

// The white-label key as it stands - good, in its week's grace after it ran out, or not a key
$whitelabel_key = trim((string) $config_whitelabel_key);
$whitelabel = $whitelabel_key !== '' ? validateWhitelabelKey($whitelabel_key) : false;
$whitelabel_expires = $whitelabel ? strtotime((string) $whitelabel['expires']) : 0;

// A managed instance whose manager sets the key - shown, not changed here (functions/managed.php)
$whitelabel_managed = managedLocks()['white_label'];

// Each: whether it's on, its icon, what it holds, and the switch of the module it comes with - shown under that one, faded while it's off
$modules = [
    'config_module_enable_itdoc' => [$config_module_enable_itdoc, 'fa-laptop', 'A client\'s assets, credentials, documents, networks, domains, certificates and the rest of their IT documentation.', ''],
    'config_module_enable_ticketing' => [$config_module_enable_ticketing, 'fa-life-ring', 'Tickets, recurring tickets and projects - and their settings.', ''],
    'config_module_enable_dispatch' => [$config_module_enable_dispatch ?? 1, 'fa-people-arrows', 'The Dispatch board - each technician\'s booked work side by side, and the tickets waiting for a time.', 'config_module_enable_ticketing'],
    'config_module_enable_accounting' => [$config_module_enable_accounting, 'fa-file-invoice-dollar', 'Quotes, invoices, payments, expenses and the money reports - and their settings.', ''],
    'config_module_enable_bookkeeping' => [$config_module_enable_bookkeeping ?? 1, 'fa-piggy-bank', 'Accounts and their balances, transactions and transfers, reconciling statements and importing them. Off, payments and expenses go into and out of your default accounts without asking - for when your books are kept somewhere else.', 'config_module_enable_accounting'],
    'config_module_enable_purchasing' => [$config_module_enable_purchasing ?? 0, 'fa-truck-loading', 'To Order, purchase orders to your vendors, and receiving into stock or client assets.', 'config_module_enable_accounting'],
    'config_module_enable_trips' => [$config_module_enable_trips ?? 1, 'fa-route', 'Trips and mileage - logged, billed to clients and claimed back.', 'config_module_enable_accounting'],
    'config_module_enable_calendar' => [$config_module_enable_calendar ?? 1, 'fa-calendar-alt', 'The calendar, its events and the calendar feeds. Tickets are still booked, and show on Dispatch.', ''],
    'config_module_enable_kb' => [$config_module_enable_kb ?? 1, 'fa-book', 'Knowledge Base articles - how-tos and fixes written once, for every client, with their categories, versions and reviews.', ''],
    'config_client_portal_enable' => [$config_client_portal_enable, 'fa-user-shield', 'Where your clients\' contacts sign in to raise tickets, see their invoices and pay.', ''],
];
// Before database 3.9.4 adds them, only the first four are there to switch - and the Knowledge Base comes with 3.9.5
if (!isset($config_module_enable_calendar)) {
    $modules = array_intersect_key($modules, array_flip(['config_module_enable_itdoc', 'config_module_enable_ticketing', 'config_module_enable_accounting', 'config_client_portal_enable']));
}
if (!isset($config_module_enable_kb)) {
    unset($modules['config_module_enable_kb']);
}

// Under the Knowledge Base - its public help center (functions/kb.php), from database 3.9.6
$module_extras = [];
if (isset($config_kb_public_enable, $modules['config_module_enable_kb'])) {
    $kb_public_count = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM kb_articles WHERE " . kbPublicSql()))[0]);
    $kb_public_link = "https://$config_base_url/guest/kb.php";
    ob_start(); ?>
    <div class="itflow-settings-module-more mt-2" data-settings-depends-on="config_module_enable_kb">
        <?= settingsSwitch('config_kb_public_enable', $config_kb_public_enable, ['label' => 'Public help center',
            'help' => 'The articles set to be read by anyone, on a page of their own with your logo - search and categories included. No sign-in needed: anyone with the link can read them, so keep anything about a client out of them. Off, the page says there is nothing here, and the articles are only in your clients\' portals. '
                . $kb_public_count . ' published article' . ($kb_public_count === 1 ? ' is' : 's are') . ' set for anyone to read.']) ?>
        <div class="input-group input-group-sm mt-2" data-settings-depends-on="config_kb_public_enable">
            <span class="input-group-text"><i class="fas fa-fw fa-globe"></i></span>
            <input type="text" class="form-control" value="<?= escapeHtml($kb_public_link) ?>" readonly aria-label="The public help center's link">
            <button type="button" class="btn btn-outline-secondary clipboardjs" title="Copy the link" data-clipboard-text="<?= escapeHtml($kb_public_link) ?>"><i class="far fa-fw fa-copy"></i></button>
            <a class="btn btn-outline-secondary" href="<?= escapeHtml($kb_public_link) ?>" target="_blank" rel="noopener" title="Open it"><i class="fas fa-fw fa-external-link-alt"></i></a>
        </div>
    </div>
    <?php $module_extras['config_module_enable_kb'] = ob_get_clean();
}

// Under the client portal - whether people can sign up themselves, and the clients that let them (functions/portal_invite.php)
if (portalInvitesReady()) {
    $signup_clients = portalSignupClients();
    ob_start(); ?>
    <div class="itflow-settings-module-more mt-2" data-settings-depends-on="config_client_portal_enable">
        <?= settingsSwitch('config_client_portal_signup', portalSignupOn(), ['id' => 'portalSignup', 'help' => 'People at a client can make their own account from the sign-in page, with an address at one of the client\'s Domains - for the clients you let them, on the client\'s Contacts &gt; Invites. They prove the address with an emailed link, and join as a plain contact who sees the tickets they raise; you and the client\'s primary contact are told. Anyone else can still be invited.']) ?>
        <div class="mt-2 small" data-settings-signup-clients data-settings-depends-on="config_client_portal_signup">
            <?php if (!portalMailReady()) { ?>
                <div class="alert alert-warning py-2 small mb-2"><i class="fas fa-exclamation-triangle me-2"></i>Outgoing mail isn't set up, so nobody can sign up - the link to finish is emailed. Set it up in <a href="settings_mail.php">Mail</a>.</div>
            <?php } ?>
            <?php if ($signup_clients) { ?>
                <div class="fw-semibold mb-1">Clients that let people sign up</div>
                <ul class="list-unstyled mb-0">
                    <?php foreach ($signup_clients as $signup_client_id => $signup_client) { ?>
                        <li class="mb-1">
                            <a href="/agent/contacts.php?client_id=<?= intval($signup_client_id) ?>&role=invites"><?= escapeHtml($signup_client['name']) ?></a>
                            <span class="text-body-secondary">- <?= $signup_client['domains'] ? escapeHtml(implode(', ', $signup_client['domains'])) : 'no domains, so nobody can yet' ?></span>
                        </li>
                    <?php } ?>
                </ul>
            <?php } else { ?>
                <div class="text-body-secondary">No client lets people sign up yet - turn it on for one on its Contacts &gt; Invites.</div>
            <?php } ?>
        </div>
    </div>
    <?php $module_extras['config_client_portal_enable'] = ob_get_clean();
}

echo settingsPageStart('module');

?>

<form action="post.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?= settingsSectionStart('modules', 'Modules', 'Switching one off takes it out of the menus for everyone. Nothing in it is deleted - switched back on, it is all there.') ?>
                <?php foreach ($modules as $name => [$on, $icon, $about, $comes_with]) { ?>
                    <div class="itflow-settings-module d-flex gap-3 align-items-start<?= $comes_with ? ' itflow-settings-module-part' : '' ?>"<?= $comes_with ? ' data-settings-depends-on="' . $comes_with . '"' : '' ?>>
                        <span class="itflow-settings-tile-icon"><i class="fas fa-fw <?= $icon ?>"></i></span>
                        <div class="flex-grow-1 min-w-0">
                            <?= settingsSwitch($name, $on, ['help' => $about . ($comes_with ? ' Comes with ' . ($comes_with === 'config_module_enable_ticketing' ? 'Ticketing' : 'Invoicing and accounting') . ' - off while it is.' : '')]) ?>
                            <?= $module_extras[$name] ?? '' ?>
                        </div>
                    </div>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('whitelabel', 'White-label', 'A key from the ITFlow project takes "Powered by ITFlow" off the sign-in page, the client portal, shared links and client exports.') ?>
                <?php if ($whitelabel && $whitelabel_expires >= time()) { ?>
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
                <?php if ($whitelabel_managed) { ?>
                    <p class="small text-body-secondary mb-0" data-whitelabel-state="managed"><i class="fas fa-fw fa-lock me-1"></i>The key is set by <strong><?= escapeHtml(managedManagerName()) ?></strong>, who manages this ITFlow - it can't be changed here.</p>
                <?php } else { ?>
                    <?= settingsTextarea('config_whitelabel_key', $whitelabel_key, ['rows' => 3, 'placeholder' => 'Paste the key here', 'help' => 'Left empty, "Powered by ITFlow" shows.']) ?>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSaveBar('edit_module_settings') ?>
        </div>
    </div>
</form>

<?php
require_once "../includes/footer.php";
