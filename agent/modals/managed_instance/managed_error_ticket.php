<?php

/*
 * Managed Instances - Add to Ticket for an error an instance sent: the error in full, one of its
 * client's open tickets (your own company's when it has none, as its problem tickets do), and an
 * internal note with it (managedErrorToTicket(), functions/managed.php; saved by
 * managed_error_ticket in agent/post/managed_instances.php). New Ticket opens New Ticket with the
 * error filled in, and puts the error on the ticket it makes.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$error = managerEnabled() ? managedErrorRow($_GET['id'] ?? 0) : null;
if (!$error || (intval($error['managed_instance_client_id']) && !hasClientAccess($error['managed_instance_client_id']))) {
    echo json_encode(['error' => 'That error is gone - it may have been cleared.']);
    exit;
}
$error_id = intval($error['managed_error_id']);
$client_id = managedInstanceTicketClient($error);

// The open tickets it could go on - the client's; with no client to go by, any the agent can reach
$tickets = [];
$where = $client_id ? "ticket_client_id = $client_id" : "1 = 1" . clientScopeSql('ticket_client_id');
$sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_source, ticket_updated_at, ticket_created_at, client_name
    FROM tickets
    LEFT JOIN clients ON client_id = ticket_client_id
    WHERE $where AND ticket_closed_at IS NULL AND ticket_resolved_at IS NULL
    ORDER BY ticket_source = 'Managed' DESC, COALESCE(ticket_updated_at, ticket_created_at) DESC
    LIMIT 200");
while ($row = mysqli_fetch_assoc($sql)) {
    $tickets[] = $row;
}
// The ticket it is on, when that's still open
$picked = in_array(intval($error['managed_error_ticket_id']), array_map('intval', array_column($tickets, 'ticket_id')), true) ? intval($error['managed_error_ticket_id']) : 0;

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-life-ring me-2"></i>Add Error to Ticket</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="managed_error_id" value="<?= $error_id ?>">

    <div class="modal-body">
        <div class="mb-3" data-managed-error>
            <div class="small text-body-secondary mb-1">
                <i class="fas fa-fw fa-server me-1"></i><?= escapeHtml($error['managed_instance_name']) ?>
                &middot; <span title="<?= escapeHtml(formatDateTime($error['managed_error_logged_at'])) ?>"><?= escapeHtml(timeAgo($error['managed_error_logged_at'])) ?></span>
                <?php if ($error['managed_error_category'] !== '') { ?>&middot; <?= escapeHtml($error['managed_error_category']) ?><?php } ?>
            </div>
            <pre class="bg-body-tertiary border rounded p-2 mb-0 small text-break" style="white-space: pre-wrap"><?= escapeHtml($error['managed_error_details']) ?></pre>
        </div>

        <?php if (intval($error['managed_error_ticket_id']) && $error['ticket_number'] !== null) { ?>
            <div class="alert alert-info small py-2"><i class="fas fa-fw fa-info-circle me-1"></i>It is on <?= escapeHtml($error['ticket_prefix'] . $error['ticket_number']) ?> already - adding it again puts another note there.</div>
        <?php } ?>

        <div class="mb-3">
            <label class="form-label">Ticket <strong class="text-danger">*</strong></label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-life-ring"></i></span>
                <select class="form-select select2" name="ticket_id" required>
                    <option value="">- Select an open ticket -</option>
                    <?php foreach ($tickets as $ticket) {
                        $ticket_id = intval($ticket['ticket_id']); ?>
                        <option value="<?= $ticket_id ?>" <?= $ticket_id === $picked ? 'selected' : '' ?><?= selectOptionData(['icon' => 'fas fa-life-ring', 'description' => ($client_id ? '' : $ticket['client_name'] . ' - ') . ($ticket['ticket_source'] === 'Managed' ? 'about a managed instance' : 'updated ' . timeAgo($ticket['ticket_updated_at'] ?: $ticket['ticket_created_at']))]) ?>><?= escapeHtml($ticket['ticket_prefix'] . $ticket['ticket_number'] . ' - ' . $ticket['ticket_subject']) ?></option>
                    <?php } ?>
                </select>
            </div>
            <?php if (!$tickets) { ?>
                <div class="form-text"><?= $client_id ? 'This client has no open tickets' : 'There are no open tickets' ?> - New Ticket makes one with the error on it.</div>
            <?php } ?>
        </div>

        <div>
            <label class="form-label" for="managedErrorNote">Note</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-sticky-note"></i></span>
                <textarea class="form-control" name="note" id="managedErrorNote" rows="3" maxlength="5000" placeholder="What you make of it"></textarea>
            </div>
            <div class="form-text">An internal note on the ticket has the error in full - this goes with it.</div>
        </div>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline-primary me-auto ajax-modal" data-modal-size="lg" data-modal-url="<?= escapeHtml(managedErrorNewTicketUrl($error)) ?>"><i class="fas fa-plus me-2"></i>New Ticket</button>
        <button type="submit" name="managed_error_ticket" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Add to Ticket</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>
<?php
require_once '../../../includes/modal_footer.php';
