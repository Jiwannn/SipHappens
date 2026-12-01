<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Menu';
$baseUrl = '';

$allowedCategories = ['all', 'hot', 'cold', 'frappe'];
$category = $_GET['category'] ?? 'all';

if (!in_array($category, $allowedCategories, true)) {
    $category = 'all';
}

$conn = getConnection();

if ($category === 'all') {
    $result = $conn->query(
        "SELECT * FROM products
         WHERE is_active = 1
         ORDER BY product_name"
    );
} else {
    $stmt = $conn->prepare(
        "SELECT * FROM products
         WHERE category = ? AND is_active = 1
         ORDER BY product_name"
    );

    $stmt->bind_param("s", $category);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();
}

$products = [];

while ($product = $result->fetch_assoc()) {
    $products[] = $product;
}

$conn->close();

include 'includes/header.php';
?>

<div class="page-header">
    <h1>
        <?= $category === 'all'
            ? 'All Products'
            : ucfirst($category) . ' Coffees' ?>
    </h1>
</div>

<div class="category-filter">
    <a href="menu.php"
       class="<?= $category === 'all' ? 'active' : '' ?>">All</a>

    <a href="menu.php?category=hot"
       class="<?= $category === 'hot' ? 'active' : '' ?>">Hot</a>

    <a href="menu.php?category=cold"
       class="<?= $category === 'cold' ? 'active' : '' ?>">Cold</a>

    <a href="menu.php?category=frappe"
       class="<?= $category === 'frappe' ? 'active' : '' ?>">Frappe</a>
</div>

<div class="product-grid">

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

            </div>

        </div>

    </div>

    <?php endforeach; ?>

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
        toast.textContent = message;
        toast.classList.toggle('error', isError);
        toast.classList.add('show');

        clearTimeout(toastTimeout);

        toastTimeout = setTimeout(function() {
            toast.classList.remove('show');
        }, 3500);
    }

    function refreshSidebar() {
        const cartSidebar = document.getElementById('cartSidebar');
        const cartOverlay = document.getElementById('cartOverlay');
        const cartItems = document.getElementById('sideCartItems');

        if (cartSidebar) {
            cartSidebar.classList.add('active');
        }

        if (cartOverlay) {
            cartOverlay.classList.add('active');
        }

        return fetch('/SipHappens/cart-ajax.php?action=get_cart')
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

                return fetch('/SipHappens/cart-ajax.php?action=get_total');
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

            fetch('/SipHappens/cart.php', {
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

                if (!response.ok || data.status !== 'success') {
                    throw new Error(
                        data.message || 'Request failed. HTTP ' + response.status
                    );
                }

                return data;
            })
            .then(function(data) {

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