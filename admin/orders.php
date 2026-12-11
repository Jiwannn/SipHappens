<?php
$pageTitle = 'Orders';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();
$actionMsg = $_SESSION['orders_action_msg'] ?? '';
$actionErr = $_SESSION['orders_action_err'] ?? '';
unset($_SESSION['orders_action_msg'], $_SESSION['orders_action_err']);

// Mark Admin/Owner order notification(s) read when arriving from header notification bell
if (isset($_GET['read_notif'])) {
    if ($_GET['read_notif'] === 'all') {
        markAllUserNotificationsAsRead((int)$_SESSION['user_id']);
        if ($actionMsg === '') {
            $actionMsg = 'All notifications marked as read.';
        }
    } else {
        $notifId = filter_var($_GET['read_notif'], FILTER_VALIDATE_INT);
        if ($notifId && $notifId > 0) {
            markAdminOrderNotificationsAsRead((int)$_SESSION['user_id'], (int)$notifId);
        }
    }
}

$highlightOrderId = filter_var($_GET['highlight'] ?? 0, FILTER_VALIDATE_INT);

$filter = $_GET['status'] ?? 'all';
$allowedFilters = ['all', 'pending', 'processing', 'delivered', 'cancelled'];
if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'all';
}
$redirectSuffix = $filter !== 'all' ? '?status=' . urlencode($filter) : '';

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
        } elseif ($newStatus === 'cancelled') {
            $cancelRes = cancelOrderAndRestock($conn, (int)$orderId, null, ['pending', 'processing']);
            if ($cancelRes['success']) {
                $actionMsg = $cancelRes['message'];
            } else {
                $actionErr = $cancelRes['message'];
            }
        } else {
            $inTransaction = false;
            try {
                $conn->begin_transaction();
                $inTransaction = true;

                $stmt = $conn->prepare("SELECT status FROM orders WHERE order_id = ? FOR UPDATE");
                $stmt->bind_param("i", $orderId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                $current = $row['status'] ?? null;

                $validTransition =
                    ($current === 'pending'    && $newStatus === 'processing') ||
                    ($current === 'processing' && $newStatus === 'delivered');

                if (!$validTransition) {
                    $conn->rollback();
                    $inTransaction = false;
                    $actionErr = $current !== null
                        ? "Cannot change a '{$current}' order to '{$newStatus}'."
                        : 'Order not found.';
                } else {
                    $stmt = $conn->prepare("UPDATE orders SET status = ?, customer_viewed = 0 WHERE order_id = ? AND status = ?");
                    $stmt->bind_param("sis", $newStatus, $orderId, $current);
                    $stmt->execute();
                    $affected = $stmt->affected_rows;
                    $stmt->close();

                    if ($affected !== 1) {
                        $conn->rollback();
                        $inTransaction = false;
                        $actionErr = 'Order status changed concurrently. Please refresh and try again.';
                    } else {
                        $conn->commit();
                        $inTransaction = false;
                        $actionMsg = "Order marked as '{$newStatus}'.";
                    }
                }
            } catch (Throwable $e) {
                if ($inTransaction) {
                    try { $conn->rollback(); } catch (Throwable $x) {}
                }
                logError('Admin order update failed', $e->getMessage());
                $actionErr = 'Failed to update order. Please try again.';
            }
        }
    }

    $_SESSION['orders_action_msg'] = $actionMsg;
    $_SESSION['orders_action_err'] = $actionErr;
    $conn->close();
    header('Location: orders.php' . $redirectSuffix);
    exit();
}

/* ============ Filter & fetch ============ */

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
        <tr id="order-<?= (int)$o['order_id'] ?>" class="<?= ($highlightOrderId && $highlightOrderId === (int)$o['order_id']) ? 'order-row-highlight' : '' ?>">
            <td>
                <?= sanitize($o['order_number']) ?>
                <?php if (!empty($o['order_code'])): ?>
                    <br><span class="admin-ref-badge"><?= sanitize($o['order_code']) ?></span>
                <?php endif; ?>
            </td>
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
                <a href="../receipt.php?id=<?= (int)$o['order_id'] ?>&from=admin" class="btn-receipt-sm" title="View / Print Receipt">
                    <i class="fas fa-receipt"></i> Receipt
                </a>
                <?php if ($o['status'] === 'pending'): ?>
                    <form method="POST" action="orders.php<?= sanitize($redirectSuffix) ?>" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="order_id" value="<?= (int)$o['order_id'] ?>">
                        <input type="hidden" name="status" value="processing">
                        <button type="submit" class="btn-accept">Accept</button>
                    </form>
                    <form method="POST" action="orders.php<?= sanitize($redirectSuffix) ?>" style="display:inline;"
                          onsubmit="return confirm('Cancel this order? Items will be restocked.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="order_id" value="<?= (int)$o['order_id'] ?>">
                        <input type="hidden" name="status" value="cancelled">
                        <button type="submit" class="btn-cancel">Cancel</button>
                    </form>
                <?php elseif ($o['status'] === 'processing'): ?>
                    <form method="POST" action="orders.php<?= sanitize($redirectSuffix) ?>" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="order_id" value="<?= (int)$o['order_id'] ?>">
                        <input type="hidden" name="status" value="delivered">
                        <button type="submit" class="btn-accept">Deliver</button>
                    </form>
                    <form method="POST" action="orders.php<?= sanitize($redirectSuffix) ?>" style="display:inline;"
                          onsubmit="return confirm('Cancel this order? Items will be restocked.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="order_id" value="<?= (int)$o['order_id'] ?>">
                        <input type="hidden" name="status" value="cancelled">
                        <button type="submit" class="btn-cancel">Cancel</button>
                    </form>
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