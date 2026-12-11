<?php
$pageTitle = 'Products';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();
$actionMsg = $_SESSION['products_action_msg'] ?? '';
$actionErr = $_SESSION['products_action_err'] ?? '';
unset($_SESSION['products_action_msg'], $_SESSION['products_action_err']);

// Filter parameters (GET)
$search = trim($_GET['search'] ?? '');
if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}

$allowedCategories = ['all', 'hot', 'cold', 'frappe'];
$categoryFilter = $_GET['category'] ?? 'all';
if (!in_array($categoryFilter, $allowedCategories, true)) {
    $categoryFilter = 'all';
}

$minPriceRaw = trim($_GET['min_price'] ?? '');
$maxPriceRaw = trim($_GET['max_price'] ?? '');
$minPrice = ($minPriceRaw !== '' && is_numeric($minPriceRaw) && (float)$minPriceRaw >= 0) ? (float)$minPriceRaw : null;
$maxPrice = ($maxPriceRaw !== '' && is_numeric($maxPriceRaw) && (float)$maxPriceRaw >= 0) ? (float)$maxPriceRaw : null;

$allowedStockFilters = ['all', 'in_stock', 'low_stock', 'out_of_stock'];
$stockFilter = $_GET['stock'] ?? 'all';
if (!in_array($stockFilter, $allowedStockFilters, true)) {
    $stockFilter = 'all';
}

$allowedStatusFilters = ['all', 'active', 'hidden'];
$statusFilter = $_GET['status'] ?? 'all';
if (!in_array($statusFilter, $allowedStatusFilters, true)) {
    $statusFilter = 'all';
}

$filterQueryParams = [];
if ($search !== '') $filterQueryParams['search'] = $search;
if ($categoryFilter !== 'all') $filterQueryParams['category'] = $categoryFilter;
if ($minPrice !== null) $filterQueryParams['min_price'] = $minPriceRaw;
if ($maxPrice !== null) $filterQueryParams['max_price'] = $maxPriceRaw;
if ($stockFilter !== 'all') $filterQueryParams['stock'] = $stockFilter;
if ($statusFilter !== 'all') $filterQueryParams['status'] = $statusFilter;
$redirectQuery = !empty($filterQueryParams) ? '?' . http_build_query($filterQueryParams) : '';

/* ============ Handle Actions ============ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $actionErr = 'Invalid form submission.';
    } else {
        $action = $_POST['action'] ?? '';

        // 1. ADD NEW PRODUCT
        if ($action === 'add_product') {
            $name = trim($_POST['product_name'] ?? '');
            $category = $_POST['category'] ?? '';
            $price = filter_var($_POST['price'] ?? 0, FILTER_VALIDATE_FLOAT);
            $description = trim($_POST['description'] ?? '');
            $stock = filter_var($_POST['stock'] ?? 0, FILTER_VALIDATE_INT);
            $imageName = 'default-coffee.jpg';

            if (empty($name) || empty($category) || $price === false || $price <= 0 || $stock === false || $stock < 0) {
                $actionErr = 'Please fill in all required fields with valid values.';
            } elseif (!in_array($category, ['hot', 'cold', 'frappe'], true)) {
                $actionErr = 'Invalid category.';
            } else {
                // Handle Image Upload
                if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                    if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                        $actionErr = 'There was an error uploading the product image.';
                    } elseif ($_FILES['image']['size'] > 5 * 1024 * 1024) {
                        $actionErr = 'Product image must not exceed 5 MB.';
                    } else {
                        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
                        $fileType = detectImageMimeType($_FILES['image']['tmp_name']);

                        if (!isset($allowed[$fileType]) || @getimagesize($_FILES['image']['tmp_name']) === false) {
                            $actionErr = 'Invalid image file. Only JPG, PNG, GIF, or WEBP are allowed.';
                        } else {
                            $ext = $allowed[$fileType];
                            $imageName = 'prod_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                            $uploadDir = __DIR__ . '/../assets/';
                            if (!move_uploaded_file($_FILES['image']['tmp_name'], $uploadDir . $imageName)) {
                                $actionErr = 'Failed to save uploaded product image.';
                            }
                        }
                    }
                }

                if ($actionErr === '') {
                    $productCode = allocateReferenceCode($conn, 'products');
                    $stmt = $conn->prepare("
                        INSERT INTO products (product_code, product_name, category, price, description, stock, image_url, is_active) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                    ");
                    $stmt->bind_param("sssdsis", $productCode, $name, $category, $price, $description, $stock, $imageName);
                    
                    if ($stmt->execute()) {
                        $actionMsg = "Product '{$name}' added successfully.";
                    } else {
                        $actionErr = 'Failed to add product.';
                    }
                    $stmt->close();
                }
            }
        }
        
        // 2. UPDATE STOCK & PRICE
        elseif ($action === 'update_details') {
            $productId = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
            $hasStock = isset($_POST['stock']);
            $hasPrice = isset($_POST['price']);
            $newStock = $hasStock ? filter_var($_POST['stock'], FILTER_VALIDATE_INT) : null;
            $newPrice = $hasPrice ? filter_var($_POST['price'], FILTER_VALIDATE_FLOAT) : null;

            if (!$productId || $productId <= 0) {
                $actionErr = 'Invalid product.';
            } elseif ($hasStock && ($newStock === false || $newStock < 0)) {
                $actionErr = 'Stock must be 0 or greater.';
            } elseif ($hasPrice && ($newPrice === false || $newPrice <= 0)) {
                $actionErr = 'Price must be greater than 0.';
            } elseif ($hasPrice || $hasStock) {
                $oldPrice = null;
                if ($hasPrice) {
                    $prevStmt = $conn->prepare("SELECT price FROM products WHERE product_id = ?");
                    $prevStmt->bind_param("i", $productId);
                    $prevStmt->execute();
                    $prevRow = $prevStmt->get_result()->fetch_assoc();
                    $prevStmt->close();
                    if ($prevRow) {
                        $oldPrice = (float)$prevRow['price'];
                    }
                }

                if ($hasStock && $hasPrice) {
                    $stmt = $conn->prepare("UPDATE products SET stock = ?, price = ? WHERE product_id = ?");
                    $stmt->bind_param("idi", $newStock, $newPrice, $productId);
                    $stmt->execute();
                    $stmt->close();
                    $actionMsg = 'Product updated.';
                } elseif ($hasStock) {
                    $stmt = $conn->prepare("UPDATE products SET stock = ? WHERE product_id = ?");
                    $stmt->bind_param("ii", $newStock, $productId);
                    $stmt->execute();
                    $stmt->close();
                    $actionMsg = 'Product stock updated.';
                } elseif ($hasPrice) {
                    $stmt = $conn->prepare("UPDATE products SET price = ? WHERE product_id = ?");
                    $stmt->bind_param("di", $newPrice, $productId);
                    $stmt->execute();
                    $stmt->close();
                    $actionMsg = 'Product price updated.';
                }

                // Preserve trg_product_price_history on hosts without MySQL triggers
                if (
                    $hasPrice &&
                    $oldPrice !== null &&
                    abs($oldPrice - (float)$newPrice) > 0.0001 &&
                    !hasDatabaseTrigger($conn, 'trg_product_price_history')
                ) {
                    $priceHistoryCode = allocateReferenceCode($conn, 'price_history');
                    $histStmt = $conn->prepare(
                        "INSERT INTO price_history (price_history_code, product_id, old_price, new_price, changed_at)
                         VALUES (?, ?, ?, ?, NOW())"
                    );
                    $newPriceFloat = (float)$newPrice;
                    $histStmt->bind_param("sidd", $priceHistoryCode, $productId, $oldPrice, $newPriceFloat);
                    $histStmt->execute();
                    $histStmt->close();
                }
            }
        }

        // 3. TOGGLE VISIBILITY (Hide/Show)
        elseif ($action === 'toggle_active') {
            $productId = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
            if ($productId) {
                $stmt = $conn->prepare("UPDATE products SET is_active = NOT is_active WHERE product_id = ?");
                $stmt->bind_param("i", $productId);
                $stmt->execute();
                $stmt->close();
                $actionMsg = 'Product visibility toggled.';
            }
        }

        // 4. DELETE PRODUCT
        elseif ($action === 'delete_product') {
            $productId = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
            if ($productId) {
                // Check if product exists in order_items to prevent breaking order history
                $check = $conn->prepare("SELECT COUNT(*) AS n FROM order_items WHERE product_id = ?");
                $check->bind_param("i", $productId);
                $check->execute();
                $count = $check->get_result()->fetch_assoc()['n'];
                $check->close();

                if ($count > 0) {
                    // Has past orders, so just hide it instead of hard deleting
                    $stmt = $conn->prepare("UPDATE products SET is_active = 0 WHERE product_id = ?");
                    $stmt->bind_param("i", $productId);
                    $stmt->execute();
                    $stmt->close();
                    $actionMsg = 'Product hidden (cannot be deleted because it has past orders).';
                } else {
                    // Safe to delete
                    $stmt = $conn->prepare("DELETE FROM products WHERE product_id = ?");
                    $stmt->bind_param("i", $productId);
                    $stmt->execute();
                    $stmt->close();
                    $actionMsg = 'Product deleted permanently.';
                }
            }
        }
    }

    $_SESSION['products_action_msg'] = $actionMsg;
    $_SESSION['products_action_err'] = $actionErr;
    $conn->close();
    header('Location: products.php' . $redirectQuery);
    exit();
}

$conditions = [];
$params = [];
$types = '';

if ($search !== '') {
    $conditions[] = 'product_name LIKE ?';
    $params[] = '%' . $search . '%';
    $types .= 's';
}
if ($categoryFilter !== 'all') {
    $conditions[] = 'category = ?';
    $params[] = $categoryFilter;
    $types .= 's';
}
if ($minPrice !== null) {
    $conditions[] = 'price >= ?';
    $params[] = $minPrice;
    $types .= 'd';
}
if ($maxPrice !== null) {
    $conditions[] = 'price <= ?';
    $params[] = $maxPrice;
    $types .= 'd';
}
if ($stockFilter === 'in_stock') {
    $conditions[] = 'stock > 0';
} elseif ($stockFilter === 'low_stock') {
    $conditions[] = 'stock > 0 AND stock <= 10';
} elseif ($stockFilter === 'out_of_stock') {
    $conditions[] = 'stock <= 0';
}
if ($statusFilter === 'active') {
    $conditions[] = 'is_active = 1';
} elseif ($statusFilter === 'hidden') {
    $conditions[] = 'is_active = 0';
}

$sql = "SELECT product_id, product_code, product_name, category, price, stock, is_active, image_url FROM products";
if (!empty($conditions)) {
    $sql .= " WHERE " . implode(' AND ', $conditions);
}
$sql .= " ORDER BY product_name, product_id";

$stmt = $conn->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$products = $stmt->get_result();
$stmt->close();
?>

<style>
    .admin-header-flex { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
    .admin-header-flex .btn-primary { flex: 0 0 auto; width: auto; padding: 10px 20px; background: var(--primary); color: #fff; border: none; cursor: pointer; font-weight: 600; border-radius: 6px; text-transform: uppercase; font-family: inherit; }
    .btn-primary:hover { background: var(--primary-hover); }
    
    .add-product-form { background: var(--card-bg); padding: 30px; border: 1px solid var(--border); margin-bottom: 30px; display: none; }
    .add-product-form h3 { margin-bottom: 25px; color: var(--text-main); font-size: 1.2rem; font-weight: 600; }
    .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
    
    .inline-form { display: flex; gap: 5px; align-items: center; }
    .inline-form input { padding: 5px; width: 70px; background: var(--dark-bg); border: 1px solid var(--border); color: var(--text-main); border-radius: 4px; font-family: inherit; }
    .btn-sm { padding: 5px 10px; font-size: 0.75rem; border: none; cursor: pointer; border-radius: 3px; font-weight: 600; font-family: inherit; }
    
    /* Fix select label floating */
    .admin-select-label {
        position: static !important;
        display: block !important;
        color: var(--text-muted) !important;
        margin-bottom: 8px !important;
        font-size: 0.85rem !important;
        transform: none !important;
        padding: 0 !important;
        background: none !important;
    }
</style>

<div class="admin-header-flex">
    <h1>Products</h1>
    <button class="btn-primary" onclick="document.getElementById('addProductForm').style.display='block'">
        + Add New Product
    </button>
</div>

<?php if ($actionMsg): ?>
    <div class="alert alert-success"><?= sanitize($actionMsg) ?></div>
<?php endif; ?>
<?php if ($actionErr): ?>
    <div class="alert alert-error"><?= sanitize($actionErr) ?></div>
<?php endif; ?>

<!-- Filter Bar -->
<form method="GET" action="products.php" class="admin-filter-bar">
    <div class="admin-filter-field">
        <label for="prodSearch">Search Name</label>
        <input type="text" name="search" id="prodSearch" placeholder="Product name..." value="<?= sanitize($search) ?>" maxlength="100">
    </div>

    <div class="admin-filter-field">
        <label for="prodCategory">Category</label>
        <select name="category" id="prodCategory">
            <option value="all" <?= $categoryFilter === 'all' ? 'selected' : '' ?>>All Categories</option>
            <option value="hot" <?= $categoryFilter === 'hot' ? 'selected' : '' ?>>Hot</option>
            <option value="cold" <?= $categoryFilter === 'cold' ? 'selected' : '' ?>>Cold</option>
            <option value="frappe" <?= $categoryFilter === 'frappe' ? 'selected' : '' ?>>Frappe</option>
        </select>
    </div>

    <div class="admin-filter-field admin-filter-price">
        <label for="minPrice">Min Price (₱)</label>
        <input type="number" step="0.01" min="0" name="min_price" id="minPrice" placeholder="0.00" value="<?= sanitize($minPriceRaw) ?>">
    </div>

    <div class="admin-filter-field admin-filter-price">
        <label for="maxPrice">Max Price (₱)</label>
        <input type="number" step="0.01" min="0" name="max_price" id="maxPrice" placeholder="999.00" value="<?= sanitize($maxPriceRaw) ?>">
    </div>

    <div class="admin-filter-field">
        <label for="prodStock">Stock</label>
        <select name="stock" id="prodStock">
            <option value="all" <?= $stockFilter === 'all' ? 'selected' : '' ?>>All Stock</option>
            <option value="in_stock" <?= $stockFilter === 'in_stock' ? 'selected' : '' ?>>In Stock (&gt;0)</option>
            <option value="low_stock" <?= $stockFilter === 'low_stock' ? 'selected' : '' ?>>Low Stock (1–10)</option>
            <option value="out_of_stock" <?= $stockFilter === 'out_of_stock' ? 'selected' : '' ?>>Out of Stock (0)</option>
        </select>
    </div>

    <div class="admin-filter-field">
        <label for="prodStatus">Status</label>
        <select name="status" id="prodStatus">
            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Status</option>
            <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="hidden" <?= $statusFilter === 'hidden' ? 'selected' : '' ?>>Hidden</option>
        </select>
    </div>

    <div class="admin-filter-actions">
        <button type="submit" class="btn-filter-apply">
            <i class="fas fa-filter"></i> Filter
        </button>
        <?php if (!empty($filterQueryParams)): ?>
            <a href="products.php" class="btn-filter-reset">Reset</a>
        <?php endif; ?>
    </div>
</form>

<!-- Add Product Form -->
<div class="add-product-form" id="addProductForm">
    <h3>Add New Product</h3>
    
    <form method="POST" action="products.php<?= sanitize($redirectQuery) ?>" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_product">
        
        <div class="form-grid">
            <div class="form-group">
                <input type="text" name="product_name" id="product_name" placeholder=" " required>
                <label for="product_name">Product Name</label>
            </div>
            
            <div class="form-group">
                <label for="category" class="admin-select-label">Category</label>
                <select name="category" id="category" class="form-select" required>
                    <option value="hot">Hot Coffee</option>
                    <option value="cold">Cold Coffee</option>
                    <option value="frappe">Frappe</option>
                </select>
            </div>
        </div>
        
        <div class="form-grid">
            <div class="form-group">
                <input type="number" step="0.01" name="price" id="price" placeholder=" " required>
                <label for="price">Price (₱)</label>
            </div>
            <div class="form-group">
                <input type="number" name="stock" id="stock" value="100" placeholder=" " required>
                <label for="stock">Initial Stock</label>
            </div>
        </div>

        <div class="form-group">
            <textarea name="description" id="description" placeholder=" " rows="3"></textarea>
            <label for="description">Description</label>
        </div>

        <div class="form-group" style="margin-top: 20px;">
            <label style="position: static; display: block; margin-bottom: 5px; background: none; padding: 0;">Product Image</label>
            <input type="file" name="image" accept="image/*">
        </div>

        <button type="submit" class="btn-primary" style="margin-top: 10px;">Save Product</button>
        <button type="button" class="btn-cancel" onclick="document.getElementById('addProductForm').style.display='none'">Cancel</button>
    </form>
</div>

<table class="admin-table">
    <thead>
        <tr>
            <th>Image</th>
            <th>Name</th>
            <th>Category</th>
            <th>Price</th>
            <th>Stock</th>
            <th>Status</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php if ($products->num_rows === 0): ?>
        <tr>
            <td colspan="7" style="text-align:center; color:var(--text-muted);">
                No products matched the selected filters.
            </td>
        </tr>
    <?php endif; ?>
    <?php while ($p = $products->fetch_assoc()): ?>
        <tr>
            <td>
                <!-- Fallback image to local asset -->
                <img src="../assets/<?= sanitize($p['image_url']) ?>" alt="Img" style="width: 40px; height: 40px; object-fit: cover; border-radius: 4px;" onerror="this.onerror=null;this.src='../assets/default-coffee.jpg'">
            </td>
            <td>
                <?= sanitize($p['product_name']) ?>
                <?php if (!empty($p['product_code'])): ?>
                    <br><span class="admin-ref-badge"><?= sanitize($p['product_code']) ?></span>
                <?php endif; ?>
            </td>
            <td><?= sanitize(ucfirst($p['category'])) ?></td>
            <td>
                <form method="POST" action="products.php<?= sanitize($redirectQuery) ?>" class="inline-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                    <input type="hidden" name="action" value="update_details">
                    <input type="hidden" name="stock" value="<?= (int)$p['stock'] ?>">
                    <input type="number" step="0.01" min="0.01" name="price" value="<?= number_format((float)$p['price'], 2, '.', '') ?>">
                    <button type="submit" class="btn-sm btn-accept" title="Save price">₱</button>
                </form>
            </td>
            <td>
                <form method="POST" action="products.php<?= sanitize($redirectQuery) ?>" class="inline-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                    <input type="hidden" name="action" value="update_details">
                    <input type="hidden" name="price" value="<?= number_format((float)$p['price'], 2, '.', '') ?>">
                    <input type="number" min="0" name="stock" value="<?= (int)$p['stock'] ?>" style="width: 60px;">
                    <button type="submit" class="btn-sm btn-accept" title="Save stock">✔</button>
                </form>
            </td>
            <td>
                <span class="status <?= $p['is_active'] ? 'delivered' : 'cancelled' ?>">
                    <?= $p['is_active'] ? 'Active' : 'Hidden' ?>
                </span>
            </td>
            <td>
                <div class="action-btns">
                    <form method="POST" action="products.php<?= sanitize($redirectQuery) ?>" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                        <input type="hidden" name="action" value="toggle_active">
                        <button type="submit" class="btn-sm <?= $p['is_active'] ? 'btn-cancel' : 'btn-accept' ?>">
                            <?= $p['is_active'] ? 'Hide' : 'Show' ?>
                        </button>
                    </form>

                    <form method="POST" action="products.php<?= sanitize($redirectQuery) ?>" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete this product?');">
                        <?= csrfField() ?>
                        <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                        <input type="hidden" name="action" value="delete_product">
                        <button type="submit" class="btn-sm btn-cancel" style="background: #dc3545;">Delete</button>
                    </form>
                </div>
            </td>
        </tr>
    <?php endwhile; ?>
    </tbody>
</table>

<?php
$conn->close();
require __DIR__ . '/includes/admin_footer.php';