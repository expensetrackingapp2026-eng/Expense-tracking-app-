<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/**
 * Registration, password login, email OTP login/activation and logout.
 * Uses the same users, otp_verification, rate_limits and auth_flow code as
 * the website; mobile clients receive an opaque Bearer token instead of a
 * PHP session cookie.
 */
final class AuthController
{
    private mysqli $conn;

    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        switch ($method . ' ' . $route) {
            case 'POST auth/register':     $this->register(); break;
            case 'POST auth/login':        $this->login(); break;
            case 'POST auth/otp/request':  $this->requestOtp(); break;
            case 'POST auth/otp/resend':   $this->resendOtp(); break;
            case 'POST auth/otp/verify':   $this->verifyOtp(); break;
            case 'POST auth/logout':       $this->logout(); break;
            default: api_fail('Endpoint not found.', 404, 'not_found');
        }
    }

    private function register(): void
    {
        api_require_method('POST');
        $in = api_input();
        $name = api_validate_name($in['name'] ?? '');
        $email = Security::validateEmail($in['email'] ?? '');
        $mobileRaw = api_str($in, 'mobile_number');
        $mobile = $mobileRaw === '' ? '' : Security::validateMobile($mobileRaw);
        $password = (string) ($in['password'] ?? '');

        if (!$name) api_fail('Name must be 2-100 letters, spaces, dots, hyphens or apostrophes.', 422, 'invalid_name');
        if (!$email) api_fail('Enter a valid email address.', 422, 'invalid_email');
        if ($mobileRaw !== '' && $mobile === '') api_fail('Enter a valid mobile number (10 to 15 digits) or leave it blank.', 422, 'invalid_mobile');
        $pw = Security::validatePassword($password);
        if (!$pw['valid']) api_fail($pw['error'], 422, 'weak_password');

        api_rate_limit('api_register_' . strtolower($email), 5, 3600);

        $existing = Security::fetchOne($this->conn,
            "SELECT id, name, email, email_verified FROM users WHERE email = ? LIMIT 1", [$email], 's');

        if ($existing && (int) $existing['email_verified'] === 1) {
            api_fail('Email already exists. Please log in or use a different email.', 409, 'email_exists');
        }
        if (!$existing && $mobile !== '') {
            foreach (Security::findUsersByMobile($this->conn, $mobile) as $match) {
                if ((int) $match['id'] !== (int) ($existing['id'] ?? 0)) {
                    api_fail('This mobile number is already registered. Log in with it or use a different number.', 409, 'mobile_exists');
                }
            }
        }

        $user = $existing;
        if (!$existing) {
            $hashed = Security::hashPassword($password);
            $newId = Security::insert($this->conn,
                "INSERT INTO users(name, email, password, mobile_number, email_verified, onboarding_completed, onboarding_step)
                 VALUES(?, ?, ?, ?, 0, 0, 'profile')",
                [$name, $email, $hashed, $mobile !== '' ? $mobile : null], 'ssss');
            if (!$newId) {
                // Unique email race: treat as duplicate.
                $dupe = Security::fetchOne($this->conn, "SELECT id FROM users WHERE email = ? LIMIT 1", [$email], 's');
                if ($dupe) api_fail('Email already exists. Please log in or use a different email.', 409, 'email_exists');
                api_fail('Registration failed. Please try again.', 500, 'register_failed');
            }
            $user = ['id' => (int) $newId, 'name' => $name, 'email' => $email, 'email_verified' => 0];
        }

        $sent = startOtpChallenge($this->conn, $user, 'register');
        if (!$sent['ok']) {
            $msg = (string) ($sent['error'] ?? 'Failed to send OTP. Please try again.');
            $status = strpos($msg, 'wait') !== false ? 429 : 502;
            api_fail($msg, $status, 'otp_send_failed', ['email' => $email, 'requires_otp' => true, 'purpose' => 'register']);
        }
        Security::resetRateLimit('api_register_' . strtolower($email));

        api_respond([
            'requires_otp' => true,
            'email' => $email,
            'purpose' => 'register',
            'message' => 'We sent a 6-digit verification code to ' . $email . '. It expires in 5 minutes.',
        ]);
    }

    private function login(): void
    {
        api_require_method('POST');
        $in = api_input();
        $identifier = api_str($in, 'identifier');
        $password = (string) ($in['password'] ?? '');
        $deviceName = api_str($in, 'device_name', 'Android device');

        if ($identifier === '' || $password === '') {
            api_fail('Enter your email or mobile number and your password.', 422, 'missing_credentials');
        }
        api_rate_limit('login_pw_' . strtolower($identifier), 5, 900);

        $auth = Security::authenticatePassword($this->conn, $identifier, $password);
        if (!$auth['ok']) {
            api_fail('Invalid email/mobile number or password.', 401, 'invalid_credentials');
        }

        $userId = (int) $auth['user']['id'];
        $full = Security::fetchOne($this->conn,
            "SELECT id, name, email, email_verified FROM users WHERE id = ? LIMIT 1", [$userId], 'i');
        if (!$full) api_fail('Invalid email/mobile number or password.', 401, 'invalid_credentials');

        if ((int) $full['email_verified'] !== 1) {
            Security::resetRateLimits(['login_pw_' . strtolower($identifier), 'login_' . strtolower($identifier)]);
            $sent = startOtpChallenge($this->conn, $full, 'register');
            if (!$sent['ok']) {
                $msg = (string) ($sent['error'] ?? 'Failed to send OTP.');
                api_fail($msg, strpos($msg, 'wait') !== false ? 429 : 502, 'otp_send_failed',
                    ['email' => (string) $full['email'], 'requires_otp' => true, 'purpose' => 'register']);
            }
            api_respond([
                'requires_otp' => true,
                'email' => (string) $full['email'],
                'purpose' => 'register',
                'message' => 'Verify your email to activate the account. A new code was sent.',
            ]);
        }

        Security::resetRateLimits(['login_pw_' . strtolower($identifier), 'login_' . strtolower($identifier)]);
        $token = api_issue_token($this->conn, $userId, $deviceName);
        api_respond([
            'token' => $token['token'],
            'expires_at' => $token['expires_at'],
            'user' => api_public_user($this->conn, $userId),
        ], 'Signed in successfully.');
    }

    private function requestOtp(): void
    {
        api_require_method('POST');
        $in = api_input();
        $identifier = api_str($in, 'identifier');
        if ($identifier === '') api_fail('Enter your email address or mobile number.', 422, 'missing_identifier');
        api_rate_limit('login_' . strtolower($identifier), 5, 900);

        $user = null;
        if (strpos($identifier, '@') !== false) {
            $email = Security::validateEmail($identifier);
            if (!$email) api_fail('Enter a valid email address.', 422, 'invalid_email');
            $user = Security::fetchOne($this->conn,
                "SELECT id, name, email, email_verified FROM users WHERE email = ? LIMIT 1", [$email], 's');
            if (!$user) api_fail('Email not found. Please register first.', 404, 'user_not_found');
        } else {
            $mobile = Security::validateMobile($identifier);
            if (!$mobile) api_fail('Enter a valid email address or 10-digit mobile number.', 422, 'invalid_identifier');
            $matches = Security::findUsersByMobile($this->conn, $mobile);
            if (count($matches) > 1) {
                api_fail('This mobile number is linked to more than one account. Log in with your email address.', 409, 'ambiguous_mobile');
            }
            if (count($matches) === 0) api_fail('Mobile number not found. Please register first.', 404, 'user_not_found');
            $user = $matches[0];
        }

        $purpose = ((int) ($user['email_verified'] ?? 0) === 1) ? 'login' : 'register';
        $sent = startOtpChallenge($this->conn, $user, $purpose);
        if (!$sent['ok']) {
            $msg = (string) ($sent['error'] ?? 'Failed to send OTP. Please try again.');
            api_fail($msg, strpos($msg, 'wait') !== false ? 429 : 502, 'otp_send_failed',
                ['email' => (string) $user['email'], 'requires_otp' => true, 'purpose' => $purpose]);
        }
        api_respond([
            'requires_otp' => true,
            'email' => (string) $user['email'],
            'purpose' => $purpose,
            'message' => 'We sent a 6-digit code to ' . $user['email'] . '. It expires in 5 minutes.',
        ]);
    }

    private function resendOtp(): void
    {
        api_require_method('POST');
        $in = api_input();
        $email = Security::validateEmail($in['email'] ?? '');
        if (!$email) api_fail('Enter a valid email address.', 422, 'invalid_email');
        api_rate_limit('otp_resend_' . strtolower($email), 3, 300);

        $user = Security::fetchOne($this->conn,
            "SELECT id, name, email, email_verified FROM users WHERE email = ? LIMIT 1", [$email], 's');
        if (!$user) api_fail('Account not found.', 404, 'user_not_found');

        $purpose = ((int) $user['email_verified'] === 1) ? 'login' : 'register';
        $sent = startOtpChallenge($this->conn, $user, $purpose);
        if (!$sent['ok']) {
            $msg = (string) ($sent['error'] ?? 'Failed to send OTP.');
            api_fail($msg, strpos($msg, 'wait') !== false ? 429 : 502, 'otp_send_failed',
                ['email' => $email, 'requires_otp' => true, 'purpose' => $purpose]);
        }
        api_respond([
            'requires_otp' => true,
            'email' => $email,
            'purpose' => $purpose,
            'message' => 'A new OTP was sent to ' . $email . '.',
        ]);
    }

    private function verifyOtp(): void
    {
        api_require_method('POST');
        $in = api_input();
        $email = Security::validateEmail($in['email'] ?? '');
        $otp = Security::validateOtp($in['otp'] ?? '');
        $deviceName = api_str($in, 'device_name', 'Android device');

        if (!$email) api_fail('Enter a valid email address.', 422, 'invalid_email');
        if (!$otp) api_fail('Enter the 6-digit code. Only numbers are allowed.', 422, 'invalid_otp_format');
        api_rate_limit('otp_verify_' . $email, 5, 900);

        $result = Security::verifyOtp($this->conn, $email, $otp);
        if (!$result['valid']) {
            api_fail((string) ($result['error'] ?? 'Invalid or expired OTP.'), 400, 'invalid_otp');
        }

        Security::resetRateLimits([
            'otp_verify_' . $email, 'login_' . strtolower($email),
            'otp_send_cd_' . strtolower($email), 'otp_resend_cd_' . strtolower($email),
        ]);

        $user = Security::fetchOne($this->conn,
            "SELECT id, name, email, email_verified FROM users WHERE email = ? LIMIT 1", [$email], 's');
        if (!$user) api_fail('Account not found.', 404, 'user_not_found');

        $activated = false;
        if ((int) $user['email_verified'] !== 1) {
            Security::execute($this->conn, "UPDATE users SET email_verified = 1 WHERE id = ?", [(int) $user['id']], 'i');
            $activated = true;
        }

        clearPendingOtp();
        $userId = (int) $user['id'];
        $token = api_issue_token($this->conn, $userId, $deviceName);
        api_respond([
            'activated' => $activated,
            'token' => $token['token'],
            'expires_at' => $token['expires_at'],
            'user' => api_public_user($this->conn, $userId),
        ], $activated ? 'Email verified. Welcome to Expense Tracker.' : 'Signed in successfully.');
    }

    private function logout(): void
    {
        api_require_method('POST');
        api_require_auth(false);
        $auth = $GLOBALS['api_auth'];
        Security::execute($this->conn, "UPDATE api_tokens SET revoked_at = NOW() WHERE id = ?", [(int) $auth['token_id']], 'i');
        api_respond(['logged_out' => true], 'Signed out.');
    }
}
