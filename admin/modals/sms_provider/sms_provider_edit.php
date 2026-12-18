<?php

/*
 * Admin > Integrations > Text Messaging - one provider's window: Add (no id, or from sms_provider_add.php)
 * or Edit. Whether it sends and receives or is Receive only (database 4.3.6), its keys -
 * needed only to send; the secret never put back into the page, so left empty it stays -
 * your number, and whether it is on. What differs by service - the keys' names, where
 * they are - is written for each, and a new one shows the picked one's. Save asks first (check_sms_provider,
 * admin/post/sms_provider.php): what is wrong shows beside each field and the window stays
 * open; once all is right, it saves.
 */

require_once '../../includes/modal_header.php';

$provider_id = intval($_GET['id'] ?? 0);
$row = $provider_id ? smsProviderRow($provider_id) : null;
if ($provider_id && !$row) {
    echo json_encode(['error' => 'That texting provider no longer exists.']);
    exit;
}

$kinds = smsProviderKinds();
$taken = [];
$sql = mysqli_query($mysqli, "SELECT sms_provider_name FROM sms_providers");
while ($taken_row = mysqli_fetch_row($sql)) {
    $taken[$taken_row[0]] = true;
}
$free_kinds = array_diff_key($kinds, $taken);

$name = $row ? (string) $row['sms_provider_name'] : (string) (array_key_first($free_kinds) ?? array_key_first($kinds));
$kind = $kinds[$name] ?? reset($kinds);
$number = $row ? smsNumberText($row['sms_provider_number']) : '';
// Send and receive, or Receive only - after the 4.3.6 database update
$can_receive_only = smsColumnExists('sms_providers', 'sms_provider_send');
$sends = !$row || smsSends($row);

// Where what is wrong with a field shows
$error_for = function ($field) {
    return '<div class="invalid-feedback" data-error-for="' . $field . '"></div>';
};

// What differs by service - a new one has each service's, the picked one shown
$per_kind = function (callable $html) use ($kinds, $name, $row) {
    if ($row) {
        return $html($name, $kinds[$name] ?? reset($kinds));
    }
    $out = '';
    foreach ($kinds as $kind_name => $kind_info) {
        $out .= '<span data-sms-kind="' . escapeHtml($kind_name) . '"' . ($kind_name === $name ? '' : ' hidden') . '>' . $html($kind_name, $kind_info) . '</span>';
    }
    return $out;
};

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-sms me-2"></i><?= $row ? 'Edit Texting Provider <span class="fw-normal text-white-50 ms-1">' . escapeHtml($name) . '</span>' : 'New Texting Provider' ?></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off" novalidate data-sms-provider-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="provider_id" value="<?= $provider_id ?>">

    <div class="modal-body">

        <?php if (!$row && !$free_kinds) { ?>
            <div class="alert alert-info py-2 small mb-3"><i class="fas fa-fw fa-info-circle me-1"></i><?= escapeHtml(implode(' and ', array_keys($kinds))) ?> is set up already - edit that one.</div>
        <?php } ?>

        <?php if (!$row) { ?>
            <div class="mb-3">
                <label class="form-label" for="smsProviderName">Provider <strong class="text-danger">*</strong></label>
                <div class="input-group has-validation">
                    <span class="input-group-text"><i class="fas fa-fw fa-sms"></i></span>
                    <select class="form-select select2" name="provider" id="smsProviderName">
                        <?php foreach ($kinds as $kind_name => $kind_info) { ?>
                            <option value="<?= escapeHtml($kind_name) ?>" <?= $kind_name === $name ? 'selected' : '' ?> <?= isset($taken[$kind_name]) ? 'disabled' : '' ?>><?= escapeHtml($kind_name) ?><?= isset($taken[$kind_name]) ? ' - set up already' : '' ?></option>
                        <?php } ?>
                    </select>
                </div>
                <?= $error_for('provider') ?>
                <div class="form-text"><?= $per_kind(fn($n, $k) => escapeHtml($k['about'])) ?></div>
            </div>
        <?php } else { ?>
            <div class="mb-3">
                <div class="form-check form-switch">
                    <input type="checkbox" class="form-check-input" name="active" value="1" id="smsProviderActive" <?= intval($row['sms_provider_active']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="smsProviderActive">On - texts to the number come in<?= $sends ? ', and texts go out' : '' ?></label>
                </div>
                <div class="form-text ps-5">Off, nothing is texted and texts to the number aren't taken in. Texts waiting to go wait.</div>
            </div>
        <?php } ?>

        <?php if ($can_receive_only) { ?>
            <div class="mb-3" data-sms-send-choice>
                <label class="form-label d-block">Texts</label>
                <div class="btn-group flex-wrap" role="group" aria-label="Texts">
                    <input type="radio" class="btn-check" name="send" value="1" id="smsProviderSend" <?= $sends ? 'checked' : '' ?>>
                    <label class="btn btn-outline-secondary" for="smsProviderSend"><i class="fas fa-fw fa-exchange-alt me-1"></i>Send and receive</label>
                    <input type="radio" class="btn-check" name="send" value="0" id="smsProviderReceiveOnly" <?= $sends ? '' : 'checked' ?>>
                    <label class="btn btn-outline-secondary" for="smsProviderReceiveOnly"><i class="fas fa-fw fa-inbox me-1"></i>Receive only</label>
                </div>
                <div class="form-text" data-sms-send-help="1" <?= $sends ? '' : 'hidden' ?>>Texts come in, and ITFlow texts back: replies on tickets, the ticket number for a new one, and the Texts to clients set under the list.</div>
                <div class="form-text" data-sms-send-help="0" <?= $sends ? 'hidden' : '' ?>>Texts to your number still become tickets, replies on tickets and verification codes - nothing is texted out. Replies go by email or the portal. No keys are needed, and the number doesn't have to be registered for sending.<?= $row && $sends ? ' Texts waiting to go are cancelled when you save.' : '' ?></div>
            </div>
        <?php } ?>

        <div class="mb-3">
            <label class="form-label" for="smsProviderDescription">Description</label>
            <div class="input-group has-validation">
                <span class="input-group-text"><i class="fas fa-fw fa-align-left"></i></span>
                <input type="text" class="form-control" name="description" id="smsProviderDescription" maxlength="250" placeholder="What it is for, if you like" value="<?= escapeHtml($row['sms_provider_description'] ?? '') ?>">
            </div>
            <?= $error_for('description') ?>
        </div>

        <div class="mb-3">
            <label class="form-label" for="smsProviderNumber">Your number <strong class="text-danger">*</strong></label>
            <div class="input-group has-validation">
                <span class="input-group-text"><i class="fas fa-fw fa-phone"></i></span>
                <input type="tel" class="form-control" name="number" id="smsProviderNumber" maxlength="30" placeholder="+1 412 555 0100" value="<?= escapeHtml($number) ?>">
            </div>
            <?= $error_for('number') ?>
            <div class="form-text">SMS-enabled in <?= $per_kind(fn($n) => escapeHtml($n)) ?>'s portal - and, to send from a US number, registered for texting there, or carriers block what it sends.</div>
        </div>

        <h6 class="fw-semibold mt-4 mb-1">Keys</h6>
        <p class="small text-body-secondary mb-2"><?= $per_kind(fn($n, $k) => 'From <a href="' . escapeHtml($k['portal_url']) . '" target="_blank" rel="noopener noreferrer">' . escapeHtml($n) . '\'s portal <i class="fas fa-external-link-alt fa-xs"></i></a> - ' . escapeHtml($k['keys_where']) . '.') ?>
            <span data-sms-keys-optional <?= $sends ? 'hidden' : '' ?>>Only needed to send - leave them empty for Receive only, or fill them in now for later.</span></p>

        <div class="mb-3">
            <label class="form-label" for="smsProviderUsername"><?= $per_kind(fn($n, $k) => escapeHtml($k['username_label'])) ?> <strong class="text-danger" data-sms-key-needed <?= $sends ? '' : 'hidden' ?>>*</strong></label>
            <div class="input-group has-validation">
                <span class="input-group-text"><i class="fas fa-fw fa-id-badge"></i></span>
                <input type="text" class="form-control font-monospace" name="username" id="smsProviderUsername" maxlength="250" spellcheck="false" value="<?= escapeHtml($row['sms_provider_username'] ?? '') ?>">
            </div>
            <?= $error_for('username') ?>
        </div>

        <div class="mb-3">
            <label class="form-label" for="smsProviderSecret"><?= $per_kind(fn($n, $k) => escapeHtml($k['secret_label'])) ?> <?= $row ? '' : '<strong class="text-danger" data-sms-key-needed' . ($sends ? '' : ' hidden') . '>*</strong>' ?></label>
            <div class="input-group has-validation">
                <span class="input-group-text"><i class="fas fa-fw fa-key"></i></span>
                <input type="password" class="form-control font-monospace" name="secret" id="smsProviderSecret" maxlength="500" spellcheck="false" autocomplete="new-password"
                    placeholder="<?= $row && trim((string) $row['sms_provider_secret']) !== '' ? 'Saved - type a new one to replace it' : '' ?>">
            </div>
            <?= $error_for('secret') ?>
        </div>

        <?php if ($row) { ?>
            <h6 class="fw-semibold mt-4 mb-1">Texts coming back</h6>
            <p class="small text-body-secondary mb-2">In <?= escapeHtml($name) ?>'s portal: <?= escapeHtml($kind['inbound_where']) ?>.</p>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-link"></i></span>
                <input type="text" class="form-control font-monospace" readonly id="smsProviderInbound" value="<?= escapeHtml(smsInboundUrl($row)) ?>" aria-label="Where texts come back to">
                <button type="button" class="btn btn-outline-secondary clipboardjs" data-clipboard-target="#smsProviderInbound" title="Copy URL"><i class="far fa-fw fa-copy"></i></button>
            </div>
        <?php } else { ?>
            <div class="alert alert-light border small mb-0"><i class="fas fa-fw fa-info-circle me-1"></i>Once it's added, Text Messaging shows the address to paste into <?= $per_kind(fn($n) => escapeHtml($n)) ?>'s portal, so texts to the number come back into ITFlow.</div>
        <?php } ?>

    </div>
    <div class="modal-footer">
        <button type="submit" name="<?= $row ? 'edit_sms_provider' : 'add_sms_provider' ?>" class="btn btn-primary fw-bold" data-sms-provider-save <?= !$row && !$free_kinds ? 'disabled' : '' ?>>
            <i class="fas fa-check me-2"></i><?= $row ? 'Save' : 'Create' ?>
        </button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<script>
(function () {
    var form = document.querySelector('[data-sms-provider-form]:not([data-ready])');
    if (!form) {
        return;
    }
    form.setAttribute('data-ready', '1');
    var save = form.querySelector('[data-sms-provider-save]');
    var checked = false;

    // A new one - the picked service's names and help
    var provider = form.querySelector('select[name="provider"]');
    if (provider) {
        provider.addEventListener('change', function () {
            form.querySelectorAll('[data-sms-kind]').forEach(function (el) { el.hidden = el.getAttribute('data-sms-kind') !== provider.value; });
        });
    }

    // Send and receive, or Receive only - which help shows, and whether the keys are needed
    form.querySelectorAll('input[name="send"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            var sends = form.querySelector('input[name="send"]:checked').value === '1';
            form.querySelectorAll('[data-sms-send-help]').forEach(function (el) { el.hidden = el.getAttribute('data-sms-send-help') !== (sends ? '1' : '0'); });
            form.querySelectorAll('[data-sms-key-needed]').forEach(function (el) { el.hidden = !sends; });
            form.querySelectorAll('[data-sms-keys-optional]').forEach(function (el) { el.hidden = sends; });
        });
    });

    function clearErrors() {
        form.querySelectorAll('.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); });
        form.querySelectorAll('[data-error-for]').forEach(function (el) {
            el.textContent = '';
            el.classList.remove('d-block');
        });
    }
    function showErrors(errors) {
        var first = null;
        Object.keys(errors).forEach(function (field) {
            var input = form.querySelector('[name="' + field + '"]');
            var box = form.querySelector('[data-error-for="' + field + '"]');
            if (input) {
                input.classList.add('is-invalid');
                first = first || input;
            }
            if (box) {
                box.textContent = errors[field];
                box.classList.add('d-block');
            }
        });
        if (first) {
            first.focus();
        }
    }
    form.addEventListener('submit', function (e) {
        if (checked) {
            return;
        }
        e.preventDefault();
        var label = save.innerHTML;
        save.disabled = true;
        save.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Checking';
        var data = new FormData(form);
        data.append('check_sms_provider', '1');
        fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (response) { return response.json(); })
            .then(function (answer) {
                clearErrors();
                save.disabled = false;
                if (answer.ok) {
                    checked = true;
                    save.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Saving';
                    form.requestSubmit(save);
                    save.disabled = true;
                    return;
                }
                save.innerHTML = label;
                showErrors(answer.errors || {});
            })
            .catch(function () {
                // Couldn't ask - send it as it is, and the save says what is wrong
                checked = true;
                save.disabled = false;
                save.innerHTML = label;
                form.requestSubmit(save);
            });
    });
})();
</script>
<?php
require_once '../../../includes/modal_footer.php';
