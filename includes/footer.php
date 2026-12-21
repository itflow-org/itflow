<?php
?>

</div><!-- /.container-fluid -->
</div> <!-- /.app-content -->
</main> <!-- /.app-main -->

<?php /* AdminLTE 4's .app-wrapper is a three row grid - header, main, footer -
         and the footer row is already reserved (grid-template-rows:
         min-content 1fr min-content). Sitting in that row is what pins this to
         the bottom: the 1fr main row absorbs the leftover height, so on a short
         page the bar lands on the bottom edge of the viewport instead of
         floating directly under the content.

         It has to be a direct child of .app-wrapper - inside .app-main it is
         just content again. */ ?>
<?php if (basename(dirname($_SERVER['REQUEST_URI'])) === 'admin') { ?>
<footer class="app-footer py-2 d-flex align-items-center">
    <div class="w-100 text-end fw-light">ITFlow <?= APP_VERSION ?> &nbsp; · &nbsp; <a target="_blank" rel="noopener noreferrer" href="https://docs.itflow.org">Docs</a> &nbsp; · &nbsp; <a target="_blank" rel="noopener noreferrer" href="https://forum.itflow.org">Forum</a> &nbsp; · &nbsp; <a target="_blank" rel="noopener noreferrer" href="https://services.itflow.org">Services</a></div>
</footer>
<?php } ?>

<?php /* The guest portal shares this file and the same .app-wrapper grid (its
         own guest_header.php opens it), so its footer goes in the same row.
         guest_header.php renders no .app-header and no .app-sidebar, which the
         grid handles on its own - the sidebar column is `auto` and the header
         row is min-content, so both collapse to zero and .app-main still takes
         the 1fr. */ ?>
<?php if (basename(dirname($_SERVER['REQUEST_URI'])) === 'guest') { ?>
<footer class="app-footer py-2 text-center">
    <?php
        echo escapeHtml($session_company_name);
        if (!$config_whitelabel_enabled) {
            echo '<br><small class="text-body-secondary">Powered by ITFlow</small>';
        }
    ?>
</footer>
<?php } ?>

</div> <!-- /.app-wrapper -->

<!-- Set the browser window title to the clients name -->
<script>document.title = <?= json_encode("$tab_title - $page_title") ?>;</script>

<!-- REQUIRED SCRIPTS -->

<?php /* The select picker goes FIRST, ahead of Bootstrap itself. Order is
         load-bearing: until js/itflow_select.js runs, the browser is showing
         the raw <select> controls it painted while parsing the body, so every
         byte in front of it is time spent looking at the wrong widget. It
         needs nothing else on the page, so nothing goes in front of it.
         includes/header.php preloads it.

         Bootstrap moving down is safe: it has always loaded in the footer, so
         no markup above this point could ever have used the `bootstrap` global
         at parse time. Every call site is inside an event handler or waits for
         DOMContentLoaded - includes/inc_alert_feedback.php says so in its own
         comment - and all of those still run well after this block. */ ?>
<script src="<?= staticFileUrl('/js/itflow_select.js') ?>"></script>

<?php /* Browser autofill and password managers kept out of agents' forms - they're about
         clients, not the agent. Before anything else draws fields; the guest portal keeps them. */ ?>
<?php if (basename(dirname($_SERVER['REQUEST_URI'])) !== 'guest') { ?>
<script src="<?= staticFileUrl('/js/autofill_off.js') ?>"></script>
<?php } ?>

<!-- Bootstrap 5 -->
<script src="<?= staticFileUrl('/libs/bootstrap/js/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= staticFileUrl('/js/bootstrap_defaults.js') ?>"></script>
<script src="<?= staticFileUrl('/js/http.js') ?>"<?= requestFieldsLimitAttributes() ?>></script>

<!-- Custom js-->
<?php /* Charts only on the pages that draw them - they set $page_charts (the dashboard, Client Overview, the reports, a managed instance's history) */ ?>
<?php if (!empty($page_charts)) { ?>
<script src="<?= staticFileUrl('/libs/chart.js/chart.umd.min.js') ?>"></script>
<?php } ?>
<script src="<?= staticFileUrl('/libs/flatpickr/js/flatpickr.min.js') ?>"></script>
<?php /* The editor and phone fields - loaded the first time a page or a window has one (itflowLibrary(), js/http.js) */ ?>
<script>window.itflowLibraries = <?= json_encode([
    'editor' => [staticFileUrl('/libs/tinymce/tinymce.min.js'), staticFileUrl('/js/tinymce_defaults.js')],
    'phone' => [staticFileUrl('/libs/intl-tel-input/css/intlTelInput.min.css'), staticFileUrl('/libs/intl-tel-input/js/intlTelInputWithUtils.min.js')],
]) ?>;</script>
<script src="<?= staticFileUrl('/js/document_markdown.js') ?>"></script>
<script src="<?= staticFileUrl('/js/keepalive.js') ?>"></script>
<script src="<?= staticFileUrl('/js/phone_inputs.js') ?>"></script>

<!-- AdminLTE App -->
<script src="<?= staticFileUrl('/libs/adminlte/js/adminlte.min.js') ?>"></script>
<script src="<?= staticFileUrl('/libs/sweetalert2/js/sweetalert2.min.js') ?>"></script>
<script src="<?= staticFileUrl('/js/autocomplete.js') ?>"></script>
<?php /* What the editors' Reword button needs - false when AI isn't set up or the role may not use it (aiClientConfig(), functions/ai.php) */ ?>
<?php
// A page that closed the database before its footer (admin/debug.php does) gets no Reword, rather than a fatal error
try {
    $itflow_ai_config = function_exists('aiClientConfig') ? aiClientConfig() : false;
} catch (Throwable $e) {
    $itflow_ai_config = false;
}
?>
<script>window.itflowAi = <?= json_encode($itflow_ai_config) ?>;</script>
<script src="<?= staticFileUrl('/js/app.js') ?>"></script>
<script src="<?= staticFileUrl('/js/picture_field.js') ?>"></script>
<?php
// Signed in without the password that opens the credential vault - a passkey sign-in that didn't, an identity provider or a mail password; their password
// unlocks it (vaultUnlock(), js/credentials.js), and so does a passkey of theirs that opens it (vaultUnlockPasskey(), js/passkey.js)
try {
    $itflow_vault_locked = function_exists('vaultLocked') && vaultLocked();
} catch (Throwable $e) {
    $itflow_vault_locked = false;
}
// And a passkey whose secret is kept from this sign-in, sealed to once the vault opens (passkeySealKept())
try {
    $itflow_vault_passkeys = $itflow_vault_locked ? passkeyVaultCount($session_user_id) : 0;
    $itflow_vault_seal = $itflow_vault_locked ? passkeySealPending($session_user_id) : '';
} catch (Throwable $e) {
    $itflow_vault_passkeys = 0;
    $itflow_vault_seal = '';
}
if ($itflow_vault_locked) { ?>
    <div class="modal" id="vaultUnlockModal" tabindex="-1" data-csrf="<?= $_SESSION['csrf_token'] ?>">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-dark">
                    <h5 class="modal-title"><i class="fas fa-fw fa-lock me-2"></i>Unlock Your Credentials</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form data-vault-unlock-form>
                    <div class="modal-body">
                        <p><?= escapeHtml(ucfirst(vaultLockedReason())) ?>, so your usernames, passwords and 2FA codes are locked. <?= $itflow_vault_passkeys ? 'Unlock them with a passkey or your ITFlow password' : 'Type your ITFlow password to unlock them' ?> until you sign out.</p>
                        <?php if ($itflow_vault_seal !== '') { ?>
                            <p class="small text-body-secondary"><i class="fas fa-fingerprint me-1"></i>Once you do, your passkey <strong><?= escapeHtml($itflow_vault_seal) ?></strong> opens them by itself from your next sign-in.</p>
                        <?php } ?>
                        <div data-vault-unlock-message></div>
                        <?php if ($itflow_vault_passkeys) { ?>
                            <div data-vault-unlock-passkey-box hidden>
                                <button type="button" class="btn btn-outline-primary w-100" data-vault-unlock-passkey><i class="fas fa-fingerprint me-2"></i>Unlock with a Passkey</button>
                                <div class="text-center small text-body-secondary my-3">or type your password</div>
                            </div>
                        <?php } ?>
                        <!-- Whose password it is, so a password manager offers the one it keeps for signing in here (as join.php does) -->
                        <input type="text" class="d-none" name="username" value="<?= escapeHtml($session_email ?? '') ?>" autocomplete="username" aria-hidden="true" tabindex="-1">
                        <label class="form-label" for="vaultUnlockPassword">Your password <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-lock"></i></span>
                            <input type="password" class="form-control" name="password" id="vaultUnlockPassword" autocomplete="current-password" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn-primary fw-bold"><i class="fas fa-unlock me-2"></i>Unlock</button>
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php if ($itflow_vault_passkeys) { ?>
        <script src="<?= staticFileUrl('/js/passkey.js') ?>"></script>
    <?php } ?>
<?php } ?>
<script src="<?= staticFileUrl('/js/credentials.js') ?>"></script>
<script src="<?= staticFileUrl('/js/tag_picker.js') ?>"></script>
<script src="<?= staticFileUrl('/js/link_picker.js') ?>"></script>
<script src="<?= staticFileUrl('/js/tab_fold.js') ?>"></script>
<script src="<?= staticFileUrl('/js/otp_input.js') ?>"></script>
<script src="<?= staticFileUrl('/js/quick_pick.js') ?>"></script>
<script src="<?= staticFileUrl('/js/ajax_modal.js') ?>"></script>
<script src="<?= staticFileUrl('/js/confirm_modal.js') ?>"></script>
<script src="<?= staticFileUrl('/js/date_filter.js') ?>"></script>
<script src="<?= staticFileUrl('/js/list_filters.js') ?>"></script>
<script src="<?= staticFileUrl('/js/global_search.js') ?>"></script>
<script src="<?= staticFileUrl('/js/notifications.js') ?>"></script>
<?php
// Open tickets in the tab's title, and desktop notifications - for agents who can see tickets (agent/ajax.php ?ticket_pulse)
try {
    $itflow_pulse = !empty($session_user_id) && !empty($config_module_enable_ticketing) && basename(dirname($_SERVER['REQUEST_URI'])) !== 'guest'
        && lookupUserPermission('module_support') >= 1;
} catch (Throwable $e) {
    $itflow_pulse = false;
}
if ($itflow_pulse) { ?>
<script src="<?= staticFileUrl('/js/ticket_pulse.js') ?>" data-user="<?= intval($session_user_id) ?>"></script>
<?php } ?>
<?php if (!empty($session_user_id) && basename(dirname($_SERVER['REQUEST_URI'])) !== 'guest') { ?>
<script src="<?= staticFileUrl('/js/client_card.js') ?>"></script>
<script src="<?= staticFileUrl('/js/quick_add.js') ?>"></script>
<script src="<?= staticFileUrl('/js/warranty_lookup.js') ?>"></script>
<script src="<?= staticFileUrl('/js/zip_reader.js') ?>"></script>
<?php } ?>
<script src="<?= staticFileUrl('/js/ticket_timers.js') ?>"></script>
<?php
// Calls on your desk phone pop up (functions/phone.php) - on agent pages, for agents who have set one
try {
    $itflow_phone_pop = !empty($session_user_id) && basename(dirname($_SERVER['SCRIPT_NAME'] ?? '')) === 'agent' && function_exists('phoneLineForUser')
        && phoneLineForUser(intval($session_user_id)) !== '' && lookupUserPermission('module_support') >= 1;
} catch (Throwable $e) {
    $itflow_phone_pop = false;
}
if ($itflow_phone_pop) { ?>
<script src="<?= staticFileUrl('/js/phone_pop.js') ?>" data-user="<?= intval($session_user_id) ?>"></script>
<?php } ?>
<?php // Admin's pages, and a page elsewhere holding a setting Find a setting goes to ($footer_settings_js) ?>
<?php if (basename(dirname($_SERVER['REQUEST_URI'])) === 'admin' || !empty($footer_settings_js)) { ?>
<script src="<?= staticFileUrl('/js/settings.js') ?>"></script>
<?php } ?>

</body>
</html>

<?php

// Calculate Execution time Uncomment for test

//$time_end = microtime(true);
//$execution_time = ($time_end - $time_start);
//echo '<h2>Total Execution Time: '.number_format(floatval($execution_time), 10) .' seconds</h2>';
