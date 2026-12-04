
<?php
$pageTitle = 'Users';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();
$actionMsg = '';
$actionErr = '';

$isOwnerAccount = isOwner();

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
            try {
                $conn->begin_transaction();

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
                    $actionMsg = 'The user already has that role.';
                } elseif (
                    $oldRole === 'owner' &&
                    $newRole !== 'owner' &&
                    $ownerCount <= 1
                ) {
                    $conn->rollback();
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

                    $actionMsg = "User role updated to {$newRole}.";
                }
            } catch (Throwable $e) {
                if ($conn->in_transaction) {
                    $conn->rollback();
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

$users = $conn->query("
    SELECT user_id, first_name, last_name, email, role, created_at
    FROM users
    ORDER BY created_at DESC
");
?>

<style>
/* ========================================
   SipHappens Coffee - Role Dropdown
   White and Orange Theme
<?php endif; ?>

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
    <?php while ($u = $users->fetch_assoc()): ?>
        <tr>
            <td>
                <?= sanitize(
                    $u['first_name'] . ' ' . $u['last_name']
                ) ?>
            </td>

            <td><?= sanitize($u['email']) ?></td>

            <td>
                <span class="status <?= $u['role'] === 'admin' || $u['role'] === 'owner'
                    ? 'processing'
                    : 'pending' ?>">
                    <?= sanitize($u['role']) ?>
                </span>
            </td>

            <td>
                <?= date('M d, Y', strtotime($u['created_at'])) ?>
            </td>

            <?php if ($isOwnerAccount): ?>
                <td>
                    <?php if (
                        (int)$u['user_id'] !== (int)$_SESSION['user_id']
                    ): ?>

                        <form method="POST" class="role-action-form">
                            <?= csrfField() ?>

                            <input
                                type="hidden"
                                name="user_id"
                                value="<?= (int)$u['user_id'] ?>"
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
                                    <?= $u['role'] === 'customer' ? 'selected' : '' ?>
                                >
                                    Customer
                                </option>

                                <option
                                    value="admin"
                                    <?= $u['role'] === 'admin' ? 'selected' : '' ?>
                                >
                                    Admin
                                </option>

                                <option
                                    value="owner"
                                    <?= $u['role'] === 'owner' ? 'selected' : '' ?>
                                >
                                    Owner
                                </option>
                            </select>

                            <button type="submit" class="btn-accept">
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

<?php
$conn->close();
require __DIR__ . '/includes/admin_footer.php';
?>
