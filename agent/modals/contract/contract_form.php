<?php

/*
 * A contract's fields, in tabs - for contract_add.php and contract_edit.php,
 * which set $form_contract (a contractRow(), or null when new), $form_copy (a
 * contract being copied, or null) and $form_client_id (0 to pick the client
 * here). Agreement: the template it starts from, the client, name, type,
 * contact, owner, and its term - start, length, end, renewal and notice.
 * Cover: support hours, hours included each month and when to tell the
 * owner they run low, rates, net terms and an SLA for each priority.
 * Terms: the agreement's words. Notes: internal. Picking a template fills
 * the fields from it, picking the client fetches its contacts, and the end
 * date follows the start and term until it is changed (js/contract_form.js).
 * The server checks it all again (contractFromInput()).
 */

isset($mysqli) || die("Direct file access is not allowed");

$c = $form_contract ?? $form_copy ?? null;
$c_new = empty($form_contract);
$c_client_id = intval($c['contract_client_id'] ?? $form_client_id);
$c_templates = $c_new ? contractTemplates() : [];
$c_hints = contractDefaultHints(); // what a field left empty falls back to
$c_slas = contractSlaChoices($c ? array_map(function ($part) use ($c) { return intval($c["contract_sla_{$part}_id"]); }, CONTRACT_SLA_PRIORITIES) : []);
$c_value = function ($key, $default = '') use ($c) {
    return $c !== null && array_key_exists("contract_$key", $c) && $c["contract_$key"] !== null ? $c["contract_$key"] : $default;
};
$c_start = $c_new ? date('Y-m-d') : (string) $c_value('start_date');
$c_term = intval($c_value('term_months', 12));
$c_end = $c_new ? contractTermEnd($c_start, $c_term) : (string) $c_value('end_date');
$c_money = function ($value) {
    return $value === '' || $value === null ? '' : number_format(floatval($value), 2, '.', '');
};
$c_hours = function ($value) {
    return floatval($value) > 0 ? rtrim(rtrim(number_format(floatval($value), 2, '.', ''), '0'), '.') : '';
};

// The clients to pick from, and the contacts of the client it is for. With no client yet (New Contract
// from the contracts page) there are none here - they are fetched when one is picked (js/contract_form.js)
$c_clients = [];
$c_contacts = [];
$client_where = $c_client_id ? "client_id = $c_client_id" : "client_archived_at IS NULL" . clientNotLeadSql() . clientScopeSql('clients.client_id');
$sql = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients WHERE $client_where ORDER BY client_name ASC");
while ($row = mysqli_fetch_assoc($sql)) {
    $c_clients[intval($row['client_id'])] = $row;
}
if ($c_client_id && $c_clients) {
    $sql = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_title, contact_photo, contact_client_id, contact_primary, contact_technical FROM contacts
        WHERE contact_client_id = $c_client_id AND (contact_archived_at IS NULL OR contact_id = " . intval($c_value('contact_id', 0)) . ")
        ORDER BY contact_primary DESC, contact_technical DESC, contact_important DESC, contact_name ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $c_contacts[] = $row;
    }
}
$c_contact_id = intval($c_value('contact_id', 0));
if ($c_new && !$c_contact_id && $c_client_id) {
    foreach ($c_contacts as $contact) {
        if (intval($contact['contact_primary']) === 1 && intval($contact['contact_client_id']) === $c_client_id) {
            $c_contact_id = intval($contact['contact_id']);
            break;
        }
    }
}
$c_owner_id = intval($c_value('owner_id', $c_new ? ($session_user_id ?? 0) : 0));
$c_owners = [];
$sql = mysqli_query($mysqli, "SELECT user_id, user_name, user_avatar FROM users WHERE user_type = 1" . serviceAccountsOutSql() . " AND (user_archived_at IS NULL OR user_id = $c_owner_id) ORDER BY user_name ASC");
while ($row = mysqli_fetch_assoc($sql)) {
    $c_owners[intval($row['user_id'])] = $row;
}

// The templates, for filling the fields from one
$c_template_data = [];
foreach ($c_templates as $template_id => $template) {
    $c_template_data[$template_id] = [
        'name' => $template['contract_template_name'], 'type' => $template['contract_template_type'], 'term_months' => intval($template['contract_template_term_months']),
        'auto_renew' => intval($template['contract_template_auto_renew']), 'notice_days' => intval($template['contract_template_notice_days']),
        'rate_standard' => $c_money($template['contract_template_rate_standard']), 'rate_after_hours' => $c_money($template['contract_template_rate_after_hours']),
        'net_terms' => $template['contract_template_net_terms'] === null ? '' : intval($template['contract_template_net_terms']), 'support_hours' => (string) $template['contract_template_support_hours'],
        'details' => documentHtmlPurify((string) $template['contract_template_details']),
        'monthly_hours' => $c_hours($template['contract_template_monthly_hours'] ?? 0), 'hours_alert' => $c_hours($template['contract_template_hours_alert'] ?? 0),
        'unlimited_hours' => intval($template['contract_template_unlimited_hours'] ?? 0),
    ];
    foreach (CONTRACT_SLA_PRIORITIES as $part) {
        $c_template_data[$template_id]["sla_$part"] = intval($template["contract_template_sla_{$part}_id"]);
    }
}
$tab = 'contractTab' . bin2hex(random_bytes(3));

?>

<div data-contract-form>
    <?php if ($c_template_data) { ?>
        <script type="application/json" data-contract-templates><?= json_encode($c_template_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <?php } ?>

    <ul class="nav nav-pills nav-fill flex-nowrap overflow-auto mb-3 itflow-asset-form-tabs" role="tablist">
        <li class="nav-item"><a class="nav-link active" data-bs-toggle="pill" href="#<?= $tab ?>Agreement" role="tab"><i class="fas fa-fw fa-file-contract me-2 d-none d-lg-inline"></i>Agreement</a></li>
        <li class="nav-item"><a class="nav-link" data-bs-toggle="pill" href="#<?= $tab ?>Cover" role="tab"><i class="fas fa-fw fa-shield-alt me-2 d-none d-lg-inline"></i>Cover</a></li>
        <li class="nav-item"><a class="nav-link" data-bs-toggle="pill" href="#<?= $tab ?>Terms" role="tab"><i class="fas fa-fw fa-file-alt me-2 d-none d-lg-inline"></i>Terms</a></li>
        <li class="nav-item"><a class="nav-link" data-bs-toggle="pill" href="#<?= $tab ?>Notes" role="tab"><i class="fas fa-fw fa-sticky-note me-2 d-none d-lg-inline"></i>Notes</a></li>
    </ul>

    <div class="tab-content">

        <div class="tab-pane fade show active" id="<?= $tab ?>Agreement" role="tabpanel">
            <?php if ($c_template_data) { ?>
                <div class="mb-3">
                    <label class="form-label">Start from a template</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-puzzle-piece"></i></span>
                        <select class="form-select select2" name="template_id" data-contract-template>
                            <option value="0">- None -</option>
                            <?php foreach ($c_templates as $template_id => $template) {
                                $template_about = implode(' · ', array_filter([CONTRACT_TYPES[$template['contract_template_type']]['label'] ?? '', contractTermLabel(intval($template['contract_template_term_months']))])); ?>
                                <option value="<?= $template_id ?>"<?= intval($c_value('template_id', 0)) === $template_id ? ' selected' : '' ?><?= selectOptionData(['icon' => 'fas fa-clone', 'description' => $template_about]) ?>><?= escapeHtml($template['contract_template_name']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="form-text">Fills in the type, term, cover and terms from it - change any of them after.</div>
                </div>
            <?php } else { ?>
                <input type="hidden" name="template_id" value="<?= intval($c_value('template_id', 0)) ?>">
                <?php if ($c_new && !empty($session_is_admin)) { ?>
                    <p class="small text-secondary" data-contract-no-templates>
                        <i class="fas fa-fw fa-clone me-1"></i>No contract templates yet - a template fills in the type, term, cover and terms of a new contract.
                        <a href="/admin/contract_templates.php">Make one in Admin &gt; Templates &gt; Contracts</a>
                    </p>
                <?php } ?>
            <?php } ?>

            <?php if (count($c_clients) > 1 || !$c_client_id) { ?>
                <div class="mb-3">
                    <label class="form-label">Client <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                        <select class="form-select select2" name="client_id" required data-contract-client>
                            <option value="">- Select a client -</option>
                            <?php foreach ($c_clients as $client_option_id => $client_option) { ?>
                                <option value="<?= $client_option_id ?>"<?= selectOptionClient($client_option_id, $client_option['client_name'], $client_option['client_abbreviation'] ?? '') ?>><?= escapeHtml($client_option['client_name']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
            <?php } else { ?>
                <input type="hidden" name="client_id" value="<?= $c_client_id ?>" data-contract-client>
            <?php } ?>

            <div class="row g-3 mb-3">
                <div class="col-md-7">
                    <label class="form-label">Name <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                        <input type="text" class="form-control" name="name" maxlength="255" placeholder="Managed Services Agreement" value="<?= escapeHtml($form_copy ? $c_value('name') . ' (copy)' : $c_value('name')) ?>" required<?= $c_new ? ' autofocus' : '' ?> data-contract-field="name">
                    </div>
                </div>
                <div class="col-md-5">
                    <label class="form-label">Type</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
                        <select class="form-select select2" name="type" data-contract-field="type">
                            <?php foreach (CONTRACT_TYPES as $key => $type) { ?>
                                <option value="<?= $key ?>"<?= $c_value('type', 'managed') === $key ? ' selected' : '' ?><?= selectOptionData(['description' => $type['about']]) ?>><?= escapeHtml($type['label']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label">Contact at the client</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-address-card"></i></span>
                        <select class="form-select select2" name="contact_id" data-contract-contact>
                            <option value="0">- None -</option>
                            <?php foreach ($c_contacts as $contact) { ?>
                                <option value="<?= intval($contact['contact_id']) ?>"<?= intval($contact['contact_id']) === $c_contact_id ? ' selected' : '' ?><?= selectOptionContact($c_client_id, $contact['contact_name'], $contact['contact_photo'], contactOptionDescription($contact), $contact['contact_id']) ?>><?= escapeHtml($contact['contact_name']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Owner</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-user-tie"></i></span>
                        <select class="form-select select2" name="owner_id">
                            <option value="0">- Nobody -</option>
                            <?php foreach ($c_owners as $user_id => $owner) { ?>
                                <option value="<?= $user_id ?>"<?= $user_id === $c_owner_id ? ' selected' : '' ?><?= selectOptionUser($user_id, $owner['user_name'], $owner['user_avatar'] ?? '') ?>><?= escapeHtml($owner['user_name']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="form-text">Reminded before it renews or ends.</div>
                </div>
            </div>

            <?php if ($c_new) { ?>
                <div class="mb-3">
                    <label class="form-label">Status</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-info-circle"></i></span>
                        <select class="form-select select2" name="status">
                            <option value="Active">Active - in force from its start date</option>
                            <option value="Draft">Draft - not in force yet</option>
                        </select>
                    </div>
                </div>
            <?php } ?>

            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label class="form-label">Starts</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-calendar-day"></i></span>
                        <input type="date" class="form-control" name="start_date" value="<?= escapeHtml($c_start) ?>" data-contract-start>
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Term</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-history"></i></span>
                        <select class="form-select select2" name="term_months" data-contract-field="term_months" data-contract-term>
                            <?php $terms = CONTRACT_TERMS + ($c_term && !isset(CONTRACT_TERMS[$c_term]) ? [$c_term => contractTermLabel($c_term)] : []);
                            ksort($terms);
                            foreach ($terms as $months => $label) { ?>
                                <option value="<?= $months ?>"<?= $months === $c_term ? ' selected' : '' ?>><?= escapeHtml($label) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Ends</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-calendar-day"></i></span>
                        <input type="date" class="form-control" name="end_date" value="<?= escapeHtml($c_end) ?>" data-contract-end<?= $c_new ? '' : ' data-touched="1"' ?>>
                    </div>
                </div>
            </div>

            <div class="row g-3 align-items-end">
                <div class="col-md-6">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" name="auto_renew" value="1" id="<?= $tab ?>AutoRenew"<?= intval($c_value('auto_renew', 1)) ? ' checked' : '' ?> data-contract-field="auto_renew">
                        <label class="form-check-label" for="<?= $tab ?>AutoRenew">Renews itself for another term</label>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Notice to end it</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-bell"></i></span>
                        <input type="number" class="form-control" name="notice_days" min="0" max="365" value="<?= intval($c_value('notice_days', 30)) ?>" data-contract-field="notice_days">
                        <span class="input-group-text">days</span>
                    </div>
                </div>
            </div>
            <small class="text-secondary d-block mt-2" data-contract-notice-note></small>
        </div>

        <div class="tab-pane fade" id="<?= $tab ?>Cover" role="tabpanel">
            <div class="mb-3">
                <label class="form-label">Support hours</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-clock"></i></span>
                    <input type="text" class="form-control" name="support_hours" maxlength="100" placeholder="Mon-Fri 8am-6pm, emergencies 24/7" value="<?= escapeHtml($c_value('support_hours')) ?>" data-contract-field="support_hours">
                </div>
            </div>
            <?php if (contractHoursReady()) {
                $hours_unlimited = contractUnlimitedReady() && intval($c_value('unlimited_hours', 0));
                // With an after-hours rate of its own, unlimited hours leave out tickets opened outside business hours (contractUnlimitedBillsAfterHours())
                $hours_after_billed = floatval($c_value('rate_after_hours', '')) > 0;
                // The business hours after hours is judged by - Admin > Settings > Tickets > SLAs
                $business_hours = slaBusinessHoursText(); ?>
                <?php if (contractUnlimitedReady()) { ?>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" name="unlimited_hours" value="1" id="<?= $tab ?>Unlimited"<?= $hours_unlimited ? ' checked' : '' ?> data-contract-field="unlimited_hours" data-contract-unlimited>
                        <label class="form-check-label" for="<?= $tab ?>Unlimited">Unlimited support hours</label>
                    </div>
                    <small class="text-secondary d-block mb-3" data-contract-unlimited-on="all"<?= $hours_unlimited && !$hours_after_billed ? '' : ' hidden' ?>>Every billable ticket is covered - after-hours work too - drawn in full, so nothing goes to bill. Put in an After hours rate to bill tickets opened outside business hours<?= $business_hours !== '' ? ' (' . escapeHtml($business_hours) . ')' : '' ?> instead. The client sees Unlimited support hours.</small>
                    <small class="text-secondary d-block mb-3" data-contract-unlimited-on="business"<?= $hours_unlimited && $hours_after_billed ? '' : ' hidden' ?>><?php if ($business_hours !== '') { ?>Tickets opened in business hours - <?= escapeHtml($business_hours) ?>, from Admin > Settings > Tickets > SLAs - are covered, drawn in full. Ones opened outside them bill at the After hours rate. The client sees Unlimited support hours during business hours.<?php } else { ?>No business hours are set in Admin > Settings > Tickets > SLAs, so every ticket counts as opened in them and is covered - the After hours rate never applies.<?php } ?></small>
                <?php } ?>
                <div data-contract-hours-fields<?= $hours_unlimited ? ' hidden' : '' ?>>
                <div class="row g-3 mb-1">
                    <div class="col-md-6">
                        <label class="form-label">Hours included each month</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-hourglass-half"></i></span>
                            <input type="text" inputmode="decimal" class="form-control" name="monthly_hours" placeholder="None" value="<?= escapeHtml($c_hours($c_value('monthly_hours', 0))) ?>" data-contract-field="monthly_hours">
                            <span class="input-group-text">hours</span>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Tell the owner under</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-bell"></i></span>
                            <input type="text" inputmode="decimal" class="form-control" name="hours_alert" placeholder="Don't tell" value="<?= escapeHtml($c_hours($c_value('hours_alert', 0))) ?>" data-contract-field="hours_alert">
                            <span class="input-group-text">hours left</span>
                        </div>
                    </div>
                </div>
                <small class="text-secondary d-block mb-3">Tickets' time is drawn from the hours included each month - for that month only - and from any hours bought on the contract, before it is billed.</small>
                </div>
            <?php } ?>
            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label class="form-label">Hourly rate</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                        <input type="text" inputmode="decimal" class="form-control" name="rate_standard" placeholder="<?= escapeHtml($c_hints['rate']) ?>" data-contract-rate value="<?= escapeHtml($c_money($c_value('rate_standard', ''))) ?>" data-contract-field="rate_standard">
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label">After hours</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-moon"></i></span>
                        <input type="text" inputmode="decimal" class="form-control" name="rate_after_hours" placeholder="<?= escapeHtml(!empty($hours_unlimited) ? 'Covered' : $c_hints['after_hours']) ?>" data-hint="<?= escapeHtml($c_hints['after_hours']) ?>" value="<?= escapeHtml($c_money($c_value('rate_after_hours', ''))) ?>" data-contract-field="rate_after_hours" data-contract-after-hours>
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Net terms</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-calendar"></i></span>
                        <input type="number" class="form-control" name="net_terms" min="0" max="365" placeholder="<?= escapeHtml($c_hints['net_terms']) ?>" value="<?= escapeHtml((string) $c_value('net_terms', '')) ?>" data-contract-field="net_terms">
                        <span class="input-group-text">days</span>
                    </div>
                </div>
            </div>
            <?php // A rate of 0 bills nothing and leaves its tickets in Unbilled Time - Unlimited support hours covers them
            $rate_zero = contractUnlimitedReady() && empty($hours_unlimited) && trim((string) $c_value('rate_standard', '')) !== '' && floatval($c_value('rate_standard', '')) == 0; ?>
            <small class="text-warning-emphasis d-block mb-2" data-contract-zero-rate<?= $rate_zero ? '' : ' hidden' ?>><i class="fas fa-fw fa-info-circle me-1"></i>A rate of 0 bills nothing, but its tickets still wait in Unbilled Time at 0.00 until they go on an invoice. To cover them instead, switch on <strong>Unlimited support hours</strong> above.</small>
            <small class="text-secondary d-block mb-3">While the contract is in force, time bills at these rates - the after-hours one for tickets opened outside business hours - and new invoices are due on these terms. Leave one empty and the default in Admin > Settings > Billing applies - a rate of 0 bills that time at nothing.</small>

            <?php if (!moduleOn('ticketing')) {
                // SLAs are ticketing's - kept as they are while it is switched off (Admin > Settings > Modules)
                foreach (CONTRACT_SLA_PRIORITIES as $priority => $part) { ?>
                    <input type="hidden" name="sla_<?= $part ?>" value="<?= intval($c_value("sla_{$part}_id", 0)) ?>" data-contract-field="sla_<?= $part ?>">
                <?php }
            } else { ?>
            <label class="form-label">SLA by ticket priority</label>
            <?php foreach (CONTRACT_SLA_PRIORITIES as $priority => $part) { ?>
                <div class="input-group mb-2">
                    <span class="input-group-text" style="width: 7rem;"><i class="fas fa-fw fa-stopwatch me-2"></i><?= $priority ?></span>
                    <select class="form-select select2" name="sla_<?= $part ?>" data-contract-field="sla_<?= $part ?>" aria-label="<?= $priority ?> priority SLA">
                        <option value="0"><?= escapeHtml($c_hints['slas'][$priority]) ?></option>
                        <?php foreach ($c_slas as $sla_id => $sla) { ?>
                            <option value="<?= $sla_id ?>"<?= intval($c_value("sla_{$part}_id", 0)) === $sla_id ? ' selected' : '' ?>><?= escapeHtml($sla['sla_name'] . ' - ' . contractSlaTargets($sla)) ?><?= $sla['sla_archived_at'] ? ' (archived)' : '' ?></option>
                        <?php } ?>
                    </select>
                </div>
            <?php } ?>
            <div class="form-text">From Admin > Settings > Tickets > SLAs. While the contract is in force, the client's new tickets get them, and the default for a priority left on the default.</div>
            <?php } ?>
        </div>

        <div class="tab-pane fade" id="<?= $tab ?>Terms" role="tabpanel">
            <textarea class="form-control tinymce" name="details" rows="12" aria-label="Terms" data-contract-field="details"><?= escapeHtml(documentHtmlPurify((string) $c_value('details'))) ?></textarea>
            <?php require $_SERVER['DOCUMENT_ROOT'] . '/includes/contract_placeholders.php'; ?>
        </div>

        <div class="tab-pane fade" id="<?= $tab ?>Notes" role="tabpanel">
            <div class="input-group">
                <span class="input-group-text align-items-start pt-2"><i class="fas fa-fw fa-sticky-note"></i></span>
                <textarea class="form-control" name="notes" rows="8" maxlength="10000" placeholder="For your team - what was agreed, who to talk to about renewing"><?= escapeHtml($c_value('notes')) ?></textarea>
            </div>
            <div class="form-text">Only agents see these.</div>
        </div>
    </div>
</div>

<script src="<?= staticFileUrl('/js/contract_form.js') ?>"></script>
