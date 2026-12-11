<?php
require_once 'includes/functions.php';
requireLogin();

$baseUrl = '';
$conn = getConnection();

// ==========================================
// HANDLE MARKING NOTIFICATIONS AS READ
// ==========================================
if (isset($_GET['read_notif'])) {
    $readParam = $_GET['read_notif'];
    if ($readParam === 'all') {
        markAllUserNotificationsAsRead((int)$_SESSION['user_id']);
        header('Location: profile.php#order-history');
    } else {
        $notifOrderId = filter_var($readParam, FILTER_VALIDATE_INT);
        if ($notifOrderId && $notifOrderId > 0) {
            markOrderNotificationsAsRead($_SESSION['user_id'], $notifOrderId);
            header('Location: profile.php?highlight=' . (int)$notifOrderId . '#order-' . (int)$notifOrderId);
        } else {
            markAllUserNotificationsAsRead((int)$_SESSION['user_id']);
            header('Location: profile.php#order-history');
        }
    }
    exit();
}

$highlightOrderId = filter_var($_GET['highlight'] ?? 0, FILTER_VALIDATE_INT);

$profileUserId = filter_var(
    $_GET['id'] ?? $_SESSION['user_id'],
    FILTER_VALIDATE_INT
);

if ($profileUserId === false || $profileUserId <= 0) {
    header('Location: index.php');
    exit();
}

$isOwnProfile = ($profileUserId === (int)$_SESSION['user_id']);

$message = $_SESSION['profile_msg'] ?? '';
$error = $_SESSION['profile_err'] ?? '';
unset($_SESSION['profile_msg'], $_SESSION['profile_err']);

// Fetch profile information
$stmt = $conn->prepare("
    SELECT user_id, first_name, last_name, email, pending_email, email_verified, role, bio, profile_image, created_at
    FROM users
    WHERE user_id = ?
");

$stmt->bind_param("i", $profileUserId);
$stmt->execute();

$viewedUser = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$viewedUser) {
    $conn->close();
    header('Location: index.php');
    exit();
}

// Handle customer order cancellation (pending orders only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isOwnProfile && isset($_POST['cancel_order'])) {
    if (!verifyCsrfToken()) {
        $_SESSION['profile_err'] = 'Invalid form submission. Please refresh the page and try again.';
    } else {
        $cancelOrderId = filter_var($_POST['order_id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$cancelOrderId || $cancelOrderId <= 0) {
            $_SESSION['profile_err'] = 'Invalid order selected.';
        } else {
            $cancelResult = cancelOrderAndRestock(
                $conn,
                (int)$cancelOrderId,
                (int)$_SESSION['user_id'],
                ['pending']
            );
            if ($cancelResult['success']) {
                $_SESSION['profile_msg'] = 'Your order has been cancelled and item stock was restored.';
            } else {
                $_SESSION['profile_err'] = $cancelResult['message'];
            }
        }
    }

    $conn->close();
    header('Location: profile.php#order-history');
    exit();
}

// Handle resending pending email-change verification (for Owner or pending banner)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isOwnProfile && isset($_POST['resend_pending_email'])) {
    if (!verifyCsrfToken()) {
        $_SESSION['profile_err'] = 'Invalid form submission. Please refresh the page and try again.';
    } elseif (empty($viewedUser['pending_email'])) {
        $_SESSION['profile_err'] = 'No pending email change found.';
    } else {
        $fullName = trim($viewedUser['first_name'] . ' ' . $viewedUser['last_name']);
        $res = createAndSendVerificationEmail(
            $conn,
            (int)$_SESSION['user_id'],
            $viewedUser['pending_email'],
            $fullName,
            'email_change'
        );
        if ($res['success']) {
            $_SESSION['profile_msg'] = 'Verification link resent to ' . $viewedUser['pending_email'] . '.';
        } else {
            $_SESSION['profile_err'] = $res['error'];
        }
    }

    $conn->close();
    header('Location: profile.php');
    exit();
}

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isOwnProfile) {

    // CSRF protection
    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page and try again.';
    } else {

        // Get submitted information
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName = trim($_POST['last_name'] ?? '');
        $submittedEmail = trim($_POST['email'] ?? $viewedUser['email']);
        $bio = trim($_POST['bio'] ?? '');
        $emailChanged = (strcasecmp($submittedEmail, $viewedUser['email']) !== 0);

        // Validate text fields
        if ($firstName === '' || $lastName === '' || $submittedEmail === '') {
            $error = 'First name, last name, and email address are required.';
        } elseif (strlen($firstName) > 50 || strlen($lastName) > 50 || strlen($submittedEmail) > 100) {
            $error = 'One or more fields exceed the allowed character limit.';
        } elseif (strlen($bio) > 500) {
            $error = 'Bio must not exceed 500 characters.';
        } elseif ($emailChanged) {
            $emailCheck = validateEmailAddress($submittedEmail);
            if (!$emailCheck['valid']) {
                $error = $emailCheck['error'];
            }
        }

        if (empty($error) && $emailChanged) {
            $dupStmt = $conn->prepare(
                "SELECT user_id FROM users WHERE (email = ? OR pending_email = ?) AND user_id != ?"
            );
            $uid = (int)$_SESSION['user_id'];
            $dupStmt->bind_param("ssi", $submittedEmail, $submittedEmail, $uid);
            $dupStmt->execute();
            $dupUser = $dupStmt->get_result()->fetch_assoc();
            $dupStmt->close();

            if ($dupUser) {
                $error = 'That email address is already in use by another account.';
            }
        }

        $profileImage = $viewedUser['profile_image'];
        $newUploadedFile = null;

        // Handle profile picture upload
        if (
            empty($error) &&
            isset($_FILES['profile_image']) &&
            $_FILES['profile_image']['error'] !== UPLOAD_ERR_NO_FILE
        ) {

            if ($_FILES['profile_image']['error'] !== UPLOAD_ERR_OK) {
                $error = 'There was an error uploading your image.';
            } elseif ($_FILES['profile_image']['size'] > 2 * 1024 * 1024) {
                $error = 'Profile picture must not exceed 2 MB.';
            } elseif (!is_uploaded_file($_FILES['profile_image']['tmp_name'])) {
                $error = 'Invalid uploaded file.';
            } else {

                // Check the actual file MIME type
                $fileType = detectImageMimeType($_FILES['profile_image']['tmp_name']);

                $allowedTypes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/gif'  => 'gif'
                ];

                if (!isset($allowedTypes[$fileType])) {
                    $error = 'Invalid file type. Only JPG, PNG, and GIF are allowed.';
                } else {

                    // Verify that the file is a valid image
                    $imageInfo = getimagesize($_FILES['profile_image']['tmp_name']);

                    if ($imageInfo === false || $imageInfo['mime'] !== $fileType) {
                        $error = 'The uploaded file is not a valid image.';
                    } else {

                        // Generate a random filename
                        $extension = $allowedTypes[$fileType];

                        $newFileName = 'user_' . $_SESSION['user_id'] . '_' .
                            bin2hex(random_bytes(16)) . '.' . $extension;

                        $uploadDirectory = __DIR__ . '/assets/';
                        $uploadPath = $uploadDirectory . $newFileName;

                        if (
                            move_uploaded_file(
                                $_FILES['profile_image']['tmp_name'],
                                $uploadPath
                            )
                        ) {
                            $profileImage = $newFileName;
                            $newUploadedFile = $uploadPath;
                        } else {
                            $error = 'Failed to upload image.';
                        }
                    }
                }
            }
        }

        // Update profile information
        if (empty($error)) {

            if ($emailChanged) {
                $keepVerifiedForOwner = ($viewedUser['role'] === 'owner') ? 1 : 0;
                $stmt = $conn->prepare("
                    UPDATE users
                    SET first_name = ?,
                        last_name = ?,
                        bio = ?,
                        profile_image = ?,
                        pending_email = ?,
                        email_verified = ?
                    WHERE user_id = ?
                ");

                $stmt->bind_param(
                    "sssssii",
                    $firstName,
                    $lastName,
                    $bio,
                    $profileImage,
                    $submittedEmail,
                    $keepVerifiedForOwner,
                    $_SESSION['user_id']
                );
            } else {
                $stmt = $conn->prepare("
                    UPDATE users
                    SET first_name = ?,
                        last_name = ?,
                        bio = ?,
                        profile_image = ?
                    WHERE user_id = ?
                ");

                $stmt->bind_param(
                    "ssssi",
                    $firstName,
                    $lastName,
                    $bio,
                    $profileImage,
                    $_SESSION['user_id']
                );
            }

            if ($stmt->execute()) {

                $_SESSION['user_name'] = $firstName;

                // Delete old uploaded profile picture
                $oldImage = $viewedUser['profile_image'];

                if (
                    $oldImage !== $profileImage &&
                    preg_match(
                        '/^user_' . preg_quote((string)$_SESSION['user_id'], '/') . '_[a-f0-9]+\\.(jpg|png|gif)$/i',
                        $oldImage
                    )
                ) {
                    $oldImagePath = __DIR__ . '/assets/' . $oldImage;

                    if (is_file($oldImagePath)) {
                        unlink($oldImagePath);
                    }
                }

                // Refresh displayed profile data
                $viewedUser['first_name'] = $firstName;
                $viewedUser['last_name'] = $lastName;
                $viewedUser['bio'] = $bio;
                $viewedUser['profile_image'] = $profileImage;

                if ($emailChanged) {
                    $viewedUser['pending_email'] = $submittedEmail;
                    $fullName = trim($firstName . ' ' . $lastName);
                    $mailRes = createAndSendVerificationEmail(
                        $conn,
                        (int)$_SESSION['user_id'],
                        $submittedEmail,
                        $fullName,
                        'email_change'
                    );

                    if ($viewedUser['role'] !== 'owner') {
                        if ($mailRes['success']) {
                            $_SESSION['verify_notice'] = 'Please verify your new email address (' . $submittedEmail . ') to continue using your account.';
                        } else {
                            $_SESSION['verify_error'] = $mailRes['error'];
                        }
                        $stmt->close();
                        $conn->close();
                        header('Location: auth/verify_pending.php');
                        exit();
                    }

                    $message = $mailRes['success']
                        ? 'Profile updated. A verification link was sent to ' . $submittedEmail . ' (your email updates once verified).'
                        : 'Profile saved, but the verification email could not be sent: ' . $mailRes['error'];
                } else {
                    $message = 'Profile updated successfully!';
                }

            } else {
                $error = 'Failed to update profile.';

                // Remove newly uploaded file if database update failed
                if ($newUploadedFile && is_file($newUploadedFile)) {
                    unlink($newUploadedFile);
                }
            }

            $stmt->close();
        }
    }
}

// Safely display profile image filename
$profileImageName = basename($viewedUser['profile_image'] ?? '');
$profileImagePath = 'assets/' . $profileImageName;

// Page title
$pageTitle = $isOwnProfile
    ? 'My Profile'
    : sanitize($viewedUser['first_name']) . "'s Profile";

// Fetch reviews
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

// Fetch recent orders (owner only)
$orders = null;

if ($isOwnProfile) {
    $stmt = $conn->prepare("
        SELECT order_id, order_number, total_amount, payment_method, status, created_at
        FROM orders
        WHERE user_id = ?
        ORDER BY created_at DESC
        LIMIT 25
    ");

    $stmt->bind_param("i", $profileUserId);
    $stmt->execute();
    $orders = $stmt->get_result();
    $stmt->close();
}

$conn->close();

include 'includes/header.php';
?>

<div class="profile-container">
    <h1>
        <?= $isOwnProfile
            ? 'My Profile'
            : sanitize($viewedUser['first_name'] . ' ' . $viewedUser['last_name']) . "'s Profile" ?>
    </h1>

    <?php if ($message): ?>
        <div class="alert alert-success">
            <?= sanitize($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-error">
            <?= sanitize($error) ?>
        </div>
    <?php endif; ?>

    <div class="profile-grid">

        <?php if ($isOwnProfile): ?>
        <!-- EDIT MY PROFILE -->
        <div class="profile-card">
            <h2><i class="fas fa-user-edit"></i> Edit Profile</h2>

            <?php if (!empty($viewedUser['pending_email'])): ?>
                <div class="alert alert-error" style="border-left: 4px solid var(--primary); background: rgba(230, 126, 34, 0.12); color: var(--text-main); margin-bottom: 16px;">
                    <p style="margin: 0 0 8px;">
                        <strong>Pending Email Verification:</strong>
                        <?= sanitize($viewedUser['pending_email']) ?> is not verified yet. Your account will switch to this email once verified.
                    </p>
                    <form method="POST" style="margin: 0;">
                        <?= csrfField() ?>
                        <button type="submit" name="resend_pending_email" value="1" class="btn-receipt-sm">
                            Resend Verification Email
                        </button>
                    </form>
                </div>
            <?php endif; ?>

            <form method="POST" class="profile-form" enctype="multipart/form-data">

                <?= csrfField() ?>

                <div class="profile-avatar-preview">
                    <img
                        src="<?= sanitize(getUserAvatar($viewedUser['profile_image'] ?? '')) ?>"
                        alt="Profile Image"
                        onerror="this.onerror=null;this.src='assets/default.png'"
                    >
                </div>

                <div class="form-group">
                    <label for="profile_image" style="position: static; transform: none; margin-bottom: 8px; display: block;">
                        Change Profile Picture
                    </label>

                    <input
                        type="file"
                        name="profile_image"
                        id="profile_image"
                        accept=".jpg,.jpeg,.png,.gif,image/jpeg,image/png,image/gif"
                    >
                    <small>JPG, PNG, or GIF. Maximum file size: 2 MB.</small>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <input
                            type="text"
                            name="first_name"
                            id="first_name"
                            value="<?= sanitize($viewedUser['first_name']) ?>"
                            maxlength="50"
                            required
                        >
                        <label for="first_name">First Name</label>
                    </div>

                    <div class="form-group">
                        <input
                            type="text"
                            name="last_name"
                            id="last_name"
                            value="<?= sanitize($viewedUser['last_name']) ?>"
                            maxlength="50"
                            required
                        >
                        <label for="last_name">Last Name</label>
                    </div>
                </div>

                <div class="form-group">
                    <input
                        type="email"
                        name="email"
                        id="profile_email"
                        value="<?= sanitize($viewedUser['email']) ?>"
                        maxlength="100"
                        required
                    >
                    <label for="profile_email">Email Address</label>
                    <small style="color: var(--text-muted); display: block; margin-top: 4px;">
                        Changing your email requires verifying the new address.
                    </small>
                </div>

                <div class="form-group">
                    <textarea
                        name="bio"
                        id="bio"
                        rows="4"
                        maxlength="500"
                    ><?= sanitize($viewedUser['bio'] ?? '') ?></textarea>
                    <label for="bio">Bio</label>
                </div>

                <button type="submit" class="btn-primary">Save Changes</button>
            </form>
        </div>

        <?php else: ?>
        <!-- VIEWING SOMEONE ELSE'S PROFILE -->
        <div class="profile-card">
            <h2>
                <i class="fas fa-user-circle"></i>
                About <?= sanitize($viewedUser['first_name']) ?>
            </h2>

            <div class="profile-avatar-preview">
                <img
                    src="<?= sanitize(getUserAvatar($viewedUser['profile_image'] ?? '')) ?>"
                    alt="Profile Image"
                    onerror="this.onerror=null;this.src='assets/default.png'"
                >
            </div>

            <div class="public-profile-info">
                <h3>
                    <?= sanitize($viewedUser['first_name'] . ' ' . $viewedUser['last_name']) ?>
                </h3>

                <p class="joined-date">
                    <i class="fas fa-calendar"></i>
                    Joined <?= date('F Y', strtotime($viewedUser['created_at'])) ?>
                </p>

                <p class="user-bio">
                    "<?= sanitize($viewedUser['bio'] ?? 'This user has not written a bio yet.') ?>"
                </p>

                <a
                    href="messages.php?user=<?= (int)$viewedUser['user_id'] ?>"
                    class="btn-primary"
                    style="display:block; text-align:center; margin-top: 20px;"
                >
                    <i class="fas fa-comment"></i> Send Message
                </a>
            </div>
        </div>
        <?php endif; ?>

        <!-- REVIEWS -->
        <div class="profile-card">
            <h2>
                <i class="fas fa-star"></i>
                <?= $isOwnProfile
                    ? 'My'
                    : sanitize($viewedUser['first_name']) . "'s" ?>
                Reviews
            </h2>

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

        <!-- ORDERS (OWNER ONLY) -->
        <?php if ($isOwnProfile && $orders): ?>
        <div class="profile-card full-width" id="order-history">
            <h2>
                <i class="fas fa-shopping-bag"></i> Recent Orders
            </h2>

            <?php if ($orders->num_rows === 0): ?>
                <p class="no-data">No orders yet.</p>
            <?php else: ?>
                <table class="orders-table">
                    <thead>
                        <tr>
                            <th>Order #</th>
                            <th>Total</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php while ($order = $orders->fetch_assoc()): ?>
                        <tr id="order-<?= (int)$order['order_id'] ?>" class="<?= ($highlightOrderId && $highlightOrderId === (int)$order['order_id']) ? 'order-row-highlight' : '' ?>">
                            <td><?= sanitize($order['order_number']) ?></td>
                            <td><?= formatPrice($order['total_amount']) ?></td>
                            <td><?= $order['payment_method'] === 'gcash' ? 'GCash' : 'COD' ?></td>
                            <td>
                                <span class="status <?= sanitize($order['status']) ?>">
                                    <?= sanitize(ucfirst($order['status'])) ?>
                                </span>
                            </td>
                            <td><?= date('M d, Y', strtotime($order['created_at'])) ?></td>
                            <td>
                                <div class="order-action-btns">
                                    <a href="receipt.php?id=<?= (int)$order['order_id'] ?>" class="btn-receipt-sm">
                                        <i class="fas fa-receipt"></i> Receipt
                                    </a>
                                    <?php if ($order['status'] === 'pending'): ?>
                                        <form method="POST" action="profile.php#order-history" style="display:inline;" onsubmit="return confirm('Are you sure you want to cancel this pending order?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="order_id" value="<?= (int)$order['order_id'] ?>">
                                            <button type="submit" name="cancel_order" value="1" class="btn-cancel-sm">
                                                Cancel
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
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