<?php

/*
 * Edit Ticket - tabs like New Ticket's: what it is (with who it is for), when
 * it is due with its SLA plan, tags and billing (Planning - ?tab=planning opens
 * it, for the Due and SLA pencils on the ticket), and what it is related to (Related -
 * ?tab=related, for the vendor and project on the ticket's Linked card). A ticket with no
 * client is internal work, so it has no contact, asset or site - only our own
 * vendors and internal projects. Whatever it links to now stays on offer even
 * when that has since been archived or completed, so saving doesn't drop it.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$ticket_id = intval($_GET['id'] ?? 0);
$ticket = ticketRow($ticket_id);
if (!$ticket) {
    echo json_encode(['error' => 'That ticket no longer exists.']);
    exit;
}
$client_id = intval($ticket['ticket_client_id']);
if ($client_id) {
    enforceClientAccess();
}
if (!empty($ticket['ticket_closed_at'])) {
    echo json_encode(['error' => 'Ticket ' . ticketReference($ticket) . ' is closed - a closed ticket stays as it was.']);
    exit;
}

$contact_id = intval($ticket['ticket_contact_id']);
$asset_id = intval($ticket['ticket_asset_id']);
$location_id = intval($ticket['ticket_location_id']);
$vendor_id = intval($ticket['ticket_vendor_id']);
$project_id = intval($ticket['ticket_project_id']);
$project_phases = $project_id ? projectPhases($project_id) : [];
$phase_id = isset($project_phases[intval($ticket['ticket_project_phase_id'] ?? 0)]) ? intval($ticket['ticket_project_phase_id']) : 0;
$ticket_assigned_to = intval($ticket['ticket_assigned_to']);
$ticket_category = intval($ticket['ticket_category']);
$ticket_billable = intval($ticket['ticket_billable']);
$ticket_due_at = $ticket['ticket_due_at'] ? date('Y-m-d\TH:i', strtotime($ticket['ticket_due_at'])) : '';
// The SLA plans to pick from - the live ones, and the one it has even if archived since; none when no plan is in use
$ticket_sla_id = intval($ticket['ticket_sla_id']);
$sla_plans = [];
$sql_slas = mysqli_query($mysqli, "SELECT sla_id, sla_name FROM slas WHERE sla_archived_at IS NULL OR sla_id = $ticket_sla_id ORDER BY sla_name ASC");
while ($sla_row = mysqli_fetch_assoc($sql_slas)) {
    $sla_plans[intval($sla_row['sla_id'])] = $sla_row['sla_name'];
}
// A project's open ticket has no SLA while project tickets are kept apart - its project's dates count (functions/project_tickets.php)
$sla_project_off = projectTicketsApart() && empty($ticket['ticket_resolved_at']) && empty($ticket['ticket_closed_at']);
$edit_tab = in_array($_GET['tab'] ?? '', ['planning', 'related'], true) ? $_GET['tab'] : 'details';

$other_asset_ids = ticketOtherAssetIds($ticket_id, $asset_id);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-life-ring me-2"></i>Edit Ticket <span class="fw-normal text-white-50 ms-1 font-monospace"><?= escapeHtml(ticketReference($ticket)) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">

    <div class="modal-body">

        <ul class="nav nav-pills nav-fill flex-nowrap overflow-auto mb-3 itflow-asset-form-tabs" role="tablist">
            <li class="nav-item">
                <a class="nav-link <?= $edit_tab === 'details' ? 'active' : '' ?>" data-bs-toggle="pill" href="#pills-edit-details"><i class="fas fa-fw fa-life-ring me-2 d-none d-lg-inline"></i>Details</a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $edit_tab === 'planning' ? 'active' : '' ?>" data-bs-toggle="pill" href="#pills-edit-planning"><i class="fas fa-fw fa-calendar-alt me-2 d-none d-lg-inline"></i>Planning</a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $edit_tab === 'related' ? 'active' : '' ?>" data-bs-toggle="pill" href="#pills-edit-related"><i class="fas fa-fw fa-link me-2 d-none d-lg-inline"></i>Related</a>
            </li>
        </ul>

        <div class="tab-content">

            <div class="tab-pane fade <?= $edit_tab === 'details' ? 'show active' : '' ?>" id="pills-edit-details">

                <div class="mb-3">
                    <label class="form-label">For</label>
                    <?php if ($client_id) { ?>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                            <select class="form-select select2" name="contact_id">
                                <option value="0">- No contact -</option>
                                <?php
                                $sql_contacts = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_client_id, contact_photo, contact_title, contact_primary, contact_technical, contact_archived_at
                                    FROM contacts WHERE contact_client_id = $client_id AND (contact_archived_at IS NULL OR contact_id = $contact_id)
                                    ORDER BY contact_primary DESC, contact_technical DESC, contact_name ASC");
                                while ($row = mysqli_fetch_assoc($sql_contacts)) {
                                    $contact_id_select = intval($row['contact_id']); ?>
                                    <option value="<?= $contact_id_select ?>" <?= $contact_id_select === $contact_id ? 'selected' : '' ?><?= selectOptionContact($row['contact_client_id'], $row['contact_name'], $row['contact_photo'] ?? '', contactOptionDescription($row), $row['contact_id']) ?>><?= escapeHtml($row['contact_name']) ?><?= $row['contact_archived_at'] ? ' (archived)' : '' ?></option>
                                <?php } ?>
                            </select>
                            <?= $client_id ? quickAddButton('contact', $client_id) : '' ?>
                        </div>
                        <div class="form-text"><?= escapeHtml($ticket['client_name']) ?></div>
                        <?php if (!empty($config_smtp_provider)) { ?>
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" name="contact_notify" value="1" id="checkNotifyContact<?= $ticket_id ?>">
                                <label class="form-check-label" for="checkNotifyContact<?= $ticket_id ?>">Email the contact a link to this ticket</label>
                            </div>
                        <?php } ?>
                    <?php } elseif (ticketIsInternal($ticket)) { ?>
                        <div class="form-control-plaintext text-body-secondary" data-ticket-internal><i class="fas fa-building me-2"></i>Internal - our own work, no client</div>
                    <?php } else { ?>
                        <div class="form-control-plaintext text-body-secondary" data-ticket-no-client><i class="fas fa-question-circle me-2"></i>No client yet - Pick a Client on the ticket gives it one</div>
                    <?php } ?>
                </div>

                <div class="mb-3">
                    <label class="form-label">Subject <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                        <input type="text" class="form-control" name="subject" maxlength="500" value="<?= escapeHtml($ticket['ticket_subject']) ?>" placeholder="Subject" required>
                    </div>
                </div>

                <div class="mb-3">
                    <textarea class="form-control tinymceTicket" rows="8" name="details"><?= escapeHtml($ticket['ticket_details']) ?></textarea>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label class="form-label">Priority <strong class="text-danger">*</strong></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-thermometer-half"></i></span>
                                <select class="form-select select2" name="priority" required>
                                    <?php foreach (['Low' => 'var(--bs-info)', 'Medium' => 'var(--bs-warning)', 'High' => 'var(--bs-danger)', 'Urgent' => 'var(--bs-emphasis-color)'] as $priority => $color) { ?>
                                        <option <?= $ticket['ticket_priority'] === $priority ? 'selected' : '' ?> data-color="<?= $color ?>"><?= $priority ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label class="form-label">Category</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                                <select class="form-select select2" name="category_id">
                                    <option value="0">- Not categorized -</option>
                                    <?= categoryOptionsHtml('Ticket', $ticket_category) ?>
                                </select>
                                <?= categoryAddButtonHtml('Ticket') ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label class="form-label">Assigned to</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                                <select class="form-select select2" name="assigned_to">
                                    <option value="0">- Unassigned -</option>
                                    <?php
                                    $sql_agents = mysqli_query($mysqli, "SELECT user_id, user_name, user_avatar FROM users
                                        WHERE user_type = 1" . serviceAccountsOutSql() . " AND user_status = 1 AND user_archived_at IS NULL ORDER BY user_name ASC");
                                    while ($row = mysqli_fetch_assoc($sql_agents)) {
                                        $user_id = intval($row['user_id']); ?>
                                        <option <?= $ticket_assigned_to === $user_id ? 'selected' : '' ?> value="<?= $user_id ?>"<?= selectOptionUser($row['user_id'], $row['user_name'], $row['user_avatar'] ?? '') ?>><?= escapeHtml($row['user_name']) ?><?= $user_id === intval($session_user_id) ? ' (me)' : '' ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

            </div>

            <!-- When it is due, its tags and billing -->
            <div class="tab-pane fade <?= $edit_tab === 'planning' ? 'show active' : '' ?>" id="pills-edit-planning">

                <div class="row">
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label class="form-label">Due</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-calendar-check"></i></span>
                                <input type="datetime-local" class="form-control" name="due" value="<?= escapeHtml($ticket_due_at) ?>">
                            </div>
                        </div>
                    </div>
                    <?php if ($sla_plans) { ?>
                        <div class="col-md-6">
                            <div class="mb-3" <?= $sla_project_off ? 'data-sla-project-off' : '' ?>>
                                <label class="form-label">SLA plan</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-stopwatch"></i></span>
                                    <select class="form-select select2" name="sla_id" <?= $sla_project_off && $project_id ? 'disabled' : '' ?>>
                                        <option value="0">- No SLA -</option>
                                        <?php foreach ($sla_plans as $plan_id => $plan_name) { ?>
                                            <option value="<?= $plan_id ?>" <?= $plan_id === $ticket_sla_id ? 'selected' : '' ?>><?= escapeHtml($plan_name) ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                                <div class="form-text" data-sla-help <?= $sla_project_off && $project_id ? 'hidden' : '' ?>>Changing it works the deadlines out again from when the ticket was opened.</div>
                                <?php if ($sla_project_off) { ?>
                                    <div class="form-text" data-sla-project-note <?= $project_id ? '' : 'hidden' ?>>None on a project's ticket - its project's dates count.</div>
                                <?php } ?>
                            </div>
                        </div>
                    <?php } ?>
                </div>

                <div class="mb-3">
                    <?= tagFormFieldHtml('ticket', tagIdsForRecord('ticket', $ticket_id), 'Onboarding, Hardware, Escalated') ?>
                </div>

                <?php if (ticketIsOwnWork($ticket)) { ?>
                    <!-- Our own work - never billable (functions/ticket_internal.php) -->
                    <input type="hidden" name="billable" value="0">
                <?php } elseif ($config_module_enable_accounting && lookupUserPermission("module_sales") >= 2) { ?>
                    <div class="form-check form-switch">
                        <input type="checkbox" class="form-check-input" name="billable" <?= $ticket_billable ? 'checked' : '' ?> value="1" id="billableSwitch<?= $ticket_id ?>">
                        <label class="form-check-label" for="billableSwitch<?= $ticket_id ?>">Billable</label>
                    </div>
                <?php } else { ?>
                    <!-- No switch for this agent - the current value goes through untouched -->
                    <input type="hidden" name="billable" value="<?= $ticket_billable ?>">
                <?php } ?>

            </div>

            <div class="tab-pane fade <?= $edit_tab === 'related' ? 'show active' : '' ?>" id="pills-edit-related">

                <?php if ($client_id) { ?>

                    <div class="mb-3">
                        <?= ticketAssetsFieldHtml($client_id, $asset_id, $other_asset_ids) ?>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Site</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-map-marker-alt"></i></span>
                            <select class="form-select select2" name="location_id">
                                <option value="0">- None -</option>
                                <?php
                                $sql_locations = mysqli_query($mysqli, "SELECT location_id, location_name, location_archived_at FROM locations
                                    WHERE location_client_id = $client_id AND (location_archived_at IS NULL OR location_id = $location_id) ORDER BY location_primary DESC, location_name ASC");
                                while ($row = mysqli_fetch_assoc($sql_locations)) {
                                    $location_id_select = intval($row['location_id']); ?>
                                    <option <?= $location_id === $location_id_select ? 'selected' : '' ?> value="<?= $location_id_select ?>" data-icon="fas fa-map-marker-alt"><?= escapeHtml($row['location_name']) ?><?= $row['location_archived_at'] ? ' (archived)' : '' ?></option>
                                <?php } ?>
                            </select>
                            <?= $client_id ? quickAddButton('location', $client_id) : '' ?>
                        </div>
                    </div>

                <?php } ?>

                <div class="row">
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label class="form-label">Vendor</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-building"></i></span>
                                <select class="form-select select2" name="vendor_id">
                                    <option value="0">- None -</option>
                                    <?php
                                    // The client's - ours with no client or on your own company's client record (vendorForClientSql()) - and the one it has, whoever's it is now
                                    $sql_vendors = mysqli_query($mysqli, "SELECT vendor_id, vendor_name, vendor_description, vendor_archived_at FROM vendors
                                        WHERE (" . vendorForClientSql($client_id) . " AND vendor_archived_at IS NULL) OR vendor_id = $vendor_id
                                        ORDER BY vendor_favorite DESC, vendor_name ASC");
                                    while ($row = mysqli_fetch_assoc($sql_vendors)) {
                                        $vendor_id_select = intval($row['vendor_id']); ?>
                                        <option <?= $vendor_id === $vendor_id_select ? 'selected' : '' ?> value="<?= $vendor_id_select ?>"<?= selectOptionVendor($row['vendor_name'], $row['vendor_description']) ?>><?= escapeHtml($row['vendor_name']) ?><?= $row['vendor_archived_at'] ? ' (archived)' : '' ?></option>
                                    <?php } ?>
                                </select>
                            <?= $client_id ? quickAddButton('vendor', $client_id) : '' ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label class="form-label">Their reference</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-hashtag"></i></span>
                                <input type="text" class="form-control" name="vendor_ticket_number" placeholder="The vendor's case number" maxlength="255" value="<?= escapeHtml($ticket['ticket_vendor_ticket_number']) ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Project</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-project-diagram"></i></span>
                        <select class="form-select select2" name="project_id" id="editProjectSelect">
                            <option value="0">- None -</option>
                            <?= projectTicketPickOptionsHtml(projectTicketPickRows([$client_id], $project_id), $project_id) ?>
                        </select>
                    </div>
                </div>

                <?php if (projectPhasesReady()) { ?>
                    <!-- The project's phases - they follow the project picked (agent/js/project_phase_select.js) -->
                    <div class="mb-3" data-phase-field <?= $project_phases ? '' : 'hidden' ?>>
                        <label class="form-label">Phase</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
                            <select class="form-select select2" name="project_phase_id" data-phase-project="#editProjectSelect" data-selected="<?= $phase_id ?>">
                                <option value="0">- No phase -</option>
                                <?= projectPhaseOptionsHtml($project_id, $phase_id) ?>
                            </select>
                        </div>
                    </div>
                <?php } ?>

            </div>

        </div>

    </div>

    <div class="modal-footer">
        <button type="submit" name="edit_ticket" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>

</form>

<script src="<?= staticFileUrl('/agent/js/project_phase_select.js') ?>"></script>
<?php if ($sla_project_off && $sla_plans) { ?>
<script>
    // No SLA plan while a project is picked (Related) - project tickets are kept apart
    (function () {
        const field = document.querySelector('[data-sla-project-off]');
        const project = document.getElementById('editProjectSelect');
        if (!field || !project) {
            return;
        }
        project.addEventListener('change', function () {
            const off = project.value !== '0' && project.value !== '';
            field.querySelector('select[name="sla_id"]').disabled = off;
            field.querySelector('[data-sla-help]').hidden = off;
            field.querySelector('[data-sla-project-note]').hidden = !off;
        });
    })();
</script>
<?php } ?>

<?php
require_once '../../../includes/modal_footer.php';
