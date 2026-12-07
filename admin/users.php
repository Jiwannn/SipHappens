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
if ($dateFrom !== '') $queryParams['date_from'] = $dateFrom;
if ($dateTo !== '') $queryParams['date_to'] = $dateTo;
$redirectQuery = !empty($queryParams) ? '?' . http_build_query($queryParams) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isOwnerAccount) {
        $actionErr = 'Only the Owner can change user roles.';
    } elseif (!verifyCsrfToken()) {
        $actionErr = 'Invalid form submission.';
    } else {
        $userId = filter_var(
            $_POST['user_id'] ?? 0,
            FILTER_VALIDATE_INT
        );

        $newRole = $_POST['role'] ?? '';

        if (
            !$userId ||
            !in_array($newRole, ['customer', 'admin', 'owner'], true)
        ) {
            $actionErr = 'Invalid request.';
        } elseif ($userId === (int)$_SESSION['user_id']) {
            $actionErr = 'You cannot change your own role.';
        } else {
            $inTransaction = false;
            try {
                $conn->begin_transaction();
                $inTransaction = true;

                // Lock Owner accounts before checking the last Owner.
                $ownerResult = $conn->query(
                    "SELECT user_id
                     FROM users
                     WHERE role = 'owner'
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
                    $actionErr = 'You cannot demote the last Owner.';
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
                         (actor_user_id, target_user_id, old_role, new_role)
                         VALUES (?, ?, ?, ?)"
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
    $conditions[] = 'role = ?';
    $params[] = $roleFilter;
    $types .= 's';
}

if ($dateFrom !== '') {
    $conditions[] = 'created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
    $types .= 's';
}

if ($dateTo !== '') {
    $conditions[] = 'created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
    $types .= 's';
}

$sql = "SELECT user_id, first_name, last_name, email, role, created_at FROM users";
if (!empty($conditions)) {
    $sql .= " WHERE " . implode(' AND ', $conditions);
}
$sql .= " ORDER BY created_at DESC";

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
                    <th>Joined</th>

                    <?php if ($isOwnerAccount): ?>
                        <th>Actions</th>
                    <?php endif; ?>
                </tr>
            </thead>

            <tbody>
            <?php if ($users->num_rows === 0): ?>
                <tr>
                    <td colspan="<?= $isOwnerAccount ? 5 : 4 ?>" style="text-align:center; color:var(--text-muted);">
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

                                <form
                                    method="POST"
                                    action="users.php<?= sanitize($redirectQuery) ?>"
                                    class="role-action-form"
                                    data-current-role="<?= sanitize($u['role']) ?>"
                                    data-user-name="<?= sanitize($u['first_name'] . ' ' . $u['last_name']) ?>"
                                    data-user-email="<?= sanitize($u['email']) ?>"
                                >
                                    <?= csrfField() ?>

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

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('ownerConfirmModal');
    const userNameEl = document.getElementById('ownerConfirmUserName');
    const userEmailEl = document.getElementById('ownerConfirmUserEmail');
    const cancelBtn = document.getElementById('ownerConfirmCancelBtn');
    const proceedBtn = document.getElementById('ownerConfirmProceedBtn');

    if (!modal || !cancelBtn || !proceedBtn) {
        return;
    }

    let pendingForm = null;

    function closeOwnerModal(resetSelect) {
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

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('active')) {
            closeOwnerModal(true);
        }
    });
});
</script>
<?php endif; ?>

<?php
$conn->close();
require __DIR__ . '/includes/admin_footer.php';
?>