<?php

/*
 * A part used on a ticket - new (?ticket_id=), or one still to bill (?id=). From Products, with how many are on
 * the shelf, or written in; how many, and the asset it went into. Only someone with Sales access sees or sets
 * its price - a technician adds parts without it, and one written in is priced by whoever bills the ticket.
 * Posts ticket_part_save (functions/ticket_parts.php).
 */

require_once '../../../includes/modal_header.php';

$part = intval($_GET['id'] ?? 0) ? ticketPartRow(intval($_GET['id'])) : null;
if (intval($_GET['id'] ?? 0) && !$part) {
    exit(json_encode(['error' => 'That part is no longer on the ticket.']));
}
$ticket = ticketForModal($part ? $part['ticket_part_ticket_id'] : ($_GET['ticket_id'] ?? 0), 2);
$ticket_id = intval($ticket['ticket_id']);
$reference = ticketReference($ticket);
if (!ticketPartsReady()) {
    exit(json_encode(['error' => 'Parts on tickets come with the database update to 4.8.5 - run it first.']));
}
if (!$client_id) {
    exit(json_encode(['error' => "Parts are billed to the ticket's client - move $reference to a client first."]));
}
if ($part && ticketPartState($part) !== 'to_bill') {
    exit(json_encode(['error' => ticketPartState($part) === 'billed' ? 'It is billed on ' . $part['invoice_prefix'] . $part['invoice_number'] . ' - change it there.' : "It was left off the bill, so it can't be changed."]));
}
$can_price = ticketPartCanPrice(2);
$can_see_price = ticketPartCanPrice(1);
$product_id = $part ? intval($part['ticket_part_product_id']) : 0;
$asset_id = $part ? intval($part['ticket_part_asset_id']) : 0;
$currency = (string) $session_company_currency;

// Products that are bought once - not the ones billed each month - with what is on the shelf
$products = [];
$sql = mysqli_query($mysqli, "SELECT product_id, product_name, product_code, product_description, product_price, product_track_stock, " . productStockSql() . " AS product_stock
    FROM products WHERE (product_archived_at IS NULL AND (product_frequency IS NULL OR product_frequency = ''))" . ($product_id ? " OR product_id = $product_id" : '') . "
    ORDER BY product_name");
while ($row = mysqli_fetch_assoc($sql)) {
    $products[intval($row['product_id'])] = $row;
}
// The client's assets, the ticket's own first
$assets = [];
$sql = mysqli_query($mysqli, "SELECT asset_id, asset_name, asset_type, asset_make, asset_model,
        EXISTS (SELECT 1 FROM ticket_assets WHERE ticket_id = $ticket_id AND ticket_assets.asset_id = assets.asset_id) AS on_ticket
    FROM assets WHERE asset_client_id = $client_id AND (asset_archived_at IS NULL" . ($asset_id ? " OR asset_id = $asset_id" : '') . ")
    ORDER BY on_ticket DESC, asset_name");
while ($row = mysqli_fetch_assoc($sql)) {
    $assets[intval($row['asset_id'])] = $row;
}
$form_id = 'ticketPart' . ($part ? intval($part['ticket_part_id']) : 'New');

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-box-open me-2"></i><?= $part ? 'Edit Part' : 'Add a Part' ?> <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($reference) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off" id="<?= $form_id ?>">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
    <?php if ($part) { ?><input type="hidden" name="ticket_part_id" value="<?= intval($part['ticket_part_id']) ?>"><?php } ?>

    <div class="modal-body">
        <div class="row g-3">
            <div class="col-12">
                <label class="form-label">Product</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-box"></i></span>
                    <select class="form-select select2" name="product_id" data-part-product>
                        <option value="0">- Not in Products - say what it is below -</option>
                        <?php foreach ($products as $option_id => $row) {
                            $about = [];
                            if (trim((string) $row['product_code']) !== '') {
                                $about[] = $row['product_code'];
                            }
                            if (intval($row['product_track_stock'])) {
                                $about[] = billingQuantity($row['product_stock']) . ' in stock';
                            }
                            if ($can_see_price) {
                                $about[] = billingMoney($row['product_price'], $currency);
                            } ?>
                            <option value="<?= $option_id ?>" <?= $option_id === $product_id ? 'selected' : '' ?>
                                data-name="<?= escapeHtml($row['product_name']) ?>"
                                data-stock="<?= intval($row['product_track_stock']) ? floatval($row['product_stock']) : '' ?>"
                                <?= $can_price ? 'data-price="' . number_format(floatval($row['product_price']), 2, '.', '') . '"' : '' ?>
                                <?= selectOptionData(['description' => implode(' · ', $about)]) ?>><?= escapeHtml($row['product_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-text" data-part-stock>A product that tracks stock comes off the shelf when the ticket is billed.</div>
            </div>
            <div class="col-12">
                <label class="form-label">Part <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                    <input type="text" class="form-control" name="name" maxlength="200" required value="<?= escapeHtml((string) ($part['ticket_part_name'] ?? '')) ?>" placeholder="What was used - 1 TB SSD, Cat6 cable" data-part-name>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label">Description</label>
                <div class="input-group">
                    <span class="input-group-text align-items-start pt-2"><i class="fas fa-fw fa-align-left"></i></span>
                    <textarea class="form-control" name="description" rows="2" maxlength="2000" placeholder="Serial number, size, what it replaced - goes on the invoice"><?= escapeHtml((string) ($part['ticket_part_description'] ?? '')) ?></textarea>
                </div>
            </div>
            <div class="col-sm-<?= $can_price ? 4 : 5 ?>">
                <label class="form-label">How many <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-hashtag"></i></span>
                    <input type="text" class="form-control text-end" name="quantity" inputmode="decimal" required value="<?= escapeHtml($part ? billingQuantity($part['ticket_part_quantity']) : '1') ?>" data-part-qty>
                </div>
            </div>
            <?php if ($can_price) { ?>
                <div class="col-sm-8">
                    <label class="form-label">Price each</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-fw fa-dollar-sign"></i></span>
                        <input type="text" class="form-control text-end" name="price" inputmode="decimal" value="<?= $part && $part['ticket_part_price'] !== null ? number_format(floatval($part['ticket_part_price']), 2, '.', '') : '' ?>" placeholder="The product's price" data-part-price>
                    </div>
                    <div class="form-text">Left empty, a product's price - or none yet, for one not in Products, to price when the ticket is billed.</div>
                </div>
            <?php } ?>
            <div class="col-sm-<?= $can_price ? 12 : 7 ?>">
                <label class="form-label">Went into</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-desktop"></i></span>
                    <select class="form-select select2" name="asset_id">
                        <option value="0">- Not one asset -</option>
                        <?php foreach ($assets as $option_id => $row) { ?>
                            <option value="<?= $option_id ?>" <?= $option_id === $asset_id ? 'selected' : '' ?><?= selectOptionAsset($row['asset_type'], trim($row['asset_make'] . ' ' . $row['asset_model']) . (intval($row['on_ticket']) ? ' · On this ticket' : '')) ?>><?= escapeHtml($row['asset_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>
        </div>
        <?php if (!$can_price) { ?>
            <div class="form-text mt-3"><i class="fas fa-info-circle me-1"></i>Whoever bills the ticket sees the price - a product's is filled in for them.</div>
        <?php } ?>
    </div>

    <div class="modal-footer">
        <?php if ($part) { ?>
            <a href="post.php?ticket_part_delete=<?= intval($part['ticket_part_id']) ?>&amp;csrf_token=<?= $_SESSION['csrf_token'] ?>" class="btn btn-outline-danger me-auto confirm-link"
                data-confirm-title="Remove this part?" data-confirm-text="<?= escapeHtml(ticketPartLabel($part)) ?> comes off <?= escapeHtml($reference) ?>, so it isn't billed." data-confirm-button="Remove It">
                <i class="fas fa-trash-alt me-2"></i>Remove
            </a>
        <?php } ?>
        <button type="submit" name="ticket_part_save" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i><?= $part ? 'Save' : 'Add Part' ?></button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<script>
(function () {
    var form = document.getElementById('<?= $form_id ?>');
    if (!form || form.dataset.wired) {
        return;
    }
    form.dataset.wired = '1';
    var product = form.querySelector('[data-part-product]');
    var name = form.querySelector('[data-part-name]');
    var qty = form.querySelector('[data-part-qty]');
    var price = form.querySelector('[data-part-price]');
    var stock = form.querySelector('[data-part-stock]');
    var said = stock.textContent;
    var picked = product.value;
    // How many are on the shelf, for one that tracks stock - and a warning when it isn't enough
    function shelf() {
        var option = product.options[product.selectedIndex];
        var onHand = option && option.dataset.stock !== undefined && option.dataset.stock !== '' ? Number(option.dataset.stock) : null;
        var want = Number(String(qty.value).replace(/[\s,]/g, ''));
        stock.className = 'form-text';
        if (onHand === null) {
            stock.textContent = said;
        } else if (!isNaN(want) && want > onHand) {
            stock.className = 'form-text text-danger-emphasis';
            stock.textContent = (onHand > 0 ? 'Only ' + onHand + ' in stock' : 'Out of stock') + " - it can't be billed until more comes in.";
        } else {
            stock.textContent = onHand + ' in stock - it comes off the shelf when the ticket is billed.';
        }
    }
    // A product picked fills in its name, and its price for someone who sets prices
    product.addEventListener('change', function () {
        var option = product.options[product.selectedIndex];
        if (option && option.value !== '0' && option.value !== picked) {
            name.value = option.dataset.name || name.value;
            if (price && option.dataset.price) {
                price.value = option.dataset.price;
            }
        }
        picked = product.value;
        shelf();
    });
    qty.addEventListener('input', shelf);
    shelf();
})();
</script>

<?php
require_once '../../../includes/modal_footer.php';
