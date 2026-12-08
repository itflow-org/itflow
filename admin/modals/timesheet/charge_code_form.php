<?php

/*
 * A charge code's fields - for charge_code_add.php and charge_code_edit.php, which set $code (the code as the form
 * starts) and $code_locked (whether it has hours on approved timesheets - then its kind and whether it's paid stay).
 * Saved by add_charge_code and edit_charge_code (admin/post/timesheet.php).
 */

isset($mysqli) || die("Direct file access is not allowed");

$code_roles = array_filter(array_map('intval', explode(',', (string) $code['charge_code_roles'])));
$roles = mysqli_fetch_all(mysqli_query($mysqli, "SELECT role_id, role_name FROM user_roles WHERE role_archived_at IS NULL ORDER BY role_name"), MYSQLI_ASSOC);

?>

<div class="mb-3">
    <label class="form-label">Name <strong class="text-danger">*</strong></label>
    <div class="input-group">
        <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
        <input type="text" class="form-control" name="charge_code_name" maxlength="100" value="<?= escapeHtml($code['charge_code_name']) ?>" placeholder="PTO, Admin, Training" required autofocus>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-sm-8">
        <label class="form-label">Kind</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
            <select class="form-select select2" name="charge_code_kind" <?= $code_locked ? 'disabled' : '' ?>>
                <?php foreach (TIMESHEET_KINDS as $kind => $label) { ?>
                    <option value="<?= $kind ?>" <?= $kind === $code['charge_code_kind'] ? 'selected' : '' ?>><?= escapeHtml($label) ?></option>
                <?php } ?>
            </select>
        </div>
        <div class="form-text">Work and lost time are hours worked; leave is time off; a break is accounted for but not worked.</div>
    </div>
    <div class="col-sm-4">
        <label class="form-label">Color</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-palette"></i></span>
            <input type="color" class="form-control form-control-color" name="charge_code_color" value="<?= escapeHtml(timesheetCodeColor($code)) ?>" aria-label="Color">
        </div>
    </div>
</div>

<div class="form-check form-switch mb-1">
    <input class="form-check-input" type="checkbox" role="switch" name="charge_code_paid" value="1" id="chargeCodePaid" <?= intval($code['charge_code_paid']) ? 'checked' : '' ?> <?= $code_locked ? 'disabled' : '' ?>>
    <label class="form-check-label" for="chargeCodePaid">Paid - counts toward paid hours</label>
</div>
<?php if ($code_locked) { ?>
    <div class="form-text mb-3"><i class="fas fa-fw fa-lock me-1"></i>It has hours on approved timesheets, which were paid as it is - so its kind and whether it's paid stay. Archive it and make a new one to change them.</div>
<?php } else { ?>
    <div class="mb-3"></div>
<?php } ?>

<div class="mb-3">
    <label class="form-label">Who can use it</label>
    <div class="input-group">
        <span class="input-group-text"><i class="fas fa-fw fa-user-shield"></i></span>
        <select class="form-select select2" name="charge_code_roles[]" multiple data-placeholder="Everyone">
            <?php foreach ($roles as $role) { ?>
                <option value="<?= intval($role['role_id']) ?>" <?= in_array(intval($role['role_id']), $code_roles, true) ? 'selected' : '' ?>><?= escapeHtml($role['role_name']) ?></option>
            <?php } ?>
        </select>
    </div>
    <div class="form-text">None picked is everyone.</div>
</div>

<div class="row g-3">
    <div class="col-sm-6">
        <label class="form-label">At most a day</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-hourglass-half"></i></span>
            <input type="text" inputmode="decimal" class="form-control" name="charge_code_daily_max" value="<?= intval($code['charge_code_daily_max']) ? timesheetHours($code['charge_code_daily_max'], true, 'decimal') : '' ?>" placeholder="No limit">
            <span class="input-group-text">hours</span>
        </div>
    </div>
    <div class="col-sm-6">
        <div class="form-check mt-sm-4">
            <input class="form-check-input" type="checkbox" name="charge_code_note_required" value="1" id="chargeCodeNote" <?= intval($code['charge_code_note_required']) ? 'checked' : '' ?>>
            <label class="form-check-label" for="chargeCodeNote">Needs a note - why time was lost, say</label>
        </div>
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="charge_code_closure_fill" value="1" id="chargeCodeClosure" <?= intval($code['charge_code_closure_fill']) ? 'checked' : '' ?>>
            <label class="form-check-label" for="chargeCodeClosure">Fill in closure days (<a href="sla.php" target="_blank">SLAs</a>) with each person's normal hours</label>
        </div>
    </div>
</div>
