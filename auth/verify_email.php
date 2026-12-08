<?php
require_once __DIR__ . '/../includes/functions.php';

$token = trim($_GET['token'] ?? '');
$status = 'error';
$message = 'Invalid or missing verification token.';
$targetRedirect = '../index.php';
$storageRedirect = '../index.php';
$autoLoggedIn = false;

if ($token !== '' && ctype_xdigit($token) && strlen($token) === 64) {
    $tokenHash = hash('sha256', $token);
    $conn = getConnection();
    $inTransaction = false;

    try {
        $conn->begin_transaction();
        $inTransaction = true;

        $stmt = $conn->prepare(
            "SELECT v.verification_id, v.user_id, v.email AS target_email, v.purpose,
                    v.expires_at, v.used_at,
                    (v.expires_at <= NOW()) AS is_expired,
                    u.first_name, u.role, u.is_banned, u.session_version,
                    u.email AS current_email, u.pending_email
             FROM email_verifications v
             JOIN users u ON v.user_id = u.user_id
             WHERE v.token_hash = ?
             FOR UPDATE"
        );
        $stmt->bind_param("s", $tokenHash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new RuntimeException('INVALID_TOKEN');
        }
        if ((int)$row['is_banned'] === 1) {
            throw new RuntimeException('USER_BANNED');
        }
        if ($row['used_at'] !== null) {
            throw new RuntimeException('TOKEN_USED');
        }
        if ((int)$row['is_expired'] === 1) {
            throw new RuntimeException('TOKEN_EXPIRED');
        }

        $verificationId = (int)$row['verification_id'];
        $userId = (int)$row['user_id'];
        $targetEmail = $row['target_email'];
        $purpose = $row['purpose'];
        $userRole = $row['role'] ?? 'customer';

        // Mark token as used atomically
        $useStmt = $conn->prepare(
            "UPDATE email_verifications
             SET used_at = NOW()
             WHERE verification_id = ? AND used_at IS NULL"
        );
        $useStmt->bind_param("i", $verificationId);
        $useStmt->execute();
        if ($useStmt->affected_rows !== 1) {
            $useStmt->close();
            throw new RuntimeException('TOKEN_USED');
        }
        $useStmt->close();

        if ($purpose === 'email_change') {
            if (empty($row['pending_email']) || strcasecmp($row['pending_email'], $targetEmail) !== 0) {
                throw new RuntimeException('INVALID_TOKEN');
            }

            $dupStmt = $conn->prepare(
                "SELECT user_id FROM users WHERE email = ? AND user_id != ? FOR UPDATE"
            );
            $dupStmt->bind_param("si", $targetEmail, $userId);
            $dupStmt->execute();
            $dup = $dupStmt->get_result()->fetch_assoc();
            $dupStmt->close();

            if ($dup) {
                throw new RuntimeException('EMAIL_TAKEN');
            }

            $updStmt = $conn->prepare(
                "UPDATE users
                 SET email = ?, pending_email = NULL, email_verified = 1
                 WHERE user_id = ?"
            );
            $updStmt->bind_param("si", $targetEmail, $userId);
            $updStmt->execute();
            $updStmt->close();

            $message = 'Your new email address (' . $targetEmail . ') has been verified and updated! Redirecting you now...';
        } else {
            $updStmt = $conn->prepare(
                "UPDATE users
                 SET email_verified = 1
                 WHERE user_id = ?"
            );
            $updStmt->bind_param("i", $userId);
            $updStmt->execute();
            $updStmt->close();

            $message = 'Your email address has been verified! Signing you in now...';
        }

        $conn->commit();
        $inTransaction = false;
        $status = 'success';

        // Automatically authenticate the verified, non-banned account
        if ((int)$row['is_banned'] === 0) {
            session_regenerate_id(true);
            $_SESSION['user_id']         = $userId;
            $_SESSION['user_name']       = $row['first_name'];
            $_SESSION['session_version'] = (int)($row['session_version'] ?? 1);
            $_SESSION['is_admin']        = in_array($userRole, ['admin', 'owner'], true);
            $_SESSION['is_owner']        = ($userRole === 'owner');
            unset($_SESSION['csrf_token']);
            $autoLoggedIn = true;

            $isAdminRole = in_array($userRole, ['admin', 'owner'], true);
            $targetRedirect = $isAdminRole ? '../admin/index.php' : '../index.php';
            $storageRedirect = $isAdminRole ? '../admin/index.php' : '../index.php';
        }
    } catch (Throwable $e) {
        if ($inTransaction) {
            try { $conn->rollback(); } catch (Throwable $x) {}
        }

        switch ($e->getMessage()) {
            case 'USER_BANNED':
                $message = 'Your account has been suspended. Please contact the site owner if you believe this is a mistake.';
                break;
            case 'TOKEN_USED':
                $message = 'This verification link has already been used.';
                break;
            case 'TOKEN_EXPIRED':
                $message = 'This verification link has expired. Please request a new verification email.';
                break;
            case 'EMAIL_TAKEN':
                $message = 'This email address is already associated with another account.';
                break;
            case 'INVALID_TOKEN':
                $message = 'Invalid verification link.';
                break;
            default:
                logError('Email verification failed', $e->getMessage());
                $message = 'Unable to verify your email right now. Please try again.';
                break;
        }
    }

    $conn->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Email Verification - SipHappens Coffee</title>
    <?php if ($status === 'success' && $autoLoggedIn): ?>
        <meta http-equiv="refresh" content="2;url=<?= htmlspecialchars($targetRedirect, ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.2.1/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
</head>
<body class="auth-page">
    <div class="auth-container">
        <div class="auth-box" style="max-width: 480px; text-align: center;">
            <div class="auth-logo">
                <i class="fas <?= $status === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" style="color: <?= $status === 'success' ? 'var(--success)' : 'var(--error)' ?>;"></i>
                <h1>Email <span>Verification</span></h1>
            </div>

            <div class="alert <?= $status === 'success' ? 'alert-success' : 'alert-error' ?>">
                <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
            </div>

            <?php if ($status === 'success' && $autoLoggedIn): ?>
                <a href="<?= htmlspecialchars($targetRedirect, ENT_QUOTES, 'UTF-8') ?>" class="auth-button" style="display: block; text-decoration: none; margin-top: 16px;">
                    <?= $targetRedirect === '../admin/index.php' ? 'Go to Admin Dashboard' : 'Continue to SipHappens' ?>
                </a>
                <script>
                (function () {
                    try {
                        localStorage.setItem('siphappens_email_verified', JSON.stringify({
                            redirect: <?= json_encode($storageRedirect) ?>,
                            ts: Date.now()
                        }));
                    } catch (e) {}
                    setTimeout(function () {
                        window.location.href = <?= json_encode($targetRedirect) ?>;
                    }, 1500);
                })();
                </script>
            <?php else: ?>
                <a href="login.php" class="auth-button" style="display: block; text-decoration: none; margin-top: 16px;">
                    Go to Sign In
                </a>
                <p class="auth-switch" style="margin-top: 12px;">
                    Need a new link? <a href="resend_verification.php">Resend Verification Email</a>
                </p>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
