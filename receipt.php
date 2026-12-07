<?php
require_once 'includes/functions.php';
requireLogin();

$orderId = filter_var($_GET['id'] ?? $_GET['order_id'] ?? 0, FILTER_VALIDATE_INT);

if (!$orderId || $orderId <= 0) {
    header('Location: profile.php#order-history');
    exit();
}

$conn = getConnection();

$stmt = $conn->prepare("
    SELECT o.*, u.first_name, u.last_name, u.email
    FROM orders o
    JOIN users u ON o.user_id = u.user_id
    WHERE o.order_id = ?
");
$stmt->bind_param("i", $orderId);
$stmt->execute();
$order = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$order) {
    $conn->close();
    header('Location: profile.php#order-history');
    exit();
}

$isOrderOwner = ((int)$order['user_id'] === (int)$_SESSION['user_id']);
$isAdminViewer = isAdmin();

if (!$isOrderOwner && !$isAdminViewer) {
    $conn->close();
    header('Location: index.php');
    exit();
}

$itemStmt = $conn->prepare("
    SELECT oi.*, COALESCE(p.product_name, 'Coffee Item') AS product_name
    FROM order_items oi
    LEFT JOIN products p ON oi.product_id = p.product_id
    WHERE oi.order_id = ?
    ORDER BY oi.item_id ASC
");
$itemStmt->bind_param("i", $orderId);
$itemStmt->execute();
$itemsResult = $itemStmt->get_result();

$items = [];
$subtotal = 0.0;
while ($row = $itemsResult->fetch_assoc()) {
    $items[] = $row;
    $subtotal += (float)$row['subtotal'];
}
$itemStmt->close();
$conn->close();

$totalAmount = (float)$order['total_amount'];
$taxAmount = max(0.0, $totalAmount - $subtotal);
$paymentLabel = $order['payment_method'] === 'gcash' ? 'GCash' : 'Cash on Delivery';

$pageTitle = 'Receipt ' . $order['order_number'];
$baseUrl = '';
include 'includes/header.php';
?>

<div class="receipt-page-wrapper">
    <div class="receipt-actions no-print">
        <?php if ($isAdminViewer && isset($_GET['from']) && $_GET['from'] === 'admin'): ?>
            <a href="admin/orders.php" class="receipt-nav-btn receipt-btn-outline">
                <i class="fas fa-arrow-left"></i> Back to Admin Orders
            </a>
        <?php else: ?>
            <a href="profile.php#order-history" class="receipt-nav-btn receipt-btn-outline">
                <i class="fas fa-arrow-left"></i> Back to Order History
            </a>
        <?php endif; ?>

        <button type="button" class="receipt-nav-btn receipt-btn-primary" onclick="window.print()">
            <i class="fas fa-print"></i> Print Receipt
        </button>
    </div>

    <div class="gcash-receipt-card" id="printableReceipt">
        <div class="gcash-receipt-accent"></div>

        <!-- Top Centered GCash-Style Summary -->
        <div class="gcash-receipt-hero">
            <p class="gcash-receipt-kicker">
                <?= $order['payment_method'] === 'gcash' ? 'Payment Received for' : 'Order Receipt for' ?>
            </p>

            <div class="gcash-brand-circle">
                <i class="fas fa-mug-hot"></i>
            </div>

            <h1 class="gcash-merchant-name">SipHappens Coffee</h1>
            <p class="gcash-merchant-sub">123 Coffee Street, Davao City, Mindanao</p>

            <p class="gcash-amount-label">the total amount of</p>
            <div class="gcash-amount-value"><?= formatPrice($totalAmount) ?></div>

            <p class="gcash-payment-via">
                via <strong><?= sanitize($paymentLabel) ?></strong>
            </p>

            <div class="gcash-status-wrap">
                <span class="status <?= sanitize($order['status']) ?>">
                    <?= sanitize(ucfirst($order['status'])) ?>
                </span>
            </div>
        </div>

        <hr class="gcash-divider">

        <!-- Reference & Date Block -->
        <div class="gcash-ref-block">
            <p class="gcash-ref-number">
                Order / Ref. No. <strong><?= sanitize($order['order_number']) ?></strong>
            </p>
            <p class="gcash-ref-date">
                <?= date('d F Y h:i:s A', strtotime($order['created_at'])) ?>
            </p>
        </div>

        <hr class="gcash-divider">

        <!-- Customer & Delivery Details -->
        <div class="gcash-section">
            <h2 class="gcash-section-title">Details</h2>

            <div class="gcash-kv-row">
                <span class="gcash-kv-label">Customer</span>
                <span class="gcash-kv-value"><?= sanitize($order['first_name'] . ' ' . $order['last_name']) ?></span>
            </div>
            <div class="gcash-kv-row">
                <span class="gcash-kv-label">Email</span>
                <span class="gcash-kv-value"><?= sanitize($order['email']) ?></span>
            </div>
            <?php if (!empty($order['contact_phone'])): ?>
                <div class="gcash-kv-row">
                    <span class="gcash-kv-label">Contact Phone</span>
                    <span class="gcash-kv-value"><?= sanitize($order['contact_phone']) ?></span>
                </div>
            <?php endif; ?>
            <div class="gcash-kv-row">
                <span class="gcash-kv-label">Payment Method</span>
                <span class="gcash-kv-value"><?= sanitize($paymentLabel) ?></span>
            </div>
            <div class="gcash-kv-row">
                <span class="gcash-kv-label">Delivery Address</span>
                <span class="gcash-kv-value"><?= sanitize($order['delivery_address']) ?></span>
            </div>
            <?php if (!empty($order['delivery_notes'])): ?>
                <div class="gcash-kv-row">
                    <span class="gcash-kv-label">Notes</span>
                    <span class="gcash-kv-value"><?= sanitize($order['delivery_notes']) ?></span>
                </div>
            <?php endif; ?>
        </div>

        <hr class="gcash-divider">

        <!-- Purchased Products Breakdown -->
        <div class="gcash-section">
            <h2 class="gcash-section-title">Purchased Items</h2>

            <?php if (empty($items)): ?>
                <p style="text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                    No line items found for this order.
                </p>
            <?php else: ?>
                <div class="gcash-items-list">
                    <?php foreach ($items as $item): ?>
                        <?php
                        $basePrice = (float)$item['unit_price'];
                        $toppingsPrice = (float)($item['toppings_price'] ?? 0);
                        $unitTotal = $basePrice + $toppingsPrice;
                        $hasToppings = !empty($item['toppings_text']) && $item['toppings_text'] !== 'None';
                        ?>
                        <div class="gcash-item-row">
                            <div class="gcash-item-info">
                                <div class="gcash-item-name">
                                    <?= sanitize($item['product_name']) ?>
                                </div>
                                <div class="gcash-item-meta">
                                    <?= (int)$item['quantity'] ?> &times; <?= formatPrice($unitTotal) ?>
                                    <?php if ($toppingsPrice > 0): ?>
                                        <span>(Base <?= formatPrice($basePrice) ?> + Toppings <?= formatPrice($toppingsPrice) ?>)</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($hasToppings): ?>
                                    <div class="gcash-item-toppings">
                                        + <?= sanitize($item['toppings_text']) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="gcash-item-subtotal">
                                <?= formatPrice((float)$item['subtotal']) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <hr class="gcash-divider">

        <!-- Totals Summary -->
        <div class="gcash-section">
            <div class="gcash-kv-row">
                <span class="gcash-kv-label">Subtotal</span>
                <span class="gcash-kv-value"><?= formatPrice($subtotal) ?></span>
            </div>
            <div class="gcash-kv-row">
                <span class="gcash-kv-label">Tax (12% VAT)</span>
                <span class="gcash-kv-value"><?= formatPrice($taxAmount) ?></span>
            </div>
            <div class="gcash-kv-row gcash-kv-total">
                <span class="gcash-kv-label"><?= $order['payment_method'] === 'gcash' ? 'Total Amount Paid' : 'Total Amount' ?></span>
                <span class="gcash-kv-value"><?= formatPrice($totalAmount) ?></span>
            </div>
        </div>

        <div class="gcash-receipt-footer">
            <p>Thank you for choosing SipHappens Coffee!</p>
            <small>This serves as your official electronic order receipt.</small>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
