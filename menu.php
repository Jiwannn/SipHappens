<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Menu';
$baseUrl = '';
$category = $_GET['category'] ?? 'all';

$conn = getConnection();
if ($category === 'all') {
    $products = $conn->query("SELECT * FROM products WHERE is_active = 1 ORDER BY product_name");
} else {
    $stmt = $conn->prepare("SELECT * FROM products WHERE category = ? AND is_active = 1 ORDER BY product_name");
    $stmt->bind_param("s", $category);
    $stmt->execute();
    $products = $stmt->get_result();
}
$conn->close();

include 'includes/header.php';
?>

<div class="page-header">
    <h1><?= $category === 'all' ? 'All Products' : ucfirst($category) . ' Coffees' ?></h1>
</div>

<div class="category-filter">
    <a href="menu.php" class="<?= $category === 'all' ? 'active' : '' ?>">All</a>
    <a href="menu.php?category=hot" class="<?= $category === 'hot' ? 'active' : '' ?>">Hot</a>
    <a href="menu.php?category=cold" class="<?= $category === 'cold' ? 'active' : '' ?>">Cold</a>
    <a href="menu.php?category=frappe" class="<?= $category === 'frappe' ? 'active' : '' ?>">Frappe</a>
</div>

<div class="product-grid">
    <?php while ($product = $products->fetch_assoc()): ?>
    <div class="product-card">
        <div class="product-image">
            <img src="<?= getProductImage($product['image_url']) ?>" alt="<?= sanitize($product['product_name']) ?>">
        </div>
        <div class="product-info">
            <h3><?= sanitize($product['product_name']) ?></h3>
            <div class="rating">
                <?= getStarRating($product['average_rating']) ?>
                <span>(<?= $product['total_reviews'] ?>)</span>
            </div>
            <p class="description"><?= sanitize($product['description']) ?></p>
            <p class="price"><?= formatPrice($product['price']) ?></p>
            <div class="product-actions">
                <a href="product.php?id=<?= $product['product_id'] ?>" class="btn-view">Details</a>
                <form method="POST" action="cart.php" class="add-cart-form">
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="product_id" value="<?= $product['product_id'] ?>">
                    <button type="submit" class="btn-add">Add to Cart</button>
                </form>
            </div>
        </div>
    </div>
    <?php endwhile; ?>
</div>

<?php include 'includes/footer.php'; ?>