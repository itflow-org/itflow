<?php

/*
 * Edit a line on an invoice, quote or recurring invoice - its name and
 * description, quantity, price and tax, with what it comes to as you type.
 * ?type=invoice|quote|recurring&doc_id=&item_id=
 *
 * A line from a product keeps its link to the product; on an invoice,
 * changing the quantity of a stocked product moves the stock with it. On a
 * recurring invoice, the quantity can come from the client instead - their
 * users, devices or a license's seats, counted again for each invoice. On a
 * quote, what the line costs you and how its price comes from that - a
 * markup, a margin or a set price (functions/quote_pricing.php). A line can be
 * a minimum commit, topping the document up to a minimum
 * (functions/billing_rules.php).
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_sales', 2);

$type = (string) ($_GET['type'] ?? '');
$doc_id = intval($_GET['doc_id'] ?? 0);
$item_id = intval($_GET['item_id'] ?? 0);

$doc = billingType($type) ? billingRow($type, $doc_id) : null;
if (!$doc) {
    exit(json_encode(['error' => 'That document no longer exists.']));
}
$client_id = intval($doc['client_id']);
enforceClientAccess();

if (!billingCanEditItems($type, $doc)) {
    exit(json_encode(['error' => billingNumber($type, $doc) . " can't be changed now - " . ($type === 'quote' ? 'it has been answered or invoiced.' : 'it is paid, cancelled or non-billable.')]));
}

$item = null;
foreach (billingItems($type, $doc_id) as $line) {
    if (intval($line['item_id']) === $item_id) {
        $item = $line;
    }
}
if (!$item) {
    exit(json_encode(['error' => 'That line no longer exists.']));
}

$t = billingType($type);
$currency = (string) $doc["{$t['col']}_currency_code"];
$taxes = billingTaxes($item['item_created_at']);
$line_product = intval($item['item_product_id']) ? productRow($item['item_product_id']) : null;
$product_name = $line_product ? $line_product['product_name'] : '';
$product_type = $line_product ? $line_product['product_type'] : '';
$quantity = billingQuantity($item['item_quantity']);
$price = number_format(floatval($item['item_price']), 2, '.', '');
// A minimum commit line - what the other lines come to, and what it tops up now
$minimum = billingRulesReady() ? ($item['item_minimum'] ?? null) : false;
$minimum_figure = $minimum ? (billingMinimumFigures($type, billingItems($type, $doc_id))[$item_id] ?? null) : null;

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit Line <span class="fw-normal text-white-50 ms-1"><?= escapeHtml(billingNumber($type, $doc)) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" enctype="multipart/form-data" autocomplete="off" data-billing-line-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="billing_item_save" value="1">
    <input type="hidden" name="type" value="<?= escapeHtml($type) ?>">
    <input type="hidden" name="doc_id" value="<?= $doc_id ?>">
    <input type="hidden" name="item_id" value="<?= $item_id ?>">

    <div class="modal-body">
        <div class="row g-3">
            <div class="col-12">
                <label class="form-label">Item <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-cube"></i></span>
                    <input type="text" class="form-control" name="name" maxlength="200" value="<?= escapeHtml($item['item_name']) ?>" required data-line-name>
                </div>
                <?php if ($product_name !== '' && $product_name !== null) { ?>
                    <div class="form-text"><i class="fas fa-link me-1"></i>From the <?= $product_type === 'product' ? 'product' : 'service' ?> <a href="product.php?product_id=<?= intval($item['item_product_id']) ?>"><strong><?= escapeHtml($product_name) ?></strong></a><?= $type === 'invoice' && intval($line_product['product_track_stock']) ? ' - changing the quantity moves its stock (' . escapeHtml(billingQuantity($line_product['product_stock'])) . ' on the shelf)' : '' ?>.</div>
                <?php } ?>
            </div>
            <div class="col-12">
                <label class="form-label">Description</label>
                <div class="input-group">
                    <span class="input-group-text align-items-start pt-2"><i class="fas fa-fw fa-align-left"></i></span>
                    <textarea class="form-control" name="description" rows="3" placeholder="<?= $type === 'recurring' ? 'What it covers - {month}, {quarter}, {year} or {period} become the period each invoice covers' : 'What it is, the period it covers, serial numbers - shown under the item' ?>" data-line-description><?= escapeHtml($item['item_description']) ?></textarea>
                </div>
            </div>
            <?php if ($type === 'quote') {
                $line_frequency = quoteFrequency($item['item_frequency'] ?? ''); ?>
                <div class="col-12">
                    <label class="form-label">Billed</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-redo-alt"></i></span>
                        <select class="form-select select2" name="frequency">
                            <?php foreach (quoteFrequencies() as $frequency_value => $frequency_label) { ?>
                                <option value="<?= $frequency_value ?>" <?= $line_frequency === $frequency_value ? 'selected' : '' ?>><?= $frequency_label ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="form-text">A line billed each month, quarter or year goes on a recurring invoice when the quote is invoiced, and the quote shows it apart from what is billed once.</div>
                </div>
            <?php } ?>
            <?php if ($type === 'recurring') {
                $seat_options = recurringSeatOptions($client_id);
                $seat_source = (string) ($item['item_seat_source'] ?? '');
                $seat_filter = recurringSeatFilter($seat_source, $item['item_seat_filter'] ?? '');
                // The line's own tag stays offered once archived, or on nothing the client has now, so saving doesn't drop it
                $seat_tag = intval($seat_filter['tag'] ?? 0);
                $seat_tag_key = ['contacts' => 'contact_tags', 'assets' => 'asset_tags', 'managed' => 'managed_tags'][$seat_source] ?? '';
                if ($seat_tag && $seat_tag_key && !isset($seat_options[$seat_tag_key][$seat_tag]) && ($seat_tag_row = tagRow($seat_tag))) {
                    $seat_options[$seat_tag_key][$seat_tag] = ['tag_id' => $seat_tag, 'tag_name' => $seat_tag_row['tag_name'] . ($seat_tag_row['tag_archived_at'] ? ' (archived)' : ''),
                        'n' => intval(recurringSeatCount($client_id, $seat_source, ['tag' => $seat_tag]))];
                }
                $seat_minimum = floatval($item['item_seat_minimum'] ?? 0);
                // Managed devices - once an RMM is set up (functions/rmm.php). Which RMM is asked only with more than one, or when the line names one
                $seat_managed = $seat_options['managed'] !== null || $seat_source === 'managed';
                $seat_rmm = $seat_source === 'managed' ? intval($seat_filter['rmm'] ?? 0) : 0;
                $seat_rmm_gone = $seat_rmm && !isset($seat_options['rmm_providers'][$seat_rmm]);
                $seat_rmm_pick = count($seat_options['rmm_providers']) > 1 || $seat_rmm; ?>
                <!-- Where the quantity comes from - counted again for each invoice -->
                <div class="col-12">
                    <label class="form-label">Quantity from</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-users"></i></span>
                        <select class="form-select select2" name="seat_source" data-seat-source>
                            <option value="">Typed in - the same every time</option>
                            <option value="contacts" <?= $seat_source === 'contacts' ? 'selected' : '' ?>>Users - the client's contacts (<?= intval($seat_options['contacts']) ?> now)</option>
                            <option value="assets" <?= $seat_source === 'assets' ? 'selected' : '' ?>>Devices - the client's devices in use (<?= intval($seat_options['assets']) ?> now)</option>
                            <?php if ($seat_managed) { ?>
                                <option value="managed" <?= $seat_source === 'managed' ? 'selected' : '' ?>>Managed devices - the client's devices in your RMM (<?= intval($seat_options['managed']) ?> now)</option>
                            <?php } ?>
                            <option value="license" <?= $seat_source === 'license' ? 'selected' : '' ?> <?= $seat_options['licenses'] || $seat_source === 'license' ? '' : 'disabled' ?>>License seats - one of the client's licenses<?= $seat_options['licenses'] ? '' : ' (they have none)' ?></option>
                        </select>
                    </div>
                    <div class="form-text">Counted again each time an invoice is made, so a per-user or per-device line bills what the client has that month. Devices that are lost, stolen or retired aren't counted.</div>
                </div>
                <div class="col-12" data-seat-for="contacts" hidden>
                    <label class="form-label">Which contacts</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                        <select class="form-select select2" name="seat_tag" data-seat-input>
                            <option value="0">All of them</option>
                            <?php foreach ($seat_options['contact_tags'] as $tag_id => $tag) { ?>
                                <option value="<?= $tag_id ?>" <?= $seat_source === 'contacts' && intval($seat_filter['tag'] ?? 0) === $tag_id ? 'selected' : '' ?>>Tagged <?= escapeHtml($tag['tag_name']) ?> (<?= intval($tag['n']) ?>)</option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="form-text">Tag the contacts you bill for - "Licensed user", "Staff" - to leave out the rest.</div>
                </div>
                <div class="col-12" data-seat-for="assets" hidden>
                    <label class="form-label">Which devices</label>
                    <div class="d-flex flex-wrap gap-2 mb-2">
                        <?php foreach ($seat_options['asset_types'] as $asset_type => $asset_count) {
                            $type_id = 'seatType' . substr(md5($asset_type), 0, 8); ?>
                            <input type="checkbox" class="btn-check" name="seat_types[]" value="<?= escapeHtml($asset_type) ?>" id="<?= $type_id ?>" autocomplete="off" data-seat-input
                                <?= $seat_source === 'assets' && in_array($asset_type, $seat_filter['types'] ?? [], true) ? 'checked' : '' ?>>
                            <label class="btn btn-sm btn-outline-secondary" for="<?= $type_id ?>"><i class="fas fa-fw fa-<?= getAssetIcon($asset_type) ?> me-1"></i><?= escapeHtml($asset_type) ?> <span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis ms-1"><?= number_format(intval($asset_count)) ?></span></label>
                        <?php } ?>
                        <?php if (!$seat_options['asset_types']) { ?>
                            <span class="small text-body-secondary">The client has no devices yet.</span>
                        <?php } ?>
                    </div>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                        <select class="form-select select2" name="seat_tag" data-seat-input>
                            <option value="0">Any tag</option>
                            <?php foreach ($seat_options['asset_tags'] as $tag_id => $tag) { ?>
                                <option value="<?= $tag_id ?>" <?= $seat_source === 'assets' && intval($seat_filter['tag'] ?? 0) === $tag_id ? 'selected' : '' ?>>Tagged <?= escapeHtml($tag['tag_name']) ?> (<?= intval($tag['n']) ?>)</option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="form-text">No types ticked counts every device - tick Desktop and Laptop for a per-workstation line, Server and Virtual Machine for per-server.</div>
                </div>
                <?php if ($seat_managed) { ?>
                    <div class="col-12" data-seat-for="managed" hidden>
                        <label class="form-label">Which managed devices</label>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <?php foreach ($seat_options['managed_types'] as $asset_type => $asset_count) {
                                $type_id = 'seatManagedType' . substr(md5($asset_type), 0, 8); ?>
                                <input type="checkbox" class="btn-check" name="seat_types[]" value="<?= escapeHtml($asset_type) ?>" id="<?= $type_id ?>" autocomplete="off" data-seat-input
                                    <?= $seat_source === 'managed' && in_array($asset_type, $seat_filter['types'] ?? [], true) ? 'checked' : '' ?>>
                                <label class="btn btn-sm btn-outline-secondary" for="<?= $type_id ?>"><i class="fas fa-fw fa-<?= getAssetIcon($asset_type) ?> me-1"></i><?= escapeHtml($asset_type) ?> <span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis ms-1"><?= number_format(intval($asset_count)) ?></span></label>
                            <?php } ?>
                            <?php if (!$seat_options['managed_types']) { ?>
                                <span class="small text-body-secondary">None of the client's devices are in your RMM yet - link the client on its RMM provider's Clients page.</span>
                            <?php } ?>
                        </div>
                        <div class="row g-2">
                            <div class="<?= $seat_rmm_pick ? 'col-sm-6' : 'col-12' ?>">
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                                    <select class="form-select select2" name="seat_tag" data-seat-input>
                                        <option value="0">Any tag</option>
                                        <?php foreach ($seat_options['managed_tags'] as $tag_id => $tag) { ?>
                                            <option value="<?= $tag_id ?>" <?= $seat_source === 'managed' && intval($seat_filter['tag'] ?? 0) === $tag_id ? 'selected' : '' ?>>Tagged <?= escapeHtml($tag['tag_name']) ?> (<?= intval($tag['n']) ?>)</option>
                                        <?php } ?>
                                    </select>
                                </div>
                            </div>
                            <?php if ($seat_rmm_pick) { ?>
                                <div class="col-sm-6">
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-fw fa-laptop-medical"></i></span>
                                        <select class="form-select select2" name="seat_rmm" data-seat-input>
                                            <?php if ($seat_rmm_gone) { ?>
                                                <option value="<?= $seat_rmm ?>" selected>The RMM provider it counted is gone - pick another</option>
                                            <?php } ?>
                                            <option value="0" <?= !$seat_rmm ? 'selected' : '' ?>>In any RMM (<?= intval($seat_options['managed']) ?>)</option>
                                            <?php foreach ($seat_options['rmm_providers'] as $provider_id => $provider) { ?>
                                                <option value="<?= $provider_id ?>" <?= $seat_rmm === $provider_id ? 'selected' : '' ?>>In <?= escapeHtml($provider['name']) ?> (<?= intval($provider['n']) ?>)</option>
                                            <?php } ?>
                                        </select>
                                    </div>
                                </div>
                            <?php } ?>
                        </div>
                        <div class="form-text">The client's devices your RMM has - one it no longer has stops counting. No types ticked counts every one.</div>
                    </div>
                <?php } ?>
                <div class="col-12" data-seat-for="license" hidden>
                    <div class="row g-3">
                        <div class="col-sm-8">
                            <label class="form-label">License</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-cube"></i></span>
                                <select class="form-select select2" name="seat_software_id" data-seat-input>
                                    <?php if ($seat_source === 'license' && !isset($seat_options['licenses'][intval($seat_filter['software_id'] ?? 0)])) { ?>
                                        <option value="0" selected disabled>The license it counted is gone - pick another</option>
                                    <?php } ?>
                                    <?php foreach ($seat_options['licenses'] as $software_id => $license) { ?>
                                        <option value="<?= $software_id ?>" <?= intval($seat_filter['software_id'] ?? 0) === $software_id ? 'selected' : '' ?>><?= escapeHtml($license['software_name']) ?> (<?= intval($license['used']) ?> in use<?= intval($license['software_seats']) ? ' of ' . intval($license['software_seats']) : '' ?>)</option>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label">Count</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-calculator"></i></span>
                                <select class="form-select select2" name="seat_count" data-seat-input>
                                    <option value="used">Seats in use</option>
                                    <option value="total" <?= ($seat_filter['count'] ?? '') === 'total' ? 'selected' : '' ?>>Seats bought</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-4" data-seat-for="any" hidden>
                    <label class="form-label">At least</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-arrow-down"></i></span>
                        <input type="text" class="form-control text-end" name="seat_minimum" inputmode="decimal" value="<?= $seat_minimum ? billingQuantity($seat_minimum) : '' ?>" placeholder="0" data-seat-input>
                    </div>
                    <div class="form-text">A contract's minimum.</div>
                </div>
                <div class="col-sm-8 d-flex align-items-center" data-seat-for="any" hidden>
                    <div class="small" data-seat-preview></div>
                </div>
            <?php } ?>
            <?php if ($type === 'quote') { // what it costs you and how its price comes from that (functions/quote_pricing.php) ?>
                <?= quotePricingFields($item, $currency) ?>
            <?php } ?>
            <?php if ($type === 'quote' && quoteImagesShown()) { // its picture (functions/quote_images.php) ?>
                <?= quoteImageField('item_image', $item['item_image'] ?? '', 'Shown beside the line, on the quote and its PDF.') ?>
            <?php } ?>
            <div class="col-sm-4">
                <label class="form-label">Quantity <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-hashtag"></i></span>
                    <input type="text" class="form-control text-end" name="qty" inputmode="decimal" value="<?= $quantity ?>" required data-line-qty>
                </div>
            </div>
            <div class="col-sm-4">
                <label class="form-label">Price <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                    <input type="text" class="form-control text-end" name="price" inputmode="decimal" value="<?= $price ?>" required data-line-price>
                </div>
                <div class="form-text">Each, in <?= escapeHtml($currency) ?>. A credit can be negative.</div>
            </div>
            <div class="col-sm-4">
                <label class="form-label">Tax</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-percent"></i></span>
                    <select class="form-select select2" name="tax_id" data-line-tax>
                        <?= taxOptionsHtml($taxes, $item['item_tax_id']) ?>
                    </select>
                </div>
            </div>
        </div>
        <?php if ($minimum !== false) { ?>
            <div class="mt-3 pt-3 border-top" data-line-minimum>
                <input type="hidden" name="minimum_set" value="1">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" name="minimum_on" value="1" id="lineMinimum<?= $item_id ?>"<?= $minimum ? ' checked' : '' ?>>
                    <label class="form-check-label" for="lineMinimum<?= $item_id ?>">Minimum commit - this line tops the <?= ['invoice' => 'invoice', 'quote' => 'quote', 'recurring' => 'recurring invoice'][$type] ?> up to a minimum</label>
                </div>
                <div class="row g-3 mt-0" data-line-minimum-amount<?= $minimum ? '' : ' hidden' ?>>
                    <div class="col-sm-4">
                        <label class="form-label">Minimum <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-arrow-up"></i></span>
                            <input type="text" class="form-control text-end" name="minimum" inputmode="decimal" placeholder="300.00" value="<?= $minimum ? number_format(floatval($minimum), 2, '.', '') : '' ?>">
                        </div>
                    </div>
                    <div class="col-sm-8 small text-body-secondary">
                        Its price is the minimum less every other line<?= $type === 'quote' ? ' billed as often as it is' : '' ?>, before tax and discount - never below <?= escapeHtml(billingMoney(0, $currency)) ?>, worked out again as the lines change<?= $type === 'recurring' ? ' and on each invoice it makes' : '' ?>. Its quantity is 1, and a percentage discount leaves it out.
                        <?php if ($minimum_figure) { ?>
                            <div class="fw-semibold text-body mt-1">The other lines come to <?= escapeHtml(billingMoney($minimum_figure['others'], $currency)) ?> - <?= $minimum_figure['top_up'] > 0 ? 'it tops them up by ' . escapeHtml(billingMoney($minimum_figure['top_up'], $currency)) : 'the minimum is met' ?>.</div>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>
        <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top">
            <span class="text-body-secondary">The line comes to</span>
            <span class="fs-5 fw-semibold itflow-money" data-line-preview><?= escapeHtml(billingMoney($item['item_total'], $currency)) ?></span>
        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<script>
(function () {
    var form = document.querySelector('form[data-billing-line-form]:not([data-wired])');
    if (!form) {
        return;
    }
    form.setAttribute('data-wired', '1');
    if (typeof itflowBillingLineForm === 'function') {
        itflowBillingLineForm(form, { currency: <?= json_encode($currency) ?>, locale: <?= json_encode(str_replace('_', '-', (string) $session_company_locale)) ?> });
    }
    if (typeof itflowBillingSeatForm === 'function') {
        itflowBillingSeatForm(form, <?= intval($doc_id) ?>);
    }
    if (typeof itflowBillingPricingForm === 'function') {
        itflowBillingPricingForm(form, { currency: <?= json_encode($currency) ?>, locale: <?= json_encode(str_replace('_', '-', (string) $session_company_locale)) ?> });
    }
    // A minimum commit: its quantity is 1 and its price is worked out, so neither is typed
    var minimum = form.querySelector('[name="minimum_on"]');
    if (minimum) {
        var qty = form.querySelector('[data-line-qty]'), price = form.querySelector('[data-line-price]');
        var sync = function () {
            form.querySelector('[data-line-minimum-amount]').hidden = !minimum.checked;
            form.querySelector('[name="minimum"]').required = minimum.checked;
            qty.readOnly = price.readOnly = minimum.checked;
            if (minimum.checked) {
                qty.value = '1';
                qty.dispatchEvent(new Event('input', { bubbles: true }));
            }
        };
        minimum.addEventListener('change', sync);
        sync();
    }
})();
</script>

<?php
require_once '../../../includes/modal_footer.php';
