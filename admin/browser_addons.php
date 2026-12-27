<?php

/*
 * Admin > Users > Browser Add-on - every browser an agent has connected with the
 * ITFlow add-on, which fills in and copies the credentials they can see: whose
 * it is, the browser, the add-on's version, when it was connected, and when it
 * was last used and from where. Disconnect ends it there and then; connecting it
 * again takes the agent's password. One that a new password has ended is already
 * gone. The work is in functions/browser_addon.php; the handlers are
 * admin/post/browser_addon.php.
 */

// Default Column Sortby Filter
$sort = "last_used";
$order = "DESC";

require_once "includes/inc_all_admin.php";

$page_title = 'Browser Add-on';

// Only these sort - an unknown column would take the page down
$sortable_columns = [
    'user_name' => "user_name $order, last_used DESC",
    'addon_name' => "addon_name $order, user_name ASC",
    'addon_version' => "INET_ATON(SUBSTRING_INDEX(CONCAT(addon_version, '.0.0.0'), '.', 4)) $order, user_name ASC",
    'addon_created_at' => "addon_created_at $order",
    'last_used' => "last_used $order",
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'last_used';
}

$rows = [];
$num_rows = [0];
if (browserAddonReady()) {
    browserAddonsTidy();
    $sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS addon_id, addon_name, addon_version, addon_created_at, addon_used_at, addon_used_ip, COALESCE(addon_used_at, addon_created_at) AS last_used,
            user_id, user_name, user_email, user_avatar, user_status
        FROM browser_addons JOIN users ON user_id = addon_user_id
        WHERE addon_pending = 0 AND (user_name LIKE '%$q%' OR user_email LIKE '%$q%' OR addon_name LIKE '%$q%' OR addon_version LIKE '$q%' OR addon_used_ip LIKE '%$q%')
        ORDER BY {$sortable_columns[$sort]}, addon_id DESC
        LIMIT $record_from, $record_to");
    $num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));
    while ($row = mysqli_fetch_assoc($sql)) {
        $rows[] = $row;
    }
}
$latest = browserAddonFirefoxVersion();
$csrf = $_SESSION['csrf_token'];

?>

<?= adminNavGroupTabsHtml('users') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-puzzle-piece me-2"></i>Browser Add-on</h3>
        <div class="card-tools">
            <a class="btn btn-outline-light" href="/agent/user/user_security.php#browserAddon" title="Your own browsers, where you get the add-on and connect one"><i class="fas fa-fw fa-user"></i><span class="d-none d-lg-inline ms-2">Your Browsers</span></a>
        </div>
    </div>
    <div class="card-header py-3">
        <form autocomplete="off">
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(escapeHtml($q)); } ?>" placeholder="Search connected browsers..." title="Agent, email, browser, version or IP address">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <div class="col-lg-8 col-md-6">
                    <div class="d-flex justify-content-end">
                        <div class="dropdown" id="bulkActionButton" hidden>
                            <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                <i class="fas fa-fw fa-layer-group me-2"></i>Bulk Action (<span id="selectedCount">0</span>)
                            </button>
                            <div class="dropdown-menu dropdown-menu-end">
                                <button class="dropdown-item text-danger fw-bold confirm-link" type="submit" form="bulkActions" name="bulk_disconnect_browser_addons"
                                    data-confirm-title="Disconnect these browsers?" data-confirm-text="Their add-ons can no longer open any credentials. Each agent is emailed, and can connect again with their password." data-confirm-button="Disconnect">
                                    <i class="fas fa-fw fa-unlink me-2"></i>Disconnect
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <form id="bulkActions" action="post.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light text-nowrap <?php if ($num_rows[0] == 0) { echo "d-none"; } ?>">
                <tr>
                    <th class="checkbox-column border-end">
                        <div class="form-check">
                            <input class="form-check-input" id="selectAllCheckbox" type="checkbox" title="Select all on this page">
                        </div>
                    </th>
                    <th><?= sortLink('user_name', 'Agent') ?></th>
                    <th><?= sortLink('addon_name', 'Browser') ?></th>
                    <th class="d-none d-lg-table-cell"><?= sortLink('addon_version', 'Add-on') ?></th>
                    <th class="d-none d-lg-table-cell"><?= sortLink('addon_created_at', 'Connected') ?></th>
                    <th class="d-none d-md-table-cell"><?= sortLink('last_used', 'Last used') ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row) {
                    $addon_id = intval($row['addon_id']);
                    $user_id = intval($row['user_id']);
                    $name = escapeHtml($row['addon_name']);
                    $agent = escapeHtml($row['user_name']);
                    $old = $latest !== '' && $row['addon_version'] !== '' && version_compare($row['addon_version'], $latest, '<');
                    $version = $row['addon_version'] === '' ? '<span class="text-body-secondary" title="It says so the next time it is used">-</span>' : escapeHtml($row['addon_version'])
                        . ($old ? ' <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle fw-normal" title="' . escapeHtml($latest) . ' is out - the add-on offers it to them">Older</span>' : '');
                    $used = $row['addon_used_at'] ? '<span title="' . formatDateTime($row['addon_used_at']) . '">' . escapeHtml(timeAgo($row['addon_used_at'])) . '</span> <span class="text-body-secondary font-monospace d-md-block">' . escapeHtml($row['addon_used_ip']) . '</span>'
                        : '<span class="text-body-secondary">Not since it was connected</span>';
                    ?>
                    <tr data-browser-addon="<?= $addon_id ?>">
                        <td class="checkbox-column bg-light border-end">
                            <div class="form-check">
                                <input class="form-check-input bulk-select" type="checkbox" name="browser_addon_ids[]" value="<?= $addon_id ?>" aria-label="Select <?= $agent ?>'s <?= $name ?>">
                            </div>
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <?= userAvatar($user_id, $row['user_name'], (string) $row['user_avatar'], 'sm') ?>
                                <div class="min-w-0">
                                    <a class="fw-semibold text-body ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/user/user.php?id=<?= $user_id ?>"><?= $agent ?></a>
                                    <?= intval($row['user_status']) !== 1 ? '<span class="badge rounded-pill text-bg-secondary fw-normal" title="Their add-ons are turned away until they are enabled again">' . escapeHtml(USER_STATUSES[intval($row['user_status'])][0] ?? 'Disabled') . '</span>' : '' ?>
                                    <div class="small text-body-secondary text-truncate"><?= escapeHtml($row['user_email']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?= $name ?>
                            <!-- On a phone, what the other columns say comes along -->
                            <div class="d-lg-none small"><?= $row['addon_version'] !== '' ? 'Add-on ' . $version : '' ?></div>
                            <div class="d-md-none small"><?= $row['addon_used_at'] ? 'Used ' : '' ?><?= $used ?></div>
                        </td>
                        <td class="d-none d-lg-table-cell text-nowrap"><?= $version ?></td>
                        <td class="d-none d-lg-table-cell small text-nowrap" title="<?= formatDateTime($row['addon_created_at']) ?>"><?= escapeHtml(date('M j, Y', strtotime($row['addon_created_at']))) ?></td>
                        <td class="d-none d-md-table-cell small text-nowrap"><?= $used ?></td>
                        <td class="text-end pe-3">
                            <a class="btn btn-sm btn-outline-danger confirm-link" href="post.php?disconnect_browser_addon=<?= $addon_id ?>&csrf_token=<?= $csrf ?>"
                                data-confirm-title="Disconnect <?= $agent ?>'s <?= $name ?>?" data-confirm-text="Its add-on can no longer open any credentials. They are emailed, and can connect it again with their password." data-confirm-button="Disconnect">Disconnect</a>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </form>
    <?php
    $empty_state = [
        'thing' => 'connected browsers',
        'icon' => 'fa-puzzle-piece',
        'filtered' => $q !== '',
        'text' => 'With the ITFlow add-on in their browser, agents fill in and save credentials on the sites they are for. Each connects their own in Account > Security, and shows here.',
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<script src="<?= staticFileUrl('/js/bulk_actions.js') ?>"></script>

<?php
require_once "../includes/footer.php";
