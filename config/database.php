<?php

date_default_timezone_set('Asia/Manila');

// Load hosted overrides on non-local environments if present (keep local DB untouched)
$hostedConfigFile = __DIR__ . '/database.hosted.php';
$httpHost = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
$hostOnly = preg_replace('/:\d+$/', '', $httpHost);
$isLocalHost = in_array($hostOnly, ['localhost', '127.0.0.1', '::1'], true) || PHP_SAPI === 'cli';

if (!$isLocalHost && is_file($hostedConfigFile)) {
    require_once $hostedConfigFile;
}

if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_USER')) define('DB_USER', 'root');
if (!defined('DB_PASS')) define('DB_PASS', '');
if (!defined('DB_NAME')) define('DB_NAME', 'siphappens_db_test');

function getConnection() {
    try {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        $conn->set_charset("utf8mb4");
        try {
            $conn->query("SET time_zone = '+08:00'");
        } catch (mysqli_sql_exception $tzError) {
            // Non-fatal fallback if host restricts session time_zone
        }

        return $conn;

    } catch (mysqli_sql_exception $e) {
        error_log("Database connection error: " . $e->getMessage());

        die("Unable to connect to the database. Please try again later.");
    }
}

function isHttpsRequest(): bool {
    return (
        (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '') ||
        (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    );
}

function configureSessionCookieParams(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
}

// Start PHP session only when a session cookie already exists; anonymous visitors stay sessionless until login.
configureSessionCookieParams();
if (PHP_SAPI !== 'cli' && !empty($_COOKIE[session_name()])) {
    session_start();
}