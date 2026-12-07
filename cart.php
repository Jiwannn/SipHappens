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

        if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
            $_SESSION['cart'] = [];
        }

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

                    $availableStock = (int)$product['stock'];
                    $currentProductQtyInCart = 0;
                    foreach ($_SESSION['cart'] as $existingItem) {
                        if (isset($existingItem['id']) && (int)$existingItem['id'] === $productId) {
                            $currentProductQtyInCart += (int)($existingItem['quantity'] ?? 0);
                        }
                    }

                    $cartKey = $productId . '_' . md5($toppingsText);

                    if ($currentProductQtyInCart + 1 > $availableStock) {
                        $response['message'] = 'Not enough stock available. Only ' . $availableStock . ' left.';
                    } elseif (isset($_SESSION['cart'][$cartKey])) {

                        // Prevent excessive quantities
                        if ($_SESSION['cart'][$cartKey]['quantity'] >= 99) {
                            $response['message'] = 'Maximum quantity reached.';
                        } else {
                            $_SESSION['cart'][$cartKey]['quantity']++;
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
                            'quantity' => 1
                        ];

                        $response = [
                            'status' => 'success',
                            'message' => 'Item added to cart.'
                        ];
                    }
                }
            }

            $conn->close();

        // REMOVE ITEM
        } elseif ($action === 'remove' && isset($_POST['cart_key'])) {

            $cartKey = $_POST['cart_key'];

            if (is_string($cartKey) && isset($_SESSION['cart'][$cartKey])) {
                unset($_SESSION['cart'][$cartKey]);

                $response = [
                    'status' => 'success',
                    'message' => 'Item removed from cart.'
                ];
            } else {
                $response['message'] = 'Cart item not found.';
            }

        // UPDATE QUANTITY
        } elseif ($action === 'update' && isset($_POST['cart_key'])) {

            $cartKey = $_POST['cart_key'];
            $quantity = filter_var($_POST['quantity'] ?? 1, FILTER_VALIDATE_INT);

            if (
                is_string($cartKey) &&
                isset($_SESSION['cart'][$cartKey]) &&
                $quantity !== false &&
                $quantity >= 1 &&
                $quantity <= 99
            ) {
                $targetProductId = (int)($_SESSION['cart'][$cartKey]['id'] ?? 0);
                $conn = getConnection();
                $stmt = $conn->prepare("SELECT stock, is_active FROM products WHERE product_id = ?");
                $stmt->bind_param("i", $targetProductId);
                $stmt->execute();
                $prodRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $conn->close();

                if (!$prodRow || !$prodRow['is_active']) {
                    $response['message'] = 'Product is no longer available.';
                } else {
                    $otherQty = 0;
                    foreach ($_SESSION['cart'] as $k => $existingItem) {
                        if ($k !== $cartKey && (int)($existingItem['id'] ?? 0) === $targetProductId) {
                            $otherQty += (int)($existingItem['quantity'] ?? 0);
                        }
                    }
                    if ($otherQty + $quantity > (int)$prodRow['stock']) {
                        $response['message'] = 'Requested quantity exceeds available stock (' . (int)$prodRow['stock'] . ').';
                    } else {
                        $_SESSION['cart'][$cartKey]['quantity'] = $quantity;

                        $response = [
                            'status' => 'success',
                            'message' => 'Cart quantity updated.'
                        ];
                    }
                }
            } else {
                $response['message'] = 'Invalid cart item or quantity.';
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