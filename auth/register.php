
<?php
require_once __DIR__ . '/../includes/functions.php';

if (isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$error = '';

$firstName = '';
$lastName  = '';
$email     = '';
$role      = 'customer';
$adminCode = '';

/*
|--------------------------------------------------------------------------
| Admin invitation attempt limit
|--------------------------------------------------------------------------
| This is a basic session-level delay. The invitation itself is also
| protected by one-time use and expiration checks in the database.
*/
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['role'] ?? '') === 'admin'
) {
    if (
        isset($_SESSION['last_admin_attempt']) &&
        (time() - $_SESSION['last_admin_attempt']) < 5
    ) {
        $error = 'Please wait 5 seconds before trying an admin code again.';
    } else {
        $_SESSION['last_admin_attempt'] = time();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName  = trim($_POST['last_name'] ?? '');
    $email     = trim($_POST['email'] ?? '');

    $role = ($_POST['role'] ?? 'customer') === 'admin'
        ? 'admin'
        : 'customer';

    $adminCode = trim($_POST['admin_code'] ?? '');

    $password        = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page and try again.';
    } elseif (
        empty($firstName) ||
        empty($lastName) ||
        empty($email) ||
        empty($password) ||
        empty($confirmPassword)
    ) {
        $error = 'Please fill in all fields.';
    } elseif (
        strlen($firstName) > 100 ||
        strlen($lastName) > 100 ||
        strlen($email) > 255
    ) {
        $error = 'One or more fields are too long.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters.';
    } elseif ($role === 'admin' && $adminCode === '') {
        $error = 'Admin invite code is required.';
    } elseif ($role === 'admin' && strlen($adminCode) > 128) {
        $error = 'Invalid admin invite code.';
    } else {
        $conn = getConnection();

        $transactionStarted = false;

        try {
            /*
             * Start a transaction so account creation and invitation
             * redemption succeed or fail together.
             */
            $conn->begin_transaction();
            $transactionStarted = true;

            // Check whether the email is already registered.
            $stmt = $conn->prepare(
                "SELECT user_id
                 FROM users
                 WHERE email = ?
                 FOR UPDATE"
            );

            $stmt->bind_param("s", $email);
            $stmt->execute();

            $existingUser = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $codeRow = null;

            // Validate admin invite code if registering as admin
            if ($role === 'admin') {
                if ($adminCode === '') {
                    $error = 'Admin invite code is required.';
                } else {
                    // SECURITY: Fetch all unused codes and verify the hash
                    $stmt = $conn->prepare("SELECT code_id, code FROM admin_codes WHERE is_used = 0");
                    $stmt->execute();
                    $resultCodes = $stmt->get_result();
                    
                    while ($row = $resultCodes->fetch_assoc()) {
                        if (password_verify($adminCode, $row['code'])) {
                            $codeRow = $row;
                            break;
                        }
                    }
                    $stmt->close();

                    if (!$codeRow) {
                        $error = 'Invalid or already-used admin invite code.';
                    }
                }
            }

            if ($existingUser) {
                throw new RuntimeException('EMAIL_EXISTS');
            }

            $codeId = null;

            /*
             * Validate and lock the invitation.
             * New invitation codes are stored as SHA-256 hashes.
             */
            if ($role === 'admin') {
                $codeHash = hash('sha256', $adminCode);

                $stmt = $conn->prepare(
                    "SELECT code_id
                     FROM admin_codes
                     WHERE code = ?
                       AND is_used = 0
                       AND (
                           expires_at IS NULL
                           OR expires_at > NOW()
                       )
                     FOR UPDATE"
                );

                $stmt->bind_param("s", $codeHash);
                $stmt->execute();

                $codeRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$codeRow) {
                    throw new RuntimeException('INVALID_INVITE');
                }

                $codeId = (int)$codeRow['code_id'];
            }

            // Hash the user's password.
            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            if ($passwordHash === false) {
                throw new RuntimeException('PASSWORD_HASH_FAILED');
            }

            // Create the account.
            $stmt = $conn->prepare(
                "INSERT INTO users
                    (first_name, last_name, email, password_hash, role)
                 VALUES (?, ?, ?, ?, ?)"
            );

            $stmt->bind_param(
                "sssss",
                $firstName,
                $lastName,
                $email,
                $passwordHash,
                $role
            );

            $stmt->execute();

            $newUserId = (int)$stmt->insert_id;
            $stmt->close();

            /*
             * Redeem the invitation.
             * The row is locked above, and this update also checks
             * that the code is still unused and has not expired.
             */
            if ($role === 'admin' && $codeId !== null) {
                $stmt = $conn->prepare(
                    "UPDATE admin_codes
                     SET is_used = 1,
                         used_by = ?,
                         redeemed_at = NOW()
                     WHERE code_id = ?
                       AND is_used = 0
                       AND (
                           expires_at IS NULL
                           OR expires_at > NOW()
                       )"
                );

                $stmt->bind_param(
                    "ii",
                    $newUserId,
                    $codeId
                );

                $stmt->execute();

                if ($stmt->affected_rows !== 1) {
                    $stmt->close();
                    throw new RuntimeException('INVITE_REDEMPTION_FAILED');
                }

                $stmt->close();
            }

            // Commit account creation and invitation redemption together.
            $conn->commit();
            $transactionStarted = false;

            // Log in the newly registered user.
            session_regenerate_id(true);

            $_SESSION['user_id']   = $newUserId;
            $_SESSION['user_name'] = $firstName;
            $_SESSION['is_admin']  = ($role === 'admin');

            unset($_SESSION['csrf_token']);

            $conn->close();

            header('Location: ../index.php');
            exit();

        } catch (Throwable $e) {
            if ($transactionStarted) {
                $conn->rollback();
                $transactionStarted = false;
            }

            if ($e->getMessage() === 'EMAIL_EXISTS') {
                $error = 'Email already registered.';
            } elseif ($e->getMessage() === 'INVALID_INVITE') {
                $error = 'Invalid, expired, or already-used admin invite code.';
            } else {
                logError(
                    'Registration failed',
                    $e->getMessage()
                );

                $error = 'Registration failed. Please try again.';
            }

            $conn->close();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - SipHappens Coffee</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.2.1/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body class="auth-page">
    <div class="auth-container">
        <div class="auth-box">
            <div class="auth-logo">
                <i class="fas fa-mug-hot"></i>
                <h1>SipHappens <span>Coffee</span></h1>
            </div>

            <h2>Create Account</h2>

            <?php if ($error): ?>
                <div class="alert alert-error">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="auth-form">

                <?= csrfField() ?>

                <div class="form-row">
                    <div class="form-group">
                        <input
                            type="text"
                            name="first_name"
                            id="first_name"
                            maxlength="100"
                            value="<?= htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') ?>"
                            placeholder=" "
                            required
                        >
                        <label for="first_name">First Name</label>
                    </div>

                    <div class="form-group">
                        <input
                            type="text"
                            name="last_name"
                            id="last_name"
                            maxlength="100"
                            value="<?= htmlspecialchars($lastName, ENT_QUOTES, 'UTF-8') ?>"
                            placeholder=" "
                            required
                        >
                        <label for="last_name">Last Name</label>
                    </div>
                </div>

                <div class="form-group">
                    <input
                        type="email"
                        name="email"
                        id="email"
                        maxlength="255"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder=" "
                        required
                    >
                    <label for="email">Email Address</label>
                </div>

                <div class="form-group">
                    <input
                        type="password"
                        name="password"
                        id="password"
                        placeholder=" "
                        required
                    >
                    <label for="password">Password</label>
                </div>

                <div class="form-group">
                    <input
                        type="password"
                        name="confirm_password"
                        id="confirm_password"
                        placeholder=" "
                        required
                    >
                    <label for="confirm_password">Confirm Password</label>
                </div>

                <div class="form-group">
                    <label for="roleSelect" class="select-label">
                        Account Type
                    </label>

                    <select
                        name="role"
                        id="roleSelect"
                        class="form-select"
                        required
                    >
                        <option value="customer" <?= $role === 'customer' ? 'selected' : '' ?>>
                            Customer
                        </option>

                        <option value="admin" <?= $role === 'admin' ? 'selected' : '' ?>>
                            Admin
                        </option>
                    </select>
                </div>

                <div
                    class="form-group"
                    id="adminCodeGroup"
                    style="display: <?= $role === 'admin' ? 'block' : 'none' ?>;"
                >
                    <input
                        type="text"
                        name="admin_code"
                        id="admin_code"
                        maxlength="128"
                        value="<?= htmlspecialchars($adminCode, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder=" "
                    >
                    <label for="admin_code">Admin Invite Code</label>
                </div>

                <button type="submit" class="auth-button">
                    Create Account
                </button>
            </form>

            <p class="auth-switch">
                Already have an account?
                <a href="login.php">Sign In</a>
            </p>
        </div>
    </div>

    <script>
    (function () {
        var roleSelect = document.getElementById('roleSelect');
        var group = document.getElementById('adminCodeGroup');
        var input = document.getElementById('admin_code');

        function toggle() {
            var isAdmin = roleSelect.value === 'admin';

            group.style.display = isAdmin ? 'block' : 'none';
            input.required = isAdmin;
        }

        roleSelect.addEventListener('change', toggle);
        toggle();
    })();
    </script>
</body>
</html>
