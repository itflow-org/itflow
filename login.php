<?php

// Unified login (Agent + Client) using one email & password

header("Content-Security-Policy: default-src 'self'");

if (!file_exists('config.php')) {
    header("Location: /setup");
    exit();
}

require_once "config.php";
require_once "functions.php";
require_once "libs/totp/totp.php";

require_once __DIR__ . "/includes/session_init.php";

if (!isset($config_enable_setup) || $config_enable_setup == 1) {
    header("Location: /setup");
    exit();
}

if (
    $config_https_only
    && (!isset($_SERVER['HTTPS']) || $_SERVER['HTTPS'] !== 'on')
    && (!isset($_SERVER['HTTP_X_FORWARDED_PROTO']) || $_SERVER['HTTP_X_FORWARDED_PROTO'] !== 'https')
) {
    echo "Login is restricted as ITFlow defaults to HTTPS-only for enhanced security. To login using HTTP, modify the config.php file by setting config_https_only to false. However, this is strongly discouraged, especially when accessing from potentially unsafe networks like the internet.";
    exit;
}

require_once "includes/inc_set_timezone.php";

// A managed instance its manager has suspended shows why, rather than a sign-in that leads nowhere
managedRequestGuard('login');

$session_ip = escapeSql(getIP());
$session_user_agent = escapeSql(mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250));  // log_user_agent is varchar(250), and the new-device check below compares with what was stored

// IMPORTANT (Option B support): ensure this exists in this scope so logAudit() can use it
$session_user_id = intval($_SESSION['user_id'] ?? 0);

// The count below and the logAudit() failure write that feeds it are far apart, with
// password_verify() in between, so a burst of parallel attempts would all read the
// same sub-threshold count and all pass. Serialize per IP for the whole request.
// Only a POST can write a failure, so only a POST needs the lock. The connection is
// non-persistent (includes/db.php), so it releases at the end of the request - after
// the failure has been recorded. A timeout returns 0 and fails open rather than
// locking anyone out.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login_lock_name = 'itflow_login_ip_' . md5($session_ip);
    $login_lock = mysqli_fetch_row(mysqli_query($mysqli, "SELECT GET_LOCK('$login_lock_name', 10)"));

    if (empty($login_lock[0])) {
        error_log("ITFlow: timed out waiting on the login rate limit lock for $session_ip, proceeding unserialized");
    }
}

// Agents' and portal contacts' failures alike (functions/sign_in.php)
$row = mysqli_fetch_assoc(mysqli_query(
    $mysqli,
    "SELECT COUNT(log_id) AS failed_login_count
     FROM logs
     WHERE log_ip = '$session_ip'
       AND log_type IN ('" . implode("', '", SIGN_IN_TYPES) . "')
       AND log_action IN ('" . implode("', '", SIGN_IN_FAILED) . "')
       AND log_created_at > (NOW() - INTERVAL " . SIGN_IN_WINDOW_MINUTES . " MINUTE)"
));
$failed_login_count = intval($row['failed_login_count']);

if ($failed_login_count >= SIGN_IN_LOCKOUT) {
    // Make sure global session_user_id is not required here (will be 0 anyway)
    logAudit("Login", "Blocked", "Sign in turned away from $session_ip - " . SIGN_IN_LOCKOUT . " failed sign-ins in " . SIGN_IN_WINDOW_MINUTES . " minutes");
    header("HTTP/1.1 429 Too Many Requests");
    exit("<h2>$config_app_name</h2>Your IP address has been blocked due to repeated failed login attempts. Please try again later. <br><br>This action has been logged.");
}

// Settings
$sql_settings = mysqli_query($mysqli, "
    SELECT settings.*, companies.company_name
    FROM settings
    LEFT JOIN companies ON settings.company_id = companies.company_id
    WHERE settings.company_id = 1
");
$row = mysqli_fetch_assoc($sql_settings);

$company_name          = $row['company_name'];
$config_login_message  = escapeHtml($row['config_login_message']);

// Whether mail is set up, for Forgot password - the sign-in page doesn't need the mail server's details or password
$config_smtp_provider       = $row['config_smtp_provider'];
$config_mail_from_email = escapeSql($row['config_mail_from_email']);
$config_mail_from_name  = escapeSql($row['config_mail_from_name']);

$config_client_portal_enable     = intval($row['config_client_portal_enable']);
$config_login_remember_me_expire = intval($row['config_login_remember_me_expire']);
$config_whitelabel_enabled       = intval($row['config_whitelabel_enabled']);

// Signing in through an identity provider - Microsoft 365, Google, Nextcloud (functions/identity_provider.php, login_provider.php)
$login_providers = identityProviderButtons();

// Signing in with a passkey (functions/passkey.php, login_passkey.php) - once the database has them
$config_login_passkeys = passkeysOn() ? 1 : 0;

// The public help center link, once the database has the Knowledge Base settings (functions/kb.php)
if (isset($row['config_module_enable_kb'], $row['config_kb_public_enable'])) {
    $config_module_enable_kb = intval($row['config_module_enable_kb']);
    $config_kb_public_enable = intval($row['config_kb_public_enable']);
}

$response         = null;
$token_field      = null;
$show_role_choice = false;

$email    = '';
$password = ''; // only ever used in the initial POST request

// The demo's sign-in buttons - each signs in as one of its accounts, through the same sign-in as
// an email and password (functions/demo.php)
if (demoModeOn() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['demo_sign_in'])) {
    $demo_email = demoModeSignInEmail((string) $_POST['demo_sign_in']);
    if ($demo_email === null) {
        $response = "
          <div class='alert alert-warning'>
            That demo account isn't there right now - another visitor changed it. It's back after the nightly reset, so try another for now.
          </div>";
    } else {
        $_POST['email'] = $demo_email;
        $_POST['password'] = DEMO_MODE_PASSWORD;
        $_POST['login'] = '';
    }
}

// Helpers
function pendingExpired($sess, $ttl_seconds = 120) {
    return !$sess || empty($sess['created']) || (time() - intval($sess['created']) > $ttl_seconds);
}

// How long after the password the two-step code can take - finding the account among many in an authenticator app, or the phone itself
const SIGN_IN_CODE_SECONDS = 300;

// A step whose pending sign-in is gone: a second copy of a sign-in that just went through (signInMovedSession()), or
// a form from before this browser signed in - on into the app, rather than "expired" for someone who is signed in
function signInMovedOn($posted_token) {
    if (!signInMovedSession($posted_token) && empty($_SESSION['logged'])) {
        return;
    }
    if (!empty($_SESSION['client_logged_in'])) {
        redirect('client/index.php');
    }
    // The page they were on their way to, as after signing in
    $last_visited = base64_decode((string) ($_GET['last_visited'] ?? ''));
    redirect(str_starts_with($last_visited, '/agent') || str_starts_with($last_visited, '/admin') ? $last_visited : 'agent/');
}

// POST handling
// Back from an identity provider, which login_provider.php has checked - a GET, as the provider's redirect was
$is_provider_return = $_SERVER['REQUEST_METHOD'] === 'GET' && is_string($_GET['provider_login'] ?? null) && $_GET['provider_login'] !== '';

// The code step by its token, not only its button: a password manager or phone that fills the code and sends the form itself sends no button
$is_code_post = $_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['mfa_login']) || (isset($_POST['pending_mfa_token']) && !isset($_POST['login']) && !isset($_POST['role_choice'])));

if (($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['login']) || isset($_POST['role_choice']) || $is_code_post || isset($_POST['passkey_login']))) || $is_provider_return) {

    $role_choice = $_POST['role_choice'] ?? null;

    $is_login_step = isset($_POST['login']);
    $is_role_step  = isset($_POST['role_choice']) && !$is_login_step && !$is_code_post;
    $is_mfa_step   = $is_code_post;
    // After login_passkey.php checked a passkey - which counts as two-step sign-in
    $is_passkey_step = isset($_POST['passkey_login']) && !$is_login_step && !$is_mfa_step && !$is_role_step;
    // After login_provider.php: an identity provider signed them in - its own two-step sign-in stands in for ours
    $is_provider_step = $is_provider_return && !$is_login_step && !$is_mfa_step && !$is_role_step && !$is_passkey_step;
    // Signed in by a provider - straight back from it, or choosing agent or client after it (functions/identity_provider.php)
    $via_provider = null;
    // The IMAP provider that checked the password, when one did - the password is the mail server's, not ours.
    // By account type, as one may be an agent's and not a client's; $via_imap is the signed-in one's
    $via_imap = null;
    $via_imap_types = [];
    // A provider on the address's domain that is required, so its password isn't looked at here; whether
    // its mail server has had too many wrong passwords for it to be asked again for now; and whether a
    // password was checked at all. The kinds of account this page signs in - agents and contacts
    $required_provider = null;
    $mail_locked = false;
    $password_checked = false;
    $login_types = [1, 2];

    // -----------------------------------
    // STEP 2: ROLE CHOICE (no email/pass)
    // -----------------------------------
    if ($is_role_step) {

        $posted_token = $_POST['pending_login_token'] ?? '';
        $sess = $_SESSION['pending_dual_login'] ?? null;

        if (pendingExpired($sess) || empty($posted_token) || empty($sess['token']) || !hash_equals($sess['token'], $posted_token)) {
            signInMovedOn($posted_token);
            unset($_SESSION['pending_dual_login']);
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Your login session expired. Please sign in again.
              </div>";
        } else {
            $email = escapeSql($sess['email'] ?? '');
            $email_raw = (string) ($sess['email'] ?? '');
            // Agent or client, after a provider signed them in - or after the mail server checked their password
            if (($sess['via'] ?? '') === 'provider') {
                $via_provider = $sess['provider'] ?? null;
            }
            $via_imap_types = (array) ($sess['via_imap'] ?? []);
        }
    }

    // -----------------------------------
    // STEP 3: MFA SUBMIT (no email/pass)
    // -----------------------------------
    if ($is_mfa_step && empty($response)) {

        $posted_token = $_POST['pending_mfa_token'] ?? '';
        $sess = $_SESSION['pending_mfa_login'] ?? null;

        if (pendingExpired($sess, SIGN_IN_CODE_SECONDS) || empty($posted_token) || empty($sess['token']) || !hash_equals($sess['token'], $posted_token)) {
            signInMovedOn($posted_token);
            unset($_SESSION['pending_mfa_login']);
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Your MFA session expired. Please sign in again.
              </div>";
        } else {
            $email = escapeSql($sess['email'] ?? '');
            $email_raw = (string) ($sess['email'] ?? '');
            // A client portal user's code, or an agent's
            $role_choice = ($sess['type'] ?? 'agent') === 'client' ? 'client' : 'agent';
            // The mail server checked their password (an IMAP provider) - for the one account this code is for
            $via_imap_types = !empty($sess['via_imap']) ? [1 => $sess['via_imap'], 2 => $sess['via_imap']] : [];
        }
    }

    // -----------------------------------
    // A PASSKEY, checked by login_passkey.php (no email/pass)
    // -----------------------------------
    if ($is_passkey_step && empty($response)) {

        $posted_token = $_POST['pending_passkey_token'] ?? '';
        $sess = $_SESSION['pending_passkey_login'] ?? null;

        if (pendingExpired($sess) || empty($posted_token) || empty($sess['token']) || !hash_equals($sess['token'], $posted_token)) {
            signInMovedOn($posted_token);
            unset($_SESSION['pending_passkey_login']);
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Your passkey sign in expired. Please sign in again.
              </div>";
        } else {
            $email = escapeSql($sess['email'] ?? '');
            $email_raw = (string) ($sess['email'] ?? '');
            $role_choice = ($sess['type'] ?? 'agent') === 'client' ? 'client' : 'agent';
            $passkey_name = escapeSql(mb_substr((string) ($sess['passkey_name'] ?? 'Passkey'), 0, PASSKEY_NAME_MAX));
        }
    }

    // -----------------------------------
    // AN IDENTITY PROVIDER, checked by login_provider.php (no email/pass)
    // -----------------------------------
    if ($is_provider_step && empty($response)) {

        $posted_token = (string) $_GET['provider_login'];
        $sess = $_SESSION['pending_provider_login'] ?? null;
        unset($_SESSION['pending_provider_login']);

        if (pendingExpired($sess) || empty($sess['token']) || !hash_equals($sess['token'], $posted_token)) {
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Your sign in expired. Please sign in again.
              </div>";
        } else {
            $email = escapeSql($sess['email'] ?? '');
            $email_raw = (string) ($sess['email'] ?? '');
            $via_provider = ['id' => intval($sess['provider_id'] ?? 0), 'name' => (string) ($sess['provider_name'] ?? 'an identity provider')];
            $provider_accounts = ['agent' => intval($sess['agent_user_id'] ?? 0), 'client' => intval($sess['client_user_id'] ?? 0)];
        }
    }

    // -----------------------------------
    // STEP 1: INITIAL CREDENTIALS
    // -----------------------------------
    if ($is_login_step && empty($response)) {
        $email    = escapeSql($_POST['email'] ?? '');
        $email_raw = trim((string) ($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        // The address as typed is what's checked - escaped, one with an apostrophe (o'brien@) never passed
        if (empty($email) || empty($password) || !filter_var($email_raw, FILTER_VALIDATE_EMAIL)) {
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Incorrect username or password.
              </div>";
        }
    }

    // Continue only if no response error
    if (empty($response)) {

        // Query all possible matches for that email - users.* last, as user_settings has a user_id too, NULL for an
        // account with no settings row (a client's portal account, or an agent added outside ITFlow)
        $sql = mysqli_query($mysqli, "
            SELECT user_settings.*,
                   contacts.*,
                   clients.*,
                   users.*
            FROM users
            LEFT JOIN user_settings ON users.user_id = user_settings.user_id
            LEFT JOIN contacts       ON users.user_id = contacts.contact_user_id
            LEFT JOIN clients        ON contacts.contact_client_id = clients.client_id
            WHERE user_email = '$email'
              AND user_archived_at IS NULL
              AND user_status = 1
              AND (
                    (user_type = 1" . serviceAccountsOutSql('users.user_service_account') . ")
                    OR (user_type = 2 AND client_archived_at IS NULL)
                  )
        ");

        $agentRow  = null;
        $clientRow = null;

        // Step 1: verify password. Step 2/3: use stored allowed ids.
        $allowed_agent_id  = null;
        $allowed_client_id = null;

        if ($is_role_step) {
            $sess = $_SESSION['pending_dual_login'] ?? null;
            $allowed_agent_id  = isset($sess['agent_user_id']) ? intval($sess['agent_user_id']) : null;
            $allowed_client_id = isset($sess['client_user_id']) ? intval($sess['client_user_id']) : null;
        }

        // The accounts the provider can sign in - the other kind, or one it isn't for, is left out (-1 matches no one)
        if ($is_provider_step) {
            $allowed_agent_id = $provider_accounts['agent'] ?: -1;
            $allowed_client_id = $provider_accounts['client'] ?: -1;
        }

        if ($is_mfa_step || $is_passkey_step) {
            $sess = $_SESSION[$is_passkey_step ? 'pending_passkey_login' : 'pending_mfa_login'] ?? null;
            // Only the account whose password (or passkey) was checked - the other kind is left out altogether (-1 matches no one)
            if (($sess['type'] ?? 'agent') === 'client') {
                $allowed_client_id = intval($sess['client_user_id'] ?? 0);
                $allowed_agent_id = -1;
            } else {
                $allowed_agent_id = isset($sess['agent_user_id']) ? intval($sess['agent_user_id']) : null;
                $allowed_client_id = -1;
            }
        }

        // Too many wrong passwords for an address its mail server checks - it isn't asked again for now (functions/identity_provider.php)
        if ($is_login_step && empty($response)) {
            $mail_locked = identityProviderMailLocked($email_raw, $login_types);
        }

        while ($r = mysqli_fetch_assoc($sql)) {

            $ut = intval($r['user_type']);

            if ($is_login_step) {
                // A required provider on its domains turns its password off, the mail server's too - an administrator
                // keeps theirs. Decided before the password is looked at, so what the page says can't tell whether it was right
                $required = identityProviderRequiredFor($email_raw, $ut, intval($r['user_role_id'] ?? 0));
                if ($required) {
                    if (in_array($ut, $login_types, true)) {
                        $required_provider = $required_provider ?: $required;
                    }
                    continue;
                }
                // Only Step 1 checks password - the mail server's, for an account an IMAP provider signs in
                $password_checked = true;
                $imap = identityProviderImapFor($email_raw, $ut);
                if ($imap) {
                    $mail_ok = $ut === 1 || ($r['user_auth_method'] ?? '') === 'local';
                    if ($mail_ok && !$mail_locked && identityProviderImapCheck($imap, $email_raw, $password)[0]) {
                        $via_imap_types[$ut] = ['id' => intval($imap['identity_provider_id']), 'name' => (string) $imap['identity_provider_name']];
                        identityProviderUsed($via_imap_types[$ut]['id']);
                    } elseif ($ut !== 1 || !identityProviderAdminRole($r['user_role_id'] ?? 0) || !password_verify($password, $r['user_password'])) {
                        // An administrator's own password still works - for when the mail server is down
                        continue;
                    }
                } elseif (!password_verify($password, $r['user_password'])) {
                    continue;
                }
            } else {
                // Step 2/3: restrict to ids we previously verified
                if ($ut === 1 && $allowed_agent_id !== null && intval($r['user_id']) !== $allowed_agent_id) {
                    continue;
                }
                if ($ut === 2 && $allowed_client_id !== null && intval($r['user_id']) !== $allowed_client_id) {
                    continue;
                }
            }

            if ($ut === 1 && $agentRow === null) {
                $agentRow = $r;
            }
            if ($ut === 2 && $clientRow === null) {
                $clientRow = $r;
            }
        }

        // Nobody signed in: a provider required on the address's domain says so - whatever was typed, account or not
        if ($is_login_step && $agentRow === null && $clientRow === null) {
            foreach ($login_types as $login_type) {
                $required_provider = $required_provider ?: identityProviderRequiredFor($email_raw, $login_type);
            }
        }

        if ($agentRow === null && $clientRow === null && $required_provider) {
            header("HTTP/1.1 401 Unauthorized");

            // Its password isn't looked at - this address signs in through its provider (an administrator's mistyped is said the same)
            $failed_why = signInFailureReason($email_raw ?? '');
            $required_name = (string) $required_provider['identity_provider_name'];
            $failed_reason = $failed_why['reason'] === 'wrong password' && !$password_checked ? "it signs in with $required_name, not a password" : $failed_why['reason'] . " - $required_name is required for it";
            signInLogFailure($failed_why['type'], 'Failed', escapeSql('Failed sign in as ' . ($email_raw ?? '') . ' - ' . $failed_reason), $failed_why['user_id'], $failed_why['client_id']);

            $response = "
              <div class='alert alert-warning'>
                Sign in with <strong>" . escapeHtml($required_name) . "</strong> - accounts on " . escapeHtml(identityProviderEmailDomain($email_raw)) . " don't sign in with a password here.
              </div>";
        } elseif ($agentRow === null && $clientRow === null && $mail_locked) {
            header("HTTP/1.1 429 Too Many Requests");

            // Its mail server wasn't asked - guesses spread over many IP addresses would otherwise go on to it
            $failed_why = signInFailureReason($email_raw ?? '');
            signInLogFailure($failed_why['type'], 'Failed', escapeSql('Failed sign in as ' . ($email_raw ?? '') . ' - ' . IDENTITY_PROVIDER_MAIL_TRIES . ' wrong passwords in ' . SIGN_IN_WINDOW_MINUTES . ' minutes, so its mail server wasn\'t asked'), $failed_why['user_id'], $failed_why['client_id']);

            $response = "
              <div class='alert alert-danger'>
                Too many wrong passwords for this address - wait " . SIGN_IN_WINDOW_MINUTES . " minutes, then try again.
              </div>";
        } elseif ($agentRow === null && $clientRow === null) {
            header("HTTP/1.1 401 Unauthorized");

            // Why, and whose account it was - so it counts against the account too
            $failed_why = signInFailureReason($email_raw ?? '');
            signInLogFailure($failed_why['type'], 'Failed', escapeSql('Failed sign in as ' . ($email_raw ?? '') . ' - ' . $failed_why['reason']), $failed_why['user_id'], $failed_why['client_id']);

            $response = "
              <div class='alert alert-danger'>
                Incorrect username or password.
              </div>";
        } else {

            $selectedRow  = null;
            $selectedType = null; // 1 agent, 2 client

            // Dual role
            if ($agentRow !== null && $clientRow !== null) {

                if ($role_choice === 'agent') {
                    $selectedRow  = $agentRow;
                    $selectedType = 1;
                } elseif ($role_choice === 'client') {
                    $selectedRow  = $clientRow;
                    $selectedType = 2;
                } else {
                    // Show role choice screen
                    $show_role_choice = true;

                    // Straight back from a provider - stash who it can be, as for a password; the vault stays locked
                    if ($is_provider_step) {
                        $_SESSION['pending_dual_login'] = [
                            'email'            => $email_raw,
                            'agent_user_id'    => intval($agentRow['user_id']),
                            'client_user_id'   => intval($clientRow['user_id']),
                            'agent_vault'      => false,
                            'via'              => 'provider',
                            'provider'         => $via_provider,
                            'token'            => bin2hex(random_bytes(32)),
                            'created'          => time()
                        ];
                    }

                    // If this is the first time (Step 1), we need to stash allowed ids and open the agent's vault
                    // WITHOUT storing password.
                    if ($is_login_step) {

                        $pending_token = bin2hex(random_bytes(32));

                        // Open the agent's vault NOW while the password is present - into the vault session, so the master
                        // key itself is never kept in the session (vaultSignIn()); dropped if they go on as the client
                        $agent_vault = vaultSignIn(intval($agentRow['user_id']), $agentRow['user_specific_encryption_ciphertext'] ?? null, $password);

                        $_SESSION['pending_dual_login'] = [
                            'email'            => $email_raw,
                            'agent_user_id'    => intval($agentRow['user_id']),
                            'client_user_id'   => intval($clientRow['user_id']),
                            'agent_vault'      => $agent_vault,
                            'via_imap'         => $via_imap_types,
                            'token'            => $pending_token,
                            'created'          => time()
                        ];
                    }
                }

            } else {
                // Single role
                if ($agentRow !== null) {
                    $selectedRow  = $agentRow;
                    $selectedType = 1;
                } else {
                    $selectedRow  = $clientRow;
                    $selectedType = 2;
                }
            }

            // Proceed if selected
            if ($selectedRow !== null && $selectedType !== null) {

                // Whether the mail server checked this account's password (an IMAP provider)
                $via_imap = $via_imap_types[$selectedType] ?? null;

                // Cache pending sessions BEFORE unsetting anything (needed for role->MFA and MFA success)
                $pending_dual = $_SESSION['pending_dual_login'] ?? null;
                $pending_mfa  = $_SESSION['pending_mfa_login'] ?? null;

                // NOTE: do NOT unset pending_dual_login here anymore; we may still need agent_vault for MFA or role-step agent login

                $user_id    = intval($selectedRow['user_id']);
                $user_email = escapeSql($selectedRow['user_email']);

                // =========================
                // AGENT FLOW
                // =========================
                if ($selectedType === 1) {

                    $user_name                  = escapeSql($selectedRow['user_name']);
                    $token                      = escapeSql($selectedRow['user_token']);
                    $force_mfa                  = intval($selectedRow['user_config_force_mfa']);
                    $user_encryption_ciphertext = $selectedRow['user_specific_encryption_ciphertext'];

                    // Whether a code was typed at all - 000000 is a real code, which intval() makes 0
                    $code_given = trim((string) ($_POST['current_code'] ?? '')) !== '';
                    $current_code = $code_given ? intval($_POST['current_code']) : 0;
                    // Or their security key, or a passkey, tapped in its place (js/passkey.js, login_passkey.php second_step)
                    $key_given = $is_mfa_step && !empty($_POST['id']);

                    // Per-account limit on second factor attempts. The IP lockout at the
                    // top of this file can be spread across hosts, and anything reaching
                    // this point has already cleared the password, so the second factor
                    // needs a limit tied to the account rather than the source address.
                    // Only a request that passed the password check can add to this
                    // counter, so it cannot be used to lock another user out.
                    $mfa_locked = false;
                    if ($code_given || $key_given) {

                        // This counter needs its own lock. The IP lock above does not
                        // serialize a burst spread across hosts, and a burst spread
                        // across hosts is the exact case this per-account limit exists
                        // for. Keyed on the account, released with the request.
                        $mfa_lock_name = "itflow_login_mfa_$user_id";
                        $mfa_lock = mysqli_fetch_row(mysqli_query($mysqli, "SELECT GET_LOCK('$mfa_lock_name', 10)"));

                        if (empty($mfa_lock[0])) {
                            error_log("ITFlow: timed out waiting on the MFA rate limit lock for user $user_id, proceeding unserialized");
                        }

                        $row_mfa = mysqli_fetch_assoc(mysqli_query(
                            $mysqli,
                            "SELECT COUNT(log_id) AS failed_mfa_count
                             FROM logs
                             WHERE log_user_id = $user_id
                               AND log_type = 'Login'
                               AND log_action = 'MFA Failed'
                               AND log_created_at > (NOW() - INTERVAL 10 MINUTE)"
                        ));
                        $mfa_locked = intval($row_mfa['failed_mfa_count']) >= 5;
                    }

                    $mfa_is_complete = false;
                    $extended_log    = '';

                    if (empty($token)) {
                        $mfa_is_complete = true; // no MFA configured
                    }

                    // remember-me cookie allows bypass
                    if (isset($_COOKIE['rememberme'])) {
                        $remember_tokens = mysqli_query($mysqli, "
                            SELECT remember_token_token
                            FROM remember_tokens
                            WHERE remember_token_user_id = $user_id
                              AND remember_token_created_at > (NOW() - INTERVAL $config_login_remember_me_expire DAY)
                        ");
                        while ($remember_row = mysqli_fetch_assoc($remember_tokens)) {
                            if (hash_equals($remember_row['remember_token_token'], $_COOKIE['rememberme'])) {
                                $mfa_is_complete = true;
                                $extended_log    = 'with 2FA remember-me cookie';
                                break;
                            }
                        }
                    }

                    // Validate MFA code
                    if (!$mfa_locked && $code_given && TokenAuth6238::verify($token, $current_code, 1)) {
                        $mfa_is_complete = true;
                        $extended_log    = 'with MFA';
                    }
                    if (!$mfa_locked && $key_given) {
                        [$key_used, $key_failed] = passkeySecondStep($user_id, $_POST);
                        if ($key_used !== '') {
                            $mfa_is_complete = true;
                            $extended_log    = 'with ' . escapeSql($key_used);
                        }
                    }

                    // A passkey is two-step sign-in in itself - the device, unlocked with their PIN, fingerprint or face
                    if ($is_passkey_step) {
                        $mfa_is_complete = true;
                        $extended_log    = "with a passkey ($passkey_name)";
                    }

                    // So is an identity provider - its own two-step sign-in stands in for ours
                    if ($via_provider) {
                        $mfa_is_complete = true;
                        $extended_log    = 'with ' . escapeSql($via_provider['name']);
                    }

                    // The mail server checked the password - the two-step code is still ours to ask
                    if ($via_imap && $mfa_is_complete) {
                        $extended_log = trim('with their mail password (' . escapeSql($via_imap['name']) . ") $extended_log");
                    }

                    if ($mfa_is_complete) {

                        // Remember me token creation
                        if (isset($_POST['remember_me'])) {
                            $newRememberToken = bin2hex(random_bytes(64));
                            setcookie('rememberme', $newRememberToken, time() + 86400 * $config_login_remember_me_expire, "/", null, true, true);

                            mysqli_query($mysqli, "
                                INSERT INTO remember_tokens
                                SET remember_token_user_id = $user_id,
                                    remember_token_token   = '$newRememberToken'
                            ");
                            $extended_log .= ", generated a new remember-me token";
                        }

                        // Suspicious login checks / email notify
                        $sql_ip_prev_logins = mysqli_fetch_assoc(mysqli_query($mysqli, "
                            SELECT COUNT(log_id) AS ip_previous_logins
                            FROM logs
                            WHERE log_type = 'Login'
                              AND log_action = 'Success'
                              AND log_ip = '$session_ip'
                              AND log_user_id = $user_id
                        "));
                        $ip_previous_logins = escapeSql($sql_ip_prev_logins['ip_previous_logins']);

                        $sql_ua_prev_logins = mysqli_fetch_assoc(mysqli_query($mysqli, "
                            SELECT COUNT(log_id) AS ua_previous_logins
                            FROM logs
                            WHERE log_type = 'Login'
                              AND log_action = 'Success'
                              AND log_user_agent = '$session_user_agent'
                              AND log_user_id = $user_id
                        "));
                        $ua_prev_logins = escapeSql($sql_ua_prev_logins['ua_previous_logins']);

                        // Not in the demo, where everyone signs in from somewhere new (functions/demo.php)
                        if ($ip_previous_logins == 0 && $ua_prev_logins == 0 && !demoModeOn()) {
                            userMailSignInAlert($selectedRow['user_name'], $selectedRow['user_email'], 'new', getIP(), $_SERVER['HTTP_USER_AGENT'] ?? '');
                        }

                        // Option B: set session_user_id BEFORE logAudit()
                        $session_user_id = $user_id;
                        logAudit("Login", "Success", "$user_name successfully logged in $extended_log", 0, $user_id);

                        // New session ID for the authenticated session (CWE-384) - after the role choice, code or passkey, the old one
                        // leads on to it for a minute, for a second copy of the same form (signInNewSession())
                        signInNewSession($is_role_step || $is_mfa_step || $is_passkey_step ? $posted_token : '');

                        $_SESSION['user_id']    = $user_id;
                        $_SESSION['csrf_token'] = randomString(32);
                        $_SESSION['logged']     = true;
                        // A later password change ends this session (userSessionStamp())
                        $_SESSION['user_session_stamp'] = userSessionStamp($selectedRow['user_password'] ?? '');
                        // A passkey or provider sign-in is two-step already - MFA enforcement leaves it be (includes/load_user_session.php)
                        $_SESSION['signed_in_with'] = $via_provider ? 'provider' : ($is_passkey_step ? 'passkey' : ($via_imap ? 'imap' : 'password'));
                        $_SESSION['signed_in_via'] = ($via_provider ?: $via_imap)['name'] ?? '';

                        // An agent added outside ITFlow can have no settings row - it gets the one Admin > Users gives every agent,
                        // with the defaults, so the lists show a full page and their preferences save
                        mysqli_query($mysqli, "INSERT IGNORE INTO user_settings SET user_id = $user_id");

                        // Where they open ITFlow - their own start page (functions/user.php)
                        $config_start_page = userMovedPreferences($user_id)['start_page'];
                        $mfa_to_set_up = $force_mfa == 1 && $token == NULL && !$is_passkey_step && !$via_provider;
                        if ($mfa_to_set_up) {
                            $config_start_page = "user/mfa_enforcement.php";
                        }

                        // The vault session WITHOUT PASSWORD IN SESSION - opened at step 1, while the password was here (vaultSignIn()).
                        // After the role choice or two-step code it is already there; signing straight in, it is opened now.
                        // With a passkey it was opened by login_passkey.php, when the passkey could - or is unlocked later (vaultUnlock()).
                        // After a provider it stays locked - they never typed their password here
                        if (!$is_mfa_step && !$is_role_step && !$is_passkey_step && !$via_provider) {
                            vaultSignIn($user_id, $user_encryption_ciphertext, $password);
                        }

                        // NOW safe to clear pending sessions AFTER we used them
                        unset($_SESSION['pending_mfa_login']);
                        unset($_SESSION['pending_dual_login']);
                        unset($_SESSION['pending_passkey_login']);

                        // A new install's first admin is walked through what is left to set up, once (functions/getting_started.php) -
                        // after MFA enforcement, and not instead of a page they were on their way to
                        if (!$mfa_to_set_up && !isset($_GET['last_visited']) && gettingStartedFirstVisit($user_id)) {
                            redirect('admin/getting_started.php');
                        }

                        // Redirect
                        if (isset($_GET['last_visited']) && (str_starts_with(base64_decode($_GET['last_visited']), '/agent') || str_starts_with(base64_decode($_GET['last_visited']), '/admin'))) {
                            redirect($_SERVER["REQUEST_SCHEME"] . "://" . $config_base_url . base64_decode($_GET['last_visited']));
                        } else {
                            // A start page whose module is switched off (Admin > Settings > Modules) - the dashboard instead
                            moduleSwitchesLoad();
                            if (modulePathOff('agent/' . strtok((string) $config_start_page, '?'))) {
                                $config_start_page = 'dashboard.php';
                            }
                            redirect("agent/$config_start_page");
                        }

                    } else {

                        // MFA required — store *only what we need*, not password. A retried code keeps its token, so a
                        // second copy of a wrong code is checked as one more, not taken for a sign-in that ran out
                        $pending_mfa_token = ($is_mfa_step && !empty($pending_mfa['token'])) ? (string) $pending_mfa['token'] : bin2hex(random_bytes(32));

                        // The vault: from the role choice it was opened at step 1, on a retried code it was opened before,
                        // and from the initial login step it is opened now, with the password in memory (vaultSignIn())
                        if ($is_role_step) {
                            $sess = $pending_dual ?? ($_SESSION['pending_dual_login'] ?? null);
                            $agent_vault = !empty($sess['agent_vault']);
                        } elseif ($is_mfa_step) {
                            $agent_vault = !empty($pending_mfa['agent_vault']);
                        } else {
                            $agent_vault = vaultSignIn($user_id, $user_encryption_ciphertext, $password);
                        }

                        $_SESSION['pending_mfa_login'] = [
                            'email'            => (string) $selectedRow['user_email'],
                            'agent_user_id'    => $user_id,
                            'agent_vault'      => $agent_vault,
                            'via_imap'         => $via_imap,
                            'token'            => $pending_mfa_token,
                            // Keep the original issue time on a retry so the pending
                            // window actually expires, instead of being pushed forward
                            // by every wrong code.
                            'created'          => ($is_mfa_step && !empty($pending_mfa['created']))
                                                    ? intval($pending_mfa['created'])
                                                    : time()
                        ];

                        // Now that we've transferred what we need, it's safe to clear the dual-role pending session.
                        unset($_SESSION['pending_dual_login']);

                        $token_field = otpCodeInput('current_code', ['class' => 'mb-3', 'submit' => true, 'autofocus' => true, 'invalid' => $code_given && !$mfa_locked]);
                        // What they have to tap instead - a security key, a passkey, or both
                        $key_words = !$mfa_locked && securityKeysOn() ? implode(' or ', array_unique(array_map('passkeyWord', passkeyList($user_id)))) : '';

                        if ($mfa_locked) {

                            // No log row and no email while locked out. Both are
                            // per-request writes the attacker controls, and logging here
                            // would keep pushing the 10 minute window forward so the
                            // lockout could never clear. The MFA Failed rows that
                            // triggered it are already the audit trail.
                            header("HTTP/1.1 429 Too Many Requests");

                            $response = "
                                  <div class='alert alert-danger'>
                                    Too many incorrect 2FA codes. Please wait 10 minutes and sign in again.
                                  </div>";

                        } elseif ($code_given || $key_given) {

                            signInLogFailure('Login', 'MFA Failed', $key_given
                                ? "$user_email used a security key that was not accepted (" . escapeSql($key_failed) . ") - the password was right"
                                : "$user_email entered a wrong MFA code - the password was right", $user_id);

                            userMailSignInAlert($selectedRow['user_name'], $selectedRow['user_email'], 'mfa', getIP(), $_SERVER['HTTP_USER_AGENT'] ?? '');

                            $response = "
                                  <div class='alert alert-danger'>
                                    " . ($key_given ? "That key wasn't accepted. Try it again, or enter the code from your app." : 'Please enter a valid 2FA code.') . "
                                  </div>";
                        }
                    }

                // =========================
                // CLIENT FLOW
                // =========================
                } elseif ($selectedType === 2) {

                    if ($config_client_portal_enable != 1) {
                        header("HTTP/1.1 401 Unauthorized");

                        signInLogFailure('Client Login', 'Failed', "Failed sign in as $email - the client portal is turned off", $user_id, intval($selectedRow['contact_client_id'] ?? 0));

                        $response = "
                          <div class='alert alert-danger'>
                            Incorrect username or password.
                          </div>";
                    } else {

                        $client_id        = intval($selectedRow['contact_client_id'] ?? 0);
                        $contact_id       = intval($selectedRow['contact_id'] ?? 0);
                        $user_auth_method = escapeSql($selectedRow['user_auth_method'] ?? '');

                        // Two-step sign-in, when the contact turned it on (functions/portal.php):
                        // a remembered browser, or a code from their app. Wrong codes are
                        // counted per account, as an agent's are.
                        $client_mfa_secret = trim((string) ($selectedRow['user_token'] ?? ''));
                        // A passkey is two-step sign-in in itself, and so is an identity provider
                        $client_mfa_done = $client_mfa_secret === '' || $is_passkey_step || $via_provider;
                        $client_mfa_how = $via_provider ? ' with ' . escapeSql($via_provider['name']) : ($is_passkey_step ? " with a passkey ($passkey_name)" : '');
                        if ($via_imap) {
                            $client_mfa_how = ' with their mail password (' . escapeSql($via_imap['name']) . ')' . $client_mfa_how;
                        }
                        // A provider signs in a contact set to sign in only that way, too (user_auth_method azure)
                        $client_can_sign_in = $user_auth_method === 'local' || ($via_provider && $user_auth_method === 'azure');
                        $client_mfa_locked = false;
                        $client_code = preg_replace('/\s+/', '', (string) ($_POST['current_code'] ?? ''));
                        if (!preg_match('/^[0-9]{6}$/', $client_code)) {
                            $client_code = '';
                        }
                        if ($client_id && $contact_id && $client_can_sign_in && !$client_mfa_done) {
                            if (isset($_COOKIE['rememberme'])) {
                                $remember_tokens = mysqli_query($mysqli, "SELECT remember_token_token FROM remember_tokens
                                    WHERE remember_token_user_id = $user_id AND remember_token_created_at > (NOW() - INTERVAL $config_login_remember_me_expire DAY)");
                                while ($remember_row = mysqli_fetch_assoc($remember_tokens)) {
                                    if (hash_equals($remember_row['remember_token_token'], (string) $_COOKIE['rememberme'])) {
                                        $client_mfa_done = true;
                                        $client_mfa_how = ' with a remembered browser';
                                        break;
                                    }
                                }
                            }
                            if (!$client_mfa_done && $client_code !== '') {
                                $mfa_lock = mysqli_fetch_row(mysqli_query($mysqli, "SELECT GET_LOCK('itflow_login_mfa_$user_id', 10)"));
                                if (empty($mfa_lock[0])) {
                                    error_log("ITFlow: timed out waiting on the MFA rate limit lock for user $user_id, proceeding unserialized");
                                }
                                $client_mfa_locked = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(log_id) FROM logs
                                    WHERE log_user_id = $user_id AND log_type = 'Client Login' AND log_action = 'MFA Failed'
                                      AND log_created_at > (NOW() - INTERVAL 10 MINUTE)"))[0]) >= 5;
                                if (!$client_mfa_locked && TokenAuth6238::verify($client_mfa_secret, $client_code, 1)) {
                                    $client_mfa_done = true;
                                    $client_mfa_how = ' with two-step sign-in';
                                }
                            }
                        }

                        if ($client_id && $contact_id && $client_can_sign_in && !$client_mfa_done) {

                            // Ask for the code - keeping only who it is for, never the password; a retried code keeps its token, as for agents
                            $pending_mfa_token = ($is_mfa_step && !empty($pending_mfa['token'])) ? (string) $pending_mfa['token'] : bin2hex(random_bytes(32));
                            $_SESSION['pending_mfa_login'] = [
                                'type'           => 'client',
                                'email'          => (string) $selectedRow['user_email'],
                                'client_user_id' => $user_id,
                                'via_imap'       => $via_imap,
                                'token'          => $pending_mfa_token,
                                'created'        => ($is_mfa_step && !empty($pending_mfa['created'])) ? intval($pending_mfa['created']) : time(),
                            ];
                            unset($_SESSION['pending_dual_login']);

                            $token_field = otpCodeInput('current_code', ['class' => 'mb-3', 'submit' => true, 'autofocus' => true, 'invalid' => !$client_mfa_locked && ($client_code !== '' || isset($_POST['current_code']))]);

                            if ($client_mfa_locked) {
                                // As for agents: no log row while locked, so the window can run out
                                header("HTTP/1.1 429 Too Many Requests");
                                $response = "<div class='alert alert-danger'>Too many wrong codes. Wait 10 minutes and sign in again.</div>";
                            } elseif ($client_code !== '' || isset($_POST['current_code'])) {
                                signInLogFailure('Client Login', 'MFA Failed', "Client contact $user_email entered a wrong two-step sign-in code - the password was right", $user_id, $client_id);
                                $response = "<div class='alert alert-danger'>That code is not right - try the newest one in your app.</div>";
                            }

                        } elseif ($client_id && $contact_id && $client_can_sign_in) {

                            // Remember this browser for two-step sign-in, when asked
                            if ($client_mfa_secret !== '' && isset($_POST['remember_me']) && $is_mfa_step) {
                                $newRememberToken = bin2hex(random_bytes(64));
                                setcookie('rememberme', $newRememberToken, time() + 86400 * $config_login_remember_me_expire, "/", null, true, true);
                                mysqli_query($mysqli, "INSERT INTO remember_tokens SET remember_token_user_id = $user_id, remember_token_token = '$newRememberToken'");
                                $client_mfa_how .= ', remembering this browser';
                            }

                            // New session ID for the authenticated session (CWE-384), as for agents (signInNewSession())
                            signInNewSession($is_role_step || $is_mfa_step || $is_passkey_step ? $posted_token : '');

                            $_SESSION['client_logged_in'] = true;
                            $_SESSION['client_id']        = $client_id;
                            $_SESSION['user_id']          = $user_id;
                            $_SESSION['user_type']        = 2;
                            $_SESSION['contact_id']       = $contact_id;
                            $_SESSION['login_method']     = $via_provider ? 'provider' : 'local';
                            $_SESSION['signed_in_with']   = $via_provider ? 'provider' : ($is_passkey_step ? 'passkey' : ($via_imap ? 'imap' : 'password'));
                            $_SESSION['signed_in_via']    = ($via_provider ?: $via_imap)['name'] ?? '';
                            // A later password change ends this session (userSessionStamp())
                            $_SESSION['user_session_stamp'] = userSessionStamp($selectedRow['user_password'] ?? '');

                            // Keep consistent with agent flow (helps any shared session checks)
                            $_SESSION['logged']     = true;
                            $_SESSION['csrf_token'] = randomString(32);

                            // Option B: set session_user_id BEFORE logAudit()
                            $session_user_id = $user_id;
                            logAudit("Client Login", "Success", "Client contact $user_email successfully logged in locally$client_mfa_how", $client_id, $user_id);

                            // Clear any pending sessions (avoid stale dual-role/MFA state), and an agent's View as contact -
                            // and the vault a dual-role user's password opened, as they went on as the client
                            unset($_SESSION['pending_dual_login']);
                            unset($_SESSION['pending_mfa_login']);
                            unset($_SESSION['pending_passkey_login']);
                            unset($_SESSION['portal_view_as']);
                            unset($_SESSION['user_encryption_session_ciphertext'], $_SESSION['user_encryption_session_iv']);

                            header("Location: client/index.php");
                            exit();

                        } else {

                            // The account is there, but can't sign in here with a password
                            signInLogFailure('Client Login', 'Failed', "Failed sign in as $email - " . ($user_auth_method === 'azure' ? 'the account signs in with an identity provider, not a password' : 'the account has no contact or client'), $user_id, $client_id ?? 0);

                            header("HTTP/1.1 401 Unauthorized");
                            $response = "
                              <div class='alert alert-danger'>
                                Incorrect username or password.
                              </div>";
                        }
                    }
                }
            }
        }
    }
}

// Form state
$show_mfa_form   = (isset($token_field) && !empty($token_field));
$show_login_form = (!$show_role_choice && !$show_mfa_form);
$show_security_key = $show_mfa_form && !empty($key_words);

?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="light" data-lte-color-mode="off">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?= escapeHtml($company_name) ?> | Login</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">

    <link rel="stylesheet" href="<?= staticFileUrl('/libs/fontawesome-free/css/all.min.css') ?>">

    <?= faviconHtml() ?>

    <link rel="stylesheet" href="<?= staticFileUrl('/libs/adminlte/css/adminlte.min.css') ?>">
    <link rel="stylesheet" href="<?= staticFileUrl('/css/itflow_custom.css') ?>">
</head>
<body class="hold-transition login-page">

<div class="login-box">
    <div class="login-logo">
        <?php // The company's logo, else ITFlow's (companyLogosInside()) ?>
        <?= companyLogoImg('img-fluid', $company_name, true, 'height="110" width="380"') ?>
    </div>

    <div class="card">
        <div class="card-body login-card-body">

            <?php if (!empty($config_login_message)){ ?>
                <p class="login-box-msg px-0"><?= nl2br($config_login_message) ?></p>
            <?php } ?>

            <?php if (!empty($_SESSION['login_message'])) { ?>
                <div class="alert alert-<?= ($_SESSION['login_message_type'] ?? '') === 'success' ? 'success' : 'danger' ?>"><?= escapeHtml($_SESSION['login_message']) ?></div>
                <?php unset($_SESSION['login_message'], $_SESSION['login_message_type']); ?>
            <?php } ?>

            <?php if (isset($response)) { ?>
                <p><?= $response ?></p>
            <?php } ?>

            <?php if ($show_login_form && demoModeOn()) {
                $demo_portal = $config_client_portal_enable == 1 ? demoModePortalContact() : null; ?>
                <!-- The demo - a button for each of its accounts (functions/demo.php) -->
                <div data-demo-sign-in>
                    <p class="fw-semibold mb-2">Try the demo - sign in as</p>
                    <form method="post" class="row g-2 mb-2">
                        <?php foreach (DEMO_MODE_ACCOUNTS as $demo_account => $demo_details) { ?>
                            <div class="col-6">
                                <button type="submit" class="btn btn-outline-primary w-100" name="demo_sign_in" value="<?= escapeHtml($demo_account) ?>">
                                    <i class="fas fa-fw <?= escapeHtml($demo_details['icon']) ?> me-1"></i><?= escapeHtml($demo_details['label']) ?>
                                </button>
                            </div>
                        <?php } ?>
                        <?php if ($demo_portal) { ?>
                            <div class="col-6">
                                <button type="submit" class="btn btn-outline-secondary w-100" name="demo_sign_in" value="portal">
                                    <i class="fas fa-fw fa-user me-1"></i>Client Portal
                                </button>
                            </div>
                        <?php } ?>
                    </form>
                    <p class="small text-body-secondary mb-0">
                        <?php if ($demo_portal) { ?>
                            Client portal signs in as <?= escapeHtml($demo_portal['name']) ?> at <?= escapeHtml($demo_portal['client']) ?>.
                        <?php } ?>
                        Anyone can sign in, so don't put anything real in it - it goes back to fresh demo data every night.
                    </p>
                    <div class="d-flex align-items-center gap-2 my-3 small text-body-secondary">
                        <hr class="flex-grow-1 my-0"><span>or with an email</span><hr class="flex-grow-1 my-0">
                    </div>
                </div>
            <?php } ?>

            <form method="post">

                <?php if ($show_login_form): ?>
                    <!-- STEP 1: Email + Password -->
                    <div class="input-group mb-3">
                        <input type="email" class="form-control"
                            placeholder="Email"
                            name="email"
                            value="<?= htmlspecialchars($email_raw ?? '', ENT_QUOTES) ?>"
                            <?= $config_login_passkeys === 1 ? 'autocomplete="username webauthn"' : 'autocomplete="username"' ?>
                            required autofocus
                        >
                            <div class="input-group-text">
                                <span class="fas fa-envelope"></span>
                            </div>
                    </div>

                    <div class="input-group mb-3">
                        <input type="password" class="form-control" placeholder="Password" name="password" required>
                            <div class="input-group-text">
                                <span class="fas fa-lock"></span>
                            </div>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 mb-3" name="login">Sign In</button>
                <?php endif; ?>

                <?php if ($show_role_choice): ?>
                    <!-- STEP 2: Role choice only -->
                    <input type="hidden" name="pending_login_token"
                           value="<?= htmlspecialchars($_SESSION['pending_dual_login']['token'] ?? '', ENT_QUOTES) ?>">

                    <div class="mb-2 text-center">
                        <button type="submit" class="btn btn-dark w-100 mb-2" name="role_choice" value="agent">
                            Log in as Agent
                        </button>
                        <button type="submit" class="btn btn-light w-100" name="role_choice" value="client">
                            Log in as Client
                        </button>
                    </div>
                <?php endif; ?>

                <?php if ($show_mfa_form): ?>
                    <!-- STEP 3: MFA only - the code goes in six boxes and signs in on the last digit, so Remember comes first -->
                    <p class="small text-body-secondary mb-2">Enter the 6-digit code from your authenticator app.</p>

                    <div class="mb-3">
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="remember_me" name="remember_me">
                            <label class="form-check-label" for="remember_me">Remember this browser for <?= $config_login_remember_me_expire ?> day<?= $config_login_remember_me_expire === 1 ? '' : 's' ?></label>
                        </div>
                    </div>

                    <?= $token_field ?>

                    <input type="hidden" name="pending_mfa_token"
                           value="<?= htmlspecialchars($_SESSION['pending_mfa_login']['token'] ?? '', ENT_QUOTES) ?>">

                    <button type="submit" class="btn btn-dark w-100 mb-3" name="mfa_login">Verify & Sign In</button>
                <?php endif; ?>

            </form>

            <?php if ($show_security_key) { ?>
                <!-- A security key in place of the code (js/passkey.js, login_passkey.php) - shown once the browser is known to do them -->
                <form method="post" data-security-key data-endpoint="login_passkey.php" hidden>
                    <div class="d-flex align-items-center gap-2 mb-3 small text-body-secondary">
                        <hr class="flex-grow-1 my-0"><span>or</span><hr class="flex-grow-1 my-0">
                    </div>
                    <div data-passkey-message></div>
                    <input type="hidden" name="mfa_login" value="1">
                    <input type="hidden" name="pending_mfa_token" value="<?= htmlspecialchars($_SESSION['pending_mfa_login']['token'] ?? '', ENT_QUOTES) ?>">
                    <button type="button" class="btn btn-outline-primary w-100 mb-3" data-security-key-button>
                        <i class="fas fa-key me-2"></i>Use a <?= str_replace(' Or ', ' or ', ucwords($key_words)) ?>
                    </button>
                </form>
            <?php } ?>

            <?php if ($show_login_form && $login_providers) {
                // Carried through the provider and back - the agents' sign-in key, and where they were going
                $provider_carry = array_filter(['key' => is_string($_GET['key'] ?? null) ? $_GET['key'] : '', 'last_visited' => is_string($_GET['last_visited'] ?? null) ? $_GET['last_visited'] : '']); ?>
                <!-- Signing in through an identity provider (login_provider.php) -->
                <div data-login-providers>
                    <div class="d-flex align-items-center gap-2 mb-3 small text-body-secondary">
                        <hr class="flex-grow-1 my-0"><span>or</span><hr class="flex-grow-1 my-0">
                    </div>
                    <?php foreach ($login_providers as $login_provider) {
                        $login_provider_kind = identityProviderKind($login_provider);
                        $login_provider_url = ($login_provider['identity_provider_redirect_path'] ?: '/login_provider.php') . '?' . http_build_query(['provider' => intval($login_provider['identity_provider_id'])] + $provider_carry); ?>
                        <a class="btn btn-outline-secondary w-100 mb-2" href="<?= escapeHtml($login_provider_url) ?>">
                            <i class="<?= escapeHtml($login_provider_kind['icon']) ?> fa-fw me-2"></i><?= escapeHtml(count($login_providers) > 1 || $login_provider_kind['name'] !== $login_provider['identity_provider_name'] ? 'Sign In with ' . $login_provider['identity_provider_name'] : $login_provider_kind['button']) ?>
                        </a>
                    <?php } ?>
                </div>
            <?php } ?>

            <?php if ($show_login_form && $config_login_passkeys === 1) { ?>
                <!-- Sign in with a passkey (js/passkey.js, login_passkey.php) - shown once the browser is known to do passkeys -->
                <div data-passkey-sign-in data-endpoint="login_passkey.php" hidden>
                    <div class="d-flex align-items-center gap-2 mb-3 small text-body-secondary">
                        <hr class="flex-grow-1 my-0"><span>or</span><hr class="flex-grow-1 my-0">
                    </div>
                    <div data-passkey-message></div>
                    <button type="button" class="btn btn-outline-primary w-100 mb-3" data-passkey-button>
                        <i class="fas fa-fingerprint me-2"></i>Sign In with a Passkey
                    </button>
                    <form method="post" data-passkey-form>
                        <input type="hidden" name="passkey_login" value="1">
                        <input type="hidden" name="pending_passkey_token" value="">
                    </form>
                </div>
            <?php } ?>

            <?php if($config_client_portal_enable == 1){ ?>
                <hr>
                <div class="d-flex flex-wrap justify-content-between gap-2">
                    <?php if (!empty($config_smtp_provider)) { ?>
                        <a href="client/login_reset.php">Forgot password?</a>
                    <?php } ?>
                    <?php if (portalSignupOpen()) { ?>
                        <!-- People at a client that lets them can make their own portal account (functions/portal_invite.php) -->
                        <a href="client/signup.php" data-login-signup><i class="fas fa-user-plus me-1"></i>Create an account</a>
                    <?php } ?>
                </div>
            <?php } ?>

            <?php if (kbPublicOn()) { ?>
                <!-- The public help center - the Knowledge Base articles anyone can read (functions/kb.php) -->
                <div class="text-center mt-3">
                    <a href="guest/kb.php"><i class="fas fa-book me-1"></i>Help center</a>
                </div>
            <?php } ?>

        </div>
    </div>
</div>

<?php
if (!$config_whitelabel_enabled) {
    echo '<small class="text-body-secondary">Powered by ITFlow</small>';
}
?>

<script src="<?= staticFileUrl('/libs/bootstrap/js/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= staticFileUrl('/libs/adminlte/js/adminlte.min.js') ?>"></script>
<script src="<?= staticFileUrl('/js/login_prevent_resubmit.js') ?>"></script>
<script src="<?= staticFileUrl('/js/otp_input.js') ?>"></script>
<?php if (($show_login_form && $config_login_passkeys === 1) || $show_security_key) { ?>
    <script src="<?= staticFileUrl('/js/passkey.js') ?>"></script>
<?php } ?>

</body>
</html>
