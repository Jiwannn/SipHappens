<?php
require_once 'includes/functions.php';
requireLogin();

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$cart = getUserCart();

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

    // Fetch live product stock, price, and active status in one query
    $productIds = [];
    $productQtyTotals = [];
    foreach ($cart as $item) {
        if (!is_array($item)) {
            continue;
        }
        $pid = (int)($item['id'] ?? 0);
        $q = filter_var($item['quantity'] ?? 0, FILTER_VALIDATE_INT);
        if ($pid > 0 && $q !== false && $q >= 1 && $q <= 99) {
            $productIds[$pid] = $pid;
            $productQtyTotals[$pid] = ($productQtyTotals[$pid] ?? 0) + $q;
        }
    }

    $liveProducts = [];
    if (!empty($productIds)) {
        $conn = getConnection();
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $types = str_repeat('i', count($productIds));
        $stmt = $conn->prepare("SELECT product_id, product_name, price, stock, is_active FROM products WHERE product_id IN ($placeholders)");
        $stmt->bind_param($types, ...array_values($productIds));
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $liveProducts[(int)$row['product_id']] = $row;
        }
        $stmt->close();
        $conn->close();
    }

    $hasValidItems = false;

    foreach ($cart as $key => $item) {

        if (!is_array($item)) {
            continue;
        }

        $productId = (int)($item['id'] ?? 0);
        $liveProd = $liveProducts[$productId] ?? null;

        $name = $liveProd ? (string)$liveProd['product_name'] : ($item['name'] ?? 'Unknown Product');

        $quantity = filter_var(
            $item['quantity'] ?? 0,
            FILTER_VALIDATE_INT
        );

        $toppingsPrice = is_numeric($item['toppings_price'] ?? 0) ? (float)$item['toppings_price'] : 0.0;
        $price = $liveProd
            ? ((float)$liveProd['price'] + $toppingsPrice)
            : ($item['total_item_price'] ?? $item['price'] ?? 0);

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

        $isProdActive = $liveProd && (int)$liveProd['is_active'] === 1;
        $liveStock = $liveProd ? (int)$liveProd['stock'] : 0;
        $otherQty = max(0, ($productQtyTotals[$productId] ?? $quantity) - $quantity);
        $maxAllowed = ($isProdActive && $liveStock > 0) ? max(0, min(99, $liveStock - $otherQty)) : 0;

        $itemTotal = $price * $quantity;
        $hasValidItems = true;

        echo '<div class="side-cart-item"'
            . ' data-key="' . escapeCartAjax($key) . '"'
            . ' data-product-id="' . $productId . '"'
            . ' data-unit-price="' . number_format($price, 2, '.', '') . '"'
            . ' data-stock="' . $liveStock . '"'
            . ' data-max-qty="' . $maxAllowed . '"'
            . ' data-active="' . ($isProdActive ? '1' : '0') . '">';

        echo '  <div class="side-item-info">';

        echo '      <h4>' . escapeCartAjax($name) . '</h4>';

        if (!empty($toppingsText)) {
            echo '      <small class="side-item-toppings">+' .
                 escapeCartAjax($toppingsText) .
                 '</small>';
        }

        echo '      <div class="side-item-pricing">';
        echo '          <span class="side-unit-price">' . formatPrice($price) . ' each</span>';
        echo '          <span class="side-line-total">' . formatPrice($itemTotal) . '</span>';
        echo '      </div>';

        if (!$isProdActive || $liveStock <= 0) {
            echo '      <small class="side-stock-warn">'
                . (!$isProdActive ? 'Unavailable' : 'Out of stock')
                . '</small>';
        } elseif ($liveStock <= 5) {
            echo '      <small class="side-stock-hint">Only ' . $liveStock . ' left in stock</small>';
        }

        echo '      <div class="side-qty-controls">';
        echo '          <button type="button" class="side-qty-btn side-qty-minus" data-key="' . escapeCartAjax($key) . '" aria-label="Decrease quantity"' . ($quantity <= 1 || $maxAllowed < 1 ? ' disabled' : '') . '>&minus;</button>';
        echo '          <input type="text" inputmode="numeric" pattern="[0-9]*" class="side-qty-input" data-key="' . escapeCartAjax($key) . '" value="' . $quantity . '" data-last-valid="' . $quantity . '" aria-label="Quantity"' . ($maxAllowed < 1 ? ' disabled' : '') . '>';
        echo '          <button type="button" class="side-qty-btn side-qty-plus" data-key="' . escapeCartAjax($key) . '" aria-label="Increase quantity"' . ($maxAllowed < 1 || $quantity >= $maxAllowed ? ' disabled' : '') . '>+</button>';
        echo '      </div>';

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

    $summary = getCartSummaryTotals(is_array($cart) ? $cart : []);

    echo json_encode([
        'total' => $summary['formatted_total'],
        'count' => $summary['count']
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
    if (!isset($cart[$key])) {

        http_response_code(404);

        echo json_encode([
            'status' => 'error',
            'message' => 'Cart item not found.'
        ]);

        exit;
    }

    // Remove item from persistent DB cart and session
    $conn = getConnection();
    removeUserCartItem($conn, (int)$_SESSION['user_id'], $key);
    $conn->close();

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