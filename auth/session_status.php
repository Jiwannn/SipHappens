<?php
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isLoggedIn()) {
    echo json_encode([
        'logged_in' => false,
        'status' => 'logged_out',
        'redirect' => getAppRelativeUrl('auth/login.php')
    ]);
    exit();
}

$account = getAuthenticatedAccountState();
$sessionMismatch = $account && isset($_SESSION['session_version'])
    && (int)$account['session_version'] !== (int)$_SESSION['session_version'];

if (!$account || (int)$account['is_banned'] === 1 || $sessionMismatch) {
    $isBanned = $account && (int)$account['is_banned'] === 1;
    $msg = $isBanned
        ? formatSuspensionMessage($account['ban_reason'] ?? '')
        : 'Your session is no longer valid. Please sign in again.';

    startFreshSessionWithSuspensionMessage($msg, $isBanned, $isBanned ? ($account['email'] ?? '') : '');

    echo json_encode([
        'logged_in' => false,
        'status' => $isBanned ? 'banned' : 'logged_out',
        'message' => $msg,
        'redirect' => getAppRelativeUrl($isBanned ? 'auth/login.php?suspended=1' : 'auth/login.php')
    ]);
    exit();
}

$isVerified = ((int)$account['email_verified'] === 1 || $account['role'] === 'owner');
if (!$isVerified) {
    echo json_encode([
        'logged_in' => true,
        'status' => 'unverified',
        'role' => $account['role'],
        'redirect' => getAppRelativeUrl('auth/verify_pending.php')
    ]);
    exit();
}

// Keep session flags aligned once verified
$_SESSION['is_admin'] = in_array($account['role'], ['admin', 'owner'], true);
$_SESSION['is_owner'] = ($account['role'] === 'owner');

$homeRedirect = getAppRelativeUrl(
    in_array($account['role'], ['admin', 'owner'], true) ? 'admin/index.php' : 'index.php'
);

echo json_encode([
    'logged_in' => true,
    'status' => 'ok',
    'role' => $account['role'],
    'home_redirect' => $homeRedirect
]);
