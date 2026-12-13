<?php

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

// The ticket, after the module and client checks - or the modal's error
$row = ticketForModal($_GET['ticket_id'] ?? 0, 2, true);
$ticket_id = intval($row['ticket_id']);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-user-plus me-2"></i>Add CC</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
    <div class="modal-body">

        <p class="text-body-secondary small">Everyone copied in gets every email about <?= escapeHtml(ticketReference($row)) ?>, and their replies count as the client's. Pick their contacts, or type any email address - as many as you like.</p>

        <?php
        // Who could be copied in - the client's contacts with an email, less the one it is for and those copied in already
        $cc_have = array_map('strtolower', array_column(mysqli_fetch_all(mysqli_query($mysqli, "SELECT ticket_cc_email FROM ticket_ccs WHERE ticket_cc_ticket_id = $ticket_id")), 0));
        $cc_contact_id = intval($row['ticket_contact_id']);
        ?>
        <div class="mb-3">
            <label class="form-label">Copy in</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-envelope"></i></span>
                <select class="form-select select2" data-tags="true" name="cc_email[]" multiple data-placeholder="Pick contacts or type email addresses" aria-label="Who to copy in" required>
                    <?php
                    $sql_client_contacts_select = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_client_id, contact_photo, contact_title, contact_email FROM contacts
                        WHERE contact_client_id = $client_id AND contact_email <> '' AND contact_archived_at IS NULL AND contact_id <> $cc_contact_id ORDER BY contact_name ASC");
                    while ($contact_row = mysqli_fetch_assoc($sql_client_contacts_select)) {
                        if (in_array(strtolower($contact_row['contact_email']), $cc_have, true)) {
                            continue;
                        }
                        ?>
                        <option value="<?= escapeHtml($contact_row['contact_email']) ?>"<?= selectOptionContact($contact_row['contact_client_id'], $contact_row['contact_name'], $contact_row['contact_photo'], $contact_row['contact_email'], $contact_row['contact_id']) ?>><?= escapeHtml($contact_row['contact_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
            <?php if ($cc_have) { ?>
                <div class="form-text">Copied in already: <?= escapeHtml(implode(', ', $cc_have)) ?></div>
            <?php } ?>
        </div>

        <?php if (!empty($config_smtp_provider)) { ?>
            <div class="mb-3">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="cc_notify" value="1" id="checkNotifyCc">
                    <label class="form-check-label" for="checkNotifyCc">
                        Email them a link to this ticket now
                    </label>
                </div>
            </div>
        <?php } ?>

    </div>

    <div class="modal-footer">
        <button type="submit" name="add_ticket_cc" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Add CC</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>

</form>

<?php

require_once '../../../includes/modal_footer.php';
