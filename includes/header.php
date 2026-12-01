<?php
require_once __DIR__ . '/functions.php';

$currentUser = getCurrentUser();
$cartCount = getCartCount();
$unreadMessages = isLoggedIn() ? getUnreadMessagesCount($_SESSION['user_id']) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SipHappens Coffee - <?= htmlspecialchars($pageTitle ?? 'Premium Coffee', ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.2.1/css/all.min.css">
    <link rel="stylesheet" href="<?= $baseUrl ?? '' ?>assets/css/style.css">
</head>
<body>
    <header>
        <div class="logo">
            <a href="<?= $baseUrl ?? '' ?>index.php">
                <i class="fas fa-mug-hot logo-icon"></i>
            </a>
        </div>

        <nav>
            <ul>
                <li><a href="<?= $baseUrl ?? '' ?>index.php">Home</a></li>
                <li><a href="<?= $baseUrl ?? '' ?>menu.php">Menu</a></li>

                <?php if (isLoggedIn()): ?>
                    <li>
                        <a href="<?= $baseUrl ?? '' ?>messages.php">
                            <i class="fas fa-comments"></i> Messages
                            <?php if ($unreadMessages > 0): ?>
                                <span class="badge"><?= $unreadMessages ?></span>
                            <?php endif; ?>
                        </a>
                    </li>

                    <li>
                        <a href="<?= $baseUrl ?? '' ?>profile.php" class="nav-profile">
                            <img src="assets/<?= sanitize($currentUser['profile_image']) ?>"
                                 alt="Profile"
                                 class="nav-avatar"
                                 onerror="this.src='https://via.placeholder.com/30?text=U'">
                            <?= sanitize($currentUser['first_name']) ?>
                        </a>
                    </li>

                    <li>
                        <form method="POST" action="<?= $baseUrl ?? '' ?>auth/logout.php" style="display:inline;">
                            <?= csrfField() ?>
                            <button type="submit" class="logout-btn" style="background:none; border:none; cursor:pointer; font:inherit; color:inherit;">
                                <i class="fas fa-sign-out-alt"></i> Logout
                            </button>
                        </form>
                    </li>

                <?php else: ?>
                    <li>
                        <a href="<?= $baseUrl ?? '' ?>auth/login.php" class="login-btn">
                            <i class="fas fa-sign-in-alt"></i> Login
                        </a>
                    </li>
                <?php endif; ?>
            </ul>
        </nav>
    </header>

    <?php if (isLoggedIn()): ?>

    <!-- Cart Toggle Button -->
    <a href="#" class="cart-toggle" id="cartToggleBtn">
        <i class="fas fa-shopping-cart"></i>
        <span class="cart-count" id="sideCartCount"><?= $cartCount ?></span>
    </a>

    <!-- Cart Overlay -->
    <div class="cart-overlay" id="cartOverlay"></div>

    <!-- Sliding Cart Sidebar -->
    <div class="cart-sidebar" id="cartSidebar">
        <div class="cart-sidebar-header">
            <h2>Your Order</h2>
            <button id="closeCartBtn" class="close-cart-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <div class="cart-sidebar-items" id="sideCartItems">
            <!-- Items load here via JS -->
            <div class="loading-cart">
                <i class="fas fa-spinner fa-spin"></i> Loading...
            </div>
        </div>

        <div class="cart-sidebar-footer">
            <div class="cart-sidebar-total">
                <span>Total:</span>
                <span id="sideCartTotal">₱0.00</span>
            </div>

            <a href="checkout.php" class="btn-primary large" style="display:block; text-align:center;">
                Checkout
            </a>
        </div>
    </div>

    <!-- Include Cart Script -->
    <script src="<?= $baseUrl ?? '' ?>assets/js/cart.js"></script>

    <?php endif; ?>