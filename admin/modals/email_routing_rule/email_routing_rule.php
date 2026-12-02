<?php

/*
 * New Routing Rule, and Edit - an address or a domain, with words its subject has, whose new tickets by email go to a
 * client and a contact, with a category, a priority, an agent and a ticket template (functions/mail_route.php). One that
 * takes other clients' contacts' or domains' email says so here, and again on saving. Picking a client fetches its
 * contacts (agent/ajax.php get_client_contacts). Saved by add_routing_rule and edit_routing_rule
 * (admin/post/email_routing_rule.php).
 */

require_once '../../includes/modal_header.php';

if (!mailRouteReady()) {
    echo json_encode(['error' => 'Email routing needs the database update.']);
    exit;
}

$id = intval($_GET['id'] ?? 0);
$row = $id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM email_routing_rules WHERE routing_rule_id = $id")) : null;
if ($id && !$row) {
    echo json_encode(['error' => "That routing rule isn't there any more."]);
    exit;
}
$match = (string) ($row['routing_rule_match'] ?? '');
$client_id = intval($row['routing_rule_client_id'] ?? 0);
$contact_id = intval($row['routing_rule_contact_id'] ?? 0);
$category_id = intval($row['routing_rule_category_id'] ?? 0);
$priority = (string) ($row['routing_rule_priority'] ?? '');
$assigned_to = intval($row['routing_rule_assigned_to'] ?? 0);
$template_id = intval($row['routing_rule_ticket_template_id'] ?? 0);
$client_name = $client_id ? (string) (getFieldById('clients', $client_id, 'client_name') ?? '') : '';
$reach = $row && $client_id ? mailRouteReachText(mailRouteReach($match, $client_id), $client_name) : '';
$ignored = $row ? mailIgnoreFind(strpos($match, '@') === false ? "someone@$match" : $match) : null;

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-route me-2"></i><?= $row ? 'Routing Rule' : 'New Routing Rule' ?></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off" data-routing-rule-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php if ($row) { ?><input type="hidden" name="routing_rule_id" value="<?= $id ?>"><?php } ?>
    <div class="modal-body">

        <?php if ($ignored) { ?>
            <div class="alert alert-warning small py-2" data-routing-ignored><i class="fas fa-fw fa-eye-slash me-1"></i>Email from <?= escapeHtml($ignored['ignored_sender_match']) ?> is set aside by <a href="email_ignored_senders.php" class="alert-link">Ignored Senders</a> before any rule - this one never routes it.</div>
        <?php } ?>
        <?php if ($reach !== '') { ?>
            <div class="alert alert-warning small py-2" data-routing-reach><i class="fas fa-fw fa-exclamation-triangle me-1"></i><?= $reach ?></div>
        <?php } ?>

        <h6 class="text-body-secondary small text-uppercase fw-semibold mb-2">Email it takes</h6>
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <label class="form-label" for="routingRuleMatch">Address or domain <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-at"></i></span>
                    <input type="text" class="form-control" id="routingRuleMatch" name="routing_rule_match" maxlength="255" required
                        value="<?= escapeHtml($match) ?>" placeholder="alerts@vendor.example, or vendor.example" <?= $row ? '' : 'autofocus' ?>>
                </div>
                <div class="form-text">A domain takes everyone there, and at its subdomains.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="routingRuleSubject">Subject has</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-heading"></i></span>
                    <input type="text" class="form-control" id="routingRuleSubject" name="routing_rule_subject" maxlength="255"
                        value="<?= escapeHtml($row['routing_rule_subject'] ?? '') ?>" placeholder="Backup failed">
                </div>
                <div class="form-text">Words in its subject, in any case - or leave it empty for any subject.</div>
            </div>
        </div>

        <h6 class="text-body-secondary small text-uppercase fw-semibold mb-2">The ticket it raises</h6>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Client</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user-friends"></i></span>
                    <select class="form-select select2" name="routing_rule_client_id" data-routing-client>
                        <option value="0">- Whoever it's from -</option>
                        <?php
                        $sql_clients = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients WHERE (client_archived_at IS NULL OR client_id = $client_id)" . clientNotLeadSql($client_id) . " ORDER BY client_name ASC");
                        while ($client = mysqli_fetch_assoc($sql_clients)) { ?>
                            <option value="<?= intval($client['client_id']) ?>" <?= intval($client['client_id']) === $client_id ? 'selected' : '' ?><?= selectOptionClient($client['client_id'], $client['client_name'], $client['client_abbreviation'] ?? '') ?>><?= escapeHtml($client['client_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-text">Over the sender's own contact or domain. Left as it is, the client is found from who it's from.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Contact</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                    <select class="form-select select2" name="routing_rule_contact_id" data-routing-contact <?= $client_id ? '' : 'disabled' ?>>
                        <option value="0"><?= $client_id ? '- The sender, if they\'re one -' : '- Pick a client first -' ?></option>
                        <?php
                        if ($client_id) {
                            $sql_contacts = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_title, contact_photo FROM contacts WHERE contact_client_id = $client_id
                                AND (contact_archived_at IS NULL OR contact_id = $contact_id) ORDER BY contact_primary DESC, contact_technical DESC, contact_name ASC");
                            while ($contact = mysqli_fetch_assoc($sql_contacts)) { ?>
                                <option value="<?= intval($contact['contact_id']) ?>" <?= intval($contact['contact_id']) === $contact_id ? 'selected' : '' ?><?= selectOptionContact($client_id, $contact['contact_name'], $contact['contact_photo'] ?? '', $contact['contact_title'] ?? '', $contact['contact_id']) ?>><?= escapeHtml($contact['contact_name']) ?></option>
                            <?php }
                        } ?>
                    </select>
                </div>
                <div class="form-text">Only they are emailed about it. A sender who isn't the contact isn't answered or copied in.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Category</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
                    <select class="form-select select2" name="routing_rule_category_id">
                        <option value="0">- Leave as it is -</option>
                        <?= categoryOptionsHtml('Ticket', $category_id ?: null) ?>
                    </select>
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Priority</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-thermometer-half"></i></span>
                    <select class="form-select select2" name="routing_rule_priority">
                        <option value="">- Leave as it is -</option>
                        <?php foreach (TICKET_PRIORITIES as $level) { ?>
                            <option value="<?= $level ?>" <?= $priority === $level ? 'selected' : '' ?><?= selectOptionPriority($level) ?>><?= $level ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Assign to</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                    <select class="form-select select2" name="routing_rule_assigned_to">
                        <option value="0">- Leave as it is -</option>
                        <?php
                        $sql_agents = mysqli_query($mysqli, "SELECT user_id, user_name, user_avatar FROM users WHERE user_type = 1" . serviceAccountsOutSql() . " AND user_status = 1 AND (user_archived_at IS NULL OR user_id = $assigned_to) ORDER BY user_name ASC");
                        while ($agent = mysqli_fetch_assoc($sql_agents)) { ?>
                            <option value="<?= intval($agent['user_id']) ?>" <?= intval($agent['user_id']) === $assigned_to ? 'selected' : '' ?><?= selectOptionUser($agent['user_id'], $agent['user_name'], $agent['user_avatar'] ?? '') ?>><?= escapeHtml($agent['user_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Ticket template</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-life-ring"></i></span>
                    <select class="form-select select2" name="routing_rule_ticket_template_id">
                        <option value="0">- None -</option>
                        <?php
                        $sql_templates = mysqli_query($mysqli, "SELECT ticket_template_id, ticket_template_name FROM ticket_templates WHERE ticket_template_archived_at IS NULL OR ticket_template_id = $template_id ORDER BY ticket_template_name ASC");
                        while ($template = mysqli_fetch_assoc($sql_templates)) { ?>
                            <option value="<?= intval($template['ticket_template_id']) ?>" <?= intval($template['ticket_template_id']) === $template_id ? 'selected' : '' ?>><?= escapeHtml($template['ticket_template_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-text">Its tasks, tags and due time - and its category, priority and agent, where the rule leaves them.</div>
            </div>
            <div class="col-12">
                <label class="form-label" for="routingRuleNote">Why</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-sticky-note"></i></span>
                    <input type="text" class="form-control" id="routingRuleNote" name="routing_rule_note" maxlength="255"
                        value="<?= escapeHtml($row['routing_rule_note'] ?? '') ?>" placeholder="Backup alerts for Kestrel's servers">
                </div>
            </div>
        </div>

    </div>
    <div class="modal-footer">
        <button type="submit" name="<?= $row ? 'edit_routing_rule' : 'add_routing_rule' ?>" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i><?= $row ? 'Save' : 'Add Rule' ?></button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<script>
    (function () {
        // The contacts of the client picked - fetched for it, the list emptied for none
        const form = document.querySelector('[data-routing-rule-form]');
        const client = form && form.querySelector('[data-routing-client]');
        const contact = form && form.querySelector('[data-routing-contact]');
        if (!client || !contact) {
            return;
        }
        let asked = 0;
        client.addEventListener('change', function () {
            const mine = ++asked;
            contact.innerHTML = '';
            contact.add(new Option(client.value !== '0' ? "- The sender, if they're one -" : '- Pick a client first -', '0'));
            contact.value = '0';
            contact.disabled = client.value === '0';
            if (client.value === '0') {
                return;
            }
            itflowGet('/agent/ajax.php', {get_client_contacts: 'true', client_id: client.value}, function (data) {
                if (mine !== asked) {
                    return;
                }
                let contacts = [];
                try {
                    contacts = JSON.parse(data).contacts || [];
                } catch (e) {
                    contacts = [];
                }
                contacts.forEach(function (row) {
                    const option = new Option(row.contact_name, row.contact_id);
                    option.dataset.description = row.contact_title || '';
                    if (row.contact_photo_url) {
                        option.dataset.image = row.contact_photo_url;
                    } else {
                        option.dataset.initials = row.contact_initials;
                        option.dataset.shape = 'circle';
                        option.dataset.tone = row.contact_tone || 'secondary';
                        option.dataset.soft = '1';
                    }
                    contact.add(option);
                });
            });
        });
    })();
</script>

<?php
require_once '../../../includes/modal_footer.php';
