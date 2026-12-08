<?php
require_once __DIR__ . '/../includes/functions.php';

if (isLoggedIn()) {
    $acc = getAuthenticatedAccountState();
    if ($acc && ((int)$acc['email_verified'] === 0 && $acc['role'] !== 'owner')) {
        header('Location: verify_pending.php');
        exit();
    }
    header('Location: ../index.php');
    exit();
}

$email = '';
$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page and try again.';
    } else {
        $email = trim($_POST['email'] ?? '');
        $emailCheck = validateEmailAddress($email);

        if (!$emailCheck['valid']) {
            $error = $emailCheck['error'];
        } else {
            $conn = getConnection();
            $stmt = $conn->prepare(
                "SELECT user_id, first_name, last_name, email, pending_email, role, is_banned, email_verified
                 FROM users
                 WHERE email = ? OR pending_email = ?
                 LIMIT 1"
            );
            $stmt->bind_param("ss", $email, $email);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (
                $user &&
                (int)$user['is_banned'] === 0 &&
                ($user['role'] ?? 'customer') !== 'owner' &&
                ((int)$user['email_verified'] === 0 || (!empty($user['pending_email']) && strcasecmp($user['pending_email'], $email) === 0))
            ) {
                $targetEmail = !empty($user['pending_email']) ? $user['pending_email'] : $user['email'];
                $purpose = !empty($user['pending_email']) ? 'email_change' : 'registration';
                $fullName = trim($user['first_name'] . ' ' . $user['last_name']);

                $res = createAndSendVerificationEmail($conn, (int)$user['user_id'], $targetEmail, $fullName, $purpose);
                if (!$res['success']) {
                    if (!empty($res['cooldown']) && (int)$res['cooldown'] > 0) {
                        $error = $res['error'];
                    } else {
                        // Delivery failed (e.g. mail server error) — keep account intact and report cleanly
                        $error = $res['error'];
                    }
                } else {
                    $notice = 'If an unverified account matches that email address, a verification link has been sent. Please check your inbox and spam folder.';
                }
            } else {
                // Neutral response so account existence/status is not leaked
                $notice = 'If an unverified account matches that email address, a verification link has been sent. Please check your inbox and spam folder.';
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
    <title>Resend Verification - SipHappens Coffee</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.2.1/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
</head>
<body class="auth-page">
    <div class="auth-container">
        <div class="auth-box" style="max-width: 460px;">
            <div class="auth-logo">
                <i class="fas fa-envelope-open-text"></i>
                <h1>Resend <span>Verification</span></h1>
            </div>

            <p style="color: var(--text-muted); font-size: 0.9rem; line-height: 1.55; text-align: center; margin-bottom: 18px;">
                Enter the email address you registered with to receive a new verification link.
            </p>

            <?php if ($notice): ?>
                <div class="alert alert-success"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <form method="POST" class="auth-form">
                <?= csrfField() ?>

                <div class="form-group">
                    <input
                        type="email"
                        name="email"
                        id="resend_email"
                        maxlength="100"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder=" "
                        required
                    >
                    <label for="resend_email">Email Address</label>
                </div>

                <button type="submit" class="auth-button">Send Verification Link</button>
            </form>

            <p class="auth-switch">
                Back to <a href="login.php">Sign In</a> or <a href="register.php">Create Account</a>
            </p>
        </div>
    </div>
</body>
</html>
