<?php
require_once __DIR__ . '/functions.php';

$currentUser = getCurrentUser();
$cartCount = getCartCount();
$unreadMessages = isLoggedIn() ? getUnreadMessagesCount($_SESSION['user_id']) : 0;

// Fetch recent order updates, FYP social alerts, and new-order alerts for Admins/Owner
$recentOrderUpdates = isLoggedIn() ? getRecentOrderUpdates($_SESSION['user_id']) : [];
$fypNotifications = isLoggedIn() ? getFypNotifications((int)$_SESSION['user_id']) : [];
$adminOrderNotifications = (isLoggedIn() && isAdmin()) ? getAdminOrderNotifications((int)$_SESSION['user_id']) : [];
$orderNotifications = count($recentOrderUpdates) + count($fypNotifications) + count($adminOrderNotifications);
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
    <link rel="stylesheet" href="<?= $baseUrl ?? '' ?>assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
    <style>
        /* Notification Dropdown Styles */
        .notification-dropdown {
            position: absolute;
            top: 100%;
            right: -50px;
            width: 320px;
            background: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: 8px;
            box-shadow: 0 5px 20px rgba(0,0,0,0.4);
            display: none;
            z-index: 1000;
            margin-top: 15px;
        }
        .notification-dropdown.active { display: block; }
        .notif-header {
            padding: 12px 15px;
            font-weight: 600;
            color: var(--text-main);
            border-bottom: 1px solid var(--border);
            text-transform: uppercase;
            font-size: 0.8rem;
            letter-spacing: 0.5px;
        }
        .notif-body { max-height: 300px; overflow-y: auto; }
        .notif-item {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 12px 15px;
            border-bottom: 1px solid var(--border);
            text-decoration: none;
            transition: background 0.2s;
        }
        .notif-item:hover { background: var(--dark-bg); }
        .notif-item:last-child { border-bottom: none; }
        .notif-icon { font-size: 1.15rem; padding-top: 3px; width: 20px; text-align: center; flex-shrink: 0; }
        .notif-text { flex: 1; min-width: 0; }
        .notif-text p { color: var(--text-main); font-size: 0.85rem; margin: 0 0 4px 0; line-height: 1.4; }
        .notif-text small { color: var(--text-muted); font-size: 0.75rem; }
        .notif-unread-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: var(--gold);
            margin-top: 7px;
            flex-shrink: 0;
        }
        @media (max-width: 900px) {
            .notification-dropdown {
                right: auto;
                left: 50%;
                transform: translateX(-50%);
            }
        }
    </style>
</head>
<body data-base-url="<?= htmlspecialchars($baseUrl ?? '', ENT_QUOTES, 'UTF-8') ?>">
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
                <li><a href="<?= $baseUrl ?? '' ?>fyp.php"><i class="fas fa-compass"></i> FYP</a></li>

                <?php if (isLoggedIn()): ?>

                    <li>
                        <a href="<?= $baseUrl ?? '' ?>messages.php">
                            <i class="fas fa-comments"></i> Messages
                            <?php if ($unreadMessages > 0): ?>
                                <span class="badge"><?= $unreadMessages ?></span>
                            <?php endif; ?>
                        </a>
                    </li>

                    <li class="notification-dropdown-wrapper" style="position: relative;">
                        <a href="#" id="notificationBell" title="Notifications">
                            <i class="fas fa-bell" style="<?= $orderNotifications > 0 ? 'color: var(--gold);' : '' ?>"></i>
                            <?php if ($orderNotifications > 0): ?>
                                <span class="badge" style="background: var(--gold); color: #000;"><?= $orderNotifications ?></span>
                            <?php endif; ?>
                        </a>

                        <div class="notification-dropdown" id="notificationMenu">
                            <div class="notif-header" style="display:flex; justify-content:space-between; align-items:center;">
                                <span>Notifications</span>
                                <?php if ($orderNotifications > 0): ?>
                                    <?php
                                    if (isAdmin() && !empty($adminOrderNotifications)) {
                                        $markAllHref = ($baseUrl ?? '') . 'admin/orders.php?read_notif=all';
                                    } elseif (!empty($recentOrderUpdates)) {
                                        $markAllHref = ($baseUrl ?? '') . 'profile.php?read_notif=all#order-history';
                                    } else {
                                        $markAllHref = ($baseUrl ?? '') . 'fyp.php?read_fyp_notif=all';
                                    }
                                    ?>
                                    <a href="<?= htmlspecialchars($markAllHref, ENT_QUOTES, 'UTF-8') ?>" style="font-size:0.72rem; color:var(--primary); text-transform:none; letter-spacing:0;">
                                        Mark all read
                                    </a>
                                <?php endif; ?>
                            </div>
                            <div class="notif-body">
                                <?php if (empty($adminOrderNotifications) && empty($recentOrderUpdates) && empty($fypNotifications)): ?>
                                    <div class="notif-item" style="text-align:center; color: var(--text-muted); justify-content: center;">
                                        No new notifications.
                                    </div>
                                <?php else: ?>
                                    <?php if (isAdmin()): ?>
                                        <?php foreach ($adminOrderNotifications as $adminNotif): ?>
                                            <a href="<?= $baseUrl ?? '' ?>admin/orders.php?read_notif=<?= (int)$adminNotif['notification_id'] ?>&highlight=<?= (int)$adminNotif['order_id'] ?>#order-<?= (int)$adminNotif['order_id'] ?>" class="notif-item">
                                                <div class="notif-icon">
                                                    <i class="fas fa-bag-shopping" style="color: var(--gold);"></i>
                                                </div>
                                                <div class="notif-text">
                                                    <p>
                                                        <strong>New Order</strong> (<?= htmlspecialchars($adminNotif['order_number'], ENT_QUOTES, 'UTF-8') ?>):
                                                        <?= htmlspecialchars($adminNotif['message'], ENT_QUOTES, 'UTF-8') ?>
                                                    </p>
                                                    <small><?= date('M d, Y g:ia', strtotime($adminNotif['created_at'])) ?></small>
                                                </div>
                                                <span class="notif-unread-dot" aria-label="Unread"></span>
                                            </a>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <?php foreach ($recentOrderUpdates as $update): ?>
                                        <a href="<?= $baseUrl ?? '' ?>profile.php?read_notif=<?= (int)$update['order_id'] ?>#order-<?= (int)$update['order_id'] ?>" class="notif-item">
                                            <div class="notif-icon">
                                                <?php if ($update['status'] === 'processing'): ?>
                                                    <i class="fas fa-blender" style="color: #3498DB;"></i>
                                                <?php elseif ($update['status'] === 'delivered'): ?>
                                                    <i class="fas fa-check-circle" style="color: var(--success);"></i>
                                                <?php elseif ($update['status'] === 'cancelled'): ?>
                                                    <i class="fas fa-times-circle" style="color: var(--error);"></i>
                                                <?php endif; ?>
                                            </div>
                                            <div class="notif-text">
                                                <p>
                                                    <?php if ($update['status'] === 'processing'): ?>
                                                        Order <strong><?= htmlspecialchars($update['order_number'], ENT_QUOTES, 'UTF-8') ?></strong> is now being <strong>processed</strong>.
                                                    <?php elseif ($update['status'] === 'delivered'): ?>
                                                        Order <strong><?= htmlspecialchars($update['order_number'], ENT_QUOTES, 'UTF-8') ?></strong> has been <strong>delivered</strong>.
                                                    <?php elseif ($update['status'] === 'cancelled'): ?>
                                                        Order <strong><?= htmlspecialchars($update['order_number'], ENT_QUOTES, 'UTF-8') ?></strong> has been <strong>cancelled</strong>.
                                                    <?php endif; ?>
                                                </p>
                                                <small>Order placed <?= date('M d, Y g:ia', strtotime($update['created_at'])) ?></small>
                                            </div>
                                            <span class="notif-unread-dot" aria-label="Unread"></span>
                                        </a>
                                    <?php endforeach; ?>
                                    <?php foreach ($fypNotifications as $fypNotif): ?>
                                        <?php
                                        $fypTargetParams = 'read_fyp_notif=' . (int)$fypNotif['notification_id']
                                            . '&highlight_post=' . (int)$fypNotif['post_id'];
                                        $fypFragment = '#post-' . (int)$fypNotif['post_id'];
                                        if (!empty($fypNotif['comment_id'])) {
                                            $fypTargetParams .= '&highlight_comment=' . (int)$fypNotif['comment_id'];
                                            $fypFragment = '#comment-' . (int)$fypNotif['comment_id'];
                                        }
                                        ?>
                                        <a href="<?= $baseUrl ?? '' ?>fyp.php?<?= htmlspecialchars($fypTargetParams, ENT_QUOTES, 'UTF-8') . $fypFragment ?>" class="notif-item">
                                            <div class="notif-icon">
                                                <?php if ($fypNotif['notification_type'] === 'post_like'): ?>
                                                    <i class="fas fa-heart" style="color: var(--error);"></i>
                                                <?php elseif ($fypNotif['notification_type'] === 'comment_reply'): ?>
                                                    <i class="fas fa-reply" style="color: #3498DB;"></i>
                                                <?php else: ?>
                                                    <i class="fas fa-comment" style="color: var(--primary);"></i>
                                                <?php endif; ?>
                                            </div>
                                            <div class="notif-text">
                                                <p><?= htmlspecialchars($fypNotif['message'], ENT_QUOTES, 'UTF-8') ?></p>
                                                <small><?= date('M d, Y g:ia', strtotime($fypNotif['created_at'])) ?></small>
                                            </div>
                                            <span class="notif-unread-dot" aria-label="Unread"></span>
                                        </a>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </li>

                    <li>
                        <a href="<?= $baseUrl ?? '' ?>profile.php" class="nav-profile">
                            <img src="<?= sanitize(getUserAvatar($currentUser['profile_image'] ?? '', $baseUrl ?? '')) ?>"
                                 alt="Profile"
                                 class="nav-avatar"
                                 onerror="this.onerror=null;this.src='<?= $baseUrl ?? '' ?>assets/default.png'">
                            <?= sanitize($currentUser['first_name']) ?>
                        </a>
                    </li>

                    <?php if (isAdmin()): ?>
                        <li>
                            <a href="<?= $baseUrl ?? '' ?>admin/index.php" class="admin-link">
                                <i class="fas fa-shield-halved"></i> Admin
                            </a>
                        </li>
                    <?php endif; ?>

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

    <a href="#" class="cart-toggle" id="cartToggleBtn">
        <i class="fas fa-shopping-cart"></i>
        <span class="cart-count" id="sideCartCount"><?= $cartCount ?></span>
    </a>

    <div class="cart-overlay" id="cartOverlay"></div>

    <div class="cart-sidebar" id="cartSidebar">
        <div class="cart-sidebar-header">
            <h2>Your Order</h2>
            <button id="closeCartBtn" class="close-cart-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <div class="cart-sidebar-items" id="sideCartItems">
            <div class="loading-cart">
                <i class="fas fa-spinner fa-spin"></i> Loading...
            </div>
        </div>

        <div class="cart-sidebar-footer">
            <div class="cart-sidebar-total">
                <span>Total:</span>
                <span id="sideCartTotal">₱0.00</span>
            </div>
            <a href="<?= $baseUrl ?? '' ?>checkout.php" class="btn-primary large" style="display:block; text-align:center;">Checkout</a>
        </div>
    </div>

    <script src="<?= $baseUrl ?? '' ?>assets/js/cart.js?v=<?= @filemtime(__DIR__ . '/../assets/js/cart.js') ?: 1 ?>"></script>
    <script src="<?= $baseUrl ?? '' ?>assets/js/session-guard.js?v=<?= @filemtime(__DIR__ . '/../assets/js/session-guard.js') ?: 1 ?>"></script>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const bell = document.getElementById('notificationBell');
        const menu = document.getElementById('notificationMenu');
        const badge = bell ? bell.querySelector('.badge') : null;

        if (bell && menu) {
            bell.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                
                // Toggle the dropdown menu
                menu.classList.toggle('active');
            });

            document.addEventListener('click', function(e) {
                if (!menu.contains(e.target) && e.target !== bell) {
                    menu.classList.remove('active');
                }
            });
        }
    });
    </script>

    <?php endif; ?>