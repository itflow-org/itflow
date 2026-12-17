<?php

/*
 * ITFlow - pictures in a ticket's text
 *
 * A picture pasted or dropped into a ticket or a reply - by an agent, in the client portal or
 * through the API - or inline in a client's email, is kept as one of the ticket's files
 * (ticket_attachments, uploads/tickets/<ticket id>/) marked inline, and the text points at it:
 *
 *   <img src="/agent/ticket_attachment.php?attachment_id=123&amp;action=view">
 *
 * Kept inside the text as data, a few screenshots made a reply megabytes long, and every page
 * that read the ticket - the tickets list too - slowed with it. An inline picture shows where it
 * was put, and is left out of the ticket's list of files (ticketAttachmentsListedSql()).
 *
 * A picture an agent puts in from another site - a GIF copied from a web page comes as that site's
 * address, not the picture - is fetched as they save and kept the same way (ticketPicturesFromSites()).
 *
 * The text keeps the agent's address for a picture, which the agent's pages show as it is. The
 * client portal and the guest page put their own in its place (ticketPicturesHtml()), and an
 * email carries the picture itself (ticketPicturesAsData(), emailInlineImages()). Pictures kept
 * as data from before - or by something that doesn't make them files, a recurring ticket's or a
 * template's - move to files a batch a minute (ticketPicturesSweep(), cron/ticket_pictures.php).
 *
 * All of it once the 4.2.4 update has made ticket_attachments.ticket_attachment_inline - before
 * that, pictures stay as data, as they were.
 */

/* The kinds of picture kept as files - any other (an SVG, say) stays as it was */
const TICKET_PICTURE_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

/* Has the 4.2.4 update made ticket_attachments.ticket_attachment_inline? */
function ticketPicturesReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.2.4', '>=');
    }
    return $ready;
}

/* For a query of the files a ticket lists - not its inline pictures */
function ticketAttachmentsListedSql() {
    return ticketPicturesReady() ? ' AND ticket_attachment_inline = 0' : '';
}

/* Is this attachment row (with ticket_attachment_inline, when there is one) a picture in a ticket's text? */
function ticketAttachmentIsPicture(array $row) {
    return ticketPicturesReady() && intval($row['ticket_attachment_inline'] ?? 0) === 1;
}

/* How many pictures this run couldn't keep as files - left as data - with $add counted on (the Ticket Pictures cron job says so) */
function ticketPicturesFailed($add = 0) {
    static $failed = 0;
    $failed += intval($add);
    return $failed;
}

/* A picture's address in a ticket's text, as it goes in the HTML */
function ticketPictureUrl($attachment_id) {
    return '/agent/ticket_attachment.php?attachment_id=' . intval($attachment_id) . '&amp;action=view';
}

/* A picture's address, matched - relative, or with this ITFlow's address in front, never another site's - id in [1] */
function ticketPicturePattern() {
    global $config_base_url;
    $site = !empty($config_base_url) ? '|https?://' . preg_quote((string) $config_base_url, '#') : '';
    return '#(?:(?<=["\'\s=])' . $site . ')/agent/ticket_attachment\.php\?attachment_id=(\d+)(?:&(?:amp;)?(?:action|thumb)=[a-z0-9]*)*#i';
}

/* The attachment ids of the pictures a text points at */
function ticketPictureIds($html) {
    $html = (string) $html;
    if (stripos($html, 'ticket_attachment.php') === false || !preg_match_all(ticketPicturePattern(), $html, $m)) {
        return [];
    }
    return array_values(array_unique(array_map('intval', $m[1])));
}

/*
 * A picture's bytes made one of the ticket's files, marked inline - against $reply_id, or the
 * ticket itself when null. Its attachment id, or 0 for one that isn't a picture of a kind kept
 * (TICKET_PICTURE_TYPES) or couldn't be saved - the folder not writable by the user PHP runs as, say.
 */
function ticketPictureKeep($data, $ticket_id, $reply_id = null) {
    global $mysqli;
    $ticket_id = intval($ticket_id);
    $info = is_string($data) && $data !== '' ? @getimagesizefromstring($data) : false;
    $ext = $info ? (TICKET_PICTURE_TYPES[$info[2]] ?? '') : '';
    if ($ext === '' || !$ticket_id) {
        return 0;
    }
    $dir = dirname(__DIR__) . "/uploads/tickets/$ticket_id/";
    $reply_sql = $reply_id ? intval($reply_id) : 'NULL';
    $reference = randomString(32) . ".$ext";
    if ((!is_dir($dir) && !@mkdir($dir, 0775, true)) || @file_put_contents($dir . $reference, $data) === false) {
        ticketPicturesFailed(1);
        return 0;
    }
    $name = 'picture-' . substr(hash('sha256', $data), 0, 8) . ".$ext";
    try {
        $attachment_id = mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = '$name', ticket_attachment_reference_name = '$reference',
            ticket_attachment_inline = 1, ticket_attachment_reply_id = $reply_sql, ticket_attachment_ticket_id = $ticket_id") ? intval(mysqli_insert_id($mysqli)) : 0;
    } catch (mysqli_sql_exception $e) {
        $attachment_id = 0;
    }
    if (!$attachment_id) {
        @unlink($dir . $reference);
        ticketPicturesFailed(1);
    }
    return $attachment_id;
}

/*
 * The pictures in $html kept as data made the ticket's files (ticketPictureKeep()), each <img>
 * pointing at its file instead. A tag at a time, as a scan through a large picture's data runs
 * out of PCRE's backtracking (emailInlineImages()); one that can't be kept stays as it was.
 * [html, how many].
 */
function ticketPicturesFromData($html, $ticket_id, $reply_id = null) {
    $html = (string) $html;
    $ticket_id = intval($ticket_id);
    if (!$ticket_id || stripos($html, 'data:image/') === false) {
        return [$html, 0];
    }
    $saved = 0;
    $out = preg_replace_callback('/<img\b[^>]*>/i', function ($tag) use ($ticket_id, $reply_id, &$saved) {
        if (!preg_match('/\ssrc\s*=\s*(["\'])data:image\/[a-z0-9+.-]+;base64,([A-Za-z0-9+\/=\s]+)\1/i', $tag[0], $m)) {
            return $tag[0];
        }
        $data = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
        $attachment_id = $data !== false ? ticketPictureKeep($data, $ticket_id, $reply_id) : 0;
        if (!$attachment_id) {
            return $tag[0];
        }
        $saved++;
        return str_replace($m[0], ' src=' . $m[1] . ticketPictureUrl($attachment_id) . $m[1], $tag[0]);
    }, $html);
    return $out === null ? [$html, 0] : [$out, $saved];
}

/*
 * The pictures in $html an agent put there from other sites - a GIF copied from a web page comes as the site's
 * address, not the picture - fetched and made the ticket's files (ticketPictureKeep()), so they show on the ticket
 * and go inside its emails as a pasted one does, rather than held back as a stranger's would be. Public sites only,
 * with the size cap and checks of quoteImageFetch() (functions/quote_images.php), all of them within 20 seconds, and
 * a picture used twice fetched once. One that can't be had - gone, too big, not a picture of a kind kept - stays as
 * it was. Never a client's or an email's text: holding their pictures back is so that nobody fetches them.
 * [html, how many].
 */
function ticketPicturesFromSites($html, $ticket_id, $reply_id = null) {
    $html = (string) $html;
    $ticket_id = intval($ticket_id);
    if (!$ticket_id || stripos($html, '<img') === false) {
        return [$html, 0];
    }
    $deadline = microtime(true) + 20;
    $kept = [];
    $saved = 0;
    $out = preg_replace_callback('/<img\b[^>]*>/i', function ($tag) use ($ticket_id, $reply_id, $deadline, &$kept, &$saved) {
        if (!preg_match('/\ssrc\s*=\s*(["\'])([^"\']*)\1/i', $tag[0], $m) || !ticketRemoteImageUrl($m[2])) {
            return $tag[0];
        }
        $url = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        }
        if (!isset($kept[$url])) {
            $kept[$url] = 0;
            try {
                [$data] = quoteImageFetch($url, $deadline);
                $kept[$url] = ticketPictureKeep($data, $ticket_id, $reply_id);
                $saved += $kept[$url] ? 1 : 0;
            } catch (Throwable $e) {
                // Left pointing at the site - held back on the ticket, as before
            }
        }
        if (!$kept[$url]) {
            return $tag[0];
        }
        // The site's other sizes of it go too - a browser would load those in its place
        $own = str_replace($m[0], ' src=' . $m[1] . ticketPictureUrl($kept[$url]) . $m[1], $tag[0]);
        return preg_replace('/\s(?:srcset|sizes)\s*=\s*(["\'])[^"\']*\1/i', '', $own) ?? $own;
    }, $html);
    return $out === null ? [$html, 0] : [$out, $saved];
}

/*
 * Each picture's <img> given alt text - one without any, or with the address that HTMLPurifier
 * puts in when there is none (copied from a page that showed it), says Picture. That is what an
 * email shows while its pictures are off.
 */
function ticketPicturesAlt($html) {
    $html = (string) $html;
    if (stripos($html, 'ticket_attachment.php') === false) {
        return $html;
    }
    $out = preg_replace_callback('/<img\b[^>]*>/i', function ($tag) {
        if (stripos($tag[0], 'ticket_attachment.php') === false) {
            return $tag[0];
        }
        if (preg_match('/\salt\s*=\s*(["\'])[^"\']*ticket_attachment\.php[^"\']*\1/i', $tag[0], $m)) {
            return str_replace($m[0], ' alt="Picture"', $tag[0]);
        }
        return preg_match('/\salt\s*=/i', $tag[0]) ? $tag[0] : preg_replace('/^<img\b/i', '<img alt="Picture"', $tag[0]);
    }, $html);
    return $out ?? $html;
}

/*
 * The pictures $html points at that belong to another text - another of the ticket's replies,
 * or another ticket - copied to this one ($reply_id, or the ticket itself when null), so the
 * picture shows wherever this text does: an internal note's picture in a reply the client reads,
 * say, or a merged ticket's in the ticket it went into. Another client's only with $mode 'any'
 * (a merge), else ('client') the same client's only. [html, how many].
 */
function ticketPicturesAdopt($html, $ticket_id, $reply_id, $mode) {
    global $mysqli;
    $ids = ticketPictureIds($html);
    $ticket_id = intval($ticket_id);
    $reply_id = intval($reply_id);
    if (!$ids || !$ticket_id) {
        return [(string) $html, 0];
    }
    $client_id = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT ticket_client_id FROM tickets WHERE ticket_id = $ticket_id"))[0] ?? 0);
    $sql = mysqli_query($mysqli, "SELECT ticket_attachment_id, ticket_attachment_name, ticket_attachment_reference_name, ticket_attachment_ticket_id, ticket_attachment_reply_id, ticket_client_id
        FROM ticket_attachments JOIN tickets ON ticket_id = ticket_attachment_ticket_id
        WHERE ticket_attachment_id IN (" . implode(',', $ids) . ") AND ticket_attachment_inline = 1");
    $dir = dirname(__DIR__) . "/uploads/tickets/$ticket_id/";
    $reply_sql = $reply_id ? $reply_id : 'NULL';
    $copied = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $from_ticket = intval($row['ticket_attachment_ticket_id']);
        if ($from_ticket === $ticket_id && intval($row['ticket_attachment_reply_id']) === $reply_id) {
            continue;
        }
        if ($mode !== 'any' && intval($row['ticket_client_id']) !== $client_id) {
            continue;
        }
        $from_dir = realpath(dirname(__DIR__) . "/uploads/tickets/$from_ticket");
        $from = $from_dir ? realpath($from_dir . '/' . basename((string) $row['ticket_attachment_reference_name'])) : false;
        if (!$from || strpos($from, $from_dir . DIRECTORY_SEPARATOR) !== 0 || !is_file($from) || (!is_dir($dir) && !@mkdir($dir, 0775, true))) {
            continue;
        }
        $reference = randomString(32) . '.' . strtolower(pathinfo($from, PATHINFO_EXTENSION));
        if (!@copy($from, $dir . $reference)) {
            continue;
        }
        mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = '" . escapeSql($row['ticket_attachment_name']) . "', ticket_attachment_reference_name = '$reference',
            ticket_attachment_inline = 1, ticket_attachment_reply_id = $reply_sql, ticket_attachment_ticket_id = $ticket_id");
        $copied[intval($row['ticket_attachment_id'])] = mysqli_insert_id($mysqli);
    }
    if (!$copied) {
        return [(string) $html, 0];
    }
    $out = preg_replace_callback(ticketPicturePattern(), function ($m) use ($copied) {
        return isset($copied[intval($m[1])]) ? ticketPictureUrl($copied[intval($m[1])]) : $m[0];
    }, (string) $html);
    return $out === null ? [(string) $html, 0] : [$out, count($copied)];
}

/* This text's pictures - $reply_id's, or the ticket's own when null - that $html no longer shows, deleted, files and all */
function ticketPicturesPrune($ticket_id, $reply_id, $html) {
    global $mysqli;
    $ticket_id = intval($ticket_id);
    $keep = array_flip(ticketPictureIds($html));
    $sql = mysqli_query($mysqli, "SELECT ticket_attachment_id, ticket_attachment_reference_name FROM ticket_attachments
        WHERE ticket_attachment_ticket_id = $ticket_id AND ticket_attachment_reply_id " . ($reply_id ? '= ' . intval($reply_id) : 'IS NULL') . " AND ticket_attachment_inline = 1");
    $dir = realpath(dirname(__DIR__) . "/uploads/tickets/$ticket_id");
    $removed = 0;
    while ($row = mysqli_fetch_assoc($sql)) {
        $attachment_id = intval($row['ticket_attachment_id']);
        if (isset($keep[$attachment_id])) {
            continue;
        }
        $file = $dir ? realpath($dir . '/' . basename((string) $row['ticket_attachment_reference_name'])) : false;
        if ($file && strpos($file, $dir . DIRECTORY_SEPARATOR) === 0 && is_file($file)) {
            @unlink($file);
        }
        mysqli_query($mysqli, "DELETE FROM ticket_attachments WHERE ticket_attachment_id = $attachment_id");
        $removed++;
    }
    return $removed;
}

/*
 * One ticket's details ($kind 'ticket') or one reply ('reply') put right where it is kept: its
 * pictures kept as data made files; with $opts['fetch'] those an agent put there from other sites
 * fetched and made files too (ticketPicturesFromSites()) - for what an agent writes, never a
 * client's or an email's text, or a merge's; with $opts['adopt'] ('client' or 'any', ticketPicturesAdopt())
 * pictures of other texts copied to it - for what an agent saves, never what a client or the API
 * does, who could point at a picture they can't see; with $opts['prune'] its pictures it no
 * longer shows deleted - after an edit or a redaction. Its updated time stays as it was. How many
 * pictures it gained.
 */
function ticketPicturesSaveText($kind, $id, array $opts = []) {
    global $mysqli;
    $id = intval($id);
    if (!ticketPicturesReady() || !$id) {
        return 0;
    }
    if ($kind === 'reply') {
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply AS html, ticket_reply_ticket_id AS ticket_id FROM ticket_replies WHERE ticket_reply_id = $id"));
        $reply_id = $id;
    } else {
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_details AS html, ticket_id FROM tickets WHERE ticket_id = $id"));
        $reply_id = null;
    }
    if (!$row) {
        return 0;
    }
    $ticket_id = intval($row['ticket_id']);
    $html = (string) $row['html'];
    [$new, $count] = ticketPicturesFromData($html, $ticket_id, $reply_id);
    if (!empty($opts['fetch'])) {
        [$new, $fetched] = ticketPicturesFromSites($new, $ticket_id, $reply_id);
        $count += $fetched;
    }
    if (!empty($opts['adopt'])) {
        [$new, $adopted] = ticketPicturesAdopt($new, $ticket_id, $reply_id, $opts['adopt']);
        $count += $adopted;
    }
    $new = ticketPicturesAlt($new);
    if ($new !== $html) {
        $new_sql = mysqli_real_escape_string($mysqli, $new);
        if ($kind === 'reply') {
            mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply = '$new_sql', ticket_reply_updated_at = ticket_reply_updated_at WHERE ticket_reply_id = $id");
        } else {
            mysqli_query($mysqli, "UPDATE tickets SET ticket_details = '$new_sql', ticket_updated_at = ticket_updated_at WHERE ticket_id = $id");
        }
    }
    if (!empty($opts['prune'])) {
        ticketPicturesPrune($ticket_id, $reply_id, $new);
    }
    return $count;
}

/* A reply's pictures put right (ticketPicturesSaveText()) */
function ticketPicturesSaveReply($reply_id, array $opts = []) {
    return ticketPicturesSaveText('reply', $reply_id, $opts);
}

/* A ticket's details' pictures put right (ticketPicturesSaveText()) */
function ticketPicturesSaveTicket($ticket_id, array $opts = []) {
    return ticketPicturesSaveText('ticket', $ticket_id, $opts);
}

/*
 * A ticket's text for somewhere other than the agent's pages - $for 'client' (the portal) or
 * 'guest' (the ticket's guest page, $ticket its row with ticket_url_key), or [attachment id =>
 * address] for a copy kept elsewhere (a client export) - its pictures pointing at that place's
 * own address for them. Before HTMLPurifier, which keeps them.
 */
function ticketPicturesHtml($html, $for, array $ticket = []) {
    $html = (string) $html;
    if (stripos($html, 'ticket_attachment.php') === false) {
        return $html;
    }
    $out = preg_replace_callback(ticketPicturePattern(), function ($m) use ($for, $ticket) {
        $id = intval($m[1]);
        if (is_array($for)) {
            return isset($for[$id]) ? escapeHtml($for[$id]) : $m[0];
        }
        if ($for === 'client') {
            return '/client/ticket_attachment.php?attachment_id=' . $id . '&amp;action=view';
        }
        if ($for === 'guest') {
            return '/guest/guest_ticket_attachment.php?ticket_id=' . intval($ticket['ticket_id'] ?? 0) . '&amp;url_key=' . rawurlencode((string) ($ticket['ticket_url_key'] ?? ''))
                . '&amp;attachment_id=' . $id . '&amp;action=view';
        }
        return $m[0];
    }, $html);
    return $out ?? $html;
}

/*
 * A ticket's text with its own pictures in it as data - for an email (emailInlineImages() makes
 * them its inline pictures) or a page that can't link to them (a task approval). Only the ticket's
 * pictures, and with $internal false only those the client can see: on the ticket itself or a
 * reply that isn't an internal note or archived. Any other stays as it was.
 */
function ticketPicturesAsData($html, $ticket_id, $internal = false) {
    global $mysqli;
    $ids = ticketPictureIds($html);
    $ticket_id = intval($ticket_id);
    if (!$ids || !$ticket_id || !ticketPicturesReady()) {
        return (string) $html;
    }
    $sql = mysqli_query($mysqli, "SELECT ticket_attachment_id, ticket_attachment_reference_name FROM ticket_attachments
        LEFT JOIN ticket_replies ON ticket_reply_id = ticket_attachment_reply_id
        WHERE ticket_attachment_id IN (" . implode(',', $ids) . ") AND ticket_attachment_ticket_id = $ticket_id AND ticket_attachment_inline = 1"
        . ($internal ? '' : " AND (ticket_attachment_reply_id IS NULL OR (ticket_reply_type != 'Internal' AND ticket_reply_archived_at IS NULL))"));
    $dir = realpath(dirname(__DIR__) . "/uploads/tickets/$ticket_id");
    $data = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $file = $dir ? realpath($dir . '/' . basename((string) $row['ticket_attachment_reference_name'])) : false;
        $info = $file && strpos($file, $dir . DIRECTORY_SEPARATOR) === 0 ? @getimagesize($file) : false;
        if ($info && isset(TICKET_PICTURE_TYPES[$info[2]])) {
            $data[intval($row['ticket_attachment_id'])] = 'data:' . $info['mime'] . ';base64,' . base64_encode((string) file_get_contents($file));
        }
    }
    if (!$data) {
        return (string) $html;
    }
    $out = preg_replace_callback(ticketPicturePattern(), function ($m) use ($data) {
        return $data[intval($m[1])] ?? $m[0];
    }, (string) $html);
    return $out ?? (string) $html;
}

/*
 * Pictures still kept as data in tickets' details and replies made files - the tickets, then the
 * replies, in order, from where the last run got to (settings.config_ticket_pictures_ticket_id and
 * config_ticket_pictures_reply_id), for up to $seconds. Once through, each run looks at what is
 * newer, so a picture something kept as data - a recurring ticket's, say - is a file a minute
 * later. ['moved' => pictures, 'texts' => details and replies changed, 'behind' => more to do,
 * 'failed' => pictures left as data, as they couldn't be saved].
 */
function ticketPicturesSweep($seconds = 25) {
    global $mysqli;
    if (!ticketPicturesReady()) {
        return null;
    }
    $deadline = microtime(true) + $seconds;
    $state = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_ticket_pictures_ticket_id, config_ticket_pictures_reply_id FROM settings WHERE company_id = 1"));
    $moved = $texts = 0;
    $behind = false;
    foreach ([
        'ticket' => ['tickets', 'ticket_id', 'ticket_details', 'config_ticket_pictures_ticket_id'],
        'reply' => ['ticket_replies', 'ticket_reply_id', 'ticket_reply', 'config_ticket_pictures_reply_id'],
    ] as $kind => [$table, $key, $column, $setting]) {
        $from = intval($state[$setting] ?? 0);
        $last = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX($key), 0) FROM $table"))[0] ?? 0);
        // Past the newest there is - the table was emptied (a demo's reset, say) - so from the start
        if ($from > $last) {
            $from = 0;
        }
        while ($from < $last && microtime(true) < $deadline) {
            $to = min($from + 500, $last);
            // The ids read up front - once a query has failed and been caught, fetching on from a result still open throws it again
            $ids = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($mysqli, "SELECT $key FROM $table WHERE $key > $from AND $key <= $to AND $column LIKE '%data:image/%' ORDER BY $key")), 0));
            foreach ($ids as $id) {
                if (microtime(true) >= $deadline) {
                    // Back to just before the one there was no time for
                    $to = $id - 1;
                    break;
                }
                // One that fails is left as it is, not tried every run ahead of all the others
                try {
                    $moved += ticketPicturesSaveText($kind, $id);
                } catch (Throwable $e) {
                    ticketPicturesFailed(1);
                }
                $texts++;
            }
            $from = $to;
            mysqli_query($mysqli, "UPDATE settings SET $setting = $from WHERE company_id = 1");
        }
        if ($from < $last) {
            $behind = true;
        }
    }
    return ['moved' => $moved, 'texts' => $texts, 'behind' => $behind, 'failed' => ticketPicturesFailed()];
}

/*
 * ---------- pictures from other sites, held back ----------
 *
 * A client's email can carry pictures it loads from another site - a sender's logo, or a tracking pixel that tells
 * them when the email was read, and from where. On a ticket that was each agent who opened it. On the agent's pages
 * (the ticket, its quick look, its work order) such a picture is held back until someone clicks Show pictures - its
 * address kept as data-remote-src, and a background picture's style as data-remote-style (js/app.js puts them back).
 * Pictures kept as the ticket's files, and data ones, show as always.
 */

/* A blank 1x1 GIF where a held-back picture goes. */
const TICKET_REMOTE_IMAGE_BLANK = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

/*
 * HTML someone wrote, made safe ($purifier) and with pictures from other sites held back - for the agent's pages. The
 * empty lines it ends with are left off (ticketHtmlTrimEnd()) - a reply's from before it was saved without them, and an email's.
 */
function ticketHtmlForAgents($purifier, $html) {
    return ticketRemoteImagesHold(ticketHtmlTrimEnd($purifier->purify((string) $html)));
}

/*
 * A reply without the empty lines it ends with - blank paragraphs, line breaks and spaces an editor or mail program leaves -
 * as it's saved, so the email and the portal don't show them either. HTML in, HTML out.
 */
function ticketHtmlTrimEnd($html) {
    return preg_replace('#(?:\s|&nbsp;|\x{A0}|<br\s*/?>|<(p|div)(?:\s[^>]*)?>(?:\s|&nbsp;|\x{A0}|<br\s*/?>)*</\1>)+$#iu', '', (string) $html) ?? (string) $html;
}

/* Whether a picture's address is another site's - http(s) or // to a host that isn't this install's. */
function ticketRemoteImageUrl($url) {
    global $config_base_url;
    $url = html_entity_decode(trim((string) $url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (!preg_match('#^(https?:)?//([^/?\#:]+)#i', $url, $m)) {
        return false;
    }
    $own = strtolower((string) parse_url('https://' . preg_replace('#^https?://#i', '', (string) ($config_base_url ?? '')), PHP_URL_HOST));
    return strtolower($m[2]) !== $own;
}

/* Purified HTML with the pictures from other sites held back (above). */
function ticketRemoteImagesHold($html) {
    $html = (string) $html;
    if (stripos($html, '<img') === false && stripos($html, 'url(') === false) {
        return $html;
    }
    $out = preg_replace_callback('#<[a-z][a-z0-9]*\b[^>]*>#i', function ($m) {
        $tag = $m[0];
        // A picture
        if (preg_match('#^<img\b#i', $tag) && preg_match('#\ssrc\s*=\s*"([^"]*)"#i', $tag, $src) && ticketRemoteImageUrl($src[1])) {
            $tag = str_replace($src[0], ' src="' . TICKET_REMOTE_IMAGE_BLANK . '" data-remote-src="' . $src[1] . '"', $tag);
            $tag = preg_match('#\sclass\s*=\s*"#i', $tag) ? preg_replace('#(\sclass\s*=\s*")#i', '$1itflow-remote-image ', $tag, 1) : preg_replace('#^<img\b#i', '<img class="itflow-remote-image"', $tag);
        }
        // A background from another site, in its style
        if (preg_match('#\sstyle\s*=\s*"([^"]*)"#i', $tag, $style) && preg_match('#url\(\s*(&quot;|&\#0?39;|[\'"])?\s*(https?:)?//#i', $style[1])) {
            $kept = preg_replace('#url\(\s*(&quot;|&\#0?39;|[\'"])?\s*(https?:)?//[^)]*\)#i', 'none', $style[1]);
            $tag = str_replace($style[0], ' style="' . $kept . '" data-remote-style="' . $style[1] . '"', $tag);
        }
        return $tag;
    }, $html);
    return $out === null ? $html : $out;
}

/* The note above a ticket's conversation - shown when a picture is held back in it (js/app.js), with Show pictures. */
function ticketRemoteImagesNote() {
    return '<div class="alert alert-secondary d-flex flex-wrap align-items-center gap-2 py-2 small d-none d-print-none" data-remote-images-note>'
        . '<i class="fas fa-fw fa-image"></i><span class="me-auto">Pictures from other sites are hidden, so their senders can\'t see when this is read, or from where.</span>'
        . '<button type="button" class="btn btn-sm btn-outline-secondary" data-show-remote-images><i class="fas fa-fw fa-eye me-1"></i>Show Pictures</button></div>';
}
