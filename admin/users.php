<?php
$pageTitle = 'Users';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();
$actionMsg = '';
$actionErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $actionErr = 'Invalid form submission.';
    } else {
        $userId = filter_var($_POST['user_id'] ?? 0, FILTER_VALIDATE_INT);
        $newRole = $_POST['role'] ?? '';

        if (!$userId || !in_array($newRole, ['customer', 'admin'], true)) {
            $actionErr = 'Invalid request.';
        } elseif ($userId === (int)$_SESSION['user_id']) {
            $actionErr = 'You cannot change your own role.';
        } else {
            $stmt = $conn->prepare("UPDATE users SET role = ? WHERE user_id = ?");
            $stmt->bind_param("si", $newRole, $userId);
            $stmt->execute();
            $stmt->close();
            $actionMsg = "User role updated to {$newRole}.";
        }
    }
}

$users = $conn->query("
    SELECT user_id, first_name, last_name, email, role, created_at
    FROM users
    ORDER BY created_at DESC
");
?>

<h1>Users</h1>

<?php if ($actionMsg): ?>
    <div class="alert alert-success"><?= sanitize($actionMsg) ?></div>
<?php endif; ?>
<?php if ($actionErr): ?>
    <div class="alert alert-error"><?= sanitize($actionErr) ?></div>
<?php endif; ?>

<table class="admin-table">
    <thead>
        <tr>
            <th>Name</th>
            <th>Email</th>
            <th>Role</th>
            <th>Joined</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php while ($u = $users->fetch_assoc()): ?>
        <tr>
            <td><?= sanitize($u['first_name'] . ' ' . $u['last_name']) ?></td>
            <td><?= sanitize($u['email']) ?></td>
            <td>
                <span class="status <?= $u['role'] === 'admin' ? 'processing' : 'pending' ?>">
                    <?= sanitize($u['role']) ?>
                </span>
            </td>
            <td><?= date('M d, Y', strtotime($u['created_at'])) ?></td>
            <td>
                <?php if ((int)$u['user_id'] !== (int)$_SESSION['user_id']): ?>
                    <form method="POST" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                        <?php if ($u['role'] === 'admin'): ?>
                            <input type="hidden" name="role" value="customer">
                            <button type="submit" class="btn-cancel">Demote</button>
                        <?php else: ?>
                            <input type="hidden" name="role" value="admin">
                            <button type="submit" class="btn-accept">Make Admin</button>
                        <?php endif; ?>
                    </form>
                <?php else: ?>
                    <span style="color:var(--text-muted);font-size:0.8rem;">You</span>
                <?php endif; ?>
            </td>
        </tr>
    <?php endwhile; ?>
    </tbody>
</table>

<?php
$conn->close();
require __DIR__ . '/includes/admin_footer.php';