<?php

/*
 * Maintenance > Mail Queue - one email: where it stands, and why it last
 * failed or who cancelled it; who it is to, copied to and from; when it was queued,
 * tried, sent or given up on; its attachments and calendar file; and what it
 * says - unless it carried a link or code that opens something, cleared once it
 * has gone, or once it was queued MAIL_QUEUE_KEEP_TEXT_DAYS ago (functions/mail_queue.php). The
 * email is shown as it will arrive, in a sandboxed frame that runs nothing
 * and can't reach this page. Retry now, Cancel and Delete as on its row
 * (admin/post/mail_queue.php).
 */

require_once '../../includes/modal_header.php';

$email_id = intval($_GET['id'] ?? 0);
$row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT email_id, email_status, email_attempts, email_from, email_from_name, email_recipient, email_recipient_name, " . (ticketMailThreadReady() ? 'email_cc' : "'' AS email_cc") . ",
    email_subject, email_content, email_content = '' AS email_cleared, " . (mailQueueHasSensitive() ? 'email_sensitive' : '1 AS email_sensitive') . ",
    email_queued_at < CURDATE() - INTERVAL " . MAIL_QUEUE_KEEP_TEXT_DAYS . " DAY AS email_text_gone, email_cal_str, email_attachments, email_queued_at, email_failed_at, email_sent_at, " . mailQueueErrorColumn() . mailQueueBounceColumns() . "
    FROM email_queue WHERE email_id = $email_id LIMIT 1"));

ob_start();

if (!$row) {
    modalRefuse('That email is no longer in the queue - it may have been deleted.');
} else {
    $state = mailQueueState($row);
    $status = intval($row['email_status']);
    $tries = intval($row['email_attempts']);
    $csrf = $_SESSION['csrf_token'];
    $when = function ($datetime) {
        return $datetime ? date('M j, Y g:i A', strtotime($datetime)) : '';
    };
    $person = function ($name, $address) {
        $name = trim((string) $name);
        $address = trim((string) $address);
        if ($address === '') {
            return ($name !== '' ? escapeHtml($name) . ' ' : '') . '<span class="text-danger-emphasis">no address</span>';
        }
        if ($name === '' || strcasecmp($name, $address) === 0) {
            return escapeHtml($address);
        }
        return escapeHtml($name) . ' <span class="text-body-secondary">&lt;' . escapeHtml($address) . '&gt;</span>';
    };
    // The files attached; the pictures in its message are shown in it
    $attachments = mailQueueAttachments($row['email_attachments'])['files'];
    $has_invite = trim((string) $row['email_cal_str']) !== '';
    $content = mailQueueShowImages((string) $row['email_content'], $row['email_attachments']);
    $subject = trim((string) $row['email_subject']) !== '' ? escapeHtml($row['email_subject']) : '(no subject)';

    // How many tries, in words
    if ($tries > MAIL_QUEUE_TRIES) {
        $tries_text = 'Not tried again';
    } elseif ($status === 3) {
        $tries_text = $tries > 1 ? "Went on try $tries" : 'Went first time';
    } elseif ($tries > 0) {
        $tries_text = "$tries of " . MAIL_QUEUE_TRIES;
    } else {
        $tries_text = 'Not tried yet';
    }
    ?>

    <div class="modal-header bg-dark">
        <h5 class="modal-title"><i class="fas fa-fw fa-envelope-open me-2"></i>Email <span class="fw-normal text-white-50 ms-1"><?= $subject ?></span></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
    </div>
    <div class="modal-body" data-email-view="<?= intval($row['email_id']) ?>">

        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <span class="badge rounded-pill <?= $state['badge'] ?> fs-6" data-email-status><i class="fas fa-fw <?= $state['icon'] ?> me-1"></i><?= $state['label'] ?></span>
            <span class="text-body-secondary" title="<?= escapeHtml($state['title']) ?>"><?= escapeHtml($state['detail']) ?></span>
        </div>

        <?php if ($state['error'] !== '') { ?>
            <div class="alert <?= $state['key'] === 'cancelled' ? 'alert-secondary' : (in_array($state['key'], ['failed', 'bounced'], true) ? 'alert-danger' : 'alert-warning') ?> py-2" data-email-error>
                <?php if ($state['key'] === 'cancelled') { ?>
                    <i class="fas fa-fw fa-ban me-1"></i><?= escapeHtml($state['error']) ?>
                <?php } else { ?>
                    <div class="small fw-semibold mb-1"><i class="fas fa-fw fa-exclamation-triangle me-1"></i><?= $state['key'] === 'bounced' ? 'It went, but came back - the mail server said' : 'Why it failed' ?></div>
                    <div class="small text-break font-monospace"><?= escapeHtml($state['error']) ?></div>
                <?php } ?>
            </div>
        <?php } ?>

        <dl class="row small mb-3 itflow-mail-queue-facts">
            <dt class="col-sm-2 text-body-secondary fw-normal">To</dt>
            <dd class="col-sm-10 text-break"><?= $person($row['email_recipient_name'], $row['email_recipient']) ?></dd>
            <?php if ($cc = mailQueueCc($row['email_cc'])) { ?>
                <dt class="col-sm-2 text-body-secondary fw-normal">Cc</dt>
                <dd class="col-sm-10 text-break" data-email-cc><?= implode(', ', array_map(function ($copied) use ($person) { return $person($copied['name'], $copied['email']); }, $cc)) ?></dd>
            <?php } ?>
            <dt class="col-sm-2 text-body-secondary fw-normal">From</dt>
            <dd class="col-sm-10 text-break"><?= $person($row['email_from_name'], $row['email_from']) ?></dd>
            <dt class="col-sm-2 text-body-secondary fw-normal">Queued</dt>
            <dd class="col-sm-10"><?= escapeHtml($when($row['email_queued_at'])) ?> <span class="text-body-secondary">· #<?= intval($row['email_id']) ?></span></dd>
            <dt class="col-sm-2 text-body-secondary fw-normal">Tries</dt>
            <dd class="col-sm-10" data-email-tries><?= escapeHtml($tries_text) ?></dd>
            <?php if ($status === 3 && $row['email_sent_at']) { ?>
                <dt class="col-sm-2 text-body-secondary fw-normal">Sent</dt>
                <dd class="col-sm-10"><?= escapeHtml($when($row['email_sent_at'])) ?></dd>
            <?php } elseif ($row['email_failed_at'] && in_array($state['key'], ['retrying', 'failed', 'cancelled'], true)) { ?>
                <dt class="col-sm-2 text-body-secondary fw-normal"><?= $state['key'] === 'cancelled' ? 'Cancelled' : 'Last failed' ?></dt>
                <dd class="col-sm-10"><?= escapeHtml($when($row['email_failed_at'])) ?></dd>
            <?php } ?>
            <?php if ($attachments) { ?>
                <dt class="col-sm-2 text-body-secondary fw-normal">Attachments</dt>
                <dd class="col-sm-10" data-email-attachments>
                    <?php foreach ($attachments as $name) { ?>
                        <span class="badge rounded-pill bg-body-tertiary text-body border fw-normal me-1"><i class="fas fa-fw fa-paperclip me-1"></i><?= escapeHtml($name) ?></span>
                    <?php } ?>
                </dd>
            <?php } ?>
            <?php if ($has_invite) { ?>
                <dt class="col-sm-2 text-body-secondary fw-normal">Calendar</dt>
                <dd class="col-sm-10" data-email-invite><i class="fas fa-fw fa-calendar-plus text-body-secondary me-1"></i>A calendar file goes with it</dd>
            <?php } ?>
        </dl>

        <?php if ($content === '') { ?>
            <div class="text-center text-body-secondary border rounded py-4 px-3" data-email-cleared>
                <i class="fas fa-fw fa-eraser fa-lg mb-2 d-block"></i>
                <?php if ($status === 3 && $row['email_sensitive']) { ?>
                    What it said was cleared when it was sent - it carried a link or code that opens something, such as a shared login, an invite or a password link, so it isn't kept.
                <?php } elseif ($status === 3 && $row['email_text_gone']) { ?>
                    What it said was cleared <?= MAIL_QUEUE_KEEP_TEXT_DAYS ?> days after it was queued - the mail queue keeps who it went to and when for <?= MAIL_QUEUE_KEEP_DAYS ?> days, and what it said for <?= MAIL_QUEUE_KEEP_TEXT_DAYS ?>.
                <?php } elseif (in_array($status, [2, MAIL_QUEUE_CANCELLED], true)) { ?>
                    What it said was cleared a day after it was queued - it carried a link or code that opens something, so it isn't kept. Send a new one from where it came from.
                <?php } else { ?>
                    There is nothing in it.
                <?php } ?>
            </div>
        <?php } else { ?>
            <!-- As it will arrive - sandboxed: nothing in it runs, and it can't reach this page; its links open on their own -->
            <iframe class="itflow-mail-queue-frame w-100 border rounded" title="The email" sandbox="allow-popups allow-popups-to-escape-sandbox" data-email-frame
                srcdoc="<?= escapeHtml('<!doctype html><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="script-src \'none\'"><base target="_blank">' . $content) ?>"></iframe>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <?php if (mailQueueCan($row, 'delete')) { ?>
            <a class="btn btn-outline-danger confirm-link me-auto" href="post.php?delete_mail=<?= intval($row['email_id']) ?>&csrf_token=<?= $csrf ?>" data-email-delete
                data-confirm-title="Delete this email?" data-confirm-text="<?= $status === 3 ? 'It has been sent - this only takes it off the list.' : 'It won\'t be sent.' ?>" data-confirm-button="Delete"><i class="fas fa-fw fa-trash me-2"></i>Delete</a>
        <?php } ?>
        <?php if (mailQueueCan($row, 'retry')) { ?>
            <a class="btn btn-primary" href="post.php?retry_mail=<?= intval($row['email_id']) ?>&csrf_token=<?= $csrf ?>" title="From the start, at the next run" data-email-retry><i class="fas fa-fw fa-redo-alt me-2"></i>Retry Now</a>
        <?php } ?>
        <?php if (mailQueueCan($row, 'cancel')) { ?>
            <a class="btn btn-outline-secondary" href="post.php?cancel_mail=<?= intval($row['email_id']) ?>&csrf_token=<?= $csrf ?>" data-email-cancel><i class="fas fa-fw fa-ban me-2"></i>Cancel It</a>
        <?php } ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
    </div>
<?php }

require_once '../../../includes/modal_footer.php';
