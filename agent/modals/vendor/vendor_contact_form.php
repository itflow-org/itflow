<?php
/*
 * A contact at a vendor - shared by vendor_contact_add.php and
 * vendor_contact_edit.php, which set $vendor_contact (raw, empty for a new
 * one) before including this. Posts what vendorContactFormSet()
 * (functions/vendor.php) reads.
 *
 * Should not be accessed directly.
 */

isset($mysqli) || die("Direct file access is not allowed");

$field = function ($key) use ($vendor_contact) {
    return escapeHtml((string) ($vendor_contact["vendor_contact_$key"] ?? ''));
};
$phone = function ($key) use ($vendor_contact) {
    return escapeHtml(formatPhoneNumber((string) ($vendor_contact["vendor_contact_$key"] ?? ''), (string) ($vendor_contact["vendor_contact_{$key}_country_code"] ?? ''), false));
};

?>
<div class="row g-3">
    <div class="col-md-6">
        <label class="form-label">Name <strong class="text-danger">*</strong></label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
            <input type="text" class="form-control" name="name" placeholder="Their full name" maxlength="200" value="<?= $field('name') ?>" required autofocus>
        </div>
    </div>
    <div class="col-md-6">
        <label class="form-label">Title</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-id-badge"></i></span>
            <input type="text" class="form-control" name="title" placeholder="Account manager, support engineer, billing" maxlength="200" value="<?= $field('title') ?>">
        </div>
    </div>
    <div class="col-md-8">
        <label class="form-label">Phone</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-phone"></i></span>
            <input type="hidden" name="phone_country_code" value="<?= $field('phone_country_code') ?>">
            <input type="tel" class="form-control" name="phone" value="<?= $phone('phone') ?>" placeholder="Their direct line" maxlength="200" data-itflow-phone="phone_country_code">
        </div>
    </div>
    <div class="col-md-4">
        <label class="form-label">Extension</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-hashtag"></i></span>
            <input type="text" class="form-control" name="extension" placeholder="Ext." maxlength="200" inputmode="numeric" value="<?= $field('extension') ?>">
        </div>
    </div>
    <div class="col-md-6">
        <label class="form-label">Mobile</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-mobile-alt"></i></span>
            <input type="hidden" name="mobile_country_code" value="<?= $field('mobile_country_code') ?>">
            <input type="tel" class="form-control" name="mobile" value="<?= $phone('mobile') ?>" placeholder="Mobile number" maxlength="200" data-itflow-phone="mobile_country_code">
        </div>
    </div>
    <div class="col-md-6">
        <label class="form-label">Email</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-envelope"></i></span>
            <input type="email" class="form-control" name="email" placeholder="name@vendor.com" maxlength="200" value="<?= $field('email') ?>">
        </div>
    </div>
    <div class="col-12">
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" name="primary" value="1" id="vendorContactPrimary" <?= !empty($vendor_contact['vendor_contact_primary']) ? 'checked disabled' : '' ?>>
            <label class="form-check-label" for="vendorContactPrimary"><i class="fas fa-star text-warning me-1"></i>Main contact</label>
        </div>
        <div class="form-text"><?= !empty($vendor_contact['vendor_contact_primary']) ? 'Make someone else the main contact to change it.' : 'Who purchase orders go to, and who lists show for the vendor. The first person added is it.' ?></div>
    </div>
</div>
