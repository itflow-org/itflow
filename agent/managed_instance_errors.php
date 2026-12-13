<?php

/*
 * Managed Instances (Support) > an instance > Errors - every error it has sent in full, as it
 * logged them (managerErrorsStore(), functions/managed.php), kept MANAGED_ERRORS_KEEP_DAYS days.
 * New Ticket opens a ticket with one, Add to Ticket puts it on one of its client's open tickets
 * (modals/managed_instance/managed_error_ticket.php); Clear Errors asks the instance to clear its
 * app log, and the ones kept here go once it has (modals/managed_instance/managed_errors_clear.php).
 */

// Default Column Sortby Filter
$sort = "managed_error_logged_at";
$order = "DESC";

// If client_id is in URI then show client Side Bar and client header
if (isset($_GET['client_id'])) {
    require_once "includes/inc_all_client.php";
    $client_url = "client_id=$client_id&";
} else {
    require_once "includes/inc_all.php";
    $client_url = '';
}

enforceUserPermission('module_support');

if (!managerEnabled() || !managedErrorsReady()) {
    redirect('managed_instances.php');
}

$instance_id = intval($_GET['id'] ?? 0);
$row = managedInstanceRow($instance_id);

// Not one of the clients this agent can reach, or another client's than the page's - as if it weren't there
if ($row && ((intval($row['managed_instance_client_id']) && !hasClientAccess($row['managed_instance_client_id']))
    || ($client_url && intval($row['managed_instance_client_id']) !== intval($client_id)))) {
    $row = null;
}

if (!$row) { ?>
    <div class="alert alert-secondary"><i class="fas fa-fw fa-question-circle me-2"></i>That instance is gone - it may have been deleted. <a href="managed_instances.php<?= $client_url ? "?client_id=$client_id" : '' ?>" class="alert-link">Managed Instances</a></div>
    <?php
    require_once "../includes/footer.php";
    exit;
}

$page_title = $row['managed_instance_name'] . ' - Errors';
$removed = !empty($row['managed_instance_archived_at']);
$can_ticket = managedCan(2) && moduleOn('ticketing');
$can_clear = managedCan(2) && !$removed && !empty($row['managed_instance_secret_hash']) && managedInstanceCan($row, 'clear_logs');

// The views - all of them, the last day's, and the ones on no ticket yet
$shows = [
    '' => ['label' => 'All', 'sql' => '1 = 1'],
    'day' => ['label' => 'Last 24 hours', 'icon' => 'fa-clock', 'sql' => 'managed_error_logged_at > NOW() - INTERVAL 1 DAY'],
    'open' => ['label' => 'Not on a ticket', 'icon' => 'fa-life-ring', 'sql' => 'managed_error_ticket_id = 0'],
];
$show = isset($shows[$_GET['show'] ?? '']) ? (string) ($_GET['show'] ?? '') : '';

// One category - the ones it has sent
$categories = [];
$sql_categories = mysqli_query($mysqli, "SELECT managed_error_category, COUNT(*) AS logged FROM managed_instance_errors
    WHERE managed_error_instance_id = $instance_id GROUP BY managed_error_category ORDER BY managed_error_category ASC");
while ($category = mysqli_fetch_assoc($sql_categories)) {
    $categories[(string) $category['managed_error_category']] = intval($category['logged']);
}
$category_filter = isset($_GET['category']) && array_key_exists((string) $_GET['category'], $categories) ? (string) $_GET['category'] : null;
$category_query = $category_filter !== null ? "AND managed_error_category = '" . escapeSql($category_filter) . "'" : '';

$scope = "managed_error_instance_id = $instance_id $category_query AND (managed_error_details LIKE '%$q%' OR managed_error_category LIKE '%$q%')";
$view_counts = [];
foreach ($shows as $key => $view) {
    $view_counts[$key] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM managed_instance_errors WHERE {$view['sql']} AND $scope"))[0]);
}
$filter_url = function (array $change) {
    $get = array_merge($_GET, $change);
    unset($get['page']);
    $get = array_filter($get, function ($value) {
        return $value !== null && $value !== '';
    });
    return '?' . http_build_query($get);
};

// Only these sort - an unknown column would take the page down
$sortable_columns = [
    'managed_error_logged_at' => "managed_error_logged_at $order, managed_error_remote_id $order",
    'managed_error_category' => "managed_error_category $order, managed_error_logged_at DESC",
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'managed_error_logged_at';
}

$sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS managed_instance_errors.*, ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id
    FROM managed_instance_errors
    LEFT JOIN tickets ON ticket_id = managed_error_ticket_id AND managed_error_ticket_id > 0
    WHERE {$shows[$show]['sql']} AND $scope
    ORDER BY {$sortable_columns[$sort]}
    LIMIT $record_from, $record_to");

$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));

$instance_url = 'managed_instance.php?' . $client_url . "id=$instance_id";

?>

<ol class="breadcrumb d-print-none">
    <?php if ($client_url) { ?>
        <li class="breadcrumb-item"><a data-client-card="<?= $client_id ?>" href="client_overview.php?client_id=<?= $client_id ?>"><?= $client_name ?></a></li>
    <?php } ?>
    <li class="breadcrumb-item"><a href="managed_instances.php<?= $client_url ? "?client_id=$client_id" : '' ?>">Managed Instances</a></li>
    <li class="breadcrumb-item"><a href="<?= escapeHtml($instance_url) ?>"><?= escapeHtml($row['managed_instance_name']) ?></a></li>
    <li class="breadcrumb-item active">Errors</li>
</ol>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-exclamation-circle me-2"></i>Errors <span class="small fw-normal text-white-50 ms-1"><?= escapeHtml($row['managed_instance_name']) ?></span></h3>
        <?php if ($can_clear) { ?>
            <div class="card-tools">
                <button type="button" class="btn btn-outline-light ajax-modal" data-modal-url="modals/managed_instance/managed_errors_clear.php?<?= escapeHtml(http_build_query(array_filter(['id' => $instance_id, 'category' => $category_filter]))) ?>"><i class="fas fa-fw fa-broom"></i><span class="d-none d-lg-inline ms-2">Clear Errors</span></button>
            </div>
        <?php } ?>
    </div>
    <div class="card-header py-3">
        <form autocomplete="off">
            <?php if ($client_url) { ?><input type="hidden" name="client_id" value="<?= $client_id ?>"><?php } ?>
            <input type="hidden" name="id" value="<?= $instance_id ?>">
            <input type="hidden" name="show" value="<?= escapeHtml($show) ?>">
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(escapeHtml($q)); } ?>" placeholder="Search errors..." title="What it says, or its category">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <?php if ($categories) { ?>
                    <div class="col-lg-3 col-md-6">
                        <select class="form-select select2" name="category" onchange="this.form.submit()" aria-label="Category">
                            <option value="">- Any category -</option>
                            <?php foreach ($categories as $category => $logged) { ?>
                                <option value="<?= escapeHtml($category) ?>" <?= $category_filter === $category ? 'selected' : '' ?><?= selectOptionData(['description' => number_format($logged)]) ?>><?= escapeHtml($category !== '' ? $category : 'No category') ?></option>
                            <?php } ?>
                        </select>
                    </div>
                <?php } ?>
            </div>
        </form>
        <nav class="nav nav-pills itflow-asset-tabs mt-2 flex-nowrap overflow-auto">
            <?php foreach ($shows as $key => $view) { ?>
                <a class="nav-link text-nowrap <?= $show === $key ? 'active' : '' ?>" href="<?= escapeHtml($filter_url(['show' => $key === '' ? null : $key])) ?>">
                    <?php if (isset($view['icon'])) { ?><i class="fas fa-fw <?= $view['icon'] ?> me-1"></i><?php } ?><?= escapeHtml($view['label']) ?> <span class="badge rounded-pill ms-1"><?= number_format(intval($view_counts[$key])) ?></span>
                </a>
            <?php } ?>
        </nav>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" data-managed-errors>
            <thead class="table-light text-nowrap <?php if ($num_rows[0] == 0) { echo "d-none"; } ?>">
            <tr>
                <th class="ps-3"><?= sortLink('managed_error_logged_at', 'When') ?></th>
                <th class="d-none d-md-table-cell"><?= sortLink('managed_error_category', 'Category') ?></th>
                <th>Error</th>
                <?php if (moduleOn('ticketing')) { ?><th class="d-none d-lg-table-cell">Ticket</th><?php } ?>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php while ($error = mysqli_fetch_assoc($sql)) {
                $error_id = intval($error['managed_error_id']);
                $error['managed_instance_name'] = $row['managed_instance_name'];
                $error['managed_instance_client_id'] = $row['managed_instance_client_id'];
                $on_ticket = intval($error['managed_error_ticket_id']) && $error['ticket_number'] !== null;
                ?>
                <tr data-managed-error-id="<?= $error_id ?>">
                    <td class="ps-3 small text-nowrap align-top">
                        <span title="<?= escapeHtml(formatDateTime($error['managed_error_logged_at'])) ?>"><?= escapeHtml(timeAgo($error['managed_error_logged_at'])) ?></span>
                        <div class="text-body-secondary"><?= escapeHtml(date('M j, g:i a', strtotime($error['managed_error_logged_at']))) ?></div>
                    </td>
                    <td class="d-none d-md-table-cell small text-nowrap align-top">
                        <?php if ($error['managed_error_category'] !== '') { ?>
                            <a class="text-reset" href="<?= escapeHtml($filter_url(['category' => $error['managed_error_category']])) ?>"><?= escapeHtml($error['managed_error_category']) ?></a>
                        <?php } else { ?>
                            <span class="text-body-secondary">-</span>
                        <?php } ?>
                    </td>
                    <td class="small align-top">
                        <div class="d-md-none text-body-secondary"><?= escapeHtml($error['managed_error_category']) ?></div>
                        <?php if ($can_ticket) { ?>
                            <a href="#" class="text-reset text-break ajax-modal" style="white-space: pre-wrap" data-modal-url="modals/managed_instance/managed_error_ticket.php?id=<?= $error_id ?>" title="Add it to a ticket"><?= escapeHtml($error['managed_error_details']) ?></a>
                        <?php } else { ?>
                            <span class="text-break" style="white-space: pre-wrap"><?= escapeHtml($error['managed_error_details']) ?></span>
                        <?php } ?>
                    </td>
                    <?php if (moduleOn('ticketing')) { ?>
                        <td class="d-none d-lg-table-cell small text-nowrap align-top">
                            <?php if ($on_ticket) { ?>
                                <a href="<?= ticketUrl($error['ticket_id'], $error['ticket_client_id']) ?>" title="<?= escapeHtml((string) $error['ticket_subject']) ?>"><?= escapeHtml($error['ticket_prefix'] . $error['ticket_number']) ?></a>
                            <?php } else { ?>
                                <span class="text-body-secondary">-</span>
                            <?php } ?>
                        </td>
                    <?php } ?>
                    <td class="text-end pe-3 align-top">
                        <?php if ($can_ticket) { ?>
                            <div class="dropdown dropstart">
                                <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                <div class="dropdown-menu">
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="<?= escapeHtml(managedErrorNewTicketUrl($error)) ?>"><i class="fas fa-fw fa-life-ring text-secondary me-2"></i>New Ticket</a>
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/managed_instance/managed_error_ticket.php?id=<?= $error_id ?>"><i class="fas fa-fw fa-life-ring text-secondary me-2"></i>Add to Ticket</a>
                                </div>
                            </div>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <?php
    $empty_state = [
        'thing' => 'errors',
        'icon' => 'fa-check-circle',
        'title' => $show === 'open' ? 'Every error is on a ticket' : null,
        'text' => $show === '' && $category_filter === null ? (managedInstanceCan($row, 'clear_logs')
            ? 'Nothing has gone wrong there lately - its errors show here in full within a minute of being logged.'
            : 'Its errors show here in full once it runs a version that sends them.') : '',
        'filtered' => $q !== '' || $category_filter !== null,
    ];
    $empty_state = array_filter($empty_state, function ($value) {
        return $value !== null;
    });
    ?>
    <?php require_once "../includes/filter_footer.php"; ?>
</div>

<?php
require_once "../includes/footer.php";
