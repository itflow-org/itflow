<?php

/*
 * Your account > Preferences - how ITFlow looks and behaves for you: light
 * or dark, compact rows, the day calendars start on, your time zone, your
 * colour on the calendar, how many rows a list shows, the page you open
 * ITFlow on and whether a ticket's timer runs from opening it (functions/user.php,
 * once the 4.5.0 update has made them yours), whether you are emailed tickets
 * assigned to you and client replies on tickets you help on (once the 4.5.1
 * update has), the weekly summary for an admin (once the 4.5.2 update has made it theirs,
 * functions/weekly_summary.php), your reminders before work
 * booked for you (functions/calendar_reminders.php), and your desk phone,
 * whose calls pop up in ITFlow (functions/phone.php).
 */

require_once "includes/inc_all_user.php";

$me = userRow($session_user_id);
$calendar_first_day = intval($me['user_config_calendar_first_day']);
$per_page = intval($me['user_config_records_per_page']) ?: 10;
$compact_rows = intval($me['user_config_compact_rows'] ?? 0);
$booking_reminder = isset($me['user_config_booking_reminder']) && $me['user_config_booking_reminder'] !== null ? intval($me['user_config_booking_reminder']) : null;
$reminder_email = intval($me['user_config_reminder_email'] ?? 0);
$phone_lines = phoneSystemsExist() ? phoneLineChoices() : [];
$phone_line = phoneLineForUser(intval($session_user_id));
// Your start page and ticket timer - yours from the 4.5.0 update (functions/user.php); any page of /agent/ can be typed
$moved_ready = settingsMovedReady();
$my_moved = userMovedPreferences($session_user_id);
// The emails about your tickets - yours from the 4.5.1 update (functions/user.php)
$my_tickets = userTicketPreferences($session_user_id);
$start_pages = settingsStartPages();
if (!isset($start_pages[$my_moved['start_page']])) {
    $start_pages[$my_moved['start_page']] = $my_moved['start_page'];
}

?>

<div class="card">
    <div class="card-header bg-dark">
        <h3 class="card-title"><i class="fas fa-fw fa-sliders-h me-2"></i>Preferences</h3>
    </div>
    <form action="post.php" method="post" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

        <div class="card-body">
            <div class="row g-4">
                <div class="col-12">
                    <label class="form-label d-block">Theme</label>
                    <div class="d-flex flex-wrap gap-2" role="group" aria-label="Theme">
                        <input class="btn-check" type="radio" name="dark_mode" id="themeLight" value="0" autocomplete="off" <?= $user_config_theme_dark === 0 ? 'checked' : '' ?>>
                        <label class="btn btn-outline-secondary itflow-theme-pick" for="themeLight">
                            <span class="itflow-mode-swatch is-light" aria-hidden="true"></span><i class="fas fa-sun me-2"></i>Light
                        </label>
                        <input class="btn-check" type="radio" name="dark_mode" id="themeDark" value="1" autocomplete="off" <?= $user_config_theme_dark === 1 ? 'checked' : '' ?>>
                        <label class="btn btn-outline-secondary itflow-theme-pick" for="themeDark">
                            <span class="itflow-mode-swatch is-dark" aria-hidden="true"></span><i class="fas fa-moon me-2"></i>Dark
                        </label>
                    </div>
                </div>

                <?php if (compactRowsReady()) { ?>
                    <div class="col-12">
                        <div class="form-check form-switch">
                            <input type="hidden" name="compact_rows" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" name="compact_rows" id="compactRows" value="1" <?= $compact_rows ? 'checked' : '' ?>>
                            <label class="form-check-label" for="compactRows">Compact rows</label>
                        </div>
                        <div class="form-text">Tighter rows on lists, so more fit on screen.</div>
                    </div>
                <?php } ?>

                <div class="col-md-6">
                    <label class="form-label">Calendars start on</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-calendar-day"></i></span>
                        <select class="form-select select2" name="calendar_first_day">
                            <option value="0" <?= $calendar_first_day === 0 ? 'selected' : '' ?>>Sunday</option>
                            <option value="1" <?= $calendar_first_day === 1 ? 'selected' : '' ?>>Monday</option>
                        </select>
                    </div>
                </div>

                <div class="col-md-6">
                    <label class="form-label">Rows on a list</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-list-ol"></i></span>
                        <select class="form-select select2" name="records_per_page">
                            <?php foreach ([5, 10, 20, 50, 100, 500] as $n) { ?>
                                <option value="<?= $n ?>" <?= $per_page === $n ? 'selected' : '' ?>><?= $n ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="form-text">Also changed from the bottom of any list.</div>
                </div>

                <?php if ($moved_ready) { ?>
                    <div class="col-md-6">
                        <label class="form-label">Open ITFlow on</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-home"></i></span>
                            <select class="form-select select2" name="start_page" data-tags="true">
                                <?php foreach ($start_pages as $page => $page_name) { ?>
                                    <option value="<?= escapeHtml($page) ?>" <?= $page === $my_moved['start_page'] ? 'selected' : '' ?>><?= escapeHtml($page_name) ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="form-text">After signing in, and from the logo. Any page of ITFlow can be typed - tickets.php?status=Open, say.</div>
                    </div>
                    <?php if ($config_module_enable_ticketing) { ?>
                        <div class="col-md-6 align-self-center">
                            <div class="form-check form-switch">
                                <input type="hidden" name="timer_autostart" value="0">
                                <input class="form-check-input" type="checkbox" role="switch" name="timer_autostart" id="timerAutostart" value="1" <?= $my_moved['timer_autostart'] ? 'checked' : '' ?>>
                                <label class="form-check-label" for="timerAutostart">Start a ticket's timer when I open it</label>
                            </div>
                            <div class="form-text">Rather than when you press start. A reply or note puts the time on the ticket and stops it.</div>
                        </div>
                    <?php } ?>
                <?php } ?>

                <?php if ($config_module_enable_ticketing && userTicketPreferencesReady()) { ?>
                    <div class="col-md-6 align-self-center">
                        <div class="form-check form-switch">
                            <input type="hidden" name="notify_assigned_email" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" name="notify_assigned_email" id="notifyAssignedEmail" value="1" <?= $my_tickets['assigned_email'] ? 'checked' : '' ?>>
                            <label class="form-check-label" for="notifyAssignedEmail">Email me tickets assigned to me</label>
                        </div>
                        <div class="form-text">When someone else assigns you one, or several at once. It always comes as a notification.</div>
                    </div>
                    <?php if (ticketHelpersReady()) { ?>
                        <div class="col-md-6 align-self-center">
                            <div class="form-check form-switch">
                                <input type="hidden" name="notify_helper_replies" value="0">
                                <input class="form-check-input" type="checkbox" role="switch" name="notify_helper_replies" id="notifyHelperReplies" value="1" <?= $my_tickets['helper_replies'] ? 'checked' : '' ?>>
                                <label class="form-check-label" for="notifyHelperReplies">Email me client replies on tickets I help on</label>
                            </div>
                            <div class="form-text">On a ticket that is yours, you always get them.</div>
                        </div>
                    <?php } ?>
                <?php } ?>

                <?php if (!empty($session_is_admin) && weeklySummaryPersonalReady()) { ?>
                    <div class="col-12" data-weekly-summary>
                        <div class="form-check form-switch">
                            <input type="hidden" name="weekly_summary" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" name="weekly_summary" id="weeklySummary" value="1" <?= weeklySummaryFor($session_user_id) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="weeklySummary">Email me the weekly summary</label>
                        </div>
                        <div class="form-text">
                            Early each Monday: how the last week went beside the week before - tickets opened and resolved, SLAs missed, ratings, time logged, new clients, what was invoiced and paid - and what needs a look.
                            <?php if (empty($config_smtp_provider)) { ?>
                                <span class="text-warning-emphasis">Mail sending is off, so it can't go yet.</span>
                            <?php } else { ?>
                                <button type="submit" form="weeklySummaryNow" class="btn btn-link btn-sm p-0 align-baseline" data-weekly-now>Send me one now</button> to see what it looks like.
                            <?php } ?>
                        </div>
                    </div>
                <?php } ?>

                <?= timezoneField($session_user_id, 'col-12') ?>

                <?= calendarAgentColorField($session_user_id, 'col-12', true) ?>

                <?php if (calendarRemindersReady()) { ?>
                    <div class="col-md-6">
                        <label class="form-label">Remind me before work booked for me</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-bell"></i></span>
                            <select class="form-select" name="booking_reminder">
                                <?= calendarReminderOptions($booking_reminder) ?>
                            </select>
                        </div>
                        <div class="form-text">Visits and calls booked on tickets assigned to you. Each event on the calendar has its own reminder.</div>
                    </div>
                    <div class="col-md-6 align-self-center">
                        <div class="form-check form-switch">
                            <input type="hidden" name="reminder_email" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" name="reminder_email" id="reminderEmail" value="1" <?= $reminder_email ? 'checked' : '' ?>>
                            <label class="form-check-label" for="reminderEmail">Email me reminders too</label>
                        </div>
                        <div class="form-text">They always come as a notification.</div>
                    </div>
                <?php } ?>

                <?php if (phoneSystemsExist()) { ?>
                    <div class="col-md-6">
                        <label class="form-label">My desk phone</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-phone"></i></span>
                            <select class="form-select select2" name="phone_line">
                                <option value="">- None -</option>
                                <?php if ($phone_line !== '' && !isset($phone_lines[$phone_line])) { ?>
                                    <option value="<?= escapeHtml($phone_line) ?>" selected><?= escapeHtml($phone_line) ?></option>
                                <?php } ?>
                                <?php foreach ($phone_lines as $line => [$label, $about]) { ?>
                                    <option value="<?= escapeHtml($line) ?>" <?= $line === $phone_line ? 'selected' : '' ?><?= selectOptionData(['description' => $about]) ?>><?= escapeHtml($label) ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="form-text">Calls on it pop up with who's calling, their client and open tickets, wherever you are in ITFlow.</div>
                    </div>
                <?php } ?>
            </div>
        </div>
        <div class="card-footer">
            <button type="submit" name="edit_your_user_preferences" class="btn btn-primary"><i class="fas fa-check me-2"></i>Save</button>
        </div>
    </form>
</div>

<?php if (!empty($session_is_admin) && weeklySummaryPersonalReady()) { ?>
    <!-- The weekly summary for the last seven days, now, to you -->
    <form id="weeklySummaryNow" action="post.php" method="post" hidden>
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
        <input type="hidden" name="send_weekly_summary_now" value="1">
    </form>
<?php } ?>

<?php
require_once "../../includes/footer.php";
