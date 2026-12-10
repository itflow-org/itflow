<?php

/*
 * ITFlow - calendar sync with Microsoft 365 (functions/calendar_sync.php): an agent's Outlook
 * calendar, through Microsoft Graph.
 *
 * The app is an app registration in the company's Microsoft Entra ID, set up under Admin >
 * Integrations > Calendar Sync: its directory (tenant) ID, client ID and a client secret, with
 * calendarSyncReturnUrl() as a Web redirect URI and the delegated permissions User.Read and
 * Calendars.ReadWrite. Each agent signs in to it themselves, so it reaches their calendar and no
 * one else's. The same app registration as mail or sign-in can be used, given those too.
 *
 * ITFlow's events go in the agent's main calendar, in the category ITFlow - which also tells them
 * from the agent's own appointments, read in from the same calendar. Timed events are sent in UTC;
 * an all-day one in ITFlow's time zone, as Outlook needs midnight in a time zone it knows.
 */

const CALENDAR_SYNC_MICROSOFT_LOGIN = 'https://login.microsoftonline.com';
const CALENDAR_SYNC_MICROSOFT_GRAPH = 'https://graph.microsoft.com/v1.0';
const CALENDAR_SYNC_MICROSOFT_SCOPES = 'offline_access User.Read Calendars.ReadWrite';

/** The category ITFlow's events are put in. */
const CALENDAR_SYNC_MICROSOFT_CATEGORY = 'ITFlow';

function calendarSyncMicrosoftKind() {
    return [
        'name' => 'Microsoft 365',
        'icon' => 'fab fa-microsoft',
        'about' => 'Outlook calendars of Microsoft 365 work and school accounts.',
        'ready' => 'calendarSyncMicrosoftReady',
        'sign_in' => 'calendarSyncMicrosoftSignIn',
        'connect' => 'calendarSyncMicrosoftConnect',
        'put' => 'calendarSyncMicrosoftPut',
        'delete' => 'calendarSyncMicrosoftDelete',
        'get' => 'calendarSyncMicrosoftGet',
        'busy' => 'calendarSyncMicrosoftBusy',
    ];
}

/** The app as set up: ['tenant', 'client_id', 'secret'] - or null until it is, or when its secret can't be read. */
function calendarSyncMicrosoftApp() {
    static $app = false;
    if ($app === false) {
        $app = null;
        if (calendarSyncReady()) {
            $row = settingsCurrent(['config_calendar_sync_microsoft_tenant', 'config_calendar_sync_microsoft_client_id', 'config_calendar_sync_microsoft_client_secret']);
            $secret = calendarSyncSecret($row['config_calendar_sync_microsoft_client_secret'] ?? '');
            if (trim((string) $row['config_calendar_sync_microsoft_client_id']) !== '' && $secret !== '') {
                $tenant = trim((string) $row['config_calendar_sync_microsoft_tenant']);
                $app = ['tenant' => $tenant !== '' ? $tenant : 'organizations', 'client_id' => trim($row['config_calendar_sync_microsoft_client_id']), 'secret' => $secret];
            }
        }
    }
    return $app;
}

function calendarSyncMicrosoftReady() {
    return calendarSyncMicrosoftApp() !== null;
}

/** What went wrong, from Microsoft's answer: "$what: its message". */
function calendarSyncMicrosoftError(array $response, $what) {
    if ($response['status'] === 0) {
        return "$what: Microsoft couldn't be reached" . ($response['error'] !== '' ? ' (' . $response['error'] . ')' : '') . '.';
    }
    $json = $response['json'];
    $said = $json['error_description'] ?? ($json['error']['message'] ?? (is_string($json['error'] ?? null) ? $json['error'] : ''));
    // Entra's error descriptions run on with a trace and correlation id
    $said = trim(preg_replace('/\s*Trace ID:.*$/s', '', (string) $said));
    if ($response['status'] === 429) {
        $said = 'too many calls just now - it is tried again shortly';
    }
    return "$what: Microsoft said " . ($said !== '' ? $said : 'no (' . $response['status'] . ')') . (substr($said, -1) === '.' ? '' : '.');
}

/** The token endpoint, called with the app's secret. */
function calendarSyncMicrosoftTokenCall(array $fields) {
    $app = calendarSyncMicrosoftApp();
    return calendarSyncHttp('POST', CALENDAR_SYNC_MICROSOFT_LOGIN . '/' . rawurlencode($app['tenant']) . '/oauth2/v2.0/token', ['Accept: application/json'],
        $fields + ['client_id' => $app['client_id'], 'client_secret' => $app['secret'], 'scope' => CALENDAR_SYNC_MICROSOFT_SCOPES]);
}

function calendarSyncMicrosoftSignIn($state, $challenge) {
    $app = calendarSyncMicrosoftApp();
    return CALENDAR_SYNC_MICROSOFT_LOGIN . '/' . rawurlencode($app['tenant']) . '/oauth2/v2.0/authorize?' . http_build_query([
        'client_id' => $app['client_id'],
        'response_type' => 'code',
        'redirect_uri' => calendarSyncReturnUrl(),
        'response_mode' => 'query',
        'scope' => CALENDAR_SYNC_MICROSOFT_SCOPES,
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'prompt' => 'select_account',
    ], '', '&', PHP_QUERY_RFC3986);
}

function calendarSyncMicrosoftConnect(array $given) {
    $response = calendarSyncMicrosoftTokenCall(['grant_type' => 'authorization_code', 'code' => (string) ($given['code'] ?? ''), 'code_verifier' => (string) ($given['verifier'] ?? ''),
        'redirect_uri' => calendarSyncReturnUrl()]);
    if (empty($response['json']['access_token']) || empty($response['json']['refresh_token'])) {
        throw new RuntimeException(calendarSyncMicrosoftError($response, 'Signing in'));
    }
    $token = $response['json']['access_token'];
    $me = calendarSyncHttp('GET', CALENDAR_SYNC_MICROSOFT_GRAPH . '/me?$select=displayName,mail,userPrincipalName', ['Authorization: Bearer ' . $token, 'Accept: application/json']);
    if ($me['status'] !== 200) {
        throw new RuntimeException(calendarSyncMicrosoftError($me, 'Reading your account'));
    }
    return [
        'account' => (string) (($me['json']['mail'] ?? '') ?: ($me['json']['userPrincipalName'] ?? '')),
        'name' => (string) ($me['json']['displayName'] ?? ''),
        'secret' => $response['json']['refresh_token'],
        'token' => $token,
        'expires' => time() + intval($response['json']['expires_in'] ?? 3600),
    ];
}

/** A Graph token for the agent's calendar - the one kept while it lasts, else ($renew, or it has run out) a new one, kept. */
function calendarSyncMicrosoftToken(array $connection, $renew = false) {
    global $mysqli;
    $user_id = intval($connection['calendar_connection_user_id']);
    // Another call this run may have renewed it
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT calendar_connection_token, calendar_connection_token_expires_at, calendar_connection_secret
        FROM calendar_connections WHERE calendar_connection_user_id = $user_id")) ?: $connection;
    if (!$renew && !empty($row['calendar_connection_token_expires_at']) && strtotime($row['calendar_connection_token_expires_at']) - 120 > time()) {
        $token = calendarSyncSecret($row['calendar_connection_token']);
        if ($token !== '') {
            return $token;
        }
    }
    $refresh = calendarSyncSecret($row['calendar_connection_secret']);
    if ($refresh === '') {
        throw new RuntimeException('Sign in again - click Reconnect.');
    }
    $response = calendarSyncMicrosoftTokenCall(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
    if (empty($response['json']['access_token'])) {
        if (($response['json']['error'] ?? '') === 'invalid_grant') {
            // Its reason - expired, revoked, the password changed - with Entra's trace left off
            $said = trim(preg_replace('/\s*Trace ID:.*$/s', '', (string) ($response['json']['error_description'] ?? '')));
            throw new RuntimeException('Microsoft wants you to sign in again - click Reconnect.' . ($said !== '' ? " ($said)" : ''));
        }
        throw new RuntimeException(calendarSyncMicrosoftError($response, 'Signing in'));
    }
    $set = "calendar_connection_token = '" . escapeSql(calendarSyncSeal($response['json']['access_token'])) . "',
        calendar_connection_token_expires_at = '" . date('Y-m-d H:i:s', time() + intval($response['json']['expires_in'] ?? 3600)) . "'";
    if (!empty($response['json']['refresh_token'])) {
        $set .= ", calendar_connection_secret = '" . escapeSql(calendarSyncSeal($response['json']['refresh_token'])) . "'";
    }
    mysqli_query($mysqli, "UPDATE calendar_connections SET $set WHERE calendar_connection_user_id = $user_id");
    return $response['json']['access_token'];
}

/**
 * A Graph call for the agent - $path from /me; an array $body goes as JSON. Times come back in UTC.
 * A token Microsoft no longer takes before it runs out (a password changed, sessions revoked) is
 * renewed, once.
 */
function calendarSyncMicrosoftGraph(array $connection, $method, $path, $body = null) {
    foreach ([false, true] as $renew) {
        $headers = ['Authorization: Bearer ' . calendarSyncMicrosoftToken($connection, $renew), 'Accept: application/json', 'Prefer: outlook.timezone="UTC"'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $response = calendarSyncHttp($method, CALENDAR_SYNC_MICROSOFT_GRAPH . $path, $headers, $body === null ? null : json_encode($body));
        if ($response['status'] !== 401) {
            break;
        }
    }
    return $response;
}

/** An event as Graph takes it. */
function calendarSyncMicrosoftEvent(array $event) {
    if ($event['all_day']) {
        $zone = class_exists('IntlTimeZone') ? (IntlTimeZone::getWindowsID(date_default_timezone_get()) ?: 'UTC') : 'UTC';
        $start = ['dateTime' => $event['start'] . 'T00:00:00', 'timeZone' => $zone];
        $end = ['dateTime' => $event['end'] . 'T00:00:00', 'timeZone' => $zone];
    } else {
        $start = ['dateTime' => gmdate('Y-m-d\TH:i:s', strtotime($event['start'])), 'timeZone' => 'UTC'];
        $end = ['dateTime' => gmdate('Y-m-d\TH:i:s', strtotime($event['end'])), 'timeZone' => 'UTC'];
    }
    return [
        'subject' => $event['title'],
        'body' => ['contentType' => 'text', 'content' => $event['description']],
        'start' => $start,
        'end' => $end,
        'isAllDay' => (bool) $event['all_day'],
        'location' => ['displayName' => $event['location']],
        'categories' => [CALENDAR_SYNC_MICROSOFT_CATEGORY],
        'showAs' => 'busy',
    ];
}

/** An event as Graph has it (in UTC), as the sync compares it - times on ITFlow's clock, an all-day one's as days. */
function calendarSyncMicrosoftRead(array $json) {
    $time = function ($value, $all_day) {
        $raw = substr((string) ($value['dateTime'] ?? ''), 0, 19);
        if (!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/', $raw)) {
            return '';
        }
        // An all-day event's midnight in its own time zone, moved to UTC - the nearest midnight is its day
        return $all_day ? gmdate('Y-m-d', strtotime("$raw UTC") + 12 * 3600) : date('Y-m-d H:i:s', strtotime("$raw UTC"));
    };
    $all_day = !empty($json['isAllDay']);
    $sensitivity = strtolower((string) ($json['sensitivity'] ?? 'normal'));
    return [
        'id' => (string) ($json['id'] ?? ''),
        'uid' => (string) ($json['iCalUId'] ?? ''),
        'title' => (string) ($json['subject'] ?? ''),
        'start' => $time($json['start'] ?? [], $all_day),
        'end' => $time($json['end'] ?? [], $all_day),
        'all_day' => $all_day,
        'location' => (string) ($json['location']['displayName'] ?? ''),
        'private' => in_array($sensitivity, ['private', 'confidential'], true),
        'show_as' => strtolower((string) ($json['showAs'] ?? 'busy')),
        'cancelled' => !empty($json['isCancelled']),
        'ours' => in_array(CALENDAR_SYNC_MICROSOFT_CATEGORY, (array) ($json['categories'] ?? []), true),
    ];
}

function calendarSyncMicrosoftPut(array $connection, array $event, $remote_id) {
    $body = calendarSyncMicrosoftEvent($event);
    if ($remote_id !== '') {
        $response = calendarSyncMicrosoftGraph($connection, 'PATCH', '/me/events/' . rawurlencode($remote_id), $body);
        if ($response['status'] === 200) {
            return ['id' => (string) $response['json']['id'], 'etag' => (string) ($response['json']['@odata.etag'] ?? '')];
        }
        if ($response['status'] !== 404) {
            throw new RuntimeException(calendarSyncMicrosoftError($response, 'Changing it in Outlook'));
        }
        // Deleted there - made again
    }
    $response = calendarSyncMicrosoftGraph($connection, 'POST', '/me/events', $body);
    if ($response['status'] !== 201 || empty($response['json']['id'])) {
        throw new RuntimeException(calendarSyncMicrosoftError($response, 'Adding it to Outlook'));
    }
    return ['id' => (string) $response['json']['id'], 'etag' => (string) ($response['json']['@odata.etag'] ?? '')];
}

function calendarSyncMicrosoftDelete(array $connection, $remote_id, $etag) {
    $response = calendarSyncMicrosoftGraph($connection, 'DELETE', '/me/events/' . rawurlencode($remote_id));
    if (!in_array($response['status'], [204, 404], true)) {
        throw new RuntimeException(calendarSyncMicrosoftError($response, 'Taking it out of Outlook'));
    }
}

/** The events as Outlook has them now, 20 to a Graph batch. */
function calendarSyncMicrosoftGet(array $connection, array $remote_ids) {
    $found = [];
    foreach (array_chunk($remote_ids, 20, true) as $chunk) {
        $requests = [];
        $keys = [];
        foreach ($chunk as $key => $remote_id) {
            $keys[] = $key;
            $requests[] = ['id' => (string) (count($keys) - 1), 'method' => 'GET',
                'url' => '/me/events/' . rawurlencode($remote_id) . '?$select=id,subject,start,end,isAllDay,location,isCancelled',
                'headers' => ['Prefer' => 'outlook.timezone="UTC"']];
        }
        $response = calendarSyncMicrosoftGraph($connection, 'POST', '/$batch', ['requests' => $requests]);
        if ($response['status'] !== 200) {
            throw new RuntimeException(calendarSyncMicrosoftError($response, 'Checking Outlook'));
        }
        foreach ($response['json']['responses'] ?? [] as $answer) {
            $key = $keys[intval($answer['id'] ?? -1)] ?? null;
            $status = intval($answer['status'] ?? 0);
            if ($key === null) {
                continue;
            }
            if ($status === 200) {
                $read = calendarSyncMicrosoftRead((array) ($answer['body'] ?? []));
                $found[$key] = $read['cancelled'] ? null : $read;
            } elseif ($status === 404) {
                $found[$key] = null;
            }
        }
    }
    return $found;
}

/** The main calendar's events between two times (on ITFlow's clock), a page of 250 at a time. */
function calendarSyncMicrosoftBusy(array $connection, $from, $to) {
    $path = '/me/calendarView?' . http_build_query([
        'startDateTime' => gmdate('Y-m-d\TH:i:s\Z', strtotime($from)),
        'endDateTime' => gmdate('Y-m-d\TH:i:s\Z', strtotime($to)),
        '$top' => 250,
        '$select' => 'id,iCalUId,subject,start,end,isAllDay,showAs,sensitivity,isCancelled,categories,location',
    ], '', '&', PHP_QUERY_RFC3986);
    $events = [];
    for ($page = 0; $page < 20; $page++) {
        $response = calendarSyncMicrosoftGraph($connection, 'GET', $path);
        if ($response['status'] !== 200) {
            throw new RuntimeException(calendarSyncMicrosoftError($response, 'Reading your Outlook calendar'));
        }
        foreach ($response['json']['value'] ?? [] as $json) {
            $events[] = calendarSyncMicrosoftRead($json);
        }
        $next = (string) ($response['json']['@odata.nextLink'] ?? '');
        if ($next === '') {
            return $events;
        }
        // Only ever Graph's own paging links, with the token
        if (strpos($next, CALENDAR_SYNC_MICROSOFT_GRAPH . '/') !== 0) {
            throw new RuntimeException('Reading your Outlook calendar: Microsoft sent an unexpected paging address.');
        }
        $path = substr($next, strlen(CALENDAR_SYNC_MICROSOFT_GRAPH));
    }
    // A part of them would leave busy times out - the last ones read are kept instead
    throw new RuntimeException('Reading your Outlook calendar: more appointments than ITFlow reads at once (5,000) - busy times were left as they were.');
}
