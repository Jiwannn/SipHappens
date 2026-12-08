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

// Handle review submission
$reviewMessage = '';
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
            $stmt = $conn->prepare("
                INSERT INTO reviews (product_id, user_id, rating, review_text)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    rating = VALUES(rating),
                    review_text = VALUES(review_text)
            ");

            $stmt->bind_param(
                "iiis",
                $productId,
                $_SESSION['user_id'],
                $rating,
                $submittedReviewText
            );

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

                // Refresh displayed product rating
                $refreshStmt = $conn->prepare("SELECT average_rating, total_reviews FROM products WHERE product_id = ?");
                $refreshStmt->bind_param("i", $productId);
                $refreshStmt->execute();
                $refreshed = $refreshStmt->get_result()->fetch_assoc();
                $refreshStmt->close();
                if ($refreshed) {
                    $product['average_rating'] = $refreshed['average_rating'];
                    $product['total_reviews'] = $refreshed['total_reviews'];
                }

                $reviewMessage = 'Thank you for your review!';
                $submittedReviewText = '';
            } else {
                $reviewMessage = 'Unable to submit your review. Please try again.';
            }

            $stmt->close();
        }
    }
}

// Fetch product reviews
$stmt = $conn->prepare("
    SELECT r.*, u.first_name, u.last_name
    FROM reviews r
    JOIN users u ON r.user_id = u.user_id
    WHERE r.product_id = ?
    ORDER BY r.created_at DESC
");

$stmt->bind_param("i", $productId);
$stmt->execute();
$reviews = $stmt->get_result();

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
    <div class="review-section">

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

            <form method="POST" class="review-form">

                <?= csrfField() ?>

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

        <!-- Reviews List -->
        <div class="reviews-list">

            <?php if ($reviews->num_rows === 0): ?>

                <p class="no-reviews">
                    No reviews yet. Be the first to review!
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
document.getElementById('addToCartForm').addEventListener('submit', function(e) {
    e.preventDefault();

    const form = e.target;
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

        const cartSidebar = document.getElementById('cartSidebar');
        const cartOverlay = document.getElementById('cartOverlay');

        if (cartSidebar) {
            cartSidebar.classList.add('active');
        }

        if (cartOverlay) {
            cartOverlay.classList.add('active');
        }

        // Refresh cart sidebar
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

                // Refresh cart total and item count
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
        alert(error.message || 'Failed to add to cart. Please try again.');
    })
    .finally(() => {
        submitBtn.textContent = originalText;
        submitBtn.disabled = false;
    });
});
</script>

<?php include 'includes/footer.php'; ?>