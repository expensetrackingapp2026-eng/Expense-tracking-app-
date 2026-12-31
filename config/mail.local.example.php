<?php
/**
 * Safe example SMTP configuration.
 *
 * Copy this file to config/mail.local.php and fill in your real values.
 * config/mail.local.php is ignored by Git and must never be committed.
 * You can also set ET_SMTP_HOST, ET_SMTP_PORT, ET_SMTP_USER,
 * ET_SMTP_PASS and ET_SMTP_FROM in the environment.
 */
if (PHP_SAPI !== 'cli' && !defined('SECURITY_INCLUDED')) {
    http_response_code(403);
    exit;
}

return [
    'host'       => 'smtp.example.com',
    'port'       => 587,
    'username'   => 'your_smtp_username',
    'password'   => 'your_smtp_password_or_app_password',
    'encryption' => 'tls',
    'from_email' => 'your_from_email@example.com',
    'from_name'  => 'Expense Tracker',
];
?>
