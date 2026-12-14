<?php

/*
 * A ticket status's fields - for ticket_status_add.php and
 * ticket_status_edit.php, which set $ticket_status (a ticketStatusRow(), or
 * null when new). Under the preview of its badge, two tabs: Details (name,
 * description, color) and What it does (the SLA clock, a client's reply, the
 * first response). A built-in status keeps its name and has a fixed answer for
 * the SLA clock - shown, not asked; a client's reply moves a ticket in one
 * back to Open or to a status picked, and Closed takes none. The preview of its
 * badge and the colour swatches are js/ticket_status_form.js. The server
 * checks it all again (ticketStatusFromInput(), ticketStatusProblem()).
 */

isset($mysqli) || die("Direct file access is not allowed");

$s = $ticket_status ?? null;
$s_id = $s ? intval($s['ticket_status_id']) : 0;
$s_builtin = ticketStatusBuiltIns()[$s_id] ?? null;
$s_name = (string) ($s['ticket_status_name'] ?? '');
$s_color = $s ? ticketStatusColor($s['ticket_status_color']) : ticketStatusNextColor();
$s_description = (string) ($s['ticket_status_description'] ?? '');
$s_paused = $s ? intval($s['ticket_status_pauses_sla']) === 1 : false;
$s_reply = $s ? (intval($s['ticket_status_client_reply'] ?? 1) === 0 ? 0 : 1) : 1;
$s_reply_to = intval($s['ticket_status_reply_status_id'] ?? 0);
$s_first_response = intval($s['ticket_status_first_response'] ?? 0);
// What a client's reply can do - back to Open (in the words that fit), stay (your own), or move to another status
$s_reply_choices = ['1' => [TICKET_STATUS_NEW => 'Open it', TICKET_STATUS_OPEN => 'It stays Open', TICKET_STATUS_RESOLVED => 'Reopen it - back to Open'][$s_id] ?? 'Move it back to Open'];
if (!$s_builtin) {
    $s_reply_choices['0'] = 'Leave it in this status';
}
foreach (ticketStatusReplyReady() ? ticketStatusReplyTargets($s_id) : [] as $target_id => $target) {
    if ($target_id !== TICKET_STATUS_OPEN) {
        $s_reply_choices["to-$target_id"] = 'Move it to ' . $target['ticket_status_name'];
    }
}
$s_reply_value = $s_reply_to && isset($s_reply_choices["to-$s_reply_to"]) ? "to-$s_reply_to" : (string) ($s_builtin ? 1 : $s_reply);

?>

<div data-ticket-status-form>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3 p-2 border rounded bg-body-tertiary">
        <span class="small text-secondary">Looks like</span>
        <span data-ticket-status-preview><?= ticketStatusBadgeHtml($s_name !== '' ? $s_name : 'New status', $s_color, 'list') ?></span>
    </div>

    <ul class="nav nav-pills nav-fill flex-nowrap overflow-auto mb-3 itflow-asset-form-tabs" role="tablist">
        <li class="nav-item">
            <a class="nav-link active" data-bs-toggle="pill" href="#ticketStatusFormDetails<?= $s_id ?>"><i class="fas fa-fw fa-tag me-2 d-none d-lg-inline"></i>Details</a>
        </li>
        <li class="nav-item">
            <a class="nav-link" data-bs-toggle="pill" href="#ticketStatusFormDoes<?= $s_id ?>"><i class="fas fa-fw fa-cogs me-2 d-none d-lg-inline"></i>What it does</a>
        </li>
    </ul>

    <div class="tab-content">

        <!-- Its name, what it means, its color -->
        <div class="tab-pane fade show active" id="ticketStatusFormDetails<?= $s_id ?>">
            <div class="mb-3">
                <label class="form-label">Name <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                    <input type="text" class="form-control" name="name" maxlength="200" placeholder="Waiting on Vendor, Scheduled, Parts Ordered" value="<?= escapeHtml($s_name) ?>" required<?= $s_builtin ? ' readonly' : ($s ? '' : ' autofocus') ?> data-ticket-status-name>
                </div>
                <?php if ($s_builtin) { ?>
                    <div class="form-text"><i class="fas fa-fw fa-lock me-1"></i>ITFlow's own statuses keep their names. <?= escapeHtml($s_builtin['set_by']) ?></div>
                <?php } ?>
            </div>

            <div class="mb-3">
                <label class="form-label">Description</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-align-left"></i></span>
                    <input type="text" class="form-control" name="description" maxlength="255" placeholder="<?= escapeHtml($s_builtin ? $s_builtin['about'] : 'What it means, and when to use it') ?>" value="<?= escapeHtml($s_description) ?>">
                </div>
                <div class="form-text">Shown when the status is hovered - in the pickers, on the board and on tickets.</div>
            </div>

            <div class="mb-3">
                <label class="form-label">Color</label>
                <input type="hidden" name="color" value="<?= $s_color ?>" data-ticket-status-color>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <div class="d-flex flex-wrap gap-1" role="group" aria-label="Colors">
                        <?php foreach (CATEGORY_COLORS as $swatch) { ?>
                            <button type="button" class="itflow-tag-swatch<?= $swatch === $s_color ? ' active' : '' ?>" style="--itflow-tag-color: <?= $swatch ?>; --itflow-tag-text: <?= tagTextColor($swatch) ?>" data-ticket-status-swatch="<?= $swatch ?>" title="<?= $swatch ?>" aria-label="Color <?= $swatch ?>" aria-pressed="<?= $swatch === $s_color ? 'true' : 'false' ?>"><i class="fas fa-check" aria-hidden="true"></i></button>
                        <?php } ?>
                    </div>
                    <div class="input-group input-group-sm w-auto" title="Any other color">
                        <span class="input-group-text"><i class="fas fa-fw fa-paint-brush"></i></span>
                        <input type="color" class="form-control form-control-color" value="<?= $s_color ?>" aria-label="Custom color" data-ticket-status-color-pick>
                        <input type="text" class="form-control font-monospace" style="width: 6rem" maxlength="7" value="<?= $s_color ?>" pattern="#?[0-9a-fA-F]{6}" aria-label="Color as hex" data-ticket-status-color-hex>
                    </div>
                </div>
            </div>
        </div>

        <!-- The SLA clock, a client's reply, the first response -->
        <div class="tab-pane fade" id="ticketStatusFormDoes<?= $s_id ?>">
            <div class="mb-3">
                <label class="form-label">SLA resolution clock</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-stopwatch"></i></span>
                    <?php if ($s_builtin) { ?>
                        <input type="text" class="form-control" value="<?= $s_id === TICKET_STATUS_CLOSED ? 'Stopped - the ticket is finished' : ($s_paused ? 'Paused while a ticket is in it' : 'Keeps running') ?>" readonly>
                    <?php } else { ?>
                        <select class="form-select select2" name="pauses_sla">
                            <option value="0"<?= $s_paused ? '' : ' selected' ?>>Keeps running - the ticket is being worked</option>
                            <option value="1"<?= $s_paused ? ' selected' : '' ?>>Paused - waiting on someone else</option>
                        </select>
                    <?php } ?>
                </div>
                <div class="form-text">
                    <?php if ($s_builtin) { ?><i class="fas fa-fw fa-lock me-1"></i>Fixed for ITFlow's own statuses. <?php } ?>
                    A ticket in a paused status never warns or breaches on resolution - the time already spent is kept, and the deadline moves out when it comes back. The response clock always runs.
                </div>
            </div>

            <div class="<?= $s_id && !ticketStatusCanBeFirstResponse($s_id) ? 'mb-1' : 'mb-3' ?>">
                <label class="form-label">When the client replies</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-reply"></i></span>
                    <?php if ($s_id === TICKET_STATUS_CLOSED || ($s_builtin && !ticketStatusReplyReady())) { ?>
                        <input type="text" class="form-control" value="<?= [TICKET_STATUS_OPEN => 'It stays Open', TICKET_STATUS_RESOLVED => 'It is reopened - back to Open', TICKET_STATUS_CLOSED => 'They can\'t - they are told to raise a new ticket'][$s_id] ?? 'It moves back to Open' ?>" readonly>
                    <?php } else { ?>
                        <select class="form-select select2" name="client_reply">
                            <?php foreach ($s_reply_choices as $value => $label) { ?>
                                <option value="<?= escapeHtml($value) ?>"<?= (string) $value === $s_reply_value ? ' selected' : '' ?>><?= escapeHtml($label) ?></option>
                            <?php } ?>
                        </select>
                    <?php } ?>
                </div>
                <div class="form-text">
                    <?php if ($s_id === TICKET_STATUS_CLOSED) { ?>
                        <i class="fas fa-fw fa-lock me-1"></i>A closed ticket takes no replies.
                    <?php } else { ?>
                        By email, in the portal or by text. Move it to a status such as "Client responded" to see at a glance which tickets have a new answer; back to Open suits a status that waits on the client<?= $s_builtin ? '' : '; leave it for one like Scheduled, where a "thanks, see you then" shouldn\'t put it back in the queue' ?>. Whoever it is assigned to is told either way.
                    <?php } ?>
                </div>
            </div>

            <?php if (ticketStatusReplyReady() && (!$s_id || ticketStatusCanBeFirstResponse($s_id))) { ?>
                <div class="mb-1">
                    <label class="form-label">Counts as the first response</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-comment-dots"></i></span>
                        <select class="form-select select2" name="first_response">
                            <?php foreach (TICKET_STATUS_FIRST_RESPONSE as $value => $first_response) { ?>
                                <option value="<?= $value ?>"<?= $value === $s_first_response ? ' selected' : '' ?>><?= escapeHtml($first_response['label']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="form-text">
                        An agent moving a ticket into this status before anyone has answered the client meets - or misses - the SLA's response target then: setting it by hand or in a reply, or assigning a new ticket, which moves it to Open. Once per ticket. With the email, the contact and CCs get the Ticket assigned email - its wording is in <a href="settings_mail.php?tab=previews">Mail &gt; Previews</a> - kept on the ticket as a public note; if nobody could be emailed, it doesn't count.
                    </div>
                </div>
            <?php } ?>
        </div>

    </div>
</div>

<script src="<?= staticFileUrl('/js/ticket_status_form.js') ?>"></script>
