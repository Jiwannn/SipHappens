
<?php
$adminPage = basename($_SERVER['PHP_SELF']);

$pendingCount = 0;

if (isAdmin()) {
    $c = getConnection();

    $r = $c->query(
        "SELECT COUNT(*) AS n
         FROM orders
         WHERE status = 'pending'"
    );

    $pendingCount = (int)$r->fetch_assoc()['n'];

    $c->close();
}

$ownerAccount = isOwner();
?>

<aside class="admin-sidebar">
    <div class="admin-brand">
        <i class="fas fa-mug-hot"></i>
        <span>SipHappens <em>Admin</em></span>
    </div>

    <nav class="admin-nav">
        <a
            href="index.php"
            class="<?= $adminPage === 'index.php' ? 'active' : '' ?>"
        >
            <i class="fas fa-chart-line"></i> Dashboard
        </a>

        <a
            href="orders.php"
            class="<?= $adminPage === 'orders.php' ? 'active' : '' ?>"
        >
            <i class="fas fa-receipt"></i> Orders

            <?php if ($pendingCount > 0): ?>
                <span class="badge">
                    <?= $pendingCount ?>
                </span>
            <?php endif; ?>
        </a>

        <a
            href="products.php"
            class="<?= $adminPage === 'products.php' ? 'active' : '' ?>"
        >
            <i class="fas fa-mug-saucer"></i> Products
        </a>

        <a
            href="users.php"
            class="<?= $adminPage === 'users.php' ? 'active' : '' ?>"
        >
            <i class="fas fa-users"></i> Users
        </a>

        <?php if ($ownerAccount): ?>
            <a
                href="admin_codes.php"
                class="<?= $adminPage === 'admin_codes.php' ? 'active' : '' ?>"
            >
                <i class="fas fa-ticket"></i> Admin Invitations
            </a>
        <?php endif; ?>

        <a href="../index.php">
            <i class="fas fa-store"></i> View Store
        </a>

        <form
            method="POST"
            action="../auth/logout.php"
            style="margin:0;"
        >
            <?= csrfField() ?>

            <button type="submit" class="admin-logout">
                <i class="fas fa-sign-out-alt"></i> Logout
            </button>
        </form>
    </nav>
</aside>
