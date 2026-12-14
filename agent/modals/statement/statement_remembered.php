<?php

/*
 * What Import Statement remembers, a tab for each side of a statement:
 * Money out - the merchants, what a line starting with these words was
 * matched to last time (the vendor, category and client) - and Money in - the
 * payers, what a deposit starting with them was (a payment from a client,
 * other income in a category and from a client, or a transfer from one of our
 * accounts) - and how often. Forgetting one has the next statement match it
 * afresh (expense_import_rule_delete and income_import_rule_delete,
 * agent/post/statement_import.php). ?tab=in opens on Money in.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_financial', 2);

$merchants = [];
$sql = mysqli_query($mysqli, "SELECT import_rule_id, import_rule_match, import_rule_used_count, import_rule_billable, vendor_name, category_name, client_name
    FROM expense_import_rules
    LEFT JOIN vendors ON vendor_id = import_rule_vendor_id
    LEFT JOIN categories ON category_id = import_rule_category_id
    LEFT JOIN clients ON client_id = import_rule_client_id
    ORDER BY import_rule_used_count DESC, import_rule_match ASC LIMIT 500");
while ($row = mysqli_fetch_assoc($sql)) {
    $merchants[] = $row;
}

$payers = [];
$sql = mysqli_query($mysqli, "SELECT import_rule_id, import_rule_match, import_rule_action, import_rule_used_count, client_name, category_name, account_name
    FROM income_import_rules
    LEFT JOIN clients ON client_id = import_rule_client_id
    LEFT JOIN categories ON category_id = import_rule_category_id
    LEFT JOIN accounts ON account_id = import_rule_account_id
    ORDER BY import_rule_used_count DESC, import_rule_match ASC LIMIT 500");
while ($row = mysqli_fetch_assoc($sql)) {
    $payers[] = $row;
}
$actions = incomeImportActions();

// The tab asked for - or Money in when only payers are remembered
$tab = ($_GET['tab'] ?? '') === 'in' || (!$merchants && $payers) ? 'in' : 'out';

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-magic me-2"></i>Remembered</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<ul class="nav nav-pills nav-fill flex-nowrap overflow-auto px-3 pt-3 itflow-asset-form-tabs" role="tablist">
    <li class="nav-item" role="presentation">
        <a class="nav-link <?= $tab === 'out' ? 'active' : '' ?>" data-bs-toggle="pill" href="#rememberedOut" role="tab">
            <i class="fas fa-fw fa-arrow-up me-2 d-none d-lg-inline"></i>Money out
            <span class="badge rounded-pill <?= $merchants ? 'text-bg-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?> ms-1"><?= count($merchants) ?></span>
        </a>
    </li>
    <li class="nav-item" role="presentation">
        <a class="nav-link <?= $tab === 'in' ? 'active' : '' ?>" data-bs-toggle="pill" href="#rememberedIn" role="tab">
            <i class="fas fa-fw fa-arrow-down me-2 d-none d-lg-inline"></i>Money in
            <span class="badge rounded-pill <?= $payers ? 'text-bg-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?> ms-1"><?= count($payers) ?></span>
        </a>
    </li>
</ul>

<div class="modal-body p-0 pt-2">
    <div class="tab-content">

        <!-- Money out - the merchants -->
        <div class="tab-pane fade <?= $tab === 'out' ? 'show active' : '' ?>" id="rememberedOut" role="tabpanel">
            <div class="px-3 py-2 small text-body-secondary border-bottom">A statement line whose words start like these is matched to what was picked for it last time. Each import updates them.</div>
            <?php if ($merchants) { ?>
                <div class="table-responsive" style="max-height: 28rem;">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light text-nowrap">
                        <tr>
                            <th class="ps-3">Line starts</th>
                            <th>Vendor</th>
                            <th>Category</th>
                            <th>Client</th>
                            <th class="text-end">Used</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($merchants as $rule) { ?>
                            <tr>
                                <td class="ps-3 font-monospace"><?= escapeHtml($rule['import_rule_match']) ?></td>
                                <td><?= escapeHtml($rule['vendor_name'] ?: 'A vendor since deleted') ?></td>
                                <td><?= escapeHtml($rule['category_name'] ?: '-') ?></td>
                                <td><?= escapeHtml($rule['client_name'] ?: '-') ?><?= intval($rule['import_rule_billable']) ? ' <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis fw-normal">bill on</span>' : '' ?></td>
                                <td class="text-end"><?= intval($rule['import_rule_used_count']) ?></td>
                                <td class="text-end pe-3">
                                    <a class="btn btn-sm btn-link text-danger p-0 confirm-link" data-confirm-title="Delete this rule?" title="Forget" href="post.php?expense_import_rule_delete=<?= intval($rule['import_rule_id']) ?>&amp;csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                        data-confirm-text="Lines starting &quot;<?= escapeHtml($rule['import_rule_match']) ?>&quot; are matched afresh next time."><i class="fas fa-fw fa-times"></i></a>
                                </td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } else { ?>
                <div class="itflow-asset-empty">
                    <i class="fas fa-magic fa-2x mb-2 opacity-50"></i>
                    <div>No merchants remembered yet - each statement you import teaches it.</div>
                </div>
            <?php } ?>
        </div>

        <!-- Money in - the payers -->
        <div class="tab-pane fade <?= $tab === 'in' ? 'show active' : '' ?>" id="rememberedIn" role="tabpanel">
            <div class="px-3 py-2 small text-body-secondary border-bottom">A deposit whose words start like these is matched to what was picked for it last time. Each import updates them.</div>
            <?php if ($payers) { ?>
                <div class="table-responsive" style="max-height: 28rem;">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light text-nowrap">
                        <tr>
                            <th class="ps-3">Deposit starts</th>
                            <th>It is</th>
                            <th>From</th>
                            <th class="text-end">Used</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($payers as $rule) {
                            $action = (string) $rule['import_rule_action'];
                            $from = $action === 'transfer' ? ($rule['account_name'] ?: 'An account since deleted') : ($rule['client_name'] ?: ($action === 'payment' ? 'A client since deleted' : '-')); ?>
                            <tr>
                                <td class="ps-3 font-monospace"><?= escapeHtml($rule['import_rule_match']) ?></td>
                                <td><?= escapeHtml($actions[$action] ?? $action) ?><?= $action === 'income' && $rule['category_name'] ? ' <span class="text-body-secondary">&middot; ' . escapeHtml($rule['category_name']) . '</span>' : '' ?></td>
                                <td><?= escapeHtml($from) ?></td>
                                <td class="text-end"><?= intval($rule['import_rule_used_count']) ?></td>
                                <td class="text-end pe-3">
                                    <a class="btn btn-sm btn-link text-danger p-0 confirm-link" data-confirm-title="Delete this rule?" title="Forget" href="post.php?income_import_rule_delete=<?= intval($rule['import_rule_id']) ?>&amp;csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                        data-confirm-text="Deposits starting &quot;<?= escapeHtml($rule['import_rule_match']) ?>&quot; are matched afresh next time."><i class="fas fa-fw fa-times"></i></a>
                                </td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } else { ?>
                <div class="itflow-asset-empty">
                    <i class="fas fa-magic fa-2x mb-2 opacity-50"></i>
                    <div>No payers remembered yet - each statement you import teaches it.</div>
                </div>
            <?php } ?>
        </div>

    </div>
</div>
<div class="modal-footer">
    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button>
</div>
<?php
require_once '../../../includes/modal_footer.php';
