<?php

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

// The ticket, after the module and client checks - or the modal's error
$row = ticketForModal($_GET['ticket_id'] ?? 0, 2, true);
$ticket_id = intval($row['ticket_id']);

$ticket_prefix = escapeHtml($row['ticket_prefix']);
$ticket_number = intval($row['ticket_number']);
// On the agent's own clock (functions/user_timezone.php) - edit_ticket_schedule moves it back
$ticket_scheduled_for = escapeHtml(timezoneToView((string) $row['ticket_schedule']));
$ticket_onsite = intval($row['ticket_onsite']);
$client_name = escapeHtml($row['client_name']);
$client_id = intval($row['ticket_client_id']);

// Who does the work - the agents who can open this client's tickets, and whoever has it now - and for how long
$schedule_tech = intval($row['ticket_assigned_to']);
$schedule_agents = ticketMentionAgents($client_id);
$schedule_minutes = ticketScheduleMinutes($row['ticket_schedule'], $row['ticket_schedule_end'] ?? null);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title">
        <i class="fas fa-fw fa-calendar-check me-2"></i>Schedule <span class="fw-normal text-white-50 ms-1"><?= "$ticket_prefix$ticket_number" ?></span>
    </h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
        <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">

        <div class="mb-3">
            <label class="form-label">Date and time</label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-calendar-day"></i></span>
                <input type="datetime-local" class="form-control" name="book_at" id="scheduleDateTime" placeholder="Scheduled Date & Time" min="<?= substr(timezoneNow(), 0, 16) ?>" <?php if ($ticket_scheduled_for) { echo "value='$ticket_scheduled_for'"; } ?>>
            </div>
            <?= timezoneFormHint() ?>
        </div>

        <div class="row g-2 mb-3">
            <div class="col-sm-7">
                <label class="form-label">Agent</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                    <select class="form-select select2" name="book_agent" id="scheduleTech">
                        <?php if (!$schedule_tech || !isset($schedule_agents[$schedule_tech])) { ?>
                            <option value="<?= $schedule_tech ?>"><?= $schedule_tech ? escapeHtml($row['user_name']) : '- Unassigned -' ?></option>
                        <?php } ?>
                        <?php foreach ($schedule_agents as $agent) { ?>
                            <option value="<?= intval($agent['id']) ?>" data-name="<?= escapeHtml($agent['name']) ?>" <?= intval($agent['id']) === $schedule_tech ? 'selected' : '' ?><?= selectOptionData($agent['avatar'] !== '' ? ['image' => $agent['avatar']] : ['initials' => $agent['initials'], 'shape' => 'circle', 'tone' => 'secondary']) ?>><?= escapeHtml($agent['name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
            <div class="col-sm-5">
                <label class="form-label">How long</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-hourglass-half"></i></span>
                    <select class="form-select select2" name="book_minutes" id="scheduleMinutes">
                        <?php foreach (ticketScheduleLengths($schedule_minutes) as $minutes => $label) { ?>
                            <option value="<?= intval($minutes) ?>" <?= intval($minutes) === $schedule_minutes ? 'selected' : '' ?>><?= escapeHtml($label) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Visit <strong class="text-danger">*</strong></label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-map-marker-alt"></i></span>
                <select class="form-select select2" name="onsite" required>
                    <option value="0" <?php if ($ticket_onsite == 0) echo "selected"; ?>>Remote</option>
                    <option value="1" <?php if ($ticket_onsite == 1) echo "selected"; ?>>Onsite</option>
                </select>
            </div>
        </div>

        <?php if ($schedule_agents) { ?>
            <!-- What else the chosen agent has that day, so it is not booked on top of something (agent/js/ticket_schedule_modal.js) -->
            <div class="border rounded p-2 small" id="scheduleAgentDay" data-user="<?= $schedule_tech ?>" data-ticket="<?= $ticket_id ?>" data-name="<?= escapeHtml((string) $row['user_name']) ?>" hidden>
                <div class="d-flex align-items-center mb-1">
                    <span class="fw-semibold"><i class="far fa-calendar-alt fa-fw text-secondary me-1"></i><span class="js-day-title"></span></span>
                    <a class="ms-auto js-day-open" href="calendar.php"<?= moduleOn('calendar') ? '' : ' hidden' ?>>Calendar</a>
                </div>
                <div class="js-day-items"></div>
            </div>
        <?php } ?>
    </div>

    <div class="modal-footer">
    <?php if ($ticket_scheduled_for) { ?>
        <a href="post.php?cancel_ticket_schedule=<?= $ticket_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" class="btn btn-outline-danger confirm-link me-auto" data-confirm-title="Remove from the schedule?" data-confirm-text="A cancellation email goes to the assigned agent, and to the contact and CCs if client notifications are on." data-confirm-button="Remove from Schedule">
            <i class="fas fa-calendar-times me-2"></i>Remove from Schedule
        </a>
    <?php } ?>
        <button type="submit" name="edit_ticket_schedule" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>

</form>

<script src="<?= staticFileUrl('/agent/js/ticket_schedule_modal.js') ?>"></script>

<?php
require_once '../../../includes/modal_footer.php';
