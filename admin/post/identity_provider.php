<?php

/*
 * Admin > Integrations > Identity Providers (functions/identity_provider.php) - Add and Edit, turning one off and
 * on, and Delete. What changed is in the audit log - never the secret.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['save_identity_provider'])) {

    validateCSRFToken();

    if (!identityProvidersReady()) {
        flashAlert('Identity providers arrive with a database update - run it first.', 'error');
        redirect('update.php');
    }

    $identity_provider_id = intval($_POST['identity_provider_id'] ?? 0);
    $before = $identity_provider_id ? identityProviderRow($identity_provider_id) : null;
    if ($identity_provider_id && !$before) {
        flashAlert('That identity provider no longer exists.', 'error');
        redirect('identity_providers.php');
    }

    [$after, $errors] = identityProviderCheck($_POST, $before);
    if ($errors) {
        flashAlert('Not saved - ' . escapeHtml(reset($errors)), 'error');
        redirect();
    }

    $name = $after['identity_provider_name'];
    $kind = identityProviderKinds()[$after['identity_provider_kind']];
    if ($before) {
        $lines = identityProviderChangeLines($before, $after);
        if (!$lines) {
            flashAlert('Nothing changed on <strong>' . escapeHtml($name) . '</strong>', 'info');
            redirect();
        }
        identityProviderWrite($after, $identity_provider_id);
        logAudit("Identity Provider", "Edit", "$session_name changed identity provider " . escapeSql($before['identity_provider_name'] . ': ' . implode('; ', $lines)), 0, $identity_provider_id);
        flashAlert('<strong>' . escapeHtml($name) . '</strong> saved');
        redirect();
    }

    $identity_provider_id = identityProviderWrite($after);
    logAudit("Identity Provider", "Create", "$session_name added identity provider " . escapeSql($name . ($name !== $kind['name'] ? " ({$kind['name']})" : '') . ($after['identity_provider_domains'] !== '' ? ' for ' . $after['identity_provider_domains'] : '')), 0, $identity_provider_id);
    flashAlert('<strong>' . escapeHtml($name) . '</strong> created' . ($kind['oauth'] ? ' - its button is on the sign-in page' : ''));
    redirect('identity_providers.php');

}

// Turn it off - no one signs in with it - or on again
if (isset($_GET['turn_identity_provider_off']) || isset($_GET['turn_identity_provider_on'])) {

    validateCSRFToken();

    $on = isset($_GET['turn_identity_provider_on']);
    $provider = identityProviderRow($on ? $_GET['turn_identity_provider_on'] : $_GET['turn_identity_provider_off']);
    if (!$provider) {
        flashAlert('That identity provider no longer exists.', 'error');
        redirect('identity_providers.php');
    }
    $identity_provider_id = intval($provider['identity_provider_id']);
    // A mail server has to answer before it checks passwords - one that doesn't would turn every one on its domains away
    if ($on && $provider['identity_provider_kind'] === 'imap') {
        [$reached, $why] = identityProviderImapReach($provider);
        if (!$reached) {
            flashAlert('<strong>' . escapeHtml($provider['identity_provider_name']) . '</strong> is still off - ' . escapeHtml(lcfirst($why)), 'error');
            redirect();
        }
    }
    mysqli_query($mysqli, "UPDATE identity_providers SET identity_provider_enabled = " . ($on ? 1 : 0) . " WHERE identity_provider_id = $identity_provider_id");
    logAudit("Identity Provider", "Edit", "$session_name turned identity provider " . escapeSql($provider['identity_provider_name']) . ($on ? ' on' : ' off'), 0, $identity_provider_id);
    flashAlert('<strong>' . escapeHtml($provider['identity_provider_name']) . '</strong> turned ' . ($on ? 'on' : 'off - no one signs in with it'), $on ? 'success' : 'error');
    redirect();

}

if (isset($_GET['delete_identity_provider'])) {

    validateCSRFToken();

    $provider = identityProviderRow($_GET['delete_identity_provider']);
    if (!$provider) {
        flashAlert('That identity provider no longer exists.', 'error');
        redirect('identity_providers.php');
    }
    $identity_provider_id = intval($provider['identity_provider_id']);
    mysqli_query($mysqli, "DELETE FROM identity_providers WHERE identity_provider_id = $identity_provider_id");
    logAudit("Identity Provider", "Delete", "$session_name deleted identity provider " . escapeSql($provider['identity_provider_name']), 0, $identity_provider_id);
    flashAlert('<strong>' . escapeHtml($provider['identity_provider_name']) . '</strong> deleted', 'error');
    redirect('identity_providers.php');

}
