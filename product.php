<?php
require_once 'includes/functions.php';
requireLogin();

$productId = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);

if (!$productId || $productId <= 0) {
    header('Location: menu.php');
    exit();
}

$pageTitle = 'Product Details';
$baseUrl = '';

$conn = getConnection();

// Fetch active product
$stmt = $conn->prepare(
    "SELECT * FROM products WHERE product_id = ? AND is_active = 1"
);
$stmt->bind_param("i", $productId);
$stmt->execute();
$product = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$product) {
    $conn->close();
    header('Location: menu.php');
    exit();
}

// Fetch available toppings
$toppings = $conn->query("SELECT * FROM toppings");

$allowedReviewFilters = ['all', 'mine', 'others'];
$reviewFilter = $_POST['review_filter'] ?? $_GET['review_filter'] ?? 'all';
if (!in_array($reviewFilter, $allowedReviewFilters, true)) {
    $reviewFilter = 'all';
}

// Handle review submission
$reviewMessage = $_SESSION['product_review_msg'] ?? '';
unset($_SESSION['product_review_msg']);
$submittedReviewText = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {

    if (!verifyCsrfToken()) {
        $reviewMessage = 'Invalid request. Please refresh the page and try again.';
    } else {
        $rating = filter_var(
            $_POST['rating'] ?? 0,
            FILTER_VALIDATE_INT
        );

        $submittedReviewText = trim($_POST['review_text'] ?? '');

        if ($rating === false || $rating < 1 || $rating > 5) {
            $reviewMessage = 'Please select a valid rating between 1 and 5.';
        } elseif (strlen($submittedReviewText) > 1000) {
            $reviewMessage = 'Your review must not exceed 1000 characters.';
        } else {
            $revUserId = (int)$_SESSION['user_id'];
            $chkRev = $conn->prepare("SELECT review_id FROM reviews WHERE product_id = ? AND user_id = ? LIMIT 1");
            $chkRev->bind_param("ii", $productId, $revUserId);
            $chkRev->execute();
            $existingReview = $chkRev->get_result()->fetch_assoc();
            $chkRev->close();

            if ($existingReview) {
                $existingReviewId = (int)$existingReview['review_id'];
                $stmt = $conn->prepare("
                    UPDATE reviews
                    SET rating = ?, review_text = ?
                    WHERE review_id = ? AND product_id = ? AND user_id = ?
                ");
                $stmt->bind_param("isiii", $rating, $submittedReviewText, $existingReviewId, $productId, $revUserId);
            } else {
                $reviewCode = allocateReferenceCode($conn, 'reviews');
                $stmt = $conn->prepare("
                    INSERT INTO reviews (review_code, product_id, user_id, rating, review_text)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $stmt->bind_param("siiis", $reviewCode, $productId, $revUserId, $rating, $submittedReviewText);
            }

            if ($stmt->execute()) {
                // Keep product rating aggregates in sync even on hosts without DB triggers (e.g. InfinityFree)
                $syncStmt = $conn->prepare("
                    UPDATE products
                    SET
                        average_rating = COALESCE((SELECT AVG(rating) FROM reviews WHERE product_id = ?), 0),
                        total_reviews = (SELECT COUNT(*) FROM reviews WHERE product_id = ?)
                    WHERE product_id = ?
                ");
                $syncStmt->bind_param("iii", $productId, $productId, $productId);
                $syncStmt->execute();
                $syncStmt->close();

                $stmt->close();
                $conn->close();

                $_SESSION['product_review_msg'] = 'Thank you for your review!';
                header('Location: product.php?id=' . (int)$productId . '&review_filter=' . urlencode($reviewFilter) . '#reviews');
                exit();
            } else {
                $reviewMessage = 'Unable to submit your review. Please try again.';
            }

            $stmt->close();
        }
    }
}

// Fetch product reviews with allowlisted filter
$currentUserId = (int)$_SESSION['user_id'];
if ($reviewFilter === 'mine') {
    $stmt = $conn->prepare("
        SELECT r.*, u.first_name, u.last_name
        FROM reviews r
        JOIN users u ON r.user_id = u.user_id
        WHERE r.product_id = ? AND r.user_id = ?
        ORDER BY r.created_at DESC
    ");
    $stmt->bind_param("ii", $productId, $currentUserId);
} elseif ($reviewFilter === 'others') {
    $stmt = $conn->prepare("
        SELECT r.*, u.first_name, u.last_name
        FROM reviews r
        JOIN users u ON r.user_id = u.user_id
        WHERE r.product_id = ? AND r.user_id != ?
        ORDER BY r.created_at DESC
    ");
    $stmt->bind_param("ii", $productId, $currentUserId);
} else {
    $stmt = $conn->prepare("
        SELECT r.*, u.first_name, u.last_name
        FROM reviews r
        JOIN users u ON r.user_id = u.user_id
        WHERE r.product_id = ?
        ORDER BY r.created_at DESC
    ");
    $stmt->bind_param("i", $productId);
}

$stmt->execute();
$reviews = $stmt->get_result();
$stmt->close();

// Fetch current user's review
$stmt = $conn->prepare("
    SELECT * FROM reviews
    WHERE product_id = ? AND user_id = ?
");

$stmt->bind_param("ii", $productId, $_SESSION['user_id']);
$stmt->execute();
$userReview = $stmt->get_result()->fetch_assoc();
$stmt->close();

$conn->close();

include 'includes/header.php';
?>

<div class="product-detail-container">

    <div class="product-detail">

        <div class="product-detail-image">
            <img src="<?= getProductImage($product['image_url']) ?>"
                 alt="<?= sanitize($product['product_name']) ?>">
        </div>

        <div class="product-detail-info">

            <h1><?= sanitize($product['product_name']) ?></h1>

            <div class="rating large">
                <?= getStarRating($product['average_rating']) ?>

                <span>
                    <?= number_format((float) $product['average_rating'], 1) ?>
                    (<?= (int) $product['total_reviews'] ?> reviews)
                </span>
            </div>

            <p class="description">
                <?= sanitize($product['description']) ?>
            </p>

            <p class="price large">
                <?= formatPrice($product['price']) ?>
            </p>

            <p class="stock-indicator" style="margin-bottom: 18px; font-size: 0.9rem; color: <?= (int)$product['stock'] > 0 ? 'var(--success)' : 'var(--error)' ?>;">
                <i class="fas <?= (int)$product['stock'] > 0 ? 'fa-check-circle' : 'fa-times-circle' ?>"></i>
                <?= (int)$product['stock'] > 0 ? 'In Stock (' . (int)$product['stock'] . ' available)' : 'Currently Out of Stock' ?>
            </p>

            <!-- Add to Cart Form -->
            <form method="POST"
                  action="cart.php"
                  class="add-cart-form"
                  id="addToCartForm">

                <?= csrfField() ?>

                <input type="hidden" name="is_ajax" value="1">
                <input type="hidden" name="action" value="add">

                <input type="hidden"
                       name="product_id"
                       value="<?= (int) $product['product_id'] ?>">

                <!-- Drink Customization -->
                <div class="customization-box">

                    <h3>Customize Your Drink</h3>

                    <div class="toppings-list">

                        <?php while ($topping = $toppings->fetch_assoc()): ?>

                            <label class="topping-label">

                                <input type="checkbox"
                                       name="toppings[]"
                                       value="<?= (int) $topping['topping_id'] ?>"
                                       data-price="<?= (float) $topping['price'] ?>">

                                <span class="topping-name">
                                    <?= sanitize($topping['topping_name']) ?>
                                </span>

                                <span class="topping-price">
                                    +<?= formatPrice($topping['price']) ?>
                                </span>

                            </label>

                        <?php endwhile; ?>

                    </div>

                </div>

                <?php if ((int)$product['stock'] > 0): ?>
                <?php $productMaxQty = min(99, (int)$product['stock']); ?>
                <div class="product-qty-row">
                    <label for="productQtyInput">Quantity:</label>
                    <div class="side-qty-controls product-qty-controls" data-max="<?= $productMaxQty ?>">
                        <button type="button" class="side-qty-btn" id="prodQtyMinus" aria-label="Decrease quantity">&minus;</button>
                        <input type="text" inputmode="numeric" pattern="[0-9]*" id="productQtyInput" name="quantity" class="side-qty-input" value="1" aria-label="Quantity">
                        <button type="button" class="side-qty-btn" id="prodQtyPlus" aria-label="Increase quantity">+</button>
                    </div>
                </div>
                <button type="submit" class="btn-add large">
                    Add to Cart
                </button>
                <?php else: ?>
                <button type="button" class="btn-add large btn-out-of-stock" disabled>
                    Out of Stock
                </button>
                <?php endif; ?>

            </form>

        </div>

    </div>

    <!-- Reviews -->
    <div class="review-section" id="reviews">

        <h2>Customer Reviews</h2>

        <?php if ($reviewMessage): ?>
            <div class="alert alert-success">
                <?= sanitize($reviewMessage) ?>
            </div>
        <?php endif; ?>

        <div class="review-form-container">

            <h3>
                <?= $userReview ? 'Update Your Review' : 'Write a Review' ?>
            </h3>

            <form method="POST" action="product.php?id=<?= (int)$productId ?>&review_filter=<?= urlencode($reviewFilter) ?>#reviews" class="review-form">

                <?= csrfField() ?>
                <input type="hidden" name="review_filter" value="<?= sanitize($reviewFilter) ?>">

                <div class="rating-input">

                    <label>Your Rating:</label>

                    <div class="stars">

                        <?php for ($i = 5; $i >= 1; $i--): ?>

                            <input type="radio"
                                   name="rating"
                                   value="<?= $i ?>"
                                   id="star<?= $i ?>"
                                   <?= (
                                       $userReview &&
                                       $userReview['rating'] == $i
                                   ) ? 'checked' : '' ?>
                                   required>

                            <label for="star<?= $i ?>">
                                <i class="fas fa-star"></i>
                            </label>

                        <?php endfor; ?>

                    </div>

                </div>

                <div class="form-group">

                    <textarea name="review_text"
                              placeholder="Share your experience..."
                              rows="4"
                              maxlength="1000"><?= sanitize(
                                  $submittedReviewText !== ''
                                      ? $submittedReviewText
                                      : ($userReview['review_text'] ?? '')
                              ) ?></textarea>

                </div>

                <button type="submit"
                        name="submit_review"
                        class="btn-submit">
                    Submit Review
                </button>

            </form>

        </div>

        <div class="review-filter-bar" role="navigation" aria-label="Filter product reviews">
            <span class="review-filter-label">Filter reviews:</span>
            <a href="product.php?id=<?= (int)$productId ?>&review_filter=all#reviews"
               class="review-filter-pill <?= $reviewFilter === 'all' ? 'active' : '' ?>">All</a>
            <a href="product.php?id=<?= (int)$productId ?>&review_filter=mine#reviews"
               class="review-filter-pill <?= $reviewFilter === 'mine' ? 'active' : '' ?>">My review</a>
            <a href="product.php?id=<?= (int)$productId ?>&review_filter=others#reviews"
               class="review-filter-pill <?= $reviewFilter === 'others' ? 'active' : '' ?>">Others</a>
        </div>

        <!-- Reviews List -->
        <div class="reviews-list">

            <?php if ($reviews->num_rows === 0): ?>

                <p class="no-reviews">
                    <?php if ($reviewFilter === 'mine'): ?>
                        You haven't reviewed this product yet.
                    <?php elseif ($reviewFilter === 'others'): ?>
                        No reviews from other customers yet.
                    <?php else: ?>
                        No reviews yet. Be the first to review!
                    <?php endif; ?>
                </p>

            <?php else: ?>

                <?php while ($review = $reviews->fetch_assoc()): ?>

                    <div class="review-item">

                        <div class="review-header">

                            <div class="reviewer-info">

                                <i class="fas fa-user-circle"></i>

                                <span class="reviewer-name">
                                    <?= sanitize(
                                        $review['first_name'] . ' ' .
                                        $review['last_name']
                                    ) ?>
                                </span>

                            </div>

                            <div class="review-rating">
                                <?= getStarRating($review['rating']) ?>
                            </div>

                        </div>

                        <p class="review-text">
                            <?= sanitize($review['review_text']) ?>
                        </p>

                        <p class="review-date">
                            <?= date(
                                'M d, Y',
                                strtotime($review['created_at'])
                            ) ?>
                        </p>

                    </div>

                <?php endwhile; ?>

            <?php endif; ?>

        </div>

    </div>

</div>

<!-- AJAX Add to Cart -->
<script>
(function() {
    const prodQtyInput = document.getElementById('productQtyInput');
    const prodQtyMinus = document.getElementById('prodQtyMinus');
    const prodQtyPlus = document.getElementById('prodQtyPlus');
    const prodQtyBox = document.querySelector('.product-qty-controls');
    const prodMaxQty = prodQtyBox ? (parseInt(prodQtyBox.dataset.max || '99', 10) || 99) : 99;

    function clampProductQty(val) {
        const cleaned = String(val || '').trim();
        if (!/^\d+$/.test(cleaned)) return 1;
        const n = parseInt(cleaned, 10);
        if (n < 1) return 1;
        return Math.min(prodMaxQty, n);
    }

    if (prodQtyInput && prodQtyMinus && prodQtyPlus) {
        prodQtyMinus.addEventListener('click', function() {
            const cur = clampProductQty(prodQtyInput.value);
            prodQtyInput.value = String(Math.max(1, cur - 1));
        });
        prodQtyPlus.addEventListener('click', function() {
            const cur = clampProductQty(prodQtyInput.value);
            if (cur >= prodMaxQty) {
                if (window.SipCart && window.SipCart.showToast) {
                    window.SipCart.showToast('Only ' + prodMaxQty + ' left in stock.', true);
                }
                prodQtyInput.value = String(prodMaxQty);
                return;
            }
            prodQtyInput.value = String(cur + 1);
        });
        prodQtyInput.addEventListener('blur', function() {
            prodQtyInput.value = String(clampProductQty(prodQtyInput.value));
        });
    }
})();

document.getElementById('addToCartForm').addEventListener('submit', function(e) {
    e.preventDefault();

    const form = e.target;
    const qtyInput = document.getElementById('productQtyInput');
    if (qtyInput) {
        const trimmed = qtyInput.value.trim();
        if (!/^\d+$/.test(trimmed) || parseInt(trimmed, 10) < 1) {
            if (window.SipCart && window.SipCart.showToast) {
                window.SipCart.showToast('Please enter a valid quantity (minimum 1).', true);
            } else {
                alert('Please enter a valid quantity (minimum 1).');
            }
            qtyInput.value = '1';
            return;
        }
    }

    const formData = new FormData(form);
    const submitBtn = form.querySelector('button[type="submit"]');
    const originalText = submitBtn.textContent;

    submitBtn.textContent = 'Adding...';
    submitBtn.disabled = true;

    fetch('cart.php', {
        method: 'POST',
        body: formData
    })
    .then(async response => {
        const data = await response.json().catch(() => null);
        if ((response.status === 401 || response.status === 403) && data && data.redirect) {
            window.location.href = data.redirect;
            return null;
        }
        if (!response.ok || !data) {
            throw new Error((data && data.message) || 'Request failed.');
        }

        return data;
    })
    .then(data => {
        if (!data) return;
        if (data.status !== 'success') {
            throw new Error(data.message || 'Unable to add item to cart.');
        }

        if (window.SipCart && typeof window.SipCart.refreshSidebar === 'function') {
            return window.SipCart.refreshSidebar(true);
        }

        const cartSidebar = document.getElementById('cartSidebar');
        const cartOverlay = document.getElementById('cartOverlay');

        if (cartSidebar) {
            cartSidebar.classList.add('active');
        }

        if (cartOverlay) {
            cartOverlay.classList.add('active');
        }

        // Fallback sidebar refresh
        return fetch('cart-ajax.php?action=get_cart')
            .then(response => {
                if (!response.ok) {
                    throw new Error('Failed to refresh cart.');
                }

                return response.text();
            })
            .then(html => {
                const cartItems = document.getElementById('sideCartItems');

                if (cartItems) {
                    cartItems.innerHTML = html;
                }

                return fetch('cart-ajax.php?action=get_total');
            })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Failed to refresh cart total.');
                }

                return response.json();
            })
            .then(totalData => {
                const totalElement = document.getElementById('sideCartTotal');
                const countElement = document.getElementById('sideCartCount');

                if (totalElement) {
                    totalElement.textContent = totalData.total;
                }

                if (countElement) {
                    countElement.textContent = totalData.count;
                }
            });
    })
    .catch(error => {
        console.error('Add to cart error:', error);
        if (window.SipCart && typeof window.SipCart.showToast === 'function') {
            window.SipCart.showToast(error.message || 'Failed to add to cart. Please try again.', true);
        } else {
            alert(error.message || 'Failed to add to cart. Please try again.');
        }
    })
    .finally(() => {
        submitBtn.textContent = originalText;
        submitBtn.disabled = false;
    });
});
</script>

<?php include 'includes/footer.php'; ?>