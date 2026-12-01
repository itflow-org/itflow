<?php
/*
 * Client Portal
 * HTML Footer
 */
?>

</main>

<?php /* The body is a flex column (header.php), so mt-auto here takes up the
         height a short page leaves and the bar sits on the bottom of the
         window rather than right under the content. On a phone it clears the
         tab bar along the bottom. */ ?>
<footer class="itflow-portal-footer mt-auto">
    <div class="container d-flex flex-wrap justify-content-between gap-2">
        <span><?= escapeHtml($session_company_name) ?></span>
        <?php if (!$config_whitelabel_enabled) { ?>
            <span>Powered by ITFlow</span>
        <?php } ?>
    </div>
</footer>

<script src="<?= staticFileUrl('/js/itflow_select.js') ?>"></script>
<script src="<?= staticFileUrl('/libs/bootstrap/js/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= staticFileUrl('/js/bootstrap_defaults.js') ?>"></script>
<script src="<?= staticFileUrl('/js/http.js') ?>"<?= requestFieldsLimitAttributes() ?>></script>

<!--- TinyMCE - set up on any .tinymce by js/portal.js -->
<script src="<?= staticFileUrl('/libs/tinymce/tinymce.min.js') ?>" referrerpolicy="origin"></script>
<script src="<?= staticFileUrl('/js/tinymce_defaults.js') ?>"></script>
<?php if (!empty($portal_document_writer)) { ?>
    <!-- Writing a document, in Markdown too (includes/document_editors.php) - before js/portal.js sets up its editor -->
    <script src="<?= staticFileUrl('/js/document_markdown.js') ?>" data-markdown-url="/client/post.php"></script>
<?php } ?>

<script src="<?= staticFileUrl('/js/pretty_content.js') ?>"></script>
<?php if (!empty($portal_document_contents)) { ?>
    <!-- A long document's or article's Contents beside it (documentReadHtml()) -->
    <script src="<?= staticFileUrl('/js/document_contents.js') ?>"></script>
<?php } ?>

<script src="<?= staticFileUrl('/libs/sweetalert2/js/sweetalert2.min.js') ?>"></script>
<script src="<?= staticFileUrl('/js/confirm_modal.js') ?>"></script>
<script src="<?= staticFileUrl('/js/autosubmit.js') ?>"></script>
<script src="<?= staticFileUrl('/js/otp_input.js') ?>"></script>

<?php if (!empty($portal_load_phone_inputs)) { ?>
    <script src="<?= staticFileUrl('/libs/intl-tel-input/js/intlTelInputWithUtils.min.js') ?>"></script>
    <script src="<?= staticFileUrl('/js/phone_inputs.js') ?>"></script>
<?php } ?>

<script src="<?= staticFileUrl('/js/keepalive.js') ?>"></script>
<script src="<?= staticFileUrl('/js/portal.js') ?>"></script>

<?php if (!empty($portal_stripe)) { ?>
    <!-- Taking a card - Stripe's own script, then the portal's use of it -->
    <script src="https://js.stripe.com/v3/"></script>
    <script src="<?= staticFileUrl('/js/portal_stripe.js') ?>"></script>
<?php } ?>

</body>
</html>
