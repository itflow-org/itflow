<?php

/*
 * Agents' browsers with the ITFlow add-on (Admin > Users > Browser Add-on) - disconnecting
 * them. The work is in functions/browser_addon.php.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_GET['disconnect_browser_addon']) || isset($_POST['bulk_disconnect_browser_addons'])) {

    validateCSRFToken();

    $gone = [];
    foreach (isset($_GET['disconnect_browser_addon']) ? [$_GET['disconnect_browser_addon']] : (array) ($_POST['browser_addon_ids'] ?? []) as $addon_id) {
        $agent = browserAddonReady() ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_id, user_name, user_email FROM browser_addons JOIN users ON user_id = addon_user_id
            WHERE addon_pending = 0 AND addon_id = " . intval($addon_id))) : null;
        $name = $agent ? browserAddonRemove($agent['user_id'], $addon_id) : '';
        if ($name === '') {
            continue;
        }
        logAudit("User", "Edit", "$session_name disconnected " . escapeSql($agent['user_name']) . "'s browser add-on in " . escapeSql($name), 0, intval($agent['user_id']));
        $gone[intval($agent['user_id'])]['agent'] = $agent;
        $gone[intval($agent['user_id'])]['names'][] = $name;
    }

    // One email each, however many of theirs it was - none for an admin's own
    foreach ($gone as $user_id => $one) {
        if ($user_id !== intval($session_user_id)) {
            userNotifyChange($one['agent']['user_name'], $one['agent']['user_email'], 'an administrator disconnected the ITFlow add-on in ' . implode(', ', $one['names']) . ' - connect it again in Your account > Security if you still use it');
        }
    }

    $count = array_sum(array_map(function ($one) { return count($one['names']); }, $gone));
    if ($count === 0) {
        flashAlert(isset($_GET['disconnect_browser_addon']) ? 'That one is already gone' : 'Nothing was selected', 'error');
    } elseif ($count === 1) {
        $one = reset($gone);
        flashAlert('<strong>' . escapeHtml($one['agent']['user_name'] . "'s " . $one['names'][0]) . '</strong> disconnected - its add-on can no longer open any credentials', 'error');
    } else {
        flashAlert("Disconnected <strong>$count</strong> browsers - their add-ons can no longer open any credentials", 'error');
    }

    redirect();

}
