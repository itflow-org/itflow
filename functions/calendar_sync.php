<?php

/*
 * ITFlow - calendar sync (database 4.6.6, 4.6.7): each agent's own calendar kept in step with their work in
 * ITFlow. They connect it under Account > Calendar (agent/user/user_calendar.php); an admin sets up
 * the kinds of calendar that can be connected under Admin > Integrations > Calendar Sync
 * (admin/settings_calendar_sync.php).
 *
 * What goes into it is what ITFlow's calendar shows as theirs: the work booked for them on tickets,
 * as the lead or helping, and the calendar entries they are on - or made, with no agent on them -
 * each an event of its own; a repeating entry, one for each time it comes round, up to
 * CALENDAR_SYNC_AHEAD_DAYS ahead. ITFlow wins: an event changed or deleted in the calendar is put
 * back, at the next check (every CALENDAR_SYNC_CHECK_MINUTES). A change in ITFlow goes within a
 * minute (cron/calendar_sync.php). One gone by - ended more than CALENDAR_SYNC_PAST_DAYS ago - is
 * left in the calendar as a record and no longer followed. calendar_sync_items keeps, for each
 * event ITFlow keeps there, what it was made from.
 *
 * The other way, the agent's own appointments come in as busy times (calendar_busy), read every
 * CALENDAR_SYNC_BUSY_MINUTES from CALENDAR_SYNC_PAST_DAYS back to CALENDAR_SYNC_AHEAD_DAYS ahead:
 * on the calendar and Dispatch beside their bookings, and among the clashes said when work is
 * booked over one. The agent sees their own appointments' subjects, everyone else Busy - and a
 * private one is Busy to them too, as its subject isn't kept.
 *
 * With their calendar synced, an agent isn't sent the calendar file with the emails about work
 * booked for them - the event is in their calendar already (calendarSyncOn()); a cancellation
 * still carries it. An invitation ITFlow emailed for a booking or an entry the sync keeps - sent
 * before they connected, or while the sync was failing, or to them as a watcher - is taken out of
 * their calendar, so it isn't there twice.
 *
 * A kind of calendar is an array (calendarSyncKinds()) - its own file does the talking
 * (functions/calendar_sync_microsoft.php, functions/calendar_sync_caldav.php):
 *   name, icon, about   - "Microsoft 365", its icon, and a line on what it is
 *   ready               - fn(): whether an admin has set it up
 *   sign_in             - fn(state, PKCE challenge): where to send the agent to sign in, for a kind
 *                         they sign in to on its own site
 *   form                - or the fields they type their sign-in into, in the Connect window: name =>
 *                         [label, icon, type, placeholder, help]
 *   connect             - fn(given): ['account', 'name', 'secret', 'token', 'expires', 'calendar',
 *                         'home'] - the account, from the code they came back with (['code',
 *                         'verifier']) or the form, and the calendar picked before when connecting
 *                         again ('calendar'); calendar and home are where its events go and where
 *                         its calendars are, '' for its main ones
 *   calendars           - optional fn(connection): [address => name] - the calendars of the account
 *                         ITFlow's events can go in, for the agent to pick one
 *   put                 - fn(connection, event, remote id or '', item key): ['id', 'etag'] - the event
 *                         made, or changed (made again when it was deleted there)
 *   delete              - fn(connection, remote id, etag): it is gone - one gone already is fine
 *   get                 - fn(connection, [key => remote id]): [key => the event as it is there now, or
 *                         null when it is gone] - leaving out any it couldn't say
 *   busy                - fn(connection, from, to): the calendar's events then, each ['id', 'uid',
 *                         'title', 'start', 'end', 'all_day', 'private', 'show_as', 'cancelled', 'ours']
 * An event is ['title', 'start', 'end', 'all_day', 'location', 'description'] - its times on ITFlow's
 * clock, 'Y-m-d H:i:s', or for an all-day one its first day and the day after its last, 'Y-m-d'.
 * show_as is busy, tentative, oof, free or workingelsewhere; ours says the event carries ITFlow's
 * mark. A connector says what went wrong by throwing, in words the agent can act on.
 */

/** How far back events are kept in step, and busy times read. */
const CALENDAR_SYNC_PAST_DAYS = 7;

/** How far ahead a repeating entry's times, and busy times, go. */
const CALENDAR_SYNC_AHEAD_DAYS = 56;

/** How often the calendar is checked for ITFlow's events changed or deleted there - and, after a failure, tried again. */
const CALENDAR_SYNC_CHECK_MINUTES = 15;

/** How often the agent's appointments are read in as busy times. */
const CALENDAR_SYNC_BUSY_MINUTES = 5;

/** Appointments that are clashes - the rest are on the calendar, not in the way. */
const CALENDAR_SYNC_BUSY_KINDS = ['busy', 'tentative', 'oof'];

/** Whether the 4.6.6 update has run. */
function calendarSyncReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.6.6', '>=');
    }
    return $ready;
}

/** The kinds of calendar an agent can connect - kind => what it is. */
function calendarSyncKinds() {
    return [
        'microsoft' => calendarSyncMicrosoftKind(),
        'caldav' => calendarSyncCaldavKind(),
    ];
}

/** The kinds an admin has set up. */
function calendarSyncKindsReady() {
    if (!calendarSyncReady()) {
        return [];
    }
    return array_filter(calendarSyncKinds(), function ($kind) {
        return call_user_func($kind['ready']);
    });
}

/** An agent's connection, or null. */
function calendarSyncConnection($user_id) {
    global $mysqli;
    if (!calendarSyncReady()) {
        return null;
    }
    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM calendar_connections WHERE calendar_connection_user_id = " . intval($user_id))) ?: null;
}

/**
 * Whether an agent's calendar is synced and working - their bookings are in it already, so the
 * emails about them go without the calendar file. Once a request.
 */
function calendarSyncOn($user_id) {
    global $mysqli;
    static $on = [];
    $user_id = intval($user_id);
    if (!isset($on[$user_id])) {
        $on[$user_id] = false;
        if ($user_id && calendarSyncReady()) {
            $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT calendar_connection_kind FROM calendar_connections
                WHERE calendar_connection_user_id = $user_id AND calendar_connection_error IS NULL AND COALESCE(calendar_connection_secret, '') <> ''"));
            $on[$user_id] = $row && isset(calendarSyncKindsReady()[$row['calendar_connection_kind']]);
        }
    }
    return $on[$user_id];
}

/** Whether anyone's calendar is connected - for the Busy times calendar source. Once a request. */
function calendarSyncAnyone() {
    global $mysqli;
    static $anyone = null;
    if ($anyone === null) {
        $anyone = calendarSyncReady() && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM calendar_connections
            JOIN users ON user_id = calendar_connection_user_id AND user_archived_at IS NULL LIMIT 1")) > 0;
    }
    return $anyone;
}

/** ITFlow's address (config.php's), for links in the events and the sign-in's return. */
function calendarSyncBaseUrl() {
    global $config_base_url;
    return 'https://' . rtrim(preg_replace('#^[a-z]+://#i', '', (string) $config_base_url), '/');
}

/** Where a calendar's sign-in comes back to - the address to give its app. */
function calendarSyncReturnUrl() {
    return calendarSyncBaseUrl() . '/agent/user/calendar_sync_return.php';
}

/** A sealed secret of a connection - '' when it can't be read (config.php's key changed). */
function calendarSyncSecret($stored) {
    return secretOpen((string) $stored, 'calendar_sync');
}

/** A secret sealed with this install's key - as typed on an install without one, which reads either. */
function calendarSyncSeal(#[\SensitiveParameter] $plain) {
    $plain = (string) $plain;
    return $plain === '' ? '' : (secretSeal($plain, 'calendar_sync') ?: $plain);
}

/**
 * An HTTP call for a connector: an array $body goes as a form, a string as it is; $options are curl's,
 * added. ['status', 'json', 'body', 'headers' (lower-case name => value), 'error'].
 */
function calendarSyncHttp($method, $url, array $headers = [], $body = null, array $options = []) {
    $ch = curl_init($url);
    $response_headers = [];
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS | CURLPROTO_HTTP);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$response_headers) {
        if (strpos($line, ':') !== false) {
            [$name, $value] = explode(':', $line, 2);
            $response_headers[strtolower(trim($name))] = trim($value);
        }
        return strlen($line);
    });
    if (is_array($body)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($body, '', '&'));
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    } elseif (is_string($body)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $status = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'json' => is_array($json) ? $json : [], 'body' => is_string($raw) ? $raw : '', 'headers' => $response_headers, 'error' => $error];
}

/** Run $work holding the agent's sync lock - connecting, disconnecting and syncing never overlap. */
function calendarSyncWithLock($user_id, callable $work) {
    global $mysqli;
    $lock = 'itflow_calendar_sync_' . intval($user_id);
    $got = mysqli_fetch_row(mysqli_query($mysqli, "SELECT GET_LOCK('$lock', 20)"));
    if (intval($got[0] ?? 0) !== 1) {
        throw new RuntimeException('The calendar is syncing just now - try again in a moment.');
    }
    try {
        return $work();
    } finally {
        mysqli_query($mysqli, "DO RELEASE_LOCK('$lock')");
    }
}

/*
 * ---------- connecting ----------
 */

/** Where to send an agent to connect a calendar of this kind - the state and PKCE verifier wait in their session. */
function calendarSyncSignInUrl($kind_key) {
    $kind = calendarSyncKindsReady()[$kind_key] ?? null;
    if (!$kind || empty($kind['sign_in'])) {
        throw new RuntimeException('That kind of calendar isn\'t set up - an admin sets it up in Admin > Integrations > Calendar Sync.');
    }
    $state = bin2hex(random_bytes(16));
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $_SESSION['calendar_sync_sign_in'] = ['kind' => $kind_key, 'state' => $state, 'verifier' => $verifier, 'at' => time()];
    return call_user_func($kind['sign_in'], $state, $challenge);
}

/**
 * The agent's connection made, or made again, from what connecting gave - the code they came back
 * with from signing in (['code', 'verifier']), or the Connect window's form. Another account or
 * calendar than before starts afresh: ITFlow's events are taken out of the other one, while it can
 * still be reached. Throws with what went wrong.
 */
function calendarSyncConnect($user_id, $kind_key, array $given) {
    global $mysqli;
    $user_id = intval($user_id);
    $kind = calendarSyncKindsReady()[$kind_key] ?? null;
    if (!$kind) {
        throw new RuntimeException('That kind of calendar is no longer set up - ask an admin (Admin > Integrations > Calendar Sync).');
    }
    // Connecting again keeps the calendar picked, when the account has it
    $now = calendarSyncConnection($user_id);
    if ($now && $now['calendar_connection_kind'] === $kind_key) {
        $given['calendar'] = $now['calendar_connection_calendar'];
    }
    $account = call_user_func($kind['connect'], $given) + ['calendar' => '', 'home' => '', 'token' => '', 'expires' => 0];

    return calendarSyncWithLock($user_id, function () use ($mysqli, $user_id, $kind_key, $account) {
        $old = calendarSyncConnection($user_id);
        if ($old && ($old['calendar_connection_kind'] !== $kind_key || strcasecmp($old['calendar_connection_account'], $account['account']) !== 0
            || $old['calendar_connection_home'] !== $account['home'] || $old['calendar_connection_calendar'] !== $account['calendar'])) {
            calendarSyncTakeOut($old, calendarSyncKindsReady()[$old['calendar_connection_kind']] ?? null);
            mysqli_query($mysqli, "DELETE FROM calendar_busy WHERE busy_user_id = $user_id");
        }
        $set = "calendar_connection_kind = '" . escapeSql($kind_key) . "', calendar_connection_account = '" . escapeSql(mb_substr($account['account'], 0, 255)) . "',
            calendar_connection_name = '" . escapeSql(mb_substr($account['name'], 0, 200)) . "', calendar_connection_calendar = '" . escapeSql($account['calendar']) . "',
            calendar_connection_home = '" . escapeSql($account['home']) . "',
            calendar_connection_secret = '" . escapeSql(calendarSyncSeal($account['secret'])) . "', calendar_connection_token = '" . escapeSql(calendarSyncSeal($account['token'])) . "',
            calendar_connection_token_expires_at = " . (intval($account['expires']) ? "'" . date('Y-m-d H:i:s', intval($account['expires'])) . "'" : 'NULL') . ", calendar_connection_signature = '',
            calendar_connection_checked_at = NULL, calendar_connection_busy_at = NULL, calendar_connection_error = NULL, calendar_connection_failed_at = NULL";
        mysqli_query($mysqli, "INSERT INTO calendar_connections SET calendar_connection_user_id = $user_id, $set, calendar_connection_created_at = NOW() ON DUPLICATE KEY UPDATE $set");
        return calendarSyncConnection($user_id);
    });
}

/**
 * Put ITFlow's events in another of the agent's calendars ($address, from the kind's calendars()):
 * they are taken out of the one they are in, and made again in the new one at the next sync.
 * Returns how many couldn't be taken out.
 */
function calendarSyncPickCalendar($user_id, $address) {
    global $mysqli;
    $user_id = intval($user_id);
    $connection = calendarSyncConnection($user_id);
    $kind = $connection ? (calendarSyncKindsReady()[$connection['calendar_connection_kind']] ?? null) : null;
    if (!$kind || empty($kind['calendars'])) {
        throw new RuntimeException('This calendar can\'t be changed here.');
    }
    $calendars = call_user_func($kind['calendars'], $connection);
    if (!isset($calendars[$address])) {
        throw new RuntimeException('That calendar isn\'t one ITFlow can put events in - pick another.');
    }
    if ($address === $connection['calendar_connection_calendar']) {
        return 0;
    }
    return calendarSyncWithLock($user_id, function () use ($mysqli, $user_id, $connection, $kind, $address, $calendars) {
        $left = calendarSyncTakeOut($connection, $kind);
        mysqli_query($mysqli, "UPDATE calendar_connections SET calendar_connection_calendar = '" . escapeSql($address) . "',
            calendar_connection_name = '" . escapeSql(mb_substr($calendars[$address], 0, 200)) . "', calendar_connection_signature = '',
            calendar_connection_checked_at = NULL, calendar_connection_busy_at = NULL WHERE calendar_connection_user_id = $user_id");
        return $left;
    });
}

/**
 * Take ITFlow's events out of the agent's calendar while it can be reached - for up to 25 seconds -
 * and forget them. Returns how many were left there.
 */
function calendarSyncTakeOut(array $connection, ?array $kind) {
    global $mysqli;
    $user_id = intval($connection['calendar_connection_user_id']);
    $items = [];
    $sql = mysqli_query($mysqli, "SELECT sync_item_remote_id, sync_item_etag FROM calendar_sync_items WHERE sync_item_user_id = $user_id");
    while ($row = mysqli_fetch_assoc($sql)) {
        $items[] = $row;
    }
    $left = count($items);
    if ($kind && calendarSyncSecret($connection['calendar_connection_secret']) !== '') {
        $until = time() + 25;
        foreach ($items as $item) {
            if (time() > $until) {
                break;
            }
            try {
                call_user_func($kind['delete'], $connection, $item['sync_item_remote_id'], $item['sync_item_etag']);
                $left--;
            } catch (Throwable $e) {
                // Left there - said how many
            }
        }
    }
    mysqli_query($mysqli, "DELETE FROM calendar_sync_items WHERE sync_item_user_id = $user_id");
    return $left;
}

/**
 * Disconnect an agent's calendar: the events ITFlow kept in it are taken out while it can still
 * reach it, then all of it is forgotten. Returns how many events were left there.
 */
function calendarSyncDisconnect($user_id) {
    global $mysqli;
    $user_id = intval($user_id);
    return calendarSyncWithLock($user_id, function () use ($mysqli, $user_id) {
        $connection = calendarSyncConnection($user_id);
        $left = $connection ? calendarSyncTakeOut($connection, calendarSyncKindsReady()[$connection['calendar_connection_kind']] ?? null) : 0;
        mysqli_query($mysqli, "DELETE FROM calendar_busy WHERE busy_user_id = $user_id");
        mysqli_query($mysqli, "DELETE FROM calendar_connections WHERE calendar_connection_user_id = $user_id");
        return $left;
    });
}

/** Keep a problem on the connection - shown on Account > Calendar - and when, to wait before trying again. */
function calendarSyncFailed($user_id, $error) {
    global $mysqli;
    mysqli_query($mysqli, "UPDATE calendar_connections SET calendar_connection_error = '" . escapeSql(mb_substr((string) $error, 0, 1000)) . "',
        calendar_connection_failed_at = NOW() WHERE calendar_connection_user_id = " . intval($user_id));
}

/*
 * ---------- what goes in the calendar ----------
 */

/**
 * The events an agent's calendar should have - item key => ['event', 'hash', 'ends']: their bookings
 * (ticket-<id>), and their calendar entries (event-<id>, and a repeating one's times
 * event-<id>-<YmdHi>), none ended before CALENDAR_SYNC_PAST_DAYS ago.
 */
function calendarSyncWanted($user_id) {
    global $mysqli;
    $user_id = intval($user_id);
    $from = date('Y-m-d 00:00:00', strtotime('-' . CALENDAR_SYNC_PAST_DAYS . ' days'));
    $ahead = date('Y-m-d 23:59:59', strtotime('+' . CALENDAR_SYNC_AHEAD_DAYS . ' days'));
    $base = calendarSyncBaseUrl();
    $want = [];
    $add = function ($key, array $event) use (&$want) {
        $want[$key] = ['event' => $event, 'hash' => sha1(json_encode($event)), 'ends' => strlen($event['end']) === 10 ? $event['end'] . ' 00:00:00' : $event['end']];
    };

    // Their bookings, leading and helping - at the lead's time or their own (functions/ticket_helpers.php)
    $end_sql = ticketScheduleEndReady() ? 'IF(ticket_schedule_end > ticket_schedule, ticket_schedule_end, NULL)' : 'NULL';
    $columns = "tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_onsite, ticket_client_id, client_name, contact_name, contact_phone, contact_mobile,
        location_name, location_address, location_city, location_state, location_zip, lead.user_name AS lead_name";
    $joins = "LEFT JOIN clients ON client_id = ticket_client_id
        LEFT JOIN contacts ON contact_id = ticket_contact_id
        LEFT JOIN locations ON location_id = IF(ticket_location_id > 0, ticket_location_id, " . contactOnlyLocationSql() . ")
        LEFT JOIN users lead ON lead.user_id = ticket_assigned_to";
    $queries = ["SELECT $columns, ticket_schedule AS start, $end_sql AS end, 0 AS helping FROM tickets $joins
        WHERE ticket_assigned_to = $user_id AND ticket_schedule IS NOT NULL AND ticket_archived_at IS NULL
        AND COALESCE($end_sql, DATE_ADD(ticket_schedule, INTERVAL " . intval(CALENDAR_TICKET_MINUTES) . " MINUTE)) >= '$from'"];
    if (ticketHelpersReady()) {
        $queries[] = "SELECT $columns, " . TICKET_HELPER_START_SQL . " AS start, " . TICKET_HELPER_END_SQL . " AS end, 1 AS helping FROM ticket_helpers th
            JOIN tickets ON tickets.ticket_id = th.ticket_id $joins
            WHERE th.user_id = $user_id AND th.user_id <> ticket_assigned_to AND ticket_archived_at IS NULL AND " . TICKET_HELPER_START_SQL . " IS NOT NULL
            AND COALESCE(" . TICKET_HELPER_END_SQL . ", DATE_ADD(" . TICKET_HELPER_START_SQL . ", INTERVAL " . intval(CALENDAR_TICKET_MINUTES) . " MINUTE)) >= '$from'";
    }
    foreach ($queries as $query) {
        $sql = mysqli_query($mysqli, $query);
        while ($row = mysqli_fetch_assoc($sql)) {
            $onsite = intval($row['ticket_onsite']) === 1;
            $where = calendarWhereText($row);
            $phone = $row['contact_mobile'] ?: $row['contact_phone'];
            $lines = ['Ticket ' . ticketReference($row) . ' in ITFlow: ' . "$base/agent/" . ticketUrl($row['ticket_id'], $row['ticket_client_id'])];
            if ((string) $row['client_name'] !== '') {
                $lines[] = 'Client: ' . $row['client_name'];
            }
            if ((string) $row['contact_name'] !== '') {
                $lines[] = 'Contact: ' . $row['contact_name'] . ($phone ? " - $phone" : '');
            }
            if (intval($row['helping']) && (string) $row['lead_name'] !== '') {
                $lines[] = 'Helping ' . $row['lead_name'];
            }
            $lines[] = '';
            $lines[] = 'Booked in ITFlow - change it there: a change made here is put back.';
            $add('ticket-' . intval($row['ticket_id']), [
                'title' => calendarTicketTitle($row),
                'start' => date('Y-m-d H:i:s', strtotime($row['start'])),
                'end' => ticketScheduleEnd($row['start'], $row['end']),
                'all_day' => false,
                'location' => $onsite ? ($where !== '' ? $where : (string) $row['client_name']) : 'Remote',
                'description' => implode("\n", $lines),
            ]);
        }
    }

    // The entries they are on, or made with no agent on them - each time a repeating one comes round
    $by_day = byDayReady() ? ' e.event_repeat_by_day,' : '';
    $sql = mysqli_query($mysqli, "SELECT e.event_id, e.event_title, e.event_description, e.event_location, e.event_start, e.event_end, e.event_all_day,
            e.event_repeat, e.event_repeat_interval, e.event_repeat_until, e.event_repeat_skip,$by_day client_name, location_name, location_address, location_city, location_state, location_zip
        FROM calendar_events e
        JOIN calendars ON calendar_id = e.event_calendar_id AND calendar_archived_at IS NULL
        LEFT JOIN clients ON client_id = e.event_client_id AND e.event_client_id > 0
        LEFT JOIN locations ON location_id = e.event_location_id AND e.event_location_id > 0
        WHERE e.event_archived_at IS NULL
        AND (EXISTS (SELECT 1 FROM calendar_event_attendees a WHERE a.attendee_event_id = e.event_id AND a.attendee_user_id = $user_id AND a.attendee_archived_at IS NULL)
            OR (e.event_created_by = $user_id AND NOT EXISTS (SELECT 1 FROM calendar_event_attendees a WHERE a.attendee_event_id = e.event_id AND a.attendee_user_id > 0 AND a.attendee_archived_at IS NULL)))
        AND IF(COALESCE(e.event_repeat, '') <> '', e.event_start <= '$ahead', COALESCE(e.event_end, e.event_start) >= '$from')");
    while ($row = mysqli_fetch_assoc($sql)) {
        $all_day = !empty($row['event_all_day']);
        $repeats = calendarEventRepeats($row);
        $meeting = calendarMeetingUrl($row);
        $about = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", (string) $row['event_description'])), ENT_QUOTES, 'UTF-8'));
        $lines = array_filter([(string) $row['client_name'] !== '' ? 'Client: ' . $row['client_name'] : '', $meeting !== '' ? "Join: $meeting" : '', $about]);
        $lines[] = "On ITFlow's calendar: $base/agent/calendar.php";
        $lines[] = '';
        $lines[] = 'Kept in step by ITFlow - change it there: a change made here is put back.';
        foreach (expandRecurringEvent($row, $from, $ahead) as $time) {
            $start = (string) $time['start'];
            $end = (string) ($time['end'] ?: $start);
            if ($start === '' || max($start, $end) < $from) {
                continue;
            }
            if ($all_day) {
                // event_end is the last day it covers; the calendar's all-day end is the day after
                $start_at = substr($start, 0, 10);
                $end_at = date('Y-m-d', strtotime(max($start, $end) . ' +1 day'));
            } else {
                $start_at = date('Y-m-d H:i:s', strtotime($start));
                $end_at = strtotime($end) > strtotime($start) ? date('Y-m-d H:i:s', strtotime($end)) : date('Y-m-d H:i:s', strtotime($start) + 30 * 60);
            }
            $add('event-' . intval($row['event_id']) . ($repeats ? '-' . date('YmdHi', strtotime($start)) : ''), [
                'title' => (string) $row['event_title'],
                'start' => $start_at,
                'end' => $end_at,
                'all_day' => $all_day,
                'location' => calendarWhereText($row),
                'description' => implode("\n", $lines),
            ]);
        }
    }
    return $want;
}

/** Does the event in the calendar still say what ITFlow put there - in the parts people change? */
function calendarSyncSame(array $want, array $have) {
    foreach (['title', 'start', 'end', 'location'] as $part) {
        if (trim((string) ($have[$part] ?? '')) !== trim((string) $want[$part])) {
            return false;
        }
    }
    return !empty($have['all_day']) === !empty($want['all_day']);
}

/*
 * ---------- the sync ----------
 */

/**
 * Bring an agent's calendar in line with their work: what changed in ITFlow goes now; the calendar
 * is checked for ITFlow's events changed or deleted there every CALENDAR_SYNC_CHECK_MINUTES, and
 * their appointments read in every CALENDAR_SYNC_BUSY_MINUTES - or both now, with $now (Sync now),
 * which also tries again at once after a failure. A short summary; a problem is kept on the
 * connection and thrown.
 */
function calendarSyncRun($user_id, $now = false) {
    return calendarSyncWithLock($user_id, function () use ($user_id, $now) {
        return calendarSyncLocked(intval($user_id), $now);
    });
}

/** The sync itself, under the agent's lock (calendarSyncRun()). */
function calendarSyncLocked($user_id, $now) {
    global $mysqli;
    $connection = calendarSyncConnection($user_id);
    if (!$connection) {
        return 'Not connected';
    }
    $kinds = calendarSyncKinds();
    $kind = $kinds[$connection['calendar_connection_kind']] ?? null;
    if (!$kind || !call_user_func($kind['ready'])) {
        $error = ($kind ? $kind['name'] : 'This calendar') . ' is no longer set up in ITFlow - an admin sets it up in Admin > Integrations > Calendar Sync.';
        if ($connection['calendar_connection_error'] !== $error) {
            calendarSyncFailed($user_id, $error);
        }
        throw new RuntimeException($error);
    }
    if (calendarSyncSecret($connection['calendar_connection_secret']) === '') {
        // Signed in somewhere this install's key can't read - or never, on this install's side (Mountaineer IT's Outlook sync)
        $error = (string) $connection['calendar_connection_error'] !== '' ? $connection['calendar_connection_error'] : 'Sign in again - click Reconnect.';
        throw new RuntimeException($error);
    }
    // After a failure, tried again every CALENDAR_SYNC_CHECK_MINUTES rather than every minute
    if (!$now && $connection['calendar_connection_error'] !== null && !empty($connection['calendar_connection_failed_at'])
        && strtotime($connection['calendar_connection_failed_at']) > time() - CALENDAR_SYNC_CHECK_MINUTES * 60) {
        return 'Waiting to try again';
    }

    $want = calendarSyncWanted($user_id);
    $signature = sha1(json_encode(array_map(function ($w) {
        return $w['hash'];
    }, $want)));
    $check = $now || empty($connection['calendar_connection_checked_at']) || strtotime($connection['calendar_connection_checked_at']) <= time() - CALENDAR_SYNC_CHECK_MINUTES * 60;
    $busy_due = $now || empty($connection['calendar_connection_busy_at']) || strtotime($connection['calendar_connection_busy_at']) <= time() - CALENDAR_SYNC_BUSY_MINUTES * 60;
    if (!$check && !$busy_due && $signature === $connection['calendar_connection_signature'] && $connection['calendar_connection_error'] === null) {
        return 'Up to date';
    }

    $have = [];
    $sql = mysqli_query($mysqli, "SELECT * FROM calendar_sync_items WHERE sync_item_user_id = $user_id");
    while ($row = mysqli_fetch_assoc($sql)) {
        $have[$row['sync_item_key']] = $row;
    }
    $counts = ['added' => 0, 'changed' => 0, 'removed' => 0, 'put back' => 0];
    $problems = [];
    $keep = function ($key, array $w, array $made) use ($mysqli, $user_id) {
        mysqli_query($mysqli, "INSERT INTO calendar_sync_items SET sync_item_user_id = $user_id, sync_item_key = '" . escapeSql($key) . "',
            sync_item_remote_id = '" . escapeSql($made['id']) . "', sync_item_etag = '" . escapeSql($made['etag'] ?? '') . "', sync_item_hash = '" . escapeSql($w['hash']) . "',
            sync_item_ends_at = '" . escapeSql($w['ends']) . "'
            ON DUPLICATE KEY UPDATE sync_item_remote_id = VALUES(sync_item_remote_id), sync_item_etag = VALUES(sync_item_etag), sync_item_hash = VALUES(sync_item_hash),
            sync_item_ends_at = VALUES(sync_item_ends_at)");
    };

    try {
        // What the calendar has now, of the events that should be as ITFlow left them
        $there = [];
        if ($check) {
            $ids = [];
            foreach ($have as $key => $row) {
                if (isset($want[$key]) && $want[$key]['hash'] === $row['sync_item_hash']) {
                    $ids[$key] = $row['sync_item_remote_id'];
                }
            }
            $there = $ids ? call_user_func($kind['get'], $connection, $ids) : [];
        }

        // One event the calendar won't take doesn't hold up the others
        foreach ($want as $key => $w) {
            $row = $have[$key] ?? null;
            try {
                if (!$row) {
                    $keep($key, $w, call_user_func($kind['put'], $connection, $w['event'], '', $key));
                    $counts['added']++;
                } elseif ($row['sync_item_hash'] !== $w['hash']) {
                    $keep($key, $w, call_user_func($kind['put'], $connection, $w['event'], $row['sync_item_remote_id'], $key));
                    $counts['changed']++;
                } elseif (array_key_exists($key, $there) && ($there[$key] === null || !calendarSyncSame($w['event'], $there[$key]))) {
                    // Deleted or changed there
                    $keep($key, $w, call_user_func($kind['put'], $connection, $w['event'], $there[$key] === null ? '' : $row['sync_item_remote_id'], $key));
                    $counts['put back']++;
                }
            } catch (Throwable $e) {
                $problems[] = '"' . $w['event']['title'] . '": ' . $e->getMessage();
            }
        }

        // Gone from ITFlow - cancelled, given to someone else, archived: taken out. Gone by: left as a record
        $gone_by = date('Y-m-d 00:00:00', strtotime('-' . CALENDAR_SYNC_PAST_DAYS . ' days'));
        foreach ($have as $key => $row) {
            if (isset($want[$key])) {
                continue;
            }
            $key_sql = escapeSql($key);
            if ($row['sync_item_ends_at'] !== null && $row['sync_item_ends_at'] < $gone_by) {
                mysqli_query($mysqli, "DELETE FROM calendar_sync_items WHERE sync_item_user_id = $user_id AND sync_item_key = '$key_sql'");
                continue;
            }
            try {
                call_user_func($kind['delete'], $connection, $row['sync_item_remote_id'], $row['sync_item_etag']);
                mysqli_query($mysqli, "DELETE FROM calendar_sync_items WHERE sync_item_user_id = $user_id AND sync_item_key = '$key_sql'");
                $counts['removed']++;
            } catch (Throwable $e) {
                $problems[] = $e->getMessage();
            }
        }

        if ($busy_due) {
            $busy = calendarSyncReadBusy($connection, $kind, $tidied);
            $counts['invitations taken out'] = $tidied;
        }
    } catch (Throwable $e) {
        $problems[] = $e->getMessage();
    }

    if ($problems) {
        calendarSyncFailed($user_id, $problems[0] . (count($problems) > 1 ? ' (and ' . (count($problems) - 1) . ' more)' : ''));
        throw new RuntimeException(implode('; ', array_slice($problems, 0, 3)));
    }
    mysqli_query($mysqli, "UPDATE calendar_connections SET calendar_connection_synced_at = NOW(), calendar_connection_signature = '" . escapeSql($signature) . "',
        calendar_connection_error = NULL, calendar_connection_failed_at = NULL" . ($check ? ', calendar_connection_checked_at = NOW()' : '') . "
        WHERE calendar_connection_user_id = $user_id");

    $said = [];
    foreach ($counts as $what => $count) {
        if ($count) {
            $said[] = "$count $what";
        }
    }
    $summary = $said ? implode(', ', $said) : 'Up to date';
    if ($now && isset($busy)) {
        $summary .= ($said ? ', ' : ' - ') . "$busy appointment" . ($busy === 1 ? '' : 's') . ' read in as busy';
    }
    return $summary;
}

/** The booking or entry an invitation ITFlow emailed is for, from its UID - ticket-<id> or event-<id> - when it is this agent's; '' when it isn't one. */
function calendarSyncInviteFor($uid, $user_id) {
    if (preg_match('/^ticket-(\d+)(?:-helper-(\d+))?@/', (string) $uid, $match)) {
        return isset($match[2]) && intval($match[2]) !== intval($user_id) ? '' : 'ticket-' . intval($match[1]);
    }
    if (preg_match('/^itflow-event-(\d+)@/', (string) $uid, $match)) {
        return 'event-' . intval($match[1]);
    }
    return '';
}

/**
 * Read the agent's appointments in as busy times, in place of the last ones - not ITFlow's own events
 * or invitations, nor ones cancelled or free (all-day ones come whatever they show as: on the
 * calendar, not in the way). An invitation ITFlow emailed for a booking or entry it keeps in the
 * calendar is taken out ($tidied, how many). How many came in.
 */
function calendarSyncReadBusy(array $connection, array $kind, &$tidied = 0) {
    global $mysqli;
    $user_id = intval($connection['calendar_connection_user_id']);
    $tidied = 0;
    $ours = [];
    $kept = [];
    $sql = mysqli_query($mysqli, "SELECT sync_item_key, sync_item_remote_id FROM calendar_sync_items WHERE sync_item_user_id = $user_id");
    while ($row = mysqli_fetch_assoc($sql)) {
        $ours[$row['sync_item_remote_id']] = true;
        // A repeating entry's times are kept as event-<id>-<YmdHi>; its invitation is for them all
        $kept[preg_replace('/^(event-\d+)-\d{12}$/', '$1', $row['sync_item_key'])] = true;
    }
    $from = date('Y-m-d 00:00:00', strtotime('-' . CALENDAR_SYNC_PAST_DAYS . ' days'));
    $to = date('Y-m-d 00:00:00', strtotime('+' . (CALENDAR_SYNC_AHEAD_DAYS + 1) . ' days'));

    $rows = [];
    $invites = [];
    foreach (call_user_func($kind['busy'], $connection, $from, $to) as $event) {
        if (isset($ours[$event['id']]) || !empty($event['ours'])) {
            continue;
        }
        $invite = calendarSyncInviteFor($event['uid'] ?? '', $user_id);
        if ($invite !== '') {
            // A booking or an entry already - in their calendar twice, when the sync keeps it too
            if (isset($kept[$invite]) && empty($event['cancelled'])) {
                $invites[] = $event;
            }
            continue;
        }
        $show_as = in_array($event['show_as'], array_merge(CALENDAR_SYNC_BUSY_KINDS, ['free', 'workingelsewhere']), true) ? $event['show_as'] : 'busy';
        if (!empty($event['cancelled']) || (empty($event['all_day']) && !in_array($show_as, CALENDAR_SYNC_BUSY_KINDS, true))) {
            continue;
        }
        $start = empty($event['all_day']) ? $event['start'] : $event['start'] . ' 00:00:00';
        $end = empty($event['all_day']) ? $event['end'] : $event['end'] . ' 00:00:00';
        if (strtotime($end) <= strtotime($start)) {
            continue;
        }
        $private = !empty($event['private']);
        $rows[] = "($user_id, '" . escapeSql($start) . "', '" . escapeSql($end) . "', " . (empty($event['all_day']) ? 0 : 1) . ", '"
            . ($private ? '' : escapeSql(mb_substr((string) $event['title'], 0, 255))) . "', " . ($private ? 1 : 0) . ", '" . escapeSql($show_as) . "')";
    }
    foreach ($invites as $event) {
        try {
            call_user_func($kind['delete'], $connection, $event['id'], '');
            $tidied++;
        } catch (Throwable $e) {
            // Left for the next time
        }
    }

    // The old ones swapped for the new in one go
    mysqli_begin_transaction($mysqli);
    try {
        mysqli_query($mysqli, "DELETE FROM calendar_busy WHERE busy_user_id = $user_id");
        foreach (array_chunk($rows, 200) as $chunk) {
            mysqli_query($mysqli, "INSERT INTO calendar_busy (busy_user_id, busy_start, busy_end, busy_all_day, busy_subject, busy_private, busy_show_as) VALUES " . implode(', ', $chunk));
        }
        mysqli_query($mysqli, "UPDATE calendar_connections SET calendar_connection_busy_at = NOW() WHERE calendar_connection_user_id = $user_id");
        mysqli_commit($mysqli);
    } catch (Throwable $e) {
        mysqli_rollback($mysqli);
        throw $e;
    }
    return count($rows);
}

/**
 * Every connected calendar brought in line, the longest waiting first, for up to $seconds (the
 * cron job). [name => summary] of those with something to say, and [name => problem] of those
 * that failed this time.
 */
function calendarSyncAll($seconds = 50) {
    global $mysqli;
    $until = time() + $seconds;
    $done = [];
    $failed = [];
    $sql = mysqli_query($mysqli, "SELECT calendar_connection_user_id, user_name FROM calendar_connections
        JOIN users ON user_id = calendar_connection_user_id AND user_archived_at IS NULL AND user_status = 1
        WHERE COALESCE(calendar_connection_secret, '') <> ''
        ORDER BY calendar_connection_synced_at IS NOT NULL, calendar_connection_synced_at");
    while ($row = mysqli_fetch_assoc($sql)) {
        if (time() > $until) {
            break;
        }
        try {
            $said = calendarSyncRun($row['calendar_connection_user_id']);
            if (!in_array($said, ['Up to date', 'Waiting to try again'], true)) {
                $done[$row['user_name']] = $said;
            }
        } catch (Throwable $e) {
            $failed[$row['user_name']] = $e->getMessage();
        }
    }
    return [$done, $failed];
}

/*
 * ---------- busy times in ITFlow ----------
 */

/** What a busy time is called: its subject to the agent it belongs to, else how it shows - Busy, Tentative, Out of office. */
function calendarSyncBusyTitle(array $row) {
    $label = ['tentative' => 'Tentative', 'oof' => 'Out of office', 'free' => 'Free', 'workingelsewhere' => 'Working elsewhere'][$row['busy_show_as']] ?? 'Busy';
    $mine = intval($row['busy_user_id']) === intval($GLOBALS['session_user_id'] ?? 0);
    return $mine && trim((string) $row['busy_subject']) !== '' ? $row['busy_subject'] : $label;
}

/** Busy times between two datetimes, for FullCalendar - every agent's, or one's ($opts user_id). None on a client's calendar. */
function calendarSyncBusyItems($from, $to, array $opts = []) {
    global $mysqli;
    if (!calendarSyncReady() || intval($opts['client_id'] ?? 0)) {
        return [];
    }
    $user_id = intval($opts['user_id'] ?? 0);
    $items = [];
    $sql = mysqli_query($mysqli, "SELECT calendar_busy.*, user_name FROM calendar_busy JOIN users ON user_id = busy_user_id AND user_archived_at IS NULL
        WHERE busy_start < '" . escapeSql($to) . "' AND busy_end > '" . escapeSql($from) . "'" . ($user_id ? " AND busy_user_id = $user_id" : '') . "
        ORDER BY busy_start");
    while ($row = mysqli_fetch_assoc($sql)) {
        $all_day = intval($row['busy_all_day']) === 1;
        $items[] = [
            'id' => 'busy-' . intval($row['busy_id']),
            'title' => calendarSyncBusyTitle($row),
            'start' => $all_day ? substr($row['busy_start'], 0, 10) : $row['busy_start'],
            'end' => $all_day ? substr($row['busy_end'], 0, 10) : $row['busy_end'],
            'allDay' => $all_day,
            'editable' => false,
            'color' => calendarAgentColor($row['busy_user_id']),
            'className' => 'itflow-cal-busy',
            'extendedProps' => ['kind' => 'busy', 'icon' => 'fa-user-clock', 'agent_name' => calendarFirstName($row['user_name']), 'agent_full' => $row['user_name'],
                'detail' => $row['user_name'] . ' · their own calendar'],
        ];
    }
    return $items;
}

/** An agent's busy times over $start - $end, as plain text lines among the clashes (ticketScheduleConflicts()). */
function calendarSyncBusyConflicts($user_id, $start, $end) {
    global $mysqli;
    if (!calendarSyncReady()) {
        return [];
    }
    $lines = [];
    $sql = mysqli_query($mysqli, "SELECT * FROM calendar_busy WHERE busy_user_id = " . intval($user_id) . " AND busy_start < '" . escapeSql($end) . "'
        AND busy_end > '" . escapeSql($start) . "' AND busy_show_as IN ('" . implode("', '", CALENDAR_SYNC_BUSY_KINDS) . "') ORDER BY busy_start");
    while ($row = mysqli_fetch_assoc($sql)) {
        $lines[] = 'In their calendar: ' . calendarSyncBusyTitle($row) . ' @ ' . (intval($row['busy_all_day'])
            ? 'all day'
            : date('g:i A', strtotime($row['busy_start'])) . '-' . date('g:i A', strtotime($row['busy_end'])));
    }
    return $lines;
}
