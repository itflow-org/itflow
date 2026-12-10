<?php

/*
 * Maintenance > Backup - re-key the credential vault (functions/security.php, vaultRekey()): a new
 * 256-bit master key, and every credential encrypted again under it with AES-256-GCM. Asks for the
 * admin's own password - their copy of the key is what opens the old one - and only goes ahead
 * after a backup from the last hour (vaultRekeyBackup()); without one it offers to take one.
 * Handled by admin/post/backup.php, vault_rekey.
 */

require_once '../../includes/modal_header.php';

$rekey_backup = vaultRekeyBackup();
$rekey_credentials = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM credentials"))[0] ?? 0);
$csrf = $_SESSION['csrf_token'];

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-sync-alt me-2"></i>Re-key the Vault</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

    <div class="modal-body">
        <?php if (vaultRekeyed()) { ?>
            <p class="mb-0">The vault has a 256-bit key already - there's nothing to re-key.</p>
        <?php } else { ?>
            <p class="fw-semibold mb-2">A new 256-bit key for the credential vault, and every saved credential encrypted again with it, with AES-256-GCM.</p>
            <ul class="small mb-3 ps-3">
                <li>The usernames, passwords and 2FA keys of <?= $rekey_credentials === 1 ? 'the one credential' : 'all ' . number_format($rekey_credentials) . ' credentials' ?>, their past passwords and the logins clients send back through request links are encrypted again in one go. If any of it fails, nothing changes.</li>
                <li>Your copy of the key moves to the new one now. Other agents', API keys' and passkeys' move at their next sign-in or use - nobody has to do anything, and Copies of the key shows those still to go.</li>
                <li>Until the last of them has, the old key is kept, sealed under the new one. A master key exported before works until then - export it again afterwards.</li>
                <li>Restoring a backup from before the re-key puts the vault back as it was.</li>
            </ul>

            <?php if ($rekey_backup) { ?>
                <div class="alert alert-success small py-2 d-flex gap-2 align-items-center" data-vault-rekey-backup>
                    <i class="fas fa-fw fa-check-circle"></i>
                    <span>Backed up <span title="<?= escapeHtml($rekey_backup['backup_at']) ?>"><?= escapeHtml(timeAgo($rekey_backup['backup_at'])) ?></span> - <?= escapeHtml(backupTypeLabel($rekey_backup['backup_type'])) ?>.</span>
                </div>

                <label class="form-label" for="vaultRekeyPassword">Your password <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-lock"></i></span>
                    <input type="password" class="form-control" data-toggle="password" name="password" id="vaultRekeyPassword" placeholder="To open your copy of the key" autocomplete="current-password" required autofocus>
                    <span class="input-group-text"><i class="fas fa-fw fa-eye"></i></span>
                </div>
                <div class="form-text">It takes a moment with many credentials - leave the page open until it's done.</div>
            <?php } else { ?>
                <div class="alert alert-warning small mb-0" data-vault-rekey-backup="none">
                    <p class="mb-2"><i class="fas fa-fw fa-exclamation-circle me-1"></i><strong>Take a backup first.</strong> There's none from the last <?= VAULT_REKEY_BACKUP_MINUTES ?> minutes. Once it's made, open this window again.</p>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-sm btn-primary" href="post.php?queue_backup=full&amp;csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-box-open me-1"></i>Back Up Now</a>
                        <a class="btn btn-sm btn-outline-secondary" href="post.php?queue_backup=database&amp;csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-database me-1"></i>Database Only</a>
                    </div>
                </div>
            <?php } ?>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <?php if (!vaultRekeyed() && $rekey_backup) { ?>
            <button type="submit" name="vault_rekey" class="btn btn-primary fw-bold"><i class="fas fa-fw fa-sync-alt me-2"></i>Re-key the Vault</button>
        <?php } ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once "../../../includes/modal_footer.php";
