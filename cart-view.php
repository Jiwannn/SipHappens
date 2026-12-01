<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Your Cart';
$baseUrl = '';

$cart = $_SESSION['cart'] ?? [];
$subtotal = 0;
foreach ($cart as $key => $item) {
    // Fallback for old cart items without toppings
    if (!isset($item['total_item_price'])) {
        $_SESSION['cart'][$key]['total_item_price'] = $item['price'];
        $_SESSION['cart'][$key]['toppings_price'] = 0;
        $_SESSION['cart'][$key]['toppings_text'] = 'None';
        $item['total_item_price'] = $item['price'];
        $item['toppings_price'] = 0;
        $item['toppings_text'] = 'None';
    }
    $subtotal += $item['total_item_price'] * $item['quantity'];
}
$tax = $subtotal * 0.12;
$total = $subtotal + $tax;

include 'includes/header.php';
?>