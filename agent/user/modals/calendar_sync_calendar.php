<?php

/*
 * Your account > Calendar's Change calendar - which of the account's calendars ITFlow keeps your
 * work in, for a kind that has more than one (its calendars(), functions/calendar_sync.php). Asked of
 * the server as it opens. Picking is pick_your_calendar (agent/user/post/calendar_sync.php).
 */

require_once '../../../includes/modal_header.php';

$connection = calendarSyncConnection($session_user_id);
$kind = $connection ? (calendarSyncKindsReady()[$connection['calendar_connection_kind']] ?? null) : null;
if (!$kind || empty($kind['calendars'])) {
    exit(json_encode(['error' => 'Your calendar can\'t be changed here.']));
}
try {
    $calendars = call_user_func($kind['calendars'], $connection);
} catch (Throwable $e) {
    exit(json_encode(['error' => 'Your calendars couldn\'t be listed: ' . $e->getMessage()]));
}
$current = $connection['calendar_connection_calendar'];

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-calendar-alt me-2"></i>Change Calendar</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="/agent/user/post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="modal-body">
        <label class="form-label">Keep my work in</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-calendar-alt"></i></span>
            <select class="form-select select2" name="calendar">
                <?php foreach ($calendars as $address => $name) { ?>
                    <option value="<?= escapeHtml($address) ?>" <?= $address === $current ? 'selected' : '' ?>><?= escapeHtml($name) ?></option>
                <?php } ?>
            </select>
        </div>
        <div class="form-text">The calendars of yours on <?= escapeHtml((string) parse_url($connection['calendar_connection_home'], PHP_URL_HOST)) ?> that take events. ITFlow's events move to the one you pick - taken out of the one they're in now. Busy times are read from all of your own calendars, whichever you pick.</div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="pick_your_calendar" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
