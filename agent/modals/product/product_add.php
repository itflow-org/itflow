<?php

/*
 * New product or service. ?type=service|product picks what it starts as -
 * the window can switch it, and its title follows.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_sales', 2);

$form_product = null;
$form_type = isset(productTypes()[$_GET['type'] ?? '']) ? $_GET['type'] : 'service';

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title" data-product-title><i class="fas fa-fw <?= productTypes()[$form_type]['icon'] ?> me-2"></i>New <span data-product-title-type><?= productTypes()[$form_type]['label'] ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" enctype="multipart/form-data" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="modal-body">
        <?php require __DIR__ . '/product_form.php'; ?>
    </div>

    <div class="modal-footer">
        <button type="submit" name="add_product" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Create</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
