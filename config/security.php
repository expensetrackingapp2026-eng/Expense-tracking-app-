<?php
if (!defined('SECURITY_INCLUDED') && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'security.php') {
    http_response_code(403);
    exit('Direct access forbidden.');
}
if (!defined('SECURITY_INCLUDED')) define('SECURITY_INCLUDED', true);

class Security {

    // Verified when no account matches, so a wrong email and a wrong password
    // take about the same time (prevents account enumeration).
    const DUMMY_PASSWORD_HASH = '$2y$10$19Q/j7B2JYE3H7xto2KEZeiTB3aHWuTfc4Ro2IklJ9SBzMCejVep6';

    private static $csrf_token = null;
    private static $conn = null;

    public static function setConn($conn) {
        self::$conn = $conn;
    }

    // ── CSRF Protection ──────────────────────────────────────────────
    public static function csrfToken() {
        if (self::$csrf_token === null) {
            if (empty($_SESSION['csrf_token']) || empty($_SESSION['csrf_expires']) || time() > $_SESSION['csrf_expires']) {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['csrf_expires'] = time() + 3600;
            }
            self::$csrf_token = $_SESSION['csrf_token'];
        }
        return self::$csrf_token;
    }

    public static function csrfField() {
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(self::csrfToken()) . '">';
    }

    public static function csrfMeta() {
        return '<meta name="csrf-token" content="' . htmlspecialchars(self::csrfToken()) . '">';
    }

    /**
     * The token currently stored in the session, or null when there is none or
     * it has expired. Unlike csrfToken() this never creates or rotates one, so
     * verifying a request cannot invalidate the token the user is holding.
     */
    private static function storedCsrfToken() {
        $token = $_SESSION['csrf_token'] ?? null;
        if (!is_string($token) || $token === '') return null;
        if (!empty($_SESSION['csrf_expires']) && time() > (int) $_SESSION['csrf_expires']) return null;
        return $token;
    }

    public static function verifyCsrf() {
        $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $stored = self::storedCsrfToken();

        if ($stored !== null && is_string($token) && $token !== '' && hash_equals($stored, $token)) {
            // Sliding expiry: keep long-lived pages working while they are in use.
            $_SESSION['csrf_expires'] = time() + 3600;
            return;
        }

        // No usable session token means the session itself expired (or was
        // never established), not that the user sent a bad token.
        $expired = ($stored === null);
        if ($expired) {
            unset($_SESSION['csrf_token'], $_SESSION['csrf_expires']);
            self::$csrf_token = null;
        }

        self::csrfFailure($expired);
    }

    private static function wantsJsonResponse() {
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) return true;
        if (stripos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false) return true;
        if (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) return true;
        return false;
    }

    private static function csrfFailure($expired) {
        http_response_code(403);
        $loggedIn = !empty($_SESSION['user_id']);

        if (self::wantsJsonResponse()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode([
                'success' => false,
                'error' => $expired
                    ? ($loggedIn
                        ? 'Your security token expired. Reloading the page with a fresh one.'
                        : 'Your session has expired. Please log in again.')
                    : 'Invalid security token. Please refresh the page and try again.',
                'code' => $expired ? 'session_expired' : 'invalid_token',
                'login_required' => !$loggedIn,
                'reload' => !$loggedIn || $expired,
            ]);
            exit();
        }

        // Normal form post: show an HTML page instead of raw JSON, so the
        // browser never renders a JSON blob as the page.
        $target = $loggedIn ? basename($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php') : 'login.php';
        $title = $expired ? 'Session expired' : 'Security check failed';
        $text = $expired
            ? 'Your session has expired for security reasons. Please log in again to continue.'
            : 'This form was stale or the security token did not match. Reload the page and submit it again.';
        $retry = $loggedIn
            ? '<a class="btn" href="' . htmlspecialchars($target) . '">Reload page</a>'
            : '<a class="btn" href="login.php">Log in again</a>';
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>' . $title . '</title><style>'
            . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'background:#0d1117;color:#e6edf3;font-family:system-ui,-apple-system,Segoe UI,sans-serif}'
            . '.box{max-width:420px;padding:32px;border:1px solid #30363d;border-radius:12px;background:#161b22;text-align:center}'
            . 'h1{font-size:1.25rem;margin:0 0 12px}p{color:#9da7b3;line-height:1.5;margin:0 0 22px}'
            . '.btn{display:inline-block;padding:10px 22px;border-radius:8px;background:#2ea043;color:#fff;text-decoration:none;font-weight:600}'
            . '</style></head><body><div class="box"><h1>' . $title . '</h1><p>' . $text . '</p>'
            . $retry . '</div></body></html>';
        exit();
    }

    // ── Rate Limiting (database-backed) ─────────────────────────────
    /**
     * Return the client IP. Only trust proxy headers when the direct peer is a
     * configured trusted proxy (ET_TRUSTED_PROXIES, comma-separated IPs).
     */
    private static function getClientIp() {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (!filter_var($remote, FILTER_VALIDATE_IP)) $remote = '0.0.0.0';

        $trustedRaw = (string) getenv('ET_TRUSTED_PROXIES');
        $trusted = array_filter(array_map('trim', explode(',', $trustedRaw)), function ($ip) {
            return filter_var($ip, FILTER_VALIDATE_IP) !== false;
        });

        if (in_array($remote, $trusted, true)) {
            $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
            if ($forwarded !== '') {
                $candidate = trim(explode(',', $forwarded)[0]);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) return $candidate;
            }
            $real = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
            if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP)) return $real;
        }

        return $remote;
    }

    public static function checkRateLimit($key, $maxAttempts, $windowSeconds) {
        if (!self::$conn) return ['allowed' => true, 'remaining' => $maxAttempts];

        $ip = self::getClientIp();
        $identifier = $ip . ':' . $key;
        $now = time();

        // Check for active block
        $stmt = self::$conn->prepare("SELECT blocked_until FROM rate_limits WHERE identifier = ? AND action_type = 'block' AND blocked_until > NOW() LIMIT 1");
        $stmt->bind_param("s", $identifier);
        $stmt->execute();
        $result = $stmt->get_result();
        $block = $result->fetch_assoc();
        $stmt->close();

        if ($block) {
            $retry = strtotime($block['blocked_until']) - $now;
            self::sendRateLimitHeaders(0, $retry);
            return ['allowed' => false, 'retry_after' => $retry, 'message' => "Rate limit exceeded. Try again in {$retry} seconds."];
        }

        // Count attempts in window
        $window_start = date('Y-m-d H:i:s', $now - $windowSeconds);
        $stmt = self::$conn->prepare("SELECT COUNT(*) AS cnt FROM rate_limits WHERE identifier = ? AND action_type = 'attempt' AND window_start > ?");
        $stmt->bind_param("ss", $identifier, $window_start);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $attempts = $row['cnt'];

        if ($attempts >= $maxAttempts) {
            // Block the identifier
            $block_until = date('Y-m-d H:i:s', $now + $windowSeconds);
            $stmt = self::$conn->prepare("INSERT INTO rate_limits(identifier, action_type, attempts, window_start, blocked_until) VALUES(?, 'block', 1, NOW(), ?) ON DUPLICATE KEY UPDATE blocked_until = ?");
            $stmt->bind_param("sss", $identifier, $block_until, $block_until);
            $stmt->execute();
            $stmt->close();

            self::sendRateLimitHeaders(0, $windowSeconds);
            return ['allowed' => false, 'retry_after' => $windowSeconds, 'message' => "Rate limit exceeded. Try again in {$windowSeconds} seconds."];
        }

        // Record this attempt
        $stmt = self::$conn->prepare("INSERT INTO rate_limits(identifier, action_type, attempts, window_start) VALUES(?, 'attempt', 1, NOW())");
        $stmt->bind_param("s", $identifier);
        $stmt->execute();
        $stmt->close();

        $remaining = $maxAttempts - $attempts - 1;
        self::sendRateLimitHeaders($remaining);
        return ['allowed' => true, 'remaining' => $remaining];
    }

    public static function resetRateLimit($key) {
        self::resetRateLimits([$key]);
    }

    /** Clear several limit keys for this client in one query. */
    public static function resetRateLimits($keys) {
        if (!self::$conn || empty($keys)) return;
        $ip = self::getClientIp();
        $ids = [];
        foreach ($keys as $key) {
            $ids[] = $ip . ':' . $key;
            if (count($ids) >= 900) break;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('s', count($ids));
        $stmt = self::$conn->prepare("DELETE FROM rate_limits WHERE identifier IN ($placeholders)");
        if (!$stmt) return;
        $stmt->bind_param($types, ...$ids);
        $stmt->execute();
        $stmt->close();
    }

    private static function sendRateLimitHeaders($remaining, $retryAfter = null) {
        header("X-RateLimit-Remaining: " . max(0, $remaining));
        if ($retryAfter !== null) {
            header("X-RateLimit-Retry-After: " . $retryAfter);
            header("Retry-After: " . $retryAfter);
        }
    }

    public static function cleanupRateLimits() {
        if (!self::$conn) return;
        $cutoff = date('Y-m-d H:i:s', time() - 7200);
        $stmt = self::$conn->prepare("DELETE FROM rate_limits WHERE window_start < ?");
        if (!$stmt) return;
        $stmt->bind_param("s", $cutoff);
        $stmt->execute();
        $stmt->close();
    }

    // ── Security Headers ────────────────────────────────────────────
    public static function sendSecurityHeaders() {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('X-XSS-Protection: 1; mode=block');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        // Never let the browser restore a cached form holding an old CSRF token.
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; font-src 'self' https://cdn.jsdelivr.net https://fonts.gstatic.com; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");

        if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    // ── Input Validation ────────────────────────────────────────────
    public static function validateEmail($email) {
        $email = filter_var(trim($email), FILTER_VALIDATE_EMAIL);
        if (!$email || strlen($email) > 254) return false;
        return $email;
    }

    public static function validateName($name) {
        $name = trim($name);
        if (strlen($name) < 2 || strlen($name) > 100) return false;
        if (!preg_match('/^[a-zA-Z\s\.\-\'\"]+$/', $name)) return false;
        return htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Last 10 digits of a mobile number, so "+91 98765 43210", "09876543210"
     * and "9876543210" all compare equal.
     */
    public static function mobileDigits($mobile) {
        $digits = preg_replace('/[^0-9]/', '', (string) $mobile);
        if ($digits === '') return '';
        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    /** All accounts whose mobile number matches (normalised comparison). */
    public static function findUsersByMobile($conn, $mobile) {
        $target = self::mobileDigits($mobile);
        if (strlen($target) !== 10) return [];

        $rows = self::fetchAll($conn,
            "SELECT id, name, email, mobile_number, email_verified FROM users WHERE mobile_number IS NOT NULL AND mobile_number <> ''");

        $matches = [];
        foreach ($rows as $row) {
            if (self::mobileDigits($row['mobile_number']) === $target) $matches[] = $row;
        }
        return $matches;
    }

    public static function validateMobile($mobile) {
        $mobile = preg_replace('/[^0-9+]/', '', trim($mobile));
        if (empty($mobile)) return '';
        if (!preg_match('/^[+]?[0-9]{10,15}$/', $mobile)) return '';
        return $mobile;
    }

    /**
     * Find the account for a login name: a full email, or a mobile number that
     * belongs to exactly one account. One query per attempt.
     */
    public static function findLoginUser($conn, $identifier) {
        $identifier = trim((string) $identifier);
        if ($identifier === '') return null;

        if (strpos($identifier, '@') !== false) {
            $email = self::validateEmail($identifier);
            if (!$email) return null;
            return self::fetchOne($conn,
                "SELECT id, name, email, password FROM users WHERE email = ? LIMIT 1",
                [$email], 's');
        }

        $mobile = self::validateMobile($identifier);
        if (!$mobile) return null;
        $target = self::mobileDigits($mobile);
        if (strlen($target) !== 10) return null;

        $rows = self::fetchAll($conn,
            "SELECT id, name, email, password FROM users
              WHERE mobile_number IS NOT NULL AND mobile_number <> ''
                AND RIGHT(REGEXP_REPLACE(mobile_number, '[^0-9]', ''), 10) = ?",
            [$target], 's');

        // Shared mobile numbers are ambiguous; the user must log in by email.
        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * Check a password login. Upgrades the stored hash when it is out of date.
     * @return array{ok:bool,user?:array}
     */
    public static function authenticatePassword($conn, $identifier, $password) {
        $user = self::findLoginUser($conn, $identifier);

        if (!$user) {
            password_verify((string) $password, self::DUMMY_PASSWORD_HASH);
            return ['ok' => false];
        }

        if (!self::verifyPassword((string) $password, (string) $user['password'])) {
            return ['ok' => false];
        }

        if (self::passwordNeedsRehash($user['password'])) {
            $newHash = self::hashPassword((string) $password);
            if ($newHash) {
                self::execute($conn, "UPDATE users SET password = ? WHERE id = ?",
                    [$newHash, (int) $user['id']], 'si');
            }
        }

        unset($user['password']);
        return ['ok' => true, 'user' => $user];
    }

    public static function validatePassword($password) {
        if (strlen($password) < 8) return ['valid' => false, 'error' => 'Password must be at least 8 characters.'];
        if (strlen($password) > 128) return ['valid' => false, 'error' => 'Password too long.'];
        if (!preg_match('/[A-Z]/', $password)) return ['valid' => false, 'error' => 'Password must contain an uppercase letter.'];
        if (!preg_match('/[a-z]/', $password)) return ['valid' => false, 'error' => 'Password must contain a lowercase letter.'];
        if (!preg_match('/[0-9]/', $password)) return ['valid' => false, 'error' => 'Password must contain a number.'];
        return ['valid' => true];
    }

    public static function validateAmount($amount) {
        $amount = filter_var($amount, FILTER_VALIDATE_FLOAT);
        if ($amount === false || $amount <= 0 || $amount > 99999999.99) return false;
        return round($amount, 2);
    }

    public static function validateDate($date) {
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) return false;
        if ($d > new DateTime('+1 year') || $d < new DateTime('-10 years')) return false;
        return $date;
    }

    public static function validateCategory($category) {
        $allowed = ['Food', 'Travel', 'Shopping', 'Bills', 'Others'];
        return in_array($category, $allowed) ? $category : false;
    }

    public static function incomeCategories() {
        return ['Salary', 'Freelance', 'Business', 'Investments', 'Gifts', 'Other'];
    }

    public static function validateIncomeCategory($category) {
        return in_array($category, self::incomeCategories(), true) ? $category : false;
    }

    public static function validateOtp($otp) {
        $otp = preg_replace('/[^0-9]/', '', trim($otp));
        if (strlen($otp) !== 6) return false;
        return $otp;
    }

    public static function sanitizeString($str) {
        return htmlspecialchars(trim($str), ENT_QUOTES, 'UTF-8');
    }

    public static function validateInt($val) {
        $val = filter_var($val, FILTER_VALIDATE_INT);
        return ($val !== false && $val > 0) ? $val : false;
    }

    // ── Password Hashing (Argon2id; falls back to bcrypt) ───────────
    // 32 MiB / 3 passes verifies in about 60 ms on this machine: strong
    // against offline cracking and fast enough for a quick login.
    public static function passwordAlgo() {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public static function passwordOptions() {
        if (defined('PASSWORD_ARGON2ID')) {
            return ['memory_cost' => 32768, 'time_cost' => 3, 'threads' => 2];
        }
        return ['cost' => 10];
    }

    public static function hashPassword($password) {
        return password_hash($password, self::passwordAlgo(), self::passwordOptions());
    }

    public static function verifyPassword($password, $hash) {
        if (!is_string($hash) || $hash === '') return false;
        return password_verify($password, $hash);
    }

    /** True when a stored hash was made with older/weaker settings. */
    public static function passwordNeedsRehash($hash) {
        return is_string($hash) && $hash !== ''
            && password_needs_rehash($hash, self::passwordAlgo(), self::passwordOptions());
    }

    // ── OTP System ──────────────────────────────────────────────────
    public static function generateOtp() {
        return str_pad(random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
    }

    public static function saveOtp($conn, $email, $otp) {
        $hashed_otp = self::hashPassword($otp);
        $expires = date('Y-m-d H:i:s', time() + 300);

        $stmt = $conn->prepare("DELETE FROM otp_verification WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("INSERT INTO otp_verification(email, otp, expires_at, attempts, created_at) VALUES(?, ?, ?, 0, NOW())");
        $stmt->bind_param("sss", $email, $hashed_otp, $expires);
        $result = $stmt->execute();
        $stmt->close();
        return $result;
    }

    public static function verifyOtp($conn, $email, $otp) {
        $stmt = $conn->prepare("SELECT id, otp, expires_at, attempts FROM otp_verification WHERE email = ? ORDER BY id DESC LIMIT 1");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();

        if (!$row) return ['valid' => false, 'error' => 'No OTP found for this email. Please go back and request a new one.'];

        $expiresAt = strtotime($row['expires_at']);
        $now = time();
        $remaining = $expiresAt - $now;

        if ($remaining <= 0) {
            $stmt = $conn->prepare("DELETE FROM otp_verification WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $stmt->close();
            return ['valid' => false, 'error' => 'OTP has expired after 5 minutes. Please click "Resend OTP" to get a new code.'];
        }

        if ($row['attempts'] >= 3) {
            $stmt = $conn->prepare("DELETE FROM otp_verification WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $stmt->close();
            return ['valid' => false, 'error' => 'Too many failed attempts (3/3). Your OTP has been invalidated. Please click "Resend OTP" to get a new code.'];
        }

        $stmt = $conn->prepare("UPDATE otp_verification SET attempts = attempts + 1 WHERE id = ?");
        $stmt->bind_param("i", $row['id']);
        $stmt->execute();
        $stmt->close();

        if (password_verify($otp, $row['otp'])) {
            $stmt = $conn->prepare("DELETE FROM otp_verification WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $stmt->close();
            return ['valid' => true];
        }

        $attempts_left = 3 - ($row['attempts'] + 1);
        $mins = floor($remaining / 60);
        $secs = $remaining % 60;
        return ['valid' => false, 'error' => "Incorrect OTP. You have {$attempts_left} attempt" . ($attempts_left !== 1 ? 's' : '') . " left. OTP expires in {$mins}m {$secs}s."];
    }

    // ── Secure Session ──────────────────────────────────────────────
    public static function startSession() {
        if (session_status() === PHP_SESSION_NONE) {
            // Keep the user signed in until logout (or 7 idle days).
            $lifetime = 604800;
            $https = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
                || (($_SERVER['SERVER_PORT'] ?? '') == 443)
                || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

            ini_set('session.use_strict_mode', 1);
            ini_set('session.use_only_cookies', 1);
            ini_set('session.cookie_httponly', 1);
            ini_set('session.cookie_secure', $https ? 1 : 0);
            ini_set('session.gc_maxlifetime', $lifetime);
            session_set_cookie_params([
                'lifetime' => $lifetime,
                'path' => '/',
                'secure' => $https,
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            session_start();
        }
    }

    public static function regenerateSession() {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            $_SESSION['last_regenerated'] = time();
        }
    }

    /**
     * Establish the signed-in session after the credentials are verified.
     * Rotates the session id and the CSRF token (session fixation defence).
     */
    public static function loginUser($user) {
        self::regenerateSession();
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_name'] = (string) ($user['name'] ?? '');
        $_SESSION['login_at'] = time();
        unset($_SESSION['pending_user_id'], $_SESSION['pending_user_name'], $_SESSION['otp_email'], $_SESSION['otp_purpose']);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['csrf_expires'] = time() + 3600;
        self::$csrf_token = $_SESSION['csrf_token'];
    }

    /**
     * Require a signed-in, email-verified user.
     * Unless $allowOnboarding is true, users who have not finished onboarding
     * are sent to onboarding.php first. onboarding.php calls
     * requireAuth(true) so it does not redirect to itself.
     */
    public static function requireAuth($allowOnboarding = false) {
        self::startSession();
        if (empty($_SESSION['user_id'])) {
            header("Location: login.php");
            exit();
        }
        // Rotate the session id every 15 minutes of use.
        $last = (int) ($_SESSION['last_regenerated'] ?? 0);
        if ($last === 0 || (time() - $last) > 900) {
            session_regenerate_id(true);
            $_SESSION['last_regenerated'] = time();
        }

        if (self::$conn) {
            $row = self::fetchOne(self::$conn,
                "SELECT id, name, email_verified, onboarding_completed FROM users WHERE id = ? LIMIT 1",
                [self::getUserId()], "i");

            if (!$row) {
                // Account no longer exists: drop the session.
                unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['login_at']);
                header("Location: login.php");
                exit();
            }

            if ((int) $row['email_verified'] !== 1) {
                // Unverified accounts can never reach the app.
                unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['login_at']);
                header("Location: login.php?unverified=1");
                exit();
            }

            if (!$allowOnboarding && (int) $row['onboarding_completed'] !== 1) {
                header("Location: onboarding.php");
                exit();
            }
        }
    }

    /** Where to send the user right after login (onboarding or dashboard). */
    public static function postLoginUrl() {
        if (self::$conn && !empty($_SESSION['user_id'])) {
            $row = self::fetchOne(self::$conn,
                "SELECT onboarding_completed FROM users WHERE id = ? LIMIT 1",
                [self::getUserId()], "i");
            if ($row && (int) $row['onboarding_completed'] !== 1) {
                return 'onboarding.php';
            }
        }
        return 'dashboard.php';
    }

    public static function getUserId() {
        return intval($_SESSION['user_id'] ?? 0);
    }

    public static function getUserName() {
        return self::sanitizeString($_SESSION['user_name'] ?? '');
    }

    // ── Error Suppression ───────────────────────────────────────────
    public static function initErrorHandling() {
        error_reporting(0);
        ini_set('display_errors', 0);
        ini_set('log_errors', 1);
        ini_set('error_log', sys_get_temp_dir() . '/expense_tracker_errors.log');

        set_error_handler(function($severity, $message, $file, $line) {
            error_log("[{$severity}] {$message} in {$file}:{$line}");
            return true;
        });

        set_exception_handler(function($exception) {
            error_log("[EXCEPTION] " . $exception->getMessage() . " in " . $exception->getFile() . ":" . $exception->getLine());
        });

        register_shutdown_function(function() {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR])) {
                error_log("[FATAL] {$error['message']} in {$error['file']}:{$error['line']}");
            }
        });
    }

    // ── Safe Query Helper ───────────────────────────────────────────
    public static function query($conn, $sql, $params = [], $types = '') {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log("[QUERY ERROR] {$conn->error} | SQL: " . substr($sql, 0, 200));
            return false;
        }
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        return $stmt;
    }

    public static function fetchOne($conn, $sql, $params = [], $types = '') {
        $stmt = self::query($conn, $sql, $params, $types);
        if (!$stmt) return null;
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();
        return $row;
    }

    public static function fetchAll($conn, $sql, $params = [], $types = '') {
        $stmt = self::query($conn, $sql, $params, $types);
        if (!$stmt) return [];
        $result = $stmt->get_result();
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    public static function insert($conn, $sql, $params = [], $types = '') {
        $stmt = self::query($conn, $sql, $params, $types);
        if (!$stmt) return false;
        $id = $stmt->insert_id;
        $stmt->close();
        return $id;
    }

    public static function execute($conn, $sql, $params = [], $types = '') {
        $stmt = self::query($conn, $sql, $params, $types);
        if (!$stmt) return false;
        $affected = $stmt->affected_rows;
        $stmt->close();
        return $affected;
    }
}
?>