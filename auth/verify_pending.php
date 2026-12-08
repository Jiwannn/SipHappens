<?php
require_once __DIR__ . '/../includes/functions.php';

// Enforce login & ban/session invalidation checks, while allowing unverified users to view this page
requireLogin(true);

$account = getAuthenticatedAccountState();
if (!$account) {
    header('Location: login.php');
    exit();
}

// Already verified (or Owner): proceed to appropriate page
if (((int)$account['email_verified'] === 1 && empty($account['pending_email'])) || $account['role'] === 'owner') {
    $dest = in_array($account['role'], ['admin', 'owner'], true) ? '../admin/index.php' : '../index.php';
    header('Location: ' . $dest);
    exit();
}

$targetEmail = !empty($account['pending_email']) ? $account['pending_email'] : $account['email'];
$purpose = !empty($account['pending_email']) ? 'email_change' : 'registration';

$notice = $_SESSION['verify_notice'] ?? '';
$error = $_SESSION['verify_error'] ?? '';
unset($_SESSION['verify_notice'], $_SESSION['verify_error']);

$conn = getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resend_verification'])) {
    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page and try again.';
    } else {
        $fullName = trim($account['first_name'] . ' ' . $account['last_name']);
        $res = createAndSendVerificationEmail($conn, (int)$account['user_id'], $targetEmail, $fullName, $purpose);
        if ($res['success']) {
            $_SESSION['verify_notice'] = 'A fresh verification email has been sent to ' . $targetEmail . '.';
        } else {
            $_SESSION['verify_error'] = $res['error'];
        }
        $conn->close();
        header('Location: verify_pending.php');
        exit();
    }
}

// Compute remaining cooldown for UI display
$cooldownRemaining = 0;
$coolStmt = $conn->prepare(
    "SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sec
     FROM email_verifications
     WHERE user_id = ?
     ORDER BY verification_id DESC
     LIMIT 1"
);
$uid = (int)$account['user_id'];
$coolStmt->bind_param("i", $uid);
$coolStmt->execute();
$coolRow = $coolStmt->get_result()->fetch_assoc();
$coolStmt->close();
$conn->close();

if ($coolRow && $coolRow['age_sec'] !== null && (int)$coolRow['age_sec'] < 60) {
    $cooldownRemaining = 60 - (int)$coolRow['age_sec'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Email - SipHappens Coffee</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.2.1/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
</head>
<body class="auth-page">
    <div class="auth-container">
        <div class="auth-box" style="max-width: 480px;">
            <div class="auth-logo">
                <i class="fas fa-envelope-open-text"></i>
                <h1>Verify Your <span>Email</span></h1>
            </div>

            <p style="color: var(--text-muted); font-size: 0.92rem; line-height: 1.6; text-align: center; margin-bottom: 18px;">
                Your account requires email verification before you can access SipHappens Coffee.
                Please click the verification link sent to:
            </p>

            <div style="background: var(--dark-bg); border: 1px solid var(--border); border-left: 3px solid var(--primary); padding: 12px 14px; border-radius: 6px; text-align: center; margin-bottom: 18px; word-break: break-all;">
                <strong style="color: var(--text-main);"><?= htmlspecialchars($targetEmail, ENT_QUOTES, 'UTF-8') ?></strong>
            </div>

            <?php if ($notice): ?>
                <div class="alert alert-success"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <div id="liveVerifiedBanner" class="alert alert-success" style="display: none;"></div>

            <form method="POST" class="auth-form">
                <?= csrfField() ?>
                <button
                    type="submit"
                    name="resend_verification"
                    value="1"
                    class="auth-button"
                    id="resendBtn"
                    <?= $cooldownRemaining > 0 ? 'disabled style="opacity:0.65; cursor:not-allowed;"' : '' ?>
                >
                    <?= $cooldownRemaining > 0 ? "Resend Available in {$cooldownRemaining}s" : 'Resend Verification Email' ?>
                </button>
            </form>

            <form method="POST" action="logout.php" style="margin-top: 14px; text-align: center;">
                <?= csrfField() ?>
                <button type="submit" style="background: none; border: none; color: var(--text-muted); cursor: pointer; font: inherit; font-size: 0.88rem; text-decoration: underline;">
                    Sign out and use a different account
                </button>
            </form>
        </div>
    </div>

    <?php if ($cooldownRemaining > 0): ?>
    <script>
    (function () {
        let secs = <?= (int)$cooldownRemaining ?>;
        const btn = document.getElementById('resendBtn');
        if (!btn) return;
        const timer = setInterval(function () {
            secs--;
            if (secs <= 0) {
                clearInterval(timer);
                btn.disabled = false;
                btn.style.opacity = '';
                btn.style.cursor = '';
                btn.textContent = 'Resend Verification Email';
            } else {
                btn.textContent = 'Resend Available in ' + secs + 's';
            }
        }, 1000);
    })();
    </script>
    <?php endif; ?>

    <script>
    (function () {
        let redirecting = false;
        const banner = document.getElementById('liveVerifiedBanner');

        function completeVerification(redirectUrl) {
            if (redirecting) return;
            redirecting = true;
            if (banner) {
                banner.textContent = 'Email verified! Redirecting you now...';
                banner.style.display = 'block';
            }
            setTimeout(function () {
                window.location.href = redirectUrl || '../index.php';
            }, 900);
        }

        function pollStatus() {
            if (redirecting) return;
            fetch('session_status.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store'
            })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data) return;
                    if (data.status === 'ok') {
                        completeVerification(data.home_redirect || '../index.php');
                    } else if (data.status === 'banned' || data.status === 'logged_out') {
                        redirecting = true;
                        window.location.href = data.redirect || 'login.php';
                    }
                })
                .catch(function () {});
        }

        window.addEventListener('storage', function (e) {
            if (e.key === 'siphappens_email_verified' && e.newValue) {
                try {
                    const payload = JSON.parse(e.newValue);
                    completeVerification(payload.redirect || '../index.php');
                } catch (err) {
                    pollStatus();
                }
            }
        });

        setInterval(function () {
            if (document.visibilityState === 'visible') {
                pollStatus();
            }
        }, 4000);

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') {
                pollStatus();
            }
        });
    })();
    </script>
</body>
</html>
