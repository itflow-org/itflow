<?php

/*
 * Your account > Calendar - your own calendar kept in step with your work in ITFlow
 * (functions/calendar_sync.php): Connect signs you in to it; then how it is doing, Sync now,
 * Change calendar, Reconnect and Disconnect. The kinds of calendar an admin has set up (Admin >
 * Integrations > Calendar Sync) are offered - one signed in to on its own site (Microsoft 365)
 * straight away, one signed in to here (CalDAV) through modals/calendar_sync_connect.php; Change
 * calendar is modals/calendar_sync_calendar.php. The handlers are agent/user/post/calendar_sync.php;
 * signing in comes back to calendar_sync_return.php.
 */

require_once "includes/inc_all_user.php";

$ready_db = calendarSyncReady();
$kinds = $ready_db ? calendarSyncKinds() : [];
$ready = $ready_db ? calendarSyncKindsReady() : [];
$connection = $ready_db ? calendarSyncConnection($session_user_id) : null;
$kind = $connection ? ($kinds[$connection['calendar_connection_kind']] ?? null) : null;
$csrf = $_SESSION['csrf_token'];

// Connect, or Reconnect: straight to its sign-in, or its window
$connect_button = function ($key, array $info, $label, $class, $title) use ($csrf) {
    if (!empty($info['form'])) {
        return '<button type="button" class="btn ' . $class . ' ajax-modal" data-modal-url="modals/calendar_sync_connect.php?kind=' . escapeHtml(rawurlencode($key)) . '" title="' . escapeHtml($title) . '">'
            . '<i class="' . escapeHtml($info['icon']) . ' fa-fw me-1"></i>' . escapeHtml($label) . '</button>';
    }
    return '<form action="post.php" method="post" class="d-inline"><input type="hidden" name="csrf_token" value="' . $csrf . '">'
        . '<button type="submit" class="btn ' . $class . '" name="connect_your_calendar" value="' . escapeHtml($key) . '" title="' . escapeHtml($title) . '">'
        . '<i class="' . escapeHtml($info['icon']) . ' fa-fw me-1"></i>' . escapeHtml($label) . '</button></form>';
};

$kept = $busy = 0;
if ($connection) {
    $kept = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM calendar_sync_items WHERE sync_item_user_id = " . intval($session_user_id)))[0]);
    $busy = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM calendar_busy WHERE busy_user_id = " . intval($session_user_id)))[0]);
}

?>

<div class="card">
    <div class="card-header bg-dark">
        <h3 class="card-title"><i class="fas fa-fw fa-calendar-check me-2"></i>Calendar</h3>
    </div>
    <div class="card-body">
        <?php if (!$ready_db) { ?>
            <div class="alert alert-warning mb-0"><i class="fas fa-fw fa-exclamation-triangle me-2"></i>Calendar sync arrives with a database update - an admin runs it in Maintenance &gt; Update.</div>
        <?php } else { ?>

            <p class="mb-2">Your own calendar, kept in step with your work in ITFlow:</p>
            <ul class="mb-3">
                <li>The work booked for you on tickets - leading or helping - and the calendar entries you are on go into it, within a minute of a change. ITFlow wins: change or delete one there and it is put back - change it in ITFlow instead.</li>
                <li>Your own appointments come into ITFlow as busy times - on the calendar and Dispatch, and among the clashes when work is booked over one. Others see Busy, not what they are.</li>
                <li>Your booking emails come without the calendar file - the event is in your calendar already.</li>
            </ul>

            <?php if ($connection) {
                $error = (string) $connection['calendar_connection_error'];
                $can_sign_in = $kind && isset($ready[$connection['calendar_connection_kind']]);
                ?>
                <div class="border rounded p-3">
                    <div class="d-flex flex-wrap align-items-center gap-3">
                        <i class="<?= escapeHtml($kind['icon'] ?? 'fas fa-calendar') ?> fa-2x text-secondary"></i>
                        <div class="flex-grow-1 min-w-0">
                            <div class="fw-semibold text-truncate"><?= escapeHtml($connection['calendar_connection_account'] . ($connection['calendar_connection_home'] !== '' ? ' on ' . parse_url($connection['calendar_connection_home'], PHP_URL_HOST) : '')) ?></div>
                            <div class="small text-body-secondary"><?= escapeHtml(trim(($kind['name'] ?? '') . ($connection['calendar_connection_name'] !== '' ? ' - ' . $connection['calendar_connection_name'] : ''), ' -')) ?></div>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php if ($error === '' || $can_sign_in) { ?>
                                <a class="btn btn-outline-secondary" href="post.php?sync_your_calendar&csrf_token=<?= $csrf ?>" title="Bring it in line now, and check it for changes made there"><i class="fas fa-fw fa-sync-alt me-1"></i>Sync Now</a>
                            <?php } ?>
                            <?php if ($can_sign_in && !empty($kind['calendars']) && $error === '') { ?>
                                <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/calendar_sync_calendar.php" title="Keep your work in another of its calendars"><i class="fas fa-fw fa-exchange-alt me-1"></i>Change Calendar</button>
                            <?php } ?>
                            <?php if ($can_sign_in) { ?>
                                <?= $connect_button($connection['calendar_connection_kind'], $kind, 'Reconnect', $error !== '' ? 'btn-primary' : 'btn-outline-secondary', 'Sign in to it again') ?>
                            <?php } ?>
                            <a class="btn btn-outline-danger confirm-link" data-confirm-title="Disconnect your calendar?" href="post.php?disconnect_your_calendar&csrf_token=<?= $csrf ?>" title="ITFlow's events are taken out of it, and it is no longer synced"><i class="fas fa-fw fa-unlink me-1"></i>Disconnect</a>
                        </div>
                    </div>
                    <hr>
                    <?php if ($error !== '') { ?>
                        <div class="alert alert-danger mb-2"><i class="fas fa-fw fa-exclamation-triangle me-2"></i><?= escapeHtml($error) ?>
                            <?php if (!$can_sign_in) { ?>
                                <div class="small mt-1">An admin sets up calendar sync in Admin &gt; Integrations &gt; Calendar Sync.</div>
                            <?php } ?>
                        </div>
                    <?php } ?>
                    <div class="small text-body-secondary">
                        <?= $connection['calendar_connection_synced_at'] ? 'Last synced <span title="' . formatDateTime($connection['calendar_connection_synced_at']) . '">' . escapeHtml(timeAgo($connection['calendar_connection_synced_at'])) . '</span>' : 'Not synced yet' ?>
                        · <?= $kept ?> event<?= $kept === 1 ? '' : 's' ?> kept in it by ITFlow
                        · <?= $busy ?> appointment<?= $busy === 1 ? '' : 's' ?> read in as busy
                    </div>
                </div>

            <?php } elseif (!$ready) { ?>
                <div class="alert alert-info mb-0"><i class="fas fa-fw fa-info-circle me-2"></i>No calendar can be connected yet - an admin sets it up in Admin &gt; Integrations &gt; Calendar Sync.</div>

            <?php } else { ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($ready as $key => $info) { ?>
                        <?= $connect_button($key, $info, 'Connect ' . $info['name'], 'btn-primary', $info['about']) ?>
                    <?php } ?>
                </div>
                <div class="small text-body-secondary mt-2">If your calendar has subscribed to your ITFlow calendar link (Calendar &gt; My Calendar Link), remove that subscription once this is connected, or your work shows twice.</div>
            <?php } ?>

        <?php } ?>
    </div>
</div>

<?php
require_once "../../includes/footer.php";
