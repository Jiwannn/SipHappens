<?php
require_once 'includes/functions.php';
requireLogin();

$isAjax = isset($_POST['is_ajax']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $productId = intval($_POST['product_id'] ?? 0);

    if ($action === 'add' && $productId > 0) {
        $conn = getConnection();
        $stmt = $conn->prepare("SELECT * FROM products WHERE product_id = ? AND is_active = 1");
        $stmt->bind_param("i", $productId);
        $stmt->execute();
        $product = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $conn->close();

        if ($product) {
            if (!isset($_SESSION['cart'])) {
                $_SESSION['cart'] = [];
            }

            $toppingsText = "None";
            $toppingsPrice = 0;
            
            if (!empty($_POST['toppings'])) {
                $toppingIds = implode(',', array_map('intval', $_POST['toppings']));
                $conn = getConnection();
                $result = $conn->query("SELECT * FROM toppings WHERE topping_id IN ($toppingIds)");
                $selectedToppings = [];
                while ($row = $result->fetch_assoc()) {
                    $selectedToppings[] = $row['topping_name'];
                    $toppingsPrice += $row['price'];
                }
                $toppingsText = implode(', ', $selectedToppings);
                $conn->close();
            }

            $cartKey = $productId . '_' . md5($toppingsText);

            if (isset($_SESSION['cart'][$cartKey])) {
                $_SESSION['cart'][$cartKey]['quantity']++;
            } else {
                $_SESSION['cart'][$cartKey] = [
                    'id' => $productId,
                    'name' => $product['product_name'],
                    'price' => $product['price'],
                    'toppings_text' => $toppingsText,
                    'toppings_price' => $toppingsPrice,
                    'total_item_price' => $product['price'] + $toppingsPrice,
                    'quantity' => 1
                ];
            }
        }
    } elseif ($action === 'remove' && !empty($_POST['cart_key'])) {
        unset($_SESSION['cart'][$_POST['cart_key']]);
    } elseif ($action === 'update' && !empty($_POST['cart_key'])) {
        $quantity = max(1, intval($_POST['quantity'] ?? 1));
        if (isset($_SESSION['cart'][$_POST['cart_key']])) {
            $_SESSION['cart'][$_POST['cart_key']]['quantity'] = $quantity;
        }
    }
}

// If it's an AJAX request, just return success
if ($isAjax) {
    echo json_encode(['status' => 'success']);
    exit;
}

header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'menu.php'));
exit();
?>