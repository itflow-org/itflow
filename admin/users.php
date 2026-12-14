<?php

/*
 * Administration > Users - the agents who sign in to ITFlow. Each row is who
 * they are, their role, whether they can sign in and how (MFA, browsers that
 * skip the code), the clients they can see and when they last signed in. The
 * pills split them: everyone, admins, no MFA, disabled; the Archived button
 * shows the archived ones (?archived=1; ?show=archived, from before, is the same).
 * Invited is the people asked to join who aren't in yet: the invites waiting
 * or run out (functions/user_invite.php), to send again, get the link to
 * pass on, or cancel. A link made to pass on is shown once, at the top.
 *
 * Client portal is the other people who sign in: the contacts with a login to
 * the client portal, at every client (functions/portal.php). Each row is the
 * contact, their client, how they sign in and when they last did - to email
 * a password link or the invite again, turn two-step sign-in off, and turn
 * their access off or back on (admin/post/portal_users.php). They are made
 * from a client's Contacts page, or by a primary contact in the portal.
 *
 * With invoicing on, each agent's labor cost - what an hour of them costs the
 * company, from a date on (functions/labor_cost.php), with the company default
 * for agents with none - is on their row, and set in their Labor Cost window;
 * the default is in the New User menu. Client Profitability costs the hours on
 * each client's tickets at them; the audit log names the agent, never the
 * amount. Labor Costs was a page of its own until 26.12.
 *
 * The admin's own row is shown but not changed here: that is their Account
 * pages, so nobody locks themselves out by mistake.
 */

// Default Column Sortby Filter
$sort = "user_name";
$order = "ASC";

require_once "includes/inc_all_admin.php";


$roles = userRoles();
// Who has passkeys - resetting two-step sign-in takes them away too (functions/passkey.php)
$passkey_counts = passkeyCounts();
$role_filter = isset($roles[intval($_GET['role'] ?? 0)]) ? intval($_GET['role']) : 0;

// The search is for the side being looked at - agents and their invites, or portal users - and leaves the other side's counts alone
$on_portal = ($_GET['show'] ?? '') === 'portal';
$agent_q = $on_portal ? '' : $q;
$portal_q = $on_portal ? $q : '';

$filters = "user_type = 1 AND (user_name LIKE '%$agent_q%' OR user_email LIKE '%$agent_q%' OR role_name LIKE '%$agent_q%')" . ($role_filter ? " AND user_role_id = $role_filter" : '');
$joins = "LEFT JOIN user_roles ON user_role_id = role_id
    LEFT JOIN user_settings ON user_settings.user_id = users.user_id";

// Old query strings, into the ones this page reads
if (($_GET['show'] ?? '') === 'archived') {
    $_GET['archived'] = '1';
    unset($_GET['show']);
}
$archived = ($_GET['archived'] ?? '') === '1' ? 1 : 0;
if (!$archived) {
    unset($_GET['archived']);
}

// The views
$shows = [
    '' => ['label' => 'Users', 'icon' => 'fa-users', 'where' => 'user_archived_at IS NULL', 'title' => 'Everyone not archived'],
    'admins' => ['label' => 'Admins', 'icon' => 'fa-user-shield', 'where' => 'user_archived_at IS NULL AND role_is_admin = 1', 'title' => 'Every client and every setting'],
    'nomfa' => ['label' => 'No MFA', 'icon' => 'fa-unlock', 'where' => "user_archived_at IS NULL AND user_status = 1 AND (user_token IS NULL OR user_token = '')", 'title' => 'Active, and signing in with a password alone'],
    'disabled' => ['label' => 'Disabled', 'icon' => 'fa-ban', 'where' => 'user_archived_at IS NULL AND user_status <> 1', 'title' => 'Cannot sign in'],
    'invited' => ['label' => 'Invited', 'icon' => 'fa-paper-plane', 'where' => null, 'title' => 'Asked to join and not in yet - their invite waiting, or run out'],
    'portal' => ['label' => 'Client portal', 'icon' => 'fa-user-circle', 'where' => null, 'title' => 'The contacts who sign in to the client portal, at every client'],
];
if (!userInvitesReady()) {
    unset($shows['invited']);
}
// API / service accounts (functions/service_account.php) - a view of their own, out of the others but the archived
if (serviceAccountsReady()) {
    foreach (['', 'admins', 'nomfa', 'disabled'] as $view_key) {
        $shows[$view_key]['where'] .= ' AND user_service_account = 0';
    }
    $shows = array_slice($shows, 0, array_search('portal', array_keys($shows), true), true)
        + ['service' => ['label' => 'API accounts', 'icon' => 'fa-plug', 'where' => 'user_archived_at IS NULL AND user_service_account = 1', 'title' => 'Logins only for API keys to act as - left out of every agent list, unable to sign in, and taking no seat']]
        + $shows;
}
// Archived ones are the one view there
if ($archived) {
    $shows = ['' => ['label' => 'Archived', 'icon' => 'fa-archive', 'where' => 'user_archived_at IS NOT NULL', 'title' => 'Gone - restore one with a new password']];
}
$show = isset($shows[$_GET['show'] ?? '']) ? ($_GET['show'] ?? '') : '';

// Client portal - contacts, not agents, so a list of their own: narrowed to a client, and by how they sign in
$portal_joins = "JOIN contacts ON contact_user_id = users.user_id JOIN clients ON client_id = contact_client_id";
$portal_never_sql = "NOT EXISTS (SELECT 1 FROM logs WHERE log_user_id = users.user_id AND log_type = 'Client Login' AND log_action = 'Success')";
$portal_accesses = [
    '' => ['label' => 'Can sign in', 'icon' => 'fas fa-check-circle', 'where' => PORTAL_USER_ON_SQL],
    'local' => ['label' => 'Password', 'icon' => 'fas fa-key', 'where' => PORTAL_USER_ON_SQL . " AND user_auth_method = 'local'"],
    'azure' => ['label' => 'Identity provider', 'icon' => 'fas fa-id-badge', 'where' => PORTAL_USER_ON_SQL . " AND user_auth_method = 'azure'"],
    'nomfa' => ['label' => 'No two-step', 'icon' => 'fas fa-unlock', 'where' => PORTAL_USER_ON_SQL . " AND user_auth_method = 'local' AND (user_token IS NULL OR user_token = '')"],
    'never' => ['label' => 'Never signed in', 'icon' => 'fas fa-user-clock', 'where' => PORTAL_USER_ON_SQL . " AND $portal_never_sql"],
    'off' => ['label' => 'Access off', 'icon' => 'fas fa-ban', 'where' => 'NOT (' . PORTAL_USER_ON_SQL . ')'],
];
$portal_access = isset($portal_accesses[$_GET['access'] ?? '']) ? ($_GET['access'] ?? '') : '';
$portal_client = intval($_GET['client'] ?? 0);
$portal_filters = "user_type = 2 AND (contact_name LIKE '%$portal_q%' OR user_email LIKE '%$portal_q%' OR client_name LIKE '%$portal_q%')" . ($portal_client ? " AND client_id = $portal_client" : '');

// The invites - not users yet, so a list of their own
$invite_filters = "invite_accepted_at IS NULL AND invite_cancelled_at IS NULL AND (invite_name LIKE '%$agent_q%' OR invite_email LIKE '%$agent_q%' OR role_name LIKE '%$agent_q%')"
    . ($role_filter ? " AND invite_role_id = $role_filter" : '');
$invite_joins = "LEFT JOIN user_roles ON role_id = invite_role_id
    LEFT JOIN users inviter ON inviter.user_id = invite_created_by AND invite_created_by > 0";

// Only these sort - an unknown column would take the page down
$last_login_sql = "(SELECT MAX(log_id) FROM logs WHERE log_user_id = users.user_id AND log_type = 'Login' AND log_action = 'Success')";
$sortable_columns = [
    'user_name' => "user_name $order",
    'user_email' => "user_email $order",
    'role_name' => "role_is_admin DESC, role_name $order, user_name ASC",
    'user_status' => "user_status $order, user_name ASC",
    'last_login' => "$last_login_sql IS NULL, $last_login_sql $order, user_name ASC",
    'user_created_at' => "user_created_at $order, user_name ASC",
];
// ...and the same headers sort the invites: when it runs out for Sign in, when it was sent for Added
$invite_sortable_columns = [
    'user_name' => "invite_name $order",
    'user_email' => "invite_email $order",
    'role_name' => "role_is_admin DESC, role_name $order, invite_name ASC",
    'user_status' => "invite_expires_at $order, invite_name ASC",
    'user_created_at' => "invite_created_at $order, invite_name ASC",
];
// ...and the portal users: their contact's name, their client, how they sign in, when they last did
$portal_last_login_sql = "(SELECT MAX(log_id) FROM logs WHERE log_user_id = users.user_id AND log_type = 'Client Login' AND log_action = 'Success')";
$portal_sortable_columns = [
    'user_name' => "contact_name $order",
    'user_email' => "user_email $order, contact_name ASC",
    'client_name' => "client_name $order, contact_name ASC",
    'user_status' => "user_auth_method $order, (user_token IS NULL OR user_token = '') $order, contact_name ASC",
    'last_login' => "$portal_last_login_sql IS NULL, $portal_last_login_sql $order, contact_name ASC",
];
if (!isset(($show === 'invited' ? $invite_sortable_columns : ($show === 'portal' ? $portal_sortable_columns : $sortable_columns))[$sort])) {
    $sort = 'user_name';
}

$users = [];
$invites = [];
$portal_users = [];
if ($show === 'portal') {
    $sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS users.user_id, user_email, user_auth_method, user_status, user_token, user_archived_at, user_created_at,
            contact_id, contact_name, contact_title, contact_photo, contact_archived_at, client_id, client_name, client_archived_at
        FROM users $portal_joins
        WHERE $portal_filters AND {$portal_accesses[$portal_access]['where']}
        ORDER BY {$portal_sortable_columns[$sort]}, users.user_id ASC
        LIMIT $record_from, $record_to");
    $num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));
    while ($row = mysqli_fetch_assoc($sql)) {
        $portal_users[intval($row['user_id'])] = $row;
    }
} elseif ($show === 'invited') {
    $sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS user_invites.*, role_name, role_is_admin, inviter.user_name AS invite_by_name
        FROM user_invites $invite_joins
        WHERE $invite_filters
        ORDER BY {$invite_sortable_columns[$sort]}, invite_id ASC
        LIMIT $record_from, $record_to");
    $num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));
    while ($row = mysqli_fetch_assoc($sql)) {
        $invites[] = $row;
    }
} else {
    $sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS users.user_id, user_name, user_email, user_status, user_token, user_avatar, user_created_at, user_archived_at,
            user_role_id, role_name, role_is_admin, user_config_force_mfa" . (serviceAccountsReady() ? ', user_service_account' : '') . "
        FROM users $joins
        WHERE $filters AND {$shows[$show]['where']}
        ORDER BY {$sortable_columns[$sort]}, users.user_id ASC
        LIMIT $record_from, $record_to");
    $num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));
    while ($row = mysqli_fetch_assoc($sql)) {
        $users[intval($row['user_id'])] = $row;
    }
}
$logins = userLastLogins(array_keys($users));
$access = userClientAccess(array_keys($users));
$remembered = userRememberCounts(array_keys($users));

// Labor costs - with invoicing on (functions/labor_cost.php)
$labor_on = !empty($config_module_enable_accounting) && laborCostReady();
$labor_rates = $labor_on ? laborCostRates() : [];
$labor_default = $labor_on ? laborCostDefault() : null;
$labor_money = function ($amount) use ($session_company_currency) {
    return escapeHtml(billingMoney($amount, $session_company_currency));
};

// For the portal view: their last sign in, the browsers that skip their code, and the clients to narrow it to
$portal_logins = portalLastSignIns(array_keys($portal_users));
$portal_remembered = userRememberCounts(array_keys($portal_users));
$portal_clients = [];
if ($show === 'portal') {
    $sql = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation, COUNT(*) AS portal_users FROM users $portal_joins
        WHERE user_type = 2 GROUP BY client_id, client_name, client_abbreviation ORDER BY client_name ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $portal_clients[intval($row['client_id'])] = $row;
    }
}
$portal_mail_ready = portalMailReady();
$portal_two_step = function ($row) use ($config_client_portal_require_mfa) {
    // Two-step sign-in is theirs to turn on, unless the portal requires it - so no alarm for one without
    if (trim((string) $row['user_token']) !== '') {
        return '<span class="badge rounded-pill bg-success-subtle text-success-emphasis fw-normal" title="Signs in with a code from an authenticator app"><i class="fas fa-lock me-1"></i>Two-step</span>';
    }
    if (intval($config_client_portal_require_mfa)) {
        return '<span class="badge rounded-pill bg-warning-subtle text-warning-emphasis fw-normal" title="Required - they set it up at their next sign in"><i class="fas fa-hourglass-half me-1"></i>Two-step pending</span>';
    }
    return '<span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis fw-normal" title="Password only - two-step sign-in is theirs to turn on in the portal"><i class="fas fa-unlock me-1"></i>No two-step</span>';
};

// How many in each view, over what the search and role leave
$user_views = array_filter($shows, function ($s) {
    return $s['where'] !== null;
});
$view_counts = [];
$row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT " . implode(', ', array_map(function ($s) {
    return "COALESCE(SUM({$s['where']}), 0)";
}, $user_views)) . " FROM users $joins WHERE $filters"));
foreach (array_keys($user_views) as $i => $key) {
    $view_counts[$key] = intval($row[$i]);
}
if (isset($shows['invited'])) {
    $view_counts['invited'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM user_invites $invite_joins WHERE $invite_filters"))[0]);
}
// Those who can sign in to the portal
$view_counts['portal'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM users $portal_joins WHERE $portal_filters AND " . PORTAL_USER_ON_SQL))[0]);

// Agent user limit (set in config.php, 0 / unset = unlimited) - an invite waiting holds a seat, an API /
// service account doesn't (functions/service_account.php)
$agent_user_limit = getAgentUserLimit();
$agent_user_count = getActiveAgentUserCount();
$agent_invites_holding = userInvitesHoldingSeats();
$agent_user_limit_reached = $agent_user_limit > 0 && $agent_user_count + $agent_invites_holding >= $agent_user_limit;

// A managed instance - the user its manager signs in as for support, and the limit when the manager sets it
$managed_support_id = managedSupportUserId();
$managed_limit_by = managedLocks()['seat_limit'] ? managedManagerName() : '';

// An invite link to pass on - shown this once
$invite_link = userInviteTakeLink();
$invite_mail_ready = userInviteMailReady();

$filter_url = function ($changes) {
    $params = array_merge($_GET, $changes);
    unset($params['page']);
    return '?' . http_build_query(array_filter($params, function ($v) { return $v !== '' && $v !== null; }));
};


$csrf = $_SESSION['csrf_token'];

?>

<?= adminNavGroupTabsHtml('users') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-users me-2"></i>Users
            <?php if ($agent_user_limit > 0) { ?>
                <span class="badge rounded-pill text-bg-<?= $agent_user_limit_reached ? 'danger' : 'secondary' ?> fw-normal ms-2"
                    title="<?= $agent_user_count ?> active agent<?= $agent_user_count === 1 ? '' : 's' ?><?= $agent_invites_holding ? " and $agent_invites_holding invite" . ($agent_invites_holding === 1 ? '' : 's') . ' waiting' : '' ?>, of the agent user limit <?= $managed_limit_by !== '' ? 'set by ' . escapeHtml($managed_limit_by) : 'set for this installation' ?><?= serviceAccountsReady() ? ' - API / service accounts take none' : '' ?>">
                    <?= $agent_user_count + $agent_invites_holding ?> of <?= $agent_user_limit ?> seats
                </span>
            <?php } ?>
        </h3>
        <div class="card-tools">
            <div class="btn-group">
                <?php if ($agent_user_limit_reached && !serviceAccountsReady()) { ?>
                    <button type="button" class="btn btn-primary" disabled title="Every seat is taken - disable or archive a user<?= $agent_invites_holding ? ', or cancel an invite,' : '' ?> first">
                        <i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New User</span>
                    </button>
                <?php } else { ?>
                    <button type="button" class="btn btn-primary ajax-modal" data-modal-size="lg" data-modal-url="modals/user/user_add.php?role=<?= $role_filter ?>">
                        <i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New User</span>
                    </button>
                <?php } ?>
                <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-label="More actions"></button>
                <div class="dropdown-menu dropdown-menu-end">
                    <?php if (userInvitesReady() && !$agent_user_limit_reached) { ?>
                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/user/user_invite_bulk.php?role=<?= $role_filter ?>">
                            <i class="fas fa-fw fa-users text-secondary me-2"></i>Invite Several
                        </a>
                        <div class="dropdown-divider"></div>
                    <?php } ?>
                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="<?= buildExportModalUrl('modals/user/user_export.php', ['q', 'role'], ['archived' => $archived ? 1 : null]) ?>">
                        <i class="fas fa-fw fa-download text-secondary me-2"></i>Export
                    </a>
                    <a class="dropdown-item" href="roles.php">
                        <i class="fas fa-fw fa-user-tag text-secondary me-2"></i>Roles
                    </a>
                    <a class="dropdown-item" href="settings_security.php">
                        <i class="fas fa-fw fa-shield-alt text-secondary me-2"></i>Security Settings
                    </a>
                    <?php if ($labor_on) { ?>
                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/labor_cost/labor_cost_default.php" data-labor-default-button data-setting="config_labor_cost_default">
                            <i class="fas fa-fw fa-user-tag text-secondary me-2"></i>Default Labor Cost <span class="text-body-secondary small ms-1"><?= $labor_default === null ? 'none' : $labor_money($labor_default) . ' / h' ?></span>
                        </a>
                    <?php } ?>
                    <div class="dropdown-divider"></div>
                    <a class="dropdown-item text-danger ajax-modal" href="#" data-modal-url="modals/user/user_all_reset_password.php">
                        <i class="fas fa-fw fa-skull-crossbones me-2"></i>Incident Response
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="card-header py-3">
        <form autocomplete="off">
            <input type="hidden" name="show" value="<?= escapeHtml($show) ?>">
            <?php if ($archived) { ?><input type="hidden" name="archived" value="1"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?= escapeHtml($_GET['q'] ?? '') ?>" placeholder="<?= $show === 'portal' ? 'Search portal users...' : 'Search users...' ?>" title="<?= $show === 'portal' ? 'Name, email or client' : 'Name, email or role' ?>">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <?php if ($show === 'portal') { ?>
                    <div class="col-lg-3 col-md-6">
                        <select class="form-select select2" name="client" onchange="this.form.submit()" aria-label="Client">
                            <option value="">- Any client -</option>
                            <?php foreach ($portal_clients as $option_id => $option) { ?>
                                <option value="<?= $option_id ?>" <?= $portal_client === $option_id ? 'selected' : '' ?><?= selectOptionClient($option_id, $option['client_name'], $option['client_abbreviation'] ?? '') ?><?= selectOptionData(['description' => intval($option['portal_users']) . ' portal login' . (intval($option['portal_users']) === 1 ? '' : 's')]) ?>><?= escapeHtml($option['client_name']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-lg-2 col-md-6">
                        <select class="form-select select2" name="access" onchange="this.form.submit()" aria-label="How they sign in">
                            <?php foreach ($portal_accesses as $key => $option) { ?>
                                <option value="<?= $key ?>" <?= $portal_access === $key ? 'selected' : '' ?><?= selectOptionData(['icon' => $option['icon']]) ?>><?= $option['label'] ?></option>
                            <?php } ?>
                        </select>
                    </div>
                <?php } else { ?>
                    <div class="col-lg-3 col-md-6">
                        <select class="form-select select2" name="role" onchange="this.form.submit()">
                            <option value="">- Any role -</option>
                            <?php foreach ($roles as $role_id => $role) { ?>
                                <option value="<?= $role_id ?>" <?= $role_filter === $role_id ? 'selected' : '' ?><?= selectOptionRole($role) ?>><?= escapeHtml($role['role_name']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                <?php } ?>
                <div class="<?= $show === 'portal' ? 'col-lg-3' : 'col-lg-5' ?> col-md-12">
                    <div class="d-flex justify-content-end gap-2">
                        <?php if ($show !== 'portal') { ?>
                            <a href="<?= escapeHtml($filter_url(['archived' => $archived ? null : 1, 'show' => null, 'sort' => null, 'order' => null])) ?>"
                                class="btn <?= $archived ? 'btn-dark' : 'btn-outline-dark' ?>" title="<?= $archived ? 'Back to active users' : 'Show archived users' ?>">
                                <i class="fas fa-fw fa-archive"></i><span class="d-lg-none ms-2">Archived</span>
                            </a>
                        <?php } ?>
                        <div class="dropdown" id="bulkActionButton" hidden>
                            <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                <i class="fas fa-fw fa-layer-group me-2"></i>Bulk Action (<span id="selectedCount">0</span>)
                            </button>
                            <?php if ($show === 'portal') { ?>
                            <div class="dropdown-menu dropdown-menu-end">
                                <?php if ($portal_mail_ready) { ?>
                                    <button class="dropdown-item confirm-link" type="submit" form="bulkActions" name="bulk_portal_reset_links"
                                        data-confirm-title="Email them a password link?" data-confirm-icon="info"
                                        data-confirm-text="Each one who signs in with a password is emailed a link to choose a new one, good for <?= PORTAL_RESET_LINK_MINUTES ?> minutes. Their password stays as it is until they use it."
                                        data-confirm-button="Email the Links">
                                        <i class="fas fa-fw fa-key text-secondary me-2"></i>Email a Password Link
                                    </button>
                                <?php } ?>
                                <button class="dropdown-item confirm-link" data-confirm-title="Turn off two-step sign-in for the ticked contacts?" type="submit" form="bulkActions" name="bulk_portal_reset_mfa"
                                    data-confirm-text="They sign in with their password alone until they set two-step sign-in up again, and are emailed that it was turned off. For a lost or replaced phone."
                                    data-confirm-button="Turn Off Two-Step">
                                    <i class="fas fa-fw fa-mobile-alt text-secondary me-2"></i>Turn Off Two-step Sign-in
                                </button>
                                <?php if ($portal_access !== 'off') { ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-danger confirm-link" data-confirm-title="Turn off portal access for the ticked contacts?" type="submit" form="bulkActions" name="bulk_portal_access_off"
                                        data-confirm-text="They are signed out of the client portal and can't sign in. Their contact stays as it is - turn their access back on here or from the contact."
                                        data-confirm-button="Turn Off Access">
                                        <i class="fas fa-fw fa-user-slash me-2"></i>Turn Off Portal Access
                                    </button>
                                <?php } ?>
                            </div>
                            <?php } else { ?>
                            <div class="dropdown-menu dropdown-menu-end">
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/user/user_bulk_role.php" data-bulk="true">
                                    <i class="fas fa-fw fa-user-tag text-secondary me-2"></i>Role
                                </a>
                                <button class="dropdown-item" type="submit" form="bulkActions" name="bulk_require_mfa_users">
                                    <i class="fas fa-fw fa-lock text-secondary me-2"></i>Require MFA
                                </button>
                                <button class="dropdown-item" type="submit" form="bulkActions" name="bulk_unrequire_mfa_users">
                                    <i class="fas fa-fw fa-lock-open text-secondary me-2"></i>Stop Requiring MFA
                                </button>
                                <button class="dropdown-item" type="submit" form="bulkActions" name="bulk_revoke_remember_users">
                                    <i class="fas fa-fw fa-laptop text-secondary me-2"></i>Forget Remembered Browsers
                                </button>
                                <?php if (!$archived) { ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item" type="submit" form="bulkActions" name="bulk_activate_users">
                                        <i class="fas fa-fw fa-user-check text-secondary me-2"></i>Activate
                                    </button>
                                    <button class="dropdown-item text-danger confirm-link" data-confirm-title="Disable the ticked users?" type="submit" form="bulkActions" name="bulk_disable_users"
                                        data-confirm-text="They are signed out and cannot sign in, and their open tickets and recurring tickets are unassigned. Activating them again does not give those back."
                                        data-confirm-button="Disable">
                                        <i class="fas fa-fw fa-user-slash me-2"></i>Disable
                                    </button>
                                <?php } ?>
                            </div>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <nav class="nav nav-pills itflow-asset-tabs mt-2 flex-nowrap overflow-auto">
            <?php foreach ($shows as $key => $view) {
                // API accounts only once there is one
                if ($key === 'service' && !$view_counts['service'] && $show !== 'service') {
                    continue;
                }
                if ($key === 'portal') { ?><span class="vr mx-1 my-1"></span><?php }
                // The search and role narrow agents, and the search, client and sign-in narrow portal users - none follow to the other side
                $view_filters = ($key === 'portal') === ($show === 'portal') ? [] : ['q' => null, 'role' => null, 'client' => null, 'access' => null, 'sort' => null, 'order' => null]; ?>
                <a class="nav-link text-nowrap <?= $show === $key ? 'active' : '' ?>" href="<?= escapeHtml($filter_url(['show' => $key === '' || $show === $key ? null : $key] + $view_filters)) ?>" title="<?= escapeHtml($view['title']) ?>">
                    <i class="fas fa-fw <?= $view['icon'] ?> me-1"></i><?= $view['label'] ?> <span class="badge rounded-pill ms-1"><?= number_format(intval($view_counts[$key])) ?></span>
                </a>
            <?php } ?>
        </nav>
    </div>

    <?php if ($invite_link) {
        $invite_link_name = escapeHtml($invite_link['row']['invite_name']); ?>
        <div class="alert alert-info border-0 rounded-0 mb-0 px-3 py-3" data-user-invite-link="<?= intval($invite_link['row']['invite_id']) ?>">
            <div class="fw-semibold mb-1"><i class="fas fa-link me-2"></i>The invite link for <?= $invite_link_name ?></div>
            <div class="small mb-2">Send it to <?= $invite_link_name ?> yourself - by chat, text or your own email. With it they choose their own password and join as <?= escapeHtml((string) $invite_link['row']['role_name']) ?>.
                It works for <?= USER_INVITE_LINK_DAYS ?> days and is only shown now - Get the link again makes a new one.</div>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-link"></i></span>
                <input type="text" class="form-control font-monospace" id="userInviteLink" value="<?= escapeHtml($invite_link['url']) ?>" readonly aria-label="The invite link" onfocus="this.select()">
                <button class="btn btn-primary clipboardjs" type="button" data-clipboard-target="#userInviteLink"><i class="far fa-copy me-2"></i>Copy</button>
            </div>
        </div>
    <?php } ?>

    <?php if ($show === 'portal') { ?>

    <?php if (!intval($config_client_portal_enable)) { ?>
        <div class="alert alert-warning border-0 rounded-0 mb-0 px-3 py-2 small" data-portal-off>
            <i class="fas fa-exclamation-triangle me-2"></i>The client portal is off, so nobody here can sign in - turn it on in <a href="settings_module.php" class="alert-link">Modules</a>.
        </div>
    <?php } ?>

    <form id="bulkActions" action="post.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 itflow-asset-table itflow-ticket-list itflow-user-list" data-portal-users>
                <thead class="<?php if (!$portal_users) { echo "d-none"; } ?> text-nowrap table-light">
                <tr>
                    <th class="checkbox-column border-end">
                        <div class="form-check">
                            <input class="form-check-input" id="selectAllCheckbox" type="checkbox" onclick="checkAll(this)" title="Select all on this page">
                        </div>
                    </th>
                    <th><?= sortLink('user_name', 'Contact') ?> <span class="fw-normal text-body-secondary small ms-2"><?= sortLink('user_email', 'by email') ?></span></th>
                    <th class="d-none d-md-table-cell"><?= sortLink('client_name', 'Client') ?></th>
                    <th class="d-none d-md-table-cell"><?= sortLink('user_status', 'Sign in') ?></th>
                    <th class="d-none d-lg-table-cell"><?= sortLink('last_login', 'Last signed in') ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($portal_users as $user_id => $row) {
                    $contact_id = intval($row['contact_id']);
                    $client_id = intval($row['client_id']);
                    $off_why = portalUserOffWhy($row);
                    $is_on = $off_why === '';
                    $is_local = $row['user_auth_method'] === 'local';
                    $has_mfa = trim((string) $row['user_token']) !== '';
                    $has_passkeys = !empty($passkey_counts[$user_id]);
                    $can_turn_on = !$is_on && empty($row['client_archived_at']) && empty($row['contact_archived_at']);
                    $name = escapeHtml($row['contact_name']);
                    $contact_url = "/agent/contact.php?client_id=$client_id&amp;contact_id=$contact_id";
                    $client_link = '<a class="text-body" href="/agent/client_overview.php?client_id=' . $client_id . '">' . escapeHtml($row['client_name']) . '</a>'
                        . (!empty($row['client_archived_at']) ? ' <span class="text-body-secondary small">(archived)</span>' : '');
                    $login = $portal_logins[$user_id] ?? null;
                    $remember_count = $portal_remembered[$user_id] ?? 0;
                    $sign_in_pills = $is_on
                        ? '<span class="badge rounded-pill bg-success-subtle text-success-emphasis fw-normal" title="' . ($is_local ? 'Signs in with a password' : 'Signs in only with ' . escapeHtml(identityProviderContactsWording())) . '"><i class="'
                            . ($is_local ? 'fas fa-key' : 'fas fa-id-badge') . ' me-1"></i>' . ($is_local ? 'Password' : 'Identity provider') . '</span>' . ($is_local ? ' ' . $portal_two_step($row) : '')
                        : '<span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis fw-normal" title="' . escapeHtml($off_why) . '"><i class="fas fa-ban me-1"></i>Access off</span>';
                    ?>
                    <tr class="itflow-ticket-row" data-portal-user="<?= $user_id ?>">
                        <td class="checkbox-column bg-light border-end">
                            <div class="form-check">
                                <input class="form-check-input bulk-select" type="checkbox" name="user_ids[]" value="<?= $user_id ?>" aria-label="Select <?= $name ?>">
                            </div>
                        </td>

                        <!-- Who -->
                        <td class="itflow-ticket-main itflow-user-main">
                            <div class="d-flex align-items-center gap-3">
                                <a class="text-decoration-none <?= $is_on ? '' : 'opacity-50' ?>" href="<?= $contact_url ?>" tabindex="-1" aria-hidden="true"><?= contactAvatar($client_id, $contact_id, $row['contact_name'], $row['contact_photo']) ?></a>
                                <div class="min-w-0">
                                    <a class="<?= $is_on ? 'fw-semibold text-body' : 'text-body-secondary' ?>" href="<?= $contact_url ?>" title="Open the contact"><?= $name ?></a>
                                    <?php if (trim((string) $row['contact_title']) !== '') { ?><span class="small text-body-secondary ms-1"><?= escapeHtml($row['contact_title']) ?></span><?php } ?>
                                    <div class="small text-body-secondary text-truncate">
                                        <?= escapeHtml($row['user_email']) ?><button type="button" class="itflow-copy clipboardjs" title="Copy email" data-clipboard-text="<?= escapeHtml($row['user_email']) ?>"><i class="far fa-copy"></i></button>
                                    </div>
                                    <!-- On a phone the client and sign in columns are off to the side - they come along -->
                                    <div class="d-md-none small text-body-secondary"><i class="fas fa-fw fa-building me-1"></i><?= $client_link ?></div>
                                    <div class="d-md-none d-flex flex-wrap gap-1 mt-1"><?= $sign_in_pills ?></div>
                                </div>
                            </div>
                        </td>

                        <td class="d-none d-md-table-cell"><?= $client_link ?></td>

                        <!-- Can they sign in, and how -->
                        <td class="d-none d-md-table-cell">
                            <div class="d-flex flex-wrap gap-1"><?= $sign_in_pills ?></div>
                            <?php if (!$is_on) { ?>
                                <div class="small text-body-secondary mt-1"><?= escapeHtml($off_why) ?></div>
                            <?php } elseif ($remember_count) { ?>
                                <div class="small text-body-secondary mt-1 text-nowrap" title="Browsers that skip their two-step code - remember me, at sign in"><i class="fas fa-fw fa-laptop me-1"></i><?= $remember_count ?> remembered browser<?= $remember_count === 1 ? '' : 's' ?></div>
                            <?php } ?>
                        </td>

                        <td class="d-none d-lg-table-cell small"><?= userLoginHtml($login) ?></td>

                        <td class="text-end">
                            <div class="dropdown dropstart">
                                <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                <div class="dropdown-menu">
                                    <a class="dropdown-item" href="<?= $contact_url ?>">
                                        <i class="fas fa-fw fa-address-card text-secondary me-2"></i>Open Contact
                                    </a>
                                    <?php if ($is_on && intval($config_client_portal_enable)) { ?>
                                        <a class="dropdown-item" href="/agent/post.php?portal_view_as=<?= $contact_id ?>&csrf_token=<?= $csrf ?>" title="The portal as they see it, read only">
                                            <i class="fas fa-fw fa-eye text-secondary me-2"></i>View the Portal as Them
                                        </a>
                                    <?php } ?>
                                    <a class="dropdown-item" href="audit_logs.php?user=<?= $user_id ?>">
                                        <i class="fas fa-fw fa-history text-secondary me-2"></i>Audit Log
                                    </a>
                                    <?php if ($is_on && $portal_mail_ready) { ?>
                                        <?php if ($is_local) { ?>
                                            <a class="dropdown-item confirm-link" href="post.php?portal_user_reset_link=<?= $user_id ?>&csrf_token=<?= $csrf ?>"
                                                data-confirm-title="Email <?= $name ?> a password link?" data-confirm-icon="info"
                                                data-confirm-text="<?= $name ?> is emailed a link to choose a new password, good for <?= PORTAL_RESET_LINK_MINUTES ?> minutes. Their password stays as it is until they use it."
                                                data-confirm-button="Email the Link">
                                                <i class="fas fa-fw fa-key text-secondary me-2"></i>Email a Password Link
                                            </a>
                                        <?php } ?>
                                        <?php if (!$login) { ?>
                                            <a class="dropdown-item" href="post.php?portal_user_invite=<?= $user_id ?>&csrf_token=<?= $csrf ?>">
                                                <i class="fas fa-fw fa-paper-plane text-secondary me-2"></i>Send the Invite Again
                                            </a>
                                        <?php } ?>
                                    <?php } ?>
                                    <?php if ($has_mfa || $has_passkeys) { ?>
                                        <a class="dropdown-item confirm-link" data-confirm-title="Turn off their two-step sign-in?" href="post.php?portal_user_reset_mfa=<?= $user_id ?>&csrf_token=<?= $csrf ?>"
                                            data-confirm-text="<?= $name ?> signs in with their password alone until they set two-step sign-in up again<?= $has_passkeys ? ', and their passkeys are removed' : '' ?>, and is emailed that it was turned off. For a lost or replaced phone."
                                            data-confirm-button="Turn Off Two-Step">
                                            <i class="fas fa-fw fa-mobile-alt text-secondary me-2"></i>Turn Off Two-step Sign-in
                                        </a>
                                    <?php } ?>
                                    <?php if ($remember_count) { ?>
                                        <a class="dropdown-item" href="post.php?portal_user_forget_browsers=<?= $user_id ?>&csrf_token=<?= $csrf ?>">
                                            <i class="fas fa-fw fa-laptop text-secondary me-2"></i>Forget <?= $remember_count ?> Remembered Browser<?= $remember_count === 1 ? '' : 's' ?>
                                        </a>
                                    <?php } ?>
                                    <?php if ($is_on) { ?>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item text-danger confirm-link" href="post.php?portal_user_access_off=<?= $user_id ?>&csrf_token=<?= $csrf ?>"
                                            data-confirm-title="Turn off portal access for <?= $name ?>?"
                                            data-confirm-text="<?= $name ?> is signed out of the client portal and can't sign in. Their contact stays as it is - turn their access back on here or from the contact."
                                            data-confirm-button="Turn Off Access">
                                            <i class="fas fa-fw fa-user-slash me-2"></i>Turn Off Portal Access
                                        </a>
                                    <?php } elseif ($can_turn_on) { ?>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/portal_user/portal_user_access.php?id=<?= $user_id ?>">
                                            <i class="fas fa-fw fa-user-check text-secondary me-2"></i>Turn On Portal Access
                                        </a>
                                    <?php } ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </form>

    <?php } elseif ($show === 'invited') { ?>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 itflow-asset-table itflow-ticket-list itflow-user-list" data-user-invites>
            <thead class="<?php if (!$invites) { echo "d-none"; } ?> text-nowrap table-light">
            <tr>
                <th><?= sortLink('user_name', 'Invited') ?> <span class="fw-normal text-body-secondary small ms-2"><?= sortLink('user_email', 'by email') ?></span></th>
                <th class="d-none d-md-table-cell"><?= sortLink('role_name', 'Role') ?></th>
                <th class="d-none d-md-table-cell"><?= sortLink('user_status', 'Invite') ?></th>
                <th class="d-none d-xl-table-cell">Clients</th>
                <th class="d-none d-lg-table-cell"><?= sortLink('user_created_at', 'Invited by') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($invites as $invite) {
                $invite_id = intval($invite['invite_id']);
                $invite_label = userInviteStateLabel($invite);
                $invite_expired = userInviteState($invite) === 'expired';
                $invite_admin = intval($invite['role_is_admin']) === 1;
                $invite_access = userInviteClientAccess($invite);
                $invite_access_title = $invite_admin ? 'Admins see every client' : trim(
                    ($invite_access['allow'] ? 'Only: ' . implode(', ', $invite_access['allow']) . '. ' : '')
                    . ($invite_access['deny'] ? 'Kept out of: ' . implode(', ', $invite_access['deny']) . '.' : '')
                );
                $invite_name = escapeHtml($invite['invite_name']);
                $invite_sent = intval($invite['invite_sent_count']);
                $invite_role = $invite['role_name'] === null
                    ? '<span class="text-danger-emphasis small"><i class="fas fa-exclamation-triangle me-1"></i>Role removed</span>'
                    : '<i class="fas fa-fw ' . ($invite_admin ? 'fa-user-shield text-primary' : 'fa-user-tag text-body-secondary') . ' me-1"></i>' . escapeHtml($invite['role_name']);
                $invite_pill = '<span class="badge rounded-pill bg-' . $invite_label['tone'] . '-subtle text-' . $invite_label['tone'] . '-emphasis fw-normal" title="' . escapeHtml($invite_label['title']) . '"><i class="fas '
                    . ($invite_expired ? 'fa-hourglass-end' : 'fa-paper-plane') . ' me-1"></i>' . $invite_label['label'] . '</span>';
                ?>
                <tr class="itflow-ticket-row <?= $invite_expired ? 'is-warning' : '' ?>" data-user-invite="<?= $invite_id ?>">

                    <!-- Who -->
                    <td class="itflow-ticket-main itflow-user-main">
                        <div class="d-flex align-items-center gap-3">
                            <span class="opacity-75" aria-hidden="true"><?= userInviteAvatar($invite) ?></span>
                            <div class="min-w-0">
                                <span class="fw-semibold"><?= $invite_name ?></span>
                                <div class="small text-body-secondary text-truncate">
                                    <?= escapeHtml($invite['invite_email']) ?><button type="button" class="itflow-copy clipboardjs" title="Copy email" data-clipboard-text="<?= escapeHtml($invite['invite_email']) ?>"><i class="far fa-copy"></i></button>
                                </div>
                                <!-- On a phone the role and invite columns are off to the side - they come along -->
                                <div class="d-md-none small text-body-secondary"><?= $invite_role ?></div>
                                <div class="d-md-none mt-1"><?= $invite_pill ?></div>
                            </div>
                        </div>
                    </td>

                    <td class="d-none d-md-table-cell text-nowrap"><?= $invite_role ?></td>

                    <!-- How it stands -->
                    <td class="d-none d-md-table-cell">
                        <div class="d-flex flex-wrap gap-1">
                            <?= $invite_pill ?>
                            <?php if (intval($invite['invite_force_mfa'])) { ?>
                                <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis fw-normal" title="Required - they set it up as they first sign in"><i class="fas fa-lock me-1"></i>MFA required</span>
                            <?php } ?>
                        </div>
                        <div class="small text-body-secondary mt-1 text-nowrap"><?= escapeHtml($invite_expired ? 'Ran out ' . date('M j', strtotime($invite['invite_expires_at'])) : $invite_label['title']) ?></div>
                    </td>

                    <td class="d-none d-xl-table-cell small <?= $invite_admin ? 'text-body-secondary' : '' ?>" title="<?= escapeHtml($invite_access_title) ?>">
                        <?php if (!$invite_admin && ($invite_access['allow'] || $invite_access['deny'])) { ?><i class="fas fa-fw fa-filter text-warning me-1"></i><?php } ?><?= escapeHtml(userClientAccessText($invite_access, $invite_admin)) ?>
                    </td>

                    <!-- Who sent it, and how -->
                    <td class="d-none d-lg-table-cell small">
                        <div><?= escapeHtml(userInviteBy($invite) !== '' ? userInviteBy($invite) : 'Someone no longer here') ?> <span class="text-body-secondary" title="<?= formatDateTime($invite['invite_created_at']) ?>">· <?= escapeHtml(timeAgo($invite['invite_created_at'])) ?></span></div>
                        <div class="text-body-secondary">
                            <?php if ($invite_sent) { ?>
                                <i class="fas fa-fw fa-envelope me-1"></i><span title="<?= escapeHtml((string) $invite['invite_sent_at']) ?>">Emailed <?= escapeHtml(timeAgo($invite['invite_sent_at'])) ?></span><?= $invite_sent > 1 ? " · $invite_sent times" : '' ?>
                            <?php } else { ?>
                                <i class="fas fa-fw fa-link me-1"></i>A link to pass on
                            <?php } ?>
                        </div>
                    </td>

                    <td class="text-end">
                        <div class="dropdown dropstart">
                            <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                            <div class="dropdown-menu">
                                <?php if ($invite_mail_ready) { ?>
                                    <a class="dropdown-item" href="post.php?resend_user_invite=<?= $invite_id ?>&csrf_token=<?= $csrf ?>">
                                        <i class="fas fa-fw fa-paper-plane text-secondary me-2"></i>Send Again
                                    </a>
                                <?php } ?>
                                <a class="dropdown-item confirm-link" href="post.php?link_user_invite=<?= $invite_id ?>&csrf_token=<?= $csrf ?>"
                                    data-confirm-title="Get a new invite link?" data-confirm-icon="info"
                                    data-confirm-text="A new link is made for you to send <?= $invite_name ?> yourself, shown once. Any link sent before stops working, and it works for <?= USER_INVITE_LINK_DAYS ?> days."
                                    data-confirm-button="Get the Link">
                                    <i class="fas fa-fw fa-link text-secondary me-2"></i>Get the Link
                                </a>
                                <a class="dropdown-item" href="audit_logs.php?q=<?= rawurlencode($invite['invite_email']) ?>">
                                    <i class="fas fa-fw fa-history text-secondary me-2"></i>Audit Log
                                </a>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item text-danger confirm-link" href="post.php?cancel_user_invite=<?= $invite_id ?>&csrf_token=<?= $csrf ?>"
                                    data-confirm-title="Cancel <?= $invite_name ?>'s invite?"
                                    data-confirm-text="The link <?= $invite_name ?> has stops working<?= $agent_user_limit > 0 && !$invite_expired ? ', and the seat it holds is free again' : '' ?>. Invite them again any time."
                                    data-confirm-button="Cancel Invite">
                                    <i class="fas fa-fw fa-ban me-2"></i>Cancel Invite
                                </a>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>

    <?php } else { ?>

    <form id="bulkActions" action="post.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 itflow-asset-table itflow-ticket-list itflow-user-list">
                <thead class="<?php if (!$users) { echo "d-none"; } ?> text-nowrap table-light">
                <tr>
                    <th class="checkbox-column border-end">
                        <div class="form-check">
                            <input class="form-check-input" id="selectAllCheckbox" type="checkbox" onclick="checkAll(this)" title="Select all on this page">
                        </div>
                    </th>
                    <th><?= sortLink('user_name', 'User') ?> <span class="fw-normal text-body-secondary small ms-2"><?= sortLink('user_email', 'by email') ?></span></th>
                    <th class="d-none d-md-table-cell"><?= sortLink('role_name', 'Role') ?></th>
                    <th class="d-none d-md-table-cell"><?= sortLink('user_status', 'Sign in') ?></th>
                    <th class="d-none d-xl-table-cell">Clients</th>
                    <?php if ($labor_on) { ?>
                        <th class="d-none d-xl-table-cell" title="What an hour of them costs the company - Client Profitability costs their time at it">Cost an hour</th>
                    <?php } ?>
                    <th class="d-none d-lg-table-cell"><?= sortLink('last_login', 'Last signed in') ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $user_id => $row) {
                    $is_self = $user_id === intval($session_user_id);
                    $is_archived = !empty($row['user_archived_at']);
                    $is_active = intval($row['user_status']) === 1 && !$is_archived;
                    $is_admin = intval($row['role_is_admin']) === 1;
                    $has_mfa = trim((string) $row['user_token']) !== '';
                    $has_passkeys = !empty($passkey_counts[$user_id]);
                    $display_name = $is_archived ? trim(str_replace(' (archived)', '', $row['user_name'])) : $row['user_name'];
                    $name = escapeHtml($display_name);
                    $quick_url = "modals/user/user.php?id=$user_id";
                    $user_access = $access[$user_id];
                    $access_title = $is_admin ? 'Admins see every client' : trim(
                        ($user_access['allow'] ? 'Only: ' . implode(', ', $user_access['allow']) . '. ' : '')
                        . ($user_access['deny'] ? 'Kept out of: ' . implode(', ', $user_access['deny']) . '.' : '')
                    );
                    $remember_count = $remembered[$user_id] ?? 0;
                    ?>
                    <tr class="itflow-ticket-row <?= !$has_mfa && $is_active && $user_id !== $managed_support_id ? 'is-warning' : '' ?>">
                        <td class="checkbox-column bg-light border-end">
                            <div class="form-check">
                                <?php if ($is_self) { ?>
                                    <input class="form-check-input" type="checkbox" disabled title="That's you - change your own account from Account">
                                <?php } else { ?>
                                    <input class="form-check-input bulk-select" type="checkbox" name="user_ids[]" value="<?= $user_id ?>" aria-label="Select <?= $name ?>">
                                <?php } ?>
                            </div>
                        </td>

                        <!-- Who -->
                        <td class="itflow-ticket-main itflow-user-main">
                            <div class="d-flex align-items-center gap-3">
                                <a class="ajax-modal text-decoration-none <?= $is_active ? '' : 'opacity-50' ?>" href="#" data-modal-url="<?= $quick_url ?>" tabindex="-1" aria-hidden="true"><?= userAvatar($user_id, $display_name, $row['user_avatar']) ?></a>
                                <div class="min-w-0">
                                    <a class="ajax-modal <?= $is_active ? 'fw-semibold text-body' : 'text-body-secondary' ?>" href="#" data-modal-url="<?= $quick_url ?>"><?= $name ?></a>
                                    <?php if ($is_self) { ?><span class="badge rounded-pill bg-primary-subtle text-primary-emphasis fw-normal ms-1">You</span><?php } ?>
                                    <?php if (!empty($row['user_service_account'])) { ?><span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis fw-normal ms-1" data-user-service-account-badge title="Only for API keys to act as - left out of every agent list, and can't sign in"><i class="fas fa-plug me-1"></i>API</span><?php } ?>
                                    <?php if ($user_id === $managed_support_id) { ?><span class="badge rounded-pill bg-info-subtle text-info-emphasis fw-normal ms-1" data-managed-support-user title="<?= escapeHtml(managedManagerName()) ?> signs in as this user for support - only from there, with no password. It takes no seat."><i class="fas fa-headset me-1"></i>Support</span><?php } ?>
                                    <div class="small text-body-secondary text-truncate">
                                        <?= escapeHtml($row['user_email']) ?><button type="button" class="itflow-copy clipboardjs" title="Copy email" data-clipboard-text="<?= escapeHtml($row['user_email']) ?>"><i class="far fa-copy"></i></button>
                                    </div>
                                    <!-- On a phone the role and sign in columns are off to the side - they come along -->
                                    <div class="d-md-none small text-body-secondary"><i class="fas fa-fw <?= $is_admin ? 'fa-user-shield' : 'fa-user-tag' ?> me-1"></i><?= escapeHtml($row['role_name'] ?? 'No role') ?></div>
                                    <div class="d-md-none d-flex flex-wrap gap-1 mt-1">
                                        <?= userStatusPill($row['user_status'], $is_archived) ?>
                                        <?php if (!$is_archived) { ?><?= userMfaPill($row['user_token'], $row['user_config_force_mfa']) ?><?php } ?>
                                    </div>
                                </div>
                            </div>
                        </td>

                        <td class="d-none d-md-table-cell text-nowrap">
                            <?php if ($row['role_name'] === null) { ?>
                                <span class="text-danger-emphasis small"><i class="fas fa-exclamation-triangle me-1"></i>No role</span>
                            <?php } else { ?>
                                <i class="fas fa-fw <?= $is_admin ? 'fa-user-shield text-primary' : 'fa-user-tag text-body-secondary' ?> me-1"></i><?= escapeHtml($row['role_name']) ?>
                            <?php } ?>
                        </td>

                        <!-- Can they sign in, and how -->
                        <td class="d-none d-md-table-cell">
                            <div class="d-flex flex-wrap gap-1">
                                <?= userStatusPill($row['user_status'], $is_archived) ?>
                                <?php if (!$is_archived) { ?><?= userMfaPill($row['user_token'], $row['user_config_force_mfa']) ?><?php } ?>
                            </div>
                            <?php if ($remember_count && !$is_archived) { ?>
                                <div class="small text-body-secondary mt-1 text-nowrap" title="Browsers that skip the MFA code - remember me, at sign in"><i class="fas fa-fw fa-laptop me-1"></i><?= $remember_count ?> remembered browser<?= $remember_count === 1 ? '' : 's' ?></div>
                            <?php } ?>
                            <?php if ($is_archived) { ?>
                                <div class="small text-body-secondary mt-1" title="<?= formatDateTime($row['user_archived_at']) ?>"><?= escapeHtml(timeAgo($row['user_archived_at'])) ?></div>
                            <?php } ?>
                        </td>

                        <td class="d-none d-xl-table-cell small <?= $is_admin ? 'text-body-secondary' : '' ?>" title="<?= escapeHtml($access_title) ?>">
                            <?php if (!$is_admin && ($user_access['allow'] || $user_access['deny'])) { ?><i class="fas fa-fw fa-filter text-warning me-1"></i><?php } ?><?= escapeHtml(userClientAccessText($user_access, $is_admin)) ?>
                        </td>

                        <?php if ($labor_on) {
                            // Their cost an hour now - their own, the company default, or none (functions/labor_cost.php)
                            $labor_now = laborCostRateOn($labor_rates, $user_id, date('Y-m-d'), null); ?>
                            <td class="d-none d-xl-table-cell small text-nowrap" data-labor-now="<?= $user_id ?>">
                                <?php if (!empty($row['user_service_account'])) { ?>
                                    <span class="text-body-tertiary">-</span>
                                <?php } else { ?>
                                    <a class="ajax-modal text-body" href="#" data-modal-url="modals/labor_cost/labor_cost_rates.php?user_id=<?= $user_id ?>" title="Their labor cost">
                                        <?php if ($labor_now !== null) { ?>
                                            <span class="fw-semibold"><?= $labor_money($labor_now) ?></span>
                                        <?php } elseif ($labor_default !== null) { ?>
                                            <span class="text-body-secondary">Default, <?= $labor_money($labor_default) ?></span>
                                        <?php } else { ?>
                                            <span class="text-warning-emphasis"><i class="fas fa-fw fa-exclamation-triangle me-1"></i>Not set</span>
                                        <?php } ?>
                                    </a>
                                <?php } ?>
                            </td>
                        <?php } ?>

                        <td class="d-none d-lg-table-cell small"><?= userLoginHtml($logins[$user_id] ?? null) ?></td>

                        <td class="text-end">
                            <div class="dropdown dropstart">
                                <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                                <div class="dropdown-menu">
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="<?= $quick_url ?>">
                                        <i class="fas fa-fw fa-eye text-secondary me-2"></i>Quick Look
                                    </a>
                                    <?php if ($labor_on && empty($row['user_service_account'])) { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/labor_cost/labor_cost_rates.php?user_id=<?= $user_id ?>">
                                            <i class="fas fa-fw fa-user-tag text-secondary me-2"></i>Labor Cost
                                        </a>
                                    <?php } ?>
                                    <a class="dropdown-item" href="audit_logs.php?user=<?= $user_id ?>">
                                        <i class="fas fa-fw fa-history text-secondary me-2"></i>Audit Log
                                    </a>
                                    <?php if ($is_self) { ?>
                                        <a class="dropdown-item" href="/agent/user/user_details.php">
                                            <i class="fas fa-fw fa-user-cog text-secondary me-2"></i>Your Account
                                        </a>
                                    <?php } elseif ($is_archived) { ?>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/user/user_restore.php?id=<?= $user_id ?>">
                                            <i class="fas fa-fw fa-redo text-secondary me-2"></i>Restore
                                        </a>
                                    <?php } else { ?>
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/user/user_edit.php?id=<?= $user_id ?>">
                                            <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                        </a>
                                        <?php if ($has_mfa || $has_passkeys) { ?>
                                            <a class="dropdown-item confirm-link" data-confirm-title="Turn off their two-step sign-in?" href="post.php?reset_user_mfa=<?= $user_id ?>&csrf_token=<?= $csrf ?>"
                                                data-confirm-text="<?= $name ?> signs in with their password alone<?= intval($row['user_config_force_mfa']) ? ' until they set MFA up again, which they are asked to at their next sign in' : ' until they turn MFA on again' ?><?= $has_passkeys ? ' - their passkeys are removed too' : '' ?>. For a lost or replaced phone."
                                                data-confirm-button="Reset MFA">
                                                <i class="fas fa-fw fa-mobile-alt text-secondary me-2"></i>Reset MFA
                                            </a>
                                        <?php } ?>
                                        <?php if ($remember_count) { ?>
                                            <a class="dropdown-item" href="post.php?revoke_remember_me=<?= $user_id ?>&csrf_token=<?= $csrf ?>">
                                                <i class="fas fa-fw fa-laptop text-secondary me-2"></i>Forget <?= $remember_count ?> Remembered Browser<?= $remember_count === 1 ? '' : 's' ?>
                                            </a>
                                        <?php } ?>
                                        <div class="dropdown-divider"></div>
                                        <?php if ($is_active) { ?>
                                            <a class="dropdown-item text-danger confirm-link" data-confirm-title="Disable this user?" href="post.php?disable_user=<?= $user_id ?>&csrf_token=<?= $csrf ?>"
                                                data-confirm-text="<?= $name ?> is signed out and cannot sign in, and their open tickets and recurring tickets are unassigned. Activating them again does not give those back."
                                                data-confirm-button="Disable">
                                                <i class="fas fa-fw fa-user-slash me-2"></i>Disable
                                            </a>
                                        <?php } else { ?>
                                            <a class="dropdown-item" href="post.php?activate_user=<?= $user_id ?>&csrf_token=<?= $csrf ?>">
                                                <i class="fas fa-fw fa-user-check text-secondary me-2"></i>Activate
                                            </a>
                                        <?php } ?>
                                        <a class="dropdown-item text-danger ajax-modal" href="#" data-modal-url="modals/user/user_archive.php?id=<?= $user_id ?>">
                                            <i class="fas fa-fw fa-archive me-2"></i>Archive
                                        </a>
                                    <?php } ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </form>

    <?php } ?>
    <?php
    $empty_state = $show === 'portal' ? [
        'thing' => 'portal users',
        'icon' => 'fa-user-circle',
        'filtered' => $q !== '' || $portal_client || $portal_access !== '',
        'views' => ['show'],
        'title' => 'Nobody signs in to the client portal yet',
        'text' => "Give a contact portal access from their client's Contacts page - they show here, whichever client they are at.",
    ] : [
        'thing' => 'users',
        'icon' => 'fa-users',
        'filtered' => $q !== '' || $role_filter,
        'archived' => (bool) $archived,
        'views' => ['show'],
        'view' => $show === 'nomfa' ? ['title' => 'Everyone active signs in with MFA', 'icon' => 'fa-check']
            : ($show === 'invited' ? ['title' => 'No invites waiting', 'text' => 'Everyone invited has joined. Invite someone with New User.', 'icon' => 'fa-paper-plane'] : emptyStatePill($shows, $show)),
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<script src="<?= staticFileUrl('/js/bulk_actions.js') ?>"></script>

<?php
require_once "../includes/footer.php";
