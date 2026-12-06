<?php

/*
 * Quick ticket - the + in the top bar (includes/top_nav.php), for a call or a
 * walk-up: a small window (agent/modals/ticket/ticket_quick.php) with the
 * client, the contact and what the issue is. Picking the contact shows their
 * tickets still open, so the same problem isn't raised twice, with "Work on
 * this one" to go to one of those instead.
 *
 * It posts New Ticket's own add_ticket (agent/post/ticket.php) with
 * quick_ticket set, so the ticket is numbered, gets its SLA, emails and
 * assignment as any other. It starts as New Ticket does: assigned to whoever
 * makes it, New, Medium, no category, billable as a new ticket starts, the
 * contact emailed - with its timer counting from when Make ticket is pressed.
 * Admin > Settings > Tickets has only the switch for the button
 * (config_quick_ticket_on, 3.7.6).
 *
 * The timer is the ticket page's own (agent/js/ticket_time_tracking.js), kept
 * in the browser. The window sends when it should count from - Make ticket
 * pressed, or the window opened, by the browser's clock - and the ticket
 * page's first load starts it from then (quickTicketTimerScript()).
 */

/** Whether the 3.7.6 update has run - the Quick tickets settings. Until it has, the button shows with the built-in ones. */
function quickTicketReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '3.7.6', '>=');
    }
    return $ready;
}

/*
 * What a quick ticket starts with - the button's switch as saved (on until the 3.7.6 update has run), the rest
 * as New Ticket starts: assign - 'me', the agent making it; status 0 - New, or Open once someone has it; billable
 * -1 - as "New tickets are billable" says; timer 'make' - from when Make ticket is pressed ('open' from when the
 * window opened, 'off' none, for the top bar's call timer).
 */
function quickTicketSettings() {
    global $mysqli;
    static $settings = null;
    if ($settings !== null) {
        return $settings;
    }
    $on = true;
    if (quickTicketReady()) {
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_quick_ticket_on FROM settings WHERE company_id = 1")) ?: [];
        $on = intval($row['config_quick_ticket_on'] ?? 1) === 1;
    }
    $settings = [
        'on' => $on,
        'assign' => 'me',
        'status' => 0,
        'priority' => 'Medium',
        'category' => 0,
        'billable' => -1,
        'timer' => 'make',
        'primary' => true,
        'open_tickets' => true,
        'email_client' => true,
    ];
    return $settings;
}

/** Whether the signed-in agent gets the button - ticketing on, Support edit (as New Ticket), and Quick tickets on. */
function quickTicketCan() {
    global $config_module_enable_ticketing, $session_user_id;
    return !empty($session_user_id) && !empty($config_module_enable_ticketing) && lookupUserPermission('module_support') >= 2 && quickTicketSettings()['on'];
}

/** Who a quick ticket goes to - the agent making it. */
function quickTicketAssignee() {
    global $session_user_id;
    return intval($session_user_id);
}

/** Whether a quick ticket starts billable - as a new ticket starts. */
function quickTicketBillable() {
    global $config_ticket_default_billable;
    return intval($config_ticket_default_billable) === 1;
}

/** What the window's "More detail" box says, as a ticket's details keep it - HTML, its lines kept. */
function quickTicketDetailsHtml($text) {
    $text = trim(str_replace("\r\n", "\n", mb_substr((string) $text, 0, 20000)));
    return $text === '' ? '' : '<p>' . nl2br(escapeHtml($text), false) . '</p>';
}

/*
 * After add_ticket made a quick ticket: a line in its history, and when its
 * timer counts from - kept for the ticket page's first load. $start is the
 * browser's clock in milliseconds.
 */
function quickTicketAfterCreate($ticket_id, $start, $paused = '', $from_call = false) {
    global $session_name;
    $ticket_id = intval($ticket_id);
    logTicketHistory($ticket_id, "$session_name raised it with Quick ticket");
    $start = (string) $start;
    $paused = (string) $paused;
    // From the top bar's timer started before there was a ticket - its time carries on here,
    // running or paused, and that timer is cleared (js/ticket_timers.js)
    if ($from_call) {
        if (preg_match('/^\d{12,14}$/', $start)) {
            $_SESSION['quick_ticket_timer'][$ticket_id] = ['start' => $start, 'call' => true];
        } elseif (preg_match('/^\d{1,7}$/', $paused)) {
            $_SESSION['quick_ticket_timer'][$ticket_id] = ['paused' => $paused, 'call' => true];
        }
        return;
    }
    if (preg_match('/^\d{12,14}$/', $start)) {
        $_SESSION['quick_ticket_timer'][$ticket_id] = $start;
    }
}

/*
 * The ticket page's first load after a quick ticket - the timer started from
 * when the window said, before agent/js/ticket_time_tracking.js reads it.
 * Only a timer that isn't there yet. '' when there's none to start.
 */
function quickTicketTimerScript($ticket_id) {
    $ticket_id = intval($ticket_id);
    $timer = $_SESSION['quick_ticket_timer'][$ticket_id] ?? '';
    if ($timer === '' || $timer === []) {
        return '';
    }
    unset($_SESSION['quick_ticket_timer'][$ticket_id]);
    // A timer started before there was a ticket: running from its start, or paused at its seconds - then cleared
    $start = is_array($timer) ? (string) ($timer['start'] ?? '') : (string) $timer;
    $paused = is_array($timer) ? (string) ($timer['paused'] ?? '') : '';
    $call = is_array($timer) && !empty($timer['call']);
    return '<script>(function () { try { var id = ' . json_encode((string) $ticket_id) . ';'
        . ' if (!localStorage.getItem(id + "-startTime") && !localStorage.getItem(id + "-pausedTime")) {'
        . ($start !== ''
            ? ' localStorage.setItem(id + "-startTime", ' . json_encode($start) . '); localStorage.setItem("ticket-timer-running-" + id, "true"); }'
            : ' localStorage.setItem(id + "-pausedTime", ' . json_encode($paused) . '); localStorage.setItem("ticket-timer-running-" + id, "false"); }')
        . ($call ? ' localStorage.removeItem("call-startTime"); localStorage.removeItem("call-pausedTime");' : '')
        . ' } catch (e) {} })();</script>';
}
