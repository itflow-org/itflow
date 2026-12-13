<?php

/*
 * ITFlow - a ticket's attachments: saved to the client's Files, and shown as pictures
 *
 * Save to Files copies an attachment into the client's Files (uploads/clients/<client id>/), in
 * a folder, linked to the ticket's contact or assets when asked. The ticket keeps its own copy,
 * so deleting either leaves the other. The file remembers the ticket and attachment it came from
 * (files.file_ticket_id, files.file_ticket_attachment_id) - the ticket shows it's in Files, and
 * the file's quick look says where it came from: the attachment's ticket now, as a merge or split
 * takes it along, or the ticket it was on when it was saved. Before the 4.5.5 update the copy is made all
 * the same, just without that.
 *
 * Image attachments - PNG, JPEG, GIF and WebP, the kinds the download page shows in the browser -
 * open in the ticket page's previewer (agent/includes/ticket_attachment_preview.php).
 */

/** Has the 4.5.5 update made files.file_ticket_id and file_ticket_attachment_id? */
function ticketAttachmentFilesReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.5.5', '>=');
    }
    return $ready;
}

/** Is it a picture the previewer shows - by its name's extension? The download page checks what it really is. */
function ticketAttachmentIsImage($name) {
    return in_array(strtolower(pathinfo((string) $name, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'gif', 'webp'], true);
}

/** Why an attachment can't go in Files - '' when it can. */
function ticketAttachmentSaveRefusal($name, $client_id) {
    if (!intval($client_id)) {
        return 'Files belong to a client, and this ticket has none.';
    }
    $extension = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
    if ($extension === '') {
        return "Files don't take a file with no extension.";
    }
    if (!in_array($extension, fileUploadExtensions(), true)) {
        return "Files don't take ." . $extension . ' files.';
    }
    return '';
}

/** Where an attachment is kept - its full path, or false when it isn't there or would be outside uploads. */
function ticketAttachmentPath($ticket_id, $reference_name) {
    $uploads = realpath(dirname(__DIR__) . '/uploads');
    $path = realpath(dirname(__DIR__) . '/uploads/tickets/' . intval($ticket_id) . '/' . basename((string) $reference_name));
    if ($uploads === false || $path === false || strpos($path, $uploads . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
        return false;
    }
    return $path;
}

/**
 * Which of these attachments are in the client's Files already - [attachment id => file row], the
 * newest copy of each, archived ones left out. By the attachment, which goes with a merged or split
 * ticket's; only $client_id's Files, as a ticket moved to another client leaves its copies behind.
 */
function ticketAttachmentSavedFiles(array $attachment_ids, $client_id) {
    global $mysqli;
    $attachment_ids = array_values(array_unique(array_filter(array_map('intval', $attachment_ids))));
    $client_id = intval($client_id);
    if (!$attachment_ids || !$client_id || !ticketAttachmentFilesReady()) {
        return [];
    }
    $saved = [];
    $sql = mysqli_query($mysqli, "SELECT file_id, file_name, file_folder_id, file_client_id, file_ticket_attachment_id FROM files
        WHERE file_ticket_attachment_id IN (" . implode(',', $attachment_ids) . ") AND file_client_id = $client_id AND file_archived_at IS NULL ORDER BY file_id DESC");
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $saved[intval($row['file_ticket_attachment_id'])] = $saved[intval($row['file_ticket_attachment_id'])] ?? $row;
    }
    return $saved;
}

/** Where a saved file is - its client's Files, at its folder, with its quick look open. */
function ticketAttachmentFileUrl(array $file) {
    return 'files.php?client_id=' . intval($file['file_client_id']) . '&folder_id=' . intval($file['file_folder_id']) . '&open=' . intval($file['file_id']);
}

/** What Save to Files can link a copy to - the ticket's contact and its assets: ['contact' => [id, name] or null, 'assets' => [[id, name], ...]]. */
function ticketAttachmentLinkOptions(array $ticket) {
    global $mysqli;
    $client_id = intval($ticket['ticket_client_id']);
    $out = ['contact' => null, 'assets' => []];
    $contact_id = assetClientOwnedId('contact', $ticket['ticket_contact_id'] ?? 0, $client_id);
    if ($contact_id) {
        $out['contact'] = [$contact_id, (string) getFieldById('contacts', $contact_id, 'contact_name')];
    }
    $ticket_id = intval($ticket['ticket_id']);
    $asset_id = intval($ticket['ticket_asset_id'] ?? 0);
    $sql = mysqli_query($mysqli, "SELECT asset_id, asset_name FROM assets
        WHERE asset_client_id = $client_id AND asset_archived_at IS NULL
        AND (asset_id = $asset_id OR asset_id IN (SELECT asset_id FROM ticket_assets WHERE ticket_id = $ticket_id))
        ORDER BY asset_id = $asset_id DESC, asset_name ASC");
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $out['assets'][] = [intval($row['asset_id']), (string) $row['asset_name']];
    }
    return $out;
}

/**
 * Copies an attachment ($attachment: its ticket_attachments row) of $ticket (ticketRow()) into the
 * client's Files. $opts: name (blank keeps the attachment's - its extension is added back when
 * left off), folder_id, description, contact_id and asset_ids (only the ticket's own). Returns the
 * new file's ID, or 0 with $error saying why.
 */
function ticketAttachmentSaveToFiles(array $attachment, array $ticket, array $opts, &$error = '') {
    global $mysqli, $session_user_id, $session_name;

    $client_id = intval($ticket['ticket_client_id']);
    $ticket_id = intval($ticket['ticket_id']);
    $attachment_id = intval($attachment['ticket_attachment_id']);
    $original = (string) $attachment['ticket_attachment_name'];

    $error = ticketAttachmentSaveRefusal($original, $client_id);
    if ($error !== '') {
        return 0;
    }
    $source = ticketAttachmentPath($ticket_id, $attachment['ticket_attachment_reference_name']);
    if ($source === false) {
        $error = "The attachment's file isn't there any more.";
        return 0;
    }
    $size = filesize($source);
    if ($size <= 0 || $size > 500 * 1024 * 1024) {
        $error = $size <= 0 ? 'The attachment is empty.' : 'Files take up to 500 MB, and this is ' . formatBytes($size) . '.';
        return 0;
    }

    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $name = trim(str_replace(['/', '\\', "\r", "\n", "\0"], ' ', (string) ($opts['name'] ?? '')));
    if ($name === '') {
        $name = basename($original);
    } elseif (pathinfo($name, PATHINFO_EXTENSION) === '') {
        $name .= ".$extension";
    }
    $name = mb_substr($name, 0, 200);

    $client_dir = dirname(__DIR__) . "/uploads/clients/$client_id";
    if (!is_dir($client_dir) && !mkdir($client_dir, 0755, true) && !is_dir($client_dir)) {
        $error = "The client's Files folder couldn't be made.";
        return 0;
    }
    $reference_name = randomString(32) . '.' . $extension;
    if (!copy($source, "$client_dir/$reference_name")) {
        $error = "The attachment couldn't be copied into the client's Files.";
        return 0;
    }

    $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $source) : '';
    $folder_id = folderOwnedId($opts['folder_id'] ?? 0, $client_id);
    $name_sql = escapeSql($name);
    $description_sql = escapeSql(mb_substr(trim((string) ($opts['description'] ?? '')), 0, 250));
    $mime_sql = escapeSql(mb_substr($mime, 0, 100));
    $extension_sql = escapeSql(mb_substr($extension, 0, 10));
    $from_sql = ticketAttachmentFilesReady() ? ", file_ticket_id = $ticket_id, file_ticket_attachment_id = $attachment_id" : '';
    $user_id = intval($session_user_id);

    mysqli_query($mysqli, "INSERT INTO files SET file_reference_name = '$reference_name', file_name = '$name_sql', file_description = '$description_sql',
        file_ext = '$extension_sql', file_mime_type = '$mime_sql', file_size = " . intval($size) . ", file_created_by = $user_id,
        file_folder_id = $folder_id, file_client_id = $client_id$from_sql");
    $file_id = intval(mysqli_insert_id($mysqli));
    if (!$file_id) {
        @unlink("$client_dir/$reference_name");
        $error = "The file couldn't be added to the client's Files.";
        return 0;
    }

    // Linked to the ticket's own contact and assets only
    $links = ticketAttachmentLinkOptions($ticket);
    if ($links['contact'] && intval($opts['contact_id'] ?? 0) === $links['contact'][0]) {
        mysqli_query($mysqli, "INSERT IGNORE INTO contact_files SET contact_id = {$links['contact'][0]}, file_id = $file_id");
    }
    $asset_ids = array_map('intval', (array) ($opts['asset_ids'] ?? []));
    foreach ($links['assets'] as [$asset_id]) {
        if (in_array($asset_id, $asset_ids, true)) {
            mysqli_query($mysqli, "INSERT IGNORE INTO asset_files SET asset_id = $asset_id, file_id = $file_id");
        }
    }

    $reference = escapeSql(ticketReference($ticket));
    $original_sql = escapeSql($original);
    $folder_sql = escapeSql(folderDisplayName($folder_id));
    logAudit('File', 'Upload', "$session_name saved ticket attachment $original_sql from ticket $reference to Files as $name_sql", $client_id, $file_id);
    logTicketHistory($ticket_id, "$session_name saved $original_sql to the client's Files, in $folder_sql");

    return $file_id;
}

/**
 * One of a ticket's attachments as the ticket page lists it - a picture's thumbnail opens the
 * previewer, anything else its file type's tile - with View or Read, Download, Save to Files (or
 * In Files, once it's there) and Delete. $ctx: saved (ticketAttachmentSavedFiles()), client_id,
 * can_save, can_delete. $attachment has ticket_attachment_id, _name, _reference_name, _created_at
 * and _ticket_id.
 */
function ticketAttachmentRowHtml(array $attachment, array $ctx) {
    $id = intval($attachment['ticket_attachment_id']);
    $raw_name = (string) $attachment['ticket_attachment_name'];
    $name = escapeHtml($raw_name);
    $extension = strtolower(pathinfo($raw_name, PATHINFO_EXTENSION));
    $image = ticketAttachmentIsImage($raw_name);
    $saved = $ctx['saved'][$id] ?? null;
    $can_save = !empty($ctx['can_save']) && ticketAttachmentSaveRefusal($raw_name, $ctx['client_id'] ?? 0) === '';

    $path = ticketAttachmentPath($attachment['ticket_attachment_ticket_id'] ?? 0, $attachment['ticket_attachment_reference_name'] ?? '');
    $meta = array_filter([
        $path !== false ? formatBytes(filesize($path)) : '',
        !empty($attachment['ticket_attachment_created_at']) ? date('M j, Y g:i A', strtotime($attachment['ticket_attachment_created_at'])) : '',
    ]);

    $save_url = $can_save ? "modals/ticket/ticket_attachment_save.php?id=$id" : '';
    $saved_url = $saved ? 'modals/file/file.php?id=' . intval($saved['file_id']) : '';
    $data = ' data-ticket-attachment="' . $id . '"';
    if ($image) {
        $data .= ' data-preview-name="' . $name . '" data-preview-meta="' . escapeHtml(implode(' · ', $meta)) . '"'
            . ($save_url ? ' data-preview-save="' . $save_url . '"' : '')
            . ($saved ? ' data-preview-saved="' . $saved_url . '" data-preview-saved-name="' . escapeHtml($saved['file_name']) . '"' : '');
    }

    $html = '<div class="mt-1 d-flex align-items-center flex-wrap column-gap-2 itflow-ticket-attachment"' . $data . '>';
    if ($image) {
        $html .= '<a href="ticket_attachment.php?attachment_id=' . $id . '&amp;action=view" data-attachment-preview="' . $id . '" title="Preview">'
            . '<img class="itflow-attachment-thumb" src="ticket_attachment.php?attachment_id=' . $id . '&amp;thumb=1" alt="" loading="lazy"></a>'
            . '<a href="ticket_attachment.php?attachment_id=' . $id . '&amp;action=view" class="text-break text-reset" data-attachment-preview="' . $id . '">' . $name . '</a>';
    } else {
        $html .= '<span class="align-middle">' . fileTypeTile($extension, 'xs') . '</span><span class="text-break">' . $name . '</span>';
    }
    $html .= '<span class="small text-nowrap">';
    if ($extension === 'eml') {
        $html .= '<a class="ajax-modal" href="#" data-modal-url="modals/ticket/ticket_email_source.php?attachment_id=' . $id . '" data-modal-size="lg">Read</a>';
    } elseif ($image) {
        $html .= '<a href="ticket_attachment.php?attachment_id=' . $id . '&amp;action=view" data-attachment-preview="' . $id . '">View</a>';
    } else {
        $html .= '<a target="_blank" rel="noopener" href="ticket_attachment.php?attachment_id=' . $id . '&amp;action=view">View</a>';
    }
    $html .= '<a class="ms-2" href="ticket_attachment.php?attachment_id=' . $id . '">Download</a>';
    if ($saved) {
        $html .= '<a class="ms-2 ajax-modal text-success" href="#" data-modal-size="lg" data-modal-url="' . $saved_url . '" data-attachment-saved title="In Files as ' . escapeHtml($saved['file_name']) . '"><i class="fas fa-check me-1"></i>In Files</a>';
    } elseif ($save_url) {
        $html .= '<a class="ms-2 ajax-modal" href="#" data-modal-url="' . $save_url . '" data-attachment-save>Save to Files</a>';
    }
    if (!empty($ctx['can_delete'])) {
        $html .= '<a class="confirm-link ms-2 text-danger" data-confirm-title="Delete this attachment?" href="post.php?delete_ticket_attachment=' . $id . '&amp;csrf_token=' . escapeHtml($_SESSION['csrf_token'] ?? '') . '">Delete</a>';
    }
    return $html . '</span></div>';
}
