<?php

/*
 * A leave bank's history for a person (functions/timesheet_leave.php): earned, granted, carried over, adjusted
 * and used, newest first.
 */

require_once '../../../includes/modal_header.php';

$user_id = intval($_GET['user_id'] ?? 0);
$bank = leaveBanks(true)[intval($_GET['bank_id'] ?? 0)] ?? null;
if (!$bank || !timesheetMaySee($user_id)) {
    exit(json_encode(['error' => "You can't see that."]));
}
$balance = leaveBalance($user_id, $bank);
$history = leaveHistory($user_id, $bank);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-umbrella-beach me-2"></i><?= escapeHtml($bank['leave_bank_name']) ?> <span class="fw-normal text-white-50 ms-1"><?= escapeHtml(timesheetUserName($user_id)) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body">
    <p class="mb-2">
        <strong><?= timesheetHours($balance['now'], false) ?></strong> hours today<?= leaveBalanceAhead($balance) !== '' ? ', <strong>' . timesheetHours($balance['booked'], false) . '</strong> with ' . escapeHtml(leaveBalanceAhead($balance)) : '' ?>.
        <span class="small text-body-secondary d-block"><?= escapeHtml(leaveRuleText($bank, leaveRate($user_id, $bank['leave_bank_id'])['rate'])) ?><?= $bank['leave_bank_max'] !== null ? ' · at most ' . timesheetHours($bank['leave_bank_max'], false) . ' h' : '' ?></span>
    </p>
    <?php if (!$history) { ?>
        <p class="text-body-secondary mb-0">Nothing yet.</p>
    <?php } else { ?>
        <table class="table table-sm align-middle mb-0">
            <thead class="small text-body-secondary"><tr><th>Date</th><th>What</th><th class="text-end">Hours</th></tr></thead>
            <tbody>
                <?php foreach ($history as $row) { ?>
                    <tr>
                        <td class="text-nowrap"><?= date('M j, Y', strtotime($row['date'])) ?></td>
                        <td>
                            <?= escapeHtml($row['kind'] === 'used' ? 'Used' : (LEAVE_KINDS[$row['kind']] ?? $row['kind'])) ?>
                            <?php if ((string) $row['note'] !== '') { ?><span class="small text-body-secondary"> - <?= escapeHtml($row['note']) ?></span><?php } ?>
                            <?php if (!empty($row['created_by_name']) && in_array($row['kind'], ['adjust', 'start'], true)) { ?><span class="small text-body-secondary"> (<?= escapeHtml($row['created_by_name']) ?>)</span><?php } ?>
                        </td>
                        <td class="text-end <?= $row['minutes'] < 0 ? 'text-danger' : 'text-success' ?>"><?= ($row['minutes'] > 0 ? '+' : '-') . timesheetHours(abs($row['minutes']), false) ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    <?php } ?>
</div>
<div class="modal-footer">
    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button>
</div>

<?php
require_once '../../../includes/modal_footer.php';
