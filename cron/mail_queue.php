<?php
// Set working directory to the directory this cron script lives at.
chdir(dirname(__FILE__));

// Ensure we're running from command line
if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

// Prevent overlapping runs of this script
$cron_lock_script = __FILE__;
require_once "includes/cron_lock.php";

require_once "../config.php";
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";
require_once "../libs/vendor/autoload.php";

// PHP Mailer Libs
require_once "../libs/PHPMailer/src/Exception.php";
require_once "../libs/PHPMailer/src/PHPMailer.php";
require_once "../libs/PHPMailer/src/SMTP.php";
require_once "../libs/PHPMailer/src/OAuthTokenProvider.php";
require_once "../libs/PHPMailer/src/OAuth.php";

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\OAuthTokenProvider;

if (!defined('GOOGLE_OAUTH_TOKEN_URL')) {
    define('GOOGLE_OAUTH_TOKEN_URL', 'https://oauth2.googleapis.com/token');
}

if (!defined('MICROSOFT_OAUTH_BASE_URL')) {
    define('MICROSOFT_OAUTH_BASE_URL', 'https://login.microsoftonline.com/');
}

/** =======================================================================
 *  XOAUTH2 Token Provider for PHPMailer (simple “static” provider)
 * ======================================================================= */
class StaticTokenProvider implements OAuthTokenProvider {
    private string $email;
    private string $accessToken;
    public function __construct(string $email, string $accessToken) {
        $this->email = $email;
        $this->accessToken = $accessToken;
    }
    public function getOauth64(): string {
        $auth = "user={$this->email}\x01auth=Bearer {$this->accessToken}\x01\x01";
        return base64_encode($auth);
    }
}

/** =======================================================================
 *  Load settings
 * ======================================================================= */
$sql_settings = mysqli_query($mysqli, "SELECT config_enable_cron, config_mail_oauth_access_token,
    config_mail_oauth_access_token_expires_at, config_mail_oauth_client_id,
    config_mail_oauth_client_secret, config_mail_oauth_refresh_token,
    config_mail_oauth_tenant_id, config_smtp_encryption, config_smtp_host,
    config_smtp_password, config_smtp_port, config_smtp_provider, config_smtp_username FROM settings WHERE company_id = 1");
$row = mysqli_fetch_assoc($sql_settings);

$config_enable_cron      = intval($row['config_enable_cron']);

// SMTP baseline
$config_smtp_host        = $row['config_smtp_host'];
$config_smtp_username    = $row['config_smtp_username'];
$config_smtp_password    = $row['config_smtp_password'];
$config_smtp_port        = intval($row['config_smtp_port']);
$config_smtp_encryption  = $row['config_smtp_encryption'];

// SMTP provider + shared OAuth fields
$config_smtp_provider                      = $row['config_smtp_provider']; // 'standard_smtp' | 'google_oauth' | 'microsoft_oauth'
$config_mail_oauth_client_id               = $row['config_mail_oauth_client_id'] ?? '';
$config_mail_oauth_client_secret           = $row['config_mail_oauth_client_secret'] ?? '';
$config_mail_oauth_tenant_id               = $row['config_mail_oauth_tenant_id'] ?? '';
$config_mail_oauth_refresh_token           = $row['config_mail_oauth_refresh_token'] ?? '';
$config_mail_oauth_access_token            = $row['config_mail_oauth_access_token'] ?? '';
$config_mail_oauth_access_token_expires_at = $row['config_mail_oauth_access_token_expires_at'] ?? '';

// Switched off isn't an error - Maintenance > Cron shows why it stopped
if ($config_enable_cron == 0) {
    cronJobStop("Cron: is not enabled -- Quitting..");
}

// The demo sends no email - what was queued is cancelled, and still shows in Maintenance > Mail
// Queue with why (functions/demo.php)
if (demoModeOn()) {
    mysqli_query($mysqli, "UPDATE email_queue SET email_status = " . MAIL_QUEUE_CANCELLED . ", email_failed_at = NOW()"
        . mailQueueErrorSql("Not sent - this is the demo, which sends no email") . " WHERE email_status IN (0, 2)");
    cronJobStop("Demo - no email is sent");
}

// Development mode sends every email to the test inbox (sendQueueEmail()) - with none set in
// config.php, what was queued is cancelled the same way (functions/dev_mode.php)
if (devModeOn() && devModeMailTo() === '') {
    mysqli_query($mysqli, "UPDATE email_queue SET email_status = " . MAIL_QUEUE_CANCELLED . ", email_failed_at = NOW()"
        . mailQueueErrorSql("Not sent - development mode, with no test inbox in config.php") . " WHERE email_status IN (0, 2)");
    cronJobStop("Development mode with no test inbox - no email is sent");
}

// Nothing to send through isn't an error either - an App Logs entry every minute buried the real ones
if (empty($config_smtp_provider)) {
    cronJobStop("No mail server is set up to send through - see Admin > Settings > Mail");
}

/** =======================================================================
 *  Mail OAuth helpers + sender function
 * ======================================================================= */
function tokenIsExpired(?string $expires_at): bool {
    if (empty($expires_at)) {
        return true;
    }

    $ts = strtotime($expires_at);

    if ($ts === false) {
        return true;
    }

    return ($ts - 60) <= time();
}

function persistMailOauthTokens(string $access_token, string $expires_at, ?string $refresh_token = null): void {
    global $mysqli;

    $access_token_esc = mysqli_real_escape_string($mysqli, $access_token);
    $expires_at_esc = mysqli_real_escape_string($mysqli, $expires_at);

    $refresh_sql = '';
    if (!empty($refresh_token)) {
        $refresh_token_esc = mysqli_real_escape_string($mysqli, $refresh_token);
        $refresh_sql = ", config_mail_oauth_refresh_token = '{$refresh_token_esc}'";
    }

    mysqli_query($mysqli, "UPDATE settings SET config_mail_oauth_access_token = '{$access_token_esc}', config_mail_oauth_access_token_expires_at = '{$expires_at_esc}'{$refresh_sql} WHERE company_id = 1");

    // This run's copy too, so the next email uses the new token rather than fetching another
    $GLOBALS['config_mail_oauth_access_token'] = $access_token;
    $GLOBALS['config_mail_oauth_access_token_expires_at'] = $expires_at;
    if (!empty($refresh_token)) {
        $GLOBALS['config_mail_oauth_refresh_token'] = $refresh_token;
    }
}

function refreshMailOauthAccessToken(string $provider, string $oauth_client_id, string $oauth_client_secret, string $oauth_tenant_id, string $oauth_refresh_token): ?array {
    $result = null;
    $response = null;

    if (!empty($oauth_client_id) && !empty($oauth_client_secret) && !empty($oauth_refresh_token)) {
        if ($provider === 'google_oauth') {
            $response = httpFormPost(GOOGLE_OAUTH_TOKEN_URL, [
                'client_id' => $oauth_client_id,
                'client_secret' => $oauth_client_secret,
                'refresh_token' => $oauth_refresh_token,
                'grant_type' => 'refresh_token',
            ]);
        } elseif ($provider === 'microsoft_oauth' && !empty($oauth_tenant_id)) {
            $token_url = MICROSOFT_OAUTH_BASE_URL . rawurlencode($oauth_tenant_id) . "/oauth2/v2.0/token";
            $response = httpFormPost($token_url, [
                'client_id' => $oauth_client_id,
                'client_secret' => $oauth_client_secret,
                'refresh_token' => $oauth_refresh_token,
                'grant_type' => 'refresh_token',
                'scope' => MAIL_MICROSOFT_EXCHANGE_SCOPE, // the refresh token may last have been renewed for Graph (functions/mail_graph.php)
            ]);
        }
    }

    if (is_array($response) && !empty($response['ok'])) {
        $json = json_decode($response['body'], true);

        if (is_array($json) && !empty($json['access_token'])) {
            $expires_at = date('Y-m-d H:i:s', time() + (int)($json['expires_in'] ?? 3600));
            $result = [
                'access_token' => $json['access_token'],
                'expires_at' => $expires_at,
                'refresh_token' => $json['refresh_token'] ?? null,
            ];
        }
    }

    return $result;
}

function resolveMailOauthAccessToken(string $provider, string $oauth_client_id, string $oauth_client_secret, string $oauth_tenant_id, string $oauth_refresh_token, string $oauth_access_token, string $oauth_access_token_expires_at): ?string {
    if (!empty($oauth_access_token) && !tokenIsExpired($oauth_access_token_expires_at)) {
        return $oauth_access_token;
    }

    $tokens = refreshMailOauthAccessToken($provider, $oauth_client_id, $oauth_client_secret, $oauth_tenant_id, $oauth_refresh_token);

    if (!is_array($tokens) || empty($tokens['access_token']) || empty($tokens['expires_at'])) {
        return null;
    }

    persistMailOauthTokens($tokens['access_token'], $tokens['expires_at'], $tokens['refresh_token'] ?? null);

    return $tokens['access_token'];
}

function sendQueueEmail(
    string $provider,
    string $host,
    int    $port,
    string $encryption,
    string $username,
    string $password,
    string $from_email,
    string $from_name,
    string $to_email,
    string $to_name,
    string $subject,
    string $html_body,
    string $ics_str,
    string $attachments_json,
    string $oauth_client_id,
    string $oauth_client_secret,
    string $oauth_tenant_id,
    string $oauth_refresh_token,
    string $oauth_access_token,
    string $oauth_access_token_expires_at,
    string $cc_json = '',
    string $headers_json = ''
) {
    // The people copied in, and the headers that keep a ticket's conversation together (functions/mail_queue.php)
    $cc = mailQueueCc($cc_json);
    $headers = mailQueueHeaders($headers_json);

    // Development mode: to the test inbox instead, its real recipients at the front of the subject (functions/dev_mode.php)
    if (devModeOn()) {
        $subject = '[DEV to ' . $to_email . ($cc ? ', cc ' . implode(', ', array_column($cc, 'email')) : '') . '] ' . $subject;
        $to_email = devModeMailTo();
        $to_name = '';
        $cc = [];
    }

    // Google and Microsoft each expose exactly one XOAUTH2 SMTP endpoint, so the
    // stored host/port/encryption are overridden rather than used as a fallback -
    // the same thing cron/ticket_email_parser.php already does on the IMAP side.
    //
    // These used to apply only when the columns were blank, which quietly broke
    // every install that moved from Standard SMTP to OAuth: the old server is
    // still sitting in config_smtp_host/port/encryption, the settings page hides
    // those fields for OAuth providers so there is no way to clear them, and the
    // send then pointed an M365 bearer token at the previous mail host. Only a
    // fresh install, where the columns happened to be empty, ever worked.
    if ($provider === 'google_oauth') {
        $host       = 'smtp.gmail.com';
        $port       = 587;
        $encryption = 'tls';
        if (!$username) $username = $from_email;
    } elseif ($provider === 'microsoft_oauth') {
        $host       = 'smtp.office365.com';
        $port       = 587;
        $encryption = 'tls';
        if (!$username) $username = $from_email;
    }

    $mail = new PHPMailer(true);
    $mail->CharSet   = "UTF-8";
    $mail->SMTPDebug = 0;
    $mail->isSMTP();
    $mail->Host = $host;
    $mail->Port = $port;
    // Bound the SMTP conversation. Without this an unresponsive mail server can
    // hold the cron lock open indefinitely and stall the whole queue.
    $mail->Timeout = 30;

    $enc = strtolower($encryption);
    if ($enc === '' || $enc === 'none') {
        $mail->SMTPAutoTLS = false;
        $mail->SMTPSecure  = false;
        $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
    } else {
        $mail->SMTPSecure = $enc; // 'tls' | 'ssl'
    }

    // Microsoft 365 sends through Microsoft Graph when the app has Mail.Send - no SMTP sign-in then
    // (functions/mail_graph.php). Microsoft refusing Graph stops this email with its reason.
    $graph_token = $provider === 'microsoft_oauth' ? mailGraphToken('Mail.Send') : null;

    if ($graph_token === null && ($provider === 'google_oauth' || $provider === 'microsoft_oauth')) {
        // XOAUTH2
        $mail->SMTPAuth = true;
        $mail->AuthType = 'XOAUTH2';
        $mail->Username = $username;

        $access_token = resolveMailOauthAccessToken(
            $provider,
            trim($oauth_client_id),
            trim($oauth_client_secret),
            trim($oauth_tenant_id),
            trim($oauth_refresh_token),
            trim($oauth_access_token),
            trim($oauth_access_token_expires_at)
        );

        if (empty($access_token)) {
            throw new Exception("Missing OAuth access token for XOAUTH2 SMTP.");
        }

        $mail->setOAuth(new StaticTokenProvider($username, $access_token));
    } else {
        // Standard SMTP (with or without auth)
        $mail->SMTPAuth = !empty($username);
        $mail->Username = $username ?: '';
        $mail->Password = $password ?: '';
    }

    // Recipients & content
    $mail->setFrom($from_email, $from_name);
    $mail->addAddress($to_email, $to_name);
    foreach ($cc as $person) {
        $mail->addCC($person['email'], $person['name']);
    }
    $mail->isHTML(true);
    $mail->Subject = $subject;
    $mail->Body = $html_body;

    // Its own Message-ID, and the emails it answers - a mail program keeps a ticket's emails together by them, and a
    // reply names them back, so the email parser finds its ticket whatever its subject says. A big email sent through
    // Microsoft Graph as a draft goes without the last two (mailGraphSendLarge()) - its subject still finds the ticket
    foreach ($headers as $name => $value) {
        if ($name === 'Message-ID') {
            $mail->MessageID = $value;
        } else {
            $mail->addCustomHeader($name, $value);
        }
    }

    // A meeting invitation or cancellation goes in as its own text/calendar part
    // beside the HTML - the way calendar apps send them, and the only way Outlook
    // shows one as a meeting rather than a file. Only a meeting does: one with an
    // organiser and attendees (an event's invitation). Microsoft 365 turns that part
    // into a meeting as it takes the email, and refuses one with nobody in it -
    // "data not accepted" - so a calendar file without them (a ticket's booking and
    // its cancellation) is attached like a published event to add. PHPMailer only
    // builds the part when there are no file attachments or pictures in the
    // message either, so those also travel as an attached invite.ics.
    if (!empty($ics_str)) {
        $meeting = preg_match('/^METHOD:(REQUEST|CANCEL)\r?$/m', $ics_str) && preg_match('/^ORGANIZER[;:]/m', $ics_str) && preg_match('/^ATTENDEE[;:]/m', $ics_str);
        if ($meeting && empty($attachments_json)) {
            $mail->Ical = $ics_str;
            $mail->AltBody = $mail->html2text($html_body);
        } else {
            $mail->addStringAttachment($ics_str, 'invite.ics', 'base64', 'text/calendar');
        }
    }

    // File attachments arrive as a manifest of app-root-relative paths. Each one is
    // resolved and confirmed to still be inside uploads/ before it is attached - the
    // same guard the ticket attachment download endpoints apply - and a file that
    // has been deleted since the message was queued is simply skipped.
    if (!empty($attachments_json)) {

        $attachment_manifest = json_decode($attachments_json, true);
        $uploads_base = realpath(__DIR__ . '/../uploads');

        if (is_array($attachment_manifest) && $uploads_base !== false) {
            foreach ($attachment_manifest as $attachment) {

                if (empty($attachment['path']) || empty($attachment['name'])) {
                    continue;
                }

                $attachment_path = realpath(__DIR__ . '/../' . $attachment['path']);

                if ($attachment_path === false || strpos($attachment_path, $uploads_base) !== 0) {
                    continue;
                }

                // A picture that was in the message as data goes in inline, where its cid: points (emailInlineImages())
                if (!empty($attachment['cid'])) {
                    $mail->addEmbeddedImage($attachment_path, (string) $attachment['cid'], basename($attachment['name']));
                } else {
                    $mail->addAttachment($attachment_path, basename($attachment['name']));
                }
            }
        }
    }

    if ($graph_token !== null) {
        mailGraphSend($mail, $graph_token);
        return true;
    }

    try {
        $mail->send();
    } catch (Exception $e) {
        // PHPMailer names the step that failed ("data not accepted"); the mail server's reply says why - keep it with the email
        $smtp = $mail->getSMTPInstance()->getError();
        $detail = trim(preg_replace('/\s+/', ' ', (string) ($smtp['detail'] ?? '')));
        if ($detail !== '' && strpos($e->getMessage(), $detail) === false) {
            $code = trim(($smtp['smtp_code'] ?? '') . ' ' . ($smtp['smtp_code_ex'] ?? ''));
            throw new Exception($e->getMessage() . ' The mail server said: ' . ($code !== '' ? "$code " : '') . $detail, $e->getCode(), $e);
        }
        throw $e;
    }
    return true;
}

/** =======================================================================
 *  RECOVER: status = 1 (Sending) left behind by a run that died
 *
 *  Nothing else in the codebase ever selects status 1, so without this a row
 *  claimed by a run that was killed mid-send stays 'Sending' forever and is never
 *  delivered. The cron lock above guarantees no other run of this script is in
 *  progress, so any row still sitting at status 1 is by definition orphaned and
 *  safe to reclaim. It is moved to failed rather than queued so it inherits the
 *  retry pass's 30 minute backoff and attempt cap instead of retrying instantly.
 *
 *  This can re-send a message that did go out but died before being marked sent.
 *  That trade is deliberate: a duplicate is recoverable, an invoice that silently
 *  never arrives is not.
 * ======================================================================= */
mysqli_query($mysqli, "UPDATE email_queue SET email_status = 2, email_failed_at = NOW(), email_attempts = email_attempts + 1"
    . mailQueueErrorSql('The run sending it stopped part-way through, so it is tried again') . " WHERE email_status = 1");
$orphaned_emails = mysqli_affected_rows($mysqli);
if ($orphaned_emails > 0) {
    logApp("Cron-Mail-Queue", "warning", "Recovered $orphaned_emails email(s) left in a sending state by a previous run - queued for retry.");
}

/** =======================================================================
 *  SEND: status = 0 (Queued)
 * ======================================================================= */
// The copied in and the headers - once the 4.2.6 update has made their columns
$thread_columns = ticketMailThreadReady() ? 'email_cc, email_headers' : "'' AS email_cc, '' AS email_headers";

$sql_queue = mysqli_query($mysqli, "SELECT email_attachments, email_cal_str, email_content, email_from, email_from_name, email_id,
    email_recipient, email_recipient_name, email_subject, $thread_columns FROM email_queue WHERE email_status = 0 AND email_queued_at <= NOW()");

if (mysqli_num_rows($sql_queue) > 0) {
    while ($rowq = mysqli_fetch_assoc($sql_queue)) {
        $email_id             = (int)$rowq['email_id'];
        $email_from           = $rowq['email_from'];
        $email_from_name      = $rowq['email_from_name'];
        $email_recipient      = $rowq['email_recipient'];
        $email_recipient_name = $rowq['email_recipient_name'];
        $email_subject        = $rowq['email_subject'];
        $email_content        = $rowq['email_content'];
        $email_ics_str        = $rowq['email_cal_str'];
        $email_attachments    = $rowq['email_attachments'];

        // Check sender
        if (!filter_var($email_from, FILTER_VALIDATE_EMAIL)) {
            $email_from_logging = escapeSql($rowq['email_from']);
            $why = (trim((string) $email_from) === '' ? 'It has no from address' : "The from address isn't one: $email_from") . ' - the addresses are set in Settings > Mail > From addresses';
            mysqli_query($mysqli, "UPDATE email_queue SET email_status = 2, email_attempts = 99, email_failed_at = NOW()" . mailQueueErrorSql($why) . " WHERE email_id = $email_id");
            logApp("Cron-Mail-Queue", "Error", "Failed to send email #$email_id due to invalid sender address: $email_from_logging - check configuration in settings.");
            appNotify("Mail", "Failed to send email #$email_id due to invalid sender address");
            continue;
        }

        // Claim the row - the conditional UPDATE is the lock. If another run already took
        // this email, skip it rather than sending the client a second copy.
        mysqli_query($mysqli, "UPDATE email_queue SET email_status = 1 WHERE email_id = $email_id AND email_status = 0");
        if (mysqli_affected_rows($mysqli) !== 1) {
            continue;
        }

        // Basic recipient syntax check
        if (!filter_var($email_recipient, FILTER_VALIDATE_EMAIL)) {
            mysqli_query($mysqli, "UPDATE email_queue SET email_status = 2, email_attempts = 99, email_failed_at = NOW()" . mailQueueErrorSql("The address it is to isn't an email address") . " WHERE email_id = $email_id");
            $email_to_logging = escapeSql($email_recipient);
            $email_subject_logging = escapeSql($rowq['email_subject']);
            logApp("Cron-Mail-Queue", "Error", "Failed to send email: $email_id to $email_to_logging due to invalid recipient address. Email subject was: $email_subject_logging");
            appNotify("Mail", "Failed to send email #$email_id to $email_to_logging due to invalid recipient address: Email subject was: $email_subject_logging");
            continue;
        }

        // A domain with no mail server (if not disabled with --no-mx-validation) - a failed try like any other, tried
        // again as they are, as a lookup can fail for a moment. It used to end the email there and then
        $domain_problem = in_array('--no-mx-validation', $argv) ? '' : mailQueueDomainProblem($email_recipient);
        if ($domain_problem !== '') {
            mysqli_query($mysqli, "UPDATE email_queue SET email_status = 2, email_attempts = 1, email_failed_at = NOW()" . mailQueueErrorSql($domain_problem) . " WHERE email_id = $email_id");
            $email_to_logging = escapeSql($email_recipient);
            $email_subject_logging = escapeSql($rowq['email_subject']);
            logApp("Cron-Mail-Queue", "Error", "Failed to send email: $email_id to $email_to_logging - " . escapeSql($domain_problem) . ". Email subject was: $email_subject_logging");
            appNotify("Cron-Mail-Queue", "Failed to send email #$email_id to $email_to_logging - " . escapeSql($domain_problem) . " - it is tried again in " . MAIL_QUEUE_RETRY_MINUTES . " minutes",
                "/admin/mail_queue.php?show=retrying", 0, $email_id);
            continue;
        }

        try {
            sendQueueEmail(
                ($config_smtp_provider ?: 'standard_smtp'),
                (string)$config_smtp_host,
                (int)$config_smtp_port,
                (string)$config_smtp_encryption,
                (string)$config_smtp_username,
                (string)$config_smtp_password,
                (string)$email_from,
                (string)$email_from_name,
                (string)$email_recipient,
                (string)$email_recipient_name,
                (string)$email_subject,
                (string)$email_content,
                (string)$email_ics_str,
                (string)$email_attachments,
                (string)$config_mail_oauth_client_id,
                (string)$config_mail_oauth_client_secret,
                (string)$config_mail_oauth_tenant_id,
                (string)$config_mail_oauth_refresh_token,
                (string)$config_mail_oauth_access_token,
                (string)$config_mail_oauth_access_token_expires_at,
                (string)$rowq['email_cc'],
                (string)$rowq['email_headers']
            );

            // Sent - one with a link or code that opens something is cleared now (mailQueueSentSql())
            mysqli_query($mysqli, "UPDATE email_queue SET email_status = 3, email_sent_at = NOW(), email_attempts = 1" . mailQueueSentSql() . mailQueueErrorSql(null) . " WHERE email_id = $email_id");

        } catch (\Throwable $e) {
            // Anything that stops this one email - not only PHPMailer's own Exception, which is what Exception names
            // in this file. An Error used to end the whole run with this email left as Sending and the rest unsent.
            mysqli_query($mysqli, "UPDATE email_queue SET email_status = 2, email_failed_at = NOW(), email_attempts = 1" . mailQueueErrorSql($e->getMessage()) . " WHERE email_id = $email_id");

            $email_recipient_logging = escapeSql($rowq['email_recipient']);
            $email_subject_logging   = escapeSql($rowq['email_subject']);
            $err = substr("Mailer Error: " . $e->getMessage(), 0, 100) . "...";

            appNotify("Cron-Mail-Queue", "Failed to send email #$email_id to $email_recipient_logging - " . escapeSql(mb_strimwidth(mailQueueErrorText($e->getMessage()), 0, 200, '...'))
                . " - it is tried again in " . MAIL_QUEUE_RETRY_MINUTES . " minutes", "/admin/mail_queue.php?show=retrying", 0, $email_id);
            logApp("Cron-Mail-Queue", "Error", "Failed to send email: $email_id to $email_recipient_logging regarding $email_subject_logging. $err");
        }
    }
}

/** =======================================================================
 *  RETRIES: status = 2 (Failed), attempts < MAIL_QUEUE_TRIES (4), wait
 *  MAIL_QUEUE_RETRY_MINUTES (30) - functions/mail_queue.php, which the Mail
 *  Queue page reads too, to say when the next try is
 * =======================================================================
 */
$sql_failed_queue = mysqli_query(
    $mysqli,
    "SELECT email_attachments, email_attempts, email_cal_str, email_content, email_from,
        email_from_name, email_id, email_recipient, email_recipient_name, email_subject, $thread_columns FROM email_queue
     WHERE email_status = 2
       AND email_attempts < " . MAIL_QUEUE_TRIES . "
       AND email_failed_at <= NOW() - INTERVAL " . MAIL_QUEUE_RETRY_MINUTES . " MINUTE"
);

if (mysqli_num_rows($sql_failed_queue) > 0) {
    while ($rowf = mysqli_fetch_assoc($sql_failed_queue)) {
        $email_id             = (int)$rowf['email_id'];
        $email_from           = $rowf['email_from'];
        $email_from_name      = $rowf['email_from_name'];
        $email_recipient      = $rowf['email_recipient'];
        $email_recipient_name = $rowf['email_recipient_name'];
        $email_subject        = $rowf['email_subject'];
        $email_content        = $rowf['email_content'];
        $email_ics_str        = $rowf['email_cal_str'];
        $email_attachments    = $rowf['email_attachments'];
        $email_attempts       = (int)$rowf['email_attempts'] + 1;

        // Claim the row - same lock as the send path, from the failed state this time.
        mysqli_query($mysqli, "UPDATE email_queue SET email_status = 1 WHERE email_id = $email_id AND email_status = 2");
        if (mysqli_affected_rows($mysqli) !== 1) {
            continue;
        }

        if (!filter_var($email_recipient, FILTER_VALIDATE_EMAIL)) {
            mysqli_query($mysqli, "UPDATE email_queue SET email_status = 2, email_attempts = $email_attempts, email_failed_at = NOW()" . mailQueueErrorSql("The address it is to isn't an email address") . " WHERE email_id = $email_id");
            continue;
        }

        try {
            // Its domain asked again - a failed try, as one that won't send is, until the last of them
            $domain_problem = in_array('--no-mx-validation', $argv) ? '' : mailQueueDomainProblem($email_recipient);
            if ($domain_problem !== '') {
                throw new \RuntimeException($domain_problem);
            }
            sendQueueEmail(
                ($config_smtp_provider ?: 'standard_smtp'),
                (string)$config_smtp_host,
                (int)$config_smtp_port,
                (string)$config_smtp_encryption,
                (string)$config_smtp_username,
                (string)$config_smtp_password,
                (string)$email_from,
                (string)$email_from_name,
                (string)$email_recipient,
                (string)$email_recipient_name,
                (string)$email_subject,
                (string)$email_content,
                (string)$email_ics_str,
                (string)$email_attachments,
                (string)$config_mail_oauth_client_id,
                (string)$config_mail_oauth_client_secret,
                (string)$config_mail_oauth_tenant_id,
                (string)$config_mail_oauth_refresh_token,
                (string)$config_mail_oauth_access_token,
                (string)$config_mail_oauth_access_token_expires_at,
                (string)$rowf['email_cc'],
                (string)$rowf['email_headers']
            );

            // Sent - one with a link or code that opens something is cleared now (mailQueueSentSql())
            mysqli_query($mysqli, "UPDATE email_queue SET email_status = 3, email_sent_at = NOW(), email_attempts = $email_attempts" . mailQueueSentSql() . mailQueueErrorSql(null) . " WHERE email_id = $email_id");

        } catch (\Throwable $e) {
            mysqli_query($mysqli, "UPDATE email_queue SET email_status = 2, email_failed_at = NOW(), email_attempts = $email_attempts" . mailQueueErrorSql($e->getMessage()) . " WHERE email_id = $email_id");

            $email_recipient_logging = escapeSql($rowf['email_recipient']);
            $email_subject_logging   = escapeSql($rowf['email_subject']);
            $err = substr("Mailer Error: " . $e->getMessage(), 0, 100) . "...";

            // The last of its tries - nothing more happens to it unless someone retries it
            if ($email_attempts >= MAIL_QUEUE_TRIES) {
                appNotify("Cron-Mail-Queue", "Gave up on email #$email_id to $email_recipient_logging after $email_attempts tries - " . escapeSql(mb_strimwidth(mailQueueErrorText($e->getMessage()), 0, 200, '...')),
                    "/admin/mail_queue.php?show=failed", 0, $email_id);
            }

            logApp("Cron-Mail-Queue", "Error", "Failed to re-send email #$email_id to $email_recipient_logging regarding $email_subject_logging. $err");
        }
    }
}
