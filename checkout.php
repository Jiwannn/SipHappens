<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Checkout';
$baseUrl = '';
$conn = getConnection();

$cart = getUserCart($conn);

$error = '';
$success = false;
$placedOrderNumber = '';
$placedOrderId = 0;

$subtotal = 0;
$tax = 0;
$total = 0;

$currentUser = getCurrentUser();

$defaultFirstName = $currentUser['first_name'] ?? '';
$defaultLastName = $currentUser['last_name'] ?? '';
$defaultEmail = $currentUser['email'] ?? '';

$firstName = $defaultFirstName;
$lastName = $defaultLastName;
$email = $defaultEmail;
$phone = '';
$address = '';
$city = '';
$zip = '8000';
$notes = '';
$paymentMethod = '';

/*
|--------------------------------------------------------------------------
| Validate and calculate topping prices from the database
|--------------------------------------------------------------------------
*/
function getVerifiedToppings($conn, $toppingsText)
{
    if (empty($toppingsText) || $toppingsText === 'None') {
        return [
            'text' => 'None',
            'price' => 0
        ];
    }

    $toppingNames = explode(', ', $toppingsText);

    $verifiedNames = [];
    $totalPrice = 0;

    foreach ($toppingNames as $name) {
        $name = trim($name);

        if ($name === '') {
            return false;
        }

        $stmt = $conn->prepare(
            "SELECT topping_name, price
             FROM toppings
             WHERE topping_name = ?"
        );

        $stmt->bind_param("s", $name);
        $stmt->execute();

        $result = $stmt->get_result();

        if ($result->num_rows !== 1) {
            $stmt->close();
            return false;
        }

        $topping = $result->fetch_assoc();
        $stmt->close();

        $verifiedNames[] = $topping['topping_name'];
        $totalPrice += (float)$topping['price'];
    }

    return [
        'text' => implode(', ', $verifiedNames),
        'price' => $totalPrice
    ];
}

/*
|--------------------------------------------------------------------------
| Recalculate cart prices using database values
|--------------------------------------------------------------------------
*/
if (!empty($cart) && is_array($cart)) {
    foreach ($cart as $key => $item) {

        if (
            !isset($item['id'], $item['quantity']) ||
            !is_numeric($item['id']) ||
            !is_numeric($item['quantity']) ||
            $item['id'] <= 0 ||
            $item['quantity'] < 1 ||
            $item['quantity'] > 99
        ) {
            $error = 'Your cart contains an invalid item. Please update your cart.';
            break;
        }

        $productId = (int)$item['id'];
        $quantity = (int)$item['quantity'];

        $stmt = $conn->prepare(
            "SELECT product_name, price, stock, is_active
             FROM products
             WHERE product_id = ?"
        );

        $stmt->bind_param("i", $productId);
        $stmt->execute();

        $product = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$product || !$product['is_active']) {
            $error = 'One of the items in your cart is no longer available.';
            break;
        }

        $toppingsText = $item['toppings_text'] ?? 'None';

        $verifiedToppings = getVerifiedToppings(
            $conn,
            $toppingsText
        );

        if ($verifiedToppings === false) {
            $error = 'One of your selected toppings is invalid. Please update your cart.';
            break;
        }

        $productPrice = (float)$product['price'];
        $toppingsPrice = $verifiedToppings['price'];
        $itemTotal = $productPrice + $toppingsPrice;

        // Update session cart with verified information
        $_SESSION['cart'][$key]['name'] = $product['product_name'];
        $_SESSION['cart'][$key]['price'] = $productPrice;
        $_SESSION['cart'][$key]['toppings_text'] = $verifiedToppings['text'];
        $_SESSION['cart'][$key]['toppings_price'] = $toppingsPrice;
        $_SESSION['cart'][$key]['total_item_price'] = $itemTotal;

        $cart[$key]['name'] = $product['product_name'];
        $cart[$key]['price'] = $productPrice;
        $cart[$key]['toppings_text'] = $verifiedToppings['text'];
        $cart[$key]['toppings_price'] = $toppingsPrice;
        $cart[$key]['total_item_price'] = $itemTotal;

        $subtotal += $itemTotal * $quantity;
    }
}

$tax = $subtotal * 0.12;
$total = $subtotal + $tax;

/*
|--------------------------------------------------------------------------
| Process checkout
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Preserve submitted values
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $city = trim($_POST['city'] ?? '');
    $zip = '8000';
    $notes = trim($_POST['notes'] ?? '');
    $paymentMethod = $_POST['payment_method'] ?? '';

    /*
    |--------------------------------------------------------------------------
    | CSRF verification
    |--------------------------------------------------------------------------
    */
    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page and try again.';
    }

    elseif (empty($cart)) {
        $error = 'Your cart is empty.';
    }

    elseif (!empty($error)) {
        // Keep any cart validation errors
    }

    /*
    |--------------------------------------------------------------------------
    | Input validation
    |--------------------------------------------------------------------------
    */
    elseif (
        empty($firstName) ||
        empty($lastName) ||
        empty($email) ||
        empty($phone) ||
        empty($address) ||
        empty($city)
    ) {
        $error = 'Please fill in all required fields.';
    }

    elseif (
        strlen($firstName) > 100 ||
        strlen($lastName) > 100 ||
        strlen($email) > 255 ||
        strlen($phone) > 20 ||
        strlen($address) > 255 ||
        strlen($city) > 100 ||
        strlen($notes) > 500
    ) {
        $error = 'One or more fields are too long.';
    }

    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    }

    elseif (!preg_match('/^09[0-9]{9}$/', $phone)) {
        $error = 'Please enter a valid Philippine phone number (e.g., 09123456789).';
    }

    elseif (strlen($address) < 5 || strlen($city) < 2) {
        $error = 'Please enter a complete and accurate address.';
    }

    elseif (!in_array($paymentMethod, ['gcash', 'cod'], true)) {
        $error = 'Please select a valid payment method.';
    }

    /*
    |--------------------------------------------------------------------------
    | Revalidate cart and process order
    |--------------------------------------------------------------------------
    */
    else {

        $serverSubtotal = 0;
        $verifiedCart = [];

        try {

            // Start transaction before checking stock
            $conn->begin_transaction();

            foreach ($cart as $key => $item) {

                $productId = (int)$item['id'];
                $quantity = (int)$item['quantity'];

                /*
                |--------------------------------------------------------------------------
                | Lock product row to prevent simultaneous stock changes
                |--------------------------------------------------------------------------
                */
                $stmt = $conn->prepare(
                    "SELECT product_name, price, stock, is_active
                     FROM products
                     WHERE product_id = ?
                     FOR UPDATE"
                );

                $stmt->bind_param("i", $productId);
                $stmt->execute();

                $dbProduct = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$dbProduct || !$dbProduct['is_active']) {
                    throw new Exception('One of the items in your cart is no longer available.');
                }

                if ($quantity < 1 || $quantity > 99) {
                    throw new Exception('Invalid item quantity.');
                }

                if ($dbProduct['stock'] < $quantity) {
                    throw new Exception(
                        'Not enough stock for ' .
                        $dbProduct['product_name'] .
                        '. Available: ' .
                        $dbProduct['stock']
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Verify topping prices again
                |--------------------------------------------------------------------------
                */
                $toppingsText = $item['toppings_text'] ?? 'None';

                $verifiedToppings = getVerifiedToppings(
                    $conn,
                    $toppingsText
                );

                if ($verifiedToppings === false) {
                    throw new Exception('One of your selected toppings is invalid.');
                }

                $productPrice = (float)$dbProduct['price'];
                $toppingsPrice = (float)$verifiedToppings['price'];

                $itemUnitPrice = $productPrice + $toppingsPrice;
                $itemSubtotal = $itemUnitPrice * $quantity;

                $serverSubtotal += $itemSubtotal;

                $verifiedCart[] = [
                    'id' => $productId,
                    'name' => $dbProduct['product_name'],
                    'quantity' => $quantity,
                    'price' => $productPrice,
                    'toppings_text' => $verifiedToppings['text'],
                    'toppings_price' => $toppingsPrice,
                    'total_item_price' => $itemUnitPrice,
                    'subtotal' => $itemSubtotal
                ];
            }

            $serverTax = $serverSubtotal * 0.12;
            $serverTotal = $serverSubtotal + $serverTax;

            /*
            |--------------------------------------------------------------------------
            | Create order
            |--------------------------------------------------------------------------
            */
            $orderCode = allocateReferenceCode($conn, 'orders');
            $orderNumber = generateOrderNumber();

            $fullAddress = $address . ', ' . $city . ' ' . $zip;

            $stmt = $conn->prepare(
                "INSERT INTO orders (
                    order_code,
                    user_id,
                    order_number,
                    total_amount,
                    payment_method,
                    delivery_address,
                    contact_phone,
                    delivery_notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $stmt->bind_param(
                "sisdssss",
                $orderCode,
                $_SESSION['user_id'],
                $orderNumber,
                $serverTotal,
                $paymentMethod,
                $fullAddress,
                $phone,
                $notes
            );

            $stmt->execute();

            $orderId = $stmt->insert_id;
            $stmt->close();

            /*
            |--------------------------------------------------------------------------
            | Insert order items and deduct stock
            |--------------------------------------------------------------------------
            */
            $stmt = $conn->prepare(
                "INSERT INTO order_items (
                    order_item_code,
                    order_id,
                    product_id,
                    quantity,
                    unit_price,
                    subtotal,
                    toppings_text,
                    toppings_price
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $stmtStock = $conn->prepare(
                "UPDATE products
                 SET stock = stock - ?
                 WHERE product_id = ?
                 AND stock >= ?"
            );

            foreach ($verifiedCart as $item) {

                $orderItemCode = allocateReferenceCode($conn, 'order_items');
                $qty = $item['quantity'];
                $productId = $item['id'];
                $productPrice = $item['price'];
                $itemSubtotal = $item['subtotal'];
                $toppingsText = $item['toppings_text'];
                $toppingsPrice = $item['toppings_price'];

                $stmt->bind_param(
                    "siiiddsd",
                    $orderItemCode,
                    $orderId,
                    $productId,
                    $qty,
                    $productPrice,
                    $itemSubtotal,
                    $toppingsText,
                    $toppingsPrice
                );

                $stmt->execute();

                // Deduct stock only if sufficient stock remains
                $stmtStock->bind_param(
                    "iii",
                    $qty,
                    $productId,
                    $qty
                );

                $stmtStock->execute();

                if ($stmtStock->affected_rows !== 1) {
                    throw new Exception('Stock changed while processing your order. Please try again.');
                }
            }

            $stmt->close();
            $stmtStock->close();

            // Notify all active Admins & Owner, and clear persisted customer cart atomically with order creation
            createNewOrderAdminNotifications($conn, (int)$orderId, $firstName . ' ' . $lastName);
            clearUserCart($conn, (int)$_SESSION['user_id'], false);

            /*
            |--------------------------------------------------------------------------
            | Commit order
            |--------------------------------------------------------------------------
            */
            $conn->commit();

            $_SESSION['cart'] = [];
            invalidateUserCartCache();

            $success = true;
            $placedOrderNumber = $orderNumber;
            $placedOrderId = (int)$orderId;

        } catch (Throwable $e) {

            if ($conn->errno === 0 || $conn->connect_errno === 0) {
                try {
                    $conn->rollback();
                } catch (Throwable $rollbackError) {
                    // Avoid exposing database details
                }
            }

            // Show expected validation errors, hide unexpected database errors
            if (
                $e->getMessage() === 'One of the items in your cart is no longer available.' ||
                strpos($e->getMessage(), 'Not enough stock for ') === 0 ||
                $e->getMessage() === 'Invalid item quantity.' ||
                $e->getMessage() === 'One of your selected toppings is invalid.' ||
                $e->getMessage() === 'Stock changed while processing your order. Please try again.'
            ) {
                $error = $e->getMessage();
            } else {
                $error = 'Unable to place your order right now. Please try again later.';
            }
        }
    }
}

$conn->close();

include 'includes/header.php';
?>

<div class="checkout-container">

    <?php if ($success): ?>

        <div class="order-success">
            <i class="fas fa-check-circle"></i>
            <h1>Order Confirmed!</h1>
            <p>
                Order Number:
                <strong><?= sanitize($placedOrderNumber) ?></strong>
            </p>
            <p>Thank you for your purchase!</p>
            <div class="order-success-actions">
                <a href="receipt.php?id=<?= (int)$placedOrderId ?>" class="btn-confirm-action btn-confirm-secondary">
                    <i class="fas fa-receipt"></i>
                    <span>View / Print Receipt</span>
                </a>
                <a href="menu.php" class="btn-confirm-action btn-confirm-primary">
                    <i class="fas fa-mug-hot"></i>
                    <span>Continue Shopping</span>
                </a>
            </div>
        </div>

    <?php else: ?>

        <h1>Checkout</h1>

        <?php if ($error): ?>
            <div class="alert alert-error">
                <?= sanitize($error) ?>
            </div>
        <?php endif; ?>

        <?php if (empty($cart)): ?>

            <!-- Cleaned up empty cart state -->
            <div class="empty-cart" style="text-align: center; padding: 50px 20px; background: var(--card-bg); border: 1px solid var(--border); margin-top: 20px;">
                <i class="fas fa-shopping-cart" style="font-size: 4rem; color: var(--text-muted); opacity: 0.3; margin-bottom: 20px; display: block;"></i>
                <p style="font-size: 1.2rem; margin-bottom: 30px; color: var(--text-muted);">Your cart is currently empty.</p>
                <a href="menu.php" class="btn-primary" style="display: inline-block; width: auto; padding: 15px 40px;">
                    <i class="fas fa-mug-hot"></i> Browse Menu
                </a>
            </div>

        <?php else: ?>

            <div class="checkout-grid">

                <div class="checkout-form-section">

                    <h2>Delivery Information</h2>

                    <form method="POST" class="checkout-form">

                        <?= csrfField() ?>

                        <h3>Personal Details</h3>

                        <div class="form-row">

                            <div class="form-group">
                                <input
                                    type="text"
                                    name="first_name"
                                    id="first_name"
                                    value="<?= sanitize($firstName) ?>"
                                    placeholder=" "
                                    maxlength="100"
                                    required
                                >
                                <label for="first_name">First Name</label>
                            </div>

                            <div class="form-group">
                                <input
                                    type="text"
                                    name="last_name"
                                    id="last_name"
                                    value="<?= sanitize($lastName) ?>"
                                    placeholder=" "
                                    maxlength="100"
                                    required
                                >
                                <label for="last_name">Last Name</label>
                            </div>

                        </div>

                        <div class="form-row">

                            <div class="form-group">
                                <input
                                    type="email"
                                    name="email"
                                    id="email"
                                    value="<?= sanitize($email) ?>"
                                    placeholder=" "
                                    maxlength="255"
                                    required
                                >
                                <label for="email">Email Address</label>
                            </div>

                            <div class="form-group">
                                <input
                                    type="tel"
                                    name="phone"
                                    id="phone"
                                    value="<?= sanitize($phone) ?>"
                                    placeholder=" "
                                    required
                                    pattern="09[0-9]{9}"
                                    maxlength="11"
                                    title="Please enter a valid 11-digit PH number starting with 09"
                                >
                                <label for="phone">Phone Number (09XXXXXXXXX)</label>
                            </div>

                        </div>

                        <h3>Delivery Address</h3>

                        <div class="form-group">
                            <input
                                type="text"
                                name="address"
                                id="address"
                                value="<?= sanitize($address) ?>"
                                placeholder="House #, Street, Barangay"
                                required
                                minlength="5"
                                maxlength="255"
                            >
                            <label for="address">Street Address</label>
                        </div>

                        <div class="form-row">

                            <div class="form-group">
                                <input
                                    type="text"
                                    name="city"
                                    id="city"
                                    value="<?= sanitize($city) ?>"
                                    placeholder=" "
                                    required
                                    minlength="2"
                                    maxlength="100"
                                >
                                <label for="city">City / Municipality</label>
                            </div>

                            <div class="form-group">
                                <input
                                    type="text"
                                    id="zip_display"
                                    value="8000 — Davao City"
                                    placeholder=" "
                                    readonly
                                    aria-label="ZIP Code: 8000 — Davao City"
                                    style="opacity: 0.85; cursor: default;"
                                >
                                <label for="zip_display">ZIP Code</label>
                            </div>

                        </div>

                        <div class="form-group">
                            <textarea
                                name="notes"
                                id="notes"
                                rows="2"
                                placeholder="e.g. Blue gate, beside 7-Eleven"
                                maxlength="500"
                            ><?= sanitize($notes) ?></textarea>
                            <label for="notes">Delivery Notes / Landmark (Optional)</label>
                        </div>

                        <h3>Payment Method</h3>

                        <div class="payment-options">

                            <label class="payment-option">
                                <input
                                    type="radio"
                                    name="payment_method"
                                    value="gcash"
                                    id="payGcash"
                                    <?= $paymentMethod === 'gcash' ? 'checked' : '' ?>
                                    required
                                >
                                <span>
                                    <i class="fas fa-mobile-alt"></i>
                                    GCash
                                </span>
                            </label>

                            <label class="payment-option">
                                <input
                                    type="radio"
                                    name="payment_method"
                                    value="cod"
                                    id="payCod"
                                    <?= $paymentMethod === 'cod' ? 'checked' : '' ?>
                                    required
                                >
                                <span>
                                    <i class="fas fa-money-bill-wave"></i>
                                    Cash on Delivery
                                </span>
                            </label>

                        </div>

                        <!-- GCash QR Code Section -->
                        <div
                            class="gcash-qr-section"
                            id="gcashSection"
                            style="display: <?= $paymentMethod === 'gcash' ? 'block' : 'none' ?>;"
                        >

                            <div class="qr-container">
                                <h4>Scan to Pay via GCash</h4>

                                <img
                                    src="assets/QR.png"
                                    alt="GCash QR Code"
                                >

                                <p>
                                    Account Name:
                                    <strong>SipHappens</strong>
                                </p>

                                <p>
                                    Number:
                                    <strong>0908 818 4444</strong>
                                </p>

                                <small>
                                    Please take a screenshot of your payment and send it to our page for verification.
                                </small>
                            </div>

                        </div>

                        <button type="submit" class="btn-primary large">
                            Place Order - <?= formatPrice($total) ?>
                        </button>

                    </form>

                </div>

                <div class="order-summary-section">

                    <h2>Order Summary</h2>

                    <div class="order-items">

                        <?php foreach ($cart as $item): ?>

                            <div class="order-item">

                                <div>

                                    <span>
                                        <?= sanitize($item['name']) ?>
                                        x<?= (int)$item['quantity'] ?>
                                    </span>

                                    <?php if (($item['toppings_price'] ?? 0) > 0): ?>

                                        <br>

                                        <small style="color: var(--primary);">
                                            + <?= sanitize($item['toppings_text']) ?>
                                        </small>

                                    <?php endif; ?>

                                </div>

                                <span>
                                    <?= formatPrice(
                                        $item['total_item_price'] * $item['quantity']
                                    ) ?>
                                </span>

                            </div>

                        <?php endforeach; ?>

                    </div>

                    <div class="order-totals">

                        <div class="total-row">
                            <span>Subtotal</span>
                            <span><?= formatPrice($subtotal) ?></span>
                        </div>

                        <div class="total-row">
                            <span>Tax (12%)</span>
                            <span><?= formatPrice($tax) ?></span>
                        </div>

                        <div class="total-row grand-total">
                            <span>Total</span>
                            <span><?= formatPrice($total) ?></span>
                        </div>

                    </div>

                </div>

            </div>

        <?php endif; ?>

    <?php endif; ?>

</div>

<script>
document.addEventListener('DOMContentLoaded', function() {

    const gcashRadio = document.getElementById('payGcash');
    const codRadio = document.getElementById('payCod');
    const gcashSection = document.getElementById('gcashSection');

    if (!gcashRadio || !codRadio || !gcashSection) {
        return;
    }

    function toggleGcash() {
        gcashSection.style.display = gcashRadio.checked ? 'block' : 'none';
    }

    gcashRadio.addEventListener('change', toggleGcash);
    codRadio.addEventListener('change', toggleGcash);

    toggleGcash();
});
</script>

<?php include 'includes/footer.php'; ?>