<?php
require_once __DIR__ . '/../includes/functions.php';

// Only allow logout through POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../index.php');
    exit();
}

// Verify CSRF token
if (!verifyCsrfToken()) {
    header('Location: login.php');
    exit();
}

// Completely invalidate and remove the authenticated session cookie
destroyAuthenticatedSession();

// Rotate pre-auth CSRF cookie so login/register continue cleanly without an active session cookie
ensureAnonymousCsrfCookie(true);

header('Location: login.php');
exit();