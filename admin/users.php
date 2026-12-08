<?php
$pageTitle = 'Users';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();
$actionMsg = $_SESSION['users_action_msg'] ?? '';
$actionErr = $_SESSION['users_action_err'] ?? '';
unset($_SESSION['users_action_msg'], $_SESSION['users_action_err']);

$isOwnerAccount = isOwner();

// Filter parameters (GET)
$allowedRoles = ['all', 'customer', 'admin', 'owner'];
$roleFilter = $_GET['role'] ?? 'all';
if (!in_array($roleFilter, $allowedRoles, true)) {
    $roleFilter = 'all';
}

$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');
$allowedAccountStatuses = ['all', 'active', 'banned', 'unverified'];
$accountStatusFilter = $_GET['account_status'] ?? 'all';
if (!in_array($accountStatusFilter, $allowedAccountStatuses, true)) {
    $accountStatusFilter = 'all';
}

$isValidDate = function (string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
};

if ($dateFrom !== '' && !$isValidDate($dateFrom)) {
    $dateFrom = '';
}
if ($dateTo !== '' && !$isValidDate($dateTo)) {
    $dateTo = '';
}

$queryParams = [];
if ($roleFilter !== 'all') $queryParams['role'] = $roleFilter;
if ($accountStatusFilter !== 'all') $queryParams['account_status'] = $accountStatusFilter;
if ($dateFrom !== '') $queryParams['date_from'] = $dateFrom;
if ($dateTo !== '') $queryParams['date_to'] = $dateTo;
$redirectQuery = !empty($queryParams) ? '?' . http_build_query($queryParams) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isOwnerAccount) {
        $actionErr = 'Only the Owner can manage user roles or account status.';
    } elseif (!verifyCsrfToken()) {
        $actionErr = 'Invalid form submission.';
    } else {
        $action = $_POST['action'] ?? 'update_role';
        $userId = filter_var(
            $_POST['user_id'] ?? 0,
            FILTER_VALIDATE_INT
        );

        if (!$userId || $userId <= 0) {
            $actionErr = 'Invalid user selected.';
        } elseif ($userId === (int)$_SESSION['user_id']) {
            $actionErr = 'You cannot modify, ban, or delete your own account.';
        } elseif ($action === 'ban_user' || $action === 'unban_user' || $action === 'delete_user') {
            $inTransaction = false;
            try {
                $conn->begin_transaction();
                $inTransaction = true;

                // Lock Owner accounts before checking the last Owner.
                $ownerResult = $conn->query(
                    "SELECT user_id
                     FROM users
                     WHERE role = 'owner' AND is_banned = 0
                     FOR UPDATE"
                );
                $activeOwnerCount = $ownerResult->num_rows;

                // Lock target user
                $stmt = $conn->prepare(
                    "SELECT user_id, first_name, last_name, email, role, is_banned
                     FROM users
                     WHERE user_id = ?
                     FOR UPDATE"
                );
                $stmt->bind_param("i", $userId);
                $stmt->execute();
                $target = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$target) {
                    throw new RuntimeException('User not found.');
                }

                $targetRole = $target['role'];
                $targetFullName = trim($target['first_name'] . ' ' . $target['last_name']);
                $actorId = (int)$_SESSION['user_id'];

                if ($action === 'ban_user') {
                    if ($targetRole === 'owner') {
                        $conn->rollback();
                        $inTransaction = false;
                        $actionErr = 'You cannot ban another Owner account.';
                    } elseif ((int)$target['is_banned'] === 1) {
                        $conn->rollback();
                        $inTransaction = false;
                        $actionMsg = 'This user account is already suspended.';
                    } else {
                        $banReason = trim($_POST['ban_reason'] ?? '');
                        if (strlen($banReason) > 255) {
                            $banReason = substr($banReason, 0, 255);
                        }
                        if ($banReason === '') {
                            $banReason = 'Suspended by Owner';
                        }

                        $updStmt = $conn->prepare(
                            "UPDATE users
                             SET is_banned = 1,
                                 banned_at = NOW(),
                                 banned_by = ?,
                                 ban_reason = ?,
                                 session_version = session_version + 1
                             WHERE user_id = ?"
                        );
                        $updStmt->bind_param("isi", $actorId, $banReason, $userId);
                        $updStmt->execute();
                        $updStmt->close();

                        $details = "Suspended {$targetFullName} ({$target['email']}): {$banReason}";
                        if (strlen($details) > 255) {
                            $details = substr($details, 0, 255);
                        }

                        $auditStmt = $conn->prepare(
                            "INSERT INTO admin_audit_log
                             (actor_user_id, target_user_id, action_type, old_role, new_role, details)
                             VALUES (?, ?, 'user_banned', ?, ?, ?)"
                        );
                        $auditStmt->bind_param("iisss", $actorId, $userId, $targetRole, $targetRole, $details);
                        $auditStmt->execute();
                        $auditStmt->close();

                        $conn->commit();
                        $inTransaction = false;
                        $actionMsg = "Account for {$targetFullName} has been suspended.";
                    }
                } elseif ($action === 'unban_user') {
                    if ((int)$target['is_banned'] === 0) {
                        $conn->rollback();
                        $inTransaction = false;
                        $actionMsg = 'This user account is not currently suspended.';
                    } else {
                        $updStmt = $conn->prepare(
                            "UPDATE users
                             SET is_banned = 0,
                                 banned_at = NULL,
                                 banned_by = NULL,
                                 ban_reason = NULL
                             WHERE user_id = ?"
                        );
                        $updStmt->bind_param("i", $userId);
                        $updStmt->execute();
                        $updStmt->close();

                        $details = "Restored {$targetFullName} ({$target['email']})";
                        if (strlen($details) > 255) {
                            $details = substr($details, 0, 255);
                        }

                        $auditStmt = $conn->prepare(
                            "INSERT INTO admin_audit_log
                             (actor_user_id, target_user_id, action_type, old_role, new_role, details)
                             VALUES (?, ?, 'user_unbanned', ?, ?, ?)"
                        );
                        $auditStmt->bind_param("iisss", $actorId, $userId, $targetRole, $targetRole, $details);
                        $auditStmt->execute();
                        $auditStmt->close();

                        $conn->commit();
                        $inTransaction = false;
                        $actionMsg = "Account for {$targetFullName} has been restored.";
                    }
                } elseif ($action === 'delete_user') {
                    if ($targetRole === 'owner') {
                        $conn->rollback();
                        $inTransaction = false;
                        $actionErr = 'You cannot permanently remove an Owner account.';
                    } else {
                        // Check historical/foreign-key dependencies before deleting
                        $histStmt = $conn->prepare(
                            "SELECT
                                (SELECT COUNT(*) FROM orders WHERE user_id = ?) +
                                (SELECT COUNT(*) FROM archived_orders WHERE user_id = ?) +
                                (SELECT COUNT(*) FROM reviews WHERE user_id = ?) +
                                (SELECT COUNT(*) FROM admin_codes WHERE created_by = ? OR used_by = ?) AS total_refs"
                        );
                        $histStmt->bind_param("iiiii", $userId, $userId, $userId, $userId, $userId);
                        $histStmt->execute();
                        $histRow = $histStmt->get_result()->fetch_assoc();
                        $histStmt->close();

                        $totalRefs = (int)($histRow['total_refs'] ?? 0);

                        if ($totalRefs > 0) {
                            $conn->rollback();
                            $inTransaction = false;
                            $actionErr = "Cannot permanently delete {$targetFullName} because they have existing orders, reviews, or admin invite records. Deleting them would erase order history and revenue records. Use Ban Account instead.";
                        } else {
                            // Record audit log entry before deleting user (target_user_id becomes NULL via ON DELETE SET NULL, details preserves identity)
                            $details = "Permanently removed {$targetFullName} ({$target['email']})";
                            if (strlen($details) > 255) {
                                $details = substr($details, 0, 255);
                            }

                            $auditStmt = $conn->prepare(
                                "INSERT INTO admin_audit_log
                                 (actor_user_id, target_user_id, action_type, old_role, new_role, details)
                                 VALUES (?, ?, 'user_deleted', ?, 'deleted', ?)"
                            );
                            $auditStmt->bind_param("iiss", $actorId, $userId, $targetRole, $details);
                            $auditStmt->execute();
                            $auditStmt->close();

                            $delStmt = $conn->prepare("DELETE FROM users WHERE user_id = ?");
                            $delStmt->bind_param("i", $userId);
                            $delStmt->execute();
                            $deletedRows = $delStmt->affected_rows;
                            $delStmt->close();

                            if ($deletedRows !== 1) {
                                throw new RuntimeException('Delete affected 0 rows.');
                            }

                            $conn->commit();
                            $inTransaction = false;
                            $actionMsg = "User {$targetFullName} has been permanently removed.";
                        }
                    }
                }
            } catch (Throwable $e) {
                if ($inTransaction) {
                    try { $conn->rollback(); } catch (Throwable $x) {}
                }
                logError('Owner user management action failed', $e->getMessage());
                $actionErr = 'The requested user action could not be completed.';
            }
        } else {
            $newRole = $_POST['role'] ?? '';

            if (!in_array($newRole, ['customer', 'admin', 'owner'], true)) {
                $actionErr = 'Invalid request.';
            } else {
                $inTransaction = false;
                try {
                    $conn->begin_transaction();
                    $inTransaction = true;

                    // Lock Owner accounts before checking the last Owner.
                    $ownerResult = $conn->query(
                        "SELECT user_id
                         FROM users
                         WHERE role = 'owner' AND is_banned = 0
                         FOR UPDATE"
                    );

                    $ownerCount = $ownerResult->num_rows;

                    // Lock and retrieve the target user's current role.
                    $stmt = $conn->prepare(
                        "SELECT role
                         FROM users
                         WHERE user_id = ?
                         FOR UPDATE"
                    );

                    $stmt->bind_param("i", $userId);
                    $stmt->execute();

                    $target = $stmt->get_result()->fetch_assoc();
                    $stmt->close();

                    if (!$target) {
                        throw new RuntimeException('User not found.');
                    }

                    $oldRole = $target['role'];

                    if ($oldRole === $newRole) {
                        $conn->rollback();
                        $inTransaction = false;
                        $actionMsg = 'The user already has that role.';
                    } elseif (
                        $oldRole !== 'owner' &&
                        $newRole === 'owner' &&
                        ($_POST['confirm_owner'] ?? '') !== '1'
                    ) {
                        $conn->rollback();
                        $inTransaction = false;
                        $actionErr = 'Confirmation is required before granting Owner access.';
                    } elseif (
                        $oldRole === 'owner' &&
                        $newRole !== 'owner' &&
                        $ownerCount <= 1
                    ) {
                        $conn->rollback();
                        $inTransaction = false;
                        $actionErr = 'You cannot demote the last active Owner.';
                    } else {
                        // Update the user's role.
                        $stmt = $conn->prepare(
                            "UPDATE users
                             SET role = ?
                             WHERE user_id = ?"
                        );

                        $stmt->bind_param("si", $newRole, $userId);
                        $stmt->execute();
                        $stmt->close();

                        // Record the role change in the audit table.
                        $actorId = (int)$_SESSION['user_id'];

                        $stmt = $conn->prepare(
                            "INSERT INTO admin_audit_log
                             (actor_user_id, target_user_id, action_type, old_role, new_role)
                             VALUES (?, ?, 'role_change', ?, ?)"
                        );

                        $stmt->bind_param(
                            "iiss",
                            $actorId,
                            $userId,
                            $oldRole,
                            $newRole
                        );

                        $stmt->execute();
                        $stmt->close();

                        $conn->commit();
                        $inTransaction = false;

                        $actionMsg = "User role updated to {$newRole}.";
                    }
                } catch (Throwable $e) {
                    if ($inTransaction) {
                        try { $conn->rollback(); } catch (Throwable $x) {}
                    }

                    logError(
                        'Owner role update failed',
                        $e->getMessage()
                    );

                    $actionErr = 'The role change could not be completed.';
                }
            }
        }
    }

    $_SESSION['users_action_msg'] = $actionMsg;
    $_SESSION['users_action_err'] = $actionErr;
    $conn->close();
    header('Location: users.php' . $redirectQuery);
    exit();
}

// Fetch filtered users using prepared statements.
$conditions = [];
$params = [];
$types = '';

if ($roleFilter !== 'all') {
    $conditions[] = 'u.role = ?';
    $params[] = $roleFilter;
    $types .= 's';
}

if ($accountStatusFilter === 'active') {
    $conditions[] = 'u.is_banned = 0 AND u.email_verified = 1';
} elseif ($accountStatusFilter === 'banned') {
    $conditions[] = 'u.is_banned = 1';
} elseif ($accountStatusFilter === 'unverified') {
    $conditions[] = 'u.is_banned = 0 AND u.email_verified = 0';
}

if ($dateFrom !== '') {
    $conditions[] = 'u.created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
    $types .= 's';
}

if ($dateTo !== '') {
    $conditions[] = 'u.created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
    $types .= 's';
}

$sql = "
    SELECT u.user_id, u.first_name, u.last_name, u.email, u.role, u.is_banned,
           u.ban_reason, u.email_verified, u.pending_email, u.created_at,
           (
               (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.user_id) +
               (SELECT COUNT(*) FROM archived_orders ao WHERE ao.user_id = u.user_id) +
               (SELECT COUNT(*) FROM reviews r WHERE r.user_id = u.user_id) +
               (SELECT COUNT(*) FROM admin_codes ac WHERE ac.created_by = u.user_id OR ac.used_by = u.user_id)
           ) AS history_count
    FROM users u
";
if (!empty($conditions)) {
    $sql .= " WHERE " . implode(' AND ', $conditions);
}
$sql .= " ORDER BY u.created_at DESC";

$stmt = $conn->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$users = $stmt->get_result();
$stmt->close();
?>

<style>
/* ========================================
   SipHappens Coffee - Role Dropdown
   Dark & Orange Admin Theme
======================================== */

.role-action-form {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}

.role-select {
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: var(--dark-bg);
    color: var(--text-main);
    font-family: inherit;
    font-size: 0.88rem;
    cursor: pointer;
    min-width: 120px;
}

.role-select:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 2px rgba(230, 126, 34, 0.2);
}

.role-select option {
    background: var(--card-bg);
    color: var(--text-main);
}

.btn-accept {
    padding: 8px 14px;
    background: var(--primary);
    color: #fff;
    border: none;
    border-radius: 6px;
    font-family: inherit;
    font-size: 0.85rem;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.2s;
}

.btn-accept:hover {
    background: var(--primary-hover);
}

@media (max-width: 768px) {
    .role-action-form {
        flex-direction: column;
        align-items: stretch;
    }

    .role-select,
    .btn-accept {
        width: 100%;
    }
}

/* Owner Access Confirmation Modal */
.owner-confirm-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.78);
    backdrop-filter: blur(3px);
    z-index: 9999;
    align-items: center;
    justify-content: center;
    padding: 20px;
}

.owner-confirm-overlay.active {
    display: flex;
}

.owner-confirm-dialog {
    width: 100%;
    max-width: 470px;
    background: var(--card-bg);
    border: 1px solid var(--primary);
    border-radius: 10px;
    box-shadow: 0 18px 45px rgba(0, 0, 0, 0.6);
    overflow: hidden;
    color: var(--text-main);
}

.owner-confirm-header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 18px 22px;
    border-bottom: 1px solid var(--border);
    background: rgba(230, 126, 34, 0.1);
}

.owner-confirm-header i {
    font-size: 1.4rem;
    color: var(--primary);
}

.owner-confirm-header h2 {
    margin: 0;
    font-size: 1.1rem;
    color: var(--text-main);
}

.owner-confirm-body {
    padding: 20px 22px;
    font-size: 0.92rem;
    line-height: 1.55;
    color: var(--text-muted);
}

.owner-target-box {
    margin: 14px 0;
    padding: 12px 14px;
    background: var(--dark-bg);
    border: 1px solid var(--border);
    border-left: 3px solid var(--primary);
    border-radius: 6px;
}

.owner-target-box strong {
    display: block;
    color: var(--text-main);
    font-size: 0.98rem;
}

.owner-target-box span {
    display: block;
    color: var(--text-muted);
    font-size: 0.85rem;
    margin-top: 2px;
    overflow-wrap: anywhere;
}

.owner-confirm-warning {
    color: var(--text-main);
    margin: 0;
}

.owner-confirm-footer {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    padding: 16px 22px;
    border-top: 1px solid var(--border);
    background: var(--dark-bg);
}

.btn-modal-cancel {
    padding: 9px 18px;
    background: transparent;
    color: var(--text-main);
    border: 1px solid var(--border);
    border-radius: 6px;
    font-family: inherit;
    font-size: 0.88rem;
    font-weight: 600;
    cursor: pointer;
    transition: border-color 0.2s, color 0.2s;
}

.btn-modal-cancel:hover {
    border-color: var(--text-main);
}

.btn-modal-confirm {
    padding: 9px 18px;
    background: var(--primary);
    color: #fff;
    border: none;
    border-radius: 6px;
    font-family: inherit;
    font-size: 0.88rem;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.2s;
}

.btn-modal-confirm:hover {
    background: var(--primary-hover);
}

.btn-modal-confirm.danger {
    background: var(--error);
}

.btn-modal-confirm.danger:hover {
    opacity: 0.9;
}

.user-actions-stack {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.user-account-btns {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.btn-user-ban,
.btn-user-unban,
.btn-user-delete {
    padding: 6px 11px;
    border-radius: 5px;
    border: none;
    font-family: inherit;
    font-size: 0.78rem;
    font-weight: 600;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}

.btn-user-ban {
    background: #c0392b;
    color: #fff;
}

.btn-user-ban:hover {
    background: #a93226;
}

.btn-user-unban {
    background: var(--success);
    color: #fff;
}

.btn-user-unban:hover {
    opacity: 0.9;
}

.btn-user-delete {
    background: transparent;
    color: var(--error);
    border: 1px solid var(--error);
}

.btn-user-delete:hover:not(:disabled) {
    background: var(--error);
    color: #fff;
}

.btn-user-delete:disabled {
    opacity: 0.45;
    cursor: not-allowed;
    border-color: var(--border);
    color: var(--text-muted);
}

.ban-reason-input {
    width: 100%;
    margin-top: 12px;
    padding: 9px 12px;
    background: var(--dark-bg);
    border: 1px solid var(--border);
    border-radius: 6px;
    color: var(--text-main);
    font-family: inherit;
    font-size: 0.88rem;
}

.ban-reason-input:focus {
    outline: none;
    border-color: var(--primary);
}
</style>

<div class="admin-content">

    <div class="admin-page-header">
        <h1>Users</h1>
        <p>View registered users and manage their accounts.</p>
    </div>

    <form method="GET" action="users.php" class="admin-filter-bar">
        <div class="admin-filter-field">
            <label for="filterRole">Role</label>
            <select name="role" id="filterRole">
                <option value="all" <?= $roleFilter === 'all' ? 'selected' : '' ?>>All Roles</option>
                <option value="customer" <?= $roleFilter === 'customer' ? 'selected' : '' ?>>Customer</option>
                <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Admin</option>
                <option value="owner" <?= $roleFilter === 'owner' ? 'selected' : '' ?>>Owner</option>
            </select>
        </div>

        <div class="admin-filter-field">
            <label for="filterStatus">Status</label>
            <select name="account_status" id="filterStatus">
                <option value="all" <?= $accountStatusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
                <option value="active" <?= $accountStatusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="banned" <?= $accountStatusFilter === 'banned' ? 'selected' : '' ?>>Banned</option>
                <option value="unverified" <?= $accountStatusFilter === 'unverified' ? 'selected' : '' ?>>Unverified</option>
            </select>
        </div>

        <div class="admin-filter-field">
            <label for="dateFrom">Joined From</label>
            <input type="date" name="date_from" id="dateFrom" value="<?= sanitize($dateFrom) ?>">
        </div>

        <div class="admin-filter-field">
            <label for="dateTo">Joined To</label>
            <input type="date" name="date_to" id="dateTo" value="<?= sanitize($dateTo) ?>">
        </div>

        <div class="admin-filter-actions">
            <button type="submit" class="btn-filter-apply">
                <i class="fas fa-filter"></i> Apply Filters
            </button>
            <?php if (!empty($queryParams)): ?>
                <a href="users.php" class="btn-filter-reset">Reset</a>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($actionMsg): ?>
        <div class="alert alert-success">
            <?= sanitize($actionMsg) ?>
        </div>
    <?php endif; ?>

    <?php if ($actionErr): ?>
        <div class="alert alert-error">
            <?= sanitize($actionErr) ?>
        </div>
    <?php endif; ?>

    <div class="table-container">
        <table class="admin-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Joined</th>

                    <?php if ($isOwnerAccount): ?>
                        <th>Actions</th>
                    <?php endif; ?>
                </tr>
            </thead>

            <tbody>
            <?php if ($users->num_rows === 0): ?>
                <tr>
                    <td colspan="<?= $isOwnerAccount ? 6 : 5 ?>" style="text-align:center; color:var(--text-muted);">
                        No users matched the selected filters.
                    </td>
                </tr>
            <?php endif; ?>
            <?php while ($u = $users->fetch_assoc()): ?>
                <tr>
                    <td>
                        <?= sanitize(
                            $u['first_name'] . ' ' . $u['last_name']
                        ) ?>
                    </td>

                    <td>
                        <?= sanitize($u['email']) ?>
                        <?php if (!empty($u['pending_email'])): ?>
                            <br><small style="color: var(--primary);">Pending: <?= sanitize($u['pending_email']) ?></small>
                        <?php endif; ?>
                    </td>

                    <td>
                        <span class="status <?= 
                            $u['role'] === 'admin' || $u['role'] === 'owner'
                                ? 'processing'
                                : 'pending'
                        ?>">
                            <?= sanitize($u['role']) ?>
                        </span>
                    </td>

                    <td>
                        <?php if ((int)$u['is_banned'] === 1): ?>
                            <span class="status cancelled">Banned</span>
                            <?php if (!empty($u['ban_reason'])): ?>
                                <br><small style="color: var(--text-muted);"><?= sanitize($u['ban_reason']) ?></small>
                            <?php endif; ?>
                        <?php elseif ((int)$u['email_verified'] === 0): ?>
                            <span class="status pending">Unverified</span>
                        <?php else: ?>
                            <span class="status delivered">Active</span>
                        <?php endif; ?>
                    </td>

                    <td>
                        <?= date(
                            'M d, Y',
                            strtotime($u['created_at'])
                        ) ?>
                    </td>

                    <?php if ($isOwnerAccount): ?>
                        <td>
                            <?php if (
                                (int)$u['user_id'] !==
                                (int)$_SESSION['user_id']
                            ): ?>

                                <div class="user-actions-stack">
                                    <form
                                        method="POST"
                                        action="users.php<?= sanitize($redirectQuery) ?>"
                                        class="role-action-form"
                                        data-current-role="<?= sanitize($u['role']) ?>"
                                        data-user-name="<?= sanitize($u['first_name'] . ' ' . $u['last_name']) ?>"
                                        data-user-email="<?= sanitize($u['email']) ?>"
                                    >
                                        <?= csrfField() ?>

                                        <input type="hidden" name="action" value="update_role">

                                        <input
                                            type="hidden"
                                            name="user_id"
                                            value="<?= (int)$u['user_id'] ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="confirm_owner"
                                            value="0"
                                            class="confirm-owner-input"
                                        >

                                        <select
                                            name="role"
                                            class="role-select"
                                            aria-label="Select role for <?= sanitize(
                                                $u['first_name'] . ' ' . $u['last_name']
                                            ) ?>"
                                            required
                                        >
                                            <option
                                                value="customer"
                                                <?= $u['role'] === 'customer'
                                                    ? 'selected'
                                                    : '' ?>
                                            >
                                                Customer
                                            </option>

                                            <option
                                                value="admin"
                                                <?= $u['role'] === 'admin'
                                                    ? 'selected'
                                                    : '' ?>
                                            >
                                                Admin
                                            </option>

                                            <option
                                                value="owner"
                                                <?= $u['role'] === 'owner'
                                                    ? 'selected'
                                                    : '' ?>
                                            >
                                                Owner
                                            </option>
                                        </select>

                                        <button
                                            type="submit"
                                            class="btn-accept"
                                        >
                                            Update Role
                                        </button>
                                    </form>

                                    <div class="user-account-btns">
                                        <?php if ($u['role'] === 'owner'): ?>
                                            <span style="color: var(--text-muted); font-size: 0.78rem; display: inline-flex; align-items: center; gap: 5px;">
                                                <i class="fas fa-shield-halved" style="color: var(--primary);"></i> Owner accounts cannot be banned or removed
                                            </span>
                                        <?php else: ?>
                                            <?php if ((int)$u['is_banned'] === 1): ?>
                                                <form
                                                    method="POST"
                                                    action="users.php<?= sanitize($redirectQuery) ?>"
                                                    class="user-account-action-form"
                                                    data-action-type="unban_user"
                                                    data-user-name="<?= sanitize($u['first_name'] . ' ' . $u['last_name']) ?>"
                                                    data-user-email="<?= sanitize($u['email']) ?>"
                                                >
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="unban_user">
                                                    <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                                                    <button type="submit" class="btn-user-unban">
                                                        <i class="fas fa-user-check"></i> Unban
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <form
                                                    method="POST"
                                                    action="users.php<?= sanitize($redirectQuery) ?>"
                                                    class="user-account-action-form"
                                                    data-action-type="ban_user"
                                                    data-user-name="<?= sanitize($u['first_name'] . ' ' . $u['last_name']) ?>"
                                                    data-user-email="<?= sanitize($u['email']) ?>"
                                                >
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="ban_user">
                                                    <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                                                    <input type="hidden" name="ban_reason" value="" class="ban-reason-hidden">
                                                    <button type="submit" class="btn-user-ban">
                                                        <i class="fas fa-ban"></i> Ban
                                                    </button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if ((int)$u['history_count'] === 0): ?>
                                                <form
                                                    method="POST"
                                                    action="users.php<?= sanitize($redirectQuery) ?>"
                                                    class="user-account-action-form"
                                                    data-action-type="delete_user"
                                                    data-user-name="<?= sanitize($u['first_name'] . ' ' . $u['last_name']) ?>"
                                                    data-user-email="<?= sanitize($u['email']) ?>"
                                                >
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete_user">
                                                    <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                                                    <button type="submit" class="btn-user-delete">
                                                        <i class="fas fa-trash"></i> Remove
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <button
                                                    type="button"
                                                    class="btn-user-delete"
                                                    disabled
                                                    title="Cannot permanently delete users with existing orders, reviews, or admin invite records. Use Ban instead."
                                                >
                                                    <i class="fas fa-lock"></i> History Kept
                                                </button>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>

                            <?php else: ?>

                                <span style="color:var(--text-muted);font-size:0.8rem;">
                                    You
                                </span>

                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>

</div>

<?php if ($isOwnerAccount): ?>
<div
    class="owner-confirm-overlay"
    id="ownerConfirmModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="ownerConfirmTitle"
>
    <div class="owner-confirm-dialog">
        <div class="owner-confirm-header">
            <i class="fas fa-shield-halved"></i>
            <h2 id="ownerConfirmTitle">Confirm Granting Owner Access</h2>
        </div>

        <div class="owner-confirm-body">
            <p style="margin: 0;">You are about to grant <strong>Owner</strong> access to:</p>

            <div class="owner-target-box">
                <strong id="ownerConfirmUserName"></strong>
                <span id="ownerConfirmUserEmail"></span>
            </div>

            <p class="owner-confirm-warning">
                Owner access grants full administrative privileges, including the ability to
                <strong>manage all user roles</strong> (promote or demote admins and owners) and
                <strong>generate Admin invitation codes</strong>.
            </p>
        </div>

        <div class="owner-confirm-footer">
            <button type="button" class="btn-modal-cancel" id="ownerConfirmCancelBtn">
                Cancel
            </button>
            <button type="button" class="btn-modal-confirm" id="ownerConfirmProceedBtn">
                Confirm Grant Owner
            </button>
        </div>
    </div>
</div>

<div
    class="owner-confirm-overlay"
    id="userAccountActionModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="userActionModalTitle"
>
    <div class="owner-confirm-dialog">
        <div class="owner-confirm-header">
            <i class="fas fa-triangle-exclamation" id="userActionModalIcon"></i>
            <h2 id="userActionModalTitle">Confirm Account Action</h2>
        </div>

        <div class="owner-confirm-body">
            <p style="margin: 0;" id="userActionModalQuestion">Are you sure you want to remove this user?</p>

            <div class="owner-target-box">
                <strong id="userActionTargetName"></strong>
                <span id="userActionTargetEmail"></span>
            </div>

            <p class="owner-confirm-warning" id="userActionModalDescription"></p>

            <div id="userActionReasonWrap" style="display: none;">
                <input
                    type="text"
                    id="userActionReasonInput"
                    class="ban-reason-input"
                    maxlength="255"
                    placeholder="Reason for suspension (optional)"
                >
            </div>
        </div>

        <div class="owner-confirm-footer">
            <button type="button" class="btn-modal-cancel" id="userActionCancelBtn">
                Cancel
            </button>
            <button type="button" class="btn-modal-confirm danger" id="userActionProceedBtn">
                Confirm
            </button>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('ownerConfirmModal');
    const userNameEl = document.getElementById('ownerConfirmUserName');
    const userEmailEl = document.getElementById('ownerConfirmUserEmail');
    const cancelBtn = document.getElementById('ownerConfirmCancelBtn');
    const proceedBtn = document.getElementById('ownerConfirmProceedBtn');

    let pendingForm = null;

    function closeOwnerModal(resetSelect) {
        if (!modal) return;
        modal.classList.remove('active');
        if (resetSelect && pendingForm) {
            const select = pendingForm.querySelector('select[name="role"]');
            const confirmInput = pendingForm.querySelector('.confirm-owner-input');
            if (select && pendingForm.dataset.currentRole) {
                select.value = pendingForm.dataset.currentRole;
            }
            if (confirmInput) {
                confirmInput.value = '0';
            }
        }
        pendingForm = null;
    }

    if (modal && cancelBtn && proceedBtn) {
        document.querySelectorAll('.role-action-form').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                const select = form.querySelector('select[name="role"]');
                const confirmInput = form.querySelector('.confirm-owner-input');
                const currentRole = form.dataset.currentRole || '';

                if (!select || !confirmInput) {
                    return;
                }

                if (select.value === 'owner' && currentRole !== 'owner' && confirmInput.value !== '1') {
                    e.preventDefault();
                    pendingForm = form;
                    userNameEl.textContent = form.dataset.userName || 'Selected User';
                    userEmailEl.textContent = form.dataset.userEmail || '';
                    modal.classList.add('active');
                    cancelBtn.focus();
                }
            });
        });

        cancelBtn.addEventListener('click', function () {
            closeOwnerModal(true);
        });

        proceedBtn.addEventListener('click', function () {
            if (!pendingForm) {
                return;
            }
            const formToSubmit = pendingForm;
            const confirmInput = formToSubmit.querySelector('.confirm-owner-input');
            if (confirmInput) {
                confirmInput.value = '1';
            }
            modal.classList.remove('active');
            pendingForm = null;
            formToSubmit.submit();
        });

        modal.addEventListener('click', function (e) {
            if (e.target === modal) {
                closeOwnerModal(true);
            }
        });
    }

    // Account Ban / Unban / Permanent Delete confirmation modal
    const acctModal = document.getElementById('userAccountActionModal');
    const acctTitle = document.getElementById('userActionModalTitle');
    const acctQuestion = document.getElementById('userActionModalQuestion');
    const acctName = document.getElementById('userActionTargetName');
    const acctEmail = document.getElementById('userActionTargetEmail');
    const acctDesc = document.getElementById('userActionModalDescription');
    const acctReasonWrap = document.getElementById('userActionReasonWrap');
    const acctReasonInput = document.getElementById('userActionReasonInput');
    const acctCancelBtn = document.getElementById('userActionCancelBtn');
    const acctProceedBtn = document.getElementById('userActionProceedBtn');

    let pendingAcctForm = null;

    function closeAcctModal() {
        if (!acctModal) return;
        acctModal.classList.remove('active');
        pendingAcctForm = null;
        if (acctReasonInput) {
            acctReasonInput.value = '';
        }
    }

    if (acctModal && acctCancelBtn && acctProceedBtn) {
        document.querySelectorAll('.user-account-action-form').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                if (form.dataset.confirmed === '1') {
                    return;
                }
                e.preventDefault();
                pendingAcctForm = form;
                const actionType = form.dataset.actionType || '';
                acctName.textContent = form.dataset.userName || 'Selected User';
                acctEmail.textContent = form.dataset.userEmail || '';
                acctReasonWrap.style.display = 'none';
                acctProceedBtn.classList.add('danger');

                if (actionType === 'ban_user') {
                    acctTitle.textContent = 'Suspend User Account';
                    acctQuestion.textContent = 'Are you sure you want to suspend this user?';
                    acctDesc.textContent = 'This is a reversible ban: the user will be logged out immediately, blocked from signing in or re-registering with this email, and all order history and records will be preserved.';
                    acctReasonWrap.style.display = 'block';
                    acctProceedBtn.textContent = 'Confirm Ban';
                } else if (actionType === 'unban_user') {
                    acctTitle.textContent = 'Restore User Account';
                    acctQuestion.textContent = 'Are you sure you want to restore this user?';
                    acctDesc.textContent = 'This will unban the account so the user can sign in and place orders again.';
                    acctProceedBtn.classList.remove('danger');
                    acctProceedBtn.textContent = 'Confirm Unban';
                } else {
                    acctTitle.textContent = 'Permanently Remove User';
                    acctQuestion.textContent = 'Are you sure you want to remove this user?';
                    acctDesc.textContent = 'This is a PERMANENT deletion. The account and its posts/messages will be permanently deleted and cannot be undone.';
                    acctProceedBtn.textContent = 'Confirm Permanent Delete';
                }

                acctModal.classList.add('active');
                acctCancelBtn.focus();
            });
        });

        acctCancelBtn.addEventListener('click', closeAcctModal);

        acctProceedBtn.addEventListener('click', function () {
            if (!pendingAcctForm) return;
            const formToSubmit = pendingAcctForm;
            const reasonHidden = formToSubmit.querySelector('.ban-reason-hidden');
            if (reasonHidden && acctReasonInput) {
                reasonHidden.value = acctReasonInput.value.trim();
            }
            formToSubmit.dataset.confirmed = '1';
            closeAcctModal();
            formToSubmit.submit();
        });

        acctModal.addEventListener('click', function (e) {
            if (e.target === acctModal) {
                closeAcctModal();
            }
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            if (modal && modal.classList.contains('active')) {
                closeOwnerModal(true);
            }
            if (acctModal && acctModal.classList.contains('active')) {
                closeAcctModal();
            }
        }
    });
});
</script>
<?php endif; ?>

<?php
$conn->close();
require __DIR__ . '/includes/admin_footer.php';
?>