<?php

/*
 * A person's timesheet details (admin/timesheet_people.php): whether they keep one, their normal week, who approves
 * it, their employee ID, pay type and hire date, and California non-exempt rules from a date. Their own time zone is
 * Your account > Preferences (and Admin > Users). Saved by edit_timesheet_person (admin/post/timesheet.php).
 */

require_once '../../includes/modal_header.php';

$user_id = intval($_GET['id'] ?? 0);
$person = timesheetUsers([$user_id], true)[$user_id] ?? null;

ob_start();

if (!$person) { ?>
    <div class="modal-body text-center text-secondary py-5">That person isn't an agent here.</div>
<?php } else {
    $details = timesheetPerson($user_id);
    $week = $details['schedule'] === '' ? null : timesheetSchedule($user_id);
    $company = timesheetCompanySchedule(); ?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-user-clock me-2"></i>Timesheet Details <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($person['user_name']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="user_id" value="<?= $user_id ?>">
    <div class="modal-body">
        <div class="form-check form-switch mb-1">
            <input class="form-check-input" type="checkbox" role="switch" name="timesheet_person_keeps" value="1" id="timesheetPersonKeeps" <?= $details['keeps'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="timesheetPersonKeeps">Keeps a timesheet</label>
        </div>
        <div class="form-text mb-3">Off for people who don't - owners, say: no timesheet, reminders or leave earned, and they're left off Team.</div>

        <label class="form-label">Normal week <span class="small text-body-secondary">- hours a day</span></label>
        <div class="d-flex flex-wrap gap-2 mb-1">
            <?php foreach (TIMESHEET_WEEKDAYS as $n => $day) { ?>
                <div class="itflow-timesheet-week-day">
                    <div class="small text-body-secondary text-center"><?= $day ?></div>
                    <input type="text" inputmode="decimal" class="form-control form-control-sm text-center" name="schedule[<?= $n ?>]" aria-label="<?= $day ?>"
                        value="<?= $week === null ? '' : timesheetHours($week[$n], false, 'decimal') ?>" placeholder="<?= timesheetHours($company[$n], false, 'decimal') ?>">
                </div>
            <?php } ?>
        </div>
        <div class="form-text mb-3">All empty is the company's week (shown faintly). Part-time? 6 a day, say, or 0 on days off.</div>

        <div class="row g-3">
            <div class="col-sm-6">
                <label class="form-label">Approves their timesheets</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                    <select class="form-select select2" name="timesheet_person_approver_id">
                        <option value="0">Anyone with Full access</option>
                        <?php foreach (timesheetUsers([], true) as $uid => $user) {
                            if ($uid !== $user_id) { ?>
                                <option value="<?= intval($uid) ?>" <?= $uid === $details['approver_id'] ? 'selected' : '' ?>><?= escapeHtml($user['user_name']) ?></option>
                            <?php }
                        } ?>
                    </select>
                </div>
                <div class="form-text">Their approver sees and corrects their timesheets too.</div>
            </div>
            <div class="col-sm-6">
                <label class="form-label">Employee ID <span class="small text-body-secondary">- for payroll</span></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-id-card"></i></span>
                    <input type="text" class="form-control" name="timesheet_person_employee_id" maxlength="50" value="<?= escapeHtml($details['employee_id']) ?>">
                </div>
            </div>
            <div class="col-sm-6">
                <label class="form-label">Pay</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-id-badge"></i></span>
                    <select class="form-select select2" name="timesheet_person_pay_type">
                        <?php foreach (TIMESHEET_PAY_TYPES as $type => $label) { ?>
                            <option value="<?= $type ?>" <?= $type === $details['pay_type'] ? 'selected' : '' ?>><?= escapeHtml($label) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
            <div class="col-sm-6">
                <label class="form-label">Hire date <span class="small text-body-secondary">- leave waiting periods, anniversaries</span></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-calendar-day"></i></span>
                    <input type="date" class="form-control" name="timesheet_person_hire_date" value="<?= escapeHtml($details['hire_date']) ?>">
                </div>
            </div>
            <div class="col-12">
                <div class="form-check form-switch mb-1">
                    <input class="form-check-input" type="checkbox" role="switch" name="timesheet_person_california" value="1" id="timesheetPersonCalifornia" <?= $details['california_from'] !== '' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="timesheetPersonCalifornia">California non-exempt rules, from</label>
                </div>
                <div class="input-group" style="max-width: 16rem">
                    <span class="input-group-text"><i class="fas fa-fw fa-calendar-check"></i></span>
                    <input type="date" class="form-control" name="timesheet_person_california_from" value="<?= escapeHtml($details['california_from'] ?: date('Y-m-d')) ?>" aria-label="California rules from">
                </div>
                <div class="form-text">They type start, meal and end times each day, say why a meal period was missed, late or short, sign their timesheet, and get California overtime, double time and premium pay. Days before the date keep their hours as they were. Never for contractors.</div>
            </div>
        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="edit_timesheet_person" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php }
require_once '../../../includes/modal_footer.php';
