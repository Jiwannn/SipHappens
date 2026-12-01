<?php
$pageTitle = 'Products';
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();
$actionMsg = '';
$actionErr = '';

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

            if (empty($name) || empty($category) || $price === false || $price <= 0 || $stock === false) {
                $actionErr = 'Please fill in all required fields with valid values.';
            } elseif (!in_array($category, ['hot', 'cold', 'frappe'], true)) {
                $actionErr = 'Invalid category.';
            } else {
                // Handle Image Upload
                if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
                    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $fileType = $finfo->file($_FILES['image']['tmp_name']);

                    if (isset($allowed[$fileType])) {
                        $ext = $allowed[$fileType];
                        $imageName = 'prod_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                        $uploadDir = __DIR__ . '/../assets/';
                        move_uploaded_file($_FILES['image']['tmp_name'], $uploadDir . $imageName);
                    }
                }

                $stmt = $conn->prepare("
                    INSERT INTO products (product_name, category, price, description, stock, image_url, is_active) 
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->bind_param("ssdsis", $name, $category, $price, $description, $stock, $imageName);
                
                if ($stmt->execute()) {
                    $actionMsg = "Product '{$name}' added successfully.";
                } else {
                    $actionErr = 'Failed to add product.';
                }
                $stmt->close();
            }
        }
        
        // 2. UPDATE STOCK & PRICE
        elseif ($action === 'update_details') {
            $productId = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
            $newStock = filter_var($_POST['stock'] ?? 0, FILTER_VALIDATE_INT);
            $newPrice = filter_var($_POST['price'] ?? 0, FILTER_VALIDATE_FLOAT);

            if ($productId && $newStock !== false && $newPrice !== false) {
                $stmt = $conn->prepare("UPDATE products SET stock = ?, price = ? WHERE product_id = ?");
                $stmt->bind_param("idi", $newStock, $newPrice, $productId);
                $stmt->execute();
                $stmt->close();
                $actionMsg = 'Product updated.';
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
}

$products = $conn->query("
    SELECT product_id, product_name, category, price, stock,
           is_active, image_url
    FROM products
    ORDER BY product_name, product_id
");
?>

<style>
    .admin-header-flex { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
    .btn-primary { padding: 10px 20px; background: var(--primary); color: #fff; border: none; cursor: pointer; font-weight: 600; border-radius: 4px; text-transform: uppercase; font-family: inherit; }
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

<!-- Add Product Form -->
<div class="add-product-form" id="addProductForm">
    <h3>Add New Product</h3>
    
    <form method="POST" enctype="multipart/form-data">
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
    <?php while ($p = $products->fetch_assoc()): ?>
        <tr>
            <td>
                <!-- Fallback image to local asset -->
                <img src="../assets/<?= sanitize($p['image_url']) ?>" alt="Img" style="width: 40px; height: 40px; object-fit: cover; border-radius: 4px;" onerror="this.src='../assets/default-coffee.jpg'">
            </td>
            <td><?= sanitize($p['product_name']) ?></td>
            <td><?= sanitize(ucfirst($p['category'])) ?></td>
            <td>
                <form method="POST" class="inline-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                    <input type="hidden" name="action" value="update_details">
                    <input type="number" step="0.01" name="price" value="<?= number_format((float)$p['price'], 2, '.', '') ?>">
                    <button type="submit" class="btn-sm btn-accept">₱</button>
                </form>
            </td>
            <td>
                <form method="POST" class="inline-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                    <input type="hidden" name="action" value="update_details">
                    <input type="hidden" name="price" value="<?= (float)$p['price'] ?>">
                    <input type="number" name="stock" value="<?= (int)$p['stock'] ?>" style="width: 60px;">
                    <button type="submit" class="btn-sm btn-accept">✔</button>
                </form>
            </td>
            <td>
                <span class="status <?= $p['is_active'] ? 'delivered' : 'cancelled' ?>">
                    <?= $p['is_active'] ? 'Active' : 'Hidden' ?>
                </span>
            </td>
            <td>
                <div class="action-btns">
                    <form method="POST" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                        <input type="hidden" name="action" value="toggle_active">
                        <button type="submit" class="btn-sm <?= $p['is_active'] ? 'btn-cancel' : 'btn-accept' ?>">
                            <?= $p['is_active'] ? 'Hide' : 'Show' ?>
                        </button>
                    </form>

                    <form method="POST" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete this product?');">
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