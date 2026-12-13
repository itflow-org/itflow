<?php

/*
 * Texts - what came to your texting number that isn't on a ticket (functions/sms.php):
 *   Unmatched - from numbers that aren't a contact's: open a ticket from one, dismiss it, or
 *     mark it spam (which blocks the number)
 *   Codes - verification and MFA codes, for those whose role can view credentials: masked,
 *     revealed one at a time (each reveal in the audit log) for SMS_CODE_MASK_MINUTES after
 *     it came, and its words wiped after SMS_CODE_KEEP_HOURS
 *   Spam - blocked numbers and what looks like bait, deleted after SMS_SPAM_KEEP_DAYS
 * Texts from contacts, and on tickets, go on their tickets and never wait here. Ticked texts,
 * or a whole tab, can be dismissed, cleared or deleted at once (smsInboxBulk()). The actions
 * are agent/post/texts.php; revealing a code is ajax.php?sms_reveal_code.
 */

// Default Column Sortby Filter
$sort = "sms_message_created_at";
$order = "DESC";

require_once "includes/inc_all.php";

if (lookupUserPermission('module_support') < 1 && lookupUserPermission('module_credential') < 1) {
    enforceUserPermission('module_support');
}

$page_title = 'Texts';

if (!smsProvider()) {
    echo emptyStateHtml(['thing' => 'texts', 'title' => "Texting isn't set up", 'text' => 'An admin sets it up in Admin &gt; Integrations &gt; Text Messaging.', 'icon' => 'fa-sms', 'filtered' => false,
        'actions' => $session_is_admin ? [['label' => 'Text Messaging', 'href' => '/admin/text_messaging.php', 'icon' => 'fa-cog']] : []]);
    require_once "../includes/footer.php";
    exit;
}

$tabs = array_filter(smsInboxTabs(), function ($tab) {
    return $tab[3];
});
$show = (string) ($_GET['show'] ?? '');
if (!isset($tabs[$show])) {
    $show = (string) array_key_first($tabs);
}
$codes = $show === 'codes';
$can_work = lookupUserPermission('module_support') >= 2;
$can_codes = lookupUserPermission('module_credential') >= 1;
$can_clear_codes = lookupUserPermission('module_credential') >= 2;
// Ticking texts, and the tab's All button: what it does, its label, icon and look, and what it asks first
$can_bulk = $codes ? $can_clear_codes : $can_work;
$searching = trim((string) ($_GET['q'] ?? '')) !== '';
$all_action = [
    'unmatched' => ['dismiss', 'Dismiss All', 'fa-check-double', 'btn-outline-secondary', 'Dismiss all %d unmatched texts?', 'They leave Texts and stay in the text log for ' . SMS_SPAM_KEEP_DAYS . ' days. No number is blocked.'],
    'codes' => ['clear', 'Clear All', 'fa-broom', 'btn-outline-secondary', 'Clear all %d codes?', 'Their words and codes are wiped now - ones that could still be revealed too.'],
    'spam' => ['delete', 'Delete All', 'fa-trash', 'btn-outline-danger', 'Delete all %d spam texts?', 'They are gone for good. Their numbers stay blocked.'],
][$show];

// Only these sort - an unknown column would take the page down
$sortable_columns = [
    'sms_message_created_at' => "sms_message_created_at $order",
    'sms_message_number' => "sms_message_number $order, sms_message_created_at DESC",
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'sms_message_created_at';
}

// A code's words aren't searched - a search that narrows to it would tell what it is
$search = "(sms_message_number LIKE '%$phone_query%' OR sms_number_label LIKE '%$q%' OR contact_name LIKE '%$q%' OR client_name LIKE '%$q%'"
    . ($codes ? '' : " OR sms_message_body LIKE '%$q%'") . ")";
$joins = "LEFT JOIN sms_numbers ON sms_number_phone = sms_message_number
    LEFT JOIN contacts ON contact_id = sms_message_contact_id AND sms_message_contact_id > 0
    LEFT JOIN clients ON client_id = sms_message_client_id AND sms_message_client_id > 0";
$scope = "sms_message_direction = 'in' " . clientScopeSql('sms_message_client_id');

$sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS sms_message_id, sms_message_number, sms_message_body, sms_message_media, sms_message_code, sms_message_status,
        sms_message_created_at, sms_message_error, sms_number_label, contact_name, client_name
    FROM sms_messages $joins
    WHERE $scope AND $search AND {$tabs[$show][2]}
    ORDER BY {$sortable_columns[$sort]}, sms_message_id DESC
    LIMIT $record_from, $record_to");

$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));

// How many in each tab
$count_sql = [];
foreach ($tabs as $key => $tab) {
    $count_sql[] = "COALESCE(SUM({$tab[2]}), 0)";
}
$counts = array_combine(array_keys($tabs), array_map('intval', mysqli_fetch_row(mysqli_query($mysqli, "SELECT " . implode(', ', $count_sql) . " FROM sms_messages $joins WHERE $scope"))));
$latest_code = $can_codes ? intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(sms_message_id), 0) FROM sms_messages WHERE sms_message_direction = 'in' AND sms_message_status = 'code'"))[0]) : 0;

$csrf = $_SESSION['csrf_token'];
$provider = smsProvider();

?>

<?= agentNavGroupTabsHtml('phone') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-sms me-2"></i>Texts <span class="small text-white-50 fw-normal ms-1">to <?= escapeHtml(smsNumberText($provider['sms_provider_number'])) ?></span></h3>
    </div>
    <div class="card-header py-3">
        <form autocomplete="off">
            <input type="hidden" name="show" value="<?= escapeHtml($show) ?>">
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(escapeHtml($q)); } ?>" placeholder="Search texts..." title="<?= $codes ? 'The number, or the name it was given' : 'The number, its name, or the words' ?>">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <div class="col-lg-8 col-md-6">
                    <div class="d-flex justify-content-end flex-wrap gap-2">
                        <?php if ($can_bulk) { ?>
                            <div class="dropdown" id="bulkActionButton" hidden>
                                <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="fas fa-fw fa-layer-group me-2"></i>Bulk Action (<span id="selectedCount">0</span>)
                                </button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    <?php if ($show === 'unmatched') { ?>
                                        <button class="dropdown-item" type="submit" form="bulkActions" name="bulk_texts" value="dismiss">
                                            <i class="fas fa-fw fa-check text-secondary me-2"></i>Dismiss
                                        </button>
                                        <div class="dropdown-divider"></div>
                                        <button class="dropdown-item text-danger confirm-link" type="submit" form="bulkActions" name="bulk_texts" value="spam"
                                            data-confirm-title="Mark the ticked texts as spam?" data-confirm-button="Mark as Spam"
                                            data-confirm-text="Their numbers are blocked - what they send goes straight to Spam, and their texts here go there now.">
                                            <i class="fas fa-fw fa-ban me-2"></i>Mark as Spam
                                        </button>
                                    <?php } elseif ($codes) { ?>
                                        <button class="dropdown-item text-danger confirm-link" type="submit" form="bulkActions" name="bulk_texts" value="clear"
                                            data-confirm-title="Clear the ticked codes?" data-confirm-button="Clear"
                                            data-confirm-text="Their words and codes are wiped now.">
                                            <i class="fas fa-fw fa-broom me-2"></i>Clear
                                        </button>
                                    <?php } else { ?>
                                        <button class="dropdown-item" type="submit" form="bulkActions" name="bulk_texts" value="not_spam">
                                            <i class="fas fa-fw fa-undo text-secondary me-2"></i>Not Spam
                                        </button>
                                        <div class="dropdown-divider"></div>
                                        <button class="dropdown-item text-danger fw-bold confirm-link" type="submit" form="bulkActions" name="bulk_texts" value="delete"
                                            data-confirm-title="Delete the ticked spam texts?" data-confirm-button="Delete"
                                            data-confirm-text="They are gone for good. Their numbers stay blocked.">
                                            <i class="fas fa-fw fa-trash me-2"></i>Delete
                                        </button>
                                    <?php } ?>
                                </div>
                            </div>
                            <?php if ($counts[$show] && !$searching) { ?>
                                <button class="btn <?= $all_action[3] ?> confirm-link" type="submit" form="bulkActions" name="bulk_texts_all" value="<?= $all_action[0] ?>" data-texts-all
                                    data-confirm-title="<?= escapeHtml(sprintf($all_action[4], $counts[$show])) ?>" data-confirm-button="<?= $all_action[1] ?>"
                                    data-confirm-text="<?= escapeHtml($all_action[5]) ?>">
                                    <i class="fas fa-fw <?= $all_action[2] ?> me-2"></i><?= $all_action[1] ?>
                                </button>
                            <?php } ?>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </form>
        <nav class="nav nav-pills itflow-asset-tabs mt-2 flex-nowrap overflow-auto" aria-label="Which texts">
            <?php foreach ($tabs as $key => [$label, $icon]) {
                $alert = $show !== $key && $counts[$key] && $key === 'unmatched' ? 'text-bg-warning' : ''; ?>
                <a class="nav-link text-nowrap <?= $show === $key ? 'active' : '' ?>" href="?show=<?= $key ?>" data-texts-tab="<?= $key ?>">
                    <i class="fas fa-fw <?= $icon ?> me-1"></i><?= $label ?> <span class="badge rounded-pill ms-1 <?= $alert ?>"><?= $counts[$key] ?></span>
                </a>
            <?php } ?>
        </nav>
        <div class="small text-body-secondary mt-2">
            <i class="fas fa-fw fa-info-circle me-1"></i><?php if ($codes) { ?>A code can be revealed for <?= SMS_CODE_MASK_MINUTES ?> minutes after it came - each reveal is in the audit log - and its words are wiped after a day.<?php } elseif ($show === 'unmatched') { ?>Texts from numbers that aren't a contact's. Texts from your contacts go on their tickets.<?php } else { ?>From blocked numbers, or what looks like bait. Deleted after <?= SMS_SPAM_KEEP_DAYS ?> days.<?php } ?>
        </div>
    </div>

    <form id="bulkActions" action="post.php" method="post">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light text-nowrap <?php if ($num_rows[0] == 0) { echo "d-none"; } ?>">
            <tr>
                <?php if ($can_bulk) { ?>
                    <th class="checkbox-column border-end">
                        <div class="form-check">
                            <input class="form-check-input" id="selectAllCheckbox" type="checkbox" title="Select all on this page">
                        </div>
                    </th>
                <?php } ?>
                <th class="<?= $can_bulk ? '' : 'ps-3' ?>"><?= sortLink('sms_message_number', 'From') ?></th>
                <?php if ($codes) { ?><th>Code</th><?php } ?>
                <th class="d-none d-md-table-cell">Text</th>
                <th class="d-none d-lg-table-cell"><?= sortLink('sms_message_created_at', 'When') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php while ($row = mysqli_fetch_assoc($sql)) {
                $message_id = intval($row['sms_message_id']);
                $number = (string) $row['sms_message_number'];
                $label = trim((string) $row['sms_number_label']);
                $who = trim((string) $row['contact_name']) !== '' ? $row['contact_name'] . ($row['client_name'] ? ' - ' . $row['client_name'] : '') : $label;
                $body = $codes ? smsLogBody($row) : (string) $row['sms_message_body'];
                $media = $row['sms_message_media'] ? (json_decode($row['sms_message_media'], true) ?: []) : [];
                $fresh = $codes && smsCodeFresh($row);
                ?>
                <tr data-sms-message-id="<?= $message_id ?>">
                    <?php if ($can_bulk) { ?>
                        <td class="checkbox-column bg-light border-end">
                            <div class="form-check">
                                <input class="form-check-input bulk-select" type="checkbox" name="sms_message_ids[]" value="<?= $message_id ?>" aria-label="Select the text from <?= escapeHtml(smsNumberText($number)) ?>">
                            </div>
                        </td>
                    <?php } ?>
                    <td class="<?= $can_bulk ? '' : 'ps-3' ?> min-w-0">
                        <div class="fw-semibold text-nowrap"><?= escapeHtml($label !== '' && $codes ? $label : smsNumberText($number)) ?></div>
                        <?php if ($codes && $label !== '') { ?>
                            <div class="small text-body-secondary"><?= escapeHtml(smsNumberText($number)) ?></div>
                        <?php } elseif ($who !== '') { ?>
                            <div class="small text-body-secondary text-break"><?= escapeHtml($who) ?></div>
                        <?php } ?>
                        <!-- On smaller screens the text comes along under who it is from -->
                        <div class="d-md-none small text-break mt-1"><?= nl2br(escapeHtml(mb_strimwidth($body, 0, 200, '...'))) ?></div>
                    </td>
                    <?php if ($codes) { ?>
                        <td class="text-nowrap" data-sms-code-cell="<?= $message_id ?>">
                            <?php if ($row['sms_message_code'] === null) { ?>
                                <span class="text-body-secondary small">Wiped</span>
                            <?php } elseif ($fresh) { ?>
                                <span class="font-monospace fs-5 me-2" data-sms-code><?= escapeHtml(smsCodeMasked((string) $row['sms_message_code'])) ?></span>
                                <button type="button" class="btn btn-sm btn-outline-primary" data-sms-reveal="<?= $message_id ?>"><i class="fas fa-fw fa-eye me-1"></i>Reveal</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary clipboardjs d-none" data-sms-copy title="Copy code"><i class="far fa-fw fa-copy"></i></button>
                            <?php } else { ?>
                                <span class="font-monospace fs-5 me-2 text-body-secondary"><?= escapeHtml(smsCodeMasked((string) $row['sms_message_code'])) ?></span>
                                <span class="badge rounded-pill bg-body-tertiary text-body border" title="Codes can be revealed for <?= SMS_CODE_MASK_MINUTES ?> minutes after they come">Expired</span>
                            <?php } ?>
                        </td>
                    <?php } ?>
                    <td class="d-none d-md-table-cell min-w-0" style="max-width: 36rem;">
                        <div class="text-break small" data-sms-body><?= nl2br(escapeHtml(mb_strimwidth($body, 0, 600, '...'))) ?></div>
                        <?php if ($media) { ?>
                            <div class="small text-body-secondary mt-1"><i class="fas fa-fw fa-paperclip me-1"></i><?= count($media) ?> photo<?= count($media) === 1 ? '' : 's' ?> or file<?= count($media) === 1 ? '' : 's' ?> - fetched onto the ticket if one is opened from it</div>
                        <?php } ?>
                    </td>
                    <td class="d-none d-lg-table-cell text-nowrap small" title="<?= escapeHtml(date('M j, Y g:i:s A', strtotime($row['sms_message_created_at']))) ?>">
                        <?= escapeHtml(timeAgo($row['sms_message_created_at'])) ?>
                        <div class="text-body-secondary"><?= escapeHtml(date('M j, g:i A', strtotime($row['sms_message_created_at']))) ?></div>
                    </td>
                    <td class="text-end pe-3 text-nowrap">
                        <?php if ($show === 'unmatched' && $can_work && moduleOn('ticketing')) { ?>
                            <button type="button" class="btn btn-sm btn-primary ajax-modal" data-modal-url="modals/sms/sms_ticket_open.php?id=<?= $message_id ?>"><i class="fas fa-fw fa-life-ring me-1"></i><span class="d-none d-sm-inline">Open Ticket</span></button>
                        <?php } ?>
                        <?php if (($show !== 'codes' && $can_work) || ($codes && $can_codes)) { ?>
                            <div class="dropdown dropstart d-inline-block">
                                <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                <div class="dropdown-menu">
                                    <?php if ($show === 'unmatched') { ?>
                                        <a class="dropdown-item" href="post.php?sms_dismiss=<?= $message_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-check text-secondary me-2"></i>Dismiss</a>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/sms/sms_label.php?id=<?= $message_id ?>"><i class="fas fa-fw fa-tag text-secondary me-2"></i>Name This Number</a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item text-danger confirm-link" href="post.php?sms_mark_spam=<?= $message_id ?>&csrf_token=<?= $csrf ?>"
                                            data-confirm-title="Mark as spam?" data-confirm-button="Mark as Spam"
                                            data-confirm-text="<?= escapeHtml(smsNumberText($number)) ?> is blocked - what it sends goes straight to Spam, and its texts here go there now."><i class="fas fa-fw fa-ban me-2"></i>Mark as Spam</a>
                                    <?php } elseif ($codes) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/sms/sms_label.php?id=<?= $message_id ?>"><i class="fas fa-fw fa-tag text-secondary me-2"></i>Name This Sender</a>
                                        <?php if (lookupUserPermission('module_credential') >= 2 && $row['sms_message_body'] !== null) { ?>
                                            <a class="dropdown-item confirm-link" href="post.php?sms_not_code=<?= $message_id ?>&csrf_token=<?= $csrf ?>"
                                                data-confirm-title="Not a code?" data-confirm-button="Move to Unmatched"
                                                data-confirm-text="It moves to Unmatched, where everyone who works tickets sees its words."><i class="fas fa-fw fa-undo text-secondary me-2"></i>Not a Code</a>
                                        <?php } ?>
                                        <?php if ($can_clear_codes) { ?>
                                            <div class="dropdown-divider"></div>
                                            <a class="dropdown-item text-danger confirm-link" href="post.php?sms_clear_code=<?= $message_id ?>&csrf_token=<?= $csrf ?>"
                                                data-confirm-title="Clear this code?" data-confirm-button="Clear"
                                                data-confirm-text="Its words and code are wiped now."><i class="fas fa-fw fa-broom me-2"></i>Clear</a>
                                        <?php } ?>
                                    <?php } else { ?>
                                        <a class="dropdown-item" href="post.php?sms_not_spam=<?= $message_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-undo text-secondary me-2"></i>Not Spam</a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item text-danger fw-bold" href="post.php?sms_delete=<?= $message_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-trash me-2"></i>Delete</a>
                                    <?php } ?>
                                </div>
                            </div>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    </form>
    <?php
    $empty_state = [
        'thing' => 'texts',
        'icon' => $tabs[$show][1],
        'title' => ['unmatched' => 'Nothing unmatched', 'codes' => 'No codes', 'spam' => 'No spam'][$show] ?? 'No texts',
        'text' => ['unmatched' => 'Texts from numbers that aren\'t a contact\'s wait here - texts from your contacts go on their tickets.',
            'codes' => 'Verification codes texted to ' . smsNumberText($provider['sms_provider_number']) . ' show here as they come.',
            'spam' => 'Texts from blocked numbers, and ones that look like bait, wait here for ' . SMS_SPAM_KEEP_DAYS . ' days.'][$show] ?? '',
    ];
    ?>
    <?php require_once "../includes/filter_footer.php"; ?>
</div>

<?php if ($codes) { ?>
<script>
(function () {
    var csrf = <?= json_encode($csrf) ?>;

    // Reveal a code - asked of the server each time, so each reveal is logged
    document.querySelectorAll('[data-sms-reveal]').forEach(function (button) {
        button.addEventListener('click', function () {
            var id = button.getAttribute('data-sms-reveal');
            var cell = document.querySelector('[data-sms-code-cell="' + id + '"]');
            var row = button.closest('tr');
            button.disabled = true;
            var data = new FormData();
            data.append('csrf_token', csrf);
            data.append('id', id);
            fetch('ajax.php?sms_reveal_code', { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (answer) {
                    if (answer.error) {
                        button.disabled = false;
                        cell.insertAdjacentHTML('beforeend', '<div class="small text-danger-emphasis mt-1"></div>');
                        cell.lastElementChild.textContent = answer.error;
                        return;
                    }
                    cell.querySelector('[data-sms-code]').textContent = answer.code;
                    var copy = cell.querySelector('[data-sms-copy]');
                    copy.setAttribute('data-clipboard-text', answer.code.replace(/[ -]/g, ''));
                    copy.classList.remove('d-none');
                    button.remove();
                    row.querySelectorAll('[data-sms-body]').forEach(function (el) { el.textContent = answer.body; });
                })
                .catch(function () {
                    button.disabled = false;
                });
        });
    });

    // A new code - the page comes again, so it is in the list as soon as it lands
    var latest = <?= $latest_code ?>;
    setInterval(function () {
        if (document.hidden) {
            return;
        }
        fetch('ajax.php?sms_latest_code', { credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (answer) {
                // Not while texts are ticked - the reload would untick them
                if (answer.latest && answer.latest > latest && !document.querySelector('.bulk-select:checked')) {
                    window.location.reload();
                }
            })
            .catch(function () {});
    }, 5000);
})();
</script>
<?php } ?>

<script src="<?= staticFileUrl('/js/bulk_actions.js') ?>"></script>

<?php
require_once "../includes/footer.php";
