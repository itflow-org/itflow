<?php
/*
 * Rack form fields - shared by rack_add.php and rack_edit.php, which set the
 * $rack_* values (empty for a new rack) and $client_id before including this.
 * Should not be accessed directly.
 */

isset($mysqli) || die("Direct file access is not allowed");

?>

<ul class="nav nav-pills nav-fill flex-nowrap overflow-auto mb-3 itflow-asset-form-tabs" role="tablist">
    <li class="nav-item">
        <a class="nav-link active" data-bs-toggle="pill" href="#rackFormDetails"><i class="fas fa-fw fa-server me-2 d-none d-lg-inline"></i>Details</a>
    </li>
    <li class="nav-item">
        <a class="nav-link" data-bs-toggle="pill" href="#rackFormPhotos"><i class="fas fa-fw fa-camera me-2 d-none d-lg-inline"></i>Photos &amp; Notes</a>
    </li>
</ul>

<div class="tab-content">

    <div class="tab-pane fade show active" id="rackFormDetails">

        <div class="row g-3">

            <div class="col-md-7">
                <label class="form-label">Name <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-server"></i></span>
                    <input type="text" class="form-control" name="name" placeholder="MDF-RACK-01" maxlength="200" value="<?= $rack_name ?>" required autofocus>
                </div>
            </div>

            <div class="col-md-5">
                <label class="form-label">Type <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-server"></i></span>
                    <select class="form-select select2" name="type" required>
                        <option value="">- Select a type -</option>
                        <?php // Rack types from Admin > Lists > Categories - one the rack has that is archived or isn't a type any more stays an option, or the required select would change it on every edit ?>
                        <?= categoryOptionsHtml('rack_type', html_entity_decode($rack_type, ENT_QUOTES, 'UTF-8')) ?>
                    </select>
                    <?= categoryAddButtonHtml('rack_type') ?>
                </div>
            </div>

            <div class="col-md-4">
                <label class="form-label">Height <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-arrows-alt-v"></i></span>
                    <input type="number" class="form-control" name="units" placeholder="42" min="<?= max(1, $rack_highest_used_unit) ?>" max="70" value="<?= $rack_units ?: '' ?>" required>
                    <span class="input-group-text">U</span>
                </div>
                <?php if ($rack_highest_used_unit > 0) { ?>
                    <div class="form-text">In use up to U<?= $rack_highest_used_unit ?></div>
                <?php } ?>
            </div>

            <div class="col-md-8">
                <label class="form-label">Unit numbering</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-sort-numeric-down"></i></span>
                    <select class="form-select select2" name="units_descending">
                        <option value="0" <?php if (!$rack_units_descending) { echo "selected"; } ?>>U1 at the bottom (standard)</option>
                        <option value="1" <?php if ($rack_units_descending) { echo "selected"; } ?>>U1 at the top</option>
                    </select>
                </div>
            </div>

            <div class="col-md-7">
                <label class="form-label">Model</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-box"></i></span>
                    <input type="text" class="form-control" name="model" placeholder="APC NetShelter SX 42U" maxlength="200" value="<?= $rack_model ?>">
                </div>
            </div>

            <div class="col-md-5">
                <label class="form-label">Depth</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-ruler"></i></span>
                    <input type="text" class="form-control" name="depth" placeholder="1070 mm" maxlength="50" value="<?= $rack_depth ?>">
                </div>
            </div>

            <div class="col-md-6">
                <label class="form-label">Location</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-map-marker-alt"></i></span>
                    <select class="form-select select2" name="location">
                        <option value="">- Select a location -</option>
                        <?php
                        $sql = mysqli_query($mysqli, "SELECT location_id, location_name FROM locations WHERE location_archived_at IS NULL AND location_client_id = $client_id ORDER BY location_name ASC");
                        while ($row = mysqli_fetch_assoc($sql)) {
                            $location_id_select = intval($row['location_id']);
                            $location_name_select = escapeHtml($row['location_name']);
                            ?>
                            <option value="<?= $location_id_select ?>" <?php if ($rack_location_id === $location_id_select) { echo "selected"; } ?>><?= $location_name_select ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>

            <div class="col-md-6">
                <label class="form-label">Where in the building</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-door-open"></i></span>
                    <input type="text" class="form-control" name="physical_location" placeholder="2nd floor, comms closet B" maxlength="200" value="<?= $rack_physical_location ?>">
                </div>
            </div>

            <div class="col-md-6">
                <label class="form-label">Power budget</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-bolt"></i></span>
                    <input type="number" class="form-control" name="power_capacity" placeholder="1440" min="0" max="1000000" value="<?= $rack_power_capacity ?: '' ?>">
                    <span class="input-group-text">W</span>
                </div>
                <div class="form-text">What the circuit or UPS feeding this rack can supply. Leave empty to skip power tracking.</div>
            </div>

            <div class="col-md-6">
                <label class="form-label">Description</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-align-left"></i></span>
                    <input type="text" class="form-control" name="description" placeholder="Main comms rack" maxlength="500" value="<?= $rack_description ?>">
                </div>
            </div>

        </div>

    </div>

    <div class="tab-pane fade" id="rackFormPhotos">

        <div class="row g-3 mb-3">
            <?php foreach (['front' => ['file', 'remove_photo', $rack_photo], 'rear' => ['file_rear', 'remove_photo_rear', $rack_photo_rear]] as $photo_side => [$photo_field, $photo_remove_field, $photo_current]) { ?>
                <div class="col-md-6">
                    <label class="form-label d-block"><?= ucfirst($photo_side) ?> photo</label>
                    <?= pictureField($photo_field, $photo_current ? $photo_remove_field : '', $photo_current ? picturePhoto('../uploads/clients/' . intval($client_id) . '/' . html_entity_decode($photo_current), ucfirst($photo_side) . ' of the rack') : picturePhotoEmpty(),
                        picturePhotoEmpty(), ['title' => ucfirst($photo_side) . ' photo', 'shapes' => '4:3,3:4,whole', 'box' => 'wide']) ?>
                </div>
            <?php } ?>
        </div>

        <label class="form-label">Notes</label>
        <textarea class="form-control" rows="6" placeholder="Keys, access, who to call at the site, power circuit numbers..." name="notes"><?= $rack_notes ?></textarea>

    </div>

</div>
