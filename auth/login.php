<?php
require_once __DIR__ . '/../includes/functions.php';

if (isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$error = $_SESSION['auth_suspended_msg'] ?? '';
$showSuspendedContact = !empty($_SESSION['auth_suspended_flag']);
$suspendedAccountEmail = $_SESSION['auth_suspended_email'] ?? '';
unset($_SESSION['auth_suspended_msg'], $_SESSION['auth_suspended_flag'], $_SESSION['auth_suspended_email']);

if ($error === '' && isset($_GET['suspended']) && $_GET['suspended'] === '1') {
    $error = formatSuspensionMessage('');
    $showSuspendedContact = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Verify CSRF token
    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page and try again.';
    } else {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($email) || empty($password)) {
            $error = 'Please fill in all fields';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address';
        } else {
            $conn = getConnection();

            $stmt = $conn->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();

            $result = $stmt->get_result();

            if ($user = $result->fetch_assoc()) {
                if (password_verify($password, $user['password_hash'])) {

                    if ((int)($user['is_banned'] ?? 0) === 1) {
                        $error = formatSuspensionMessage($user['ban_reason'] ?? '');
                        $showSuspendedContact = true;
                        $suspendedAccountEmail = $user['email'] ?? $email;
                    } else {
                        // Regenerate session ID to prevent session fixation
                        session_regenerate_id(true);

                        $_SESSION['user_id'] = $user['user_id'];
                        $_SESSION['user_name'] = $user['first_name'];
                        $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);

                        // Generate a new CSRF token after login
                        unset($_SESSION['csrf_token']);

                        $stmt->close();
                        $conn->close();

                        if ((int)($user['email_verified'] ?? 1) === 0 && ($user['role'] ?? 'customer') !== 'owner') {
                            header('Location: verify_pending.php');
                            exit();
                        }

                        header('Location: ../index.php');
                        exit();
                    }
                } else {
                    $error = 'Invalid email or password';
                }
            } else {
                $error = 'Invalid email or password';
            }

            $stmt->close();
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
    <title>Login - SipHappens Coffee</title>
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

            <?php if ($error): ?>
                <div class="alert alert-error">
                    <p style="margin: 0;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php if ($showSuspendedContact): ?>
                        <?php
                        $appealSubject = 'Account Review / Unsuspension Request - SipHappens Coffee';
                        $appealBody = "Hello SipHappens Owner,\n\nI would like to request a review of my suspended account."
                            . ($suspendedAccountEmail !== '' ? "\nAccount Email: " . $suspendedAccountEmail : '')
                            . "\n\nThank you.";
                        $mailtoHref = 'mailto:siphappens.online@gmail.com?subject=' . rawurlencode($appealSubject) . '&body=' . rawurlencode($appealBody);
                        ?>
                        <div style="margin-top: 10px;">
                            <a
                                href="<?= htmlspecialchars($mailtoHref, ENT_QUOTES, 'UTF-8') ?>"
                                style="display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; background: var(--primary); color: #fff; border-radius: 5px; font-size: 0.84rem; font-weight: 600; text-decoration: none;"
                            >
                                <i class="fas fa-envelope"></i> Request Account Review (siphappens.online@gmail.com)
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="auth-form">

                <?= csrfField() ?>

                <div class="form-group">
                    <input type="email" name="email" id="email" required>
                    <label for="email">Email Address</label>
                </div>

                <div class="form-group">
                    <input type="password" name="password" id="password" required>
                    <label for="password">Password</label>
                </div>

                <button type="submit" class="auth-button">Sign In</button>
            </form>

            <p class="auth-switch">
                Don't have an account? <a href="register.php">Create Account</a>
            </p>
            <p class="auth-switch" style="margin-top: 8px; font-size: 0.85rem;">
                Need a verification link? <a href="resend_verification.php">Resend Verification Email</a>
            </p>
        </div>
    </div>
</body>
</html>