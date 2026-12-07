<?php
require_once __DIR__ . '/../config/database.php';

/* ============ AUTHENTICATION ============ */

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        $loginUrl = is_file('auth/login.php')
            ? 'auth/login.php'
            : (is_file('../auth/login.php') ? '../auth/login.php' : 'auth/login.php');
        header('Location: ' . $loginUrl);
        exit();
    }
}

function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }

    $conn = getConnection();

    $stmt = $conn->prepare(
        "SELECT * FROM users WHERE user_id = ?"
    );

    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();

    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    $stmt->close();
    $conn->close();

    return $user;
}

/* ============ ROLE HELPERS ============ */

/**
 * Get the current user's role directly from the database.
 * Do not rely on a role stored in the session.
 */
function getCurrentUserRole() {
    if (!isLoggedIn()) {
        unset(
            $_SESSION['is_admin'],
            $_SESSION['is_owner']
        );

        return null;
    }

    $conn = getConnection();

    $stmt = $conn->prepare(
        "SELECT role FROM users WHERE user_id = ?"
    );

    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result->fetch_assoc();

    $stmt->close();
    $conn->close();

    if (!$row) {
        unset(
            $_SESSION['is_admin'],
            $_SESSION['is_owner']
        );

        return null;
    }

    $role = $row['role'];

    // Refresh role-related session flags.
    $_SESSION['is_admin'] = in_array(
        $role,
        ['admin', 'owner'],
        true
    );

    $_SESSION['is_owner'] = ($role === 'owner');

    return $role;
}

/**
 * Admin dashboard and operational permissions.
 * Both Admin and Owner can access these areas.
 */
function isAdmin() {
    $role = getCurrentUserRole();

    return in_array(
        $role,
        ['admin', 'owner'],
        true
    );
}

/**
 * Owner-only permission.
 */
function isOwner() {
    return getCurrentUserRole() === 'owner';
}

/**
 * Require Admin or Owner access.
 */
function requireAdmin() {
    requireLogin();

    if (!isAdmin()) {
        header('Location: ../index.php');
        exit();
    }
}

/**
 * Require Owner access only.
 */
function requireOwner() {
    requireLogin();

    if (!isOwner()) {
        header('Location: ../index.php');
        exit();
    }
}

/* ============ CSRF ============ */

function csrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' .
        htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrfToken($token = null) {
    if ($token === null) {
        $token = $_POST['csrf_token'] ?? '';
    }

    if (
        !is_string($token) ||
        empty($_SESSION['csrf_token'])
    ) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/* ============ GENERAL ============ */

function sanitize($data) {
    return htmlspecialchars(
        trim($data),
        ENT_QUOTES,
        'UTF-8'
    );
}

function formatPrice($price) {
    return '₱' . number_format($price, 2);
}

function generateOrderNumber() {
    return 'ORD-' . date('Ymd') . '-' .
        strtoupper(bin2hex(random_bytes(3)));
}

function getCartCount() {
    if (!isset($_SESSION['cart'])) {
        return 0;
    }

    return array_sum(
        array_column($_SESSION['cart'], 'quantity')
    );
}

function getUnreadMessagesCount($userId) {
    $conn = getConnection();

    $stmt = $conn->prepare(
        "SELECT COUNT(*) as count
         FROM messages
         WHERE receiver_id = ? AND is_read = 0"
    );

    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $count = $result->fetch_assoc()['count'];
    $stmt->close();
    $conn->close();
    return $count;
}

function getStarRating($rating) {
    $html = '<div class="star-rating">';
    for ($i = 1; $i <= 5; $i++) {
        if ($i <= round($rating)) {
            $html .= '<i class="fas fa-star filled"></i>';
        } else {
            $html .= '<i class="far fa-star"></i>';
        }
    }
    $html .= '</div>';
    return $html;
}

function getProductImage($imageName, $baseUrl = '') {
    $safeName = basename((string)$imageName);
    if ($safeName !== '' && is_file(__DIR__ . '/../assets/' . $safeName)) {
        return $baseUrl . 'assets/' . $safeName;
    }
    if (is_file(__DIR__ . '/../assets/default-coffee.jpg')) {
        return $baseUrl . 'assets/default-coffee.jpg';
    }
    return $baseUrl . 'assets/espresso.jpg';
}

function getUserAvatar($imageName, $baseUrl = '') {
    $safeName = basename((string)$imageName);
    if ($safeName !== '' && is_file(__DIR__ . '/../assets/' . $safeName)) {
        return $baseUrl . 'assets/' . $safeName;
    }
    return $baseUrl . 'assets/default.png';
}

function detectImageMimeType($filePath) {
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($filePath);
        if (is_string($mime) && $mime !== '') {
            return $mime;
        }
    }
    $info = @getimagesize($filePath);
    return is_array($info) && !empty($info['mime']) ? $info['mime'] : '';
}

/**
 * Atomically cancel an order and restock its items using row-level locking.
 * Guarantees stock cannot be restored more than once.
 */
function cancelOrderAndRestock(mysqli $conn, int $orderId, ?int $customerUserId = null, array $allowedStatuses = ['pending']): array {
    $inTransaction = false;

    try {
        $conn->begin_transaction();
        $inTransaction = true;

        if ($customerUserId !== null) {
            $stmt = $conn->prepare(
                "SELECT status FROM orders WHERE order_id = ? AND user_id = ? FOR UPDATE"
            );
            $stmt->bind_param("ii", $orderId, $customerUserId);
        } else {
            $stmt = $conn->prepare(
                "SELECT status FROM orders WHERE order_id = ? FOR UPDATE"
            );
            $stmt->bind_param("i", $orderId);
        }

        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            $conn->rollback();
            $inTransaction = false;
            return ['success' => false, 'message' => 'Order not found.'];
        }

        $currentStatus = $row['status'];

        if (!in_array($currentStatus, $allowedStatuses, true)) {
            $conn->rollback();
            $inTransaction = false;
            return [
                'success' => false,
                'message' => "Cannot cancel an order with status '{$currentStatus}'."
            ];
        }

        if ($customerUserId !== null) {
            // Customer cancelled their own order; no unread customer alert needed.
            $stmt = $conn->prepare(
                "UPDATE orders
                 SET status = 'cancelled', customer_viewed = 1
                 WHERE order_id = ? AND user_id = ? AND status = ?"
            );
            $stmt->bind_param("iis", $orderId, $customerUserId, $currentStatus);
        } else {
            // Admin/Owner cancelled the order; notify the customer.
            $stmt = $conn->prepare(
                "UPDATE orders
                 SET status = 'cancelled', customer_viewed = 0
                 WHERE order_id = ? AND status = ?"
            );
            $stmt->bind_param("is", $orderId, $currentStatus);
        }

        $stmt->execute();
        $updatedRows = $stmt->affected_rows;
        $stmt->close();

        if ($updatedRows !== 1) {
            $conn->rollback();
            $inTransaction = false;
            return ['success' => false, 'message' => 'Order status changed before cancellation could complete.'];
        }

        $itemsStmt = $conn->prepare(
            "SELECT product_id, quantity FROM order_items WHERE order_id = ?"
        );
        $itemsStmt->bind_param("i", $orderId);
        $itemsStmt->execute();
        $itemsRes = $itemsStmt->get_result();

        $restockStmt = $conn->prepare(
            "UPDATE products SET stock = stock + ? WHERE product_id = ?"
        );

        while ($item = $itemsRes->fetch_assoc()) {
            $qty = (int)$item['quantity'];
            $prodId = (int)$item['product_id'];
            $restockStmt->bind_param("ii", $qty, $prodId);
            $restockStmt->execute();
        }

        $restockStmt->close();
        $itemsStmt->close();

        $conn->commit();
        $inTransaction = false;

        return ['success' => true, 'message' => "Order marked as 'cancelled' and stock restored."];
    } catch (Throwable $e) {
        if ($inTransaction) {
            try { $conn->rollback(); } catch (Throwable $x) {}
        }
        logError('Order cancellation failed', $e->getMessage());
        return ['success' => false, 'message' => 'Failed to cancel order. Please try again.'];
    }
}

/**
 * Fetch order updates that the customer hasn't seen yet.
 */
function getRecentOrderUpdates($userId) {
    $conn = getConnection();
    $updates = [];

    $stmt = $conn->prepare("
        SELECT order_id, order_number, status, created_at
        FROM orders
        WHERE user_id = ?
        AND status IN ('processing', 'delivered', 'cancelled')
        AND customer_viewed = 0
        ORDER BY order_id DESC
        LIMIT 10
    ");

    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $updates[] = $row;
    }

    $stmt->close();
    $conn->close();

    return $updates;
}

/**
 * Mark unseen order notification(s) as viewed.
 */
function markOrderNotificationsAsRead($userId, $orderId = null) {
    $conn = getConnection();

    if ($orderId !== null && (int)$orderId > 0) {
        $oid = (int)$orderId;
        $stmt = $conn->prepare("
            UPDATE orders
            SET customer_viewed = 1
            WHERE order_id = ? AND user_id = ? AND customer_viewed = 0
        ");
        $stmt->bind_param("ii", $oid, $userId);
    } else {
        $stmt = $conn->prepare("
            UPDATE orders
            SET customer_viewed = 1
            WHERE user_id = ? AND customer_viewed = 0
        ");
        $stmt->bind_param("i", $userId);
    }

    $stmt->execute();

    $stmt->close();
    $conn->close();
}

/**
 * Write technical error to logs/error.log
 */
function logError($message, $context = '') {
    $logFile = __DIR__ . '/../logs/error.log';
    $dir = dirname($logFile);

    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    $timestamp = date('Y-m-d H:i:s');
    $entry = "[{$timestamp}] {$message}";

    if ($context !== '') {
        $entry .= " | Context: {$context}";
    }

    $entry .= PHP_EOL;

    @error_log($entry, 3, $logFile);
}
?>
