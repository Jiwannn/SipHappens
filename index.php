<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Home';
$baseUrl = '';
$conn = getConnection();

// Fetch Top Rated Drinks (Most Reviewed first)
$products = $conn->query("SELECT * FROM products WHERE is_active = 1 ORDER BY total_reviews DESC, average_rating DESC LIMIT 6");
$conn->close();

include 'includes/header.php';
?>

<!-- HERO SECTION WITH LIVE VIDEO BACKGROUND -->
<div class="hero-section" style="position: relative; overflow: hidden;">
    <!-- Video Background -->
    <video autoplay muted loop playsinline style="position: absolute; top: 0; left: 0; width: 100%; height: 100%; object-fit: cover; z-index: 0; opacity: 0.4;">
        <source src="assets/live.mp4" type="video/mp4">
    </video>
    
    <!-- Dark Overlay -->
    <div style="position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: linear-gradient(rgba(18, 18, 18, 0.5), rgba(18, 18, 18, 0.9)); z-index: 1;"></div>

    <!-- Hero Content -->
    <div class="hero-content" style="position: relative; z-index: 2;">
        <h1>SipHappens</h1>
        <a href="menu.php" class="hero-btn">Order Now</a>
    </div>
</div>

<!-- MENU CATEGORIES -->
<div class="menu-section">
    <h2>Our Menu</h2>
    <div class="menu-categories">
        <a href="menu.php?category=hot" class="menu-card hot">
            <i class="fas fa-mug-hot"></i>
            <h3>Hot Coffees</h3>
            <p>Traditional espresso drinks and brewed coffee</p>
        </a>
        <a href="menu.php?category=cold" class="menu-card cold">
            <i class="fas fa-glass-whiskey"></i>
            <h3>Cold Coffees</h3>
            <p>Iced versions of our classic drinks</p>
        </a>
        <a href="menu.php?category=frappe" class="menu-card frappe">
            <i class="fas fa-blender"></i>
            <h3>Frappuccino</h3>
            <p>Blended iced coffee drinks</p>
        </a>
    </div>
</div>

<!-- TOP RATED DRINKS -->
<div class="featured-section">
    <h2>Top Rated Drinks</h2>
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
                    <span>(<?= $product['total_reviews'] ?> reviews)</span>
                </div>
                <p class="price"><?= formatPrice($product['price']) ?></p>
                <a href="product.php?id=<?= $product['product_id'] ?>" class="btn-view">View Details</a>
            </div>
        </div>
        <?php endwhile; ?>
    </div>
</div>

<!-- ============ CONTACT US SECTION ============ -->
<div class="contact-section">
    <!-- GIF Background -->
    <div class="contact-bg" style="background-image: url('assets/wkwkwk.gif');"></div>
    
    <!-- Dark Overlay -->
    <div class="contact-overlay"></div>

    <!-- Contact Content -->
    <div class="contact-content">
        <h2>Contact Us</h2>
        <p>Have questions or feedback? We'd love to hear from you.</p>
        
        <div class="contact-info-grid">
            <div class="contact-item">
                <i class="fas fa-map-marker-alt"></i>
                <h3>Visit Us</h3>
                <p>123 Coffee Street<br>Davao City, Mindanao</p>
            </div>
            <div class="contact-item">
                <i class="fas fa-phone"></i>
                <h3>Call Us</h3>
                <p>+63 9088184444</p>
            </div>
            <div class="contact-item">
                <i class="fas fa-envelope"></i>
                <h3>Email Us</h3>
                <p>
                    <a href="mailto:siphappens.online@gmail.com" style="color: inherit; text-decoration: underline;">siphappens.online@gmail.com</a>
                </p>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>