<?php

/*
 * Assets > Bulk Action > Look Up Warranty - the selected assets looked up with their manufacturers
 * by serial number, a few at a time, each one's empty warranty and purchase dates filled in
 * (js/warranty_lookup.js warrantyLookupBulk(), agent/ajax.php warranty_lookup, functions/warranty.php).
 * Up to 500 at once. Each row says what was found; dates already there aren't changed.
 */

require_once '../../../includes/modal_header.php';

$assets = warrantyAssets(array_slice(array_map('intval', $_GET['asset_ids'] ?? []), 0, 500));
$count = count($assets);
$can = moduleOn('itdoc') && lookupUserPermission('module_support') >= 2;
$makers = warrantyMakers();
$ready = warrantySettings()['ready'];

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-shield-alt me-2"></i>Look Up Warranty <span class="fw-normal text-white-50 ms-1"><?= $count ?> asset<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<div class="modal-body" id="warrantyBulk" data-csrf="<?= $_SESSION['csrf_token'] ?>">
    <?php if (!$can) { ?>
        <div class="alert alert-warning mb-0"><i class="fas fa-fw fa-lock me-2"></i>Looking up warranties takes Support at Modify in your role.</div>
    <?php } elseif (!warrantyAnyReady()) { ?>
        <div class="alert alert-warning mb-0"><i class="fas fa-fw fa-exclamation-triangle me-2"></i>Warranty lookup isn't set up - an admin sets it up in Admin &gt; Integrations &gt; Warranty Lookup.</div>
    <?php } elseif (!$count) { ?>
        <div class="alert alert-secondary mb-0">None of these assets can be looked up.</div>
    <?php } else { ?>
        <p class="text-body-secondary small">Each one's empty warranty and purchase dates are filled in from its manufacturer, by its serial number. Dates already there aren't changed. Keep this open until it's done - closing it stops the lookup.</p>
        <div class="mb-2 small fw-semibold" data-warranty-progress></div>
        <div class="table-responsive" style="max-height: 55vh;">
            <table class="table table-sm table-borderless align-middle mb-0">
                <thead class="text-nowrap small text-body-secondary">
                    <tr><th>Asset</th><th>Serial</th><th>Result</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($assets as $asset) {
                        $maker = warrantyMaker($asset['asset_make'], $asset['asset_model']); ?>
                        <tr data-warranty-asset="<?= intval($asset['asset_id']) ?>">
                            <td>
                                <div class="fw-semibold text-nowrap"><?= escapeHtml($asset['asset_name']) ?></div>
                                <div class="small text-body-secondary"><?= escapeHtml(trim($asset['asset_make'] . ' ' . $asset['asset_model'])) ?: '-' ?></div>
                            </td>
                            <td class="font-monospace small text-nowrap"><?= escapeHtml($asset['asset_serial']) ?: '-' ?></td>
                            <td class="small" data-warranty-result>
                                <span class="text-body-secondary"><?= $maker !== '' ? escapeHtml($makers[$maker]) . ($ready[$maker] ? ' - waiting' : ' - not set up') : 'Not a Dell, HP or Lenovo' ?></span>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <script>
            itflowReady(function () {
                window.warrantyLookupBulk(document.getElementById('warrantyBulk'));
            });
        </script>
    <?php } ?>
</div>

<div class="modal-footer">
    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Close</button>
</div>

<?php
require_once '../../../includes/modal_footer.php';
