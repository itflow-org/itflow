<?php

/*
 * ITFlow - asset interfaces: the ports and network cards of an asset, the
 * network and address on each, and what each is plugged into.
 *
 * An interface's IP is an address, DHCP, or nothing (a switch port). Saved
 * with a network, the address must be inside it; two devices on one address
 * is allowed (a floating address, a mistake being documented) but said. The
 * network and the interface it connects to must be the same client's, and a
 * connection is one-to-one: connecting a port that was connected elsewhere
 * moves it. The network page reads these with networkAddresses()
 * (functions/network.php).
 *
 * Connecting fills nothing in on the other asset: New and Edit Interface fill
 * this end's empty network and VLANs from the port picked, in the form
 * (agent/js/interface_form.js), and the asset page flags a cable whose two
 * ends can't both be right (interfaceLinkMismatch()).
 */

/** Asset types drawn as a row of ports on the asset page, not only a table. */
const INTERFACE_PORT_MAP_TYPES = ['Switch', 'Firewall/Router', 'Access Point', 'Modem/ONT', 'NAS', 'NVR/DVR'];

/** Interface types that are a cage for a module, not a copper port - an SFP port's kind. Matched without case. */
const INTERFACE_SFP_TYPES = ['SFP', 'SFP+', 'SFP28', 'QSFP', 'QSFP+', 'QSFP28', 'QSFP-DD', 'Fiber'];

/** Interface types that aren't a network port to count - radios, virtual and logical interfaces, coax, console. */
const INTERFACE_NOT_PORT_PATTERN = '/\\b(wi-?fi|wireless|wlan|radio|virtual|vlan|loopback|bridge|tunnel|bond|lag|coax|coaxial|console|serial|cellular|lte|5g)\\b/i';

/** Interface names of a management port - mgmt0, iDRAC, iLO, IPMI - which isn't one of the ports a count counts, nor where their numbering goes on from. */
const INTERFACE_MANAGEMENT_PATTERN = '/^(mgmt|management|ipmi|idrac|ilo|bmc|oob|console)[\\s\\/_-]?\\d*$/i';

/** One interface by id, with its asset, network and what it is connected to - raw, or null. */
function interfaceRow($interface_id) {
    global $mysqli;
    $interface_id = intval($interface_id);
    if (!$interface_id) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_interfaces.*, asset_id, asset_name, asset_type, asset_client_id, asset_archived_at,
            network_name, network, network_type, network_archived_at
        FROM asset_interfaces
        JOIN assets ON asset_id = interface_asset_id
        LEFT JOIN networks ON network_id = interface_network_id AND interface_network_id > 0
        WHERE interface_id = $interface_id LIMIT 1"));
    if (!$row) {
        return null;
    }
    $row['link'] = interfaceLinks([$interface_id])[$interface_id] ?? null;
    return $row;
}

/**
 * For post handlers: the interface a request names, after the module and
 * client checks - or back with an error. Sets the global $client_id.
 */
function interfaceForRequest($interface_id, $level) {
    global $client_id;
    enforceUserPermission('module_support', $level);
    $row = interfaceRow($interface_id);
    if (!$row) {
        flashAlert('That interface no longer exists', 'error');
        redirect();
    }
    $client_id = intval($row['asset_client_id']);
    enforceClientAccess();
    return $row;
}

/** For modals: the same, or the modal's error. */
function interfaceForModal($interface_id, $level = 2) {
    global $client_id;
    if (!networkCan($level)) {
        echo json_encode(['error' => 'Your role cannot change interfaces.']);
        exit;
    }
    $row = interfaceRow($interface_id);
    if (!$row) {
        echo json_encode(['error' => 'That interface no longer exists.']);
        exit;
    }
    $client_id = intval($row['asset_client_id']);
    if (!hasClientAccess($client_id)) {
        echo json_encode(['error' => 'You do not have access to that client.']);
        exit;
    }
    return $row;
}

/** The asset interfaces are being added to, for a post handler - after the same checks. */
function interfaceAssetForRequest($asset_id, $level = 2) {
    global $mysqli, $client_id;
    enforceUserPermission('module_support', $level);
    $asset = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_id, asset_name, asset_type, asset_client_id FROM assets WHERE asset_id = " . intval($asset_id) . " LIMIT 1"));
    if (!$asset) {
        flashAlert('That asset no longer exists', 'error');
        redirect();
    }
    $client_id = intval($asset['asset_client_id']);
    enforceClientAccess();
    return $asset;
}

/** The same, for a modal. */
function interfaceAssetForModal($asset_id) {
    global $mysqli, $client_id;
    if (!networkCan(2)) {
        echo json_encode(['error' => 'Your role cannot change interfaces.']);
        exit;
    }
    $asset = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_id, asset_name, asset_type, asset_client_id FROM assets WHERE asset_id = " . intval($asset_id) . " LIMIT 1"));
    if (!$asset) {
        echo json_encode(['error' => 'That asset no longer exists.']);
        exit;
    }
    $client_id = intval($asset['asset_client_id']);
    if (!hasClientAccess($client_id)) {
        echo json_encode(['error' => 'You do not have access to that client.']);
        exit;
    }
    return $asset;
}

/** The interfaces a bulk action names (interface_ids[]) that this agent may change - [id => row]. */
function interfacesForBulk($level = 2) {
    enforceUserPermission('module_support', $level);
    $rows = [];
    foreach (array_unique(array_map('intval', (array) ($_POST['interface_ids'] ?? []))) as $interface_id) {
        $row = interfaceRow($interface_id);
        if ($row && hasClientAccess($row['asset_client_id'])) {
            $rows[$interface_id] = $row;
        }
    }
    return $rows;
}

/**
 * What some interfaces are connected to - [interface_id => the other end:
 * interface_id, interface_name, interface_description, interface_network_id,
 * interface_vlans, network_name, asset_id, asset_name, asset_type,
 * asset_archived_at].
 */
function interfaceLinks(array $interface_ids) {
    global $mysqli;
    $interface_ids = array_values(array_filter(array_map('intval', $interface_ids)));
    if (!$interface_ids) {
        return [];
    }
    $in = implode(',', $interface_ids);
    $links = [];
    // Each end asked about, with the other - both, when both ends of a cable are asked about
    $columns = "i.interface_id, i.interface_name, i.interface_description, i.interface_network_id, i.interface_vlans, n.network_name, a.asset_id, a.asset_name, a.asset_type, a.asset_archived_at";
    $joins = "JOIN assets a ON a.asset_id = i.interface_asset_id LEFT JOIN networks n ON n.network_id = i.interface_network_id AND i.interface_network_id > 0";
    $sql = mysqli_query($mysqli, "SELECT l.interface_link_id, l.interface_a_id AS end_id, $columns FROM asset_interface_links l JOIN asset_interfaces i ON i.interface_id = l.interface_b_id $joins
            WHERE l.interface_a_id IN ($in)
        UNION ALL
        SELECT l.interface_link_id, l.interface_b_id AS end_id, $columns FROM asset_interface_links l JOIN asset_interfaces i ON i.interface_id = l.interface_a_id $joins
            WHERE l.interface_b_id IN ($in)
        ORDER BY interface_link_id");
    while ($row = mysqli_fetch_assoc($sql)) {
        $end = intval($row['end_id']);
        if ($end !== intval($row['interface_id']) && !isset($links[$end])) {
            unset($row['interface_link_id'], $row['end_id']);
            $links[$end] = $row;
        }
    }
    return $links;
}

/**
 * Connect an interface to another, or to nothing ($other_id 0). One cable per
 * port: whatever either end was connected to before is let go.
 */
function interfaceConnect($interface_id, $other_id) {
    global $mysqli;
    $interface_id = intval($interface_id);
    $other_id = intval($other_id);
    $ends = array_filter([$interface_id, $other_id]);
    if (!$ends) {
        return;
    }
    $in = implode(',', $ends);
    mysqli_query($mysqli, "DELETE FROM asset_interface_links WHERE interface_a_id IN ($in) OR interface_b_id IN ($in)");
    if ($interface_id && $other_id && $interface_id !== $other_id) {
        mysqli_query($mysqli, "INSERT INTO asset_interface_links SET interface_a_id = $interface_id, interface_b_id = $other_id");
    }
}

/*
 * The port an interface is connected to given this one's network and VLANs, where it has none - so a cable's two
 * ends are documented once, from whichever side is done. What the other end has already stays, and one on an archived
 * asset is left. Says so in that asset's History and the audit log; returns what it filled in - "SW01 Port 12: Office
 * LAN, VLAN 20" - or ''.
 */
function interfaceFillOtherEnd($interface_id) {
    global $mysqli, $session_name;
    $interface_id = intval($interface_id);
    $here = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT interface_name, interface_vlans, interface_network_id, network_name, asset_name, asset_client_id
        FROM asset_interfaces JOIN assets ON asset_id = interface_asset_id
        LEFT JOIN networks ON network_id = interface_network_id AND interface_network_id > 0
        WHERE interface_id = $interface_id"));
    $link = interfaceLinks([$interface_id])[$interface_id] ?? null;
    if (!$here || !$link || !empty($link['asset_archived_at'])) {
        return '';
    }
    $set = [];
    $filled = [];
    if ($here['network_name'] !== null && $link['network_name'] === null) {
        $set[] = 'interface_network_id = ' . intval($here['interface_network_id']);
        $filled[] = ['network', $here['network_name']];
    }
    if (trim((string) $here['interface_vlans']) !== '' && trim((string) $link['interface_vlans']) === '') {
        $set[] = "interface_vlans = '" . escapeSql($here['interface_vlans']) . "'";
        $filled[] = ['VLANs', interfaceVlansLabel($here['interface_vlans'])];
    }
    if (!$set) {
        return '';
    }
    mysqli_query($mysqli, "UPDATE asset_interfaces SET " . implode(', ', $set) . " WHERE interface_id = " . intval($link['interface_id']));
    $what = "$session_name filled in " . $link['interface_name'] . "'s " . implode(' and ', array_map(function ($part) { return $part[0] . ' (' . $part[1] . ')'; }, $filled))
        . ' from ' . $here['asset_name'] . ' ' . $here['interface_name'];
    assetLinkHistory(intval($link['asset_id']), $what);
    logAudit("Asset Interface", "Edit", escapeSql($what) . ' on asset ' . escapeSql($link['asset_name']), intval($here['asset_client_id']), intval($link['asset_id']));
    return $link['asset_name'] . ' ' . $link['interface_name'] . ': ' . implode(', ', array_column($filled, 1));
}

/** VLANs as shown - "VLAN 20", or as written when it starts with a word: "Trunk 10, 20 (native 1)". */
function interfaceVlansLabel($vlans) {
    $vlans = trim((string) $vlans);
    return preg_match('/^\d/', $vlans) ? "VLAN $vlans" : $vlans;
}

/**
 * The VLANs an interface's VLANs text names, as [[from, to], ...] - a trunk's native one with what
 * it carries, and every VLAN for one carrying all - null when it names none, or isn't numbers and
 * ranges (written some other way, of which nothing can be said).
 */
function interfaceVlanRanges($vlans) {
    $vlans = interfaceVlansText($vlans);
    if (preg_match('/^Trunk(?: (all|\d[\d, -]*))?(?: \(native (\d+)\))?$/', $vlans, $match)) {
        if (($match[1] ?? '') === 'all') {
            return [[1, 4094]];
        }
        $numbers = implode(', ', array_filter([$match[1] ?? '', $match[2] ?? '']));
    } elseif (preg_match('/^(?:(?:Native|Access|Tagged|Untagged) )?(\d[\d, -]*)$/', $vlans, $match)) {
        $numbers = $match[1];
    } else {
        return null;
    }
    $ranges = [];
    foreach (explode(',', $numbers) as $part) {
        if (preg_match('/^\s*(\d+)(?:-(\d+))?\s*$/', $part, $range)) {
            $to = isset($range[2]) ? intval($range[2]) : intval($range[1]);
            $ranges[] = [min(intval($range[1]), $to), max(intval($range[1]), $to)];
        }
    }
    return $ranges ?: null;
}

/*
 * A VLANs text in its parts, for the form's pickers - ['trunk' => bool, 'carried' => ['10', '20-29']
 * or ['all'], 'native' => '1' or '', 'access' => the VLAN, or the text as written when it is neither].
 */
function interfaceVlansParts($vlans) {
    $vlans = interfaceVlansText($vlans);
    if (preg_match('/^Trunk(?: (all|\d[\d, -]*))?(?: \(native (\d+)\))?$/', $vlans, $match)) {
        return ['trunk' => true, 'carried' => ($match[1] ?? '') !== '' ? explode(', ', $match[1]) : [], 'native' => $match[2] ?? '', 'access' => ''];
    }
    return ['trunk' => false, 'carried' => [], 'native' => '', 'access' => $vlans];
}

/** The client's networks by VLAN - [vlan => [network names]] - for the VLAN pickers and naming a trunk's VLANs. */
function interfaceVlanNetworks($client_id) {
    global $mysqli;
    $networks = [];
    $sql = mysqli_query($mysqli, "SELECT network_vlan, network_name FROM networks WHERE network_client_id = " . intval($client_id) . "
        AND network_archived_at IS NULL AND network_vlan > 0 ORDER BY network_vlan, network_name");
    while ($row = mysqli_fetch_assoc($sql)) {
        $networks[intval($row['network_vlan'])][] = $row['network_name'];
    }
    return $networks;
}

/*
 * The options of a VLAN picker - the client's networks by their VLAN ($vlan_networks, interfaceVlanNetworks()), All VLANs
 * for what a trunk carries ($all), and what is $picked that no network is, as typed - a range, or a VLAN not documented.
 */
function interfaceVlanOptionsHtml(array $vlan_networks, array $picked, $all = false) {
    $options = $all ? ['all' => ['All VLANs', '']] : [];
    foreach ($vlan_networks as $vlan => $names) {
        $options[(string) $vlan] = [(string) $vlan, implode(', ', $names)];
    }
    foreach ($picked as $value) {
        if ($value !== '' && !isset($options[$value])) {
            $options[$value] = [$value, ''];
        }
    }
    $html = '';
    foreach ($options as $value => [$label, $description]) {
        $html .= '<option value="' . escapeHtml($value) . '"' . (in_array((string) $value, $picked, true) ? ' selected' : '')
            . ($description !== '' ? ' data-description="' . escapeHtml($description) . '"' : '') . '>' . escapeHtml($label) . '</option>';
    }
    return $html;
}

/*
 * The client's ports whose VLANs take in $vlan - a trunk that carries it, an access port on it - other than
 * $skip_ids, the ones set to the network already: what else carries a network's VLAN, for its Devices.
 */
function interfacesCarryingVlan($client_id, $vlan, array $skip_ids = []) {
    global $mysqli;
    $vlan = intval($vlan);
    $carrying = [];
    if ($vlan < 1) {
        return $carrying;
    }
    $sql = mysqli_query($mysqli, "SELECT interface_id, interface_name, interface_description, interface_vlans, asset_id, asset_name, asset_type
        FROM asset_interfaces JOIN assets ON asset_id = interface_asset_id
        WHERE asset_client_id = " . intval($client_id) . " AND interface_vlans <> '' AND interface_archived_at IS NULL AND asset_archived_at IS NULL");
    while ($row = mysqli_fetch_assoc($sql)) {
        if (in_array(intval($row['interface_id']), array_map('intval', $skip_ids), true)) {
            continue;
        }
        foreach (interfaceVlanRanges($row['interface_vlans']) ?? [] as [$from, $to]) {
            if ($vlan >= $from && $vlan <= $to) {
                $carrying[] = $row;
                break;
            }
        }
    }
    usort($carrying, function ($a, $b) {
        return strnatcasecmp($a['asset_name'], $b['asset_name']) ?: strnatcasecmp($a['interface_name'], $b['interface_name']);
    });
    return $carrying;
}

/** A trunk's VLANs by the networks they are - "10 Office · 20 Voice · native 1 Management" - or '' for anything else. */
function interfaceVlansNamed($vlans, array $vlan_networks) {
    $parts = interfaceVlansParts($vlans);
    if (!$parts['trunk'] || $parts['carried'] === ['all']) {
        return '';
    }
    $named = [];
    foreach ($parts['carried'] as $vlan) {
        $named[] = trim($vlan . ' ' . implode(', ', $vlan_networks[intval($vlan)] ?? []));
    }
    if ($parts['native'] !== '') {
        $named[] = trim('native ' . $parts['native'] . ' ' . implode(', ', $vlan_networks[intval($parts['native'])] ?? []));
    }
    return $vlan_networks ? implode(' · ', $named) : '';
}

/**
 * Why the two ends of a cable can't both be right - '' when they can. Where both ends name their
 * VLANs and share none: an access port on 20 facing one on 30, or a trunk that doesn't carry the
 * VLAN the other end is on. Or both are on a network, different ones, and neither is a trunk - a
 * trunk port's network is often its native one, which says nothing of the device's. What only one
 * end says is never a mismatch. $row is this end (interface_network_id, interface_vlans,
 * network_name), $link the other, from interfaceLinks().
 */
function interfaceLinkMismatch(array $row, array $link) {
    $here = interfaceVlanRanges($row['interface_vlans'] ?? '');
    $there = interfaceVlanRanges($link['interface_vlans'] ?? '');
    if ($here && $there) {
        foreach ($here as [$from, $to]) {
            foreach ($there as [$other_from, $other_to]) {
                if ($from <= $other_to && $other_from <= $to) {
                    $here = null;
                    break 2;
                }
            }
        }
        if ($here) {
            return 'Other end: ' . interfaceVlansLabel($link['interface_vlans']) . ' - this end: ' . interfaceVlansLabel($row['interface_vlans']);
        }
    }
    $trunk = stripos((string) ($row['interface_vlans'] ?? ''), 'trunk') !== false || stripos((string) ($link['interface_vlans'] ?? ''), 'trunk') !== false;
    $network = intval($row['interface_network_id'] ?? 0);
    $other_network = intval($link['interface_network_id'] ?? 0);
    if ($network && $other_network && $network !== $other_network && !$trunk) {
        return 'Other end: ' . ($link['network_name'] ?: 'another network') . ' - this end: ' . ($row['network_name'] ?: 'another network');
    }
    return '';
}

/** The interface another can be connected to - the same client's, on a different asset, not archived - or 0. */
function interfaceConnectTarget($other_id, $client_id, $asset_id) {
    global $mysqli;
    $other_id = intval($other_id);
    if (!$other_id) {
        return 0;
    }
    $ok = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM asset_interfaces JOIN assets ON asset_id = interface_asset_id
        WHERE interface_id = $other_id AND asset_client_id = " . intval($client_id) . " AND asset_id <> " . intval($asset_id) . "
        AND interface_archived_at IS NULL AND asset_archived_at IS NULL LIMIT 1"));
    return $ok ? $other_id : 0;
}

/** Make an interface the asset's primary - the one its address shows by on lists. */
function interfaceMakePrimary($interface_id, $asset_id) {
    global $mysqli;
    mysqli_query($mysqli, "UPDATE asset_interfaces SET interface_primary = IF(interface_id = " . intval($interface_id) . ", 1, 0) WHERE interface_asset_id = " . intval($asset_id));
}

/** The interface types set up in Admin > Lists > Categories - [name => [color, icon]]. */
function interfaceTypes() {
    global $mysqli;
    static $types = null;
    if ($types === null) {
        $types = [];
        $sql = mysqli_query($mysqli, "SELECT category_name, category_color, category_icon FROM categories WHERE category_type = 'network_interface' AND category_archived_at IS NULL ORDER BY category_order ASC, category_name ASC");
        while ($row = mysqli_fetch_assoc($sql)) {
            $types[$row['category_name']] = [$row['category_color'], $row['category_icon']];
        }
    }
    return $types;
}

/*
 * VLANs as kept, from what was typed - numbers and ranges tidied, anything else kept as written: "20", or a
 * trunk with the VLANs it carries and its native (untagged) one, said anywhere in it - "Trunk 10, 20-29
 * (native 1)" - or "Trunk all" for one that carries every VLAN.
 */
function interfaceVlansText($text) {
    $text = trim(preg_replace('/\s+/', ' ', (string) $text));
    if ($text === '') {
        return '';
    }
    $text = preg_replace('/(\d)\s*[-–]\s*(\d)/u', '$1-$2', $text);
    if (preg_match('/^trunk\b\s*:?\s*(.*)$/i', $text, $trunk)) {
        $body = $trunk[1];
        $native = '';
        if (preg_match('/\(?\s*native\s*:?\s*(\d+)\s*\)?/i', $body, $said)) {
            $native = (string) intval($said[1]);
            $body = str_replace($said[0], ' ', $body);
        }
        $body = trim($body, " ,;");
        $carried = strcasecmp($body, 'all') === 0 ? 'all' : interfaceVlansList($body);
        if ($carried === null) {
            return mb_substr($text, 0, 200);
        }
        return mb_substr(implode(' ', array_filter(['Trunk', $carried, $native !== '' ? "(native $native)" : ''])), 0, 200);
    }
    if (!preg_match('/^(?:(native|access|tagged|untagged)\s*:?\s*)?([\d\s,\-–]+)$/i', $text, $match)) {
        return mb_substr($text, 0, 200);
    }
    $list = interfaceVlansList($match[2]);
    if ($list === null) {
        return mb_substr($text, 0, 200);
    }
    return mb_substr(trim(($match[1] ? ucfirst(strtolower($match[1])) . ' ' : '') . $list), 0, 200);
}

/** Numbers and ranges tidied - "10, 20-29" - '' for none, null when something else is in it. */
function interfaceVlansList($text) {
    $parts = [];
    foreach (preg_split('/\s*,\s*|\s+/', trim((string) $text)) as $part) {
        $part = str_replace('–', '-', $part);
        if ($part === '' || $part === '-') {
            continue;
        }
        if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $part, $range)) {
            $parts[] = intval($range[1]) . '-' . intval($range[2]);
        } elseif (ctype_digit($part)) {
            $parts[] = (string) intval($part);
        } else {
            return null;
        }
    }
    return implode(', ', $parts);
}

/**
 * The fields of New Interface and Edit Interface, checked, as a SET clause -
 * or '' with $error. $warnings collects what is allowed but worth saying (the
 * address is on another device too). IP mode is 'static' (the address typed),
 * 'dhcp' or 'none'. Both are for flashAlert() - raw text with <strong>.
 */
function interfaceFormSet($post, $asset, $interface_id, &$error = '', &$warnings = []) {
    global $mysqli;
    $client_id = intval($asset['asset_client_id']);
    $asset_id = intval($asset['asset_id']);
    $interface_id = intval($interface_id);
    $warnings = [];

    $name = trim((string) ($post['name'] ?? ''));
    if ($name === '') {
        $error = 'An interface needs a name or port number.';
        return '';
    }
    $name_sql = escapeSql(mb_substr($name, 0, 200));
    if (mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM asset_interfaces WHERE interface_asset_id = $asset_id AND interface_name = '$name_sql' AND interface_id <> $interface_id AND interface_archived_at IS NULL LIMIT 1"))) {
        $error = $asset['asset_name'] . ' already has an interface called <strong>' . $name . '</strong>.';
        return '';
    }

    $network_id = intval(assetClientOwnedId('network', $post['network_id'] ?? 0, $client_id));
    $network = $network_id ? networkRow($network_id) : null;

    $mode = $post['ip_mode'] ?? 'static';
    $ip = trim((string) ($post['ip'] ?? ''));
    if ($mode === 'dhcp' || strtoupper($ip) === 'DHCP') {
        $ip = 'DHCP';
    } elseif ($mode === 'none' || $ip === '') {
        $ip = '';
    } else {
        $ip_normal = normalizeIpAddress($ip);
        if ($ip_normal === false) {
            $error = '<strong>' . $ip . '</strong> is not an IP address.';
            return '';
        }
        $ip = $ip_normal;
        if ($network && networkSubnetInfo($network['network']) && !isIpInSubnet($ip, $network['network'])) {
            $error = '<strong>' . $ip . '</strong> is outside ' . $network['network_name'] . ' (' . $network['network'] . ').';
            return '';
        }
        if ($network_id) {
            $clash = interfaceIpClash($ip, $network_id, $interface_id, $asset_id);
            if ($clash) {
                $warnings[] = $ip . ' is also on <strong>' . $clash . '</strong>';
            }
        }
    }

    $mac = normalizeMacAddress($post['mac'] ?? '');
    if ($mac === false) {
        $error = '<strong>' . trim($post['mac']) . '</strong> is not a MAC address - it is six pairs, like 00:1A:2B:3C:4D:5E.';
        return '';
    }

    $other = [];
    foreach (['nat_ip' => 'The NAT address', 'ipv6' => 'The IPv6 address'] as $field => $label) {
        $value = trim((string) ($post[$field] ?? ''));
        if ($value !== '') {
            $normal = normalizeIpAddress($value);
            if ($normal === false || ($field === 'ipv6' && strpos($normal, ':') === false)) {
                $error = $label . ' <strong>' . $value . '</strong> is not ' . ($field === 'ipv6' ? 'an IPv6 address.' : 'an IP address.');
                return '';
            }
            $value = $normal;
        }
        $other[$field] = $value;
    }

    $type = trim((string) ($post['type'] ?? ''));

    return "interface_name = '$name_sql',
        interface_description = '" . escapeSql(mb_substr(trim((string) ($post['description'] ?? '')), 0, 200)) . "',
        interface_type = '" . escapeSql(mb_substr($type, 0, 50)) . "',
        interface_mac = '" . escapeSql($mac) . "',
        interface_ip = '" . escapeSql($ip) . "',
        interface_nat_ip = '" . escapeSql($other['nat_ip']) . "',
        interface_ipv6 = '" . escapeSql($other['ipv6']) . "',
        interface_vlans = '" . escapeSql(interfaceVlansText($post['vlans'] ?? '')) . "',
        interface_notes = '" . escapeSql(trim((string) ($post['notes'] ?? ''))) . "',
        interface_network_id = $network_id";
}

/** Another device with this address on this network - its name and port, or ''. */
function interfaceIpClash($ip, $network_id, $interface_id = 0, $asset_id = 0) {
    global $mysqli;
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_name, interface_name FROM asset_interfaces
        JOIN assets ON asset_id = interface_asset_id
        WHERE interface_network_id = " . intval($network_id) . " AND interface_ip = '" . escapeSql($ip) . "'
        AND interface_id <> " . intval($interface_id) . " AND asset_id <> " . intval($asset_id) . "
        AND interface_archived_at IS NULL AND asset_archived_at IS NULL LIMIT 1"));
    return $row ? $row['asset_name'] . ' ' . $row['interface_name'] : '';
}

/**
 * The client's networks for an interface's picker - the ones not archived,
 * and the one it is on. Rows with network_id, network_name, network, type.
 */
function interfaceNetworkOptions($client_id, $current_id = 0) {
    global $mysqli;
    $options = [];
    $sql = mysqli_query($mysqli, "SELECT network_id, network_name, network, network_type, network_description, network_vlan, network_gateway, network_dhcp_range, network_archived_at, location_name
        FROM networks LEFT JOIN locations ON location_id = network_location_id AND network_location_id > 0
        WHERE network_client_id = " . intval($client_id) . " AND (network_archived_at IS NULL OR network_id = " . intval($current_id) . ")
        ORDER BY network_name ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $row['network_type'] = networkType($row);
        $options[] = $row;
    }
    return $options;
}

/** A network in a picker - its type icon in its colour, and its subnet, VLAN and site under the name. */
function selectOptionNetwork($row) {
    $style = NETWORK_TYPES[networkType($row)] ?? NETWORK_TYPES['LAN'];
    return selectOptionData([
        'icon' => 'fas ' . $style[0],
        'color' => networkToneColor($style[1]),
        'description' => implode(' · ', array_filter([$row['network'], $row['network_vlan'] ? 'VLAN ' . $row['network_vlan'] : '', $row['location_name'] ?? ''])),
        'keywords' => $row['network_type'] ?? '',
    ]);
}

/** The colour behind a tone's tile, for a picker's icon badge. */
function networkToneColor($tone) {
    return [
        'workstation' => '#3d72bb', 'server' => '#6d5fc4', 'virtual' => '#9a5cc6', 'network' => '#23897a', 'firewall' => '#c04e4e',
        'wireless' => '#1b8fc2', 'phone' => '#b8862f', 'peripheral' => '#5b6f8a', 'other' => '#6c757d',
    ][$tone] ?? '#6c757d';
}

/**
 * What an interface can be connected to: every interface of the client's
 * other assets (not archived), grouped by asset, with its network and VLANs -
 * which the form fills its own empty ones from - and what each is connected
 * to now - picking one that is connected elsewhere moves the cable.
 * [asset_id => ['asset' => row, 'interfaces' => rows with link_name]].
 */
function interfaceConnectionOptions($client_id, $asset_id, $interface_id = 0) {
    global $mysqli;
    $groups = [];
    $sql = mysqli_query($mysqli, "SELECT interface_id, interface_name, interface_description, interface_type, interface_network_id, interface_vlans, network_name,
            asset_id, asset_name, asset_type
        FROM asset_interfaces JOIN assets ON asset_id = interface_asset_id
        LEFT JOIN networks ON network_id = interface_network_id AND interface_network_id > 0
        WHERE asset_client_id = " . intval($client_id) . " AND asset_id <> " . intval($asset_id) . " AND asset_archived_at IS NULL AND interface_archived_at IS NULL
        ORDER BY asset_name ASC, asset_id ASC");
    $ids = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $groups[intval($row['asset_id'])]['asset'] = ['asset_id' => $row['asset_id'], 'asset_name' => $row['asset_name'], 'asset_type' => $row['asset_type']];
        $groups[intval($row['asset_id'])]['interfaces'][] = $row;
        $ids[] = intval($row['interface_id']);
    }
    $links = interfaceLinks($ids);
    foreach ($groups as &$group) {
        foreach ($group['interfaces'] as &$row) {
            $link = $links[intval($row['interface_id'])] ?? null;
            $row['link_name'] = $link && intval($link['interface_id']) !== intval($interface_id) ? $link['asset_name'] . ' ' . $link['interface_name'] : '';
        }
        unset($row);
        usort($group['interfaces'], function ($a, $b) {
            return strnatcasecmp($a['interface_name'], $b['interface_name']);
        });
    }
    unset($group);
    return $groups;
}

/** An asset wherever an interface's other end is shown: its tile and name, opening its quick look. */
function interfaceAssetRef($asset_id, $asset_name, $asset_type, $archived = false) {
    return '<span class="itflow-contact-ref"><span class="itflow-asset-icon itflow-asset-icon-xs itflow-asset-tone-' . assetTypeTone($asset_type) . '" aria-hidden="true"><i class="fas fa-fw fa-' . getAssetIcon($asset_type) . '"></i></span>'
        . '<a class="ajax-modal text-truncate' . ($archived ? ' text-decoration-line-through text-body-secondary' : '') . '" href="#" data-modal-size="lg" data-modal-url="modals/asset/asset.php?id=' . intval($asset_id) . '">' . escapeHtml(html_entity_decode((string) $asset_name, ENT_QUOTES, 'UTF-8')) . '</a></span>';
}

/** An interface's address as shown: the address in monospace, a DHCP badge, or a dash. */
function interfaceIpHtml($ip) {
    $ip = trim((string) $ip);
    if ($ip === '') {
        return '<span class="text-body-secondary">-</span>';
    }
    if (strtoupper($ip) === 'DHCP') {
        return '<span class="badge rounded-pill bg-info-subtle text-info-emphasis fw-normal">DHCP</span>';
    }
    return '<span class="font-monospace">' . escapeHtml($ip) . '</span>';
}

/** Sort interfaces as their ports are numbered - Gi1/0/2 before Gi1/0/10, the primary first. Keys are kept. */
function interfaceSort(array &$rows) {
    uasort($rows, function ($a, $b) {
        return intval($b['interface_primary'] ?? 0) <=> intval($a['interface_primary'] ?? 0) ?: strnatcasecmp($a['interface_name'], $b['interface_name']);
    });
}

/**
 * Where a run of new ports on an asset carries on from - [prefix, start, pad]:
 * the numbered run it has most of (Gi1/0/1-24, not mgmt0), with its
 * zero-padding, from the number after its last; or, with none, the prefix
 * its type starts from. $sfp looks only at its SFP cages (INTERFACE_SFP_TYPES)
 * and starts "SFP 1"; otherwise only at the rest.
 */
function interfaceSeriesNext($asset_id, $asset_type, $sfp = false) {
    global $mysqli;
    $names = [];
    $sql = mysqli_query($mysqli, "SELECT interface_name, interface_type FROM asset_interfaces WHERE interface_asset_id = " . intval($asset_id) . " AND interface_archived_at IS NULL");
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        if (interfacePortKind($row['interface_type'], $row['interface_name']) === ($sfp ? 'sfp' : 'copper')) {
            $names[] = $row['interface_name'];
        }
    }
    $runs = [];
    foreach ($names as $name) {
        if (preg_match('/^(.*?)(\d+)$/', $name, $match)) {
            $runs[$match[1]][] = $match[2];
        }
    }
    if (!$runs) {
        if ($sfp) {
            return ['SFP ', 1, 0];
        }
        // A switch's Gi1/0/1 on; the rest with a port map (a firewall, one of your types with ports) Port 1 on
        $prefix = $asset_type === 'Switch' ? 'Gi1/0/' : (assetTypeHasPortMap($asset_type) ? 'Port ' : 'eth');
        return [$prefix, $prefix === 'eth' ? 0 : 1, 0];
    }
    uasort($runs, function ($a, $b) {
        return count($b) <=> count($a);
    });
    $prefix = (string) array_key_first($runs);
    $pad = 0;
    foreach ($runs[$prefix] as $number) {
        if (strlen($number) > 1 && $number[0] === '0') {
            $pad = strlen($number);
        }
    }
    return [$prefix, max(array_map('intval', $runs[$prefix])) + 1, $pad];
}

/** Is this interface type an SFP cage (INTERFACE_SFP_TYPES)? */
function interfaceIsSfp($interface_type) {
    foreach (INTERFACE_SFP_TYPES as $sfp) {
        if (strcasecmp($sfp, trim((string) $interface_type)) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * What kind of port an interface is, by its type and name - 'sfp'
 * (INTERFACE_SFP_TYPES), 'copper', or '' when it isn't one of the ports a
 * count counts: a radio, VLAN or the like (INTERFACE_NOT_PORT_PATTERN), or a
 * management port (INTERFACE_MANAGEMENT_PATTERN).
 */
function interfacePortKind($interface_type, $interface_name = '') {
    if (preg_match(INTERFACE_MANAGEMENT_PATTERN, trim((string) $interface_name))) {
        return '';
    }
    if (interfaceIsSfp($interface_type)) {
        return 'sfp';
    }
    return preg_match(INTERFACE_NOT_PORT_PATTERN, (string) $interface_type) ? '' : 'copper';
}

/**
 * An asset with $copper ports and $sfp SFP cages has that many interfaces -
 * the ones missing are made, carrying on its numbering (interfaceSeriesNext()),
 * as Ethernet and SFP where Admin > Lists > Categories has them. Never fewer: a port
 * too many is left for someone to take off. How many were made, by kind.
 */
function interfacePortsEnsure($asset_id, $asset_type, $copper, $sfp) {
    global $mysqli;
    $asset_id = intval($asset_id);
    $made = ['copper' => 0, 'sfp' => 0];
    $have = ['copper' => 0, 'sfp' => 0];
    $existing = [];
    // Archived ones keep their names (no second "05"), and only ports count - not a radio or a VLAN
    $sql = mysqli_query($mysqli, "SELECT interface_name, interface_type, interface_archived_at FROM asset_interfaces WHERE interface_asset_id = $asset_id");
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $existing[mb_strtolower($row['interface_name'])] = true;
        $kind = interfacePortKind($row['interface_type'], $row['interface_name']);
        if ($kind !== '' && $row['interface_archived_at'] === null) {
            $have[$kind]++;
        }
    }
    $types = interfaceTypes();
    foreach (['copper' => intval($copper), 'sfp' => intval($sfp)] as $kind => $want) {
        $missing = min(128, $want) - $have[$kind];
        if ($missing < 1) {
            continue;
        }
        [$prefix, $start, $pad] = interfaceSeriesNext($asset_id, $asset_type, $kind === 'sfp');
        $type = $kind === 'sfp' ? (isset($types['SFP']) ? 'SFP' : (isset($types['SFP+']) ? 'SFP+' : 'SFP')) : (isset($types['Ethernet']) ? 'Ethernet' : '');
        $number = $start;
        while ($made[$kind] < $missing && $number < $start + 1000) {
            $name = $prefix . str_pad((string) $number, $pad, '0', STR_PAD_LEFT);
            $number++;
            if (isset($existing[mb_strtolower($name)])) {
                continue;
            }
            $existing[mb_strtolower($name)] = true;
            mysqli_query($mysqli, "INSERT INTO asset_interfaces SET interface_name = '" . escapeSql(mb_substr($name, 0, 200)) . "', interface_type = " . ($type === '' ? 'NULL' : "'" . escapeSql($type) . "'") . ", interface_asset_id = $asset_id");
            $made[$kind]++;
        }
        // The primary, counted as a port, is one too - when it has no type of its own yet
        if ($kind === 'copper' && $made['copper'] && $type !== '') {
            mysqli_query($mysqli, "UPDATE asset_interfaces SET interface_type = '" . escapeSql($type) . "' WHERE interface_asset_id = $asset_id AND interface_primary = 1 AND IFNULL(interface_type, '') = ''");
        }
    }
    return $made;
}

/** The interface names a "New interfaces" run makes: prefix, then each number from start, padded. */
function interfaceSeriesNames($prefix, $start, $count, $pad) {
    $names = [];
    $start = max(0, intval($start));
    $count = max(0, min(128, intval($count)));
    $pad = max(0, min(4, intval($pad)));
    for ($number = $start; $number < $start + $count; $number++) {
        $names[] = $prefix . str_pad((string) $number, $pad, '0', STR_PAD_LEFT);
    }
    return $names;
}
