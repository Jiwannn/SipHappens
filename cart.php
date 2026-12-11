<?php
require_once 'includes/functions.php';
requireLogin();

$isAjax = isset($_POST['is_ajax']);

$response = [
    'status' => 'error',
    'message' => 'Invalid request.'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Verify CSRF token
    if (!verifyCsrfToken()) {
        $response['message'] = 'Invalid form submission. Please refresh the page and try again.';
        http_response_code(403);

    } else {
        $action = $_POST['action'] ?? '';
        $productId = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
        $userId = (int)$_SESSION['user_id'];

        $_SESSION['cart'] = getUserCart();

        // ADD ITEM
        if ($action === 'add' && $productId > 0) {

            $conn = getConnection();

            // Only allow active products
            $stmt = $conn->prepare(
                "SELECT product_id, product_name, price, stock
                 FROM products
                 WHERE product_id = ? AND is_active = 1"
            );

            $stmt->bind_param("i", $productId);
            $stmt->execute();

            $product = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$product) {
                $response['message'] = 'Product not found or unavailable.';
            } elseif ((int)$product['stock'] <= 0) {
                $response['message'] = 'This product is currently out of stock.';
            } else {
                $toppingsText = "None";
                $toppingsPrice = 0;
                $selectedToppings = [];

                // Validate topping selections
                if (isset($_POST['toppings'])) {

                    if (!is_array($_POST['toppings'])) {
                        $response['message'] = 'Invalid topping selection.';
                    } else {
                        $toppingIds = [];

                        foreach ($_POST['toppings'] as $id) {
                            $validatedId = filter_var($id, FILTER_VALIDATE_INT);

                            if ($validatedId === false || $validatedId <= 0) {
                                $response['message'] = 'Invalid topping selection.';
                                break;
                            }

                            $toppingIds[] = $validatedId;
                        }

                        // Remove duplicate topping IDs
                        $toppingIds = array_unique($toppingIds);

                        if (empty($response['message']) || $response['message'] === 'Invalid request.') {

                            if (!empty($toppingIds)) {
                                $placeholders = implode(',', array_fill(0, count($toppingIds), '?'));
                                $types = str_repeat('i', count($toppingIds));

                                $stmt = $conn->prepare(
                                    "SELECT topping_id, topping_name, price
                                     FROM toppings
                                     WHERE topping_id IN ($placeholders)"
                                );

                                $stmt->bind_param($types, ...$toppingIds);
                                $stmt->execute();

                                $result = $stmt->get_result();

                                while ($row = $result->fetch_assoc()) {
                                    $selectedToppings[] = $row['topping_name'];
                                    $toppingsPrice += (float)$row['price'];
                                }

                                $stmt->close();

                                // Ensure every submitted topping exists
                                if (count($selectedToppings) !== count($toppingIds)) {
                                    $response['message'] = 'One or more selected toppings are invalid.';
                                } else {
                                    $toppingsText = implode(', ', $selectedToppings);
                                }
                            }
                        }
                    }
                }

                if (empty($response['message']) || $response['message'] === 'Invalid request.') {
                    $rawAddQty = isset($_POST['quantity']) ? trim((string)$_POST['quantity']) : '1';
                    $addQty = preg_match('/^\d+$/', $rawAddQty) ? (int)$rawAddQty : 0;

                    if ($addQty < 1 || $addQty > 99) {
                        $response['message'] = 'Please enter a valid quantity between 1 and 99.';
                    } else {
                        $availableStock = (int)$product['stock'];
                        $currentProductQtyInCart = 0;
                        foreach ($_SESSION['cart'] as $existingItem) {
                            if (isset($existingItem['id']) && (int)$existingItem['id'] === $productId) {
                                $currentProductQtyInCart += (int)($existingItem['quantity'] ?? 0);
                            }
                        }

                        $cartKey = $productId . '_' . md5($toppingsText);

                        if ($currentProductQtyInCart + $addQty > $availableStock) {
                            $remaining = max(0, $availableStock - $currentProductQtyInCart);
                            $response['message'] = $availableStock <= 0
                                ? 'This product is currently out of stock.'
                                : 'Only ' . $availableStock . ' left in stock' . ($currentProductQtyInCart > 0 ? ' (' . $remaining . ' more can be added).' : '.');
                        } elseif (isset($_SESSION['cart'][$cartKey])) {
                            $newQty = (int)$_SESSION['cart'][$cartKey]['quantity'] + $addQty;
                            if ($newQty > 99) {
                                $response['message'] = 'Maximum quantity per cart item is 99.';
                            } else {
                                $_SESSION['cart'][$cartKey]['quantity'] = $newQty;
                                upsertUserCartItem(
                                    $conn,
                                    $userId,
                                    $cartKey,
                                    $productId,
                                    (string)$_SESSION['cart'][$cartKey]['toppings_text'],
                                    (float)$_SESSION['cart'][$cartKey]['toppings_price'],
                                    $newQty
                                );
                                $response = [
                                    'status' => 'success',
                                    'message' => 'Item added to cart.'
                                ];
                            }
                        } else {
                            $_SESSION['cart'][$cartKey] = [
                                'id' => $productId,
                                'name' => $product['product_name'],
                                'price' => (float)$product['price'],
                                'toppings_text' => $toppingsText,
                                'toppings_price' => $toppingsPrice,
                                'total_item_price' => (float)$product['price'] + $toppingsPrice,
                                'quantity' => $addQty
                            ];
                            upsertUserCartItem(
                                $conn,
                                $userId,
                                $cartKey,
                                $productId,
                                $toppingsText,
                                (float)$toppingsPrice,
                                $addQty
                            );

                            $response = [
                                'status' => 'success',
                                'message' => 'Item added to cart.'
                            ];
                        }
                    }
                }
            }

            $conn->close();

        // REMOVE ITEM
        } elseif ($action === 'remove' && isset($_POST['cart_key'])) {

            $cartKey = $_POST['cart_key'];

            if (is_string($cartKey) && isset($_SESSION['cart'][$cartKey])) {
                $conn = getConnection();
                removeUserCartItem($conn, $userId, $cartKey);
                $conn->close();

                $response = [
                    'status' => 'success',
                    'message' => 'Item removed from cart.'
                ];
            } else {
                $response['message'] = 'Cart item not found.';
            }

        // UPDATE QUANTITY
        } elseif ($action === 'update' && isset($_POST['cart_key'])) {

            $cartKey = (string)$_POST['cart_key'];
            $rawQty = isset($_POST['quantity']) ? trim((string)$_POST['quantity']) : '';
            $isWholeNumber = preg_match('/^\d+$/', $rawQty) === 1;
            $quantity = $isWholeNumber ? (int)$rawQty : 0;

            if (!isset($_SESSION['cart'][$cartKey])) {
                $summary = getCartSummaryTotals($_SESSION['cart']);
                $response = [
                    'status' => 'error',
                    'message' => 'Cart item not found.',
                    'cart_key' => $cartKey,
                    'quantity' => 0,
                    'unit_price' => 0,
                    'formatted_unit_price' => formatPrice(0),
                    'line_total' => 0,
                    'formatted_line_total' => formatPrice(0),
                    'cart_total' => $summary['formatted_total'],
                    'cart_count' => $summary['count'],
                    'max_allowed' => 0,
                    'stock' => 0,
                    'clamped' => false,
                    'unavailable' => true
                ];
            } else {
                $currentItem = $_SESSION['cart'][$cartKey];
                $currentQty = (int)($currentItem['quantity'] ?? 1);
                $targetProductId = (int)($currentItem['id'] ?? 0);

                $conn = getConnection();
                $stmt = $conn->prepare("SELECT product_name, price, stock, is_active FROM products WHERE product_id = ?");
                $stmt->bind_param("i", $targetProductId);
                $stmt->execute();
                $prodRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                $toppingsText = (string)($currentItem['toppings_text'] ?? 'None');
                $verifiedToppingsPrice = recalculateToppingsPrice($conn, $toppingsText);
                if ($verifiedToppingsPrice === null) {
                    $verifiedToppingsPrice = (float)($currentItem['toppings_price'] ?? 0);
                }

                $otherQty = 0;
                foreach ($_SESSION['cart'] as $k => $existingItem) {
                    if ($k !== $cartKey && (int)($existingItem['id'] ?? 0) === $targetProductId) {
                        $otherQty += (int)($existingItem['quantity'] ?? 0);
                    }
                }

                $isActive = $prodRow && (int)$prodRow['is_active'] === 1;
                $availableStock = $prodRow ? (int)$prodRow['stock'] : 0;
                $unitPrice = $prodRow ? ((float)$prodRow['price'] + $verifiedToppingsPrice) : (float)($currentItem['total_item_price'] ?? 0);
                $maxAllowed = ($isActive && $availableStock > 0) ? max(0, min(99, $availableStock - $otherQty)) : 0;

                if ($prodRow) {
                    $_SESSION['cart'][$cartKey]['name'] = $prodRow['product_name'];
                    $_SESSION['cart'][$cartKey]['price'] = (float)$prodRow['price'];
                    $_SESSION['cart'][$cartKey]['toppings_price'] = $verifiedToppingsPrice;
                    $_SESSION['cart'][$cartKey]['total_item_price'] = $unitPrice;
                }

                if (!$isActive) {
                    $conn->close();
                    $summary = getCartSummaryTotals($_SESSION['cart']);
                    $response = [
                        'status' => 'error',
                        'message' => 'Product is no longer available.',
                        'cart_key' => $cartKey,
                        'quantity' => $currentQty,
                        'unit_price' => $unitPrice,
                        'formatted_unit_price' => formatPrice($unitPrice),
                        'line_total' => $unitPrice * $currentQty,
                        'formatted_line_total' => formatPrice($unitPrice * $currentQty),
                        'cart_total' => $summary['formatted_total'],
                        'cart_count' => $summary['count'],
                        'max_allowed' => 0,
                        'stock' => 0,
                        'clamped' => false,
                        'unavailable' => true
                    ];
                } elseif ($availableStock <= 0 || $maxAllowed < 1) {
                    $conn->close();
                    $summary = getCartSummaryTotals($_SESSION['cart']);
                    $response = [
                        'status' => 'error',
                        'message' => $availableStock <= 0
                            ? 'This item is currently out of stock.'
                            : 'Only ' . $availableStock . ' left in stock across your cart.',
                        'cart_key' => $cartKey,
                        'quantity' => $currentQty,
                        'unit_price' => $unitPrice,
                        'formatted_unit_price' => formatPrice($unitPrice),
                        'line_total' => $unitPrice * $currentQty,
                        'formatted_line_total' => formatPrice($unitPrice * $currentQty),
                        'cart_total' => $summary['formatted_total'],
                        'cart_count' => $summary['count'],
                        'max_allowed' => $maxAllowed,
                        'stock' => $availableStock,
                        'clamped' => false,
                        'unavailable' => $availableStock <= 0
                    ];
                } elseif (!$isWholeNumber || $quantity < 1) {
                    $conn->close();
                    $summary = getCartSummaryTotals($_SESSION['cart']);
                    $response = [
                        'status' => 'error',
                        'message' => 'Quantity must be a positive whole number (minimum 1).',
                        'cart_key' => $cartKey,
                        'quantity' => $currentQty,
                        'unit_price' => $unitPrice,
                        'formatted_unit_price' => formatPrice($unitPrice),
                        'line_total' => $unitPrice * $currentQty,
                        'formatted_line_total' => formatPrice($unitPrice * $currentQty),
                        'cart_total' => $summary['formatted_total'],
                        'cart_count' => $summary['count'],
                        'max_allowed' => $maxAllowed,
                        'stock' => $availableStock,
                        'clamped' => false,
                        'unavailable' => false
                    ];
                } elseif ($quantity > $maxAllowed) {
                    // Clamp to maximum allowed quantity on over-stock/over-limit request and persist clamped quantity
                    $clampedQty = $maxAllowed;
                    $_SESSION['cart'][$cartKey]['quantity'] = $clampedQty;
                    upsertUserCartItem(
                        $conn,
                        $userId,
                        $cartKey,
                        $targetProductId,
                        $toppingsText,
                        $verifiedToppingsPrice,
                        $clampedQty
                    );
                    $conn->close();

                    $summary = getCartSummaryTotals($_SESSION['cart']);
                    $limitMessage = ($otherQty > 0)
                        ? 'Only ' . $availableStock . ' left in stock (max ' . $maxAllowed . ' for this customization).'
                        : ($availableStock < 99 ? 'Only ' . $availableStock . ' left in stock.' : 'Maximum quantity per item is 99.');

                    $response = [
                        'status' => 'error',
                        'message' => $limitMessage,
                        'cart_key' => $cartKey,
                        'quantity' => $clampedQty,
                        'unit_price' => $unitPrice,
                        'formatted_unit_price' => formatPrice($unitPrice),
                        'line_total' => $unitPrice * $clampedQty,
                        'formatted_line_total' => formatPrice($unitPrice * $clampedQty),
                        'cart_total' => $summary['formatted_total'],
                        'cart_count' => $summary['count'],
                        'max_allowed' => $maxAllowed,
                        'stock' => $availableStock,
                        'clamped' => true,
                        'unavailable' => false
                    ];
                } else {
                    $_SESSION['cart'][$cartKey]['quantity'] = $quantity;
                    upsertUserCartItem(
                        $conn,
                        $userId,
                        $cartKey,
                        $targetProductId,
                        $toppingsText,
                        $verifiedToppingsPrice,
                        $quantity
                    );
                    $conn->close();

                    $summary = getCartSummaryTotals($_SESSION['cart']);
                    $response = [
                        'status' => 'success',
                        'message' => 'Cart quantity updated.',
                        'cart_key' => $cartKey,
                        'quantity' => $quantity,
                        'unit_price' => $unitPrice,
                        'formatted_unit_price' => formatPrice($unitPrice),
                        'line_total' => $unitPrice * $quantity,
                        'formatted_line_total' => formatPrice($unitPrice * $quantity),
                        'cart_total' => $summary['formatted_total'],
                        'cart_count' => $summary['count'],
                        'max_allowed' => $maxAllowed,
                        'stock' => $availableStock,
                        'clamped' => false,
                        'unavailable' => false
                    ];
                }
            }

        } else {
            $response['message'] = 'Invalid cart action.';
        }
    }
}

// AJAX response
if ($isAjax) {
    header('Content-Type: application/json; charset=UTF-8');

    echo json_encode($response);
    exit;
}

// Normal request redirect
if ($response['status'] === 'success') {
    header('Location: menu.php');
} else {
    header('Location: menu.php');
}

exit();
?>