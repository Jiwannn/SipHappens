<?php

define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'siphappens_db_test');

function getConnection() {
    try {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        $conn->set_charset("utf8mb4");

        return $conn;

    } catch (mysqli_sql_exception $e) {
        error_log("Database connection error: " . $e->getMessage());

        die("Unable to connect to the database. Please try again later.");
    }
}

// Secure session configuration
if (session_status() === PHP_SESSION_NONE) {

    $isSecure = (
        isset($_SERVER['HTTPS']) &&
        $_SERVER['HTTPS'] !== 'off' &&
        $_SERVER['HTTPS'] !== ''
    );

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}