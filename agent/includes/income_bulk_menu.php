<?php
/*
 * The Payments list's Bulk Action menu - shown once rows are ticked (js/bulk_actions.js).
 * Edit the category, account, payment method and client of the ticked rows,
 * or delete the other income among them. A payment's category is its invoice's,
 * its client is the invoice's, and it is deleted from the invoice.
 */
isset($mysqli) || die("Direct file access is not allowed");
?>
<div class="dropdown" id="bulkActionButton" hidden>
    <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
        <i class="fas fa-fw fa-layer-group"></i><span class="d-none d-xxl-inline ms-1">Bulk Action</span> (<span id="selectedCount">0</span>)
    </button>
    <div class="dropdown-menu dropdown-menu-end">
        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/income/income_bulk_edit.php" data-bulk="true"><i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit</a>
        <?php if (incomeCanDelete()) { ?>
            <div class="dropdown-divider"></div>
            <button class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Delete the ticked payments?" type="submit" form="bulkActions" name="bulk_delete_income"
                data-confirm-text="The other payments ticked go for good, out of the account balances and the reports. A payment ticked with it stays - a payment is deleted from its invoice."><i class="fas fa-fw fa-trash me-2"></i>Delete</button>
        <?php } ?>
    </div>
</div>
