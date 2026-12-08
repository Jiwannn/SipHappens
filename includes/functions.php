<?php
require_once __DIR__ . '/../config/database.php';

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
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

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
        $isSecure = (
            (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '') ||
            (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        );
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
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

    $insStmt = $conn->prepare(
        "INSERT INTO email_verifications (user_id, email, token_hash, purpose, expires_at)
         VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))"
    );
    $insStmt->bind_param("isss", $userId, $targetEmail, $tokenHash, $purpose);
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
?>
