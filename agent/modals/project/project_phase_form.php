<?php

/*
 * The fields of Add Phase and Edit Phase - included by project_phase_add.php
 * and project_phase_edit.php, which set $form (the values, raw) and $project.
 * Its dates default to inside the project's, and its budget is a share of the
 * project's when the project has one.
 */

isset($mysqli) || die("Direct file access is not allowed");

$budget_value = floatval($form['project_phase_budget_hours'] ?? 0) > 0 ? rtrim(rtrim(number_format(floatval($form['project_phase_budget_hours']), 2, '.', ''), '0'), '.') : '';

?>

<div class="mb-3">
    <label class="form-label">Name <strong class="text-danger">*</strong></label>
    <div class="input-group">
        <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
        <input type="text" class="form-control" name="name" placeholder="Discovery, Build, Cutover..." maxlength="200" value="<?= escapeHtml($form['project_phase_name'] ?? '') ?>" required autofocus>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-md-6">
        <label class="form-label">Start</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-play"></i></span>
            <input type="date" class="form-control" name="start" value="<?= escapeHtml($form['project_phase_start'] ?? '') ?>" max="2999-12-31">
        </div>
    </div>
    <div class="col-md-6">
        <label class="form-label">Due</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-flag-checkered"></i></span>
            <input type="date" class="form-control" name="due_date" value="<?= escapeHtml($form['project_phase_due'] ?? '') ?>" max="2999-12-31">
        </div>
    </div>
</div>

<div class="mb-0">
    <label class="form-label">Budget</label>
    <div class="input-group">
        <span class="input-group-text"><i class="fas fa-fw fa-hourglass-half"></i></span>
        <input type="number" class="form-control" name="budget_hours" min="0" max="999999" step="0.25" inputmode="decimal" placeholder="None" value="<?= escapeHtml($budget_value) ?>">
        <span class="input-group-text">hours</span>
    </div>
    <?php if (floatval($project['project_budget_hours'] ?? 0) > 0) { ?>
        <div class="form-text">Of the project's <?= projectHoursText(floatval($project['project_budget_hours']) * 3600) ?> - time logged on the phase's tickets counts against both.</div>
    <?php } else { ?>
        <div class="form-text">Time logged on the phase's tickets counts against it.</div>
    <?php } ?>
</div>
