<?php

/*
 * Managed Instances (Support) - the ITFlow installs this one manages (functions/managed.php),
 * or one client's. Each row says what it is and whose, the version it runs and whether an update
 * is waiting, how it's doing (from the report it sends every minute), its agents against the
 * seat limit set here, whether it's active, read-only or suspended, and when it last checked in.
 * Removed instances sit under Removed, where they can be deleted. New Instance makes one and its
 * connection code; the handlers are agent/post/managed_instances.php.
 *
 * Support access to see them, edit to change them, connect them, update them and sign in to
 * them as support, full to remove and delete them (managedCan()); which of their problems open
 * tickets is an admin's to set.
 */

// Default Column Sortby Filter
$sort = "managed_instance_name";
$order = "ASC";

// If client_id is in URI then show client Side Bar and client header
if (isset($_GET['client_id'])) {
    require_once "includes/inc_all_client.php";
    $client_query = "AND managed_instance_client_id = $client_id";
    $client_url = "client_id=$client_id&";
} else {
    require_once "includes/inc_all.php";
    $client_query = '';
    $client_url = '';
}

enforceUserPermission('module_support');

// Off unless config.php turns it on (managerEnabled())
if (!managerEnabled()) { ?>
    <div class="alert alert-secondary"><i class="fas fa-fw fa-toggle-off me-2"></i>Managing other ITFlow installs is off. To turn it on, add this line to the end of config.php: <code>$config_enable_managed_instances = true;</code></div>
    <?php
    require_once "../includes/footer.php";
    exit;
}

// The manager's tables arrive with a migration - before it, say so rather than throw
if (!settingsColumnExists($mysqli, 'config_manager_keys')) { ?>
    <div class="alert alert-warning"><i class="fas fa-fw fa-database me-2"></i>Managing other ITFlow installs needs this install's database update - an admin applies it from <a href="/admin/update.php" class="alert-link">Maintenance &gt; Update</a> first.</div>
    <?php
    require_once "../includes/footer.php";
    exit;
}

$show_removed = ($_GET['show'] ?? '') === 'removed';

// Only these sort - an unknown column would take the page down
$sortable_columns = [
    'managed_instance_name' => "managed_instance_name $order",
    'managed_instance_version' => "managed_instance_version IS NULL, INET_ATON(CONCAT(managed_instance_version, '.0')) $order, managed_instance_version $order, managed_instance_name ASC",
    'managed_instance_last_checkin_at' => "managed_instance_last_checkin_at IS NULL, managed_instance_last_checkin_at $order, managed_instance_name ASC",
    'client_name' => "client_name IS NULL, client_name $order, managed_instance_name ASC",
];
// Its use over the last 30 days - tickets opened, from its history (managedStatsRecord())
$usage_ready = managedUsageReady();
if ($usage_ready) {
    $sortable_columns['usage_tickets'] = "(SELECT COALESCE(SUM(managed_stat_tickets_opened), 0) FROM managed_instance_stats
        WHERE managed_stat_instance_id = managed_instance_id AND managed_stat_date > CURDATE() - INTERVAL 30 DAY) $order, managed_instance_name ASC";
}
if (!isset($sortable_columns[$sort])) {
    $sort = 'managed_instance_name';
}

$search = "(managed_instance_name LIKE '%$q%' OR managed_instance_url LIKE '%$q%' OR client_name LIKE '%$q%' OR managed_instance_version LIKE '%$q%')";

$sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS managed_instances.*, client_name
    FROM managed_instances
    LEFT JOIN clients ON client_id = managed_instance_client_id
    WHERE $search AND managed_instance_archived_at IS " . ($show_removed ? 'NOT NULL' : 'NULL') . " $client_query" . clientScopeSql('managed_instance_client_id') . "
    ORDER BY {$sortable_columns[$sort]}, managed_instance_id ASC
    LIMIT $record_from, $record_to");

$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));

$counts = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(SUM(managed_instance_archived_at IS NULL), 0), COALESCE(SUM(managed_instance_archived_at IS NOT NULL), 0)
    FROM managed_instances LEFT JOIN clients ON client_id = managed_instance_client_id WHERE $search $client_query" . clientScopeSql('managed_instance_client_id')));


$csrf = $_SESSION['csrf_token'];

?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-network-wired me-2"></i>Managed Instances</h3>
        <div class="card-tools">
            <?php if ($session_is_admin && managerTicketsReady()) {
                $ticket_level = managerTicketSettings()['level']; ?>
                <button type="button" class="btn btn-outline-light ajax-modal me-1" data-modal-url="modals/managed_instance/managed_instance_tickets.php" data-setting="config_manager_ticket_level"
                    title="<?= $ticket_level === '' ? 'Problems open no tickets' : escapeHtml(managerTicketLevels()[$ticket_level]) . ' open tickets' ?>"><i class="fas fa-fw fa-ticket-alt"></i><span class="d-none d-lg-inline ms-2">Problem Tickets<?= $ticket_level === '' ? ' - Off' : '' ?></span></button>
            <?php } ?>
            <?php if (managedCan(2)) { ?>
                <button type="button" class="btn btn-primary ajax-modal" data-modal-url="modals/managed_instance/managed_instance_form.php<?= $client_url ? "?client_id=$client_id" : '' ?>"><i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New Instance</span></button>
            <?php } ?>
        </div>
    </div>
    <div class="card-header py-3">
        <form autocomplete="off">
            <?php if ($client_url) { ?><input type="hidden" name="client_id" value="<?= $client_id ?>"><?php } ?>
            <?php if ($show_removed) { ?><input type="hidden" name="show" value="removed"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(escapeHtml($q)); } ?>" placeholder="Search instances..." title="Name, address, client or version">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <div class="col-lg-8 col-md-6">
                    <div class="d-flex justify-content-end gap-2">
                        <!-- Managed or removed, with how many of each - where Archived sits on other lists -->
                        <div class="btn-group text-nowrap" role="group" aria-label="Managed or removed">
                            <a href="?<?= escapeHtml(http_build_query(array_filter(['client_id' => $client_url ? $client_id : '', 'q' => $_GET['q'] ?? '']))) ?>" class="btn <?= $show_removed ? 'btn-outline-dark' : 'btn-dark' ?>" title="Managed">
                                <i class="fas fa-fw fa-network-wired"></i><span class="d-none d-sm-inline ms-1">Managed</span>
                                <span class="badge rounded-pill <?= $show_removed ? 'bg-secondary' : 'bg-white' ?> bg-opacity-25 text-reset ms-1"><?= number_format(intval($counts[0])) ?></span>
                            </a>
                            <a href="?<?= escapeHtml(http_build_query(array_filter(['client_id' => $client_url ? $client_id : '', 'q' => $_GET['q'] ?? '', 'show' => 'removed']))) ?>" class="btn <?= $show_removed ? 'btn-dark' : 'btn-outline-dark' ?>" title="Removed - no longer managed, they let go at their next check-in">
                                <i class="fas fa-fw fa-unlink"></i><span class="d-none d-sm-inline ms-1">Removed</span>
                                <span class="badge rounded-pill <?= $show_removed ? 'bg-white' : 'bg-secondary' ?> bg-opacity-25 text-reset ms-1"><?= number_format(intval($counts[1])) ?></span>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light text-nowrap <?php if ($num_rows[0] == 0) { echo "d-none"; } ?>">
            <tr>
                <th class="ps-3"><?= sortLink('managed_instance_name', 'Instance') ?><?php if (!$client_url) { ?> <span class="fw-normal text-body-secondary small ms-2"><?= sortLink('client_name', 'by client') ?></span><?php } ?></th>
                <th class="d-none d-md-table-cell"><?= sortLink('managed_instance_version', 'Version') ?></th>
                <th class="d-none d-lg-table-cell">Health</th>
                <th class="d-none d-xl-table-cell">Agents</th>
                <?php if ($usage_ready) { ?><th class="d-none d-xl-table-cell"><?= sortLink('usage_tickets', 'Last 30 days') ?></th><?php } ?>
                <th class="d-none d-sm-table-cell"><?= sortLink('managed_instance_last_checkin_at', 'Last check-in') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php
            // Each instance's last 30 days - tickets opened and API calls, and whether it counted any
            $usage_30d = [];
            if ($usage_ready) {
                $result = mysqli_query($mysqli, "SELECT managed_stat_instance_id, SUM(managed_stat_tickets_opened), SUM(managed_stat_api_calls), COUNT(managed_stat_tickets_opened)
                    FROM managed_instance_stats WHERE managed_stat_date > CURDATE() - INTERVAL 30 DAY GROUP BY managed_stat_instance_id");
                while ($usage_row = mysqli_fetch_row($result)) {
                    $usage_30d[intval($usage_row[0])] = ['tickets' => intval($usage_row[1]), 'api_calls' => intval($usage_row[2]), 'counted' => intval($usage_row[3]) > 0];
                }
            }
            while ($row = mysqli_fetch_assoc($sql)) {
                $instance_id = intval($row['managed_instance_id']);
                $name = escapeHtml($row['managed_instance_name']);
                $health = managedInstanceHealth($row);
                $report = $health['report'];
                $agents = (array) ($report['agents'] ?? []);
                $seat_limit = intval($row['managed_instance_seat_limit']);
                $update = (array) ($report['update'] ?? []);
                $url = (string) $row['managed_instance_url'];
                $dot = ['online' => 'success', 'offline' => 'danger', 'pending' => 'secondary', 'waiting' => 'warning'][$health['state']];
                $last = $row['managed_instance_last_checkin_at'];
                $last_html = $health['state'] === 'pending'
                    ? '<span class="text-body-secondary">Not connected yet</span>'
                    : ($health['state'] === 'waiting' ? '<span class="text-warning-emphasis"><i class="fas fa-circle fa-xs text-warning me-1"></i>Waiting for its cron job</span>' : ($last ? '<span title="' . escapeHtml($last) . '"><i class="fas fa-circle fa-xs text-' . $dot . ' me-1"></i>' . escapeHtml(timeAgo($last)) . '</span>' : '<span class="text-body-secondary">Never</span>'));
                $page = "managed_instance.php?{$client_url}id=$instance_id";
                ?>
                <tr data-managed-instance-id="<?= $instance_id ?>" data-managed-state="<?= $health['state'] ?>">
                    <td class="ps-3">
                        <div class="d-flex align-items-center gap-3">
                            <span class="itflow-asset-icon itflow-asset-tone-server d-none d-sm-inline-flex position-relative" aria-hidden="true">
                                <i class="fas fa-fw fa-server"></i>
                                <span class="position-absolute bottom-0 end-0 translate-middle-y p-1 rounded-circle bg-<?= $dot ?> border border-2 border-body"></span>
                            </span>
                            <div class="min-w-0">
                                <a class="fw-semibold text-body" href="<?= $page ?>"><?= $name ?></a>
                                <?php if ($row['managed_instance_mode'] !== 'active') { ?><span class="ms-1"><?= managedModePill($row['managed_instance_mode']) ?></span><?php } ?>
                                <div class="small text-body-secondary text-truncate">
                                    <?= $url !== '' ? escapeHtml(preg_replace('#^https?://#', '', $url)) : 'Waiting to connect' ?><?= !$client_url && $row['client_name'] !== null && $row['client_name'] !== $row['managed_instance_name'] ? ' · ' . escapeHtml($row['client_name']) : '' ?>
                                </div>
                                <!-- On smaller screens the version, health and check-in come along -->
                                <div class="d-md-none small mt-1"><?= escapeHtml((string) ($row['managed_instance_version'] ?: '')) ?></div>
                                <div class="d-lg-none small mt-1"><?php if ($health['issues']) { [$tone, $text] = $health['issues'][0]; ?><span class="text-<?= $tone ?>-emphasis"><?= escapeHtml($text) ?></span><?php } ?></div>
                                <div class="d-sm-none small mt-1"><?= $last_html ?></div>
                            </div>
                        </div>
                    </td>
                    <td class="d-none d-md-table-cell small text-nowrap">
                        <?php if ($row['managed_instance_version']) { ?>
                            <div class="fw-semibold"><?= escapeHtml($row['managed_instance_version']) ?></div>
                            <?php if (!empty($update['available'])) { ?>
                                <div class="text-<?= !empty($update['security']) ? 'danger' : 'primary' ?>-emphasis" title="<?= !empty($update['security']) ? 'The update has security fixes' : 'An update is waiting' ?>">
                                    <i class="fas fa-fw fa-arrow-alt-circle-up me-1"></i><?= !empty($update['release']) ? escapeHtml($update['release']) : intval($update['commits'] ?? 0) . ' new' ?><?= !empty($update['security']) ? ' · security' : '' ?>
                                </div>
                            <?php } ?>
                            <div class="text-body-secondary"><?= $row['managed_instance_update_policy'] === 'auto' ? 'Updates itself' : 'Updated by hand' ?></div>
                        <?php } else { ?>
                            <span class="text-body-secondary">-</span>
                        <?php } ?>
                    </td>
                    <td class="d-none d-lg-table-cell small" style="min-width: 14rem">
                        <?php if ($health['state'] === 'pending') { ?>
                            <span class="text-body-secondary">-</span>
                        <?php } elseif (!$health['issues']) { ?>
                            <span class="text-success-emphasis"><i class="fas fa-fw fa-check-circle me-1"></i>All good</span>
                        <?php } else { ?>
                            <?php foreach (array_slice($health['issues'], 0, 2) as [$tone, $text]) { ?>
                                <div class="text-<?= $tone ?>-emphasis"><i class="fas fa-fw fa-<?= $tone === 'info' ? 'info-circle' : 'exclamation-circle' ?> me-1"></i><?= escapeHtml($text) ?></div>
                            <?php } ?>
                            <?php if (count($health['issues']) > 2) { ?><div class="text-body-secondary">and <?= count($health['issues']) - 2 ?> more</div><?php } ?>
                        <?php } ?>
                    </td>
                    <td class="d-none d-xl-table-cell small text-nowrap">
                        <?php if ($agents) { ?>
                            <?= intval($agents['active'] ?? 0) + intval($agents['invites'] ?? 0) ?><?= $seat_limit > 0 ? ' of ' . $seat_limit : '' ?>
                            <div class="text-body-secondary"><?= $seat_limit > 0 ? 'seats' : 'agents, no limit' ?></div>
                        <?php } else { ?>
                            <span class="text-body-secondary">-</span>
                        <?php } ?>
                    </td>
                    <?php if ($usage_ready) {
                        $usage = $usage_30d[$instance_id] ?? null;
                        // The last time any of its agents signed in, from its agents list
                        $signed_in = max(array_map(function ($agent) {
                            return is_array($agent) && empty($agent['invited']) && !empty($agent['last_login']) ? strtotime((string) $agent['last_login']) : 0;
                        }, (array) ($agents['list'] ?? [])) ?: [0]);
                        $agents_30d = isset($report['usage']['agents_30d']) ? intval($report['usage']['agents_30d']) : null; ?>
                        <td class="d-none d-xl-table-cell small text-nowrap" data-managed-usage-30d>
                            <?php if (!$usage || !$usage['counted']) { ?>
                                <span class="text-body-secondary" title="It shows once it runs a version that counts it">-</span>
                            <?php } else { ?>
                                <div class="fw-semibold"><?= number_format($usage['tickets']) ?> ticket<?= $usage['tickets'] === 1 ? '' : 's' ?></div>
                                <?php if ($agents_30d !== null) { ?>
                                    <div class="text-body-secondary"><?= $agents_30d ?><?= !empty($agents['active']) ? ' of ' . intval($agents['active']) : '' ?> agent<?= $agents_30d === 1 && empty($agents['active']) ? '' : 's' ?> signed in</div>
                                <?php } ?>
                                <?php if ($signed_in) { ?><div class="text-body-secondary" title="<?= date('M j, Y g:i A', $signed_in) ?>">Last sign-in <?= escapeHtml(timeAgo(date('Y-m-d H:i:s', $signed_in))) ?></div><?php } ?>
                                <?php if ($usage['api_calls']) { ?><div class="text-body-secondary"><?= number_format($usage['api_calls']) ?> API calls</div><?php } ?>
                            <?php } ?>
                        </td>
                    <?php } ?>
                    <td class="d-none d-sm-table-cell small text-nowrap"><?= $last_html ?></td>
                    <td class="text-end">
                        <div class="dropdown dropstart">
                            <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item" href="<?= $page ?>"><i class="fas fa-fw fa-eye text-secondary me-2"></i>Open</a>
                                <?php if (!$show_removed && managedCan(2)) { ?>
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/managed_instance/managed_instance_form.php?id=<?= $instance_id ?>"><i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit</a>
                                    <?php if ($health['state'] !== 'pending' && $url !== '') { ?>
                                        <a class="dropdown-item" href="post.php?managed_support_sign_in=<?= $instance_id ?>&csrf_token=<?= $csrf ?>" target="_blank" rel="noopener"><i class="fas fa-fw fa-sign-in-alt text-secondary me-2"></i>Sign In as Support</a>
                                        <?php if (!empty($update['available'])) { ?>
                                            <a class="dropdown-item confirm-link" href="post.php?managed_command=update_now&id=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"
                                                data-confirm-title="Update <?= $name ?>?" data-confirm-text="It updates its files and then its database at its next check-in. Make sure it has a backup." data-confirm-button="Update"><i class="fas fa-fw fa-download text-secondary me-2"></i>Update Now</a>
                                        <?php } ?>
                                    <?php } ?>
                                    <?php if (managedCan(3)) { ?>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item text-danger confirm-link" href="post.php?remove_managed_instance=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"
                                            data-confirm-title="Remove <?= $name ?>?" data-confirm-text="It stops being managed at its next check-in - what this manager set comes off it, and its support user is archived. Its data stays where it is." data-confirm-button="Remove">
                                            <i class="fas fa-fw fa-unlink me-2"></i>Remove
                                        </a>
                                    <?php } ?>
                                <?php } elseif ($show_removed && managedCan(3)) { ?>
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item text-danger fw-bold confirm-link" href="post.php?delete_managed_instance=<?= $instance_id ?>&csrf_token=<?= $csrf ?>"
                                        data-confirm-title="Delete <?= $name ?>?" data-confirm-text="Its record and history here go for good. The instance itself isn't touched." data-confirm-button="Delete">
                                        <i class="fas fa-fw fa-trash me-2"></i>Delete
                                    </a>
                                <?php } ?>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <?php
    $empty_state = [
        'thing' => 'managed instances',
        'icon' => 'fa-network-wired',
        'filtered' => $q !== '',
        'archived' => $show_removed,
        'archived_title' => 'No removed instances',
        'title' => intval($counts[1]) ? 'No managed instances' : null, // not "yet" with removed ones beside it
        'views' => ['show'],
        'text' => 'Manage other ITFlow installs from here - a client\'s, a reseller\'s or your own hosted ones. Each checks in every minute with how it\'s doing; from here you set its seat limit, white label and updates, update it, make it read-only or suspend it, and sign in to it as support.',
        'actions' => managedCan(2) ? [['label' => 'New Instance', 'modal' => 'modals/managed_instance/managed_instance_form.php' . ($client_url ? "?client_id=$client_id" : '')]] : [],
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<?php
// Find a setting opens Problem Tickets here (#setting=, js/settings.js)
$footer_settings_js = true;
require_once "../includes/footer.php";
