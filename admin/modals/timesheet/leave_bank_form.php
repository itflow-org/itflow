<?php

/*
 * A leave bank's fields - for leave_bank_add.php and leave_bank_edit.php, which set $bank (the bank as the form
 * starts). Saved by add_leave_bank and edit_leave_bank (admin/post/timesheet.php).
 */

isset($mysqli) || die("Direct file access is not allowed");

$hours = function ($minutes) {
    return $minutes === null || $minutes === '' ? '' : timesheetHours($minutes, false, 'decimal');
};
$carry = $bank['leave_bank_carryover_max'] === null ? 'all' : (intval($bank['leave_bank_carryover_max']) ? 'cap' : 'none');
// A code takes from one bank only - another bank's are named
$taken = [];
foreach (leaveBanks(true) as $other_id => $other) {
    if ($other_id !== intval($bank['leave_bank_id'] ?? 0)) {
        foreach ($other['codes'] as $code_id) {
            $taken[$code_id] = $other['leave_bank_name'];
        }
    }
}

?>

<div class="mb-3">
    <label class="form-label">Name <strong class="text-danger">*</strong></label>
    <div class="input-group">
        <span class="input-group-text"><i class="fas fa-fw fa-umbrella-beach"></i></span>
        <input type="text" class="form-control" name="leave_bank_name" maxlength="100" value="<?= escapeHtml($bank['leave_bank_name']) ?>" placeholder="PTO, Sick, Vacation" required autofocus>
    </div>
</div>

<div class="mb-3">
    <label class="form-label">Uses up hours on</label>
    <div class="input-group">
        <span class="input-group-text"><i class="fas fa-fw fa-tags"></i></span>
        <select class="form-select select2" name="leave_bank_charge_codes[]" multiple data-placeholder="Pick the charge codes">
            <?php foreach (timesheetCodes(true) as $code_id => $code) {
                if (($code['charge_code_archived_at'] !== null && !in_array($code_id, $bank['codes'], true)) || isset($taken[$code_id])) {
                    continue;
                } ?>
                <option value="<?= intval($code_id) ?>" <?= in_array($code_id, $bank['codes'], true) ? 'selected' : '' ?>><?= escapeHtml($code['charge_code_name']) ?> (<?= escapeHtml(TIMESHEET_KINDS[$code['charge_code_kind']]) ?>)</option>
            <?php } ?>
        </select>
    </div>
    <div class="form-text">Hours on these come out of it. A code belongs to one bank<?= $taken ? ' - ' . escapeHtml(implode(', ', array_unique($taken))) . ' already ' . (count(array_unique($taken)) === 1 ? 'has' : 'have') . ' some' : '' ?>.</div>
</div>

<div class="row g-3 mb-3">
    <div class="col-sm-6">
        <label class="form-label">Earned</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-seedling"></i></span>
            <select class="form-select select2" name="leave_bank_method">
                <?php foreach (LEAVE_METHODS as $method => $label) { ?>
                    <option value="<?= $method ?>" <?= $method === $bank['leave_bank_method'] ? 'selected' : '' ?>><?= escapeHtml($label) ?></option>
                <?php } ?>
            </select>
        </div>
    </div>
    <div class="col-sm-6">
        <label class="form-label">Hours earned</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-plus"></i></span>
            <input type="text" inputmode="decimal" class="form-control" name="leave_bank_rate" value="<?= $hours($bank['leave_bank_rate']) ?>" placeholder="0">
            <span class="input-group-text">h</span>
        </div>
        <div class="form-text">Each pay period, for each so many hours worked, or a year.</div>
    </div>
    <div class="col-sm-6">
        <label class="form-label">Per hours worked</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-business-time"></i></span>
            <input type="text" inputmode="decimal" class="form-control" name="leave_bank_per_worked" value="<?= intval($bank['leave_bank_per_worked']) ? $hours($bank['leave_bank_per_worked']) : '' ?>" placeholder="30">
            <span class="input-group-text">h</span>
        </div>
        <div class="form-text">Per hour worked: e.g. 1 h for every 30 h worked.</div>
    </div>
    <div class="col-sm-6">
        <label class="form-label">At most</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-arrow-up"></i></span>
            <input type="text" inputmode="decimal" class="form-control" name="leave_bank_max" value="<?= $hours($bank['leave_bank_max']) ?>" placeholder="No limit">
            <span class="input-group-text">h</span>
        </div>
        <div class="form-text">Nothing more is earned while it's full.</div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-sm-6">
        <label class="form-label">At year end</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-calendar-check"></i></span>
            <select class="form-select select2" name="leave_bank_carryover">
                <option value="all" <?= $carry === 'all' ? 'selected' : '' ?>>Keep it all</option>
                <option value="cap" <?= $carry === 'cap' ? 'selected' : '' ?>>Keep up to ...</option>
                <option value="none" <?= $carry === 'none' ? 'selected' : '' ?>>Use it or lose it</option>
            </select>
        </div>
    </div>
    <div class="col-sm-6">
        <label class="form-label">Keep up to</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-box"></i></span>
            <input type="text" inputmode="decimal" class="form-control" name="leave_bank_carryover_max" value="<?= $carry === 'cap' ? $hours($bank['leave_bank_carryover_max']) : '' ?>" placeholder="40">
            <span class="input-group-text">h</span>
        </div>
    </div>
    <div class="col-sm-6">
        <label class="form-label">The leave year starts</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-calendar-alt"></i></span>
            <select class="form-select select2" name="leave_bank_year_start">
                <option value="jan1" <?= $bank['leave_bank_year_start'] !== 'hire' ? 'selected' : '' ?>>On 1 January</option>
                <option value="hire" <?= $bank['leave_bank_year_start'] === 'hire' ? 'selected' : '' ?>>On each person's hire anniversary</option>
            </select>
        </div>
    </div>
    <div class="col-sm-6">
        <label class="form-label">Waiting period</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-hourglass-start"></i></span>
            <input type="number" min="0" max="3650" class="form-control" name="leave_bank_waiting_days" value="<?= intval($bank['leave_bank_waiting_days']) ?>">
            <span class="input-group-text">days after hire</span>
        </div>
    </div>
</div>

<div class="form-check form-switch">
    <input class="form-check-input" type="checkbox" role="switch" name="leave_bank_allow_negative" value="1" id="leaveBankNegative" <?= intval($bank['leave_bank_allow_negative']) ? 'checked' : '' ?>>
    <label class="form-check-label" for="leaveBankNegative">Can go below zero</label>
</div>
<div class="form-text">Off, hours on its codes are refused once there are none left. Each person's own rate, and adjustments, are on the People tab.</div>
