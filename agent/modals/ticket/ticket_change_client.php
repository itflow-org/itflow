<?php

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

// The ticket, after the module and client checks - or the modal's error
$row = ticketForModal($_GET['ticket_id'] ?? 0, 2, true);
$ticket_id = intval($row['ticket_id']);

$ticket_prefix = escapeHtml($row['ticket_prefix']);
$ticket_number = intval($row['ticket_number']);
$client_id = intval($row['ticket_client_id']);
// Internal already, or no client yet - from someone who isn't a client (functions/ticket_internal.php)
$is_internal = ticketIsInternal($row);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title">
        <i class="fas fa-fw fa-people-carry me-2"></i><?= !$client_id && !$is_internal ? 'Pick a Client' : 'Move to Another Client' ?> <span class="fw-normal text-white-50 ms-1"><?= "$ticket_prefix$ticket_number" ?></span>
    </h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">

    <div class="modal-body">

        <!-- change_client_ticket turns every reply internal - the agent should know before, not after -->
        <div class="alert alert-info small">
            Every reply already on this ticket becomes an internal note, so the new client never sees the old conversation. The links to it emailed to the old client stop working.
        </div>

        <div class="mb-3">
            <label class="form-label">Client <strong class="text-danger">*</strong></label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                <select class="form-select select2" name="new_client_id" id="client_select" required>
                    <?php if (!$client_id && !$is_internal) { ?>
                        <option value="">- Select a client -</option>
                    <?php } ?>
                    <?= ticketInternalOptionHtml($is_internal) ?>
                    <?php
                    $sql_clients = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients WHERE client_lead = 0 AND client_archived_at IS NULL " . clientScopeSql('clients.client_id') . " ORDER BY client_name ASC");
                    while ($row = mysqli_fetch_assoc($sql_clients)) {
                        $client_id_select = intval($row['client_id']);
                        $client_name = escapeHtml($row['client_name']);
                        ?>
                        <option value="<?= $client_id_select ?>" <?php if ($client_id == $client_id_select) echo 'selected'; ?><?= selectOptionClient($row['client_id'], $row['client_name'], $row['client_abbreviation'] ?? '') ?>>
                            <?= $client_name ?>
                        </option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div class="form-text mb-3" data-internal-only hidden>
            <i class="fas fa-building me-1"></i>Our own work - no client or contact, and not billed. Our own vendor and an internal project stay with it.
        </div>

        <div class="mb-3" data-client-only>
            <label class="form-label">Contact</label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                <select class="form-select select2" name="new_contact_id" id="contact_select">
                    <option value="">- Select a contact -</option>
                </select>
            </div>
        </div>
    </div>

    <div class="modal-footer">
        <button type="submit" name="change_client_ticket" class="btn btn-primary fw-bold">
            <i class="fas fa-check me-2"></i>Move Ticket
        </button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">
            <i class="fas fa-times me-2"></i>Cancel
        </button>
    </div>
</form>

<script src="<?= staticFileUrl('/agent/js/ticket_change_client.js') ?>"></script>

<?php require_once '../../../includes/modal_footer.php'; ?>
