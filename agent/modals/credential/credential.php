<?php

/*
 * Credential quick look - opened from the credentials list, assets,
 * contacts, vendors, licenses, the client overview and search. The login
 * (username, the password on asking, the 2FA code, where it opens), how old
 * the password is and who last looked at it, whether another of the client's
 * logins has the same password, the assets, contacts, vendors, licenses
 * and services it is for, the notes, the share links still open, its
 * earlier passwords (still encrypted, shown on asking) and its history. One
 * kept in the client's own vault shows the link there in place of the
 * password and 2FA code, and can't be shared from here.
 * Anyone who may see credentials gets this; changing one takes edit rights.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_credential');

$credential_id = intval($_GET['id'] ?? 0);
$credential = credentialRow($credential_id);
if (!$credential) {
    echo json_encode(['error' => 'That credential no longer exists.']);
    exit;
}
$client_id = intval($credential['credential_client_id']);
enforceClientAccess();

$credential_name = escapeHtml($credential['credential_name']);
$credential_archived = !empty($credential['credential_archived_at']);
$can_edit = credentialCan(2) && !$credential_archived;
// Its password in the client's own vault - nothing here to show, share or rotate
$external = credentialExternal($credential);
// Sharing a login: credential access and support write access (shareCanMake() in functions/share.php)
$can_share = !$credential_archived && $external === '' && shareCanMake('Credential');
$age = $external === '' ? credentialAge($credential['credential_password_changed_at']) : null;
$last_viewed = credentialLastViewed($credential_id);
$links = credentialLinks([$credential_id])[$credential_id];
$shares = credentialShares([$credential_id])[$credential_id];
$history = credentialHistory($credential_id, 8);
$earlier = credentialPasswordHistory($credential_id);
$can_delete = credentialCan(3);
// The client's other logins with the same password - none for an archived one
$reused = $credential_archived ? [] : (credentialReusedPasswords("credential_client_id = $client_id")[$credential_id] ?? []);
$tags = tagsForRecord('credential', $credential_id);
$has_otp = trim((string) $credential['credential_otp_secret']) !== '';
$link_types = linkTypesFor('credential');

ob_start();

?>

<div class="modal-header bg-dark" data-bs-theme="dark">
    <div class="d-flex align-items-center gap-3 min-w-0">
        <?= credentialTile($credential) ?>
        <div class="min-w-0">
            <h5 class="modal-title d-flex flex-wrap align-items-center column-gap-2 row-gap-1">
                <span class="fw-semibold text-break"><?= $credential_name ?></span>
                <?php if (intval($credential['credential_favorite'])) { ?><i class="fas fa-star text-warning small" title="Favorite"></i><?php } ?>
                <?php if ($credential_archived) { ?><span class="badge rounded-pill text-bg-secondary fw-normal fs-6">Archived</span><?php } ?>
            </h5>
            <div class="small text-body-secondary d-flex flex-wrap column-gap-3 mt-1">
                <span><?= escapeHtml($credential['client_name']) ?></span>
                <?php if ($credential['credential_description']) { ?><span><?= escapeHtml($credential['credential_description']) ?></span><?php } ?>
            </div>
        </div>
    </div>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<div class="modal-body">

    <!-- The login -->
    <dl class="itflow-asset-dl itflow-credential-dl mb-0">
        <dt>Username</dt>
        <dd class="d-flex align-items-center min-w-0"><?= credentialUsernameHtml(credentialUsername($credential), 'None') ?></dd>
        <dt>Password</dt>
        <?php if ($external !== '') { ?>
            <dd class="d-flex flex-wrap align-items-center gap-2 min-w-0"><?= credentialExternalHtml($external) ?></dd>
        <?php } else { ?>
            <dd><?= credentialPasswordHtml($credential_id) ?></dd>
        <?php } ?>
        <?php if ($has_otp && $external === '') { ?>
            <dt>2FA code</dt>
            <dd><?= credentialOtpHtml($credential_id, true) ?></dd>
        <?php } ?>
        <?php if ($credential['credential_uri'] || $credential['credential_uri_2']) { ?>
            <dt>Opens at</dt>
            <dd class="min-w-0">
                <?php foreach (array_filter([$credential['credential_uri'], $credential['credential_uri_2']]) as $uri) { ?>
                    <div class="text-truncate"><?= credentialUriHtml($uri, 60) ?></div>
                <?php } ?>
            </dd>
        <?php } ?>
    </dl>

    <div class="d-flex flex-wrap align-items-center gap-2 mt-3 small text-body-secondary">
        <?= credentialAgePill($age) ?>
        <?php if ($last_viewed) { ?>
            <span title="<?= formatDateTime($last_viewed['log_created_at']) ?>"><i class="fas fa-eye me-1"></i>Last looked at by <?= escapeHtml($last_viewed['user_name'] ?: 'someone') ?>, <?= timeAgo($last_viewed['log_created_at']) ?></span>
        <?php } ?>
        <?php if ($tags) { ?><span><?= tagPills('credential', $credential_id, $tags, "credentials.php?client_id=$client_id&", false) ?></span><?php } ?>
    </div>

    <?php if ($reused) { ?>
        <div class="alert alert-danger small py-2 mt-3 mb-0" data-credential-reused>
            <i class="fas fa-clone me-1"></i>Same password as
            <?php
            $reused_links = [];
            foreach ($reused as $reused_id => $reused_name) {
                $reused_links[] = '<a class="ajax-modal alert-link" href="#" data-modal-url="modals/credential/credential.php?id=' . intval($reused_id) . '">' . escapeHtml($reused_name) . '</a>';
            }
            echo implode(', ', $reused_links);
            ?>
            - if one leaks, so do the others. Give each its own.
        </div>
    <?php } ?>

    <!-- What it is for - the devices and people, and the vendors, licenses and services -->
    <?php if ($links || ($can_edit && $link_types)) { ?>
        <div class="d-flex align-items-center mt-3 mb-1">
            <span class="small text-body-secondary fw-semibold text-uppercase me-auto">For</span>
            <?php if ($can_edit && $link_types) { ?>
                <?= linkPickerButton('credential', $credential_id, '', 'Link', 'small', 'fas fa-link me-1', 'Link an asset, contact, vendor, license or service') ?>
            <?php } ?>
        </div>
        <ul class="list-unstyled mb-0 itflow-links">
            <?php foreach ($links as [$type, $id, $name, $extra]) { ?>
                <li class="itflow-link-row">
                    <?php if ($type === 'asset') { ?>
                        <span class="itflow-asset-icon itflow-asset-icon-sm itflow-asset-tone-<?= assetTypeTone($extra['asset_type']) ?>" aria-hidden="true"><i class="fas fa-fw fa-<?= getAssetIcon($extra['asset_type']) ?>"></i></span>
                        <div class="min-w-0 flex-grow-1"><div class="d-flex"><a class="ajax-modal text-truncate" href="#" data-modal-size="lg" data-modal-url="modals/asset/asset.php?id=<?= $id ?>"><?= escapeHtml($name) ?></a></div><div class="small text-body-secondary">Asset</div></div>
                    <?php } elseif ($type === 'contact') { ?>
                        <?= contactAvatar($client_id, $id, $name, $extra['contact_photo'], 'sm') ?>
                        <div class="min-w-0 flex-grow-1"><div class="d-flex"><a class="ajax-modal text-truncate" href="#" data-modal-size="lg" data-modal-url="modals/contact/contact.php?id=<?= $id ?>"><?= escapeHtml($name) ?></a></div><div class="small text-body-secondary">Contact<?= $extra['contact_title'] ? ' · ' . escapeHtml($extra['contact_title']) : '' ?></div></div>
                    <?php } elseif ($type === 'vendor') { ?>
                        <?= vendorTile($name, 'sm') ?>
                        <div class="min-w-0 flex-grow-1"><div class="d-flex"><?= vendorCanOpen($id) ? '<a class="ajax-modal text-truncate" href="#" data-modal-size="lg" data-modal-url="modals/vendor/vendor.php?id=' . intval($id) . '">' . escapeHtml($name) . '</a>' : '<span class="text-truncate">' . escapeHtml($name) . '</span>' ?></div><div class="small text-body-secondary">Vendor</div></div>
                    <?php } elseif ($type === 'software') { ?>
                        <span class="itflow-link-icon" aria-hidden="true"><i class="fas fa-fw fa-cube"></i></span>
                        <div class="min-w-0 flex-grow-1"><div class="d-flex"><a class="ajax-modal text-truncate" href="#" data-modal-size="lg" data-modal-url="modals/software/software.php?id=<?= $id ?>"><?= escapeHtml($name) ?></a></div><div class="small text-body-secondary">License</div></div>
                    <?php } else { ?>
                        <span class="itflow-link-icon" aria-hidden="true"><i class="fas fa-fw fa-stream"></i></span>
                        <div class="min-w-0 flex-grow-1"><div class="d-flex"><a class="text-truncate" href="<?= escapeHtml(serviceUrl($id, $client_id)) ?>"><?= escapeHtml($name) ?></a></div><div class="small text-body-secondary">Service</div></div>
                    <?php } ?>
                    <?php if ($can_edit) { ?>
                        <a class="itflow-link-remove" href="post.php?unlink_item&from=credential&id=<?= $credential_id ?>&to=<?= $type ?>&other=<?= $id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Unlink"><i class="fas fa-unlink"></i></a>
                    <?php } ?>
                </li>
            <?php } ?>
            <?php if (!$links) { ?>
                <li class="small text-body-secondary">Not linked to anything yet.</li>
            <?php } ?>
        </ul>
    <?php } ?>

    <?php if (trim((string) $credential['credential_note']) !== '') { ?>
        <div class="small text-body-secondary fw-semibold text-uppercase mt-3 mb-1">Notes</div>
        <div class="itflow-credential-note small"><?= nl2br(escapeHtml($credential['credential_note'])) ?></div>
    <?php } ?>

    <!-- Share links still open -->
    <?php if ($shares) { ?>
        <div class="small text-body-secondary fw-semibold text-uppercase mt-3 mb-1">Shared</div>
        <ul class="list-unstyled mb-0 itflow-links">
            <?php foreach ($shares as $share) {
                $views = intval($share['item_views']);
                $limit = intval($share['item_view_limit']); ?>
                <li class="itflow-link-row">
                    <span class="itflow-link-icon" aria-hidden="true"><i class="fas fa-fw fa-share-alt"></i></span>
                    <div class="min-w-0 flex-grow-1">
                        <a class="d-block text-truncate ajax-modal" href="#" data-modal-url="modals/share/share.php?id=<?= intval($share['item_id']) ?>" title="Details and history"><?= escapeHtml($share['item_recipient'] ?: 'Anyone with the link') ?></a>
                        <div class="small text-body-secondary"><?= $views ?><?= $limit ? " of $limit" : '' ?> view<?= ($limit ?: $views) === 1 ? '' : 's' ?>, expires <span title="<?= formatDateTime($share['item_expire_at']) ?>"><?= timeAgo($share['item_expire_at']) ?></span></div>
                    </div>
                    <?php if ($can_share) { ?>
                        <a class="btn btn-sm btn-link text-danger confirm-link" data-confirm-title="Turn off this link?" href="post.php?share_revoke=<?= intval($share['item_id']) ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Turn off this link"><i class="fas fa-fw fa-unlink"></i></a>
                    <?php } ?>
                </li>
            <?php } ?>
        </ul>
    <?php } ?>

    <!-- Earlier passwords, newest first: kept encrypted, shown on asking -->
    <?php if ($earlier) { ?>
        <details class="mt-3" data-credential-earlier>
            <summary class="small text-body-secondary fw-semibold text-uppercase">Earlier passwords <span class="badge rounded-pill bg-body-tertiary text-body border fw-normal ms-1"><?= count($earlier) ?></span></summary>
            <ul class="list-unstyled small mt-2 mb-0">
                <?php foreach ($earlier as $old) {
                    $old_id = intval($old['password_history_id']);
                    $old_from = $old['password_history_set_at'] ? date('Y-m-d', strtotime($old['password_history_set_at'])) : '';
                    $old_to = date('Y-m-d', strtotime($old['password_history_replaced_at'])); ?>
                    <li class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom">
                        <?= credentialPasswordHtml($credential_id, $old_id) ?>
                        <span class="text-body-secondary flex-grow-1" title="Replaced <?= formatDateTime($old['password_history_replaced_at']) ?>">
                            <?= $old_from ? escapeHtml($old_from) . ' to ' : 'Until ' ?><?= escapeHtml($old_to) ?><?= $old['user_name'] ? ', changed by ' . escapeHtml($old['user_name']) : '' ?>
                        </span>
                        <?php if ($can_edit) { ?>
                            <a class="btn btn-sm btn-link p-0 confirm-link" data-confirm-title="Put this password back?" href="post.php?restore_credential_password=<?= $old_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                data-confirm-text="This makes it the password again. The one it has now goes under Earlier passwords." title="Make this the password again">Put back</a>
                        <?php } ?>
                        <?php if ($can_delete) { ?>
                            <a class="btn btn-sm btn-link p-0 text-danger confirm-link" data-confirm-title="Delete this earlier password?" href="post.php?delete_credential_password_history=<?= $old_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                data-confirm-text="This earlier password goes for good." title="Delete this earlier password"><i class="fas fa-fw fa-trash"></i></a>
                        <?php } ?>
                    </li>
                <?php } ?>
            </ul>
        </details>
    <?php } ?>

    <!-- History -->
    <?php if ($history) { ?>
        <details class="mt-3">
            <summary class="small text-body-secondary fw-semibold text-uppercase">History</summary>
            <ul class="list-unstyled small mt-2 mb-0">
                <?php foreach ($history as $entry) { ?>
                    <li class="d-flex gap-2 py-1 border-bottom">
                        <span class="flex-grow-1 min-w-0"><?= escapeHtml($entry['log_description']) ?></span>
                        <span class="text-body-secondary text-nowrap" title="<?= formatDateTime($entry['log_created_at']) ?>"><?= timeAgo($entry['log_created_at']) ?></span>
                    </li>
                <?php } ?>
            </ul>
        </details>
    <?php } ?>

</div>

<div class="modal-footer">
    <?php if ($can_share) { ?>
        <button type="button" class="btn btn-outline-secondary ajax-modal me-auto" data-modal-url="modals/share/share_add.php?type=Credential&amp;id=<?= $credential_id ?>"><i class="fas fa-share-alt me-2"></i>Share</button>
    <?php } ?>
    <?php if ($can_edit) { ?>
        <button type="button" class="btn btn-primary fw-bold ajax-modal" data-modal-size="lg" data-modal-url="modals/credential/credential_edit.php?id=<?= $credential_id ?>"><i class="fas fa-edit me-2"></i>Edit</button>
    <?php } ?>
    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button>
</div>

<?php
require_once '../../../includes/modal_footer.php';
