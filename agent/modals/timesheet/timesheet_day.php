<?php

/*
 * A timesheet day's ticket time (functions/timesheets.php) - the tickets behind the hours filled in by
 * themselves. A ticket is named only to someone with Support access and access to its client; the rest are
 * counted, not named. Hours as logged - the timesheet rounds the day when its settings say so.
 */

require_once '../../../includes/modal_header.php';

$user_id = intval($_GET['user_id'] ?? 0);
$date = (string) ($_GET['date'] ?? '');
if (!timesheetMaySee($user_id) || !calendarIsDate($date)) {
    exit(json_encode(['error' => "You can't see that timesheet."]));
}
$rows = timesheetDayTickets($user_id, $date);
$see_tickets = moduleOn('ticketing') && lookupUserPermission('module_support') >= 1;
$rounding = timesheetSettings()['rounding'];
$hidden = 0;

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-life-ring me-2"></i>Ticket Time <span class="fw-normal text-white-50 ms-1"><?= date('l, M j', strtotime($date)) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body">
    <?php if (!$rows) { ?>
        <p class="text-body-secondary mb-0">No ticket time that day.</p>
    <?php } else { ?>
        <table class="table table-sm align-middle mb-0">
            <thead class="small text-body-secondary"><tr><th>Ticket</th><th>Client</th><th class="text-center">Billable</th><th class="text-end">Hours</th></tr></thead>
            <tbody>
                <?php foreach ($rows as $row) {
                    if (!$see_tickets || (intval($row['ticket_client_id']) && !hasClientAccess($row['ticket_client_id']))) {
                        $hidden += $row['minutes'];
                        continue;
                    } ?>
                    <tr>
                        <td><?= ticketLink($row) ?></td>
                        <td class="small"><?= escapeHtml($row['client_name'] ?: 'Internal') ?></td>
                        <td class="text-center"><?= $row['billable'] ? '<i class="fas fa-check text-success" title="Billable"></i>' : '' ?></td>
                        <td class="text-end"><?= timesheetHours($row['minutes'], false) ?></td>
                    </tr>
                <?php } ?>
                <?php if ($hidden) { ?>
                    <tr><td colspan="3" class="text-body-secondary small">Tickets you can't see</td><td class="text-end"><?= timesheetHours($hidden, false) ?></td></tr>
                <?php } ?>
            </tbody>
        </table>
        <?php if ($rounding) { ?>
            <div class="form-text">As logged - the timesheet rounds each day's ticket time to the nearest <?= intval($rounding) ?> minutes.</div>
        <?php } ?>
    <?php } ?>
</div>
<div class="modal-footer">
    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button>
</div>

<?php
require_once '../../../includes/modal_footer.php';
