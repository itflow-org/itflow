<?php

require_once '../../../includes/modal_header.php';

// Filters
$leads_filter = intval($_GET['lead'] ?? 0);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-user-plus me-2"></i>New <?php if($leads_filter == 0){ echo "Client"; } else { echo "Lead"; } ?></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<ul class="nav nav-pills nav-fill flex-nowrap overflow-auto px-3 pt-3 itflow-asset-form-tabs" role="tablist">
    <li class="nav-item">
        <a class="nav-link active" data-bs-toggle="pill" href="#pills-details"><i class="fas fa-fw fa-user-friends me-2 d-none d-lg-inline"></i>Details</a>
    </li>
    <li class="nav-item">
        <a class="nav-link" data-bs-toggle="pill" href="#pills-location"><i class="fas fa-fw fa-map-marker-alt me-2 d-none d-lg-inline"></i>Location</a>
    </li>
    <li class="nav-item">
        <a class="nav-link" data-bs-toggle="pill" href="#pills-contact" id="contactNavPill"><i class="fas fa-fw fa-user me-2 d-none d-lg-inline"></i>Contact</a>
    </li>
    <?php if ($config_module_enable_accounting) { ?>
        <li class="nav-item">
            <a class="nav-link" data-bs-toggle="pill" href="#pills-billing"><i class="fas fa-fw fa-file-invoice-dollar me-2 d-none d-lg-inline"></i>Billing</a>
        </li>
    <?php } ?>
    <li class="nav-item">
        <a class="nav-link" data-bs-toggle="pill" href="#pills-notes"><i class="fas fa-fw fa-sticky-note me-2 d-none d-lg-inline"></i>Notes</a>
    </li>
</ul>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <div class="modal-body">

        <div class="tab-content">

            <div class="tab-pane fade show active" id="pills-details">

                <div class="mb-3">
                    <label class="form-label">Name <strong class="text-danger">*</strong> / <span class="text-secondary">Is Lead</span></label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                        <input type="text" class="form-control" name="name" id="client_name" placeholder="Name or Company" maxlength="200" onfocusout="checkClientDuplicate()" required autofocus>
                            <div class="input-group-text">
                                <input class="form-check-input" type="checkbox" name="lead" value="1" <?php if($leads_filter == 1){ echo "checked"; } ?>>
                            </div>
                    </div>
                    <div class="mt-2">
                        <span class="text-info" id="client_duplicate_info"></span>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Shortened name</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-id-badge"></i></span>
                        <input type="text" class="form-control" name="abbreviation" placeholder="Up to 6 characters, such as RDG" maxlength="6" oninput="this.value = this.value.toUpperCase()">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Industry</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-briefcase"></i></span>
                        <input type="text" class="form-control" name="type" placeholder="Healthcare, Legal, Construction" maxlength="200">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Referral</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-link"></i></span>
                        <select class="form-select select2" data-tags="true" name="referral">
                            <option value="">- Select a referral -</option>
                            <?= categoryOptionsHtml('Referral') ?>
                        </select>
                        <?= categoryAddButtonHtml('Referral') ?>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Website</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-globe"></i></span>
                        <input type="text" inputmode="url" class="form-control" name="website" placeholder="example.com" maxlength="200">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Tags</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-tags"></i></span>
                        <select class="form-select select2" name="tags[]" data-placeholder="- Select tags -" multiple<?= !empty($session_is_admin) ? ' data-tags="true"' : '' ?>>
                            <?= tagOptionsHtml('client', []) ?>
                        </select>
                    </div>
                </div>

            </div>

            <div class="tab-pane fade" id="pills-location">

                <div class="mb-3">
                    <label class="form-label">Address</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-map-marker-alt"></i></span>
                        <input type="text" class="form-control" name="address" placeholder="Street Address" maxlength="200">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">City</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-city"></i></span>
                        <input type="text" class="form-control" name="city" placeholder="City" maxlength="200">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">State / province</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-flag"></i></span>
                        <input type="text" class="form-control" name="state" placeholder="State or Province" maxlength="200">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Postal code</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-mail-bulk"></i></span>
                        <input type="text" class="form-control" name="zip" placeholder="Zip or Postal Code" maxlength="200">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Country</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-globe-americas"></i></span>
                        <select class="form-select select2" name="country">
                            <option value="">- Select a country -</option>
                            <?php foreach($countries_array as $country_name) { ?>
                                <option <?php if ($session_company_country == $country_name) { echo "selected"; } ?>  data-iso2="<?= $country_iso2_array[$country_name] ?? '' ?>"><?= $country_name ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>


                <label class="form-label">Location Phone / <span class="text-secondary">Extension</span></label>
                <div class="row g-2">
                    <div class="col-9">
                        <div class="mb-3">
                            <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-phone"></i></span>
                                <input type="hidden" name="location_phone_country_code">
                                <input type="tel" class="form-control" name="location_phone" placeholder="Phone Number" maxlength="200" data-itflow-phone="location_phone_country_code" data-itflow-phone-country-select="country">
                            </div>
                        </div>
                    </div>
                    <div class="col-3">
                        <div class="mb-3">
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-hashtag"></i></span>
                                <input type="text" class="form-control" name="location_extension" placeholder="ext." maxlength="200" aria-label="Extension">
                            </div>
                        </div>
                    </div>
                </div>

                <label class="form-label">Location fax</label>
                <div class="row g-2">
                    <div class="col-9">
                        <div class="mb-3">
                            <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-fax"></i></span>
                                <input type="hidden" name="location_fax_country_code">
                                <input type="tel" class="form-control" name="location_fax" placeholder="Fax Number" maxlength="200" data-itflow-phone="location_fax_country_code" data-itflow-phone-country-select="country">
                            </div>
                        </div>
                    </div>
                </div>

            </div>

            <div class="tab-pane fade" id="pills-contact">

                <div class="mb-3">
                    <label class="form-label">Primary contact <strong class="text-danger">*</strong></label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                        <input type="text" class="form-control" id="primaryContact" name="contact" placeholder="Primary Contact Person" maxlength="200" required autofocus>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Title</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-id-badge"></i></span>
                        <input type="text" class="form-control" name="title" placeholder="Title" maxlength="200">
                    </div>
                </div>

                <label class="form-label">Contact Phone / <span class="text-secondary">Extension</span></label>
                <div class="row g-2">
                    <div class="col-9">
                        <div class="mb-3">
                            <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-phone"></i></span>
                                <input type="hidden" name="contact_phone_country_code">
                                <input type="tel" class="form-control" name="contact_phone" placeholder="Phone Number" maxlength="200" data-itflow-phone="contact_phone_country_code">
                            </div>
                        </div>
                    </div>
                    <div class="col-3">
                        <div class="mb-3">
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-hashtag"></i></span>
                                <input type="text" class="form-control" name="contact_extension" placeholder="ext." maxlength="200" aria-label="Extension">
                            </div>
                        </div>
                    </div>
                </div>

                <label class="form-label">Mobile</label>
                <div class="row g-2">
                    <div class="col-9">
                        <div class="mb-3">
                            <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-fw fa-mobile-alt"></i></span>
                                <input type="hidden" name="contact_mobile_country_code">
                                <input type="tel" class="form-control" name="contact_mobile" placeholder="Mobile Phone Number" maxlength="200" data-itflow-phone="contact_mobile_country_code">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Contact email</label>
                    <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-envelope"></i></span>
                        <input type="email" class="form-control" name="contact_email" placeholder="Contact's Email Address" maxlength="200">
                    </div>
                </div>

            </div>

            <?php if ($config_module_enable_accounting) { ?>

                <div class="tab-pane fade" id="pills-billing">

                    <?php require __DIR__ . '/client_contract_pick.php'; ?>

                    <?php $terms_note_client_id = 0; require __DIR__ . '/client_terms_note.php'; ?>

                    <div class="mb-3">
                        <label class="form-label">Tax ID</label>
                        <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-fw fa-balance-scale"></i></span>
                            <input type="text" class="form-control" name="tax_id_number" placeholder="Tax ID Number" maxlength="255">
                        </div>
                    </div>

                    <?php
                    $client_tax = [];
                    $client_tax_key = 'New';
                    require __DIR__ . '/client_tax_fields.php';
                    ?>

                    <div class="mb-3">
                        <input type="hidden" name="reminders_field" value="1">
                        <div class="form-check form-switch">
                            <input type="checkbox" class="form-check-input" name="reminders" value="1" id="clientRemindersNew" checked>
                            <label class="form-check-label" for="clientRemindersNew">Payment reminders and statements</label>
                        </div>
                        <div class="form-text">Emailed as set in Invoice Settings. Off, this client gets neither - invoices can still be sent by hand.</div>
                    </div>

                    <?php
                    $client_card_fee_exempt = false;
                    $client_card_fee_key = 'New';
                    require __DIR__ . '/client_card_fee_field.php';
                    ?>


                </div>

            <?php } ?>

            <div class="tab-pane fade" id="pills-notes">
                <div class="mb-3">
                    <textarea class="form-control" rows="10" name="notes" placeholder="Anything worth knowing about them"></textarea>
                </div>

            </div>

        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_client" class="btn btn-primary fw-bold" onclick="promptPrimaryContact()"><i class="fas fa-check me-2"></i>Create</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<script>
    // Checks/prompts that the primary contact field (required) is populated
    function promptPrimaryContact() {
        let primaryContactField = document.getElementById("primaryContact").value;
        if (primaryContactField == null || primaryContactField === "") {
            document.getElementById("contactNavPill").click();
        }
    }
</script>

<script>
    // Checks for duplicate clients
    function checkClientDuplicate() {
        var name = document.getElementById("client_name").value;
        //Send a GET request to ajax.php as ajax.php?client_duplicate_check=true&name=NAME
        itflowGet(
            "ajax.php",
            {client_duplicate_check: 'true', name: name},
            function(data) {
                //If we get a response from ajax.php, parse it as JSON
                const client_duplicate_data = JSON.parse(data);
                document.getElementById("client_duplicate_info").innerHTML = client_duplicate_data.message;
            }
        );
    }
</script>

<?php
require_once '../../../includes/modal_footer.php';
