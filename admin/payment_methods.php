<?php

/*
 * Admin > Settings > Billing > Payment Methods (a tab of Lists until 26.12.7) -
 * how money comes in and goes out: Cash, Check,
 * ACH, the company card. Each row says what it is for (money in, money out
 * or both - the pickers offer only the ones that fit), what it has been used
 * on and when last, and whether it is the default for payments or expenses.
 * Methods that records were paid by but that aren't in the list - from an
 * import or an older version - are offered for adding. Archived ones leave
 * the pickers and keep their records. The work is in
 * functions/payment_method.php; the handlers are admin/post/payment_method.php.
 */

// Default Column Sortby Filter
$sort = "payment_method_name";
$order = "ASC";

require_once "includes/inc_all_admin.php";

$show_archived = !empty($_GET['archived']) || ($_GET['show'] ?? '') === 'archived';

// Every method that matches, then sorted and paged here - their use is counted across several tables
$search = mb_strtolower(trim(stripslashes((string) ($q ?? ''))));
$usage = paymentMethodUsage();
$defaults = paymentMethodDefaults();
$rows = [];
foreach (paymentMethodsAll() as $id => $row) {
    if ($search !== '' && mb_strpos(mb_strtolower($row['payment_method_name'] . ' ' . $row['payment_method_description']), $search) === false) {
        continue;
    }
    if (empty($row['payment_method_archived_at']) === $show_archived) {
        continue;
    }
    $row['usage'] = paymentMethodUsageFor($row['payment_method_name']);
    $rows[] = $row;
}

$sortable_columns = [
    'payment_method_name' => function ($row) { return mb_strtolower($row['payment_method_name']); },
    'payment_method_use' => function ($row) { return intval($row['payment_method_use']) . mb_strtolower($row['payment_method_name']); },
    'used' => function ($row) { return $row['usage']['total']; },
    'last_used' => function ($row) { return (string) $row['usage']['last']; },
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'payment_method_name';
}
$key = $sortable_columns[$sort];
usort($rows, function ($a, $b) use ($key, $order) {
    $cmp = $key($a) <=> $key($b);
    if ($cmp === 0) {
        $cmp = strcasecmp($a['payment_method_name'], $b['payment_method_name']);
    }
    return $order === 'DESC' ? -$cmp : $cmp;
});
$num_rows = [count($rows)];
$rows = array_slice($rows, $record_from, $record_to);

// The defaults this page shows a badge for - Find a setting goes to the badge, or to the line under the views for one it doesn't
$defaults_shown = [];
foreach ($rows as $row) {
    $defaults_shown = array_merge($defaults_shown, paymentMethodDefaultFor($row['payment_method_name'], $defaults));
}

$missing = !$show_archived && $search === '' ? paymentMethodsNotSetUp() : [];

$csrf = $_SESSION['csrf_token'];

?>

<?= adminNavGroupTabsHtml('billing') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-credit-card me-2"></i>Payment Methods</h3>
        <div class="card-tools">
            <button type="button" class="btn btn-primary ajax-modal" data-modal-url="modals/payment_method/payment_method_add.php">
                <i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New Payment Method</span>
            </button>
        </div>
    </div>

    <?php if ($missing) { ?>
        <div class="alert alert-warning rounded-0 border-0 border-bottom mb-0 d-flex flex-wrap align-items-center gap-2" data-payment-methods-missing>
            <i class="fas fa-fw fa-exclamation-triangle"></i>
            <div class="me-auto min-w-0">
                <strong>Used, but not in the list:</strong>
                <?= implode(', ', array_map(function ($name, $missing_usage) {
                    return '<span title="' . escapeHtml(paymentMethodUsageText($missing_usage)) . '">' . escapeHtml($name) . ' <span class="text-body-secondary">(' . number_format($missing_usage['total']) . ')</span></span>';
                }, array_keys($missing), $missing)) ?>
                <div class="small">Records say they were paid this way - from an import or an older version - but <?= count($missing) === 1 ? 'it isn\'t' : 'they aren\'t' ?> offered in the pickers. Add <?= count($missing) === 1 ? 'it' : 'them' ?> to pick <?= count($missing) === 1 ? 'it' : 'them' ?>, and to merge or rename <?= count($missing) === 1 ? 'it' : 'them' ?> here.</div>
            </div>
            <form action="post.php" method="post" class="m-0">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <?php foreach (array_keys($missing) as $name) { ?>
                    <input type="hidden" name="names[]" value="<?= escapeHtml($name) ?>">
                <?php } ?>
                <button type="submit" name="add_payment_method_names" class="btn btn-sm btn-warning"><i class="fas fa-plus me-1"></i>Add <?= count($missing) === 1 ? 'It' : 'Them All' ?></button>
            </form>
        </div>
    <?php } ?>

    <div class="card-header py-3">
        <form autocomplete="off">
            <?php if ($show_archived) { ?><input type="hidden" name="archived" value="1"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(escapeHtml($q)); } ?>" placeholder="Search payment methods..." title="Name or description">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <div class="col-lg-8 col-md-6">
                    <div class="d-flex justify-content-end gap-2">
                        <a href="?<?= escapeHtml(http_build_query(array_filter(['q' => $_GET['q'] ?? '', 'archived' => $show_archived ? '' : 1]))) ?>" class="btn <?= $show_archived ? 'btn-dark' : 'btn-outline-dark' ?>" title="<?= $show_archived ? 'Back to active payment methods' : 'Show archived payment methods' ?>">
                            <i class="fas fa-fw fa-archive"></i><span class="d-lg-none ms-2">Archived</span>
                        </a>
                    </div>
                </div>
            </div>
        </form>
        <?php foreach (['in' => 'payments', 'out' => 'expenses'] as $way => $label) {
            if (in_array($way, $defaults_shown, true)) {
                continue;
            } ?>
            <div class="small text-body-secondary mt-2" data-setting="<?= $way === 'in' ? 'config_default_payment_method' : 'config_default_expense_payment_method' ?>">
                <i class="far fa-fw fa-star me-1"></i><?php if ($defaults[$way] !== '') { ?>The default for <?= $label ?> is <strong><?= escapeHtml($defaults[$way]) ?></strong> - not in the list as it's shown.<?php } else { ?>No method is the default for <?= $label ?>, so a new one starts with none picked. To pick one, use <strong>Make the default for <?= $label ?></strong> in its menu.<?php } ?>
            </div>
        <?php } ?>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light text-nowrap <?php if ($num_rows[0] == 0) { echo "d-none"; } ?>">
            <tr>
                <th class="ps-3"><?= sortLink('payment_method_name', 'Method') ?></th>
                <th class="d-none d-md-table-cell"><?= sortLink('payment_method_use', 'For') ?></th>
                <th class="d-none d-lg-table-cell"><?= sortLink('used', 'Used on') ?></th>
                <th class="d-none d-sm-table-cell"><?= sortLink('last_used', 'Last used') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row) {
                $payment_method_id = intval($row['payment_method_id']);
                $name = escapeHtml($row['payment_method_name']);
                $description = trim((string) $row['payment_method_description']);
                $use = intval($row['payment_method_use']);
                $use_info = PAYMENT_METHOD_USES[$use] ?? PAYMENT_METHOD_USES[0];
                $archived = !empty($row['payment_method_archived_at']);
                $online = paymentMethodIsOnline($row['payment_method_name']);
                $is_default = paymentMethodDefaultFor($row['payment_method_name'], $defaults);
                $used = $row['usage'];
                $used_text = paymentMethodUsageText($used);
                $records_url = '/agent/transactions.php?' . http_build_query(['method' => $row['payment_method_name']]);
                $edit_url = "modals/payment_method/payment_method_edit.php?id=$payment_method_id";
                $use_html = '<span class="text-body-secondary text-nowrap" title="' . escapeHtml($use_info['about']) . '"><i class="fas fa-fw ' . $use_info['icon'] . ' me-1"></i>' . escapeHtml($use_info['short']) . '</span>';
                $used_html = $used['total'] ? (moduleOn('bookkeeping') ? '<a href="' . escapeHtml($records_url) . '" class="text-reset" title="See them in Transactions">' . escapeHtml($used_text) . '</a>' : escapeHtml($used_text)) : '<span class="text-body-tertiary">Not used yet</span>';
                ?>
                <tr data-payment-method-id="<?= $payment_method_id ?>">
                    <td class="ps-3">
                        <div class="d-flex align-items-center gap-3">
                            <span class="itflow-asset-icon itflow-asset-tone-other d-none d-sm-inline-flex" aria-hidden="true"><i class="fas fa-fw <?= $use_info['icon'] === 'fa-exchange-alt' ? 'fa-credit-card' : $use_info['icon'] ?>"></i></span>
                            <div class="min-w-0">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <a class="ajax-modal fw-semibold text-body" href="#" data-modal-url="<?= $edit_url ?>" title="Edit <?= $name ?>"><?= $name ?></a>
                                    <?php foreach ($is_default as $way) { // data-setting: where Find a setting goes (settingsFields()) ?>
                                        <span class="badge rounded-pill bg-body-tertiary text-body border fw-normal" data-setting="<?= $way === 'in' ? 'config_default_payment_method' : 'config_default_expense_payment_method' ?>" title="Picked to start with on a new <?= $way === 'in' ? 'payment' : 'expense' ?>"><i class="fas fa-fw fa-star text-warning me-1"></i>Default for <?= $way === 'in' ? 'payments' : 'expenses' ?></span>
                                    <?php } ?>
                                    <?php if ($online) { ?>
                                        <span class="badge rounded-pill bg-body-tertiary text-body border fw-normal" title="Card payments clients make online are recorded as <?= escapeHtml(PAYMENT_METHOD_ONLINE) ?>"><i class="fas fa-fw fa-globe text-secondary me-1"></i>Online payments</span>
                                    <?php } ?>
                                </div>
                                <?php if ($description !== '') { ?>
                                    <div class="small text-body-secondary"><?= escapeHtml($description) ?></div>
                                <?php } ?>
                                <?php if ($archived) { ?>
                                    <div class="small text-body-secondary"><i class="fas fa-fw fa-archive me-1"></i>Archived <?= date('M j, Y', strtotime($row['payment_method_archived_at'])) ?></div>
                                <?php } ?>
                                <!-- On smaller screens what it is for and what it is used on come along under the name -->
                                <div class="d-lg-none small mt-1 d-flex flex-wrap gap-3">
                                    <span class="d-md-none"><?= $use_html ?></span>
                                    <span class="text-body-secondary"><?= $used_html ?></span>
                                </div>
                            </div>
                        </div>
                    </td>
                    <td class="d-none d-md-table-cell"><?= $use_html ?></td>
                    <td class="d-none d-lg-table-cell small"><?= $used_html ?></td>
                    <td class="d-none d-sm-table-cell text-nowrap text-body-secondary"><?= $used['last'] ? escapeHtml(date('M j, Y', strtotime($used['last']))) : '-' ?></td>
                    <td class="text-end">
                        <div class="dropdown dropstart">
                            <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="<?= $edit_url ?>">
                                    <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                </a>
                                <?php if ($used['total'] && moduleOn('bookkeeping')) { ?>
                                    <a class="dropdown-item" href="<?= escapeHtml($records_url) ?>">
                                        <i class="fas fa-fw fa-exchange-alt text-secondary me-2"></i>See Its Transactions
                                    </a>
                                <?php } ?>
                                <?php if (!$archived) {
                                    foreach (['in' => 'payments', 'out' => 'expenses'] as $way => $label) {
                                        if (!in_array($way, $is_default, true) && !($way === 'in' && $use === 2) && !($way === 'out' && $use === 1)) { ?>
                                            <a class="dropdown-item" href="post.php?default_payment_method=<?= $payment_method_id ?>&way=<?= $way ?>&csrf_token=<?= $csrf ?>" title="Picked to start with on a new <?= $way === 'in' ? 'payment' : 'expense' ?>">
                                                <i class="fas fa-fw fa-star text-secondary me-2"></i>Make the Default for <?= ucfirst($label) ?>
                                            </a>
                                        <?php } elseif (in_array($way, $is_default, true)) { ?>
                                            <a class="dropdown-item" href="post.php?default_payment_method=<?= $payment_method_id ?>&way=<?= $way ?>&clear=1&csrf_token=<?= $csrf ?>" title="A new <?= $way === 'in' ? 'payment' : 'expense' ?> starts with no method picked">
                                                <i class="far fa-fw fa-star text-secondary me-2"></i>No Longer the Default for <?= ucfirst($label) ?>
                                            </a>
                                        <?php }
                                    }
                                } ?>
                                <?php if ($used['total']) { ?>
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/payment_method/payment_method_delete.php?id=<?= $payment_method_id ?>">
                                        <i class="fas fa-fw fa-compress-alt text-secondary me-2"></i>Merge into Another
                                    </a>
                                <?php } ?>
                                <div class="dropdown-divider"></div>
                                <?php if ($archived) { ?>
                                    <a class="dropdown-item" href="post.php?restore_payment_method=<?= $payment_method_id ?>&csrf_token=<?= $csrf ?>" title="Back in the pickers">
                                        <i class="fas fa-fw fa-redo text-secondary me-2"></i>Restore
                                    </a>
                                <?php } else { ?>
                                    <a class="dropdown-item text-danger" href="post.php?archive_payment_method=<?= $payment_method_id ?>&csrf_token=<?= $csrf ?>"
                                        title="It can't be picked any more<?= $is_default ? ', and stops being a default' : '' ?> - the records that used it keep it">
                                        <i class="fas fa-fw fa-archive me-2"></i>Archive
                                    </a>
                                <?php } ?>
                                <?php if (!$used['total']) { ?>
                                    <a class="dropdown-item ajax-modal text-danger fw-bold" href="#" data-modal-url="modals/payment_method/payment_method_delete.php?id=<?= $payment_method_id ?>">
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
        'thing' => 'payment methods',
        'icon' => 'fa-credit-card',
        'filtered' => $q !== '',
        'archived' => $show_archived,
        'views' => ['show'],
        'text' => 'How clients pay you and how you pay for things - Check, ACH, Cash, the company card.',
        'actions' => [['label' => 'New Payment Method', 'modal' => 'modals/payment_method/payment_method_add.php']],
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<?php
require_once "../includes/footer.php";
