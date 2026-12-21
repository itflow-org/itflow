<?php

/*
 * A project's Tasks tab - every task on its tickets that this agent may reach, ticket by ticket, done or not, with
 * who did each and when. Drawn the first time the tab is opened (agent/ajax.php?project_tasks=) - drawn with the
 * page, a big project's ran to thousands of elements. Needs $tickets (open first, then newest), $tasks_by_ticket and
 * $can_edit.
 */

?>
<?php if ($tasks_by_ticket) { ?>
    <div class="list-group list-group-flush">
        <?php foreach ($tickets as $ticket_id => $row) {
            if (empty($tasks_by_ticket[$ticket_id])) {
                continue;
            }
            $ticket_closed = !empty($row['ticket_closed_at']);
            $ticket_tasks = $tasks_by_ticket[$ticket_id];
            $ticket_done = count(array_filter(array_column($ticket_tasks, 'task_completed_at'))); ?>
            <div class="list-group-item">
                <div class="d-flex align-items-center gap-2 mb-1">
                    <?= ticketLink($row) ?>
                    <span class="ms-auto small text-body-secondary text-nowrap"><?= $ticket_done ?>/<?= count($ticket_tasks) ?> done</span>
                </div>
                <ul class="list-unstyled mb-0 itflow-project-tasks">
                    <?php foreach ($ticket_tasks as $task) {
                        $task_id = intval($task['task_id']);
                        $task_done = !empty($task['task_completed_at']); ?>
                        <li class="d-flex align-items-start gap-2 <?= $task_done ? 'text-body-secondary' : '' ?>">
                            <?php if ($can_edit && !$ticket_closed) { ?>
                                <a href="post.php?<?= $task_done ? 'undo_complete_task' : 'complete_task' ?>=<?= $task_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="<?= $task_done ? 'Mark not done' : 'Mark done' ?>">
                                    <i class="far fa-fw fa-<?= $task_done ? 'check-square text-success' : 'square text-secondary' ?>"></i>
                                </a>
                            <?php } else { ?>
                                <i class="far fa-fw fa-<?= $task_done ? 'check-square text-success' : 'square text-secondary' ?>"></i>
                            <?php } ?>
                            <span class="flex-grow-1 <?= $task_done ? 'text-decoration-line-through' : '' ?>"><?= escapeHtml($task['task_name']) ?></span>
                            <?php if ($task_done) { ?>
                                <span class="small text-nowrap" title="<?= formatDateTime($task['task_completed_at']) ?>"><?= escapeHtml(trim(($task['completed_by'] ?? '') . ', ' . timeAgo($task['task_completed_at']), ', ')) ?></span>
                            <?php } ?>
                        </li>
                    <?php } ?>
                </ul>
            </div>
        <?php } ?>
    </div>
<?php } else { ?>
    <div class="itflow-asset-empty">
        <i class="fas fa-tasks fa-2x mb-2 opacity-50"></i>
        <div>No tasks on its tickets. Tasks added to a ticket, or brought in by a template, show up here.</div>
    </div>
<?php } ?>
