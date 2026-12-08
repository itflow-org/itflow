<?php

/*
 * Admin > Settings > Timesheets - the company's rules for timesheets (functions/timesheets.php): the pay period,
 * whether timesheets are submitted and approved and when a period locks itself, reminders, how hours show, how
 * ticket time is counted, the normal week, overtime and unaccounted time, and on California rules the code time not
 * on a code goes on. Its tabs are Charge Codes, Leave Banks and People. Saved by edit_timesheet_settings
 * (admin/post/settings_timesheet.php).
 */

require_once "includes/inc_all_admin.php";

$settings = timesheetSettings();
$company_week = timesheetCompanySchedule();
$hours = function ($minutes) {
    return $minutes ? timesheetHours($minutes, true, 'decimal') : '';
};

echo settingsPageStart('timesheet');

?>

<form action="post.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?= settingsSectionStart('period', 'Pay period', 'Each person has a timesheet for each pay period. A timesheet already kept stays on its own dates when this changes - change it on the first day of a new period.') ?>
                <?= settingsSelect('config_timesheet_period', $settings['period'], TIMESHEET_PERIODS, ['icon' => 'fa-calendar-alt']) ?>
                <?= settingsInput('config_timesheet_period_anchor', $settings['anchor'], ['type' => 'date', 'icon' => 'fa-calendar-day', 'help' => 'Every two weeks: any first day of a pay period - the others follow it.']) ?>
                <?= settingsSelect('config_timesheet_week_start', $settings['week_start'], [1 => 'Monday', 7 => 'Sunday'], ['icon' => 'fa-calendar-week', 'help' => 'For the weeks on a timesheet and weekly overtime.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('approval', 'Approving and locking', 'Who approves a person\'s timesheets is set on the People tab - anyone with Full Timesheets access otherwise.') ?>
                <?= settingsSwitch('config_timesheet_approval', $settings['approval'], ['help' => 'Off, hours just count - nothing to submit, and leave is earned once a period has settled.']) ?>
                <?= settingsSelect('config_timesheet_future', $settings['future'], ['all' => 'Any code', 'leave' => 'Leave only - to book time off ahead', 'none' => 'None'], ['icon' => 'fa-forward']) ?>
                <?= settingsInput('config_timesheet_lock_days', $settings['lock_days'], ['type' => 'number', 'min' => 0, 'max' => 365, 'icon' => 'fa-lock', 'suffix' => 'days after it ends',
                    'help' => '0 never locks. After that only someone who corrects timesheets (Timesheets Modify, or their approver) can change it.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('reminders', 'Reminders', 'A notification and an email, once each - from the Timesheets cron job. People can turn theirs off in Your account > Preferences.') ?>
                <?= settingsSwitch('config_timesheet_remind_due', $settings['remind_due']) ?>
                <?= settingsInput('config_timesheet_remind_late_days', $settings['remind_late_days'], ['type' => 'number', 'min' => 0, 'max' => 60, 'icon' => 'fa-bell', 'suffix' => 'days after it ends',
                    'help' => '0 is off. With approval on.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('hours', 'Hours', 'How hours show, and a normal week - for short days, unaccounted time and filling in closure days.') ?>
                <?= settingsSelect('config_timesheet_hours_format', $settings['format'], ['decimal' => 'Decimal - 7.5', 'hm' => 'Hours and minutes - 7:30'], ['icon' => 'fa-clock', 'help' => 'Reports and exports stay decimal.']) ?>
                <?php ob_start(); ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach (TIMESHEET_WEEKDAYS as $n => $day) { ?>
                        <div class="itflow-timesheet-week-day">
                            <div class="small text-body-secondary text-center"><?= $day ?></div>
                            <input type="text" inputmode="decimal" class="form-control form-control-sm text-center<?= settingsError('config_timesheet_schedule') !== '' ? ' is-invalid' : '' ?>" name="schedule[<?= $n ?>]"
                                value="<?= $settings['schedule'] === '' ? '' : $hours($company_week[$n]) ?>"
                                placeholder="<?= $hours($company_week[$n]) ?: '0' ?>" aria-label="<?= $day ?>">
                        </div>
                    <?php } ?>
                </div>
                <?= settingsField('config_timesheet_schedule', 'Normal week <span class="small text-body-secondary">- hours a day</span>', ob_get_clean(),
                    'Empty is the business days and hours in <a href="sla.php">SLAs</a> (shown faintly). People can have their own on the People tab.', 'settings_config_timesheet_schedule') ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('ticket_time', 'Ticket time', 'The time worked on ticket replies fills itself in, on the day the work was done.') ?>
                <?= settingsSwitch('config_timesheet_ticket_time', $settings['ticket_time']) ?>
                <div data-settings-depends-on="config_timesheet_ticket_time">
                    <?= settingsSelect('config_timesheet_billable', $settings['billable'], ['all' => 'All ticket time', 'flag' => 'Tickets marked billable', 'client' => 'Every ticket for a client'], ['icon' => 'fa-dollar-sign',
                        'help' => 'For the billable share on timesheets and the Payroll report - not what is invoiced.']) ?>
                    <?= settingsSelect('config_timesheet_rounding', $settings['rounding'], [0 => 'No rounding', 6 => 'Nearest 6 minutes (0.1 h)', 15 => 'Nearest 15 minutes', 30 => 'Nearest 30 minutes'], ['icon' => 'fa-ruler']) ?>
                </div>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('overtime', 'Overtime and lost time', 'Overtime is for hourly people (People tab). On California rules, California\'s overtime applies instead.') ?>
                <?= settingsInput('config_timesheet_overtime_day', $hours($settings['ot_day']), ['inputmode' => 'decimal', 'icon' => 'fa-business-time', 'suffix' => 'h a day', 'placeholder' => 'off']) ?>
                <?= settingsInput('config_timesheet_overtime_week', $hours($settings['ot_week']), ['inputmode' => 'decimal', 'icon' => 'fa-business-time', 'suffix' => 'h a week', 'placeholder' => 'off',
                    'help' => 'Empty is no overtime. Hours past the weekly limit are counted on the day they are worked.']) ?>
                <?= settingsSwitch('config_timesheet_auto_lost', $settings['auto_lost'], ['help' => 'For days that are over - the part of the normal day not on ticket time, a code, leave or a break shows as unaccounted lost time.']) ?>
                <div data-settings-depends-on="config_timesheet_auto_lost">
                    <?= settingsSwitch('config_timesheet_auto_lost_paid', $settings['auto_lost_paid'], ['help' => 'Off, it is counted but not paid, and earns no leave.']) ?>
                </div>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('california', 'California rules', 'For the people on California non-exempt rules (People tab): their typed start and end times are the hours worked.') ?>
                <?= settingsSelect('config_timesheet_unallocated_code_id', $settings['unallocated_code'], [0 => 'Nothing - leave it as "Not on a code"'] + array_map(function ($code) {
                    return $code['charge_code_name'];
                }, timesheetUnallocatedCodes()), ['icon' => 'fa-tag', 'label' => 'Time not on a code goes on',
                    'help' => 'The time worked between their start and end that isn\'t on ticket time or a code - on a paid work or lost-time code, up to its daily limit. Approved timesheets keep the code they were approved with.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSaveBar('edit_timesheet_settings') ?>
        </div>
    </div>
</form>

<?php
require_once "../includes/footer.php";
