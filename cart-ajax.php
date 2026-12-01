<?php
require_once 'includes/functions.php';
requireLogin();

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$cart = $_SESSION['cart'] ?? [];

function escapeCartAjax($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// Get Cart Items HTML
if ($action === 'get_cart' && $_SERVER['REQUEST_METHOD'] === 'GET') {

    header('Content-Type: text/html; charset=UTF-8');

    if (!is_array($cart) || empty($cart)) {
        echo '<p class="empty-cart-msg">Your cart is empty.</p>';
        exit;
    }

    $hasValidItems = false;

    foreach ($cart as $key => $item) {

        if (!is_array($item)) {
            continue;
        }

        $name = $item['name'] ?? 'Unknown Product';

        $quantity = filter_var(
            $item['quantity'] ?? 0,
            FILTER_VALIDATE_INT
        );

        $price = $item['total_item_price']
            ?? $item['price']
            ?? 0;

        $toppingsText = $item['toppings_text'] ?? '';

        // Validate quantity
        if ($quantity === false || $quantity < 1 || $quantity > 99) {
            continue;
        }

        // Validate price
        if (!is_numeric($price)) {
            continue;
        }

        $price = (float) $price;

        if ($price < 0) {
            continue;
        }

        if ($toppingsText === 'None') {
            $toppingsText = '';
        }

        $itemTotal = $price * $quantity;
        $hasValidItems = true;

        echo '<div class="side-cart-item">';

        echo '  <div class="side-item-info">';

        echo '      <h4>' . escapeCartAjax($name) .
             ' <span>x' . $quantity . '</span></h4>';

        if (!empty($toppingsText)) {
            echo '      <small>+' .
                 escapeCartAjax($toppingsText) .
                 '</small>';
        }

        echo '      <p>' . formatPrice($itemTotal) . '</p>';

        echo '  </div>';

        echo '  <button type="button" class="remove-side-item" data-key="' .
             escapeCartAjax($key) .
             '" aria-label="Remove item">';

        echo '      <i class="fas fa-trash"></i>';

        echo '  </button>';

        echo '</div>';
    }

    if (!$hasValidItems) {
        echo '<p class="empty-cart-msg">Your cart is empty.</p>';
    }

    exit;
}

// Get Cart Total
if ($action === 'get_total' && $_SERVER['REQUEST_METHOD'] === 'GET') {

    header('Content-Type: application/json; charset=UTF-8');

    $subtotal = 0;
    $count = 0;

    if (is_array($cart)) {

        foreach ($cart as $item) {

            if (!is_array($item)) {
                continue;
            }

            $quantity = filter_var(
                $item['quantity'] ?? 0,
                FILTER_VALIDATE_INT
            );

            $price = $item['total_item_price']
                ?? $item['price']
                ?? 0;

            if (
                $quantity === false ||
                $quantity < 1 ||
                $quantity > 99 ||
                !is_numeric($price)
            ) {
                continue;
            }

            $price = (float) $price;

            if ($price < 0) {
                continue;
            }

            $subtotal += $price * $quantity;
            $count += $quantity;
        }
    }

    $tax = $subtotal * 0.12;
    $total = $subtotal + $tax;

    echo json_encode([
        'total' => formatPrice($total),
        'count' => $count
    ]);

    exit;
}

// Remove Item from Sidebar Cart
if ($action === 'remove_side' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    header('Content-Type: application/json; charset=UTF-8');

    // Verify CSRF token
    if (!verifyCsrfToken()) {

        http_response_code(403);

        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid security token. Please refresh the page.'
        ]);

        exit;
    }

    // Validate cart key
    $key = $_POST['cart_key'] ?? '';

    if (!is_string($key) || $key === '') {

        http_response_code(400);

        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid cart item.'
        ]);

        exit;
    }

    // Check if item exists
    if (!isset($_SESSION['cart'][$key])) {

        http_response_code(404);

        echo json_encode([
            'status' => 'error',
            'message' => 'Cart item not found.'
        ]);

        exit;
    }

    // Remove item
    unset($_SESSION['cart'][$key]);

    echo json_encode([
        'status' => 'success',
        'message' => 'Item removed successfully.'
    ]);

    exit;
}

// Invalid action or request method
http_response_code(400);

header('Content-Type: application/json; charset=UTF-8');

echo json_encode([
    'status' => 'error',
    'message' => 'Invalid request.'
]);

exit;