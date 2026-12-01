<?php
$pageTitle = 'Orders';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();
$actionMsg = '';
$actionErr = '';

/* ============ Handle status changes ============ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $actionErr = 'Invalid form submission. Please refresh and try again.';
    } else {
        $orderId   = filter_var($_POST['order_id'] ?? 0, FILTER_VALIDATE_INT);
        $newStatus = $_POST['status'] ?? '';
        $allowed   = ['processing', 'delivered', 'cancelled'];

        if (!$orderId || $orderId <= 0) {
            $actionErr = 'Invalid order.';
        } elseif (!in_array($newStatus, $allowed, true)) {
            $actionErr = 'Invalid status.';
        } else {
            $stmt = $conn->prepare("SELECT status FROM orders WHERE order_id = ?");
            $stmt->bind_param("i", $orderId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $current = $row['status'] ?? null;

            $validTransition =
                ($current === 'pending'    && in_array($newStatus, ['processing', 'cancelled'], true)) ||
                ($current === 'processing' && in_array($newStatus, ['delivered', 'cancelled'], true));

            if (!$validTransition) {
                $actionErr = "Cannot change a '{$current}' order to '{$newStatus}'.";
            } else {
                $conn->begin_transaction();
                try {
                    $stmt = $conn->prepare("UPDATE orders SET status = ? WHERE order_id = ?");
                    $stmt->bind_param("si", $newStatus, $orderId);
                    $stmt->execute();
                    $stmt->close();

                    if ($newStatus === 'cancelled') {
                        $items = $conn->prepare(
                            "SELECT product_id, quantity FROM order_items WHERE order_id = ?"
                        );
                        $items->bind_param("i", $orderId);
                        $items->execute();
                        $res = $items->get_result();

                        $restock = $conn->prepare(
                            "UPDATE products SET stock = stock + ? WHERE product_id = ?"
                        );

                        while ($it = $res->fetch_assoc()) {
                            $restock->bind_param("ii", $it['quantity'], $it['product_id']);
                            $restock->execute();
                        }

                        $restock->close();
                        $items->close();
                    }

                    $conn->commit();
                    $actionMsg = "Order marked as '{$newStatus}'.";
                } catch (Throwable $e) {
                    try { $conn->rollback(); } catch (Throwable $x) {}
                    $actionErr = 'Failed to update order. Please try again.';
                }
            }
        }
    }
}

/* ============ Filter & fetch ============ */
$filter = $_GET['status'] ?? 'all';
$allowedFilters = ['all', 'pending', 'processing', 'delivered', 'cancelled'];
if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'all';
}

$baseSelect = "
    SELECT o.*,
           CONCAT(u.first_name,' ',u.last_name) AS customer,
           u.email
    FROM orders o
    JOIN users u ON o.user_id = u.user_id
";

if ($filter === 'all') {
    $orders = $conn->query($baseSelect . " ORDER BY o.created_at DESC");
} else {
    $stmt = $conn->prepare($baseSelect . " WHERE o.status = ? ORDER BY o.created_at DESC");
    $stmt->bind_param("s", $filter);
    $stmt->execute();
    $orders = $stmt->get_result();
}
?>

<h1>Orders</h1>

<?php if ($actionMsg): ?>
    <div class="alert alert-success"><?= sanitize($actionMsg) ?></div>
<?php endif; ?>
<?php if ($actionErr): ?>
    <div class="alert alert-error"><?= sanitize($actionErr) ?></div>
<?php endif; ?>

<div class="category-filter" style="justify-content:flex-start; padding:0 0 20px;">
    <?php foreach ($allowedFilters as $f): ?>
        <a href="orders.php?status=<?= $f ?>" class="<?= $filter === $f ? 'active' : '' ?>">
            <?= ucfirst($f) ?>
        </a>
    <?php endforeach; ?>
</div>

<table class="admin-table">
    <thead>
        <tr>
            <th>Order #</th>
            <th>Customer</th>
            <th>Delivery Address</th>
            <th>Total</th>
            <th>Payment</th>
            <th>Status</th>
            <th>Date</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php if ($orders->num_rows === 0): ?>
        <tr><td colspan="8" style="text-align:center;">No orders found.</td></tr>
    <?php endif; ?>
    <?php while ($o = $orders->fetch_assoc()): ?>
        <tr>
            <td><?= sanitize($o['order_number']) ?></td>
            <td>
                <?= sanitize($o['customer']) ?><br>
                <small><?= sanitize($o['email']) ?></small><br>
                <small><?= sanitize($o['contact_phone'] ?? '') ?></small>
            </td>
            <td style="max-width:220px;"><?= sanitize($o['delivery_address']) ?></td>
            <td><?= formatPrice((float)$o['total_amount']) ?></td>
            <td><?= strtoupper(sanitize($o['payment_method'])) ?></td>
            <td><span class="status <?= sanitize($o['status']) ?>"><?= sanitize($o['status']) ?></span></td>
            <td><?= date('M d, Y g:ia', strtotime($o['created_at'])) ?></td>
            <td>
                <div class="action-btns">
                <?php if ($o['status'] === 'pending'): ?>
                    <form method="POST" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="order_id" value="<?= (int)$o['order_id'] ?>">
                        <input type="hidden" name="status" value="processing">
                        <button type="submit" class="btn-accept">Accept</button>
                    </form>
                    <form method="POST" style="display:inline;"
                          onsubmit="return confirm('Cancel this order? Items will be restocked.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="order_id" value="<?= (int)$o['order_id'] ?>">
                        <input type="hidden" name="status" value="cancelled">
                        <button type="submit" class="btn-cancel">Cancel</button>
                    </form>
                <?php elseif ($o['status'] === 'processing'): ?>
                    <form method="POST" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="order_id" value="<?= (int)$o['order_id'] ?>">
                        <input type="hidden" name="status" value="delivered">
                        <button type="submit" class="btn-accept">Deliver</button>
                    </form>
                    <form method="POST" style="display:inline;"
                          onsubmit="return confirm('Cancel this order? Items will be restocked.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="order_id" value="<?= (int)$o['order_id'] ?>">
                        <input type="hidden" name="status" value="cancelled">
                        <button type="submit" class="btn-cancel">Cancel</button>
                    </form>
                <?php else: ?>
                    <span style="color:var(--text-muted);font-size:0.8rem;">—</span>
                <?php endif; ?>
                </div>
            </td>
        </tr>
    <?php endwhile; ?>
    </tbody>
</table>

<?php
if (isset($stmt)) $stmt->close();
$conn->close();
require __DIR__ . '/includes/admin_footer.php';