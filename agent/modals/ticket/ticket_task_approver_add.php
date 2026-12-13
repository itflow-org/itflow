<?php

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$task_id = intval($_GET['id']);

$sql = mysqli_query($mysqli, "SELECT task_name, ticket_client_id FROM tasks
    LEFT JOIN tickets ON task_ticket_id = ticket_id
    WHERE task_id = $task_id
    LIMIT 1"
);

$row = mysqli_fetch_assoc($sql);
if (!$row) {
    echo json_encode(['error' => 'That task no longer exists.']);
    exit;
}
$task_name = escapeHtml($row['task_name']);
$client_id = intval($row['ticket_client_id']);

if ($client_id) {
    enforceClientAccess();
}

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-shield-alt me-2"></i>Require Approval <span class="fw-normal text-white-50 ms-1"><?= $task_name ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="task_id" value="<?= $task_id ?>">

    <div class="modal-body">

        <div class="mb-3">
            <label class="form-label">Approval comes from <strong class="text-danger">*</strong></label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
                <select class="form-select select2" name="approval_scope" id="approval_scope" required>
                    <option value="">- Select one -</option>
                    <option value="internal">Our team</option>
                    <option value="client">The client</option>
                </select>
            </div>
        </div>


        <div class="mb-3 d-none" id="approval_type_wrapper">
            <label class="form-label">Who can approve? <strong class="text-danger">*</strong></label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                <select class="form-select select2" name="approval_type" id="approval_type" required>
                    <!-- JS -->
                </select>
            </div>
        </div>


        <div class="mb-3 d-none" id="specific_user_wrapper">
            <label class="form-label">Agent <strong class="text-danger">*</strong></label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                <select class="form-select select2" name="approval_required_user_id" id="specific_user_select">
                    <option value="">- Select an agent -</option>
                </select>
            </div>
        </div>


    </div>

    <div class="modal-footer">
        <button type="submit" name="add_ticket_task_approver" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Require Approval</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>

</form>


<!-- JS to make the correct boxes appear depending on if internal/client approval) -->
<script>
    (function () {
        var scopeSelect = document.getElementById('approval_scope');
        var typeSelect = document.getElementById('approval_type');
        var typeWrapper = document.getElementById('approval_type_wrapper');
        var userWrapper = document.getElementById('specific_user_wrapper');
        var userSelect = document.getElementById('specific_user_select');

        if (!scopeSelect || !typeSelect) {
            return;
        }

        function setOptions(select, pairs) {
            select.innerHTML = '';
            pairs.forEach(function (pair) {
                // new Option() assigns text, so nothing here is parsed as markup
                select.appendChild(new Option(pair[1], pair[0]));
            });
        }

        scopeSelect.addEventListener('change', function () {
            var scope = this.value;

            setOptions(typeSelect, []);
            userWrapper.classList.add('d-none');

            if (!scope) {
                typeWrapper.classList.add('d-none');
                return;
            }

            typeWrapper.classList.remove('d-none');

            if (scope === 'internal') {
                setOptions(typeSelect, [
                    ['', '- Select one -'],
                    ['any', 'Any other agent'],
                    ['specific', 'A specific agent']
                ]);
            }

            if (scope === 'client') {
                setOptions(typeSelect, [
                    ['', '- Select one -'],
                    ['any', 'Ticket contact'],
                    ['technical', 'Technical contacts'],
                    ['billing', 'Billing contacts']
                ]);
            }
        });

        // Specific user (internal only for now)
        typeSelect.addEventListener('change', function () {
            var type = this.value;
            var scope = scopeSelect.value;

            if (type !== 'specific' || scope !== 'internal') {
                userWrapper.classList.add('d-none');
                return;
            }

            userWrapper.classList.remove('d-none');
            setOptions(userSelect, [['', 'Loading...']]);

            fetch('ajax.php?get_internal_users=true', {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            })
                .then(function (res) {
                    if (!res.ok) {
                        throw new Error('HTTP ' + res.status);
                    }
                    return res.json();
                })
                .then(function (data) {
                    var pairs = [['', '- Select a user -']];
                    data.users.forEach(function (u) {
                        pairs.push([u.user_id, u.user_name]);
                    });
                    setOptions(userSelect, pairs);
                })
                .catch(function () {
                    setOptions(userSelect, [['', 'Failed to load users']]);
                });
        });
    })();
</script>

<?php

require_once '../../../includes/modal_footer.php';
