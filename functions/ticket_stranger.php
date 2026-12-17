<?php

/*
 * ITFlow - an email on a ticket from someone who isn't on it (database 4.8.2): not its contact, another of the client's
 * contacts, a CC or an agent - the client's colleague writing from another address, a second engineer at the vendor.
 *
 * Anyone can put a ticket's number in a subject, so the email parser (addReply(), cron/ticket_email_parser.php) keeps such
 * an email as an internal note marked as a stranger's: the ticket isn't reopened, nothing is passed on, and the email's
 * files aren't added. Its sender is kept with the note now (ticket_replies.ticket_reply_from_name and _from_email,
 * ticket_reply_stranger = 1), and the email itself - not where anyone can open it, beside Unprocessed Email's copies in
 * uploads/mail_unprocessed/, which the web server is kept out of - for TICKET_STRANGER_KEEP_DAYS
 * (ticket_replies.ticket_reply_held, the file's name).
 *
 * An agent who knows who it is says so on the note (agent/ticket.php, promote_ticket_reply in agent/post/ticket.php):
 *
 *   cc      one of the client's CCs - the note becomes their reply, which the client sees, as it would have been;
 *   vendor  a CC at the vendor (functions/ticket_vendor.php) - the note becomes a note from the vendor;
 *
 * either way with the email's files taken from the copy, as the parser would have, and the email itself kept with it to
 * read (Original-parsed-email.eml). Nothing is passed on or reopened - the agent is there, and does that. Not on a closed
 * ticket, nor for an email found forged, an automatic reply or one with no sender, which are never marked a stranger's.
 */

const TICKET_STRANGER_KEEP_DAYS = 30;

/** Whether the 4.8.2 update has run - ticket_replies.ticket_reply_stranger and ticket_reply_held. */
function ticketStrangerReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.8.2', '>=');
    }
    return $ready;
}

/** ticket_reply_stranger and ticket_reply_held for a SELECT on ticket_replies - 0 and NULL for every reply before the 4.8.2 update. */
function ticketStrangerColumns() {
    return ticketStrangerReady() ? 'ticket_reply_stranger, ticket_reply_held' : '0 AS ticket_reply_stranger, NULL AS ticket_reply_held';
}

/*
 * Keep a stranger's email ($path, its .eml the parser wrote) for reply $reply_id - moved beside Unprocessed Email's copies,
 * with the folder's web server lock put back if it went (as mailUnprocessedKeep() does). Its name, or '' when it couldn't be.
 */
function ticketStrangerHold($reply_id, $path) {
    global $mysqli;
    $reply_id = intval($reply_id);
    if (!ticketStrangerReady() || !$reply_id || !is_file((string) $path)) {
        return '';
    }
    $dir = dirname(__DIR__) . '/' . MAIL_UNPROCESSED_DIR;
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    if (!is_file("$dir/.htaccess")) {
        @file_put_contents("$dir/.htaccess", "Require all denied\nOptions -ExecCGI -Indexes\n<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n");
        @file_put_contents("$dir/index.php", "<?php // Silence is golden\n");
    }
    $file = 'held-' . randomString(40) . '.eml';
    if (!@rename((string) $path, "$dir/$file")) {
        return '';
    }
    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_held = '" . escapeSql($file) . "' WHERE ticket_reply_id = $reply_id");
    return $file;
}

/*
 * The files in a kept email ($raw, its MIME) as the email parser takes them - not the pictures shown in its text, already
 * the ticket's (functions/ticket_pictures.php) - [['name', 'content', 'mime'], ...], and the ones too big to take
 * [['name', 'why'], ...], as the parser names them on the ticket. The same limits as the parser's: 15 MB a file, and
 * pictures in the text up to 2 MB.
 */
function ticketStrangerFiles($raw) {
    $files = [];
    $dropped = [];
    $max_bytes = 15728640;
    $max_inline_bytes = 2097152;
    require_once dirname(__DIR__) . '/libs/vendor/autoload.php'; // ImapEngine
    try {
        $message = new \DirectoryTree\ImapEngine\FileMessage((string) $raw);
        foreach ($message->attachments() as $att) {
            $content = (string) $att->contents();
            $name = $att->filename() ?: 'attachment';
            $size = strlen($content);
            if ($size > $max_bytes) {
                $dropped[] = ['name' => $name, 'why' => round($size / 1048576, 1) . ' MB - over the ' . round($max_bytes / 1048576) . ' MB an emailed file may be'];
                continue;
            }
            // A picture shown in its text went into the note when it came - and from there the ticket's files
            if (strtolower((string) $att->contentDisposition()) === 'inline' && $att->contentId() && $content !== '' && $size <= $max_inline_bytes) {
                continue;
            }
            if ($content !== '') {
                $files[] = ['name' => $name, 'content' => $content, 'mime' => strtolower((string) $att->contentType())];
            }
        }
    } catch (\Throwable $e) {
        return [[], []];
    }
    return [$files, $dropped];
}

/*
 * Say who a stranger's email on a ticket was from (functions/ticket_vendor.php for the vendor): reply $reply_id, its
 * sender made one of the client's CCs ($as 'cc') - the note their reply - or a CC at the vendor ($as 'vendor') - a note
 * from the vendor - with the kept email's files added. Nothing is passed on, and the ticket isn't reopened.
 * ['email', 'files' => how many added, 'left_out' => names not added, 'kept' => whether the email was still kept,
 * 'answered' => whether it stopped the ticket waiting on the vendor] - or ['error' => why not].
 */
function ticketStrangerTake($reply_id, $as) {
    global $mysqli;
    $reply_id = intval($reply_id);
    $vendor = $as === 'vendor';
    if (!ticketStrangerReady() || ($vendor && !ticketVendorCcsReady())) {
        return ['error' => 'Run the database update first (Admin > Update)'];
    }
    $reply = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply_id, ticket_reply, ticket_reply_ticket_id, ticket_reply_from_email, ticket_reply_stranger, ticket_reply_held, ticket_reply_created_at
        FROM ticket_replies WHERE ticket_reply_id = $reply_id AND ticket_reply_archived_at IS NULL"));
    if (!$reply || intval($reply['ticket_reply_stranger']) !== 1) {
        return ['error' => 'That note isn\'t an email from someone who isn\'t on the ticket'];
    }
    $ticket_id = intval($reply['ticket_reply_ticket_id']);
    $ticket = ticketRow($ticket_id);
    if (!$ticket || !empty($ticket['ticket_closed_at'])) {
        return ['error' => 'The ticket is closed - a closed ticket stays as it was'];
    }
    $email = strtolower(trim((string) $reply['ticket_reply_from_email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || emailOwnAddress($email)) {
        return ['error' => 'It has no address that can be copied in'];
    }

    // Copied in - or, already a CC since, moved to the kind asked for
    if (!ticketAddCcs($ticket_id, [$email], $vendor)) {
        ticketCcSetVendor($ticket_id, $email, $vendor);
    }

    // Its files, from the kept email - as the parser takes them: the kinds tickets take, the rest named on the ticket
    $added = 0;
    $left_out = [];
    $path = trim((string) $reply['ticket_reply_held']) !== '' ? mailUnprocessedPath($reply['ticket_reply_held']) : '';
    $kept = $path !== '' && is_file($path);
    if ($kept) {
        [$files, $dropped] = ticketStrangerFiles((string) file_get_contents($path));
        $dir = dirname(__DIR__) . "/uploads/tickets/$ticket_id/";
        mkdirMissing($dir);
        foreach ($files as $file) {
            $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($extension, TICKET_ATTACHMENT_EXTENSIONS, true)) {
                $dropped[] = ['name' => $file['name'], 'why' => ticketMailFileTypeWhy($extension)];
                continue;
            }
            $saved = md5(uniqid((string) mt_rand(), true)) . '.' . $extension;
            if (file_put_contents($dir . $saved, $file['content']) === false) {
                continue;
            }
            mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = '" . escapeSql(mb_substr($file['name'], 0, 255)) . "',
                ticket_attachment_reference_name = '" . escapeSql($saved) . "', ticket_attachment_reply_id = $reply_id, ticket_attachment_ticket_id = $ticket_id");
            $added++;
        }
        // The email as it came, with it - to read, as any other email's
        $eml = 'processed-eml-' . randomString(40) . '.eml';
        if (@rename($path, $dir . $eml)) {
            mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = 'Original-parsed-email.eml', ticket_attachment_reference_name = '" . escapeSql($eml) . "',
                ticket_attachment_reply_id = $reply_id, ticket_attachment_ticket_id = $ticket_id");
        }
        ticketMailFilesLeftOut($ticket_id, $dropped);
        $left_out = array_column($dropped, 'name');
    }

    // Their reply, or the vendor's note - without the line saying it was a stranger's
    $html = (string) preg_replace('#^\s*<b>From someone who is not a contact, CC or agent[^<]*</b><br>#', '', (string) $reply['ticket_reply'], 1);
    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply = '" . mysqli_real_escape_string($mysqli, $html) . "', ticket_reply_type = '" . ($vendor ? 'Internal' : 'Client') . "',
        ticket_reply_by = 0" . ($vendor ? ticketReplyVendorSet() : '') . ", ticket_reply_stranger = 0, ticket_reply_held = NULL WHERE ticket_reply_id = $reply_id");
    // Someone at the vendor answered - the ticket no longer waits on them, when they wrote after the last email to them
    $answered = $vendor && ticketVendorWaitStop($ticket_id, $reply['ticket_reply_created_at']);
    return ['email' => $email, 'files' => $added, 'left_out' => $left_out, 'kept' => $kept, 'answered' => $answered];
}

/* The kept emails of ticket $ticket_id's notes - gone with it (ticketDeleteForGood()). */
function ticketStrangerForget($ticket_id) {
    global $mysqli;
    if (!ticketStrangerReady()) {
        return;
    }
    $sql = mysqli_query($mysqli, "SELECT ticket_reply_held FROM ticket_replies WHERE ticket_reply_ticket_id = " . intval($ticket_id) . " AND ticket_reply_held IS NOT NULL");
    while ($sql && ($row = mysqli_fetch_row($sql))) {
        $path = mailUnprocessedPath($row[0]);
        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
    }
}

/*
 * The nightly clean-up (cron/nightly_tasks.php): a stranger's email kept TICKET_STRANGER_KEEP_DAYS goes - the note stays,
 * and can still be said to be from a CC, without its files. How many went.
 */
function ticketStrangerCleanup() {
    global $mysqli;
    if (!ticketStrangerReady()) {
        return 0;
    }
    $sql = mysqli_query($mysqli, "SELECT ticket_reply_id, ticket_reply_held FROM ticket_replies
        WHERE ticket_reply_held IS NOT NULL AND ticket_reply_created_at < NOW() - INTERVAL " . TICKET_STRANGER_KEEP_DAYS . " DAY");
    $ids = [];
    while ($sql && ($row = mysqli_fetch_assoc($sql))) {
        $path = mailUnprocessedPath($row['ticket_reply_held']);
        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
        $ids[] = intval($row['ticket_reply_id']);
    }
    if ($ids) {
        mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_held = NULL WHERE ticket_reply_id IN (" . implode(',', $ids) . ")");
    }
    return count($ids);
}
