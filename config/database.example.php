<?php
/**
 * Safe example database configuration.
 *
 * Copy this file to config/database.php and fill in your local values.
 * config/database.php is ignored by Git and must never be committed.
 * Real credentials can also come from environment variables:
 *   ET_DB_HOST, ET_DB_USER, ET_DB_PASS, ET_DB_NAME
 */
define('SECURITY_INCLUDED', true);
require_once __DIR__ . '/security.php';

Security::initErrorHandling();

$host     = getenv('ET_DB_HOST') ?: 'localhost';
$user     = getenv('ET_DB_USER') ?: 'your_database_user';
$password = getenv('ET_DB_PASS') ?: 'your_database_password';
$database = getenv('ET_DB_NAME') ?: 'expense_tracker';

mysqli_report(MYSQLI_REPORT_OFF);

$conn = new mysqli($host, $user, $password, $database);

if ($conn->connect_error) {
    error_log("[DB ERROR] Connection failed: " . $conn->connect_error);
    http_response_code(503);
    die("Service temporarily unavailable. Please try again later.");
}

$conn->set_charset("utf8mb4");

Security::setConn($conn);
Security::startSession();

if (empty($_SESSION['csrf_token'])) {
    Security::csrfToken();
}

Security::sendSecurityHeaders();

if (mt_rand(1, 100) === 1) {
    Security::cleanupRateLimits();
}
?>
