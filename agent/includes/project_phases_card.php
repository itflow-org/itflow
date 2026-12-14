<?php

/*
 * A project's Phases card, on its page (agent/project.php sets $project,
 * $phases, $phase_stats, $can_edit, $can_change_phases, $can_bill, $is_open,
 * $new_ticket_url). Each phase in order: its dates and where it stands, its
 * tickets done and its time against its budget, and its menu - New Ticket,
 * Add Tickets, Edit, the order, Mark Complete or Reopen, Bill and Delete.
 */

isset($mysqli) || die("Direct file access is not allowed");

$project_id = intval($project['project_id']);
$phase_count = count($phases);

?>

<div class="card mb-3 itflow-project-phases" id="projectPhases">
    <div class="card-header py-2 d-flex align-items-center gap-2">
        <h3 class="card-title my-2 me-auto"><i class="fas fa-fw fa-layer-group text-secondary me-2"></i>Phases</h3>
        <?php if ($phases) {
            $phases_done = count(array_filter(array_column($phases, 'project_phase_completed_at'))); ?>
            <span class="small text-body-secondary"><?= $phases_done ?>/<?= $phase_count ?> done</span>
        <?php } ?>
        <?php if ($can_change_phases) { ?>
            <button type="button" class="btn btn-sm btn-outline-secondary ajax-modal d-print-none" data-modal-url="modals/project/project_phase_add.php?project_id=<?= $project_id ?>">
                <i class="fas fa-plus me-1"></i>Phase
            </button>
        <?php } ?>
    </div>
    <?php if ($phases) { ?>
        <div class="list-group list-group-flush">
            <?php foreach ($phases as $phase_id => $phase) {
                $s = $phase_stats[$phase_id] ?? ['tickets' => 0, 'open' => 0, 'done' => 0, 'overdue' => 0, 'seconds' => 0, 'billable_seconds' => 0, 'unbilled_seconds' => 0];
                $state = projectPhaseState($phase);
                $flags = projectPhaseFlags($phase, $s);
                $flag_keys = array_column($flags, 'key');
                $done = $state === 'done';
                $budget = floatval($phase['project_phase_budget_hours'] ?? 0);
                $percent = $s['tickets'] ? round($s['done'] / $s['tickets'] * 100) : 0;
                $dates = projectPhaseDatesText($phase);
                $label = escapeHtml(projectPhaseLabel($phase)); ?>
                <div class="list-group-item itflow-project-phase is-<?= $state ?>" data-project-phase="<?= $phase_id ?>">
                    <div class="d-flex align-items-start gap-3">
                        <span class="itflow-project-phase-step" aria-hidden="true"><?= $done ? '<i class="fas fa-check"></i>' : intval($phase['number']) ?></span>
                        <div class="flex-grow-1 min-w-0">
                            <div class="d-flex flex-wrap align-items-center column-gap-2 row-gap-1">
                                <span class="fw-semibold <?= $done ? 'text-body-secondary' : '' ?>"><?= escapeHtml($phase['project_phase_name']) ?></span>
                                <?= projectPhasePill($phase) ?>
                            </div>
                            <div class="small text-body-secondary d-flex flex-wrap column-gap-3 row-gap-1">
                                <?php if ($dates !== '') { ?><span><i class="far fa-fw fa-calendar me-1"></i><?= escapeHtml($dates) ?></span><?php } ?>
                                <span title="Time logged on its tickets<?= $budget > 0 ? ', of its budget' : '' ?>" class="<?= in_array('over_budget', $flag_keys, true) ? 'text-danger-emphasis fw-semibold' : '' ?>">
                                    <i class="far fa-fw fa-clock me-1"></i><?= projectHoursText($s['seconds']) ?><?= $budget > 0 ? ' / ' . projectHoursText($budget * 3600) : '' ?>
                                </span>
                                <?php if ($s['unbilled_seconds'] && $can_bill) { ?>
                                    <span class="text-warning-emphasis" title="Billable time on its tickets not on an invoice yet"><i class="fas fa-fw fa-file-invoice-dollar me-1"></i><?= projectHoursText($s['unbilled_seconds']) ?> to bill</span>
                                <?php } ?>
                                <?php if ($done && !empty($phase['completed_by_name'])) { ?>
                                    <span>Done by <?= escapeHtml($phase['completed_by_name']) ?>, <?= escapeHtml(date('M j', strtotime($phase['project_phase_completed_at']))) ?></span>
                                <?php } ?>
                            </div>
                            <?php foreach ($flags as $flag) { ?>
                                <div class="small text-<?= $flag['tone'] ?>-emphasis mt-1" data-phase-flag="<?= $flag['key'] ?>">
                                    <i class="fas fa-fw fa-<?= $flag['key'] === 'ready' ? 'flag-checkered' : 'hourglass-end' ?> me-1"></i><?= escapeHtml($flag['text']) ?>
                                </div>
                            <?php } ?>
                        </div>
                        <div class="itflow-project-phase-progress d-none d-sm-block" title="<?= $s['done'] ?> of <?= $s['tickets'] ?> tickets resolved or closed">
                            <?php if ($s['tickets']) { ?>
                                <div class="progress" role="progressbar" aria-label="Tickets done" aria-valuenow="<?= $percent ?>" aria-valuemin="0" aria-valuemax="100">
                                    <div class="progress-bar <?= $s['done'] === $s['tickets'] ? 'bg-success' : 'bg-primary' ?>" style="width: <?= $percent ?>%"></div>
                                </div>
                                <div class="small text-body-secondary text-nowrap mt-1"><?= $s['done'] ?>/<?= $s['tickets'] ?> tickets<?= $s['overdue'] ? ' <span class="text-danger-emphasis">· ' . $s['overdue'] . ' past due</span>' : '' ?></div>
                            <?php } else { ?>
                                <div class="small text-body-secondary text-nowrap">No tickets yet</div>
                            <?php } ?>
                        </div>
                        <?php if ($can_change_phases && in_array('ready', $flag_keys, true)) { ?>
                            <a class="btn btn-sm btn-success text-nowrap d-print-none" href="post.php?complete_project_phase=<?= $phase_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                <i class="fas fa-check me-1"></i>Mark Complete
                            </a>
                        <?php } ?>
                        <?php if ($can_change_phases || ($can_bill && $s['unbilled_seconds'])) { ?>
                            <div class="dropdown dropstart d-print-none">
                                <button class="btn btn-sm btn-light" type="button" data-bs-toggle="dropdown" title="<?= $label ?>" aria-label="<?= $label ?> - more"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                <div class="dropdown-menu">
                                    <?php if ($can_change_phases && $is_open) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="<?= $new_ticket_url ?>&amp;phase_id=<?= $phase_id ?>">
                                            <i class="fas fa-fw fa-life-ring text-secondary me-2"></i>New Ticket
                                        </a>
                                        <?= linkPickerButton('project_phase', $phase_id, 'ticket', 'Add Tickets Already Raised', 'dropdown-item', 'fas fa-fw fa-life-ring text-secondary me-2') ?>
                                        <div class="dropdown-divider"></div>
                                    <?php } ?>
                                    <?php if ($can_change_phases) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/project/project_phase_edit.php?id=<?= $phase_id ?>">
                                            <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                        </a>
                                        <?php if ($phase_count > 1) { ?>
                                            <?php if (intval($phase['number']) > 1) { ?>
                                                <a class="dropdown-item" href="post.php?move_project_phase=<?= $phase_id ?>&step=-1&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                    <i class="fas fa-fw fa-arrow-up text-secondary me-2"></i>Move Earlier
                                                </a>
                                            <?php } ?>
                                            <?php if (intval($phase['number']) < $phase_count) { ?>
                                                <a class="dropdown-item" href="post.php?move_project_phase=<?= $phase_id ?>&step=1&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                    <i class="fas fa-fw fa-arrow-down text-secondary me-2"></i>Move Later
                                                </a>
                                            <?php } ?>
                                        <?php } ?>
                                        <?php if ($done) { ?>
                                            <a class="dropdown-item" href="post.php?reopen_project_phase=<?= $phase_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                                <i class="fas fa-fw fa-redo text-secondary me-2"></i>Reopen
                                            </a>
                                        <?php } elseif (!in_array('ready', $flag_keys, true)) { ?>
                                            <span class="dropdown-item disabled" title="<?= $s['open'] ? $s['open'] . ' of its tickets ' . ($s['open'] === 1 ? 'is' : 'are') . ' still open' : 'It has no tickets yet' ?>">
                                                <i class="fas fa-fw fa-check me-2"></i>Mark Complete
                                                <div class="small"><?= $s['open'] ? $s['open'] . ' ticket' . ($s['open'] === 1 ? '' : 's') . ' still open' : 'No tickets yet' ?></div>
                                            </span>
                                        <?php } ?>
                                    <?php } ?>
                                    <?php if ($can_bill && $s['unbilled_seconds']) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/project/project_phase_bill.php?id=<?= $phase_id ?>">
                                            <i class="fas fa-fw fa-file-invoice-dollar text-secondary me-2"></i>Bill <span class="small text-body-secondary"><?= projectHoursText($s['unbilled_seconds']) ?></span>
                                        </a>
                                    <?php } ?>
                                    <?php if ($can_change_phases) { ?>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Delete this phase?" href="post.php?delete_project_phase=<?= $phase_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                            data-confirm-text="<?= $label ?> goes for good.<?= $s['tickets'] ? ' Its tickets stay on the project, in no phase.' : '' ?>">
                                            <i class="fas fa-fw fa-trash me-2"></i>Delete
                                        </a>
                                    <?php } ?>
                                </div>
                            </div>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>
            <?php if (!empty($phase_stats[0]['tickets'])) { ?>
                <div class="list-group-item small text-body-secondary" data-project-phase="0">
                    <i class="fas fa-fw fa-inbox me-1"></i><?= $phase_stats[0]['tickets'] ?> ticket<?= $phase_stats[0]['tickets'] === 1 ? ' is' : 's are' ?> in no phase - put <?= $phase_stats[0]['tickets'] === 1 ? 'it' : 'them' ?> in one with a ticket's Phase, or Bulk Action &gt; Edit on the Tickets tab.
                </div>
            <?php } ?>
        </div>
    <?php } else { ?>
        <div class="card-body small text-body-secondary">
            Split the work into stages - Discovery, Build, Cutover - each with its own dates, budget and tickets, completed and billed on its own.
        </div>
    <?php } ?>
</div>
