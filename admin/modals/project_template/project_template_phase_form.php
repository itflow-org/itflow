<?php

/*
 * The fields of a project template's Add Phase and Edit Phase - included by
 * project_template_phase_add.php and project_template_phase_edit.php, which
 * set $form (the values, raw). A project raised from the template gets its
 * phases end to end from its start, each as many days long as it says.
 */

isset($mysqli) || die("Direct file access is not allowed");

$budget_value = floatval($form['project_template_phase_budget_hours'] ?? 0) > 0 ? rtrim(rtrim(number_format(floatval($form['project_template_phase_budget_hours']), 2, '.', ''), '0'), '.') : '';

?>

<div class="mb-3">
    <label class="form-label">Name <strong class="text-danger">*</strong></label>
    <div class="input-group">
        <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
        <input type="text" class="form-control" name="name" placeholder="Discovery, Build, Cutover..." maxlength="200" value="<?= escapeHtml($form['project_template_phase_name'] ?? '') ?>" required autofocus>
    </div>
</div>

<div class="row g-3">
    <div class="col-md-6">
        <label class="form-label">Length</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-calendar-week"></i></span>
            <input type="number" class="form-control" name="days" min="0" max="3650" step="1" placeholder="No dates" value="<?= intval($form['project_template_phase_days'] ?? 0) ?: '' ?>">
            <span class="input-group-text">days</span>
        </div>
        <div class="form-text">Its dates on a project - end to end from the project's start. Empty leaves it without dates.</div>
    </div>
    <div class="col-md-6">
        <label class="form-label">Budget</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-hourglass-half"></i></span>
            <input type="number" class="form-control" name="budget_hours" min="0" max="999999" step="0.25" inputmode="decimal" placeholder="None" value="<?= escapeHtml($budget_value) ?>">
            <span class="input-group-text">hours</span>
        </div>
    </div>
</div>
