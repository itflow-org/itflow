<?php

/*
 * ITFlow - the browser add-on for Firefox, as Mozilla signed it (functions/browser_addon.php). Opened in
 * Firefox, it offers to install the add-on, or to update the one it has.
 *
 * It takes no sign-in: Firefox asks for the file by itself, and what is in it is public anyway.
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../functions.php';

$addon_version = browserAddonFirefoxVersion();
if ($addon_version === '') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This ITFlow doesn't come with the Firefox add-on yet.";
    exit;
}

$addon_file = __DIR__ . '/../../' . BROWSER_ADDON_FILE;
header('Content-Type: application/x-xpinstall');
header('Content-Disposition: inline; filename="itflow-browser-addon-' . $addon_version . '.xpi"');
header('Content-Length: ' . filesize($addon_file));
header('Cache-Control: no-cache');
readfile($addon_file);
