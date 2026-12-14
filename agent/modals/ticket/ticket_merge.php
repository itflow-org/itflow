<?php

/*
 * Merge - one ticket from its own menu or a row's, or the ticked ones from
 * Bulk Action (?ticket_ids[]=): each is closed into one open ticket of the
 * same client, with the reason noted on both, and its replies moved onto it
 * when asked. Posts merge_tickets.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$ticket_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['ticket_ids'] ?? [])))));
$count = count($ticket_ids);
if (!$count) {
    echo json_encode(['error' => 'Tick the tickets to merge first.']);
    exit;
}
$ids = implode(',', $ticket_ids);

// Tickets merge into one of their own client's - another client's would see this conversation
$merge_client_ids = [];
$sql_clients = mysqli_query($mysqli, "SELECT DISTINCT ticket_client_id FROM tickets WHERE ticket_id IN ($ids)");
while ($row = mysqli_fetch_row($sql_clients)) {
    $merge_client_ids[] = intval($row[0]);
}
if (count($merge_client_ids) !== 1) {
    echo json_encode(['error' => $merge_client_ids ? 'Those tickets are for different clients - tickets only merge into one of the same client\'s.' : 'That ticket no longer exists.']);
    exit;
}
$client_id = $merge_client_ids[0];
if ($client_id) {
    enforceClientAccess();
}
$one = $count === 1 ? ticketRow($ticket_ids[0]) : null;

$sql_merge = mysqli_query($mysqli, "SELECT client_name, ticket_id, ticket_number, ticket_prefix, ticket_status_name, ticket_subject FROM tickets
    LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
    LEFT JOIN clients ON client_id = ticket_client_id
    WHERE ticket_closed_at IS NULL
    AND ticket_id NOT IN ($ids)
    AND ticket_client_id = $client_id
    ORDER BY ticket_status ASC, ticket_id DESC"
);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-clone me-2"></i><?= $one ? 'Merge into Another Ticket <span class="fw-normal text-white-50 ms-1">' . escapeHtml(ticketReference($one)) . '</span>' : 'Merge into a Ticket <span class="fw-normal text-white-50 ms-1">' . $count . ' tickets ticked</span>' ?></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($ticket_ids as $ticket_id) { ?><input type="hidden" name="ticket_ids[]" value="<?= $ticket_id ?>"><?php } ?>
    <div class="modal-body">

        <div class="alert alert-info small">
            <?= $one ? '<strong>' . escapeHtml(ticketReference($one)) . '</strong> is' : 'They are' ?> closed, and <?= $one ? 'its' : 'each one\'s' ?> subject and description are added to the ticket you pick as an internal note.
        </div>

        <div class="mb-3">
            <label class="form-label">Merge into <strong class="text-danger">*</strong></label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                <select class="form-select select2" name="merge_into_ticket_id" required>
                    <option value="">- Pick the ticket to keep -</option>
                    <?php while ($row = mysqli_fetch_assoc($sql_merge)) { ?>
                        <option value="<?= intval($row['ticket_id']) ?>">
                            <?= escapeHtml($row['ticket_prefix'] . intval($row['ticket_number']) . ' (' . $row['ticket_status_name'] . ') ' . $row['client_name'] . ' - ' . $row['ticket_subject']) ?>
                        </option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Reason <strong class="text-danger">*</strong></label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-sticky-note"></i></span>
                <input type="text" class="form-control" name="merge_comment" placeholder="Noted on <?= $one ? 'both tickets' : 'each ticket' ?>" required>
            </div>
        </div>

        <div class="form-check">
            <input class="form-check-input" type="checkbox" id="mergeMoveReplies" name="merge_move_replies" value="1">
            <label class="form-check-label" for="mergeMoveReplies">
                Also move <?= $one ? 'its' : 'their' ?> replies onto it
            </label>
        </div>

    </div>
    <div class="modal-footer">
        <button type="submit" name="merge_tickets" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Merge and Close</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
