<?php
require_once 'includes/functions.php';
requireLogin();

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$cart = $_SESSION['cart'] ?? [];

// Get Cart Items HTML
if ($action === 'get_cart') {
    if (empty($cart)) {
        echo '<p class="empty-cart-msg">Your cart is empty.</p>';
        exit;
    }

    foreach ($cart as $key => $item) {
        // Fallback for old items
        $totalPrice = isset($item['total_item_price']) ? $item['total_item_price'] : $item['price'];
        $toppingsText = isset($item['toppings_text']) && $item['toppings_text'] !== 'None' ? $item['toppings_text'] : '';
        
        echo '<div class="side-cart-item">';
        echo '  <div class="side-item-info">';
        echo '      <h4>' . sanitize($item['name']) . ' <span>x' . $item['quantity'] . '</span></h4>';
        if ($toppingsText) {
            echo '      <small>+' . sanitize($toppingsText) . '</small>';
        }
        echo '      <p>' . formatPrice($totalPrice * $item['quantity']) . '</p>';
        echo '  </div>';
        echo '  <button class="remove-side-item" data-key="' . $key . '"><i class="fas fa-trash"></i></button>';
        echo '</div>';
    }
    exit;
}

// Get Cart Total
if ($action === 'get_total') {
    $subtotal = 0;
    $count = 0;
    foreach ($cart as $key => $item) {
        $totalPrice = isset($item['total_item_price']) ? $item['total_item_price'] : $item['price'];
        $subtotal += $totalPrice * $item['quantity'];
        $count += $item['quantity'];
    }
    $tax = $subtotal * 0.12;
    $total = $subtotal + $tax;

    echo json_encode([
        'total' => formatPrice($total),
        'count' => $count
    ]);
    exit;
}

// Remove Item
if ($action === 'remove_side' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $key = $_POST['cart_key'] ?? '';
    if (isset($_SESSION['cart'][$key])) {
        unset($_SESSION['cart'][$key]);
    }
    exit;
}
?>