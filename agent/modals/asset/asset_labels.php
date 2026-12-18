<?php

/*
 * Print Label on the asset (agent/asset.php) and Bulk Action > Print Labels on the assets list
 * (agent/assets.php) - the labels as a PDF in a new tab, on the sheet or label printer picked here,
 * with a QR code, a barcode or no code (functions/asset_label.php, print_asset_labels in
 * agent/post/asset.php). What was picked is kept in this browser, which is where the printer is.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support');

// In the order they were ticked in - the list's
$asset_ids = array_slice(array_values(array_filter(array_map('intval', (array) ($_GET['asset_ids'] ?? [])))), 0, 1000);
$names = [];
if ($asset_ids) {
    $sql = mysqli_query($mysqli, "SELECT asset_id, asset_name FROM assets WHERE asset_id IN (" . implode(',', $asset_ids) . ")" . clientScopeSql('asset_client_id'));
    while ($row = mysqli_fetch_assoc($sql)) {
        $names[intval($row['asset_id'])] = $row['asset_name'];
    }
}
$asset_ids = array_values(array_filter($asset_ids, function ($asset_id) use ($names) { return isset($names[$asset_id]); }));
$count = count($asset_ids);

$company = assetLabelCompany();
$on_labels = array_values(array_filter([$company['logo'] !== '' ? 'your logo' : '', $company['name'], $company['phone'], $company['email']]));

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-tag me-2"></i><?= $count === 1 ? 'Print Label' : 'Print Labels' ?>
        <span class="fw-normal text-white-50 ms-1"><?= $count === 1 ? escapeHtml($names[$asset_ids[0]]) : "$count assets ticked" ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" target="_blank" autocomplete="off" data-asset-labels>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($asset_ids as $asset_id) { ?>
        <input type="hidden" name="asset_ids[]" value="<?= $asset_id ?>">
    <?php } ?>

    <div class="modal-body">
        <?php if (!$count) { ?>
            <div class="alert alert-secondary mb-0">None of these assets can be printed.</div>
        <?php } else { ?>

            <label class="form-label">Print on</label>
            <div class="row row-cols-1 row-cols-sm-2 g-2 mb-3" role="radiogroup" aria-label="Print on">
                <?php foreach (ASSET_LABEL_FORMATS as $key => $paper) { ?>
                    <div class="col">
                        <input type="radio" class="btn-check" name="format" value="<?= $key ?>" id="assetLabelFormat-<?= $key ?>" autocomplete="off"
                            data-per-page="<?= isset($paper['page']) ? $paper['across'] * $paper['down'] : 0 ?>" <?= $key === 'letter_30' ? 'checked' : '' ?>>
                        <label class="btn btn-outline-secondary w-100 h-100 text-start d-flex align-items-center gap-2" for="assetLabelFormat-<?= $key ?>">
                            <i class="fas fa-fw <?= isset($paper['page']) ? 'fa-th' : 'fa-print' ?> fa-lg"></i>
                            <span class="min-w-0">
                                <span class="fw-semibold d-block"><?= escapeHtml($paper['name']) ?></span>
                                <span class="small opacity-75 d-block"><?= escapeHtml($paper['size']) ?> - <span class="text-nowrap"><?= escapeHtml($paper['fits']) ?></span></span>
                            </span>
                        </label>
                    </div>
                <?php } ?>
            </div>

            <label class="form-label">Code</label>
            <div class="btn-group w-100 mb-1" role="group" aria-label="Code">
                <?php foreach (['qr' => 'fa-qrcode', 'barcode' => 'fa-barcode', 'none' => 'fa-ban'] as $key => $icon) { ?>
                    <input type="radio" class="btn-check" name="code" value="<?= $key ?>" id="assetLabelCode-<?= $key ?>" autocomplete="off" <?= $key === 'qr' ? 'checked' : '' ?>>
                    <label class="btn btn-outline-secondary" for="assetLabelCode-<?= $key ?>"><i class="fas fa-fw <?= $icon ?> me-1"></i><?= ASSET_LABEL_CODES[$key] ?></label>
                <?php } ?>
            </div>
            <div class="form-text mb-3">
                <span data-asset-label-about="qr">Opens the asset here - scanned with a phone's camera, signed in to ITFlow.</span>
                <span data-asset-label-about="barcode" hidden>Holds <?= $count === 1 ? '<strong>' . escapeHtml(assetLabelCode($asset_ids[0])) . '</strong>, its label code' : 'each one\'s label code, such as <strong>' . escapeHtml(assetLabelCode($asset_ids[0])) . '</strong>' ?> - scanned into search, it opens the asset.</span>
                <span data-asset-label-about="none" hidden>Just the words.</span>
            </div>

            <div class="mb-3" data-asset-label-start>
                <label class="form-label" for="assetLabelStart">Start at label</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-sort-numeric-down"></i></span>
                    <input type="number" class="form-control" name="start" id="assetLabelStart" value="1" min="1" max="30" step="1" required>
                </div>
                <div class="form-text">For a sheet you've used some of - the first one left, counting across, then down. Print at actual size (100%), not fit to page.</div>
            </div>

            <div class="small text-body-secondary">
                <i class="fas fa-fw fa-info-circle me-1"></i>Each label has the asset's name and serial number<?= $on_labels ? ', and ' . escapeHtml(count($on_labels) > 1 ? implode(', ', array_slice($on_labels, 0, -1)) . ' and ' . end($on_labels) : $on_labels[0]) : '' ?>.
                <?php if (!empty($session_is_admin)) { ?>
                    <a href="/admin/settings_company.php?tab=branding#section-asset_labels">Change what's on them</a>
                <?php } ?>
            </div>

            <script>
                itflowReady(function () {
                    var form = document.querySelector('[data-asset-labels]');
                    var start = form.querySelector('[name="start"]');
                    // What was picked last time - where the printer is
                    try {
                        var kept = JSON.parse(window.localStorage.getItem('itflow.assetLabels') || '{}');
                        ['format', 'code'].forEach(function (name) {
                            var input = kept[name] ? form.querySelector('[name="' + name + '"][value="' + CSS.escape(kept[name]) + '"]') : null;
                            if (input) {
                                input.checked = true;
                            }
                        });
                    } catch (e) {}
                    function show() {
                        var format = form.querySelector('[name="format"]:checked');
                        var per_page = Number(format.dataset.perPage);
                        form.querySelector('[data-asset-label-start]').hidden = !per_page;
                        start.disabled = !per_page;
                        start.max = per_page || 1;
                        var code = form.querySelector('[name="code"]:checked').value;
                        form.querySelectorAll('[data-asset-label-about]').forEach(function (about) {
                            about.hidden = about.dataset.assetLabelAbout !== code;
                        });
                    }
                    form.addEventListener('change', show);
                    show();
                    form.addEventListener('submit', function () {
                        try {
                            window.localStorage.setItem('itflow.assetLabels', JSON.stringify({
                                format: form.querySelector('[name="format"]:checked').value,
                                code: form.querySelector('[name="code"]:checked').value
                            }));
                        } catch (e) {}
                        // The PDF opens in a new tab - this one is done
                        setTimeout(function () {
                            bootstrap.Modal.getOrCreateInstance(form.closest('.modal')).hide();
                        }, 0);
                    });
                });
            </script>

        <?php } ?>
    </div>
    <div class="modal-footer">
        <?php if ($count) { ?>
            <button type="submit" name="print_asset_labels" class="btn btn-primary fw-bold"><i class="fas fa-print me-2"></i>Print</button>
        <?php } ?>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
