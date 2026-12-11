<?php
require_once __DIR__ . '/../includes/functions.php';

if (isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$error = '';
$showRecoveryHint = false;

$firstName = '';
$lastName  = '';
$email     = '';
$role      = 'customer';
$adminCode = '';

/*
|--------------------------------------------------------------------------
| Admin invitation attempt limit
|--------------------------------------------------------------------------
| IP-keyed 5-second throttle that avoids creating an authenticated PHP
| session cookie before signup succeeds. The invitation itself is also
| protected by one-time use and expiration checks in the database.
*/
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['role'] ?? '') === 'admin'
) {
    $ipHash = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $lockFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'sh_admin_attempt_' . $ipHash . '.txt';
    $lastAttempt = @file_get_contents($lockFile);
    if ($lastAttempt !== false && ctype_digit(trim($lastAttempt)) && (time() - (int)trim($lastAttempt)) < 5) {
        $error = 'Please wait 5 seconds before trying an admin code again.';
    } else {
        @file_put_contents($lockFile, (string)time(), LOCK_EX);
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
        strlen($firstName) > 50 ||
        strlen($lastName) > 50 ||
        strlen($email) > 100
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
        $emailCheck = validateEmailAddress($email);
        if (!$emailCheck['valid']) {
            $error = $emailCheck['error'];
        }
    }

    if ($error === '') {
        $conn = getConnection();

        $transactionStarted = false;

        try {
            /*
             * Start a transaction so account creation and invitation
             * redemption succeed or fail together.
             */
            $conn->begin_transaction();
            $transactionStarted = true;

            // Check whether the email is already registered or pending on another account.
            $stmt = $conn->prepare(
                "SELECT user_id, first_name, last_name, email, password_hash, role, is_banned, email_verified, session_version
                 FROM users
                 WHERE email = ? OR pending_email = ?
                 FOR UPDATE"
            );

            $stmt->bind_param("ss", $email, $email);
            $stmt->execute();

            $existingUser = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($existingUser) {
                // Safe recovery path for an existing unverified account when the owner proves password ownership
                if (
                    (int)($existingUser['is_banned'] ?? 0) === 0 &&
                    (int)($existingUser['email_verified'] ?? 1) === 0 &&
                    ($existingUser['role'] ?? 'customer') !== 'owner' &&
                    strcasecmp($existingUser['email'], $email) === 0 &&
                    password_verify($password, $existingUser['password_hash'])
                ) {
                    $conn->commit();
                    $transactionStarted = false;

                    startAuthenticatedSession($existingUser, false);

                    $fullName = trim($existingUser['first_name'] . ' ' . $existingUser['last_name']);
                    $sendRes = createAndSendVerificationEmail($conn, (int)$existingUser['user_id'], $existingUser['email'], $fullName, 'registration');
                    if ($sendRes['success']) {
                        $_SESSION['verify_notice'] = 'Your account is awaiting verification. We sent a new verification link to your email address.';
                    } else {
                        $_SESSION['verify_error'] = $sendRes['error'];
                    }

                    $conn->close();
                    header('Location: verify_pending.php');
                    exit();
                }

                // Neutral rejection avoids revealing account existence, verification, or ban status
                throw new RuntimeException('ACCOUNT_UNAVAILABLE');
            }

            $codeId = null;

            /*
             * Validate and lock the invitation.
             * Invitation codes are stored as SHA-256 hashes (matching admin_codes.php).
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

            // All newly registered accounts (both customer and invite-redeemed admin) require email verification.
            $emailVerified = 0;

            // Create the account.
            $userCode = allocateReferenceCode($conn, 'users');
            $stmt = $conn->prepare(
                "INSERT INTO users
                    (user_code, first_name, last_name, email, password_hash, role, email_verified, session_version)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1)"
            );

            $stmt->bind_param(
                "ssssssi",
                $userCode,
                $firstName,
                $lastName,
                $email,
                $passwordHash,
                $role,
                $emailVerified
            );

            $stmt->execute();

            $newUserId = (int)$stmt->insert_id;
            $stmt->close();

            // Preserve trg_user_registration_log on hosts without MySQL triggers
            if (!hasDatabaseTrigger($conn, 'trg_user_registration_log')) {
                $activityLogCode = allocateReferenceCode($conn, 'activity_log');
                $logDesc = 'New user registered: ' . $firstName . ' ' . $lastName . ' (' . $email . ')';
                $logStmt = $conn->prepare(
                    "INSERT INTO activity_log (activity_log_code, user_id, action_type, description, created_at)
                     VALUES (?, ?, 'USER_REGISTERED', ?, NOW())"
                );
                $logStmt->bind_param("sis", $activityLogCode, $newUserId, $logDesc);
                $logStmt->execute();
                $logStmt->close();
            }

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

            // Log in the newly registered user into a restricted unverified session until email is verified.
            startAuthenticatedSession([
                'user_id' => $newUserId,
                'first_name' => $firstName,
                'role' => $role,
                'email_verified' => 0,
                'session_version' => 1
            ], false);

            $fullName = trim($firstName . ' ' . $lastName);
            $sendRes = createAndSendVerificationEmail($conn, $newUserId, $email, $fullName, 'registration');
            if ($sendRes['success']) {
                $_SESSION['verify_notice'] = 'We sent a verification link to your email address. Please check your inbox (and spam folder) to verify your account.';
            } else {
                $_SESSION['verify_error'] = $sendRes['error'];
            }
            $conn->close();
            header('Location: verify_pending.php');
            exit();

        } catch (Throwable $e) {
            if ($transactionStarted) {
                $conn->rollback();
                $transactionStarted = false;
            }

            if ($e->getMessage() === 'ACCOUNT_UNAVAILABLE') {
                $error = 'We could not complete registration with that email address.';
                $showRecoveryHint = true;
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
                    <?php if ($showRecoveryHint): ?>
                        <div style="margin-top: 8px; font-size: 0.86rem;">
                            Already started registering?
                            <a href="login.php" style="color: var(--primary); text-decoration: underline;">Sign in</a>
                            or
                            <a href="resend_verification.php" style="color: var(--primary); text-decoration: underline;">resend verification email</a>.
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="auth-form" id="registerForm">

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
                        maxlength="100"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder=" "
                        required
                    >
                    <label for="email">Email Address</label>
                    <small id="emailClientError" style="color: var(--error); display: none; margin-top: 4px;"></small>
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
        var form = document.getElementById('registerForm');
        var emailInput = document.getElementById('email');
        var emailErr = document.getElementById('emailClientError');
        var disposable = [
            'mailinator.com', 'guerrillamail.com', 'guerrillamail.org', 'guerrillamail.net',
            '10minutemail.com', '10minutemail.net', 'tempmail.com', 'temp-mail.org',
            'throwawaymail.com', 'yopmail.com', 'yopmail.fr', 'trashmail.com',
            'fakeinbox.com', 'getnada.com', 'dispostable.com', 'sharklasers.com',
            'grr.la', 'maildrop.cc', 'mintemail.com', 'mohmal.com',
            'emailondeck.com', 'burnermail.io', 'tempail.com', 'spamgourmet.com'
        ];

        function toggle() {
            var isAdmin = roleSelect.value === 'admin';

            group.style.display = isAdmin ? 'block' : 'none';
            input.required = isAdmin;
        }

        function validateClientEmail() {
            if (!emailInput || !emailErr) return true;
            var val = emailInput.value.trim();
            var re = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
            emailErr.style.display = 'none';
            emailErr.textContent = '';

            if (!re.test(val)) {
                emailErr.textContent = 'Please enter a valid email address.';
                emailErr.style.display = 'block';
                return false;
            }
            var domain = val.split('@').pop().toLowerCase();
            for (var i = 0; i < disposable.length; i++) {
                if (domain === disposable[i] || domain.endsWith('.' + disposable[i])) {
                    emailErr.textContent = 'Disposable or temporary email addresses are not allowed.';
                    emailErr.style.display = 'block';
                    return false;
                }
            }
            return true;
        }

        if (emailInput) {
            emailInput.addEventListener('blur', validateClientEmail);
        }
        if (form) {
            form.addEventListener('submit', function (e) {
                if (!validateClientEmail()) {
                    e.preventDefault();
                    emailInput.focus();
                }
            });
        }

        roleSelect.addEventListener('change', toggle);
        toggle();
    })();
    </script>
</body>
</html>
