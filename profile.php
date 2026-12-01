<?php
require_once 'includes/functions.php';
requireLogin();

$baseUrl = '';
$conn = getConnection();

// Determine whose profile we are viewing
$profileUserId = isset($_GET['id']) ? intval($_GET['id']) : $_SESSION['user_id'];
$isOwnProfile = ($profileUserId === $_SESSION['user_id']);

$message = '';
$error = '';

// Only allow editing if it's the user's OWN profile
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isOwnProfile) {
    $firstName = sanitize($_POST['first_name'] ?? '');
    $lastName = sanitize($_POST['last_name'] ?? '');
    $bio = sanitize($_POST['bio'] ?? '');
    
    $currentUser = getCurrentUser();
    $profileImage = $currentUser['profile_image'];

    // Handle File Upload
    if (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] === UPLOAD_ERR_OK) {
        $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
        $fileType = $_FILES['profile_image']['type'];
        
        if (in_array($fileType, $allowedTypes)) {
            $ext = pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION);
            $newFileName = 'user_' . $_SESSION['user_id'] . '_' . time() . '.' . $ext;
            $uploadPath = 'assets/' . $newFileName;
            
            if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $uploadPath)) {
                $profileImage = $newFileName;
            } else {
                $error = 'Failed to upload image.';
            }
        } else {
            $error = 'Invalid file type. Only JPG, PNG, and GIF are allowed.';
        }
    }

    if (!empty($firstName) && !empty($lastName) && empty($error)) {
        $stmt = $conn->prepare("UPDATE users SET first_name = ?, last_name = ?, bio = ?, profile_image = ? WHERE user_id = ?");
        $stmt->bind_param("ssssi", $firstName, $lastName, $bio, $profileImage, $_SESSION['user_id']);
        if ($stmt->execute()) {
            $_SESSION['user_name'] = $firstName;
            $message = 'Profile updated successfully!';
        } else {
            $error = 'Failed to update profile.';
        }
        $stmt->close();
    }
}

// Fetch the profile data for the user we are viewing
$stmt = $conn->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->bind_param("i", $profileUserId);
$stmt->execute();
$viewedUser = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$viewedUser) {
    header('Location: index.php');
    exit();
}

$pageTitle = $isOwnProfile ? 'My Profile' : sanitize($viewedUser['first_name']) . "'s Profile";

// Fetch their reviews
$stmt = $conn->prepare("
    SELECT r.*, p.product_name
    FROM reviews r
    JOIN products p ON r.product_id = p.product_id
    WHERE r.user_id = ?
    ORDER BY r.created_at DESC
");
$stmt->bind_param("i", $profileUserId);
$stmt->execute();
$reviews = $stmt->get_result();
$stmt->close();

// Fetch their orders (only if it's your own profile)
$orders = null;
if ($isOwnProfile) {
    $stmt = $conn->prepare("SELECT * FROM orders WHERE user_id = ? ORDER BY created_at DESC LIMIT 5");
    $stmt->bind_param("i", $profileUserId);
    $stmt->execute();
    $orders = $stmt->get_result();
    $stmt->close();
}

$conn->close();

include 'includes/header.php';
?>

<div class="profile-container">
    <h1><?= $isOwnProfile ? 'My Profile' : sanitize($viewedUser['first_name'] . ' ' . $viewedUser['last_name']) . "'s Profile" ?></h1>

    <?php if ($message): ?>
        <div class="alert alert-success"><?= $message ?></div>
    <?php endif; ?>
    
    <?php if ($error): ?>
        <div class="alert alert-error"><?= $error ?></div>
    <?php endif; ?>

    <div class="profile-grid">
        
        <?php if ($isOwnProfile): ?>
        <!-- EDIT MY PROFILE -->
        <div class="profile-card">
            <h2><i class="fas fa-user-edit"></i> Edit Profile</h2>
            <form method="POST" class="profile-form" enctype="multipart/form-data">
                <div class="profile-avatar-preview">
                    <img src="assets/<?= sanitize($viewedUser['profile_image']) ?>" alt="Profile Image" onerror="this.src='https://via.placeholder.com/150?text=User'">
                </div>
                <div class="form-group">
                    <label for="profile_image" style="position: static; transform: none; margin-bottom: 8px; display: block;">Change Profile Picture</label>
                    <input type="file" name="profile_image" id="profile_image" accept="image/*">
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <input type="text" name="first_name" id="first_name" value="<?= sanitize($viewedUser['first_name']) ?>" required>
                        <label for="first_name">First Name</label>
                    </div>
                    <div class="form-group">
                        <input type="text" name="last_name" id="last_name" value="<?= sanitize($viewedUser['last_name']) ?>" required>
                        <label for="last_name">Last Name</label>
                    </div>
                </div>
                <div class="form-group">
                    <textarea name="bio" id="bio" rows="4"><?= sanitize($viewedUser['bio'] ?? '') ?></textarea>
                    <label for="bio">Bio</label>
                </div>
                <button type="submit" class="btn-primary">Save Changes</button>
            </form>
        </div>
        <?php else: ?>
        <!-- VIEWING SOMEONE ELSE'S PROFILE -->
        <div class="profile-card">
            <h2><i class="fas fa-user-circle"></i> About <?= sanitize($viewedUser['first_name']) ?></h2>
            <div class="profile-avatar-preview">
                <img src="assets/<?= sanitize($viewedUser['profile_image']) ?>" alt="Profile Image" onerror="this.src='https://via.placeholder.com/150?text=User'">
            </div>
            <div class="public-profile-info">
                <h3><?= sanitize($viewedUser['first_name'] . ' ' . $viewedUser['last_name']) ?></h3>
                <p class="joined-date"><i class="fas fa-calendar"></i> Joined <?= date('F Y', strtotime($viewedUser['created_at'])) ?></p>
                <p class="user-bio">"<?= sanitize($viewedUser['bio'] ?? 'This user has not written a bio yet.') ?>"</p>
                <a href="messages.php?user=<?= $viewedUser['user_id'] ?>" class="btn-primary" style="display:block; text-align:center; margin-top: 20px;">
                    <i class="fas fa-comment"></i> Send Message
                </a>
            </div>
        </div>
        <?php endif; ?>

        <!-- REVIEWS (visible to everyone) -->
        <div class="profile-card">
            <h2><i class="fas fa-star"></i> <?= $isOwnProfile ? 'My' : sanitize($viewedUser['first_name']) . "'s" ?> Reviews</h2>
            <?php if ($reviews->num_rows === 0): ?>
                <p class="no-data">No reviews yet.</p>
            <?php else: ?>
                <div class="my-reviews">
                    <?php while ($review = $reviews->fetch_assoc()): ?>
                    <div class="my-review-item">
                        <h4><?= sanitize($review['product_name']) ?></h4>
                        <?= getStarRating($review['rating']) ?>
                        <p><?= sanitize($review['review_text']) ?></p>
                    </div>
                    <?php endwhile; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- ORDERS (only visible to the owner) -->
        <?php if ($isOwnProfile && $orders): ?>
        <div class="profile-card full-width">
            <h2><i class="fas fa-shopping-bag"></i> Recent Orders</h2>
            <?php if ($orders->num_rows === 0): ?>
                <p class="no-data">No orders yet.</p>
            <?php else: ?>
                <table class="orders-table">
                    <thead>
                        <tr>
                            <th>Order #</th>
                            <th>Total</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($order = $orders->fetch_assoc()): ?>
                        <tr>
                            <td><?= sanitize($order['order_number']) ?></td>
                            <td><?= formatPrice($order['total_amount']) ?></td>
                            <td><span class="status <?= $order['status'] ?>"><?= ucfirst($order['status']) ?></span></td>
                            <td><?= date('M d, Y', strtotime($order['created_at'])) ?></td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    </div>
</div>

<?php include 'includes/footer.php'; ?>