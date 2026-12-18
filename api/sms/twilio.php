<?php

/*
 * ITFlow - texts from Twilio. In Twilio's console, a number's Messaging Configuration sends "A message comes in"
 * to a Webhook - this address with its key, by HTTP POST, as Admin > Integrations > Text Messaging shows it.
 * Twilio posts form fields - From, To, Body, NumMedia and MediaUrl0 on - signed with the Auth Token in
 * X-Twilio-Signature, which is checked when one is saved (smsTwilioSigned()). The same address with &status=1 is
 * Twilio saying how a text ITFlow sent went (smsTwilioStatus()). Without the key there is nothing here (404), and
 * a signature that doesn't match is turned away (403). What becomes of a text is smsInbound()'s (functions/sms.php).
 * Twilio is answered with an empty TwiML response - ITFlow texts back by itself, if at all.
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../functions.php';
require_once __DIR__ . '/../../includes/inc_set_timezone.php';
require_once __DIR__ . '/../../includes/load_global_settings.php';

header('Cache-Control: no-store');

$sms_twiml = function (int $status) {
    http_response_code($status);
    header('Content-Type: text/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?><Response></Response>';
    exit;
};

// logAudit() reads these
$session_ip = escapeSql(getIP());
$session_user_agent = escapeSql($_SERVER['HTTP_USER_AGENT'] ?? '');
$session_user_id = 0;
$session_name = 'Twilio';

// The key says which provider it is - one that is set up in ITFlow, with this key
$key = (string) ($_GET['key'] ?? '');
$provider = null;
if (strlen($key) >= 32) {
    try {
        $sql = mysqli_query($mysqli, "SELECT * FROM sms_providers WHERE sms_provider_name = 'Twilio'");
        while ($row = mysqli_fetch_assoc($sql)) {
            if ((string) $row['sms_provider_inbound_key'] !== '' && hash_equals((string) $row['sms_provider_inbound_key'], $key)) {
                $provider = $row;
                break;
            }
        }
    } catch (Throwable $e) {
        // Before the 3.6.0 database update there is nothing here
    }
}
if (!$provider) {
    $sms_twiml(404);
}
if (!intval($provider['sms_provider_active'])) {
    $sms_twiml(503);
}

// Twilio's fields as it signed them - read from the body itself, as PHP renames some names; a GET has them in the address
$posted = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    foreach (explode('&', (string) file_get_contents('php://input')) as $pair) {
        if ($pair !== '') {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $posted[urldecode($name)] = urldecode($value);
        }
    }
}
if (!smsTwilioSigned($provider, (string) ($_SERVER['HTTP_X_TWILIO_SIGNATURE'] ?? ''), $posted)) {
    logApp('Text Message', 'warning', "A text said to be from Twilio was turned away - its signature didn't match the Auth Token in Admin > Integrations > Text Messaging");
    $sms_twiml(403);
}
$fields = $posted ?: $_GET;

// How a text ITFlow sent went
if (isset($_GET['status'])) {
    smsTwilioStatus((string) ($fields['MessageSid'] ?? ''), strtolower((string) ($fields['MessageStatus'] ?? '')), intval($fields['ErrorCode'] ?? 0));
    $sms_twiml(200);
}

$media = [];
for ($i = 0; $i < min(intval($fields['NumMedia'] ?? 0), SMS_MEDIA_MAX_FILES); $i++) {
    if (!empty($fields["MediaUrl$i"])) {
        $media[] = (string) $fields["MediaUrl$i"];
    }
}

smsInbound($provider, (string) ($fields['From'] ?? ''), (string) ($fields['To'] ?? ''), (string) ($fields['Body'] ?? ''), $media);

$sms_twiml(200);
