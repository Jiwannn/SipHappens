<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Checkout';
$baseUrl = '';
$conn = getConnection();

$cart = $_SESSION['cart'] ?? [];
$subtotal = 0;

// Fallback for old cart items without toppings
foreach ($cart as $key => $item) {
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

// Pre-fill user data
$currentUser = getCurrentUser();
$defaultFirstName = $currentUser['first_name'];
$defaultLastName = $currentUser['last_name'];
$defaultEmail = $currentUser['email'];

$error = '';
$success = false;
$placedOrderNumber = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $firstName = sanitize($_POST['first_name'] ?? '');
    $lastName = sanitize($_POST['last_name'] ?? '');
    $email = sanitize($_POST['email'] ?? '');
    $phone = sanitize($_POST['phone'] ?? '');
    $address = sanitize($_POST['address'] ?? '');
    $city = sanitize($_POST['city'] ?? '');
    $zip = sanitize($_POST['zip'] ?? '');
    $notes = sanitize($_POST['notes'] ?? '');
    $paymentMethod = $_POST['payment_method'] ?? '';

    $fullAddress = "$address, $city $zip";

    if (empty($cart)) {
        $error = 'Your cart is empty.';
    } 
    elseif (empty($firstName) || empty($lastName) || empty($email) || empty($phone) || empty($address) || empty($city) || empty($zip)) {
        $error = 'Please fill in all required fields.';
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
    elseif (!preg_match('/^[0-9]{4}$/', $zip)) {
        $error = 'Please enter a valid 4-digit ZIP code.';
    }
    elseif (empty($paymentMethod) || !in_array($paymentMethod, ['gcash', 'cod'])) {
        $error = 'Please select a valid payment method.';
    } 
    else {
        $scamDetected = false;
        $serverSubtotal = 0;

        foreach ($cart as $item) {
            $pid = $item['id'];
            $qty = $item['quantity'];

            $stmt = $conn->prepare("SELECT price, stock, is_active FROM products WHERE product_id = ?");
            $stmt->bind_param("i", $pid);
            $stmt->execute();
            $dbProduct = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$dbProduct || $dbProduct['is_active'] == 0) {
                $error = "One of the items in your cart is no longer available.";
                $scamDetected = true;
                break;
            }
            if ($dbProduct['stock'] < $qty) {
                $error = "Sorry, not enough stock for " . sanitize($item['name']) . ". Available: " . $dbProduct['stock'];
                $scamDetected = true;
                break;
            }

            $trueItemPrice = $dbProduct['price'] + (isset($item['toppings_price']) ? $item['toppings_price'] : 0);
            $serverSubtotal += $trueItemPrice * $qty;
        }

        if (!$scamDetected) {
            $serverTax = $serverSubtotal * 0.12;
            $serverTotal = $serverSubtotal + $serverTax;

            if (abs($total - $serverTotal) > 0.01) {
                $error = 'Security Warning: Price mismatch detected. Please refresh your cart.';
                $scamDetected = true;
            }
        }

        if (!$scamDetected) {
            $conn->begin_transaction();
            try {
                $orderNumber = generateOrderNumber();

                $stmt = $conn->prepare("INSERT INTO orders (user_id, order_number, total_amount, payment_method, delivery_address, contact_phone, delivery_notes) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("isdssss", $_SESSION['user_id'], $orderNumber, $serverTotal, $paymentMethod, $fullAddress, $phone, $notes);
                $stmt->execute();
                $orderId = $stmt->insert_id;
                $stmt->close();

                $stmt = $conn->prepare("INSERT INTO order_items (order_id, product_id, quantity, unit_price, subtotal, toppings_text, toppings_price) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmtStock = $conn->prepare("UPDATE products SET stock = stock - ? WHERE product_id = ?");

                foreach ($cart as $item) {
                    $qty = $item['quantity'];
                    $toppingsPrice = isset($item['toppings_price']) ? $item['toppings_price'] : 0;
                    $itemSubtotal = ($item['price'] + $toppingsPrice) * $qty;

                    $stmt->bind_param("iiiddsd", $orderId, $item['id'], $qty, $item['price'], $itemSubtotal, $item['toppings_text'], $toppingsPrice);
                    $stmt->execute();

                    $stmtStock->bind_param("ii", $qty, $item['id']);
                    $stmtStock->execute();
                }
                $stmt->close();
                $stmtStock->close();

                $conn->commit();
                $_SESSION['cart'] = [];
                $success = true;
                $placedOrderNumber = $orderNumber;
            } catch (Exception $e) {
                $conn->rollback();
                $error = 'Order failed: ' . $e->getMessage();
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
            <p>Order Number: <strong><?= sanitize($placedOrderNumber) ?></strong></p>
            <p>Thank you for your purchase!</p>
            <a href="menu.php" class="btn-primary">Continue Shopping</a>
        </div>
    <?php else: ?>
        <h1>Checkout</h1>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= $error ?></div>
        <?php endif; ?>

        <div class="checkout-grid">
            <div class="checkout-form-section">
                <h2>Delivery Information</h2>
                <form method="POST" class="checkout-form">
                    
                    <h3>Personal Details</h3>
                    <div class="form-row">
                        <div class="form-group">
                            <input type="text" name="first_name" id="first_name" value="<?= sanitize($defaultFirstName) ?>" placeholder=" " required>
                            <label for="first_name">First Name</label>
                        </div>
                        <div class="form-group">
                            <input type="text" name="last_name" id="last_name" value="<?= sanitize($defaultLastName) ?>" placeholder=" " required>
                            <label for="last_name">Last Name</label>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <input type="email" name="email" id="email" value="<?= sanitize($defaultEmail) ?>" placeholder=" " required>
                            <label for="email">Email Address</label>
                        </div>
                        <div class="form-group">
                            <input type="tel" name="phone" id="phone" placeholder=" " required pattern="09[0-9]{9}" title="Please enter a valid 11-digit PH number starting with 09">
                            <label for="phone">Phone Number (09XXXXXXXXX)</label>
                        </div>
                    </div>

                    <h3>Delivery Address</h3>
                    <div class="form-group">
                        <input type="text" name="address" id="address" placeholder="House #, Street, Barangay" required minlength="5">
                        <label for="address">Street Address</label>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <input type="text" name="city" id="city" placeholder=" " required minlength="2">
                            <label for="city">City / Municipality</label>
                        </div>
                        <div class="form-group">
                            <input type="text" name="zip" id="zip" placeholder=" " required pattern="[0-9]{4}" title="Please enter a valid 4-digit ZIP code">
                            <label for="zip">ZIP Code</label>
                        </div>
                    </div>
                    <div class="form-group">
                        <textarea name="notes" id="notes" rows="2" placeholder="e.g. Blue gate, beside 7-Eleven"></textarea>
                        <label for="notes">Delivery Notes / Landmark (Optional)</label>
                    </div>

                    <h3>Payment Method</h3>
                    <div class="payment-options">
                        <label class="payment-option">
                            <input type="radio" name="payment_method" value="gcash" id="payGcash" required>
                            <span><i class="fas fa-mobile-alt"></i> GCash</span>
                        </label>
                        <label class="payment-option">
                            <input type="radio" name="payment_method" value="cod" id="payCod" required>
                            <span><i class="fas fa-money-bill-wave"></i> Cash on Delivery</span>
                        </label>
                    </div>

                    <!-- GCash QR Code Section (Hidden by Default) -->
                    <div class="gcash-qr-section" id="gcashSection" style="display: none;">
                        <div class="qr-container">
                            <h4>Scan to Pay via GCash</h4>
                            <img src="assets/QR.png" alt="GCash QR Code">
                            <p>Account Name: <strong>SipHappens</strong></p>
                            <p>Number: <strong>0908 818 4444</strong></p>
                            <small>Please take a screenshot of your payment and send it to our page for verification.</small>
                        </div>
                    </div>

                    <button type="submit" class="btn-primary large">Place Order - <?= formatPrice($total) ?></button>
                </form>
            </div>

            <div class="order-summary-section">
                <h2>Order Summary</h2>
                <div class="order-items">
                    <?php foreach ($cart as $item): ?>
                    <div class="order-item">
                        <div>
                            <span><?= sanitize($item['name']) ?> x<?= $item['quantity'] ?></span>
                            <?php if ($item['toppings_price'] > 0): ?>
                                <br><small style="color: var(--primary);">+ <?= sanitize($item['toppings_text']) ?></small>
                            <?php endif; ?>
                        </div>
                        <span><?= formatPrice($item['total_item_price'] * $item['quantity']) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="order-totals">
                    <div class="total-row"><span>Subtotal</span><span><?= formatPrice($subtotal) ?></span></div>
                    <div class="total-row"><span>Tax (12%)</span><span><?= formatPrice($tax) ?></span></div>
                    <div class="total-row grand-total"><span>Total</span><span><?= formatPrice($total) ?></span></div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
// Show/Hide GCash QR Code based on payment method selection
document.addEventListener('DOMContentLoaded', function() {
    const gcashRadio = document.getElementById('payGcash');
    const codRadio = document.getElementById('payCod');
    const gcashSection = document.getElementById('gcashSection');

    function toggleGcash() {
        if (gcashRadio.checked) {
            gcashSection.style.display = 'block';
        } else {
            gcashSection.style.display = 'none';
        }
    }

    gcashRadio.addEventListener('change', toggleGcash);
    codRadio.addEventListener('change', toggleGcash);
});
</script>

<?php include 'includes/footer.php'; ?>