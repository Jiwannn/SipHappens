<?php
require_once __DIR__ . '/../config/database.php';

/* ============ CSRF COOKIE & SESSION LIFECYCLE ============ */

function getCsrfCookieName(): string {
    return 'siphappens_csrf';
}

function isValidHexToken(?string $token): bool {
    return is_string($token) && strlen($token) === 64 && ctype_xdigit($token);
}

/**
 * Ensure the HttpOnly/Secure/SameSite=Lax CSRF cookie exists for pre-auth and active sessions.
 */
function ensureAnonymousCsrfCookie(bool $rotate = false): string {
    $cookieName = getCsrfCookieName();
    $existing = $_COOKIE[$cookieName] ?? '';

    if (!$rotate && isValidHexToken($existing)) {
        $GLOBALS['_siphappens_csrf_cookie'] = $existing;
        return $existing;
    }

    if (!$rotate && !empty($GLOBALS['_siphappens_csrf_cookie']) && isValidHexToken($GLOBALS['_siphappens_csrf_cookie'])) {
        return $GLOBALS['_siphappens_csrf_cookie'];
    }

    $token = bin2hex(random_bytes(32));
    $GLOBALS['_siphappens_csrf_cookie'] = $token;
    $_COOKIE[$cookieName] = $token;

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie($cookieName, $token, [
            'expires' => 0,
            'path' => '/',
            'secure' => isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }

    return $token;
}

/**
 * Destroy empty/expired PHP session cookies on unauthenticated requests so no ghost PHPSESSID lingers.
 */
function cleanupIdleAnonymousSession(): void {
    if (
        PHP_SAPI !== 'cli' &&
        session_status() === PHP_SESSION_ACTIVE &&
        empty($_SESSION['user_id']) &&
        empty($_SESSION['auth_suspended_msg'])
    ) {
        destroyAuthenticatedSession();
    }
}

/**
 * Establish a fresh authenticated PHP session with rotated ID, session CSRF token, and persisted cart.
 */
function startAuthenticatedSession(array $user, bool $loadCart = true): void {
    if (session_status() === PHP_SESSION_NONE) {
        configureSessionCookieParams();
        session_start();
    }

    session_regenerate_id(true);
    $_SESSION = [];

    $role = $user['role'] ?? 'customer';
    $isVerified = ((int)($user['email_verified'] ?? 1) === 1 || $role === 'owner');

    $_SESSION['user_id'] = (int)$user['user_id'];
    $_SESSION['user_name'] = (string)$user['first_name'];
    $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);
    $_SESSION['is_admin'] = $isVerified && in_array($role, ['admin', 'owner'], true);
    $_SESSION['is_owner'] = $isVerified && ($role === 'owner');
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    if ($loadCart && $isVerified) {
        loadUserCartIntoSession((int)$user['user_id']);
    }
}

if (PHP_SAPI !== 'cli') {
    cleanupIdleAnonymousSession();
    ensureAnonymousCsrfCookie();
}

/* ============ AUTHENTICATION & ACCOUNT STATUS ============ */

function getAppRelativeUrl(string $pathFromRoot): string {
    $prefix = '';
    if (!is_file('auth/login.php') && is_file('../auth/login.php')) {
        $prefix = '../';
    }
    return $prefix . ltrim($pathFromRoot, '/');
}

function isAjaxRequest(): bool {
    if (isset($_POST['is_ajax'])) {
        return true;
    }
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        return true;
    }
    $script = basename($_SERVER['PHP_SELF'] ?? '');
    if (in_array($script, ['cart-ajax.php', 'session_status.php'], true)) {
        return true;
    }
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    return strpos($accept, 'application/json') !== false && strpos($accept, 'text/html') === false;
}

function destroyAuthenticatedSession(): void {
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?: '/',
            'domain' => $params['domain'] ?? '',
            'secure' => (bool)$params['secure'],
            'httponly' => (bool)$params['httponly'],
            'samesite' => !empty($params['samesite']) ? $params['samesite'] : 'Lax'
        ]);
    }
    unset($_COOKIE[session_name()]);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function formatSuspensionMessage(?string $banReason = ''): string {
    $reason = trim((string)$banReason);
    $msg = 'Your account has been suspended.';
    if ($reason !== '') {
        $msg .= ' Reason: ' . $reason . '.';
    }
    $msg .= ' Please contact the site owner if you believe this is a mistake.';
    return $msg;
}

function startFreshSessionWithSuspensionMessage(string $message, bool $isBanned = false, string $bannedEmail = ''): void {
    destroyAuthenticatedSession();

    if (session_status() === PHP_SESSION_NONE) {
        configureSessionCookieParams();
        session_start();
        session_regenerate_id(true);
    }

    $_SESSION['auth_suspended_msg'] = $message;
    $_SESSION['auth_suspended_flag'] = $isBanned ? 1 : 0;
    if ($bannedEmail !== '') {
        $_SESSION['auth_suspended_email'] = $bannedEmail;
    }
}

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function getAuthenticatedAccountState(): ?array {
    if (!isLoggedIn()) {
        return null;
    }

    $conn = getConnection();
    $stmt = $conn->prepare(
        "SELECT user_id, first_name, last_name, email, pending_email, role, is_banned, ban_reason, session_version, email_verified
         FROM users
         WHERE user_id = ?"
    );
    $uid = (int)$_SESSION['user_id'];
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $conn->close();

    return $user ?: null;
}

function requireLogin(bool $allowUnverified = false) {
    if (!isLoggedIn()) {
        $loginUrl = getAppRelativeUrl('auth/login.php');
        if (isAjaxRequest()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'status' => 'logged_out',
                'logged_in' => false,
                'message' => 'Please sign in to continue.',
                'redirect' => $loginUrl
            ]);
            exit();
        }
        header('Location: ' . $loginUrl);
        exit();
    }

    $account = getAuthenticatedAccountState();
    $sessionVersionMismatch = $account && isset($_SESSION['session_version'])
        && (int)$account['session_version'] !== (int)$_SESSION['session_version'];

    if (!$account || (int)$account['is_banned'] === 1 || $sessionVersionMismatch) {
        $isBanned = $account && (int)$account['is_banned'] === 1;
        $msg = $isBanned
            ? formatSuspensionMessage($account['ban_reason'] ?? '')
            : 'Your session is no longer valid. Please sign in again.';

        startFreshSessionWithSuspensionMessage($msg, $isBanned, $isBanned ? ($account['email'] ?? '') : '');

        $redirectUrl = getAppRelativeUrl($isBanned ? 'auth/login.php?suspended=1' : 'auth/login.php');
        if (isAjaxRequest()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'status' => $isBanned ? 'banned' : 'logged_out',
                'logged_in' => false,
                'message' => $msg,
                'redirect' => $redirectUrl
            ]);
            exit();
        }

        header('Location: ' . $redirectUrl);
        exit();
    }

    $isAccountVerified = ((int)$account['email_verified'] === 1 || $account['role'] === 'owner');

    // Keep session metadata synchronized; never grant Admin/Owner session flags while unverified
    $_SESSION['user_name'] = $account['first_name'];
    $_SESSION['session_version'] = (int)$account['session_version'];
    $_SESSION['is_admin'] = $isAccountVerified && in_array($account['role'], ['admin', 'owner'], true);
    $_SESSION['is_owner'] = $isAccountVerified && ($account['role'] === 'owner');

    if (!$allowUnverified && !$isAccountVerified) {
        $verifyUrl = getAppRelativeUrl('auth/verify_pending.php');
        if (isAjaxRequest()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'status' => 'unverified',
                'logged_in' => true,
                'message' => 'Please verify your email address before continuing.',
                'redirect' => $verifyUrl
            ]);
            exit();
        }

        header('Location: ' . $verifyUrl);
        exit();
    }
}

function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }

    $conn = getConnection();

    $stmt = $conn->prepare(
        "SELECT * FROM users WHERE user_id = ? AND is_banned = 0"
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
        "SELECT role, is_banned, email_verified, session_version FROM users WHERE user_id = ?"
    );

    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result->fetch_assoc();

    $stmt->close();
    $conn->close();

    if (
        !$row ||
        (int)$row['is_banned'] === 1 ||
        ((int)$row['email_verified'] === 0 && $row['role'] !== 'owner') ||
        (isset($_SESSION['session_version']) && (int)$row['session_version'] !== (int)$_SESSION['session_version'])
    ) {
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
    if (isLoggedIn() && session_status() === PHP_SESSION_ACTIVE) {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    return ensureAnonymousCsrfCookie();
}

function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' .
        htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrfToken($token = null) {
    if ($token === null) {
        $token = $_POST['csrf_token'] ?? '';
    }

    if (!isValidHexToken($token)) {
        return false;
    }

    if (isLoggedIn() && session_status() === PHP_SESSION_ACTIVE) {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }

    $cookieToken = $_COOKIE[getCsrfCookieName()] ?? '';
    if (!isValidHexToken($cookieToken)) {
        return false;
    }
    return hash_equals($cookieToken, $token);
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

function invalidateUserCartCache(): void {
    unset($GLOBALS['_siphappens_cart_cache']);
}

/**
 * Load the authenticated user's persisted cart from MySQL and synchronize $_SESSION['cart'].
 */
function loadUserCartIntoSession(int $userId, ?mysqli $existingConn = null): array {
    $cart = [];
    $conn = $existingConn ?: getConnection();

    try {
        $stmt = $conn->prepare("
            SELECT ci.cart_key, ci.product_id, ci.toppings_text, ci.toppings_price, ci.quantity,
                   p.product_name, p.price
            FROM cart_items ci
            JOIN products p ON ci.product_id = p.product_id
            WHERE ci.user_id = ? AND p.is_active = 1
            ORDER BY ci.cart_item_id ASC
        ");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $key = (string)$row['cart_key'];
            $basePrice = (float)$row['price'];
            $toppingsPrice = (float)$row['toppings_price'];
            $cart[$key] = [
                'id' => (int)$row['product_id'],
                'name' => (string)$row['product_name'],
                'price' => $basePrice,
                'toppings_text' => (string)$row['toppings_text'],
                'toppings_price' => $toppingsPrice,
                'total_item_price' => $basePrice + $toppingsPrice,
                'quantity' => max(1, min(99, (int)$row['quantity']))
            ];
        }
        $stmt->close();

        $_SESSION['cart'] = $cart;
        $GLOBALS['_siphappens_cart_cache'] = ['user_id' => $userId, 'cart' => $cart];
    } catch (Throwable $e) {
        logError('Failed to load persistent cart', $e->getMessage());
        $cart = (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) ? $_SESSION['cart'] : [];
    }

    if (!$existingConn) {
        $conn->close();
    }

    return $cart;
}

function getUserCart(?mysqli $existingConn = null): array {
    if (!isLoggedIn()) {
        return [];
    }

    $userId = (int)$_SESSION['user_id'];
    if (
        isset($GLOBALS['_siphappens_cart_cache']['user_id']) &&
        (int)$GLOBALS['_siphappens_cart_cache']['user_id'] === $userId
    ) {
        return $GLOBALS['_siphappens_cart_cache']['cart'];
    }

    return loadUserCartIntoSession($userId, $existingConn);
}

function upsertUserCartItem(
    mysqli $conn,
    int $userId,
    string $cartKey,
    int $productId,
    string $toppingsText,
    float $toppingsPrice,
    int $quantity
): void {
    $qty = max(1, min(99, $quantity));
    $chk = $conn->prepare("SELECT cart_item_id FROM cart_items WHERE user_id = ? AND cart_key = ? LIMIT 1");
    $chk->bind_param("is", $userId, $cartKey);
    $chk->execute();
    $existing = $chk->get_result()->fetch_assoc();
    $chk->close();

    if ($existing) {
        $cartItemId = (int)$existing['cart_item_id'];
        $upd = $conn->prepare("
            UPDATE cart_items
            SET product_id = ?, toppings_text = ?, toppings_price = ?, quantity = ?
            WHERE cart_item_id = ? AND user_id = ?
        ");
        $upd->bind_param("isdiii", $productId, $toppingsText, $toppingsPrice, $qty, $cartItemId, $userId);
        $upd->execute();
        $upd->close();
    } else {
        $cartItemCode = allocateReferenceCode($conn, 'cart_items');
        $stmt = $conn->prepare("
            INSERT INTO cart_items (cart_item_code, user_id, cart_key, product_id, toppings_text, toppings_price, quantity)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("sisisdi", $cartItemCode, $userId, $cartKey, $productId, $toppingsText, $toppingsPrice, $qty);
        $stmt->execute();
        $stmt->close();
    }
    invalidateUserCartCache();
}

function removeUserCartItem(mysqli $conn, int $userId, string $cartKey): bool {
    $stmt = $conn->prepare("DELETE FROM cart_items WHERE user_id = ? AND cart_key = ?");
    $stmt->bind_param("is", $userId, $cartKey);
    $stmt->execute();
    $removed = $stmt->affected_rows > 0;
    $stmt->close();
    if (isset($_SESSION['cart'][$cartKey])) {
        unset($_SESSION['cart'][$cartKey]);
        $removed = true;
    }
    invalidateUserCartCache();
    return $removed;
}

function clearUserCart(mysqli $conn, int $userId, bool $clearSession = true): void {
    $stmt = $conn->prepare("DELETE FROM cart_items WHERE user_id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $stmt->close();
    if ($clearSession) {
        $_SESSION['cart'] = [];
    }
    invalidateUserCartCache();
}

function getCartCount() {
    if (!isLoggedIn()) {
        return 0;
    }
    $cart = getUserCart();
    if (empty($cart)) {
        return 0;
    }

    return array_sum(
        array_column($cart, 'quantity')
    );
}

/**
 * Compute consistent cart subtotal, 12% VAT, grand total, and item count.
 */
function getCartSummaryTotals(array $cart): array {
    $subtotal = 0.0;
    $count = 0;

    foreach ($cart as $item) {
        if (!is_array($item)) {
            continue;
        }
        $qty = filter_var($item['quantity'] ?? 0, FILTER_VALIDATE_INT);
        $price = $item['total_item_price'] ?? $item['price'] ?? 0;
        if ($qty === false || $qty < 1 || $qty > 99 || !is_numeric($price) || (float)$price < 0) {
            continue;
        }
        $subtotal += ((float)$price) * $qty;
        $count += $qty;
    }

    $tax = $subtotal * 0.12;
    $total = $subtotal + $tax;

    return [
        'subtotal' => $subtotal,
        'tax' => $tax,
        'total' => $total,
        'formatted_total' => formatPrice($total),
        'count' => $count
    ];
}

/**
 * Recompute verified toppings price from the database for an existing toppings label.
 */
function recalculateToppingsPrice(mysqli $conn, string $toppingsText): ?float {
    $trimmed = trim($toppingsText);
    if ($trimmed === '' || strcasecmp($trimmed, 'None') === 0) {
        return 0.0;
    }

    $names = array_filter(array_map('trim', explode(',', $trimmed)), function ($n) {
        return $n !== '';
    });
    if (empty($names)) {
        return 0.0;
    }

    $placeholders = implode(',', array_fill(0, count($names), '?'));
    $types = str_repeat('s', count($names));
    $stmt = $conn->prepare("SELECT topping_name, price FROM toppings WHERE topping_name IN ($placeholders)");
    $stmt->bind_param($types, ...array_values($names));
    $stmt->execute();
    $res = $stmt->get_result();

    $priceMap = [];
    while ($row = $res->fetch_assoc()) {
        $priceMap[(string)$row['topping_name']] = (float)$row['price'];
    }
    $stmt->close();

    $sum = 0.0;
    foreach ($names as $name) {
        if (!isset($priceMap[$name])) {
            return null;
        }
        $sum += $priceMap[$name];
    }

    return $sum;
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
 * Check whether a named MySQL trigger exists in the active database.
 * Used to preserve trigger side-effects on hosts that disallow TRIGGER privileges.
 */
function hasDatabaseTrigger(mysqli $conn, string $triggerName): bool {
    try {
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS n
             FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?"
        );
        $stmt->bind_param("s", $triggerName);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return ((int)($row['n'] ?? 0)) > 0;
    } catch (Throwable $e) {
        return false;
    }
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
 * Notify all active Admins and the Owner when a new customer order is created.
 */
function createNewOrderAdminNotifications(mysqli $conn, int $orderId, string $customerName): void {
    $cleanName = trim($customerName);
    if ($cleanName === '') {
        $cleanName = 'Customer';
    }
    $message = "New order request received from {$cleanName}.";
    if (function_exists('mb_substr')) {
        $message = mb_substr($message, 0, 255, 'UTF-8');
    } else {
        $message = substr($message, 0, 255);
    }

    try {
        $recips = $conn->query("
            SELECT user_id
            FROM users
            WHERE role IN ('admin', 'owner')
              AND is_banned = 0
              AND (email_verified = 1 OR role = 'owner')
        ");
        if (!$recips) {
            return;
        }

        $chk = $conn->prepare("
            SELECT 1
            FROM order_notifications
            WHERE recipient_user_id = ? AND order_id = ? AND notification_type = 'new_order'
            LIMIT 1
        ");
        $ins = $conn->prepare("
            INSERT IGNORE INTO order_notifications (order_notification_code, recipient_user_id, order_id, notification_type, message)
            VALUES (?, ?, ?, 'new_order', ?)
        ");
        while ($r = $recips->fetch_assoc()) {
            $recipientId = (int)$r['user_id'];
            $chk->bind_param("ii", $recipientId, $orderId);
            $chk->execute();
            $alreadyExists = $chk->get_result()->num_rows > 0;
            if ($alreadyExists) {
                continue;
            }

            $notifCode = allocateReferenceCode($conn, 'order_notifications');
            $ins->bind_param("siis", $notifCode, $recipientId, $orderId, $message);
            $ins->execute();
        }
        $chk->close();
        $ins->close();
    } catch (Throwable $e) {
        logError('Failed to create admin order notifications', $e->getMessage());
    }
}

/**
 * Fetch unread Admin/Owner new-order notifications (strictly gated by Admin/Owner role).
 */
function getAdminOrderNotifications(int $userId): array {
    if (!isLoggedIn() || (int)$_SESSION['user_id'] !== $userId || !isAdmin()) {
        return [];
    }

    $conn = getConnection();
    $notifications = [];

    try {
        $stmt = $conn->prepare("
            SELECT n.notification_id, n.order_id, o.order_number, n.notification_type, n.message, n.created_at
            FROM order_notifications n
            JOIN orders o ON n.order_id = o.order_id
            WHERE n.recipient_user_id = ? AND n.is_read = 0
            ORDER BY n.notification_id DESC
            LIMIT 15
        ");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $notifications[] = $row;
        }
        $stmt->close();
    } catch (Throwable $e) {
        logError('Failed to fetch admin order notifications', $e->getMessage());
    }

    $conn->close();
    return $notifications;
}

/**
 * Mark unread Admin/Owner notification(s) as read for that recipient only.
 */
function markAdminOrderNotificationsAsRead(int $userId, ?int $notificationId = null): void {
    if (!isLoggedIn() || (int)$_SESSION['user_id'] !== $userId || !isAdmin()) {
        return;
    }

    $conn = getConnection();
    try {
        if ($notificationId !== null && $notificationId > 0) {
            $stmt = $conn->prepare("
                UPDATE order_notifications
                SET is_read = 1
                WHERE notification_id = ? AND recipient_user_id = ? AND is_read = 0
            ");
            $stmt->bind_param("ii", $notificationId, $userId);
        } else {
            $stmt = $conn->prepare("
                UPDATE order_notifications
                SET is_read = 1
                WHERE recipient_user_id = ? AND is_read = 0
            ");
            $stmt->bind_param("i", $userId);
        }
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        logError('Failed to mark admin order notifications as read', $e->getMessage());
    }
    $conn->close();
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
 * Create an unread FYP notification while preventing self-notifications and duplicates.
 */
function createFypNotification(
    mysqli $conn,
    int $recipientUserId,
    int $actorUserId,
    int $postId,
    ?int $commentId,
    string $type,
    string $actorName = ''
): void {
    if ($recipientUserId <= 0 || $actorUserId <= 0 || $recipientUserId === $actorUserId || $postId <= 0) {
        return;
    }

    $allowedTypes = ['post_like', 'post_comment', 'comment_reply'];
    if (!in_array($type, $allowedTypes, true)) {
        return;
    }

    try {
        $displayName = trim($actorName);
        if ($displayName === '') {
            $uStmt = $conn->prepare("SELECT first_name, last_name FROM users WHERE user_id = ? LIMIT 1");
            $uStmt->bind_param("i", $actorUserId);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();
            $displayName = $uRow ? trim(($uRow['first_name'] ?? '') . ' ' . ($uRow['last_name'] ?? '')) : '';
        }
        if ($displayName === '') {
            $displayName = 'Someone';
        }

        if ($type === 'post_like') {
            $dedupeKey = "post_like:{$postId}:u{$actorUserId}";
            $message = "{$displayName} liked your post.";
            $commentId = null;
        } elseif ($type === 'comment_reply') {
            if ($commentId === null || $commentId <= 0) {
                return;
            }
            $dedupeKey = "comment_reply:{$commentId}";
            $message = "{$displayName} replied to your comment.";
        } else {
            if ($commentId === null || $commentId <= 0) {
                return;
            }
            $dedupeKey = "post_comment:{$commentId}";
            $message = "{$displayName} commented on your post.";
        }

        if (function_exists('mb_substr')) {
            $message = mb_substr($message, 0, 255, 'UTF-8');
        } else {
            $message = substr($message, 0, 255);
        }

        $dupChk = $conn->prepare("
            SELECT 1 FROM fyp_notifications WHERE recipient_user_id = ? AND dedupe_key = ? LIMIT 1
        ");
        $dupChk->bind_param("is", $recipientUserId, $dedupeKey);
        $dupChk->execute();
        $dupExists = $dupChk->get_result()->num_rows > 0;
        $dupChk->close();
        if ($dupExists) {
            return;
        }

        $notifCode = allocateReferenceCode($conn, 'fyp_notifications');
        $ins = $conn->prepare("
            INSERT IGNORE INTO fyp_notifications
                (fyp_notification_code, recipient_user_id, actor_user_id, post_id, comment_id, notification_type, dedupe_key, message)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->bind_param("siiiisss", $notifCode, $recipientUserId, $actorUserId, $postId, $commentId, $type, $dedupeKey, $message);
        $ins->execute();
        $ins->close();
    } catch (Throwable $e) {
        logError('Failed to create FYP notification', $e->getMessage());
    }
}

/**
 * Fetch unread FYP notifications belonging strictly to the specified user.
 */
function getFypNotifications(int $userId): array {
    if (!isLoggedIn() || (int)$_SESSION['user_id'] !== $userId) {
        return [];
    }

    $conn = getConnection();
    $notifications = [];

    try {
        $stmt = $conn->prepare("
            SELECT notification_id, actor_user_id, post_id, comment_id, notification_type, message, created_at
            FROM fyp_notifications
            WHERE recipient_user_id = ? AND is_read = 0
            ORDER BY notification_id DESC
            LIMIT 15
        ");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $notifications[] = $row;
        }
        $stmt->close();
    } catch (Throwable $e) {
        logError('Failed to fetch FYP notifications', $e->getMessage());
    }

    $conn->close();
    return $notifications;
}

/**
 * Mark unread FYP notification(s) as read for that recipient only.
 */
function markFypNotificationsAsRead(int $userId, ?int $notificationId = null): void {
    if (!isLoggedIn() || (int)$_SESSION['user_id'] !== $userId) {
        return;
    }

    $conn = getConnection();
    try {
        if ($notificationId !== null && $notificationId > 0) {
            $stmt = $conn->prepare("
                UPDATE fyp_notifications
                SET is_read = 1
                WHERE notification_id = ? AND recipient_user_id = ? AND is_read = 0
            ");
            $stmt->bind_param("ii", $notificationId, $userId);
        } else {
            $stmt = $conn->prepare("
                UPDATE fyp_notifications
                SET is_read = 1
                WHERE recipient_user_id = ? AND is_read = 0
            ");
            $stmt->bind_param("i", $userId);
        }
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        logError('Failed to mark FYP notifications as read', $e->getMessage());
    }
    $conn->close();
}

/**
 * Mark all notifications across order updates, FYP social alerts, and (if Admin/Owner) admin order alerts as read.
 */
function markAllUserNotificationsAsRead(int $userId): void {
    if (!isLoggedIn() || (int)$_SESSION['user_id'] !== $userId) {
        return;
    }
    markOrderNotificationsAsRead($userId);
    markFypNotificationsAsRead($userId);
    if (isAdmin()) {
        markAdminOrderNotificationsAsRead($userId);
    }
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

/* ============ EMAIL VALIDATION & VERIFICATION ============ */

/**
 * Validate email syntax, reject disposable domains, and check domain DNS/MX records
 * (with graceful fallback if DNS checks are unavailable on shared hosting).
 */
function validateEmailAddress(string $email): array {
    $email = trim($email);

    if ($email === '' || strlen($email) > 100 || preg_match('/\s/', $email)) {
        return ['valid' => false, 'error' => 'Please enter a valid email address (max 100 characters).'];
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['valid' => false, 'error' => 'Please enter a valid email address format.'];
    }

    $atPos = strrpos($email, '@');
    if ($atPos === false) {
        return ['valid' => false, 'error' => 'Please enter a valid email address.'];
    }

    $domain = strtolower(substr($email, $atPos + 1));
    if (function_exists('idn_to_ascii') && defined('INTL_IDNA_VARIANT_UTS46')) {
        $asciiDomain = @idn_to_ascii($domain, 0, INTL_IDNA_VARIANT_UTS46);
        if (is_string($asciiDomain) && $asciiDomain !== '') {
            $domain = strtolower($asciiDomain);
        }
    }

    if (
        $domain === '' ||
        strpos($domain, '.') === false ||
        !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
    ) {
        return ['valid' => false, 'error' => 'Please enter a valid email domain.'];
    }

    // Reject reserved/local TLDs
    $blockedTlds = ['local', 'localhost', 'test', 'invalid', 'example', 'lan', 'internal'];
    $parts = explode('.', $domain);
    $tld = end($parts);
    if (in_array($tld, $blockedTlds, true) || in_array($domain, ['example.com', 'example.org', 'example.net'], true)) {
        return ['valid' => false, 'error' => 'Please use a real, reachable email address.'];
    }

    // Reject common disposable/temporary email providers
    $disposableDomains = [
        'mailinator.com', 'guerrillamail.com', 'guerrillamail.org', 'guerrillamail.net',
        '10minutemail.com', '10minutemail.net', 'tempmail.com', 'temp-mail.org',
        'throwawaymail.com', 'yopmail.com', 'yopmail.fr', 'trashmail.com',
        'fakeinbox.com', 'getnada.com', 'dispostable.com', 'sharklasers.com',
        'grr.la', 'maildrop.cc', 'mintemail.com', 'mohmal.com',
        'emailondeck.com', 'burnermail.io', 'tempail.com', 'spamgourmet.com',
        'mailnesia.com', 'mytemp.email', 'tempr.email', 'dropmail.me'
    ];
    foreach ($disposableDomains as $disposable) {
        if ($domain === $disposable || substr($domain, -strlen('.' . $disposable)) === '.' . $disposable) {
            return ['valid' => false, 'error' => 'Disposable or temporary email addresses are not allowed.'];
        }
    }

    // Check domain existence and MX records when DNS resolution is available
    if (function_exists('checkdnsrr')) {
        $hasMx = @checkdnsrr($domain, 'MX');
        if (!$hasMx) {
            $hasAorAaaa = @checkdnsrr($domain, 'A') || @checkdnsrr($domain, 'AAAA');
            // Verify DNS resolution actually works in this hosting environment before rejecting
            $dnsAvailable = @checkdnsrr('gmail.com', 'MX');
            if ($dnsAvailable) {
                if (!$hasAorAaaa) {
                    return ['valid' => false, 'error' => 'The email domain does not appear to exist. Please check your email address.'];
                }
                return ['valid' => false, 'error' => 'This email domain does not have valid mail (MX) records to receive verification emails.'];
            }
        }
    }

    return ['valid' => true, 'error' => ''];
}

/**
 * Generate a single-use, expiring verification token (hashed at rest) and send it.
 * Enforces a 60-second cooldown between verification emails per account.
 */
function createAndSendVerificationEmail(
    mysqli $conn,
    int $userId,
    string $targetEmail,
    string $recipientName,
    string $purpose = 'registration',
    int $cooldownSeconds = 60
): array {
    require_once __DIR__ . '/mailer.php';

    // Check resend cooldown from DB
    $coolStmt = $conn->prepare(
        "SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sec
         FROM email_verifications
         WHERE user_id = ?
         ORDER BY verification_id DESC
         LIMIT 1"
    );
    $coolStmt->bind_param("i", $userId);
    $coolStmt->execute();
    $coolRow = $coolStmt->get_result()->fetch_assoc();
    $coolStmt->close();

    if ($coolRow && $coolRow['age_sec'] !== null && (int)$coolRow['age_sec'] < $cooldownSeconds) {
        $remaining = $cooldownSeconds - (int)$coolRow['age_sec'];
        return [
            'success' => false,
            'cooldown' => $remaining,
            'error' => "Please wait {$remaining} seconds before requesting another verification email."
        ];
    }

    $plainToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $plainToken);

    // Invalidate previous unused verification tokens for this user
    $invStmt = $conn->prepare(
        "UPDATE email_verifications
         SET used_at = NOW()
         WHERE user_id = ? AND used_at IS NULL"
    );
    $invStmt->bind_param("i", $userId);
    $invStmt->execute();
    $invStmt->close();

    $evcCode = allocateReferenceCode($conn, 'email_verifications');
    $insStmt = $conn->prepare(
        "INSERT INTO email_verifications (email_verification_code, user_id, email, token_hash, purpose, expires_at)
         VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))"
    );
    $insStmt->bind_param("sisss", $evcCode, $userId, $targetEmail, $tokenHash, $purpose);
    $insStmt->execute();
    $verificationId = (int)$insStmt->insert_id;
    $insStmt->close();

    $verifyUrl = buildAppBaseUrl() . '/auth/verify_email.php?token=' . urlencode($plainToken);
    $sendResult = sendVerificationEmail($targetEmail, $recipientName, $verifyUrl, $purpose);

    if (!$sendResult['success']) {
        // Do not leave a failed-to-send token consuming cooldown indefinitely if delivery failed due to missing config
        if (!isMailConfigured()) {
            $delStmt = $conn->prepare("DELETE FROM email_verifications WHERE verification_id = ?");
            $delStmt->bind_param("i", $verificationId);
            $delStmt->execute();
            $delStmt->close();
        }
        return [
            'success' => false,
            'cooldown' => 0,
            'error' => $sendResult['error']
        ];
    }

    return ['success' => true, 'cooldown' => $cooldownSeconds, 'error' => ''];
}

/* ============ PREFIXED REFERENCE ID GENERATOR (OPTION A) ============ */

function getReferenceIdRegistry(): array {
    return [
        'users' => ['column' => 'user_code', 'prefix' => 'USR', 'pk' => 'user_id'],
        'products' => ['column' => 'product_code', 'prefix' => 'PRD', 'pk' => 'product_id'],
        'orders' => ['column' => 'order_code', 'prefix' => 'ORD', 'pk' => 'order_id'],
        'posts' => ['column' => 'post_code', 'prefix' => 'PST', 'pk' => 'post_id'],
        'post_comments' => ['column' => 'comment_code', 'prefix' => 'CMT', 'pk' => 'comment_id'],
        'reviews' => ['column' => 'review_code', 'prefix' => 'REV', 'pk' => 'review_id'],
        'messages' => ['column' => 'message_code', 'prefix' => 'MSG', 'pk' => 'message_id'],
        'toppings' => ['column' => 'topping_code', 'prefix' => 'TOP', 'pk' => 'topping_id'],
        'cart_items' => ['column' => 'cart_item_code', 'prefix' => 'CRT', 'pk' => 'cart_item_id'],
        'order_items' => ['column' => 'order_item_code', 'prefix' => 'OIT', 'pk' => 'item_id'],
        'activity_log' => ['column' => 'activity_log_code', 'prefix' => 'LOG', 'pk' => 'log_id'],
        'admin_audit_log' => ['column' => 'admin_audit_log_code', 'prefix' => 'AUD', 'pk' => 'audit_id'],
        'admin_codes' => ['column' => 'admin_code_ref', 'prefix' => 'ADC', 'pk' => 'code_id'],
        'archived_orders' => ['column' => 'archived_order_code', 'prefix' => 'ARC', 'pk' => 'archive_id'],
        'comment_reactions' => ['column' => 'comment_reaction_code', 'prefix' => 'CRC', 'pk' => 'reaction_id'],
        'post_reactions' => ['column' => 'post_reaction_code', 'prefix' => 'PRC', 'pk' => 'reaction_id'],
        'email_verifications' => ['column' => 'email_verification_code', 'prefix' => 'EVC', 'pk' => 'verification_id'],
        'fyp_notifications' => ['column' => 'fyp_notification_code', 'prefix' => 'FNT', 'pk' => 'notification_id'],
        'order_notifications' => ['column' => 'order_notification_code', 'prefix' => 'ONT', 'pk' => 'notification_id'],
        'price_history' => ['column' => 'price_history_code', 'prefix' => 'PHI', 'pk' => 'history_id'],
    ];
}

function formatReferenceCode(string $prefix, int $seq): string {
    return $prefix . '_' . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
}

/**
 * Atomically allocate the next non-reusable prefixed reference code for an allowlisted table.
 */
function allocateReferenceCode(mysqli $conn, string $tableName): string {
    $registry = getReferenceIdRegistry();
    if (!isset($registry[$tableName])) {
        throw new InvalidArgumentException("Unsupported table for reference code allocation: {$tableName}");
    }

    $prefix = $registry[$tableName]['prefix'];

    $upd = $conn->prepare("UPDATE reference_sequences SET last_seq = LAST_INSERT_ID(last_seq + 1) WHERE table_name = ?");
    $upd->bind_param("s", $tableName);
    $upd->execute();
    $affected = $upd->affected_rows;
    $upd->close();

    if ($affected === 0) {
        $pk = $registry[$tableName]['pk'];
        $seed = $conn->prepare(
            "INSERT IGNORE INTO reference_sequences (table_name, prefix, last_seq)
             SELECT ?, ?, COALESCE(MAX(`{$pk}`), 0) FROM `{$tableName}`"
        );
        $seed->bind_param("ss", $tableName, $prefix);
        $seed->execute();
        $seed->close();

        $upd2 = $conn->prepare("UPDATE reference_sequences SET last_seq = LAST_INSERT_ID(last_seq + 1) WHERE table_name = ?");
        $upd2->bind_param("s", $tableName);
        $upd2->execute();
        $upd2->close();
    }

    $seqRes = $conn->query("SELECT LAST_INSERT_ID() AS seq_val");
    $seqRow = $seqRes ? $seqRes->fetch_assoc() : null;
    if ($seqRes) {
        $seqRes->close();
    }

    $seq = (int)($seqRow['seq_val'] ?? 0);
    if ($seq <= 0) {
        throw new RuntimeException("Unable to allocate reference code sequence for {$tableName}.");
    }

    return formatReferenceCode($prefix, $seq);
}

function insertAdminAuditLog(
    mysqli $conn,
    int $actorUserId,
    ?int $targetUserId,
    string $actionType,
    string $oldRole,
    string $newRole,
    ?string $details = null
): void {
    $auditCode = allocateReferenceCode($conn, 'admin_audit_log');
    $stmt = $conn->prepare(
        "INSERT INTO admin_audit_log
         (admin_audit_log_code, actor_user_id, target_user_id, action_type, old_role, new_role, details)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param("siissss", $auditCode, $actorUserId, $targetUserId, $actionType, $oldRole, $newRole, $details);
    $stmt->execute();
    $stmt->close();
}
?>
