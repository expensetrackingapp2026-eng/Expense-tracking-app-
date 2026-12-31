<?php
require_once __DIR__ . '/config/database.php';

Security::startSession();

if (session_status() === PHP_SESSION_ACTIVE) {
    // Clear the session data, then delete the session file and cookie.
    $_SESSION = [];

    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?: '/',
            'domain' => $params['domain'] ?? '',
            'secure' => !empty($params['secure']),
            'httponly' => !empty($params['httponly']),
            'samesite' => $params['samesite'] ?? 'Strict',
        ]);
    }

    session_destroy();
}

header("Location: login.php?logged_out=1");
exit();
?>
