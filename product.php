<?php
require_once 'includes/functions.php';
requireLogin();

$productId = intval($_GET['id'] ?? 0);
if ($productId <= 0) {
    header('Location: menu.php');
    exit();
}

$pageTitle = 'Product Details';
$baseUrl = '';
$conn = getConnection();

// Fetch toppings
$toppings = $conn->query("SELECT * FROM toppings");

$reviewMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {
    $rating = intval($_POST['rating'] ?? 0);
    $reviewText = sanitize($_POST['review_text'] ?? '');

    if ($rating >= 1 && $rating <= 5) {
        $stmt = $conn->prepare("
            INSERT INTO reviews (product_id, user_id, rating, review_text)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE rating = VALUES(rating), review_text = VALUES(review_text)
        ");
        $stmt->bind_param("iiis", $productId, $_SESSION['user_id'], $rating, $reviewText);

        if ($stmt->execute()) {
            $reviewMessage = 'Thank you for your review!';
        } else {
            $reviewMessage = 'Error submitting review';
        }
        $stmt->close();
    }
}

$stmt = $conn->prepare("SELECT * FROM products WHERE product_id = ? AND is_active = 1");
$stmt->bind_param("i", $productId);
$stmt->execute();
$product = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$product) {
    header('Location: menu.php');
    exit();
}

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

$stmt = $conn->prepare("SELECT * FROM reviews WHERE product_id = ? AND user_id = ?");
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
            <img src="<?= getProductImage($product['image_url']) ?>" alt="<?= sanitize($product['product_name']) ?>">
        </div>
        <div class="product-detail-info">
            <h1><?= sanitize($product['product_name']) ?></h1>
            <div class="rating large">
                <?= getStarRating($product['average_rating']) ?>
                <span><?= number_format($product['average_rating'], 1) ?> (<?= $product['total_reviews'] ?> reviews)</span>
            </div>
            <p class="description"><?= sanitize($product['description']) ?></p>
            <p class="price large"><?= formatPrice($product['price']) ?></p>

            <!-- Added ID for JavaScript -->
            <form method="POST" action="cart.php" class="add-cart-form" id="addToCartForm">
                <!-- Added is_ajax to tell cart.php not to redirect -->
                <input type="hidden" name="is_ajax" value="1">
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="product_id" value="<?= $product['product_id'] ?>">
                
                <!-- Customization / Toppings -->
                <div class="customization-box">
                    <h3>Customize Your Drink</h3>
                    <div class="toppings-list">
                        <?php while ($topping = $toppings->fetch_assoc()): ?>
                            <label class="topping-label">
                                <input type="checkbox" name="toppings[]" value="<?= $topping['topping_id'] ?>" data-price="<?= $topping['price'] ?>">
                                <span class="topping-name"><?= sanitize($topping['topping_name']) ?></span>
                                <span class="topping-price">+<?= formatPrice($topping['price']) ?></span>
                            </label>
                        <?php endwhile; ?>
                    </div>
                </div>

                <button type="submit" class="btn-add large">Add to Cart</button>
            </form>
        </div>
    </div>

    <div class="review-section">
        <h2>Customer Reviews</h2>

        <?php if ($reviewMessage): ?>
            <div class="alert alert-success"><?= $reviewMessage ?></div>
        <?php endif; ?>

        <div class="review-form-container">
            <h3><?= $userReview ? 'Update Your Review' : 'Write a Review' ?></h3>
            <form method="POST" class="review-form">
                <div class="rating-input">
                    <label>Your Rating:</label>
                    <div class="stars">
                        <?php for ($i = 5; $i >= 1; $i--): ?>
                        <input type="radio" name="rating" value="<?= $i ?>" id="star<?= $i ?>"
                               <?= ($userReview && $userReview['rating'] == $i) ? 'checked' : '' ?> required>
                        <label for="star<?= $i ?>"><i class="fas fa-star"></i></label>
                        <?php endfor; ?>
                    </div>
                </div>
                <div class="form-group">
                    <textarea name="review_text" placeholder="Share your experience..." rows="4"><?= $userReview ? sanitize($userReview['review_text']) : '' ?></textarea>
                </div>
                <button type="submit" name="submit_review" class="btn-submit">Submit Review</button>
            </form>
        </div>

        <div class="reviews-list">
            <?php if ($reviews->num_rows === 0): ?>
                <p class="no-reviews">No reviews yet. Be the first to review!</p>
            <?php else: ?>
                <?php while ($review = $reviews->fetch_assoc()): ?>
                <div class="review-item">
                    <div class="review-header">
                        <div class="reviewer-info">
                            <i class="fas fa-user-circle"></i>
                            <span class="reviewer-name"><?= sanitize($review['first_name'] . ' ' . $review['last_name']) ?></span>
                        </div>
                        <div class="review-rating">
                            <?= getStarRating($review['rating']) ?>
                        </div>
                    </div>
                    <p class="review-text"><?= sanitize($review['review_text']) ?></p>
                    <p class="review-date"><?= date('M d, Y', strtotime($review['created_at'])) ?></p>
                </div>
                <?php endwhile; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- JavaScript to handle adding to the sliding sidebar without page reload -->
<script>
document.getElementById('addToCartForm').addEventListener('submit', function(e) {
    e.preventDefault(); // Prevent page reload
    
    const form = e.target;
    const formData = new FormData(form);
    const submitBtn = form.querySelector('button[type="submit"]');
    const originalText = submitBtn.textContent;

    // Show loading state on the button
    submitBtn.textContent = 'Adding...';
    submitBtn.disabled = true;

    fetch('cart.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            // Open the side cart and load items
            document.getElementById('cartSidebar').classList.add('active');
            document.getElementById('cartOverlay').classList.add('active');
            
            // Trigger the cart JS to refresh its contents
            const cartToggle = document.getElementById('cartToggleBtn');
            if (cartToggle) {
                // Re-run the load cart function from cart.js
                fetch('cart-ajax.php?action=get_cart')
                    .then(res => res.text())
                    .then(html => {
                        document.getElementById('sideCartItems').innerHTML = html;
                        fetch('cart-ajax.php?action=get_total')
                            .then(res => res.json())
                            .then(totalData => {
                                document.getElementById('sideCartTotal').textContent = totalData.total;
                                document.getElementById('sideCartCount').textContent = totalData.count;
                            });
                    });
            }
        }
    })
    .catch(error => {
        console.error('Error:', error);
        alert('Failed to add to cart. Please try again.');
    })
    .finally(() => {
        // Reset button
        submitBtn.textContent = originalText;
        submitBtn.disabled = false;
    });
});
</script>

<?php include 'includes/footer.php'; ?>