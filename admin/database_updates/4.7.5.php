<?php

/*
 * ITFlow - Database update to version 4.7.5 (from 4.7.4)
 * Included by admin/database_updates.php - do not access directly
 *
 * The notes ITFlow wrote on a ticket by itself - "Completed Task - ...", "Undo
 * Completed Task - ...", "Marked all tasks complete", "Ticket re-assigned to
 * ...", "Ticket unassigned.", "Ticket closed." and a helper added, rebooked or
 * taken off - are now lines in its history, among the replies as the other
 * changes are. This turns the ones already there into ticket_history rows, with
 * their date and who did it, and removes the notes. A re-assign, close or helper
 * change that already has its history line, written beside the note, only loses
 * the note.
 *
 * Only a note exactly as ITFlow wrote it is moved: internal, no time on it (older
 * versions booked a minute, or a task's estimate, on some - those stay, as that
 * time may have been invoiced), not deleted, not pinned and with no files.
 *
 * Re-runnable: what it moves is gone, so a second run finds nothing.
 *
 * Quick on a large install: each batch walks the replies on from the last one (STRAIGHT_JOIN - left to itself the
 * server starts from tickets and reads every reply again for each batch), and is written in one go. 130,000 notes
 * among half a million replies took about a minute.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

// The note, as ITFlow wrote it => the history line, $1 and $2 from the note
$itflow_475_lines = [
    '/^Completed Task - (.+)$/s' => [' completed the task $1', ''],
    '/^Undo Completed Task - (.+)$/s' => [' marked the task $1 not done', ''],
    '/^Marked all tasks complete$/' => [' marked all tasks done', ''],
    '/^Marked all tasks incomplete$/' => [' marked all tasks not done', ''],
    '/^Ticket re-assigned to (.+)\.$/s' => [' assigned the ticket to $1', 'assigned the ticket to $1'],
    '/^Ticket unassigned(, pending re-assignment)?\.$/' => [' unassigned the ticket', 'assigned the ticket to No One'],
    '/^Ticket closed\.$/' => [' closed the ticket', 'closed the ticket'],
    "/^(.+) added as an additional agent - (.+)\\.$/s" => [' added $1 as an additional agent - $2', 'added $1 as an additional agent'],
    "/^(.+)'s booking changed - (.+)\\.$/s" => [' changed $1\'s booking - $2', "changed $1's booking"],
    '/^(.+) taken off the ticket\.$/s' => [' took $1 off the ticket', 'took $1 off the ticket'],
];

$itflow_475_last = 0;
do {
    $itflow_475_sql = mysqli_query($mysqli, "SELECT STRAIGHT_JOIN ticket_reply_id, ticket_reply, ticket_reply_created_at, ticket_reply_ticket_id, user_name, ticket_status_name
        FROM ticket_replies
        LEFT JOIN users ON user_id = ticket_reply_by
        JOIN tickets ON ticket_id = ticket_reply_ticket_id
        LEFT JOIN ticket_statuses ON ticket_status_id = ticket_status
        WHERE ticket_reply_id > $itflow_475_last
        AND ticket_reply_type = 'Internal'
        AND (ticket_reply_time_worked IS NULL OR ticket_reply_time_worked = '00:00:00')
        AND ticket_reply_archived_at IS NULL
        AND ticket_reply_pinned_at IS NULL
        AND (ticket_reply LIKE 'Completed Task - %' OR ticket_reply LIKE 'Undo Completed Task - %' OR ticket_reply LIKE 'Marked all tasks %'
            OR ticket_reply LIKE 'Ticket re-assigned to %' OR ticket_reply LIKE 'Ticket unassigned%' OR ticket_reply = 'Ticket closed.'
            OR ticket_reply LIKE '% added as an additional agent - %' OR ticket_reply LIKE '%''s booking changed - %' OR ticket_reply LIKE '% taken off the ticket.')
        AND NOT EXISTS (SELECT 1 FROM ticket_attachments WHERE ticket_attachment_reply_id = ticket_reply_id)
        ORDER BY ticket_reply_id
        LIMIT 500");
    $itflow_475_rows = mysqli_fetch_all($itflow_475_sql, MYSQLI_ASSOC);

    mysqli_begin_transaction($mysqli);
    foreach ($itflow_475_rows as $itflow_475_row) {
        $itflow_475_last = intval($itflow_475_row['ticket_reply_id']);
        $itflow_475_text = trim($itflow_475_row['ticket_reply']);

        foreach ($itflow_475_lines as $itflow_475_pattern => [$itflow_475_line, $itflow_475_already]) {
            if (!preg_match($itflow_475_pattern, $itflow_475_text, $itflow_475_match)) {
                continue;
            }

            // A history line is plain text - a name an older version wrote as HTML is written out
            $itflow_475_fill = function ($template) use ($itflow_475_match) {
                return preg_replace_callback('/\$([12])/', function ($slot) use ($itflow_475_match) {
                    return html_entity_decode(strip_tags($itflow_475_match[intval($slot[1])] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }, $template);
            };
            $itflow_475_ticket_id = intval($itflow_475_row['ticket_reply_ticket_id']);
            $itflow_475_at = mysqli_real_escape_string($mysqli, $itflow_475_row['ticket_reply_created_at']);

            // Written beside the note already - within two minutes of it - so only the note goes
            $itflow_475_has_line = false;
            if ($itflow_475_already !== '') {
                $itflow_475_like = mysqli_real_escape_string($mysqli, addcslashes($itflow_475_fill($itflow_475_already), '%_\\'));
                $itflow_475_has_line = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM ticket_history WHERE ticket_history_ticket_id = $itflow_475_ticket_id
                    AND ticket_history_description LIKE '%$itflow_475_like%'
                    AND ticket_history_created_at BETWEEN '$itflow_475_at' - INTERVAL 2 MINUTE AND '$itflow_475_at' + INTERVAL 2 MINUTE LIMIT 1")) > 0;
            }

            if (!$itflow_475_has_line) {
                // Who wrote it - an agent removed since, without a name - and "took the ticket" when they gave it to themselves
                $itflow_475_who = ($itflow_475_row['user_name'] ?? '') !== '' ? $itflow_475_row['user_name'] : 'An agent';
                $itflow_475_said = $itflow_475_fill($itflow_475_line);
                if ($itflow_475_said === " assigned the ticket to $itflow_475_who") {
                    $itflow_475_said = ' took the ticket';
                }
                $itflow_475_description = mb_substr($itflow_475_who . $itflow_475_said, 0, 255);
                mysqli_query($mysqli, "INSERT INTO ticket_history SET ticket_history_status = '" . mysqli_real_escape_string($mysqli, (string) $itflow_475_row['ticket_status_name']) . "',
                    ticket_history_description = '" . mysqli_real_escape_string($mysqli, $itflow_475_description) . "',
                    ticket_history_ticket_id = $itflow_475_ticket_id, ticket_history_created_at = '$itflow_475_at'");
            }
            mysqli_query($mysqli, "DELETE FROM ticket_replies WHERE ticket_reply_id = $itflow_475_last");
            break;
        }
    }
    mysqli_commit($mysqli);
} while (count($itflow_475_rows) === 500);

unset($itflow_475_lines, $itflow_475_last, $itflow_475_sql, $itflow_475_rows, $itflow_475_row, $itflow_475_text, $itflow_475_pattern, $itflow_475_line, $itflow_475_already,
    $itflow_475_match, $itflow_475_fill, $itflow_475_ticket_id, $itflow_475_at, $itflow_475_has_line, $itflow_475_like, $itflow_475_who, $itflow_475_said, $itflow_475_description);
