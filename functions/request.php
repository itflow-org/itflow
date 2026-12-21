<?php

// Request/client detection (IP, UA, browser, OS), response helpers, and outbound HTTP
// Split from the former monolithic functions.php


/*
 * Form-encoded POST, used for the OAuth token endpoints. Lived in both cron/mail_queue.php
 * and cron/ticket_email_parser.php as identical copies until cron/cron.php began running
 * them in one process, where the second declaration is a fatal error.
 */
function httpFormPost(string $url, array $fields): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields, '', '&'));
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    return [
        'ok' => ($raw !== false && $code >= 200 && $code < 300),
        'body' => $raw,
        'code' => $code,
        'err' => $err,
    ];
}

function getUserAgent() {
    return $_SERVER['HTTP_USER_AGENT'];
}

function getIP() {

    // Default way to get IP
    $ip = $_SERVER['REMOTE_ADDR'];

    // Allow overrides via config.php in-case we use a proxy - https://docs.itflow.org/config_php
    if (defined("CONST_GET_IP_METHOD") && CONST_GET_IP_METHOD == "HTTP_X_FORWARDED_FOR") {
        $ip = explode(',', getenv('HTTP_X_FORWARDED_FOR'))[0] ?? $_SERVER['REMOTE_ADDR'];
    } elseif (defined("CONST_GET_IP_METHOD") && CONST_GET_IP_METHOD == "HTTP_CF_CONNECTING_IP") {
        $ip = $_SERVER["HTTP_CF_CONNECTING_IP"] ?? $_SERVER['REMOTE_ADDR'];
    }

    // Abort if something isn't right
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        error_log("ITFlow - Could not validate remote IP address");
        error_log("ITFlow - IP was [$ip] using method " . CONST_GET_IP_METHOD);
        exit("Potential Security Violation");
    }

    return $ip;
}

function getWebBrowser($user_browser) {
    $browser        =   "-";
    $browser_array  =   array(
        '/msie/i'       =>  "<i class='fab fa-fw fa-internet-explorer text-secondary'></i> Internet Explorer",
        '/firefox/i'    =>  "<i class='fab fa-fw fa-firefox text-secondary'></i> Firefox",
        '/safari/i'     =>  "<i class='fab fa-fw fa-safari text-secondary'></i> Safari",
        '/chrome/i'     =>  "<i class='fab fa-fw fa-chrome text-secondary'></i> Chrome",
        '/edg/i'        =>  "<i class='fab fa-fw fa-edge text-secondary'></i> Edge",
        '/opr/i'        =>  "<i class='fab fa-fw fa-opera text-secondary'></i> Opera",
        '/ddg/i'        =>  "<i class='fas fa-fw fa-globe text-secondary'></i> DuckDuckGo"
    );
    foreach ($browser_array as $regex => $value) {
        if (preg_match($regex, $user_browser)) {
            $browser    =   $value;
        }
    }
    return $browser;
}

function getOS($user_os) {
    $os_platform    =   "-";
    $os_array       =   array(
        '/windows/i'            =>  "<i class='fab fa-fw fa-windows text-secondary'></i> Windows",
        '/macintosh|mac os x/i' =>  "<i class='fab fa-fw fa-apple text-secondary'></i> MacOS",
        '/linux/i'              =>  "<i class='fab fa-fw fa-linux text-secondary'></i> Linux",
        '/ubuntu/i'             =>  "<i class='fab fa-fw fa-ubuntu text-secondary'></i> Ubuntu",
        '/fedora/i'             =>  "<i class='fab fa-fw fa-fedora text-secondary'></i> Fedora",
        '/iphone/i'             =>  "<i class='fab fa-fw fa-apple text-secondary'></i> iPhone",
        '/ipad/i'               =>  "<i class='fab fa-fw fa-apple text-secondary'></i> iPad",
        '/android/i'            =>  "<i class='fab fa-fw fa-android text-secondary'></i> Android"
    );
    foreach ($os_array as $regex => $value) {
        if (preg_match($regex, $user_os)) {
            $os_platform    =   $value;
        }
    }
    return $os_platform;
}

function isMobile()
{
    // Check if the user agent is a mobile device
    return preg_match('/(android|avantgo|blackberry|bolt|boost|cricket|docomo|fone|hiptop|mini|opera mini|palm|phone|pie|tablet|up.browser|up.link|webos|wos)/i', $_SERVER['HTTP_USER_AGENT'] ?? '');
}

// Redirect Function
function redirect($url = null, $permanent = false) {
    // Use referer if no URL is provided
    if (!$url) {
        $url = $_SERVER['HTTP_REFERER'] ?? 'index.php';
    }

    // Asked for from a page that draws itself again in place (agent/js/ticket_live.js): where it would have gone, for it to
    // decide - the same page again in place, anywhere else by going there. The message for it stays in the session
    if (($_SERVER['HTTP_X_ITFLOW_LIVE'] ?? '') === '1' && !headers_sent()) {
        header('Content-Type: application/json');
        echo json_encode(['redirect' => (string) $url]);
        exit;
    }

    if (!headers_sent()) {
        header('Location: ' . $url, true, $permanent ? 301 : 302);
        exit;
    } else {
        // Fallback for headers already sent
        echo '<script>window.location.href = ' . json_encode((string) $url, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';</script>';
        echo '<noscript><meta http-equiv="refresh" content="0;url=' . escapeHtml($url) . '"></noscript>';
        exit;
    }
}

/*
 * A New Contact, New Location or New Vendor window opened by the + beside a picker in another
 * window (quickAddButton(), js/quick_add.js) posts inline=1: answer it with the new record for the
 * picker - ['ok' => true, 'value', 'label', 'message'] - or ['ok' => false, 'error'], in place of
 * a message and a reload. Does nothing for an ordinary post.
 */
function inlineSaveAnswer(array $answer): void {
    if (empty($_POST['inline'])) {
        return;
    }
    header('Content-Type: application/json');
    echo json_encode($answer);
    exit;
}

/*
 * The message after an action. One sentence ends without a full stop, two or more keep theirs -
 * written that way, and held to it here for a message made elsewhere (a check's error, an exception).
 */
function flashAlert(string $message, string $type = 'success'): void {
    $text = trim(preg_replace('/\s+/', ' ', preg_replace('/<[^>]*>/', ' ', $message)));
    if (substr($message, -1) === '.' && substr($message, -3) !== '...' && !preg_match('/[.!?]["\')]?\s+["(]?[A-Z0-9]/', $text)) {
        $message = substr($message, 0, -1);
    }
    $_SESSION['alert_type'] = $type;
    $_SESSION['alert_message'] = $message;
    // A new message carries no Undo until undoOffer() gives it one (functions/undo.php)
    unset($_SESSION['alert_undo']);
}

/**
 * A slow call made from a page - to an RMM, an AI provider - with the session let go meanwhile, so
 * the agent's other pages don't wait on it. It is taken back after, for the message. What $call
 * returns.
 */
function withoutSession(callable $call)
{
    $held = session_status() === PHP_SESSION_ACTIVE;
    if ($held) {
        session_write_close();
    }
    try {
        return $call();
    } finally {
        if ($held && !headers_sent()) {
            session_start();
        }
    }
}
