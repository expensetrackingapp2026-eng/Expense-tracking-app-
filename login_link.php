<?php
/**
 * One-time login link: GET login_link.php?token=<64 hex>
 *
 * The token is emailed by login.php ("Email me a one-time login link").
 * It is stored as a SHA-256 hash, expires after 15 minutes and can be used
 * exactly once — the row is claimed with "used_at IS NULL" before the session
 * is created, so two clicks (or a link shared with someone else) can't both win.
 */
include("config/database.php");

$error = '';

$token = $_GET['token'] ?? '';
if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
    $error = 'This login link is invalid. Please request a new one.';
} else {
    $hash = hash('sha256', $token);
    $row = Security::fetchOne($conn,
        "SELECT id, user_id, expires_at, used_at FROM login_tokens WHERE token_hash = ?",
        [$hash], 's');

    if (!$row) {
        $error = 'This login link is invalid or has already been used.';
    } elseif ($row['used_at'] !== null) {
        $error = 'This login link has already been used. Please request a new one.';
    } elseif (strtotime($row['expires_at']) < time()) {
        $error = 'This login link has expired. Please request a new one.';
    } else {
        // Claim the token atomically; only one request can flip used_at.
        $claimed = Security::execute($conn,
            "UPDATE login_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL",
            [$row['id']], 'i');

        if ($claimed !== 1) {
            $error = 'This login link has already been used. Please request a new one.';
        } else {
            $user = Security::fetchOne($conn, "SELECT id, name, email, email_verified FROM users WHERE id = ?", [$row['user_id']], 'i');

            if (!$user) {
                $error = 'The account for this link no longer exists.';
            } elseif ((int) $user['email_verified'] !== 1) {
                $error = 'Your email is not verified yet. Verify it from the login page first.';
            } else {
                // Authenticated: rotate the session id, then drop the pre-login state.
                Security::loginUser($user);

                Security::resetRateLimits(['login_link_' . strtolower($user['email']), 'login_' . strtolower($user['email'])]);
                header("Location: " . Security::postLoginUrl());
                exit();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>One-Time Login - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>
<div class="container">
<div class="row justify-content-center mt-5">
<div class="col-md-5">
<div class="card fade-in text-center">
<div class="card-header">
<h3>EXPENSE TRACKER</h3>
</div>
<div class="card-body py-4">
<div style="font-size: 2rem;">🔒</div>
<div class="alert alert-danger mt-3 mb-3"><?php echo htmlspecialchars($error); ?></div>
<p style="color: var(--text-secondary); font-size: 0.9rem;">
One-time links work once and expire after 15 minutes. Request a fresh one from the login page.
</p>
<a href="login.php" class="btn btn-success w-100">← Back to Login</a>
</div>
</div>
</div>
</div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
