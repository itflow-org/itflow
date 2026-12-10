<?php

/*
 * ITFlow - calendar sync with CalDAV (functions/calendar_sync.php): an agent's calendar on a CalDAV
 * server - Nextcloud, Stalwart, Fastmail, iCloud, SOGo, Baikal, Radicale.
 *
 * An admin turns CalDAV on under Admin > Integrations > Calendar Sync, and can give the server -
 * the company's Nextcloud, say - so agents type only their username and password: an app password,
 * where the server has them. Without one, each agent types their own server's address, which has
 * to be https and on the public internet: an agent can't point ITFlow at its own network
 * (calendarSyncCaldavReach()). Every address a server answers with is held to the same rule, and
 * the admin's server to none.
 *
 * Connecting finds the account's calendars - RFC 6764's /.well-known/caldav, the principal, its
 * calendar home - and puts ITFlow's events in the first of the agent's own calendars that takes
 * events (Nextcloud's Personal, when it has one); they can pick another on Account > Calendar.
 * Each event is a resource of its own there, itflow-<user>-<item key>.ics, with the UID
 * itflow-sync-<user>-<item key>@<ITFlow's address> and the category ITFlow. Timed events are in
 * UTC, all-day ones are dates.
 *
 * Busy times come from each of the agent's own calendars in the home that take events and that
 * they can change - not ones shared with them, nor read-only ones such as Nextcloud's birthdays -
 * with repeating appointments expanded by the server.
 */

/** The name ITFlow's events' UIDs start with - so they are never read in as busy times. */
const CALENDAR_SYNC_CALDAV_UID = 'itflow-sync-';

function calendarSyncCaldavKind() {
    $server = calendarSyncCaldavSettings()['url'];
    return [
        'name' => 'CalDAV',
        'icon' => 'fas fa-calendar-alt',
        'about' => $server !== '' ? 'Your calendar on ' . parse_url($server, PHP_URL_HOST) . '.' : 'Nextcloud, Stalwart, Fastmail, iCloud and any other CalDAV calendar.',
        'ready' => 'calendarSyncCaldavReady',
        'form' => array_filter([
            'server' => $server !== '' ? null : ['label' => 'Server', 'icon' => 'fa-server', 'type' => 'url', 'placeholder' => 'https://cloud.example.com',
                'help' => 'Its address - your Nextcloud\'s own, say, or caldav.fastmail.com or caldav.icloud.com.'],
            'username' => ['label' => 'Username', 'icon' => 'fa-user', 'type' => 'text', 'placeholder' => '', 'help' => ''],
            'password' => ['label' => 'App password', 'icon' => 'fa-key', 'type' => 'password', 'placeholder' => '',
                'help' => 'Make one for ITFlow where the server has them - in Nextcloud, Settings > Security > Devices & sessions; in iCloud and Fastmail, an app-specific password.'],
        ]),
        'connect' => 'calendarSyncCaldavConnect',
        'calendars' => 'calendarSyncCaldavCalendars',
        'put' => 'calendarSyncCaldavPut',
        'delete' => 'calendarSyncCaldavDelete',
        'get' => 'calendarSyncCaldavGet',
        'busy' => 'calendarSyncCaldavBusy',
    ];
}

/** Whether it's on, and the server agents connect to - '' for each their own. Once a request. */
function calendarSyncCaldavSettings() {
    static $settings = null;
    if ($settings === null) {
        $settings = ['on' => false, 'url' => ''];
        try {
            $row = settingsCurrent(['config_calendar_sync_caldav', 'config_calendar_sync_caldav_url']);
            $settings = ['on' => intval($row['config_calendar_sync_caldav']) === 1, 'url' => trim((string) $row['config_calendar_sync_caldav_url'])];
        } catch (Throwable $e) {
            // Before the 4.6.7 database update
        }
    }
    return $settings;
}

function calendarSyncCaldavReady() {
    return calendarSyncCaldavSettings()['on'];
}

/** scheme://host:port of an address, to tell servers apart. */
function calendarSyncCaldavOrigin($url) {
    $parts = parse_url((string) $url);
    $scheme = strtolower($parts['scheme'] ?? '');
    return $scheme . '://' . strtolower($parts['host'] ?? '') . ':' . intval($parts['port'] ?? ($scheme === 'http' ? 80 : 443));
}

/**
 * May ITFlow go to this address for an agent? The admin's server, any way it is; anything else only
 * by https, to the public internet - and then to the address checked, not one the name might give
 * next time. Curl's options for it; throws with why not.
 */
function calendarSyncCaldavReach($url) {
    $parts = parse_url((string) $url);
    $scheme = strtolower($parts['scheme'] ?? '');
    $host = trim($parts['host'] ?? '', '[]');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
        throw new RuntimeException('That isn\'t a calendar server\'s address - it starts with https://.');
    }
    $server = calendarSyncCaldavSettings()['url'];
    if ($server !== '' && calendarSyncCaldavOrigin($server) === calendarSyncCaldavOrigin($url)) {
        return [];
    }
    if ($scheme !== 'https') {
        throw new RuntimeException("$host has to be reached by https.");
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_values(array_filter(array_merge(
        (array) @gethostbynamel($host),
        array_column((array) @dns_get_record($host, DNS_AAAA), 'ipv6')
    )));
    if (!$ips) {
        throw new RuntimeException("$host couldn't be found.");
    }
    foreach ($ips as $ip) {
        if (!quoteImageIpIsPublic($ip)) {
            throw new RuntimeException("$host is on a private network - an admin can give it as the server in Admin > Integrations > Calendar Sync.");
        }
    }
    // No proxy from the environment - it would look the name up again itself
    $options = [CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*'];
    if (!filter_var($host, FILTER_VALIDATE_IP)) {
        $options[CURLOPT_RESOLVE] = ["$host:" . intval($parts['port'] ?? 443) . ':' . (strpos($ips[0], ':') !== false ? "[{$ips[0]}]" : $ips[0])];
    }
    return $options;
}

/** An address a server gave (an href), made whole against the one asked. */
function calendarSyncCaldavUrl($base, $href) {
    $href = trim((string) $href);
    if (preg_match('#^https?://#i', $href)) {
        return $href;
    }
    $parts = parse_url($base);
    $origin = strtolower($parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (strpos($href, '/') === 0) {
        return $origin . $href;
    }
    return $origin . preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/') . $href;
}

/** A request to the server as the agent - $auth [username, password] - with $depth for PROPFIND and REPORT. */
function calendarSyncCaldavCall(array $auth, $method, $url, $body = null, $depth = null, array $headers = []) {
    $options = calendarSyncCaldavReach($url);
    $headers[] = 'Authorization: Basic ' . base64_encode($auth[0] . ':' . $auth[1]);
    if ($depth !== null) {
        $headers[] = "Depth: $depth";
    }
    if ($body !== null && !preg_grep('/^Content-Type:/i', $headers)) {
        $headers[] = 'Content-Type: application/xml; charset=utf-8';
    }
    return calendarSyncHttp($method, $url, $headers, $body, $options);
}

/** What went wrong with an answer, in words for the agent. */
function calendarSyncCaldavError(array $response, $what) {
    $status = $response['status'];
    if ($status === 0) {
        return "$what: the server couldn't be reached" . ($response['error'] !== '' ? ' (' . $response['error'] . ')' : '') . '.';
    }
    if ($status === 401) {
        return "$what: the server refused the username or password - use an app password where it has them.";
    }
    if ($status === 403) {
        return "$what: the server doesn't let this account do that.";
    }
    if ($status === 404) {
        return "$what: the server has nothing at that address.";
    }
    return "$what: the server said $status.";
}

/** A multistatus answer's responses: [address => ['status' => the response's or its found properties', 'prop' => the found properties, or null]]. */
function calendarSyncCaldavResponses($url, $body) {
    $dom = new DOMDocument();
    if (trim((string) $body) === '' || !@$dom->loadXML($body, LIBXML_NONET)) {
        return [];
    }
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('d', 'DAV:');
    $responses = [];
    foreach ($xpath->query('//d:response') as $node) {
        $href = trim((string) $xpath->evaluate('string(d:href)', $node));
        if ($href === '') {
            continue;
        }
        $prop = null;
        $status = (string) $xpath->evaluate('string(d:status)', $node);
        foreach ($xpath->query('d:propstat', $node) as $propstat) {
            $propstat_status = (string) $xpath->evaluate('string(d:status)', $propstat);
            if (preg_match('/\s2\d\d\s/', " $propstat_status ")) {
                $prop = $xpath->query('d:prop', $propstat)->item(0);
                $status = $propstat_status;
            }
        }
        preg_match('/\s(\d{3})\s/', " $status ", $match);
        $responses[calendarSyncCaldavUrl($url, $href)] = ['status' => intval($match[1] ?? 0), 'prop' => $prop, 'xpath' => $xpath];
    }
    return $responses;
}

/** The href inside a property (current-user-principal, calendar-home-set, owner), made whole - '' when it has none. */
function calendarSyncCaldavHref($url, array $response, $property) {
    if (!$response['prop']) {
        return '';
    }
    $xpath = $response['xpath'];
    $xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
    $href = trim((string) $xpath->evaluate("string($property/d:href)", $response['prop']));
    return $href === '' ? '' : calendarSyncCaldavUrl($url, $href);
}

/** PROPFIND, following a redirect or three (/.well-known/caldav) - [the address that answered, its responses]. Throws on a refused password. */
function calendarSyncCaldavFind(array $auth, $url, $props, $depth) {
    $body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:a="http://apple.com/ns/ical/"><d:prop>'
        . $props . '</d:prop></d:propfind>';
    for ($hop = 0; $hop < 4; $hop++) {
        $response = calendarSyncCaldavCall($auth, 'PROPFIND', $url, $body, $depth);
        if (in_array($response['status'], [301, 302, 303, 307, 308], true) && !empty($response['headers']['location'])) {
            $url = calendarSyncCaldavUrl($url, $response['headers']['location']);
            continue;
        }
        if ($response['status'] === 401) {
            throw new RuntimeException(calendarSyncCaldavError($response, 'Signing in'));
        }
        return [$url, $response['status'] === 207 ? calendarSyncCaldavResponses($url, $response['body']) : [], $response];
    }
    return [$url, [], ['status' => 0, 'error' => 'too many redirects']];
}

/**
 * The calendars in a calendar home - address => [name, events (takes events), writable, own] - and
 * the principal the server says is signed in.
 */
function calendarSyncCaldavList(array $auth, $home) {
    [$home, $responses, $response] = calendarSyncCaldavFind($auth, $home, '<d:resourcetype/><d:displayname/><d:current-user-principal/><d:owner/>'
        . '<d:current-user-privilege-set/><c:supported-calendar-component-set/>', 1);
    if (!$responses) {
        throw new RuntimeException(calendarSyncCaldavError($response, 'Listing your calendars'));
    }
    $principal = '';
    foreach ($responses as $one) {
        $principal = $principal ?: calendarSyncCaldavHref($home, $one, 'd:current-user-principal');
    }
    $calendars = [];
    foreach ($responses as $url => $one) {
        if (!$one['prop']) {
            continue;
        }
        $xpath = $one['xpath'];
        $xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
        if (!$xpath->query('d:resourcetype/c:calendar', $one['prop'])->length) {
            continue;
        }
        $components = $xpath->query('c:supported-calendar-component-set/c:comp', $one['prop']);
        $events = !$components->length || $xpath->query('c:supported-calendar-component-set/c:comp[@name="VEVENT"]', $one['prop'])->length > 0;
        $privileges = $xpath->query('d:current-user-privilege-set', $one['prop']);
        $writable = !$privileges->length || $xpath->query('d:current-user-privilege-set/d:privilege/*[self::d:write or self::d:all or self::d:write-content or self::d:bind]', $one['prop'])->length > 0;
        $owner = calendarSyncCaldavHref($url, $one, 'd:owner');
        $name = trim((string) $xpath->evaluate('string(d:displayname)', $one['prop']));
        $calendars[$url] = [
            'name' => $name !== '' ? $name : rawurldecode(basename(rtrim(parse_url($url, PHP_URL_PATH), '/'))),
            'events' => $events,
            'writable' => $writable,
            'own' => $owner === '' || $principal === '' || rtrim($owner, '/') === rtrim($principal, '/'),
        ];
    }
    return [$calendars, $principal];
}

/**
 * Connecting: the server found from its address - the address itself when it is a DAV address (the
 * principal's or a calendar's), else its /.well-known/caldav, else Nextcloud's - signed in to, and the calendar ITFlow's events go in
 * picked: the one picked before, else the one the address is, else the agent's own Personal, else
 * their first own one that takes events.
 */
function calendarSyncCaldavConnect(array $given) {
    $server = trim((string) (calendarSyncCaldavSettings()['url'] ?: ($given['server'] ?? '')));
    $username = trim((string) ($given['username'] ?? ''));
    $password = (string) ($given['password'] ?? '');
    if ($server === '' || $username === '' || $password === '') {
        throw new RuntimeException('Type the ' . (calendarSyncCaldavSettings()['url'] === '' ? 'server, ' : '') . 'username and password.');
    }
    if (!preg_match('#^https?://#i', $server)) {
        $server = "https://$server";
    }
    $auth = [$username, $password];
    $origin = preg_replace('#^(https?://[^/]+).*$#i', '$1', $server);
    $path = (string) parse_url($server, PHP_URL_PATH);
    $tries = array_unique(array_filter([$path !== '' && $path !== '/' ? $server : '', "$origin/.well-known/caldav", "$origin/remote.php/dav/", "$origin/"]));

    $principal = '';
    $picked = '';
    $answered = null;
    foreach ($tries as $url) {
        [$url, $responses, $answered] = calendarSyncCaldavFind($auth, $url, '<d:resourcetype/><d:current-user-principal/>', 0);
        foreach ($responses as $at => $one) {
            $principal = $principal ?: calendarSyncCaldavHref($at, $one, 'd:current-user-principal');
            if ($one['prop'] && $one['xpath']->query('d:resourcetype/*[local-name()="calendar"]', $one['prop'])->length) {
                $picked = $at;
            }
        }
        if ($principal !== '') {
            break;
        }
    }
    if ($principal === '') {
        throw new RuntimeException(calendarSyncCaldavError($answered ?? ['status' => 0, 'error' => ''], 'Finding your calendars at ' . parse_url($server, PHP_URL_HOST))
            . ' Check the address - a Nextcloud\'s is its own address.');
    }

    [, $responses] = calendarSyncCaldavFind($auth, $principal, '<c:calendar-home-set/>', 0);
    $one = reset($responses) ?: ['prop' => null];
    $home = calendarSyncCaldavHref($principal, $one, 'c:calendar-home-set');
    if ($home === '') {
        throw new RuntimeException('The server didn\'t say where your calendars are - is it a CalDAV server?');
    }

    [$calendars] = calendarSyncCaldavList($auth, $home);
    $usable = array_filter($calendars, function ($calendar) {
        return $calendar['events'] && $calendar['writable'];
    });
    if (isset($usable[$given['calendar'] ?? ''])) {
        $picked = $given['calendar'];
    }
    if (!isset($usable[$picked])) {
        $own = array_filter($usable, function ($calendar) {
            return $calendar['own'];
        });
        $personal = array_filter(array_keys($own), function ($url) {
            return preg_match('#/personal/?$#i', $url);
        });
        $picked = $personal ? reset($personal) : (array_key_first($own) ?? array_key_first($usable) ?? '');
    }
    if ($picked === '') {
        throw new RuntimeException('None of your calendars on the server takes events ITFlow can add - make one there, then connect again.');
    }
    return [
        'account' => $username,
        'name' => $usable[$picked]['name'],
        'secret' => $password,
        'calendar' => $picked,
        'home' => $home,
    ];
}

/** The account's calendars ITFlow's events can go in - address => name. */
function calendarSyncCaldavCalendars(array $connection) {
    [$calendars] = calendarSyncCaldavList(calendarSyncCaldavAuth($connection), $connection['calendar_connection_home']);
    $usable = [];
    foreach ($calendars as $url => $calendar) {
        if ($calendar['events'] && $calendar['writable']) {
            $usable[$url] = $calendar['name'];
        }
    }
    return $usable;
}

/** [username, password] of a connection. */
function calendarSyncCaldavAuth(array $connection) {
    $password = calendarSyncSecret($connection['calendar_connection_secret']);
    if ($password === '') {
        throw new RuntimeException('Sign in again - click Reconnect.');
    }
    return [$connection['calendar_connection_account'], $password];
}

/** An event as an iCalendar resource - its times in UTC, or an all-day one's dates. */
function calendarSyncCaldavIcs(array $event, $uid) {
    $item = [
        'uid' => $uid,
        'start' => $event['start'],
        // icsEventLines() takes an all-day event's last day
        'end' => $event['all_day'] ? date('Y-m-d', strtotime($event['end'] . ' -1 day')) : $event['end'],
        'all_day' => $event['all_day'],
        'summary' => $event['title'],
        'location' => $event['location'],
        'description' => $event['description'],
        'categories' => 'ITFlow',
    ];
    $lines = array_merge(['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//ITFlow//ITFlow Calendar Sync//EN'], icsEventLines($item, date_default_timezone_get(), false), ['END:VCALENDAR']);
    $ics = '';
    foreach ($lines as $line) {
        $ics .= icsFoldLine($line) . "\r\n";
    }
    return $ics;
}

function calendarSyncCaldavPut(array $connection, array $event, $remote_id, $key) {
    $user_id = intval($connection['calendar_connection_user_id']);
    $url = $remote_id !== '' ? $remote_id : rtrim($connection['calendar_connection_calendar'], '/') . "/itflow-$user_id-$key.ics";
    $response = calendarSyncCaldavCall(calendarSyncCaldavAuth($connection), 'PUT', $url,
        calendarSyncCaldavIcs($event, CALENDAR_SYNC_CALDAV_UID . "$user_id-$key@" . calendarHost()), null, ['Content-Type: text/calendar; charset=utf-8']);
    if (!in_array($response['status'], [200, 201, 204], true)) {
        throw new RuntimeException(calendarSyncCaldavError($response, 'Putting it in your calendar'));
    }
    return ['id' => $url, 'etag' => (string) ($response['headers']['etag'] ?? '')];
}

function calendarSyncCaldavDelete(array $connection, $remote_id, $etag) {
    $response = calendarSyncCaldavCall(calendarSyncCaldavAuth($connection), 'DELETE', $remote_id);
    if (!in_array($response['status'], [200, 204, 404, 410], true)) {
        throw new RuntimeException(calendarSyncCaldavError($response, 'Taking it out of your calendar'));
    }
}

/** The events as the calendar has them now - a calendar-multiget of 50 at a time. */
function calendarSyncCaldavGet(array $connection, array $remote_ids) {
    $auth = calendarSyncCaldavAuth($connection);
    $calendar = $connection['calendar_connection_calendar'];
    $found = [];
    foreach (array_chunk($remote_ids, 50, true) as $chunk) {
        $hrefs = '';
        foreach ($chunk as $url) {
            $hrefs .= '<d:href>' . htmlspecialchars(parse_url($url, PHP_URL_PATH), ENT_XML1) . '</d:href>';
        }
        $response = calendarSyncCaldavCall($auth, 'REPORT', $calendar, '<?xml version="1.0" encoding="utf-8"?><c:calendar-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:prop><d:getetag/><c:calendar-data/></d:prop>' . $hrefs . '</c:calendar-multiget>', 1);
        if ($response['status'] !== 207) {
            throw new RuntimeException(calendarSyncCaldavError($response, 'Checking your calendar'));
        }
        // By path, as the server writes it or not escaped
        $responses = [];
        foreach (calendarSyncCaldavResponses($calendar, $response['body']) as $at => $one) {
            $responses[rawurldecode((string) parse_url($at, PHP_URL_PATH))] = $one;
        }
        foreach ($chunk as $key => $url) {
            $one = $responses[rawurldecode((string) parse_url($url, PHP_URL_PATH))] ?? null;
            if (!$one) {
                continue;
            }
            if (in_array($one['status'], [404, 410], true)) {
                $found[$key] = null;
                continue;
            }
            if ($one['prop']) {
                $one['xpath']->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
                $events = calendarSyncCaldavEvents((string) $one['xpath']->evaluate('string(c:calendar-data)', $one['prop']));
                $read = $events ? calendarSyncCaldavRead($events[0], $url) : null;
                $found[$key] = $read && !$read['cancelled'] ? $read : null;
            }
        }
    }
    return $found;
}

/** The appointments in each of the agent's own calendars between two times, repeats expanded by the server. */
function calendarSyncCaldavBusy(array $connection, $from, $to) {
    $auth = calendarSyncCaldavAuth($connection);
    [$calendars] = calendarSyncCaldavList($auth, $connection['calendar_connection_home']);
    $range = 'start="' . gmdate('Ymd\THis\Z', strtotime($from)) . '" end="' . gmdate('Ymd\THis\Z', strtotime($to)) . '"';
    $body = '<?xml version="1.0" encoding="utf-8"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
        . "<d:prop><d:getetag/><c:calendar-data><c:expand $range/></c:calendar-data></d:prop>"
        . "<c:filter><c:comp-filter name=\"VCALENDAR\"><c:comp-filter name=\"VEVENT\"><c:time-range $range/></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>";
    $events = [];
    foreach ($calendars as $url => $calendar) {
        if (!$calendar['events'] || !$calendar['writable'] || !$calendar['own']) {
            continue;
        }
        $response = calendarSyncCaldavCall($auth, 'REPORT', $url, $body, 1);
        if ($response['status'] !== 207) {
            throw new RuntimeException(calendarSyncCaldavError($response, 'Reading your calendar "' . $calendar['name'] . '"'));
        }
        foreach (calendarSyncCaldavResponses($url, $response['body']) as $href => $one) {
            if (!$one['prop']) {
                continue;
            }
            $one['xpath']->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
            foreach (calendarSyncCaldavEvents((string) $one['xpath']->evaluate('string(c:calendar-data)', $one['prop'])) as $vevent) {
                // A repeating one the server didn't expand: its first time only, as it says
                $read = calendarSyncCaldavRead($vevent, $href);
                if ($read['start'] !== '' && $read['end'] !== '') {
                    $events[] = $read;
                }
            }
        }
    }
    return $events;
}

/** The VEVENTs of an iCalendar text, each property name => ['params' => [NAME => value], 'value'] - the first of each, alarms left out. */
function calendarSyncCaldavEvents($ics) {
    $lines = explode("\n", preg_replace("/\n[ \t]/", '', str_replace(["\r\n", "\r"], "\n", (string) $ics)));
    $events = [];
    $event = null;
    $inside = 0;
    foreach ($lines as $line) {
        $line = rtrim($line);
        if ($event === null) {
            if (strcasecmp($line, 'BEGIN:VEVENT') === 0) {
                $event = [];
                $inside = 0;
            }
            continue;
        }
        if (stripos($line, 'BEGIN:') === 0) {
            $inside++;
        } elseif (stripos($line, 'END:') === 0) {
            if ($inside === 0) {
                $events[] = $event;
                $event = null;
            } else {
                $inside--;
            }
        } elseif ($inside === 0 && preg_match('/^([A-Za-z0-9-]+)((?:;[^:;"]+=(?:"[^"]*"|[^:;"]*))*):(.*)$/', $line, $match)) {
            $name = strtoupper($match[1]);
            if (isset($event[$name])) {
                continue;
            }
            $params = [];
            preg_match_all('/;([^=;]+)=("[^"]*"|[^;]*)/', $match[2], $found, PREG_SET_ORDER);
            foreach ($found as [, $param, $value]) {
                $params[strtoupper($param)] = trim($value, '"');
            }
            $event[$name] = ['params' => $params, 'value' => $match[3]];
        }
    }
    return $events;
}

/** A TEXT value as written - its escapes undone. */
function calendarSyncCaldavText(?array $property) {
    return $property === null ? '' : preg_replace_callback('/\\\\(.)/', function ($match) {
        return in_array($match[1], ['n', 'N'], true) ? "\n" : $match[1];
    }, $property['value']);
}

/** A DATE or DATE-TIME property on ITFlow's clock: ['Y-m-d H:i:s', false], or ['Y-m-d', true] for a date. Null when it isn't one. */
function calendarSyncCaldavTime(?array $property) {
    if ($property === null) {
        return null;
    }
    $value = trim($property['value']);
    if (($property['params']['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $value)) {
        return preg_match('/^(\d{4})(\d\d)(\d\d)$/', $value, $match) ? ["$match[1]-$match[2]-$match[3]", true] : null;
    }
    if (!preg_match('/^(\d{8}T\d{6})(Z?)$/', $value, $match)) {
        return null;
    }
    $zone = null;
    if ($match[2] === 'Z') {
        $zone = new DateTimeZone('UTC');
    } elseif (!empty($property['params']['TZID'])) {
        $tzid = $property['params']['TZID'];
        // A zone by its IANA name - or a Windows one, as Outlook writes - else ITFlow's own
        foreach ([$tzid, class_exists('IntlTimeZone') ? (string) IntlTimeZone::getIDForWindowsID($tzid) : ''] as $name) {
            try {
                $zone = $name !== '' ? new DateTimeZone($name) : null;
            } catch (Exception $e) {
                $zone = null;
            }
            if ($zone) {
                break;
            }
        }
    }
    $time = DateTime::createFromFormat('Ymd\THis', $match[1], $zone ?: new DateTimeZone(date_default_timezone_get()));
    if (!$time) {
        return null;
    }
    return [$time->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'), false];
}

/** A VEVENT as the sync compares it and reads busy times: id (its resource's address), uid, title, start, end, all_day, location, private, show_as, cancelled, ours. */
function calendarSyncCaldavRead(array $vevent, $url) {
    $start = calendarSyncCaldavTime($vevent['DTSTART'] ?? null);
    $end = calendarSyncCaldavTime($vevent['DTEND'] ?? null);
    $all_day = $start ? $start[1] : false;
    if ($start && !$end) {
        // DURATION, or the day itself, or the moment itself
        $length = $all_day ? 'P1D' : 'PT0S';
        if (!empty($vevent['DURATION']['value']) && preg_match('/^P[0-9WDTHMS]+$/', $vevent['DURATION']['value'])) {
            $length = $vevent['DURATION']['value'];
        }
        try {
            $at = (new DateTime($start[0]))->add(new DateInterval($length));
            $end = [$at->format($all_day ? 'Y-m-d' : 'Y-m-d H:i:s'), $all_day];
        } catch (Exception $e) {
            $end = $start;
        }
    }
    $status = strtoupper(trim($vevent['STATUS']['value'] ?? ''));
    $show_as = 'busy';
    if (strtoupper(trim($vevent['X-MICROSOFT-CDO-BUSYSTATUS']['value'] ?? '')) === 'OOF') {
        $show_as = 'oof';
    } elseif (strtoupper(trim($vevent['TRANSP']['value'] ?? '')) === 'TRANSPARENT') {
        $show_as = 'free';
    } elseif ($status === 'TENTATIVE') {
        $show_as = 'tentative';
    }
    $uid = trim($vevent['UID']['value'] ?? '');
    return [
        'id' => $url,
        'uid' => $uid,
        'title' => calendarSyncCaldavText($vevent['SUMMARY'] ?? null),
        'start' => $start[0] ?? '',
        'end' => $end[0] ?? '',
        'all_day' => $all_day,
        'location' => calendarSyncCaldavText($vevent['LOCATION'] ?? null),
        'private' => in_array(strtoupper(trim($vevent['CLASS']['value'] ?? '')), ['PRIVATE', 'CONFIDENTIAL'], true),
        'show_as' => $show_as,
        'cancelled' => $status === 'CANCELLED',
        'ours' => strpos($uid, CALENDAR_SYNC_CALDAV_UID) === 0,
    ];
}
