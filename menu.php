<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Menu';
$baseUrl = '';

$allowedCategories = ['all', 'hot', 'cold', 'frappe'];
$category = $_GET['category'] ?? 'all';
$search = trim($_GET['search'] ?? '');
if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}

if (!in_array($category, $allowedCategories, true)) {
    $category = 'all';
}

$conn = getConnection();

$conditions = ['is_active = 1'];
$params = [];
$types = '';

if ($category !== 'all') {
    $conditions[] = 'category = ?';
    $params[] = $category;
    $types .= 's';
}

if ($search !== '') {
    $conditions[] = 'product_name LIKE ?';
    $params[] = '%' . $search . '%';
    $types .= 's';
}

$sql = "SELECT * FROM products WHERE " . implode(' AND ', $conditions) . " ORDER BY product_name";
$stmt = $conn->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$products = [];

while ($product = $result->fetch_assoc()) {
    $products[] = $product;
}

$stmt->close();
$conn->close();

$searchQuerySuffix = $search !== '' ? '&search=' . urlencode($search) : '';
$searchQueryOnly = $search !== '' ? '?search=' . urlencode($search) : '';

include 'includes/header.php';
?>

<div class="page-header">
    <h1>
        <?= $category === 'all'
            ? 'All Products'
            : ucfirst($category) . ' Coffees' ?>
    </h1>
</div>

<div class="menu-controls">
    <form method="GET" action="menu.php" class="menu-search-form">
        <input type="hidden" name="category" value="<?= sanitize($category) ?>">
        <div class="menu-search-input-wrap">
            <i class="fas fa-search"></i>
            <input
                type="text"
                name="search"
                value="<?= sanitize($search) ?>"
                placeholder="Search coffee by name..."
                maxlength="100"
                aria-label="Search coffee by name"
            >
            <?php if ($search !== ''): ?>
                <a href="menu.php<?= $category !== 'all' ? '?category=' . urlencode($category) : '' ?>"
                   class="menu-search-clear"
                   title="Clear search">
                    <i class="fas fa-times"></i>
                </a>
            <?php endif; ?>
        </div>
        <button type="submit" class="menu-search-btn">
            <i class="fas fa-search"></i> Search
        </button>
    </form>
</div>

<div class="category-filter">
    <a href="menu.php<?= sanitize($searchQueryOnly) ?>"
       class="<?= $category === 'all' ? 'active' : '' ?>">All</a>

    <a href="menu.php?category=hot<?= sanitize($searchQuerySuffix) ?>"
       class="<?= $category === 'hot' ? 'active' : '' ?>">Hot</a>

    <a href="menu.php?category=cold<?= sanitize($searchQuerySuffix) ?>"
       class="<?= $category === 'cold' ? 'active' : '' ?>">Cold</a>

    <a href="menu.php?category=frappe<?= sanitize($searchQuerySuffix) ?>"
       class="<?= $category === 'frappe' ? 'active' : '' ?>">Frappe</a>
</div>

<div class="product-grid">

    <?php if (empty($products)): ?>
        <div class="empty-menu-state">
            <i class="fas fa-mug-hot"></i>
            <h3>No drinks found</h3>
            <p>
                We couldn't find any products
                <?php if ($search !== ''): ?>
                    matching "<strong><?= sanitize($search) ?></strong>"
                <?php endif; ?>
                <?php if ($category !== 'all'): ?>
                    in <strong><?= sanitize(ucfirst($category)) ?></strong>
                <?php endif; ?>.
            </p>
            <a href="menu.php" class="btn-view">View All Drinks</a>
        </div>
    <?php else: ?>

    <?php foreach ($products as $product): ?>

    <div class="product-card">

        <div class="product-image">
            <img src="<?= getProductImage($product['image_url']) ?>"
                 alt="<?= sanitize($product['product_name']) ?>">
        </div>

        <div class="product-info">

            <h3><?= sanitize($product['product_name']) ?></h3>

            <div class="rating">
                <?= getStarRating($product['average_rating']) ?>
                <span>(<?= (int) $product['total_reviews'] ?>)</span>
            </div>

            <p class="description">
                <?= sanitize($product['description']) ?>
            </p>

            <p class="price">
                <?= formatPrice($product['price']) ?>
            </p>

            <div class="product-actions">

                <a href="product.php?id=<?= (int) $product['product_id'] ?>"
                   class="btn-view">Details</a>

                <?php if ((int)$product['stock'] > 0): ?>
                <form method="POST"
                      action="cart.php"
                      class="add-cart-form menu-add-cart-form">

                    <?= csrfField() ?>

                    <input type="hidden" name="is_ajax" value="1">
                    <input type="hidden" name="action" value="add">

                    <input type="hidden"
                           name="product_id"
                           value="<?= (int) $product['product_id'] ?>">

                    <button type="submit" class="btn-add">
                        Add to Cart
                    </button>

                </form>
                <?php else: ?>
                    <button type="button" class="btn-add btn-out-of-stock" disabled>
                        Out of Stock
                    </button>
                <?php endif; ?>

            </div>

        </div>

    </div>

    <?php endforeach; ?>

    <?php endif; ?>

</div>

<style>
#cartToast {
    position: fixed;
    bottom: 25px;
    left: 50%;
    transform: translateX(-50%) translateY(20px);
    background: #242424;
    color: #fff;
    padding: 14px 22px;
    border-radius: 8px;
    border-left: 4px solid #28a745;
    box-shadow: 0 4px 15px rgba(0, 0, 0, 0.3);
    z-index: 99999;
    opacity: 0;
    visibility: hidden;
    transition: opacity 0.25s ease, transform 0.25s ease,
                visibility 0.25s ease;
    font-size: 14px;
}

#cartToast.show {
    opacity: 1;
    visibility: visible;
    transform: translateX(-50%) translateY(0);
}

#cartToast.error {
    border-left-color: #dc3545;
}

.menu-add-cart-form button:disabled {
    opacity: 0.7;
    cursor: wait;
}
</style>

<div id="cartToast" role="status" aria-live="polite"></div>

<script>
document.addEventListener('DOMContentLoaded', function() {

    const toast = document.getElementById('cartToast');
    let toastTimeout;

    function showToast(message, isError = false) {
        if (window.SipCart && typeof window.SipCart.showToast === 'function') {
            window.SipCart.showToast(message, isError);
            return;
        }
        toast.textContent = message;
        toast.classList.toggle('error', isError);
        toast.classList.add('show');

        clearTimeout(toastTimeout);

        toastTimeout = setTimeout(function() {
            toast.classList.remove('show');
        }, 3500);
    }

    function refreshSidebar() {
        if (window.SipCart && typeof window.SipCart.refreshSidebar === 'function') {
            return window.SipCart.refreshSidebar(true);
        }
        const cartSidebar = document.getElementById('cartSidebar');
        const cartOverlay = document.getElementById('cartOverlay');
        const cartItems = document.getElementById('sideCartItems');

        if (cartSidebar) {
            cartSidebar.classList.add('active');
        }

        if (cartOverlay) {
            cartOverlay.classList.add('active');
        }

        return fetch('cart-ajax.php?action=get_cart')
            .then(function(response) {
                if (!response.ok) {
                    throw new Error('Unable to refresh cart items.');
                }

                return response.text();
            })
            .then(function(html) {
                if (cartItems) {
                    cartItems.innerHTML = html;
                }

                return fetch('cart-ajax.php?action=get_total');
            })
            .then(function(response) {
                if (!response.ok) {
                    throw new Error('Unable to refresh cart total.');
                }

                return response.json();
            })
            .then(function(data) {
                const totalElement = document.getElementById('sideCartTotal');
                const countElement = document.getElementById('sideCartCount');

                if (totalElement) {
                    totalElement.textContent = data.total;
                }

                if (countElement) {
                    countElement.textContent = data.count;
                }
            });
    }

    document.querySelectorAll('.menu-add-cart-form').forEach(function(form) {

        form.addEventListener('submit', function(event) {
            event.preventDefault();

            const button = form.querySelector('button[type="submit"]');
            const originalText = button.textContent.trim();
            const productCard = form.closest('.product-card');
            const productNameElement = productCard
                ? productCard.querySelector('h3')
                : null;

            const productName = productNameElement
                ? productNameElement.textContent.trim()
                : 'Product';

            button.disabled = true;
            button.textContent = 'Adding...';

            fetch('cart.php', {
                method: 'POST',
                body: new FormData(form)
            })
            .then(async function(response) {
                const responseText = await response.text();

                let data;

                try {
                    data = JSON.parse(responseText);
                } catch (error) {
                    console.error('Server response:', responseText);
                    throw new Error(
                        'The server returned an invalid response. Check PHP errors.'
                    );
                }

                if ((response.status === 401 || response.status === 403) && data && data.redirect) {
                    window.location.href = data.redirect;
                    return null;
                }

                if (!response.ok || data.status !== 'success') {
                    throw new Error(
                        data.message || 'Request failed. HTTP ' + response.status
                    );
                }

                return data;
            })
            .then(function(data) {
                if (!data) return;

                button.textContent = 'Added ✓';

                showToast(productName + ' added to your cart!');

                // Refresh cart separately so refresh failure
                // doesn't falsely report that adding failed.
                refreshSidebar().catch(function(error) {
                    console.error('Cart refresh error:', error);
                });

            })
            .catch(function(error) {
                console.error('Add to cart error:', error);

                button.textContent = 'Try Again';

                showToast(error.message, true);
            })
            .finally(function() {
                setTimeout(function() {
                    button.textContent = originalText;
                    button.disabled = false;
                }, 1500);
            });

        });

    });

});
</script>

<?php include 'includes/footer.php'; ?>