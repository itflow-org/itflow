<?php

/*
 * A timesheet (functions/timesheets.php): one person's pay period, a week at a time and a row a day. A day opens on
 * the side - start, meal and end times on California rules (functions/timesheet_california.php), its ticket time with
 * when each note was worked, and hours by charge code with notes - and saves as it is typed (agent/ajax.php
 * timesheet_save_day). The rows are drawn by agent/js/timesheet.js from the page's data. Beside them: leave left
 * (functions/timesheet_leave.php), what they paid for themselves, and changes someone else made to their times.
 * Submitting, taking back, approving, sending back and reopening are agent/post/timesheet.php.
 *
 * ?user_id= someone else's (Timesheets Read, or their approver), ?start= any date in the period, or ?timesheet_id=.
 */

require_once "includes/inc_all.php";

$settings = timesheetSettings();
if (isset($_GET['timesheet_id'])) {
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT timesheet_user_id, timesheet_period_start FROM timesheets WHERE timesheet_id = " . intval($_GET['timesheet_id'])));
    [$_GET['user_id'], $_GET['start']] = $row ?: [$session_user_id, ''];
}
$user_id = intval($_GET['user_id'] ?? $session_user_id);
if (!timesheetMaySee($user_id)) {
    $user_id = intval($session_user_id);
}
$period = timesheetPeriodFromRequest($_GET['start'] ?? '', $user_id);
// The person picker: who this agent may look at (with anyone who has hours in this period), and themselves
$people = timesheetVisibleUsers($period) + array_intersect_key(timesheetUsers([$session_user_id, $user_id]), array_flip([intval($session_user_id), $user_id]));
uasort($people, function ($a, $b) {
    return strcasecmp($a['user_name'], $b['user_name']);
});
$person = $people[$user_id] ?? null;
if (!$person) { ?>
    <div class="alert alert-info"><i class="fas fa-fw fa-info-circle me-2"></i>You don't keep a timesheet<?= timesheetLevel() >= 1 || timesheetMyReports() ? ' - see your team\'s in <a href="timesheets.php" class="alert-link">Team</a>' : '' ?>.</div>
    <?php require_once "../includes/footer.php";
    exit;
}

$own = $user_id === intval($session_user_id);
$sheet = timesheetSheet($user_id, $period);
$status = $sheet['timesheet_status'];
$locked = timesheetWhyLocked($sheet);
$today = timesheetToday($user_id);
$ca = timesheetCaOn($user_id, $period['end']);
$approval = $settings['approval'];
$attest = $ca ? timesheetCaAttestation($sheet['timesheet_id']) : null;
$open = in_array($status, ['open', 'returned'], true);
$may_approve = timesheetMayApprove($user_id);
// Submitting: on California rules only the person signs and submits; otherwise they, or someone who corrects their hours
$can_submit = $approval && $locked === '' && $open && ($ca ? $own : ($own || timesheetMayCorrect($user_id)));
$can_sign = $ca && $own && $locked === '' && $open && !$approval && !$attest;
$csrf = $_SESSION['csrf_token'];
$url = function (array $p) use ($user_id) {
    return 'timesheet.php?user_id=' . $user_id . '&start=' . $p['start'];
};

// The week it opens on: this week, when the period is the current one
$weeks = timesheetWeeks($period);
$open_week = 0;
foreach ($weeks as $i => $week) {
    if ($week[0] <= $today && end($week) >= $today) {
        $open_week = $i;
    }
}
$status_text = [
    'open' => $approval ? 'Not submitted yet' : 'Saved as you go',
    'returned' => 'Sent back - see below',
    'submitted' => 'Submitted ' . ($sheet['timesheet_submitted_at'] ? date('M j, g:i A', strtotime($sheet['timesheet_submitted_at'])) : ''),
    'approved' => 'Approved by ' . ($sheet['decided_by_name'] ?: 'someone') . ($sheet['timesheet_decided_at'] ? ' on ' . date('M j', strtotime($sheet['timesheet_decided_at'])) : '')
        . ($sheet['timesheet_decision_note'] ? ' - ' . $sheet['timesheet_decision_note'] : ''),
][$status];
$zone = timezoneOwn($user_id);

$data = [
    'user_id' => $user_id, 'start' => $period['start'], 'csrf' => $csrf, 'own' => $own, 'locked' => $locked, 'ca' => $ca,
    'format' => $settings['format'], 'future' => $settings['future'], 'lost_paid' => (bool) $settings['auto_lost_paid'],
    'weeks' => $weeks, 'open_week' => $open_week, 'days' => timesheetViewDays($user_id, $period), 'codes' => timesheetViewCodes($user_id, $period),
    'answers' => TIMESHEET_CA_ANSWERS, 'problems' => $ca ? timesheetCaProblems($user_id, $period) : [], 'max_blocks' => TIMESHEET_CA_MAX_BLOCKS,
];

?>

<?= agentNavGroupTabsHtml('timesheets') ?>

<div class="itflow-timesheet" id="timesheetPage">

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <div class="me-auto min-w-0">
            <h1 class="h4 mb-1"><?= $own ? 'My Timesheet' : escapeHtml($person['user_name']) . "'s Timesheet" ?></h1>
            <div class="small text-body-secondary d-flex flex-wrap align-items-center gap-2">
                <?php if ($approval || $status === 'approved') { ?><?= timesheetBadge($status) ?><?php } ?>
                <span><?= escapeHtml($status_text) ?></span>
                <?php if ($ca) { ?><span class="badge rounded-pill bg-body-tertiary text-body border fw-normal" title="Start, meal and end times are kept; California overtime and premium pay">California non-exempt</span><?php } ?>
                <?php if ($zone !== '') { ?><span class="badge rounded-pill bg-body-tertiary text-body border fw-normal" title="Days, today and the day ticket time falls on follow this time zone"><i class="fas fa-globe-americas me-1"></i><?= escapeHtml(timezoneName($zone)) ?></span><?php } ?>
            </div>
        </div>
        <?php if (count($people) > 1) { ?>
            <div class="input-group w-auto">
                <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                <select class="form-select select2" aria-label="Whose timesheet" data-timesheet-person>
                    <?php foreach ($people as $uid => $p) { ?>
                        <option value="<?= escapeHtml('timesheet.php?user_id=' . intval($uid) . '&start=' . $period['start']) ?>" <?= $uid === $user_id ? 'selected' : '' ?>><?= escapeHtml($p['user_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
        <?php } ?>
        <div class="btn-group" role="group" aria-label="Pay period">
            <a class="btn btn-outline-secondary" href="<?= $url(timesheetPeriodShift($period, -1)) ?>" title="The period before"><i class="fas fa-chevron-left"></i></a>
            <a class="btn btn-outline-secondary fw-semibold" href="<?= $url(timesheetPeriodFor($today)) ?>" title="This period"><?= escapeHtml($period['label']) ?></a>
            <a class="btn btn-outline-secondary" href="<?= $url(timesheetPeriodShift($period, 1)) ?>" title="The period after"><i class="fas fa-chevron-right"></i></a>
        </div>
    </div>

    <?php if ($status === 'returned') { ?>
        <div class="alert alert-danger py-2"><i class="fas fa-fw fa-undo me-2"></i>Sent back by <?= escapeHtml($sheet['decided_by_name'] ?: 'someone') ?>: <?= escapeHtml($sheet['timesheet_decision_note']) ?></div>
    <?php } ?>
    <?php if ($locked !== '') { ?>
        <div class="alert alert-light border py-2 small"><i class="fas fa-fw fa-lock me-2"></i><?= escapeHtml($locked) ?></div>
    <?php } ?>

    <div class="row g-3">
        <div class="col-xl-8">
            <div id="timesheetSummary"><?= timesheetViewSummary($user_id, $period) ?></div>
            <div class="card itflow-timesheet-card">
                <div class="card-header">
                    <ul class="nav nav-pills itflow-timesheet-weeks" id="timesheetWeeks"></ul>
                </div>
                <div class="list-group list-group-flush" id="timesheetDays"></div>
                <div class="card-footer small text-body-secondary">
                    <?= $locked !== '' ? 'Click a day to see it.' : 'Click a day to fill it in - it saves as you type.' ?>
                    <?= $ca ? 'Your hours worked are your blocks of work, start to end - add another block after a meal, or for a split shift.' : '' ?>
                    <?= $settings['ticket_time'] ? 'Ticket time comes in by itself from the time worked on ticket replies.' : '' ?>
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div id="timesheetChanges"><?= timesheetCaChangesBox($user_id, $period, $own) ?></div>
            <div id="timesheetLeave"><?= leaveTimesheetBox($user_id) ?></div>
            <?= timesheetPayBackBox($user_id, $period) ?>
        </div>
    </div>

    <!-- Always in reach: whether it is saved, and what to do next -->
    <form action="post.php" method="post" autocomplete="off" id="timesheetForm" class="itflow-timesheet-bar">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="user_id" value="<?= $user_id ?>">
        <input type="hidden" name="start" value="<?= $period['start'] ?>">
        <span class="small text-body-secondary me-auto" id="timesheetSaved"><?= $locked !== '' ? '<i class="fas fa-lock me-1"></i>Read only' : '<i class="fas fa-check-circle text-success me-1"></i>All changes saved' ?></span>
        <?php if ($attest) { ?>
            <span class="small text-success d-none d-md-inline"><i class="fas fa-file-signature me-1"></i>Signed by <?= escapeHtml($attest['attestation_signature_name']) ?>, <?= date('M j, g:i A', strtotime($attest['attestation_at'])) ?></span>
        <?php } ?>
        <?php if ($approval && $own && $status === 'submitted') { ?>
            <button type="submit" name="withdraw_timesheet" value="<?= intval($sheet['timesheet_id']) ?>" class="btn btn-outline-secondary"><i class="fas fa-undo me-2"></i>Take It Back</button>
        <?php } ?>
        <?php if ($may_approve && $approval && $status === 'submitted') { ?>
            <button type="button" class="btn btn-outline-danger ajax-modal" data-modal-url="modals/timesheet/timesheet_decide.php?user_id=<?= $user_id ?>&start=<?= $period['start'] ?>&decision=return"><i class="fas fa-undo me-2"></i>Send Back</button>
        <?php } ?>
        <?php if ($may_approve && $approval && $status !== 'approved') { ?>
            <button type="button" class="btn btn-success ajax-modal" data-modal-url="modals/timesheet/timesheet_decide.php?user_id=<?= $user_id ?>&start=<?= $period['start'] ?>&decision=approve"><i class="fas fa-check me-2"></i>Approve</button>
        <?php } ?>
        <?php if ($may_approve && $status === 'approved') { ?>
            <button type="submit" name="reopen_timesheet" value="<?= intval($sheet['timesheet_id']) ?>" class="btn btn-outline-secondary confirm-link" data-confirm-title="Reopen this timesheet?" data-confirm-text="Its ticket and unaccounted time count as they are now again, and it needs approving again."><i class="fas fa-redo me-2"></i>Reopen</button>
        <?php } ?>
        <?php if ($can_submit || $can_sign) { ?>
            <button type="submit" name="timesheet_save" value="submit" class="btn btn-primary" data-timesheet-submit>
                <i class="fas <?= $ca ? 'fa-file-signature' : 'fa-paper-plane' ?> me-2"></i><?= $ca ? ($approval ? 'Sign and Submit' : 'Sign My Hours') : 'Submit for Approval' ?>
            </button>
        <?php } ?>
    </form>
    <?= ($can_submit || $can_sign) && $ca ? timesheetCaSignModal($user_id, $period, 'timesheetForm') : '' ?>

    <!-- One day, on the side -->
    <div class="offcanvas offcanvas-end itflow-timesheet-panel" tabindex="-1" id="timesheetDay" aria-labelledby="timesheetDayTitle">
        <div class="offcanvas-header border-bottom">
            <div class="me-auto">
                <h5 class="offcanvas-title mb-0" id="timesheetDayTitle"></h5>
                <div class="small text-body-secondary" data-day-sub></div>
            </div>
            <div class="btn-group btn-group-sm me-2">
                <button type="button" class="btn btn-outline-secondary" data-day-step="-1" title="The day before"><i class="fas fa-chevron-up"></i></button>
                <button type="button" class="btn btn-outline-secondary" data-day-step="1" title="The day after"><i class="fas fa-chevron-down"></i></button>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body" data-day-body></div>
        <div class="border-top px-3 py-2 d-flex align-items-center gap-2">
            <span class="small text-body-secondary me-auto" data-day-status></span>
            <span class="fw-semibold" data-day-total></span>
        </div>
    </div>

</div>

<script type="application/json" id="timesheetData"><?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<?php require_once "../includes/footer.php"; ?>
<script src="<?= staticFileUrl('/agent/js/timesheet.js') ?>"></script>
