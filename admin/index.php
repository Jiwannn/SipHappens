<?php
$pageTitle = 'Dashboard';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();

$totalOrders   = (int)$conn->query("SELECT COUNT(*) n FROM orders")->fetch_assoc()['n'];
$pendingOrders = (int)$conn->query("SELECT COUNT(*) n FROM orders WHERE status='pending'")->fetch_assoc()['n'];
$totalRevenue  = (float)$conn->query("SELECT COALESCE(SUM(total_amount),0) n FROM orders WHERE status='delivered'")->fetch_assoc()['n'];
$totalUsers    = (int)$conn->query("SELECT COUNT(*) n FROM users WHERE role='customer'")->fetch_assoc()['n'];

$recent = $conn->query("
    SELECT o.order_number, o.total_amount, o.status, o.created_at,
           CONCAT(u.first_name,' ',u.last_name) AS customer
    FROM orders o JOIN users u ON o.user_id = u.user_id
    ORDER BY o.created_at DESC LIMIT 8
");
?>

<h1>Dashboard</h1>

<div class="stat-grid">
    <div class="stat-card">
        <h3>Total Orders</h3>
        <div class="stat-value"><?= $totalOrders ?></div>
    </div>
    <div class="stat-card gold">
        <h3>Pending</h3>
        <div class="stat-value"><?= $pendingOrders ?></div>
    </div>
    <div class="stat-card green">
        <h3>Revenue (Delivered)</h3>
        <div class="stat-value"><?= formatPrice($totalRevenue) ?></div>
    </div>
    <div class="stat-card">
        <h3>Customers</h3>
        <div class="stat-value"><?= $totalUsers ?></div>
    </div>
</div>

<h2 style="color:var(--text-main); font-size:1.2rem; margin-bottom:15px;">Recent Orders</h2>
<table class="admin-table">
    <thead>
        <tr>
            <th>Order #</th>
            <th>Customer</th>
            <th>Total</th>
            <th>Status</th>
            <th>Date</th>
        </tr>
    </thead>
    <tbody>
    <?php if ($recent->num_rows === 0): ?>
        <tr><td colspan="5" style="text-align:center;">No orders yet.</td></tr>
    <?php endif; ?>
    <?php while ($o = $recent->fetch_assoc()): ?>
        <tr>
            <td><?= sanitize($o['order_number']) ?></td>
            <td><?= sanitize($o['customer']) ?></td>
            <td><?= formatPrice((float)$o['total_amount']) ?></td>
            <td><span class="status <?= sanitize($o['status']) ?>"><?= sanitize($o['status']) ?></span></td>
            <td><?= date('M d, Y g:ia', strtotime($o['created_at'])) ?></td>
        </tr>
    <?php endwhile; ?>
    </tbody>
</table>

<?php
$conn->close();
require __DIR__ . '/includes/admin_footer.php';