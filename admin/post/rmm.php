<?php

/*
 * Admin > Integrations > RMM Providers - Add and Edit (asked first by check_rmm_provider, which answers in
 * JSON, so what is wrong shows beside each field), Test the connection, Sync now, turning a
 * provider off and on, Delete, and on a provider's Clients page linking its clients to
 * ITFlow's - one at a time, the suggested ones, unlinking, and bringing back devices whose
 * assets were deleted (functions/rmm.php). What changed is in the audit log - keys and
 * secrets only as changed. Network platforms (Admin > Integrations > Network Platforms) are the same, in
 * their family's words (rmmFamilyWords()).
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['check_rmm_provider']) || isset($_POST['add_rmm_provider']) || isset($_POST['edit_rmm_provider'])) {

    validateCSRFToken();

    $checking = isset($_POST['check_rmm_provider']);
    $provider_id = intval($_POST['provider_id'] ?? 0);
    $before = $provider_id ? rmmProviderRow($provider_id) : null;
    $words = rmmFamilyWords($before ? rmmFamily($before) : (rmmKind((string) ($_POST['kind'] ?? '')) ? rmmFamily((string) $_POST['kind']) : (($_POST['family'] ?? '') === 'network' ? 'network' : 'rmm')));

    $refuse = function ($text) use ($checking) {
        if ($checking) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'errors' => ['name' => $text]]);
            exit;
        }
        flashAlert(escapeHtml($text), 'error');
        redirect($words['page']);
    };
    if ($provider_id && !$before) {
        $refuse('That ' . $words['full'] . ' no longer exists - close this and look again.');
    }
    if ($before && !rmmKind($before)) {
        $refuse('This ITFlow doesn\'t know that provider\'s kind of RMM.');
    }

    [$after, $errors] = rmmProviderCheck($_POST, $before);

    if ($checking) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => !$errors, 'errors' => $errors]);
        exit;
    }

    // Only reached without the window's script - say the first thing wrong
    if ($errors) {
        flashAlert('Not saved - ' . escapeHtml(reset($errors)), 'error');
        redirect();
    }

    $name = $after['rmm_provider_name'];
    $kind = rmmKind($after['rmm_provider_kind']);
    if ($before) {
        $lines = rmmProviderChangeLines($before, $after);
        if (!$lines) {
            flashAlert('Nothing changed on <strong>' . escapeHtml($name) . '</strong>', 'info');
            redirect();
        }
        rmmProviderWrite($after, $provider_id);
        logAudit($words['audit'], "Edit", "$session_name changed {$words['full']} " . escapeSql(rmmProviderName($before) . ': ' . implode('; ', $lines)), 0, $provider_id);
    } else {
        $provider_id = rmmProviderWrite($after);
        logAudit($words['audit'], "Create", "$session_name added {$words['full']} " . escapeSql($name . ($name !== $kind['name'] ? " ({$kind['name']})" : '') . ($after['rmm_provider_api_url'] !== '' ? ' at ' . $after['rmm_provider_api_url'] : '')), 0, $provider_id);
    }

    // Try it - and, connected, bring in its clients so they can be linked
    $provider = rmmProviderRow($provider_id);
    $back = $before ? null : "rmm_clients.php?provider_id=$provider_id";
    if (!intval($provider['rmm_provider_active'])) {
        flashAlert('<strong>' . escapeHtml($name) . '</strong> saved - it is off, so nothing is brought in');
        redirect($back);
    }
    // Asking it can take a while - the agent's other pages don't wait on it (rmmWithoutSession())
    $test = rmmWithoutSession(function () use ($provider) {
        $test = rmmTest($provider);
        if ($test['ok']) {
            rmmSync($provider, 0, 60);
        }
        return $test;
    });
    if (!$test['ok']) {
        flashAlert('<strong>' . escapeHtml($name) . '</strong> saved, but it didn\'t answer: ' . escapeHtml($test['text']), 'warning');
        redirect($back);
    }
    flashAlert('<strong>' . escapeHtml($name) . '</strong> saved. ' . escapeHtml($test['text']) . ($before ? '' : ' Now link its ' . $words['clients'] . ' to your clients.'));
    redirect($back);

}

// Try the connection
if (isset($_GET['test_rmm_provider'])) {

    validateCSRFToken();

    $provider = rmmProviderRow($_GET['test_rmm_provider']);
    if (!$provider) {
        flashAlert('That provider or platform no longer exists.', 'error');
        redirect('rmm_providers.php');
    }
    $test = rmmWithoutSession(function () use ($provider) {
        return rmmTest($provider);
    });
    flashAlert('<strong>' . escapeHtml(rmmProviderName($provider)) . '</strong> - ' . escapeHtml($test['text']), $test['ok'] ? 'success' : 'error');
    redirect();

}

// Sync now - its clients, and the linked ones' devices
if (isset($_GET['sync_rmm'])) {

    validateCSRFToken();

    $provider = rmmProviderRow($_GET['sync_rmm']);
    if (!rmmProviderUsable($provider)) {
        flashAlert('That provider or platform isn\'t set up, or is turned off.', 'error');
        redirect();
    }
    set_time_limit(180);
    $sync = rmmWithoutSession(function () use ($provider) {
        return rmmSync($provider, 0, 150);
    });
    flashAlert('<strong>' . escapeHtml(rmmProviderName($provider)) . '</strong> ' . ($sync['ok'] ? 'synced - ' : 'didn\'t sync - ') . escapeHtml($sync['note']), $sync['ok'] ? 'success' : 'error');
    redirect();

}

// Turn it off - nothing is brought in - or on again
if (isset($_GET['turn_rmm_provider_off']) || isset($_GET['turn_rmm_provider_on'])) {

    validateCSRFToken();

    $on = isset($_GET['turn_rmm_provider_on']);
    $provider = rmmProviderRow($on ? $_GET['turn_rmm_provider_on'] : $_GET['turn_rmm_provider_off']);
    if (!$provider) {
        flashAlert('That provider or platform no longer exists.', 'error');
        redirect('rmm_providers.php');
    }
    $provider_id = intval($provider['rmm_provider_id']);
    $name = rmmProviderName($provider);
    $words = rmmFamilyWords(rmmFamily($provider));
    // Back on, the alerts open then are taken as known - not a ticket each for all that came up while it was off
    mysqli_query($mysqli, "UPDATE rmm_providers SET rmm_provider_active = " . ($on ? 1 : 0) . ($on && intval($provider['rmm_provider_active']) === 0 && rmmAlertsReady() ? ', rmm_provider_alerts_since = NULL' : '') . " WHERE rmm_provider_id = $provider_id");
    logAudit($words['audit'], "Edit", "$session_name turned {$words['full']} " . escapeSql($name) . ($on ? ' on' : ' off'), 0, $provider_id);
    flashAlert('<strong>' . escapeHtml($name) . '</strong> is ' . ($on ? 'on - the linked ' . $words['clients'] . '\' devices come in again with the next sync' : 'off - nothing is brought in'));
    redirect();

}

// Delete - the provider, its client links, what it said about each device and the alerts it raised go; the assets and tickets stay
if (isset($_GET['delete_rmm_provider'])) {

    validateCSRFToken();

    $provider = rmmProviderRow($_GET['delete_rmm_provider']);
    if (!$provider) {
        flashAlert('That provider or platform no longer exists.', 'error');
        redirect('rmm_providers.php');
    }
    $provider_id = intval($provider['rmm_provider_id']);
    $name = rmmProviderName($provider);
    $words = rmmFamilyWords(rmmFamily($provider));
    $devices = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM rmm_devices WHERE rmm_device_provider_id = $provider_id AND rmm_device_asset_id > 0"))[0]);
    mysqli_query($mysqli, "DELETE FROM rmm_devices WHERE rmm_device_provider_id = $provider_id");
    if (rmmNetworksReady()) {
        mysqli_query($mysqli, "DELETE FROM rmm_networks WHERE rmm_network_provider_id = $provider_id");
    }
    if (rmmSeenReady()) {
        mysqli_query($mysqli, "DELETE FROM rmm_seen WHERE rmm_seen_provider_id = $provider_id");
    }
    if (rmmAlertsReady()) {
        mysqli_query($mysqli, "DELETE FROM rmm_alerts WHERE rmm_alert_provider_id = $provider_id");
    }
    mysqli_query($mysqli, "DELETE FROM rmm_clients WHERE rmm_client_provider_id = $provider_id");
    mysqli_query($mysqli, "DELETE FROM rmm_providers WHERE rmm_provider_id = $provider_id");
    logAudit($words['audit'], "Delete", "$session_name deleted {$words['full']} " . escapeSql($name) . " - the $devices assets it brought in stay, no longer kept up", 0, $provider_id);
    flashAlert('<strong>' . escapeHtml($name) . '</strong> deleted - the ' . number_format($devices) . ' asset' . ($devices === 1 ? '' : 's') . ' it brought in stay, as they are', 'error');
    redirect($words['page']);

}

/*
 * Link one of a provider's clients to an ITFlow client - and bring its devices in now. Linked
 * to another client before, what the sync knew about its devices is forgotten, so they come in
 * afresh at the new one; the old client's assets stay, no longer kept up.
 */
$rmm_link_client = function (array $rmm_client, int $client_id) use ($mysqli, &$session_name) {
    $rmm_client_id = intval($rmm_client['rmm_client_id']);
    $before = intval($rmm_client['rmm_client_client_id']);
    $name = rmmProviderName($rmm_client);
    $left = 0;
    if ($before && $before !== $client_id) {
        $left = rmmForgetClientDevices($rmm_client_id, $name, 'its client there was linked to another one');
    }
    mysqli_query($mysqli, "UPDATE rmm_clients SET rmm_client_client_id = $client_id, rmm_client_synced_at = NULL WHERE rmm_client_id = $rmm_client_id");
    $client_name = (string) getFieldById('clients', $client_id, 'client_name');
    $words = rmmFamilyWords(rmmFamily($rmm_client));
    logAudit($words['audit'], "Link", "$session_name linked " . escapeSql("$name {$words['client']} {$rmm_client['rmm_client_name']} to $client_name"), $client_id, intval($rmm_client['rmm_client_provider_id']));
    return ['client_name' => $client_name, 'left' => $left, 'before_name' => $before ? (string) getFieldById('clients', $before, 'client_name') : ''];
};

if (isset($_POST['link_rmm_client'])) {

    validateCSRFToken();

    $rmm_client = rmmClientRow($_POST['rmm_client_id'] ?? 0);
    $client_id = intval($_POST['client_id'] ?? 0);
    $client = $client_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_id, client_archived_at FROM clients WHERE client_id = $client_id")) : null;
    if (!$rmm_client || $rmm_client['rmm_client_removed_at'] !== null) {
        flashAlert('It is no longer listed there - sync again.', 'error');
        redirect();
    }
    $back = 'rmm_clients.php?provider_id=' . intval($rmm_client['rmm_client_provider_id']);
    if (!$client || $client['client_archived_at'] !== null) {
        flashAlert('Pick a client to link it to.', 'error');
        redirect($back);
    }
    if (intval($rmm_client['rmm_client_client_id']) === $client_id) {
        flashAlert('<strong>' . escapeHtml($rmm_client['rmm_client_name']) . '</strong> is linked to that client already', 'info');
        redirect($back);
    }

    $linked = $rmm_link_client($rmm_client, $client_id);
    set_time_limit(180);
    // Its devices now - just its own; the agent's other pages don't wait on it
    $sync = rmmWithoutSession(function () use ($rmm_client) {
        return rmmSync(rmmProviderRow($rmm_client['rmm_client_provider_id']), intval($rmm_client['rmm_client_id']), 150);
    });
    $left = $linked['left'] ? '. The ' . ($linked['left'] === 1 ? 'asset' : $linked['left'] . ' assets') . ' brought in for <strong>' . escapeHtml($linked['before_name']) . '</strong> ' . ($linked['left'] === 1 ? 'stays there - archive it if it was' : 'stay there - archive them if they were') . ' never theirs.' : '';
    flashAlert('<strong>' . escapeHtml($rmm_client['rmm_client_name']) . '</strong> linked to <strong>' . escapeHtml($linked['client_name']) . '</strong> - ' . escapeHtml($sync['note']) . $left, $sync['ok'] ? 'success' : 'warning');
    redirect($back);

}

// Link the suggested ones - one, or all of a provider's - to the client of the same name
if (isset($_GET['link_rmm_suggested'])) {

    validateCSRFToken();

    $provider = rmmProviderRow($_GET['provider_id'] ?? 0);
    if (!$provider) {
        flashAlert('That provider or platform no longer exists.', 'error');
        redirect('rmm_providers.php');
    }
    $provider_id = intval($provider['rmm_provider_id']);
    $words = rmmFamilyWords(rmmFamily($provider));
    $back = "rmm_clients.php?provider_id=$provider_id";
    $suggestions = rmmClientSuggestions($provider_id);
    if ($_GET['link_rmm_suggested'] !== 'all') {
        $only = intval($_GET['link_rmm_suggested']);
        $suggestions = isset($suggestions[$only]) ? [$only => $suggestions[$only]] : [];
    }
    if (!$suggestions) {
        flashAlert('Nothing to link - there is no client of the same name', 'info');
        redirect($back);
    }
    foreach ($suggestions as $rmm_client_id => $client_id) {
        $rmm_link_client(rmmClientRow($rmm_client_id), $client_id);
    }
    set_time_limit(180);
    $sync = rmmWithoutSession(function () use ($provider, $suggestions) {
        return rmmSync($provider, count($suggestions) === 1 ? intval(array_key_first($suggestions)) : 0, 150);
    });
    flashAlert(count($suggestions) . ' ' . $words['client'] . (count($suggestions) === 1 ? '' : 's') . ' linked - ' . escapeHtml($sync['note']), $sync['ok'] ? 'success' : 'warning');
    redirect($back);

}

// Unlink - its devices stop coming in; their assets stay, no longer in the RMM
if (isset($_GET['unlink_rmm_client'])) {

    validateCSRFToken();

    $rmm_client = rmmClientRow($_GET['unlink_rmm_client']);
    if (!$rmm_client || !intval($rmm_client['rmm_client_client_id'])) {
        flashAlert('That client isn\'t linked.', 'info');
        redirect();
    }
    $rmm_client_id = intval($rmm_client['rmm_client_id']);
    $words = rmmFamilyWords(rmmFamily($rmm_client));
    rmmForgetClientDevices($rmm_client_id, rmmProviderName($rmm_client), "its {$words['client']} there was unlinked");
    mysqli_query($mysqli, "UPDATE rmm_clients SET rmm_client_client_id = 0, rmm_client_synced_at = NULL WHERE rmm_client_id = $rmm_client_id");
    logAudit($words['audit'], "Unlink", "$session_name unlinked " . escapeSql(rmmProviderName($rmm_client) . " {$words['client']} {$rmm_client['rmm_client_name']} from " . $rmm_client['client_name']), intval($rmm_client['rmm_client_client_id']), intval($rmm_client['rmm_client_provider_id']));
    flashAlert('<strong>' . escapeHtml($rmm_client['rmm_client_name']) . '</strong> unlinked - its devices no longer come in. Their assets stay.', 'error');
    redirect('rmm_clients.php?provider_id=' . intval($rmm_client['rmm_client_provider_id']));

}

// Bring back - devices whose assets were deleted in ITFlow are matched or made again, now
if (isset($_GET['rmm_bring_back'])) {

    validateCSRFToken();

    $rmm_client = rmmClientRow($_GET['rmm_bring_back']);
    if (!$rmm_client || !intval($rmm_client['rmm_client_client_id'])) {
        flashAlert('That client isn\'t linked.', 'error');
        redirect();
    }
    $rmm_client_id = intval($rmm_client['rmm_client_id']);
    mysqli_query($mysqli, "DELETE FROM rmm_devices WHERE rmm_device_rmm_client_id = $rmm_client_id AND rmm_device_asset_id = 0");
    $brought = mysqli_affected_rows($mysqli);
    $brought_networks = 0;
    if (rmmNetworksReady()) {
        mysqli_query($mysqli, "DELETE FROM rmm_networks WHERE rmm_network_rmm_client_id = $rmm_client_id AND rmm_network_network_id = 0");
        $brought_networks = mysqli_affected_rows($mysqli);
    }
    set_time_limit(180);
    $sync = rmmWithoutSession(function () use ($rmm_client, $rmm_client_id) {
        return rmmSync(rmmProviderRow($rmm_client['rmm_client_provider_id']), $rmm_client_id, 150);
    });
    $words = rmmFamilyWords(rmmFamily($rmm_client));
    $brought_words = implode(' and ', array_filter([$brought || !$brought_networks ? "$brought deleted device" . ($brought === 1 ? '' : 's') : '', $brought_networks ? "$brought_networks deleted network" . ($brought_networks === 1 ? '' : 's') : '']));
    logAudit($words['audit'], "Edit", "$session_name brought back $brought_words of " . escapeSql(rmmProviderName($rmm_client) . " {$words['client']} {$rmm_client['rmm_client_name']}"), intval($rmm_client['rmm_client_client_id']), intval($rmm_client['rmm_client_provider_id']));
    flashAlert('<strong>' . escapeHtml($rmm_client['rmm_client_name']) . '</strong> - ' . escapeHtml($sync['note']), $sync['ok'] ? 'success' : 'warning');
    redirect('rmm_clients.php?provider_id=' . intval($rmm_client['rmm_client_provider_id']));

}
