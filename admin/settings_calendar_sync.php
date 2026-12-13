<?php

/*
 * Admin > Integrations > Calendar Sync - the kinds of calendar agents can connect under Account >
 * Calendar, kept in step with their bookings and calendar entries (functions/calendar_sync.php):
 * Microsoft 365's app, and CalDAV - on or off, and the server agents connect to. Below, the agents
 * who have connected theirs, how each is doing, Sync now and Disconnect. Saved by
 * edit_calendar_sync_settings; the rest are admin/post/settings_calendar_sync.php.
 */

require_once "includes/inc_all_admin.php";

if (!calendarSyncReady()) { ?>
    <div class="alert alert-warning"><i class="fas fa-fw fa-exclamation-triangle me-2"></i>Calendar sync arrives with a database update - run it in <a href="update.php">Maintenance &gt; Update</a> first.</div>
    <?php
    require_once "../includes/footer.php";
    exit;
}

$calendar_sync = settingsCurrent(['config_calendar_sync_microsoft_tenant', 'config_calendar_sync_microsoft_client_id', 'config_calendar_sync_microsoft_client_secret',
    'config_calendar_sync_caldav', 'config_calendar_sync_caldav_url']);
$ready = calendarSyncKindsReady();
$kinds = calendarSyncKinds();
$csrf = $_SESSION['csrf_token'];

$connections = [];
$sql = mysqli_query($mysqli, "SELECT calendar_connections.*, user_name, user_archived_at FROM calendar_connections
    JOIN users ON user_id = calendar_connection_user_id ORDER BY user_archived_at IS NOT NULL, user_name");
while ($row = mysqli_fetch_assoc($sql)) {
    $connections[] = $row;
}

echo settingsPageStart('calendar_sync');

?>

<form action="post.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?= settingsSectionStart('how', 'How it works', 'Each agent connects their own calendar, under Account &gt; Calendar - signing in themselves, so ITFlow reaches their calendar and no one else\'s.') ?>
                <div class="small">
                    <p class="mb-2"><strong>Into their calendar</strong> - the work booked for them on tickets, leading or helping, and the calendar entries they are on, within a minute of a change. ITFlow wins: an event changed or deleted there is put back.</p>
                    <p class="mb-2"><strong>Out of it</strong> - their own appointments, as busy times on the calendar and Dispatch, and among the clashes when work is booked over one. Others see Busy, not what they are.</p>
                    <p class="mb-0 text-body-secondary">With their calendar connected, an agent's booking emails come without the calendar file - the event is there already.</p>
                </div>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('microsoft', 'Microsoft 365', (isset($ready['microsoft']) ? '<span class="badge rounded-pill text-bg-success me-1">On</span> ' : '<span class="badge rounded-pill bg-body-tertiary text-body border me-1">Not set up</span> ')
                . 'Outlook calendars of your Microsoft 365 work accounts. In the Microsoft Entra admin center, under App registrations, make a New registration with a Web redirect address of the one here - or use the one mail or sign-in uses, adding it. Under API permissions, add Microsoft Graph\'s delegated User.Read and Calendars.ReadWrite, and grant admin consent; under Certificates &amp; secrets, make a client secret.') ?>
                <div class="mb-3">
                    <label class="form-label" for="calendarSyncReturn">Redirect address</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-link"></i></span>
                        <input type="text" class="form-control font-monospace" id="calendarSyncReturn" value="<?= escapeHtml(calendarSyncReturnUrl()) ?>" readonly data-settings-untracked>
                        <button type="button" class="btn btn-outline-secondary clipboardjs" data-clipboard-target="#calendarSyncReturn" title="Copy URL"><i class="far fa-fw fa-copy"></i></button>
                    </div>
                </div>
                <div class="row g-3">
                    <div class="col-lg-6">
                        <?= settingsInput('config_calendar_sync_microsoft_tenant', $calendar_sync['config_calendar_sync_microsoft_tenant'], ['icon' => 'fa-building', 'label' => 'Directory (tenant) ID', 'maxlength' => 100,
                            'placeholder' => 'organizations', 'help' => 'Empty lets an account of any organization sign in.']) ?>
                    </div>
                    <div class="col-lg-6">
                        <?= settingsInput('config_calendar_sync_microsoft_client_id', $calendar_sync['config_calendar_sync_microsoft_client_id'], ['icon' => 'fa-id-badge', 'label' => 'Application (client) ID', 'maxlength' => 200,
                            'help' => 'Empty switches Microsoft 365 off, and forgets its secret.']) ?>
                    </div>
                    <div class="col-lg-6">
                        <?= settingsInput('config_calendar_sync_microsoft_client_secret', '', ['icon' => 'fa-key', 'type' => 'password', 'label' => 'Client secret', 'maxlength' => 500,
                            'autocomplete' => 'new-password', 'placeholder' => trim((string) $calendar_sync['config_calendar_sync_microsoft_client_secret']) !== '' ? 'Saved - type a new one to replace it' : 'The secret\'s value',
                            'help' => 'Its Value, not its Secret ID. When it expires, agents\' calendars stop syncing until a new one is saved here.']) ?>
                    </div>
                </div>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('caldav', 'CalDAV', (isset($ready['caldav']) ? '<span class="badge rounded-pill text-bg-success me-1">On</span> ' : '<span class="badge rounded-pill text-bg-secondary me-1">Off</span> ')
                . 'Nextcloud, Stalwart, Fastmail, iCloud and any other CalDAV calendar - each agent signs in with their username and an app password. Give your server here and agents type only those; leave it empty and each types their own server\'s address, which has to be reached by https on the public internet.') ?>
                <div class="mb-3">
                    <?= settingsSwitch('config_calendar_sync_caldav', $calendar_sync['config_calendar_sync_caldav'], ['label' => 'Agents can connect a CalDAV calendar']) ?>
                </div>
                <?= settingsInput('config_calendar_sync_caldav_url', $calendar_sync['config_calendar_sync_caldav_url'], ['icon' => 'fa-server', 'type' => 'url', 'label' => 'Server', 'maxlength' => 500,
                    'placeholder' => 'https://cloud.example.com', 'help' => 'Your Nextcloud\'s own address, say - or a server on your own network. Empty lets each agent give theirs.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSaveBar('edit_calendar_sync_settings') ?>
        </div>
    </div>
</form>

<div class="card mt-3">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-users me-2"></i>Connected calendars</h3>
    </div>
    <?php if (!$connections) { ?>
        <div class="card-body text-body-secondary">No agent has connected their calendar yet - each does under Account &gt; Calendar.</div>
    <?php } else { ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light text-nowrap">
                <tr>
                    <th class="ps-3">Agent</th>
                    <th class="d-none d-md-table-cell">Calendar</th>
                    <th>Synced</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($connections as $row) {
                    $user_id = intval($row['calendar_connection_user_id']);
                    $kind = $kinds[$row['calendar_connection_kind']] ?? null;
                    $error = (string) $row['calendar_connection_error'];
                    ?>
                    <tr>
                        <td class="ps-3">
                            <?= escapeHtml($row['user_name']) ?>
                            <?php if ($row['user_archived_at'] !== null) { ?>
                                <span class="badge rounded-pill text-bg-secondary ms-1" title="Archived agents' calendars aren't synced">Archived</span>
                            <?php } ?>
                        </td>
                        <td class="d-none d-md-table-cell">
                            <i class="<?= escapeHtml($kind['icon'] ?? 'fas fa-calendar') ?> fa-fw text-secondary me-1"></i><?= escapeHtml(($row['calendar_connection_account'] ?: ($kind['name'] ?? $row['calendar_connection_kind']))
                                . ($row['calendar_connection_home'] !== '' ? ' on ' . parse_url($row['calendar_connection_home'], PHP_URL_HOST) : '')) ?>
                        </td>
                        <td>
                            <?php if ($error !== '') { ?>
                                <div class="text-danger small"><i class="fas fa-fw fa-exclamation-triangle me-1"></i><?= escapeHtml($error) ?></div>
                            <?php } ?>
                            <span class="small text-body-secondary"<?= $row['calendar_connection_synced_at'] ? ' title="' . formatDateTime($row['calendar_connection_synced_at']) . '"' : '' ?>><?= $row['calendar_connection_synced_at'] ? 'Last synced ' . escapeHtml(timeAgo($row['calendar_connection_synced_at'])) : 'Not yet' ?></span>
                        </td>
                        <td class="text-end pe-3 text-nowrap">
                            <a class="btn btn-sm btn-outline-secondary" href="post.php?sync_agent_calendar=<?= $user_id ?>&csrf_token=<?= $csrf ?>" title="Bring it in line now, and check it for changes made there"><i class="fas fa-fw fa-sync-alt"></i><span class="d-none d-lg-inline ms-1">Sync Now</span></a>
                            <a class="btn btn-sm btn-outline-danger confirm-link" data-confirm-title="Disconnect their calendar?" href="post.php?disconnect_agent_calendar=<?= $user_id ?>&csrf_token=<?= $csrf ?>" title="ITFlow's events are taken out of it, and it is no longer synced"><i class="fas fa-fw fa-unlink"></i><span class="d-none d-lg-inline ms-1">Disconnect</span></a>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>
</div>

<?php
require_once "../includes/footer.php";
