<?php

/*
 * A person's leave (admin/timesheet_people.php, functions/timesheet_leave.php): their balances, their own rate or
 * leaving them out of a bank, hours added or taken off, and the history. Saved by edit_leave_rates, add_leave_adjustment
 * and delete_leave_adjustment (admin/post/timesheet.php).
 */

require_once '../../includes/modal_header.php';

$user_id = intval($_GET['id'] ?? 0);
$person = timesheetUsers([$user_id], true)[$user_id] ?? null;
$banks = leaveBanks();
$csrf = $_SESSION['csrf_token'];

ob_start();

if (!$person) { ?>
    <div class="modal-body text-center text-secondary py-5">That person isn't an agent here.</div>
<?php } else { ?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-umbrella-beach me-2"></i>Leave <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($person['user_name']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body">
    <?php if (!$banks) { ?>
        <p class="text-body-secondary mb-0">No leave banks yet - add them on the Leave Banks tab.</p>
    <?php } else { ?>
        <form action="post.php" method="post" autocomplete="off" class="mb-4">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="user_id" value="<?= $user_id ?>">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2">
                    <thead class="small text-body-secondary"><tr><th>Bank</th><th class="text-end">Today</th><th class="text-end">After booked</th><th style="width: 12rem">Their rate</th><th class="text-center">Left out</th></tr></thead>
                    <tbody>
                        <?php foreach ($banks as $bank_id => $bank) {
                            $rate = leaveRate($user_id, $bank_id);
                            $balance = leaveBalance($user_id, $bank); ?>
                            <tr>
                                <td><?= escapeHtml($bank['leave_bank_name']) ?><div class="small text-body-secondary"><?= escapeHtml(leaveRuleText($bank)) ?></div></td>
                                <td class="text-end fw-semibold <?= $balance['now'] < 0 ? 'text-danger' : '' ?>"><?= timesheetHours($balance['now'], false, 'decimal') ?></td>
                                <td class="text-end <?= $balance['booked'] < 0 ? 'text-danger' : '' ?>"><?= timesheetHours($balance['booked'], false, 'decimal') ?></td>
                                <td>
                                    <?php if ($bank['leave_bank_method'] !== 'none') { ?>
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text"><i class="fas fa-fw fa-plus"></i></span>
                                            <input type="text" inputmode="decimal" class="form-control" name="rates[<?= intval($bank_id) ?>]" value="<?= $rate['rate'] === null ? '' : timesheetHours($rate['rate'], false, 'decimal') ?>"
                                                placeholder="<?= timesheetHours($bank['leave_bank_rate'], false, 'decimal') ?>" aria-label="Their rate">
                                            <span class="input-group-text">h</span>
                                        </div>
                                    <?php } else { ?><span class="small text-body-tertiary">-</span><?php } ?>
                                </td>
                                <td class="text-center"><input class="form-check-input" type="checkbox" name="excluded[<?= intval($bank_id) ?>]" value="1" <?= $rate['excluded'] ? 'checked' : '' ?> aria-label="Leave them out of <?= escapeHtml($bank['leave_bank_name']) ?>"></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <button type="submit" name="edit_leave_rates" class="btn btn-sm btn-primary"><i class="fas fa-check me-2"></i>Save Rates</button>
            <span class="small text-body-secondary ms-2">Their rate takes the place of the bank's amount. Empty is the bank's.</span>
        </form>

        <h6 class="fw-semibold">Add or take off hours</h6>
        <form action="post.php" method="post" autocomplete="off" class="row g-2 align-items-end mb-4">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="user_id" value="<?= $user_id ?>">
            <div class="col-sm-4">
                <label class="form-label small">Bank</label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="fas fa-fw fa-umbrella-beach"></i></span>
                    <select class="form-select select2" name="leave_bank_id">
                        <?php foreach ($banks as $bank_id => $bank) { ?>
                            <option value="<?= intval($bank_id) ?>"><?= escapeHtml($bank['leave_bank_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
            <div class="col-sm-3">
                <label class="form-label small">Hours <strong class="text-danger">*</strong></label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="fas fa-fw fa-exchange-alt"></i></span>
                    <input type="text" class="form-control" name="hours" placeholder="16 or -4" required>
                </div>
            </div>
            <div class="col-sm-5">
                <label class="form-label small">Date <strong class="text-danger">*</strong></label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="fas fa-fw fa-calendar-day"></i></span>
                    <input type="date" class="form-control" name="date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>
            <div class="col-sm-4">
                <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="fas fa-fw fa-list"></i></span>
                    <select class="form-select select2" name="kind" aria-label="What it is">
                        <option value="adjust">Adjustment</option>
                        <option value="start">Starting balance</option>
                    </select>
                </div>
            </div>
            <div class="col-sm-5">
                <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="fas fa-fw fa-comment"></i></span>
                    <input type="text" class="form-control" name="note" maxlength="255" placeholder="Note - in their history">
                </div>
            </div>
            <div class="col-sm-3">
                <button type="submit" name="add_leave_adjustment" class="btn btn-sm btn-success w-100"><i class="fas fa-plus me-2"></i>Add</button>
            </div>
        </form>

        <h6 class="fw-semibold">History</h6>
        <?php foreach ($banks as $bank_id => $bank) {
            $history = leaveHistory($user_id, $bank, 15); ?>
            <div class="small fw-semibold mt-2"><?= escapeHtml($bank['leave_bank_name']) ?></div>
            <?php if (!$history) { ?>
                <div class="small text-body-secondary">Nothing yet.</div>
            <?php } else { ?>
                <table class="table table-sm small mb-1">
                    <?php foreach ($history as $row) { ?>
                        <tr>
                            <td class="text-nowrap" style="width: 7rem"><?= date('M j, Y', strtotime($row['date'])) ?></td>
                            <td><?= escapeHtml($row['kind'] === 'used' ? 'Used' : (LEAVE_KINDS[$row['kind']] ?? $row['kind'])) ?><?= (string) $row['note'] !== '' ? ' <span class="text-body-secondary">- ' . escapeHtml($row['note']) . '</span>' : '' ?></td>
                            <td class="text-end <?= $row['minutes'] < 0 ? 'text-danger' : 'text-success' ?>" style="width: 5rem"><?= ($row['minutes'] > 0 ? '+' : '-') . timesheetHours(abs($row['minutes']), false, 'decimal') ?></td>
                            <td style="width: 2rem">
                                <?php if (in_array($row['kind'], ['adjust', 'start'], true)) { ?>
                                    <a class="text-danger confirm-link" href="post.php?delete_leave_adjustment=<?= intval($row['leave_ledger_id']) ?>&csrf_token=<?= $csrf ?>" title="Remove"><i class="fas fa-times"></i></a>
                                <?php } ?>
                            </td>
                        </tr>
                    <?php } ?>
                </table>
            <?php } ?>
        <?php } ?>
    <?php } ?>
</div>
<div class="modal-footer">
    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button>
</div>

<?php }
require_once '../../../includes/modal_footer.php';
