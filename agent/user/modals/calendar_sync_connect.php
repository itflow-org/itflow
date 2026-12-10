<?php

/*
 * Connect your calendar (Your account > Calendar) - for a kind of calendar connected by typing its
 * sign-in here, its form (functions/calendar_sync.php): CalDAV's server, username and app password.
 * ?kind. Connecting is connect_your_calendar (agent/user/post/calendar_sync.php).
 */

require_once '../../../includes/modal_header.php';

$kind_key = (string) ($_GET['kind'] ?? '');
$kind = calendarSyncKindsReady()[$kind_key] ?? null;
if (!$kind || empty($kind['form'])) {
    exit(json_encode(['error' => 'That kind of calendar isn\'t set up - an admin sets it up in Admin > Integrations > Calendar Sync.']));
}

// Again: the account they have
$connection = calendarSyncConnection($session_user_id);
$again = $connection && $connection['calendar_connection_kind'] === $kind_key;
$values = [
    'server' => $again && $connection['calendar_connection_home'] !== '' ? preg_replace('#^(https?://[^/]+).*$#i', '$1', $connection['calendar_connection_home']) : '',
    'username' => $again ? $connection['calendar_connection_account'] : '',
    'password' => '',
];

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="<?= escapeHtml($kind['icon']) ?> fa-fw me-2"></i><?= $again ? 'Reconnect' : 'Connect' ?> <?= escapeHtml($kind['name']) ?></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="/agent/user/post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="modal-body">
        <p class="small text-body-secondary"><?= escapeHtml($kind['about']) ?> ITFlow keeps your work in your calendar, and reads your appointments as busy times.</p>
        <?php foreach ($kind['form'] as $name => $field) { ?>
            <div class="mb-3">
                <label class="form-label" for="calendarSync<?= escapeHtml(ucfirst($name)) ?>"><?= escapeHtml($field['label']) ?> <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw <?= escapeHtml($field['icon']) ?>"></i></span>
                    <input type="<?= escapeHtml($field['type']) ?>" class="form-control" id="calendarSync<?= escapeHtml(ucfirst($name)) ?>" name="calendar_sync[<?= escapeHtml($name) ?>]"
                        value="<?= escapeHtml($values[$name] ?? '') ?>" placeholder="<?= escapeHtml($field['placeholder']) ?>" maxlength="500" required
                        <?= $field['type'] === 'password' ? 'autocomplete="new-password"' : 'autocomplete="off"' ?>>
                </div>
                <?php if ($field['help'] !== '') { ?>
                    <div class="form-text"><?= escapeHtml($field['help']) ?></div>
                <?php } ?>
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="connect_your_calendar" value="<?= escapeHtml($kind_key) ?>" class="btn btn-primary fw-bold"><i class="fas fa-plug me-2"></i><?= $again ? 'Reconnect' : 'Connect' ?></button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
