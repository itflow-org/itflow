<?php

/*
 * Client overview.
 *
 * Who the client is and how to reach them, what needs attention, then the
 * technical side (tickets, notes, contacts, favourites, schedule, projects,
 * services, renewals, assets) and the financial side (balance, payments,
 * recurring, unbilled work, open invoices). Each part shows to agents whose
 * role can read it.
 *
 * The figures come from functions/client_overview.php; the chart is drawn by
 * js/client_overview.js, which also saves the quick notes. While the client
 * is being onboarded (functions/client_onboarding.php), a card at the top
 * shows how far it has got.
 */

// This page draws its own client header, with the same actions menu
$client_top_head_skip = true;

require_once "includes/inc_all_client.php";

$access = clientOverviewAccess($client_id);
$renewals = $access['docs'] ? clientOverviewRenewals($client_id) : null;
$attention = clientOverviewAttention($client_id, $access, $renewals);
$open_tickets = $access['tickets'] ? clientOverviewOpenTickets($client_id) : null;
$open_projects = $access['tickets'] ? clientOverviewProjects($client_id) : null;
$client_services = $access['docs'] ? clientOverviewServices($client_id) : null;
$overview_contacts = clientOverviewContacts($client_id);
$favorites = clientOverviewFavorites($client_id, $access);
$upcoming = clientOverviewUpcoming($client_id, $access);
$asset_summary = $access['docs'] ? clientOverviewAssets($client_id) : null;
$rmm_summary = $access['docs'] ? rmmClientSummary($client_id) : null;
$shared_items = $access['docs'] ? clientOverviewSharedItems($client_id) : [];
// Shared Links opens from that card (no longer the client menu) - so it shows, if empty, once the client has had any
$shares_any = !$shared_items && $access['docs'] && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM shared_items WHERE item_client_id = " . intval($client_id)
    . " AND item_type IN (" . shareVisibleTypesSql() . ") LIMIT 1"));
$activity = clientOverviewActivity($client_id);
$money = $access['financial'] ? clientOverviewMoney($client_id, $balance, $recurring_monthly) : null;
$open_invoices = $access['sales'] ? clientOverviewOpenInvoices($client_id) : null;
$onboarding = $client_archived_at ? null : clientOnboardingCard($client_id);
$recurring_invoices = $access['sales'] ? clientOverviewRecurringInvoices($client_id) : null;

$chart_data = [];
if ($access['financial']) {
    $chart_data['monthly'] = clientOverviewMonthly($client_id);
    $chart_data['currency'] = $client_currency_code ?: $session_company_currency;
}

$priority_colors = ['Urgent' => 'dark', 'High' => 'danger', 'Medium' => 'warning', 'Low' => 'info'];
$tone_text = ['danger' => 'text-danger-emphasis', 'warning' => 'text-warning-emphasis', 'info' => 'text-info-emphasis', 'secondary' => 'text-body'];
$money_format = function ($amount) use ($currency_format, $client_currency_code, $session_company_currency) {
    return billingMoney(floatval($amount), $client_currency_code ?: $session_company_currency);
};

?>

<div class="itflow-dash itflow-ov">

    <!-- Who this is -->
    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-start gap-3">
                <span class="itflow-client-avatar itflow-client-avatar-lg text-bg-<?= $client_initials_tone ?>" aria-hidden="true"><?= $client_initials ?></span>
                <div class="flex-grow-1 overflow-hidden itflow-ov-hero-name">
                    <h1 class="itflow-dash-greeting mb-1">
                        <?= $client_name ?>
                        <?php if ($client_is_own) { ?><span class="fs-6"><span class="badge rounded-pill text-bg-primary align-middle fw-normal ms-1" title="Your own company's client record, set in Admin &gt; Settings &gt; Company details - it isn't billed">Your company</span></span><?php } ?>
                        <?php if ($client_is_lead) { ?><span class="fs-6"><span class="badge rounded-pill text-bg-info align-middle fw-normal ms-1">Lead</span></span><?php } ?>
                        <?php if ($client_archived_at) { ?><span class="fs-6"><span class="badge rounded-pill text-bg-secondary align-middle fw-normal ms-1">Archived</span></span><?php } ?>
                        <?php if (!empty($config_module_enable_accounting) && !$client_is_own && ($ov_tax = taxClient($client_id))['exempt']) { ?>
                            <span class="fs-6"><span class="badge rounded-pill align-middle fw-normal ms-1 <?= $ov_tax['expired'] ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' ?>" title="<?= escapeHtml(taxExemptText($ov_tax)) ?>"><?= $ov_tax['expired'] ? 'Tax exempt - certificate expired' : 'Tax exempt' ?></span></span>
                        <?php } ?>
                    </h1>
                    <div class="d-flex flex-wrap align-items-center gap-1">
                        <?php if ($client_type) { ?>
                            <span class="text-body-secondary me-2"><?= $client_type ?></span>
                        <?php } ?>
                        <?= tagPills('client', $client_id, $client_tags) ?>
                    </div>
                </div>
                <div class="d-flex gap-2 ms-auto itflow-ov-hero-actions">
                    <?php if (aiReady('General')) { ?>
                        <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-url="modals/client/client_briefing.php?client_id=<?= $client_id ?>" data-modal-size="lg" title="How things stand with them, by AI - before a call, a visit or a quarterly review">
                            <i class="fas fa-magic"></i><span class="d-none d-sm-inline ms-2">Briefing</span>
                        </button>
                    <?php } ?>
                    <?php if ($access['add_ticket'] && !$client_archived_at) { ?>
                        <button type="button" class="btn btn-primary ajax-modal" data-modal-url="modals/ticket/ticket_add.php?client_id=<?= $client_id ?>" data-modal-size="lg">
                            <i class="fas fa-plus me-2"></i>New Ticket
                        </button>
                    <?php } ?>
                    <?php if ($access['edit']) { ?>
                        <div class="dropdown dropstart">
                            <button class="btn btn-outline-secondary" title="More actions" type="button" data-bs-toggle="dropdown">
                                <i class="fas fa-fw fa-ellipsis-v"></i>
                            </button>
                            <?php require 'includes/client_actions_menu.php'; ?>
                        </div>
                    <?php } ?>
                </div>
            </div>
        </div>
        <div class="card-body border-top">
            <div class="row g-3">
                <?php require 'includes/client_details.php'; ?>
            </div>
        </div>
    </div>

    <?php if ($onboarding) {
        $ob_progress = $onboarding['progress'];
        $ob_next = $onboarding['steps'][$ob_progress['next']]; ?>
        <section class="card itflow-gs-card mb-4" aria-labelledby="ovOnboarding" data-co-card>
            <div class="card-body">
                <div class="d-flex align-items-start gap-3">
                    <span class="itflow-gs-card-icon" aria-hidden="true"><i class="fas fa-route"></i></span>
                    <div class="min-w-0 flex-grow-1">
                        <h2 id="ovOnboarding" class="h6 fw-semibold mb-1">Finish onboarding <span class="text-body-secondary fw-normal">· <?= $ob_progress['done'] ?> of <?= $ob_progress['total'] ?></span></h2>
                        <div class="progress itflow-gs-progress mb-2" role="progressbar" aria-label="How far onboarding has got" aria-valuenow="<?= $ob_progress['done'] ?>" aria-valuemin="0" aria-valuemax="<?= $ob_progress['total'] ?>">
                            <div class="progress-bar" style="width: <?= round($ob_progress['done'] * 100 / max(1, $ob_progress['total'])) ?>%"></div>
                        </div>
                        <div class="small text-body-secondary">Next: <strong class="text-body"><?= escapeHtml($ob_next['title']) ?></strong> - <?= escapeHtml($ob_next['status']) ?></div>
                    </div>
                    <form action="post.php" method="post" class="m-0 flex-shrink-0">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <input type="hidden" name="client_id" value="<?= $client_id ?>">
                        <button type="submit" name="client_onboarding_dismiss" value="1" class="btn-close" aria-label="Don't show this here" title="Don't show this here - Onboarding stays in the client's menu" data-co-card-dismiss></button>
                    </form>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                    <ul class="list-unstyled d-flex flex-wrap gap-1 mb-0 me-auto">
                        <?php foreach ($onboarding['steps'] as $ob_key => $ob_step) {
                            $ob_state = $ob_step['done'] ? 'done' : ($ob_step['skipped'] ? 'skipped' : 'todo'); ?>
                            <li>
                                <a href="<?= clientOnboardingUrl($client_id, $ob_key) ?>" class="itflow-gs-chip is-<?= $ob_state ?>" data-co-card-step="<?= $ob_key ?>" title="<?= escapeHtml($ob_step['title'] . ' - ' . $ob_step['status']) ?>">
                                    <i class="fas fa-fw <?= $ob_state === 'done' ? 'fa-check' : ($ob_state === 'skipped' ? 'fa-minus' : $ob_step['icon']) ?>"></i><?= escapeHtml($ob_step['label']) ?>
                                </a>
                            </li>
                        <?php } ?>
                    </ul>
                    <a href="<?= clientOnboardingUrl($client_id, $ob_progress['next']) ?>" class="btn btn-primary btn-sm" data-co-card-continue>Carry On<i class="fas fa-arrow-right ms-2"></i></a>
                </div>
            </div>
        </section>
    <?php } ?>

    <?php if ($attention) { ?>
        <section class="mb-4" aria-labelledby="ovAttention">
            <h2 id="ovAttention" class="itflow-dash-section mb-2">Needs attention</h2>
            <div class="card mb-0 overflow-hidden">
                <div class="itflow-dash-rail">
                    <?php foreach ($attention as $item) {
                        $tone = $item['tone']; ?>
                        <a href="<?= escapeHtml($item['url']) ?>" class="itflow-dash-rail-item" style="--itflow-dash-tone: var(--bs-<?= $tone ?>)">
                            <span class="itflow-dash-rail-count <?= $tone_text[$tone] ?? 'text-body' ?>"><?= number_format(intval($item['count'])) ?></span>
                            <span class="itflow-dash-rail-label"><i class="fas fa-fw fa-<?= $item['icon'] ?> <?= $tone_text[$tone] ?? '' ?>" aria-hidden="true"></i><?= escapeHtml($item['label']) ?></span>
                            <?php if (!empty($item['detail'])) { ?><span class="itflow-dash-rail-detail"><?= escapeHtml($item['detail']) ?></span><?php } ?>
                        </a>
                    <?php } ?>
                </div>
            </div>
        </section>
    <?php } ?>

    <h2 class="itflow-dash-section mb-2">Technical</h2>

    <div class="row g-3 mb-3">
        <?php if ($open_tickets !== null) { ?>
            <div class="col-xl-8">
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex flex-wrap align-items-center gap-2">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-life-ring text-secondary me-2"></i>Open tickets</h3>
                        <span class="small text-body-secondary"><?= $open_tickets['opened_30'] ?> opened, <?= $open_tickets['resolved_30'] ?> resolved in the last 30 days</span>
                        <?php if ($open_tickets['total']) { ?><a class="small ms-2" href="tickets.php?client_id=<?= $client_id ?>">View all <?= $open_tickets['total'] ?></a><?php } ?>
                    </div>
                    <?php if ($open_tickets['tickets']) { ?>
                        <div class="list-group list-group-flush itflow-dash-mine">
                            <?php foreach ($open_tickets['tickets'] as $ticket) {
                                $last_activity = $ticket['ticket_updated_at'] ?: $ticket['ticket_created_at'];
                                $ticket_who = trim(implode(', ', array_filter([$ticket['contact_name'], $ticket['user_name'] ? 'assigned to ' . $ticket['user_name'] : 'unassigned'])));
                                ?>
                                <a href="<?= escapeHtml(ticketUrl($ticket['ticket_id'], $ticket['ticket_client_id'])) ?>" class="list-group-item list-group-item-action py-2">
                                    <span class="itflow-dash-dot bg-<?= $priority_colors[$ticket['ticket_priority']] ?? 'secondary' ?>" title="<?= escapeHtml($ticket['ticket_priority']) ?> priority"></span>
                                    <span class="overflow-hidden">
                                        <span class="d-block text-truncate"><span class="small text-body-secondary me-2"><?= escapeHtml($ticket['ticket_prefix'] . $ticket['ticket_number']) ?></span><?= escapeHtml($ticket['ticket_subject']) ?></span>
                                        <span class="d-block small text-body-secondary text-truncate"><?= escapeHtml(ucfirst($ticket_who)) ?></span>
                                    </span>
                                    <span class="itflow-dash-mine-cell"><?php if ($ticket['sla_breached']) { ?><span class="badge rounded-pill text-bg-danger" title="Past SLA"><i class="fas fa-stopwatch me-1" aria-hidden="true"></i>SLA</span><?php } ?></span>
                                    <span class="itflow-dash-mine-cell d-none d-sm-flex"><?= ticketStatusHtml($ticket['ticket_status_name'], $ticket['ticket_status_color'], 'detail') ?></span>
                                    <span class="itflow-dash-mine-cell justify-content-end small text-body-secondary text-nowrap d-none d-md-flex" title="Last activity <?= escapeHtml($last_activity) ?>"><?= escapeHtml(timeAgo($last_activity)) ?></span>
                                </a>
                            <?php } ?>
                        </div>
                    <?php } else { ?>
                        <div class="card-body text-center text-body-secondary py-5">
                            <i class="fas fa-check-circle fa-2x mb-2 d-block text-success" aria-hidden="true"></i>
                            No open tickets.
                        </div>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>

        <div class="<?= $open_tickets !== null ? 'col-xl-4' : 'col-md-6 col-xl-4' ?>">
            <div class="card h-100 mb-0">
                <div class="card-header d-flex align-items-center">
                    <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-pen text-secondary me-2"></i>Quick notes</h3>
                    <span class="small text-body-secondary" data-notes-status><?= $access['edit'] ? 'Saves when you click away' : '' ?></span>
                </div>
                <div class="card-body pt-2 d-flex">
                    <textarea class="form-control itflow-ov-notes" id="clientNotes" rows="8" placeholder="<?= $access['edit'] ? 'Gate codes, quirks, who to ask for - anything the next person should know' : 'No notes' ?>"
                        data-client-id="<?= $client_id ?>" data-csrf="<?= $_SESSION['csrf_token'] ?>" aria-label="Quick notes" <?= $access['edit'] ? '' : 'readonly' ?>><?= $client_notes ?></textarea>
                </div>
            </div>
        </div>

        <div class="col-md-6 col-xl-4">
            <div class="card h-100 mb-0">
                <div class="card-header d-flex align-items-center">
                    <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-address-book text-secondary me-2"></i>Key contacts</h3>
                    <a class="small" href="contacts.php?client_id=<?= $client_id ?>">All contacts</a>
                </div>
                <?php if ($overview_contacts) { ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($overview_contacts as $person) {
                            $person_id = intval($person['contact_id']);
                            $person_name = escapeHtml($person['contact_name']);
                            $person_phone = escapeHtml(formatPhoneNumber($person['contact_phone'], $person['contact_phone_country_code']));
                            $person_mobile = escapeHtml(formatPhoneNumber($person['contact_mobile'], $person['contact_mobile_country_code']));
                            $person_email = escapeHtml($person['contact_email']);
                            ?>
                            <div class="list-group-item d-flex gap-3 py-2">
                                <?= contactAvatar($client_id, $person_id, $person['contact_name'], $person['contact_photo']) ?>
                                <div class="overflow-hidden flex-grow-1">
                                    <a class="ajax-modal fw-semibold" href="#" data-modal-url="modals/contact/contact.php?client_id=<?= $client_id ?>&id=<?= $person_id ?>" data-modal-size="lg"><?= $person_name ?></a>
                                    <span class="ms-1"><?= contactFlagPills($person, false) ?></span>
                                    <?php if ($person['contact_title']) { ?><div class="small text-body-secondary text-truncate"><?= escapeHtml($person['contact_title']) ?></div><?php } ?>
                                    <div class="small d-flex flex-wrap column-gap-3">
                                        <?php if ($person_phone) { ?><a class="text-reset text-decoration-none text-nowrap" href="tel:<?= escapeHtml(phoneDialNumber($person['contact_phone'], $person['contact_phone_country_code'])) ?>"><i class="fas fa-fw fa-phone text-body-secondary me-1" aria-hidden="true"></i><?= $person_phone ?><?= $person['contact_extension'] ? ' x' . escapeHtml($person['contact_extension']) : '' ?></a><?php } ?>
                                        <?php if ($person_mobile) { ?><a class="text-reset text-decoration-none text-nowrap" href="tel:<?= escapeHtml(phoneDialNumber($person['contact_mobile'], $person['contact_mobile_country_code'])) ?>"><i class="fas fa-fw fa-mobile-alt text-body-secondary me-1" aria-hidden="true"></i><?= $person_mobile ?></a><?php } ?>
                                    </div>
                                    <?php if ($person_email) { ?>
                                        <div class="small d-flex align-items-center">
                                            <a class="text-reset text-decoration-none text-truncate" href="mailto:<?= $person_email ?>"><i class="far fa-fw fa-envelope text-body-secondary me-1" aria-hidden="true"></i><?= $person_email ?></a>
                                            <button type="button" class="itflow-copy clipboardjs" title="Copy email" data-clipboard-text="<?= $person_email ?>"><i class="far fa-copy"></i></button>
                                        </div>
                                    <?php } ?>
                                </div>
                            </div>
                        <?php } ?>
                    </div>
                <?php } else { ?>
                    <div class="card-body text-center text-body-secondary py-4 small">
                        Mark contacts as primary, billing, technical or important and they show here.
                    </div>
                <?php } ?>
            </div>
        </div>

        <?php if ($favorites['assets'] || $favorites['licenses'] || $favorites['credentials'] || $favorites['documents']) { ?>
            <div class="col-md-6 col-xl-4">
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-star text-secondary me-2"></i>Favorites</h3>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($favorites['documents'] as $favorite_document) { ?>
                            <div class="list-group-item d-flex align-items-center gap-2 py-2">
                                <i class="fas fa-fw fa-file-alt text-body-secondary" title="Document"></i>
                                <span class="flex-grow-1 overflow-hidden">
                                    <a class="d-block text-truncate" href="document.php?client_id=<?= $client_id ?>&document_id=<?= intval($favorite_document['document_id']) ?>"><?= escapeHtml($favorite_document['document_name']) ?></a>
                                    <?php if ($favorite_document['document_description'] !== '' && $favorite_document['document_description'] !== null) { ?>
                                        <span class="d-block small text-body-secondary text-truncate"><?= escapeHtml($favorite_document['document_description']) ?></span>
                                    <?php } ?>
                                </span>
                            </div>
                        <?php } ?>
                        <?php foreach ($favorites['assets'] as $asset) {
                            $asset_ip = escapeHtml($asset['interface_ip']); ?>
                            <div class="list-group-item d-flex align-items-center gap-2 py-2">
                                <i class="fas fa-fw fa-<?= getAssetIcon($asset['asset_type']) ?> text-body-secondary" title="<?= escapeHtml($asset['asset_type']) ?>"></i>
                                <span class="flex-grow-1 overflow-hidden">
                                    <a class="ajax-modal d-block text-truncate" href="#" data-modal-url="modals/asset/asset.php?id=<?= intval($asset['asset_id']) ?>" data-modal-size="lg"><?= escapeHtml($asset['asset_name']) ?></a>
                                    <span class="d-block small text-body-secondary text-truncate"><?= escapeHtml(trim($asset['asset_make'] . ' ' . $asset['asset_model'])) ?></span>
                                </span>
                                <?php if ($asset_ip) { ?>
                                    <span class="small text-nowrap"><?= $asset_ip ?><button type="button" class="itflow-copy clipboardjs" title="Copy IP" data-clipboard-text="<?= $asset_ip ?>"><i class="far fa-copy"></i></button></span>
                                <?php } ?>
                            </div>
                        <?php } ?>
                        <?php foreach ($favorites['licenses'] as $favorite_license) {
                            $favorite_renewal = softwareRenewal($favorite_license['software_expire']); ?>
                            <div class="list-group-item d-flex align-items-center gap-2 py-2">
                                <i class="fas fa-fw <?= softwareTypeStyle($favorite_license['software_type'])['icon'] ?> text-body-secondary" title="License"></i>
                                <span class="flex-grow-1 overflow-hidden">
                                    <a class="ajax-modal d-block text-truncate" href="#" data-modal-url="modals/software/software.php?id=<?= intval($favorite_license['software_id']) ?>" data-modal-size="lg"><?= escapeHtml($favorite_license['software_name']) ?></a>
                                    <span class="d-block small text-truncate text-<?= $favorite_renewal && $favorite_renewal['state'] !== 'active' ? $favorite_renewal['tone'] . '-emphasis' : 'body-secondary' ?>"><?= escapeHtml(implode(' · ', array_filter([$favorite_license['software_license_type'], $favorite_renewal ? $favorite_renewal['text'] : '']))) ?></span>
                                </span>
                                <?php if ($favorite_license['software_key']) { ?>
                                    <span class="small text-nowrap"><?= softwareKeyHtml($favorite_license['software_key']) ?></span>
                                <?php } ?>
                            </div>
                        <?php } ?>
                        <?php foreach ($favorites['credentials'] as $credential) {
                            $credential_id = intval($credential['credential_id']);
                            $credential_username = credentialUsername($credential);
                            ?>
                            <div class="list-group-item d-flex align-items-center gap-2 py-2">
                                <?= credentialTile($credential, 'sm') ?>
                                <span class="flex-grow-1 min-w-0">
                                    <a class="ajax-modal d-block text-truncate" href="#" data-modal-url="modals/credential/credential.php?id=<?= $credential_id ?>"><?= escapeHtml($credential['credential_name']) ?></a>
                                    <span class="d-flex flex-wrap align-items-center column-gap-3 row-gap-1 small text-body-secondary">
                                        <?php if ($credential_username !== '') { ?>
                                            <span class="d-inline-flex align-items-center min-w-0"><?= credentialUsernameHtml($credential_username) ?></span>
                                        <?php } ?>
                                        <?= credentialSecretHtml($credential) ?>
                                    </span>
                                </span>
                            </div>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if ($upcoming) { ?>
            <div class="col-md-6 col-xl-4">
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-calendar-alt text-secondary me-2"></i>Coming up <span class="small text-body-secondary fw-normal ms-1">14 days</span></h3>
                        <?php if (moduleOn('calendar')) { ?><a class="small" href="calendar.php?client_id=<?= $client_id ?>">Calendar</a><?php } ?>
                    </div>
                    <div class="itflow-dash-schedule">
                        <?php
                        $upcoming_day = null;
                        foreach (array_slice($upcoming, 0, 10) as $item) {
                            $item_day = dashboardDayLabel($item['when']);
                            if ($item_day !== $upcoming_day) {
                                $upcoming_day = $item_day; ?>
                                <div class="itflow-dash-schedule-day"><?= escapeHtml($item_day) ?></div>
                            <?php } ?>
                            <a class="itflow-dash-schedule-item<?= !empty($item['modal']) ? ' ajax-modal' : '' ?>" href="<?= escapeHtml($item['url']) ?>"<?php if (!empty($item['modal'])) { ?> data-modal-size="lg" data-modal-url="<?= escapeHtml($item['modal']) ?>"<?php } ?>>
                                <span class="itflow-dash-schedule-time"><?= $item['all_day'] ? 'All day' : escapeHtml(date('g:i A', strtotime($item['when']))) ?></span>
                                <span class="itflow-dash-schedule-mark bg-<?= ['ticket' => 'primary', 'recurring' => 'info', 'event' => 'success', 'project' => 'warning', 'service' => 'secondary'][$item['kind']] ?>"></span>
                                <span class="flex-grow-1 overflow-hidden">
                                    <span class="d-block text-truncate"><?php if ($item['ref']) { ?><span class="small text-body-secondary me-2"><?= escapeHtml($item['ref']) ?></span><?php } ?><?= escapeHtml($item['title']) ?></span>
                                    <?php if ($item['detail']) { ?><span class="d-block small text-body-secondary text-truncate"><?= escapeHtml($item['detail']) ?></span><?php } ?>
                                </span>
                            </a>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if ($open_projects && $open_projects['total']) { ?>
            <div class="col-md-6 col-xl-4">
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-project-diagram text-secondary me-2"></i>Projects</h3>
                        <a class="small" href="projects.php?client_id=<?= $client_id ?>">View all <?= $open_projects['total'] ?></a>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($open_projects['projects'] as $project_id => $project) {
                            $project_stats = $open_projects['stats'][$project_id]; ?>
                            <a href="<?= escapeHtml(projectUrl($project_id, $project['project_client_id'])) ?>" class="list-group-item list-group-item-action py-2">
                                <span class="d-flex align-items-center gap-2">
                                    <span class="flex-grow-1 text-truncate"><span class="small text-body-secondary me-2"><?= escapeHtml(projectReference($project)) ?></span><?= escapeHtml($project['project_name']) ?></span>
                                    <?= projectDuePill($project) ?>
                                </span>
                                <div class="mt-1 small text-body-secondary"><?= projectProgressHtml($project_stats) ?></div>
                            </a>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if ($client_services && $client_services['total']) { ?>
            <div class="col-md-6 col-xl-4">
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-stream text-secondary me-2"></i>Services</h3>
                        <a class="small" href="services.php?client_id=<?= $client_id ?>">View all <?= $client_services['total'] ?></a>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($client_services['services'] as $service_id => $service) {
                            $service_issues = $client_services['issues'][$service_id];
                            $service_review = serviceReview($service);
                            $service_danger = in_array('danger', array_column($service_issues, 'tone'), true); ?>
                            <a href="<?= escapeHtml(serviceUrl($service_id, $client_id)) ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-2 py-2">
                                <?= serviceTile($service['service_category'], 'sm') ?>
                                <span class="flex-grow-1 overflow-hidden">
                                    <span class="d-block text-truncate"><?= escapeHtml($service['service_name']) ?></span>
                                    <span class="d-block small text-truncate <?= $service_issues ? ($service_danger ? 'text-danger-emphasis' : 'text-warning-emphasis') : 'text-body-secondary' ?>">
                                        <?php if ($service_issues) { ?>
                                            <i class="fas fa-exclamation-triangle me-1"></i><?= escapeHtml($service_issues[0]['text']) ?>
                                        <?php } else { ?>
                                            <?= escapeHtml($service['service_category'] ?: $service['service_importance'] . ' importance') ?><?= in_array($service_review['state'], ['overdue', 'soon'], true) ? ' · ' . escapeHtml(lcfirst($service_review['text'])) : '' ?>
                                        <?php } ?>
                                    </span>
                                </span>
                                <?php if ($service['service_importance'] === 'High') { ?><?= serviceImportancePill('High') ?><?php } ?>
                            </a>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if ($renewals !== null) { ?>
            <div class="col-md-6 col-xl-4" id="clientRenewals">
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-sync-alt text-secondary me-2"></i>Renewals</h3>
                        <span class="small text-body-secondary">Expired or due in <?= $renewals['days'] ?> days</span>
                    </div>
                    <?php if ($renewals['items']) { ?>
                        <div class="list-group list-group-flush">
                            <?php foreach (array_slice($renewals['items'], 0, 8) as $item) {
                                $expired = $item['days'] < 0;
                                $when = $item['days'] === 0 ? 'Today' : ($expired ? 'Expired ' . timeAgo($item['date']) : 'In ' . preg_replace('/^in /', '', timeAgo($item['date'])));
                                ?>
                                <a href="<?= escapeHtml($item['url']) ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-2 py-2">
                                    <i class="fas fa-fw fa-<?= $item['icon'] ?> text-body-secondary" aria-hidden="true"></i>
                                    <span class="flex-grow-1 overflow-hidden">
                                        <span class="d-block text-truncate"><?= escapeHtml($item['name']) ?></span>
                                        <span class="d-block small text-body-secondary"><?= $item['label'] ?></span>
                                    </span>
                                    <span class="small text-nowrap text-end <?= $expired ? 'text-danger-emphasis' : 'text-warning-emphasis' ?>" title="<?= escapeHtml(date('M j, Y', strtotime($item['date']))) ?>"><?= escapeHtml($when) ?></span>
                                </a>
                            <?php } ?>
                        </div>
                        <?php if (count($renewals['items']) > 8) { ?>
                            <div class="card-footer small text-body-secondary py-2"><?= count($renewals['items']) - 8 ?> more not shown</div>
                        <?php } ?>
                    <?php } else { ?>
                        <div class="card-body text-center text-body-secondary py-4">
                            <i class="fas fa-check-circle fa-2x mb-2 d-block text-success" aria-hidden="true"></i>
                            Nothing expired or due in the next <?= $renewals['days'] ?> days.
                        </div>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>

        <?php if ($asset_summary !== null && $asset_summary['total']) { ?>
            <div class="col-md-6 col-xl-4">
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-desktop text-secondary me-2"></i>Assets</h3>
                        <a class="small" href="assets.php?client_id=<?= $client_id ?>">View all <?= $asset_summary['total'] ?></a>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($asset_summary['groups'] as $group_key => $group) {
                            if (!$group['count']) {
                                continue;
                            } ?>
                            <a href="assets.php?client_id=<?= $client_id ?>&type=<?= $group_key ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-2 py-2">
                                <i class="fas fa-fw fa-<?= $group['icon'] ?> text-body-secondary" aria-hidden="true"></i>
                                <span class="flex-grow-1"><?= $group['label'] ?></span>
                                <span class="fw-semibold"><?= $group['count'] ?></span>
                            </a>
                        <?php } ?>
                    </div>
                    <div class="card-footer small text-body-secondary py-2">
                        Warranty: <?= $asset_summary['warranty_active'] ?> covered<?php if ($asset_summary['warranty_expired']) { ?>, <span class="text-danger-emphasis"><?= $asset_summary['warranty_expired'] ?> expired</span><?php } ?><?php if ($asset_summary['warranty_unknown']) { ?>, <?= $asset_summary['warranty_unknown'] ?> not recorded<?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if ($rmm_summary) {
            $rmm_title = rmmListLabel('rmm') === 'an RMM' ? 'RMM' : rmmListLabel('rmm');
            $rmm_rows = [
                'online' => ['Online', 'fa-circle', 'success'], 'offline' => ['Offline', 'fa-circle', 'secondary'], 'overdue' => ['Overdue', 'fa-circle', 'danger'],
                'reboot' => ['Need a reboot', 'fa-redo-alt', 'warning'], 'patches' => ['Patches waiting', 'fa-download', 'warning'], 'checks' => ['Checks failing', 'fa-exclamation-triangle', 'danger'],
            ]; ?>
            <div class="col-md-6 col-xl-4" data-rmm-summary>
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-laptop-medical text-secondary me-2"></i><?= escapeHtml($rmm_title) ?></h3>
                        <a class="small" href="assets.php?client_id=<?= $client_id ?>&rmm=any">View all <?= $rmm_summary['total'] ?></a>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($rmm_rows as $rmm_key => [$rmm_label, $rmm_icon, $rmm_tone]) {
                            if (!$rmm_summary[$rmm_key]) {
                                continue;
                            } ?>
                            <a href="assets.php?client_id=<?= $client_id ?>&rmm=<?= $rmm_key ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-2 py-2" data-rmm-summary-row="<?= $rmm_key ?>">
                                <i class="fas fa-fw <?= $rmm_icon ?> text-<?= $rmm_tone ?>" aria-hidden="true"></i>
                                <span class="flex-grow-1"><?= $rmm_label ?></span>
                                <span class="fw-semibold"><?= $rmm_summary[$rmm_key] ?></span>
                            </a>
                        <?php } ?>
                    </div>
                    <div class="card-footer small text-body-secondary py-2" title="<?= escapeHtml((string) $rmm_summary['synced_at']) ?>">
                        As <?= escapeHtml($rmm_title) ?> said <span title="<?= formatDateTime($rmm_summary['synced_at']) ?>"><?= escapeHtml(timeAgo($rmm_summary['synced_at'])) ?></span>
                    </div>
                </div>
            </div>
        <?php } ?>

        <?php if ($shared_items || $shares_any) { ?>
            <div class="col-md-6 col-xl-4">
                <div class="card h-100 mb-0">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-share-alt text-secondary me-2"></i>Shared links</h3>
                        <a class="small" href="shares.php?client_id=<?= $client_id ?>">All shared links</a>
                    </div>
                    <?php if (!$shared_items) { ?>
                        <div class="card-body small text-body-secondary">No links open now.</div>
                    <?php } ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($shared_items as $item) {
                            $item_related_id = intval($item['item_related_id']);
                            $item_label = escapeHtml(shareName($item));
                            $item_type_info = shareTypes()[$item['item_type']] ?? ['label' => $item['item_type'], 'icon' => 'fa-share-alt'];
                            // Documents and files look and open as they do everywhere else
                            if ($item['item_type'] === 'Document' && $item['item_name']) {
                                $item_tile = documentTile('sm');
                            } elseif ($item['item_type'] === 'File' && $item['file_ext']) {
                                $item_tile = fileTypeTile($item['file_ext'], 'sm');
                            } elseif ($item['item_type'] === 'Credential' && $item['credential_uri'] !== null) {
                                $item_tile = credentialTile(['credential_name' => $item['item_name'], 'credential_uri' => $item['credential_uri'], 'credential_description' => $item['credential_description']], 'sm');
                            } else {
                                $item_tile = '<span class="itflow-link-icon" title="' . escapeHtml($item_type_info['label']) . '" aria-hidden="true"><i class="fas fa-fw ' . $item_type_info['icon'] . '"></i></span>';
                            }
                            $item_received = $item['item_type'] === 'Request' && $item['item_received_at'];
                            ?>
                            <div class="list-group-item d-flex align-items-center gap-2 py-2">
                                <?= $item_tile ?>
                                <span class="flex-grow-1 overflow-hidden">
                                    <a class="d-block text-truncate ajax-modal" href="#" data-modal-url="modals/share/share.php?id=<?= intval($item['item_id']) ?>"><?= $item_label ?></a>
                                    <span class="d-block small text-body-secondary text-truncate">
                                        <?php if ($item_received) { ?>
                                            <span class="text-warning-emphasis"><i class="fas fa-inbox me-1"></i>Sent back <span title="<?= formatDateTime($item['item_received_at']) ?>"><?= escapeHtml(timeAgo($item['item_received_at'])) ?></span> - save it</span>
                                        <?php } else { ?>
                                            <?= escapeHtml(ucfirst(($item['item_recipient'] ? $item['item_recipient'] . ', ' : '') . strtolower(shareViewsText($item)))) ?>, expires <span title="<?= formatDateTime($item['item_expire_at']) ?>"><?= timeAgo($item['item_expire_at']) ?></span>
                                        <?php } ?>
                                    </span>
                                </span>
                                <?php if (!$item_received && shareCanMake($item['item_type'])) { ?><a class="btn btn-sm btn-link text-danger confirm-link" data-confirm-title="Turn off this link?" href="post.php?share_revoke=<?= intval($item['item_id']) ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Turn off this link"><i class="fas fa-fw fa-unlink" aria-hidden="true"></i></a><?php } ?>
                            </div>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>

        <div class="col-md-6 col-xl-4">
            <div class="card h-100 mb-0">
                <div class="card-header d-flex align-items-center">
                    <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-history text-secondary me-2"></i>Recent activity</h3>
                    <a class="small" href="audit_log.php?client_id=<?= $client_id ?>">Audit log</a>
                </div>
                <?php if ($activity) { ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($activity as $log) { ?>
                            <div class="list-group-item py-2">
                                <div class="small"><?= escapeHtml($log['log_description']) ?></div>
                                <div class="small text-body-secondary" title="<?= formatDateTime($log['log_created_at']) ?>"><?= escapeHtml(timeAgo($log['log_created_at'])) ?></div>
                            </div>
                        <?php } ?>
                    </div>
                <?php } else { ?>
                    <div class="card-body text-center text-body-secondary py-4 small">Nothing recorded yet.</div>
                <?php } ?>
            </div>
        </div>
    </div>

    <?php if ($money !== null || $open_invoices !== null) { ?>

        <h2 class="itflow-dash-section mt-4 mb-2">Financial</h2>

        <?php if ($money !== null) { ?>
            <div class="card mb-3 overflow-hidden">
                <div class="itflow-dash-rail itflow-ov-stats">
                    <a href="invoices.php?client_id=<?= $client_id ?>&status=Unpaid" class="itflow-dash-rail-item">
                        <span class="small text-body-secondary">Balance</span>
                        <span class="itflow-dash-money-value <?= $money['overdue'] > 0.004 ? 'text-danger-emphasis' : '' ?>"><?= $money_format($money['balance']) ?></span>
                        <span class="small <?= $money['overdue'] > 0.004 ? 'text-danger-emphasis' : 'text-body-tertiary' ?>"><?= $money['overdue'] > 0.004 ? $money_format($money['overdue']) . ' overdue' : 'Nothing overdue' ?></span>
                    </a>
                    <a href="payments.php?client_id=<?= $client_id ?>" class="itflow-dash-rail-item">
                        <span class="small text-body-secondary">Paid this year</span>
                        <span class="itflow-dash-money-value"><?= $money_format($money['paid_ytd']) ?></span>
                        <?php if ($money['paid_change'] !== null) { ?>
                            <span class="small"><span class="fw-semibold <?= $money['paid_change'] >= 0 ? 'text-success-emphasis' : 'text-danger-emphasis' ?>"><i class="fas fa-arrow-<?= $money['paid_change'] >= 0 ? 'up' : 'down' ?> me-1" aria-hidden="true"></i><?= abs($money['paid_change']) ?>%</span> <span class="text-body-tertiary">vs last year</span></span>
                        <?php } else { ?>
                            <span class="small text-body-tertiary">Nothing last year to compare</span>
                        <?php } ?>
                    </a>
                    <a href="recurring_invoices.php?client_id=<?= $client_id ?>" class="itflow-dash-rail-item">
                        <span class="small text-body-secondary">Recurring</span>
                        <span class="itflow-dash-money-value"><?= $money_format($money['recurring']) ?><span class="fs-6 fw-normal text-body-secondary">/mo</span></span>
                        <span class="small text-body-tertiary"><?= $num_recurring_invoices ?> recurring invoice<?= $num_recurring_invoices === 1 ? '' : 's' ?></span>
                    </a>
                    <?php if ($access['tickets'] || $money['unbilled_expenses']) {
                        $unbilled_total = $money['unbilled_value'] + $money['unbilled_expense_value']; ?>
                        <a href="unbilled_time.php?client_id=<?= $client_id ?>" class="itflow-dash-rail-item">
                            <span class="small text-body-secondary">Not yet invoiced</span>
                            <span class="itflow-dash-money-value <?= $unbilled_total > 0 ? 'text-info-emphasis' : '' ?>"><?= $money_format($unbilled_total) ?></span>
                            <span class="small text-body-tertiary">
                                <?php if ($access['tickets']) { ?><?= $money['unbilled_tickets'] ?> ticket<?= $money['unbilled_tickets'] === 1 ? '' : 's' ?><?= $money['unbilled_seconds'] && !$money['unbilled_expenses'] ? ', ' . dashboardDuration($money['unbilled_seconds']) . ' logged' : '' ?><?php } ?><?= $access['tickets'] && $money['unbilled_expenses'] ? ', ' : '' ?><?= $money['unbilled_expenses'] ? $money['unbilled_expenses'] . ' expense' . ($money['unbilled_expenses'] === 1 ? '' : 's') : '' ?>
                            </span>
                        </a>
                    <?php } ?>
                    <?php if ($access['sales'] && contractsReady()) {
                        $overview_contracts = contractClientActive($client_id);
                        $overview_contract = $overview_contracts[0] ?? null;
                        // Prepaid hours left across them
                        $overview_hours = contractHoursLeftFor(array_column($overview_contracts, 'contract_id'));
                        $overview_hours_left = round(array_sum(array_column($overview_hours, 'left')), 2);
                        $overview_hours_unlimited = in_array(true, array_column($overview_hours, 'unlimited'), true); ?>
                        <a href="<?= $overview_contract && count($overview_contracts) === 1 ? 'contract.php?client_id=' . $client_id . '&contract_id=' . intval($overview_contract['contract_id']) : 'contracts.php?client_id=' . $client_id ?>" class="itflow-dash-rail-item" data-overview-contract>
                            <span class="small text-body-secondary">Contract</span>
                            <?php if ($overview_contract) {
                                $overview_state = contractState($overview_contract); ?>
                                <span class="fs-5 fw-semibold text-truncate" title="<?= escapeHtml($overview_contract['contract_name']) ?>"><?= escapeHtml($overview_contract['contract_name']) ?></span>
                                <span class="small <?= in_array($overview_state['key'], ['ending', 'renewing'], true) ? 'text-' . ($overview_state['key'] === 'ending' ? 'warning' : 'primary') . '-emphasis' : 'text-body-tertiary' ?>"><?= escapeHtml($overview_state['when']) ?><?= count($overview_contracts) > 1 ? ' · ' . (count($overview_contracts) - 1) . ' more' : '' ?></span>
                                <?php if ($overview_hours) { ?>
                                    <span class="small <?= $overview_hours_left > 0 || $overview_hours_unlimited ? 'text-body-tertiary' : 'text-warning-emphasis' ?>" data-overview-hours><i class="fas fa-hourglass-half me-1" aria-hidden="true"></i><?= $overview_hours_unlimited ? 'Unlimited support hours' : escapeHtml(contractHoursText($overview_hours_left)) . ' prepaid left' ?></span>
                                <?php } ?>
                            <?php } else { ?>
                                <span class="fs-5 fw-semibold text-body-tertiary">None</span>
                                <span class="small text-body-tertiary">No contract in force</span>
                            <?php } ?>
                        </a>
                    <?php } ?>
                    <div class="itflow-dash-rail-item">
                        <?php
                        // The contract in force sets the rate and net terms, where it has them - else the defaults
                        $overview_terms = contractClientTerms($client_id);
                        $overview_rate = $overview_terms['rate'];
                        [$overview_net, $overview_net_from] = $overview_terms['net_terms'];
                        [$overview_after, $overview_after_from] = $overview_terms['after_hours'];
                        $overview_from = $overview_rate['contract_name'] ?: ($overview_net_from ?: $overview_after_from);
                        ?>
                        <span class="small text-body-secondary">Terms</span>
                        <span class="itflow-dash-money-value"><?= $money_format($overview_rate['rate']) ?><span class="fs-6 fw-normal text-body-secondary">/hr</span></span>
                        <span class="small text-body-tertiary"><?= $overview_net ? "Net $overview_net" : 'Due on receipt' ?><?= $overview_after !== null ? ', ' . $money_format($overview_after) . '/hr after hours' : '' ?><?= $client_tax_id_number ? ", tax ID $client_tax_id_number" : '' ?></span>
                        <?php if ($overview_from !== '') { ?>
                            <span class="small text-body-tertiary text-truncate" data-overview-terms-contract title="While it is in force, the contract's rates and net terms apply - the defaults for what it leaves empty"><i class="fas fa-file-contract me-1" aria-hidden="true"></i>From <?= escapeHtml($overview_from) ?></span>
                        <?php } else { ?>
                            <span class="small text-body-tertiary text-truncate" data-overview-terms-default title="No contract in force sets them - the defaults in Admin > Settings > Billing apply"><i class="fas fa-sliders-h me-1" aria-hidden="true"></i>The defaults</span>
                        <?php } ?>
                        <?php
                        $overview_tax = taxClient($client_id);
                        $overview_rate = taxRow(taxDefaultFor($client_id));
                        ?>
                        <span class="small <?= $overview_tax['exempt'] && $overview_tax['expired'] ? 'text-warning-emphasis' : 'text-body-tertiary' ?>"<?= $overview_tax['exempt'] ? ' title="' . escapeHtml(taxExemptText($overview_tax)) . '"' : '' ?>>
                            <?= $overview_tax['exempt'] ? ($overview_tax['expired'] ? 'Tax exempt - certificate expired' : 'Tax exempt') : ($overview_rate ? 'Tax: ' . escapeHtml(taxLabel($overview_rate)) : 'No tax rate') ?>
                        </span>
                    </div>
                </div>
            </div>
        <?php } ?>

        <div class="row g-3 mb-3">
            <?php if ($open_invoices !== null) { ?>
                <div class="col-xl-8">
                    <div class="card h-100 mb-0">
                        <div class="card-header d-flex align-items-center">
                            <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-file-invoice-dollar text-secondary me-2"></i>Unpaid invoices</h3>
                            <a class="small" href="invoices.php?client_id=<?= $client_id ?>">All invoices</a>
                        </div>
                        <?php if ($open_invoices['invoices']) { ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($open_invoices['invoices'] as $invoice) {
                                    $days_over = intval((new DateTime('today'))->diff(new DateTime($invoice['invoice_due']))->format('%r%a')) * -1;
                                    ?>
                                    <a href="invoice.php?client_id=<?= $client_id ?>&invoice_id=<?= intval($invoice['invoice_id']) ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-3 py-2">
                                        <span class="flex-grow-1 overflow-hidden">
                                            <span class="d-block text-truncate"><span class="fw-semibold me-2"><?= escapeHtml($invoice['invoice_prefix'] . $invoice['invoice_number']) ?></span><span class="text-body-secondary"><?= escapeHtml($invoice['invoice_scope']) ?></span></span>
                                            <span class="d-block small <?= $days_over > 0 ? 'text-danger-emphasis' : 'text-body-secondary' ?>">
                                                <?= $days_over > 0 ? "$days_over day" . ($days_over === 1 ? '' : 's') . ' overdue' : 'Due ' . escapeHtml(date('M j', strtotime($invoice['invoice_due']))) ?>
                                                <?= $invoice['invoice_status'] === 'Partial' ? ', part paid' : '' ?>
                                            </span>
                                        </span>
                                        <span class="fw-semibold text-nowrap"><?= $money_format($invoice['balance']) ?></span>
                                    </a>
                                <?php } ?>
                            </div>
                            <?php if ($open_invoices['total'] > count($open_invoices['invoices'])) { ?>
                                <a class="card-footer small text-decoration-none py-2" href="invoices.php?client_id=<?= $client_id ?>&status=Unpaid"><?= $open_invoices['total'] - count($open_invoices['invoices']) ?> more unpaid</a>
                            <?php } ?>
                        <?php } else { ?>
                            <div class="card-body text-center text-body-secondary py-4">
                                <i class="fas fa-check-circle fa-2x mb-2 d-block text-success" aria-hidden="true"></i>
                                All invoices are paid.
                            </div>
                        <?php } ?>
                    </div>
                </div>

                <div class="col-xl-4">
                    <div class="card h-100 mb-0">
                        <div class="card-header d-flex align-items-center">
                            <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-redo-alt text-secondary me-2"></i>Recurring invoices</h3>
                            <a class="small" href="recurring_invoices.php?client_id=<?= $client_id ?>">View all</a>
                        </div>
                        <?php if ($recurring_invoices) { ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($recurring_invoices as $recurring) { ?>
                                    <a href="recurring_invoice.php?client_id=<?= $client_id ?>&recurring_invoice_id=<?= intval($recurring['recurring_invoice_id']) ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-3 py-2">
                                        <span class="flex-grow-1 overflow-hidden">
                                            <span class="d-block text-truncate"><?= escapeHtml($recurring['recurring_invoice_scope'] ?: $recurring['recurring_invoice_prefix'] . $recurring['recurring_invoice_number']) ?></span>
                                            <span class="d-block small text-body-secondary"><?= recurringInvoiceFrequencies()[$recurring['recurring_invoice_frequency']] ?? 'Monthly' ?>, next <?= escapeHtml(date('M j', strtotime($recurring['recurring_invoice_next_date']))) ?></span>
                                        </span>
                                        <span class="fw-semibold text-nowrap"><?= $money_format($recurring['recurring_invoice_amount']) ?></span>
                                    </a>
                                <?php } ?>
                            </div>
                        <?php } else { ?>
                            <div class="card-body text-center text-body-secondary py-4 small">No recurring invoices.</div>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>

            <?php if ($chart_data) { ?>
                <div class="col-12">
                    <div class="card mb-0">
                        <div class="card-header d-flex align-items-center">
                            <h3 class="card-title mb-0 me-auto"><i class="fas fa-fw fa-chart-bar text-secondary me-2"></i>Invoiced and paid</h3>
                            <span class="small text-body-secondary">Last 12 months</span>
                        </div>
                        <?php if (array_sum($chart_data['monthly']['invoiced']) + array_sum($chart_data['monthly']['paid']) > 0) { ?>
                            <div class="card-body">
                                <div class="itflow-dash-chart"><canvas id="clientMonthly" aria-label="Invoiced and paid per month"></canvas></div>
                            </div>
                        <?php } else { ?>
                            <div class="card-body text-center text-body-secondary py-4 small">Nothing invoiced or paid in the last 12 months.</div>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>
        </div>

    <?php } ?>

</div>


<?php
$page_charts = (bool) $chart_data; // Chart.js in the footer, for js/client_overview.js
require_once "../includes/footer.php"; ?>

<?php if ($chart_data) { ?>
    <script>window.itflowClientOverviewData = <?= json_encode($chart_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<?php } ?>
<script src="<?= staticFileUrl('/js/client_overview.js') ?>"></script>
