<?php
require_once __DIR__ . '/../config/database.php';

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: auth/login.php');
        exit();
    }
}

function getCurrentUser() {
    if (!isLoggedIn()) return null;

    $conn = getConnection();
    $stmt = $conn->prepare("SELECT * FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();

    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    $stmt->close();
    $conn->close();

    return $user;
}

// Generate or retrieve a CSRF token
function csrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// Generate a hidden CSRF input field for forms
function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' .
        htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') .
        '">';
}

// Verify the submitted CSRF token
function verifyCsrfToken($token = null) {
    if ($token === null) {
        $token = $_POST['csrf_token'] ?? '';
    }

    if (!is_string($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $token);
}

function sanitize($data) {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

function formatPrice($price) {
    return '₱' . number_format($price, 2);
}

function generateOrderNumber() {
    return 'ORD-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));
}

function getCartCount() {
    if (!isset($_SESSION['cart'])) return 0;

    return array_sum(array_column($_SESSION['cart'], 'quantity'));
}

function getUnreadMessagesCount($userId) {
    $conn = getConnection();

    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM messages WHERE receiver_id = ? AND is_read = 0");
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

// Path to the assets folder
function getProductImage($imageName) {
    $path = 'assets/' . $imageName;

    if (file_exists(__DIR__ . '/../' . $path)) {
        return $path;
    }

    return 'https://via.placeholder.com/300x300?text=Coffee';
}
?>