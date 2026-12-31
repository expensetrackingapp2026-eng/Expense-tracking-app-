<?php
/**
 * Shared authentication flow helpers.
 *
 * One function starts an email OTP challenge for either:
 *   purpose = 'register' -> activates the account (users.email_verified = 1)
 *   purpose = 'login'    -> signs an already verified user in
 *
 * Requires mail_config.php (sendOTP) to be loaded by the calling page.
 */
if (!defined('SECURITY_INCLUDED')) { die('Direct access not allowed.'); }

/**
 * @param mysqli $conn
 * @param array $user needs at least id, email (name is optional)
 * @param string $purpose 'login' or 'register'
 * @return array{ok:bool,error?:string}
 */
function startOtpChallenge($conn, array $user, $purpose = 'login') {
    $purpose = $purpose === 'register' ? 'register' : 'login';
    $user_id = (int) ($user['id'] ?? 0);
    $email = trim((string) ($user['email'] ?? ''));

    if ($user_id <= 0 || $email === '') {
        return ['ok' => false, 'error' => 'Account not found.'];
    }

    // 30-second cooldown between OTP sends for the same email.
    $cooldown = Security::checkRateLimit('otp_send_cd_' . strtolower($email), 1, 30);
    if (!$cooldown['allowed']) {
        $wait = max(1, (int) ($cooldown['retry_after'] ?? 30));
        return ['ok' => false, 'error' => "Please wait {$wait} seconds before requesting a new OTP."];
    }

    $otp = Security::generateOtp();
    if (!Security::saveOtp($conn, $email, $otp)) {
        return ['ok' => false, 'error' => 'System error. Please try again later.'];
    }

    if (!function_exists('sendOTP') || !sendOTP($email, $otp)) {
        // Remove the unused code so a failed send leaves no live OTP behind.
        Security::execute($conn, "DELETE FROM otp_verification WHERE email = ?", [$email], 's');
        $error = function_exists('mailFailureMessage') ? mailFailureMessage() : 'Failed to send OTP. Please try again.';
        return ['ok' => false, 'error' => $error];
    }

    // No session_regenerate_id() here: the session id is rotated only after
    // the OTP is verified (verify_otp.php / Security::loginUser()).
    $_SESSION['pending_user_id'] = $user_id;
    $_SESSION['pending_user_name'] = (string) ($user['name'] ?? '');
    $_SESSION['otp_email'] = $email;
    $_SESSION['otp_purpose'] = $purpose;

    return ['ok' => true];
}

/** Remove all pending OTP state from the session. */
function clearPendingOtp() {
    unset($_SESSION['pending_user_id'], $_SESSION['pending_user_name'],
        $_SESSION['otp_email'], $_SESSION['otp_purpose']);
}
