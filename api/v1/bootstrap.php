<?php
/**
 * Expense Tracker Mobile API — shared bootstrap.
 *
 * Reuses the website's config, security, banking and savings domain classes so
 * both clients read and write the same MySQL records. Nothing in this folder
 * is a separate database or a copy of the website logic.
 */
declare(strict_types=1);

if (!defined('MOBILE_API')) {
    http_response_code(403);
    exit('Direct access not allowed.');
}

define('API_VERSION', '1.0.0');
define('API_TOKEN_LIFETIME_DAYS', 30);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/banking.php';
require_once __DIR__ . '/../../config/savings.php';
require_once __DIR__ . '/../../mail_config.php';
require_once __DIR__ . '/../../config/auth_flow.php';

// The API is stateless (Bearer tokens). Close the PHP session opened by
// config/database.php so concurrent requests do not block each other.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-API-Version: ' . API_VERSION);

$GLOBALS['api_auth'] = null;
$GLOBALS['api_input'] = null;
$GLOBALS['api_raw_body'] = null;

// ── Responses ───────────────────────────────────────────────────────

function api_respond(array $data = [], ?string $message = null, int $status = 200): void
{
    http_response_code($status);
    $payload = ['success' => true, 'data' => $data];
    if ($message !== null && $message !== '') {
        $payload['message'] = $message;
    }
    $payload['api_version'] = API_VERSION;
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit();
}

function api_fail(string $error, int $status = 400, ?string $code = null, array $extra = []): void
{
    http_response_code($status);
    $payload = ['success' => false, 'error' => $error];
    if ($code !== null) {
        $payload['code'] = $code;
    }
    foreach ($extra as $k => $v) {
        if (!array_key_exists($k, $payload)) {
            $payload[$k] = $v;
        }
    }
    $payload['api_version'] = API_VERSION;
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit();
}

function api_require_method(string $expected): void
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method !== strtoupper($expected)) {
        api_fail("$expected method required.", 405, 'method_not_allowed');
    }
}

// ── Input helpers ───────────────────────────────────────────────────

function api_raw_body(): string
{
    if ($GLOBALS['api_raw_body'] === null) {
        $raw = file_get_contents('php://input');
        $GLOBALS['api_raw_body'] = $raw === false ? '' : $raw;
    }
    return (string) $GLOBALS['api_raw_body'];
}

/** JSON body merged over form fields. Invalid JSON is rejected. */
function api_input(): array
{
    if ($GLOBALS['api_input'] !== null) {
        return $GLOBALS['api_input'];
    }
    $raw = trim(api_raw_body());
    $json = [];
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            api_fail('Request body must be valid JSON.', 400, 'invalid_json');
        }
        $json = $decoded;
    }
    $GLOBALS['api_input'] = array_merge($_POST, $json);
    return $GLOBALS['api_input'];
}

function api_str(array $src, string $key, string $default = ''): string
{
    if (!array_key_exists($key, $src) || $src[$key] === null) return $default;
    if (is_array($src[$key]) || is_object($src[$key])) return $default;
    return trim((string) $src[$key]);
}

function api_query(string $key, string $default = ''): string
{
    if (!isset($_GET[$key]) || is_array($_GET[$key])) return $default;
    return trim((string) $_GET[$key]);
}

function api_bool($value): bool
{
    if (is_bool($value)) return $value;
    if (is_int($value) || is_float($value)) return $value != 0;
    if (is_string($value)) {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
    return false;
}

function api_clean_text($value, int $max = 255): string
{
    $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $value));
    if ($value === '') return '';
    return mb_substr($value, 0, $max);
}

/** Names: 2–100 letters/spaces/dots/hyphens/apostrophes, stored as typed. */
function api_validate_name($raw)
{
    $name = api_clean_text($raw, 100);
    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) return false;
    if (!preg_match('/^[a-zA-Z\s\.\-\'"]+$/', $name)) return false;
    return $name;
}

function api_validate_month($month): string
{
    $month = (string) $month;
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) return date('Y-m');
    $year = (int) substr($month, 0, 4);
    if ($year < 2000 || $year > 2100) return date('Y-m');
    return $month;
}

function api_money_out($value): float
{
    return round((float) $value, 2);
}

// ── Rate limiting ───────────────────────────────────────────────────

function api_rate_limit(string $key, int $max, int $window): void
{
    $rate = Security::checkRateLimit($key, $max, $window);
    if (!$rate['allowed']) {
        api_fail($rate['message'] ?? 'Too many requests. Please try again later.', 429, 'rate_limited', [
            'retry_after' => (int) ($rate['retry_after'] ?? $window),
        ]);
    }
}

function api_user_write_limit(int $userId, string $action = 'write'): void
{
    api_rate_limit('api_' . $action . '_' . $userId, 120, 60);
}

// ── Bearer token authentication ─────────────────────────────────────

function api_auth_header(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $header = (string) $value;
                break;
            }
        }
    }
    if ($header === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $header = (string) $value;
                break;
            }
        }
    }
    return trim($header);
}

function api_bearer_token(): string
{
    $header = api_auth_header();
    if ($header === '') return '';
    if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) return '';
    return $m[1];
}

function api_issue_token(mysqli $conn, int $userId, string $deviceName = ''): array
{
    $token = bin2hex(random_bytes(64)); // 128 hex characters, 512 bits of entropy
    $hash = hash('sha256', $token);
    $expires = date('Y-m-d H:i:s', time() + API_TOKEN_LIFETIME_DAYS * 86400);
    $device = api_clean_text($deviceName !== '' ? $deviceName : 'Android device', 100);

    // Remove stale rows for this user so the table cannot grow forever.
    Security::execute($conn,
        "DELETE FROM api_tokens WHERE user_id = ? AND (expires_at < NOW() OR revoked_at IS NOT NULL)",
        [$userId], 'i');

    $id = Security::insert($conn,
        "INSERT INTO api_tokens(user_id, token_hash, device_name, expires_at, last_used_at) VALUES(?, ?, ?, ?, NOW())",
        [$userId, $hash, $device, $expires], 'isss');
    if (!$id) {
        api_fail('Could not create a secure session. Please try again.', 500, 'token_issue_failed');
    }
    return ['token' => $token, 'expires_at' => $expires];
}

function api_revoke_all_tokens(mysqli $conn, int $userId, ?int $exceptTokenId = null): void
{
    if ($exceptTokenId !== null) {
        Security::execute($conn,
            "UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = ? AND id <> ? AND revoked_at IS NULL",
            [$userId, $exceptTokenId], 'ii');
    } else {
        Security::execute($conn,
            "UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL",
            [$userId], 'i');
    }
}

function api_public_user(mysqli $conn, int $userId): ?array
{
    $user = Security::fetchOne($conn,
        "SELECT id, name, email, mobile_number, email_verified, onboarding_completed, onboarding_step,
                onboarding_completed_at, created_at
           FROM users WHERE id = ? LIMIT 1", [$userId], 'i');
    if (!$user) return null;

    $settings = Security::fetchOne($conn,
        "SELECT monthly_budget FROM user_settings WHERE user_id = ? LIMIT 1", [$userId], 'i');

    return [
        'id'                    => (int) $user['id'],
        'name'                  => (string) $user['name'],
        'email'                 => (string) $user['email'],
        'mobile_number'         => (string) ($user['mobile_number'] ?? ''),
        'email_verified'        => (int) $user['email_verified'] === 1,
        'onboarding_completed'  => (int) $user['onboarding_completed'] === 1,
        'onboarding_step'       => (string) ($user['onboarding_step'] ?? 'profile'),
        'onboarding_completed_at' => $user['onboarding_completed_at'] ?? null,
        'monthly_budget'        => $settings ? (float) $settings['monthly_budget'] : 0.0,
        'created_at'            => (string) $user['created_at'],
    ];
}

/**
 * Validate the Bearer token and return the signed-in user.
 * Tokens are hashed in the database, expire after 30 days and slide forward
 * while actively used so a daily user is not logged out unexpectedly.
 */
function api_require_auth(bool $requireOnboarding = true): array
{
    global $conn;
    if ($GLOBALS['api_auth'] !== null) {
        $auth = $GLOBALS['api_auth'];
        if ($requireOnboarding && empty($auth['user']['onboarding_completed'])) {
            api_fail('Finish onboarding before using this feature.', 403, 'onboarding_required');
        }
        return $auth['user'];
    }

    $token = api_bearer_token();
    if ($token === '' || !preg_match('/^[a-f0-9]{128}$/', $token)) {
        api_fail('Authentication required. Please log in.', 401, 'unauthorized');
    }
    $hash = hash('sha256', $token);

    $row = Security::fetchOne($conn,
        "SELECT t.id AS token_id, t.expires_at AS token_expires_at, t.revoked_at AS token_revoked_at,
                u.id, u.name, u.email, u.mobile_number, u.email_verified, u.onboarding_completed,
                u.onboarding_step, u.created_at
           FROM api_tokens t
           JOIN users u ON u.id = t.user_id
          WHERE t.token_hash = ? LIMIT 1", [$hash], 's');

    if (!$row || $row['token_revoked_at'] !== null) {
        api_fail('Your session is invalid or has ended. Please log in again.', 401, 'unauthorized');
    }
    if (strtotime((string) $row['token_expires_at']) <= time()) {
        Security::execute($conn, "UPDATE api_tokens SET revoked_at = NOW() WHERE id = ?", [(int) $row['token_id']], 'i');
        api_fail('Your session has expired. Please log in again.', 401, 'session_expired');
    }
    if ((int) $row['email_verified'] !== 1) {
        api_fail('Verify your email address before using the app.', 403, 'email_not_verified');
    }
    if ($requireOnboarding && (int) $row['onboarding_completed'] !== 1) {
        api_fail('Finish onboarding before using this feature.', 403, 'onboarding_required');
    }

    $tokenId = (int) $row['token_id'];
    $expiresTs = strtotime((string) $row['token_expires_at']);
    if ($expiresTs < time() + 7 * 86400) {
        $newExpiry = date('Y-m-d H:i:s', time() + API_TOKEN_LIFETIME_DAYS * 86400);
        Security::execute($conn,
            "UPDATE api_tokens SET expires_at = ?, last_used_at = NOW() WHERE id = ?",
            [$newExpiry, $tokenId], 'si');
    } else {
        Security::execute($conn, "UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?", [$tokenId], 'i');
    }

    $user = [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'email' => (string) $row['email'],
        'email_verified' => 1,
        'onboarding_completed' => (int) $row['onboarding_completed'],
        'onboarding_step' => (string) ($row['onboarding_step'] ?? 'profile'),
    ];
    $GLOBALS['api_auth'] = ['user' => $user, 'token_id' => $tokenId];
    return $user;
}

// ── Shared formatters (never include a full account number) ─────────

function api_bank_account_public(mysqli $conn, int $userId, array $account): array
{
    $accountId = (int) $account['id'];
    $linked = Security::fetchOne($conn,
        "SELECT COUNT(*) AS c FROM bank_transactions
          WHERE bank_account_id = ? AND user_id = ? AND source_type IN ('expense','income')",
        [$accountId, $userId], 'ii');
    $linkedCount = (int) ($linked['c'] ?? 0);
    if ($linkedCount === 0) {
        $e = Security::fetchOne($conn, "SELECT COUNT(*) AS c FROM expenses WHERE bank_account_id = ? AND user_id = ?", [$accountId, $userId], 'ii');
        $i = Security::fetchOne($conn, "SELECT COUNT(*) AS c FROM incomes WHERE bank_account_id = ? AND user_id = ?", [$accountId, $userId], 'ii');
        $linkedCount = (int) ($e['c'] ?? 0) + (int) ($i['c'] ?? 0);
    }

    return [
        'id'                   => $accountId,
        'bank_name'            => (string) $account['bank_name'],
        'bank_code'            => Banking::bankCode($account['bank_name']),
        'account_holder_name'  => (string) $account['account_holder_name'],
        'account_number_masked'=> Banking::maskAccount($account['account_number']),
        'ifsc_code'            => (string) $account['ifsc_code'],
        'account_type'         => (string) $account['account_type'],
        'branch_name'          => (string) $account['branch_name'],
        'opening_balance'      => api_money_out($account['opening_balance']),
        'current_balance'      => api_money_out($account['current_balance']),
        'nickname'             => (string) ($account['nickname'] ?? ''),
        'display_name'         => Banking::displayName($account),
        'is_default'           => (int) ($account['is_default'] ?? 0) === 1,
        'is_active'            => (int) ($account['is_active'] ?? 1) === 1,
        'has_linked_transactions' => $linkedCount > 0,
        'linked_transactions_count' => $linkedCount,
        'created_at'           => (string) $account['created_at'],
    ];
}

function api_goal_public(array $goal): array
{
    $target = (float) $goal['target_amount'];
    $saved = (float) $goal['saved_amount'];
    $percent = $target > 0 ? min(100, max(0, ($saved / $target) * 100)) : 0.0;
    $icon = (string) ($goal['icon'] ?? 'piggy');
    return [
        'id'            => (int) $goal['id'],
        'goal_name'     => (string) $goal['goal_name'],
        'description'   => (string) ($goal['description'] ?? ''),
        'category'      => (string) $goal['category'],
        'icon'          => $icon,
        'icon_emoji'    => Savings::iconEmoji($icon),
        'target_amount' => api_money_out($target),
        'saved_amount'  => api_money_out($saved),
        'remaining'     => api_money_out(max(0, $target - $saved)),
        'percent'       => round($percent, 2),
        'target_date'   => $goal['target_date'] ?? null,
        'status'        => (string) $goal['status'],
        'completed_at'  => $goal['completed_at'] ?? null,
        'created_at'    => (string) $goal['created_at'],
        'updated_at'    => (string) ($goal['updated_at'] ?? $goal['created_at']),
    ];
}

function api_savings_txn_public(array $txn): array
{
    return [
        'id'               => (int) $txn['id'],
        'goal_id'          => (int) $txn['goal_id'],
        'goal_name'        => (string) ($txn['goal_name'] ?? ''),
        'icon_emoji'       => Savings::iconEmoji((string) ($txn['icon'] ?? 'piggy')),
        'transaction_type' => (string) $txn['transaction_type'],
        'amount'           => api_money_out($txn['amount']),
        'balance_after'    => api_money_out($txn['balance_after']),
        'transaction_date' => (string) $txn['transaction_date'],
        'description'      => (string) ($txn['description'] ?? ''),
    ];
}

// Registered last, so an unexpected failure always returns JSON instead of HTML.
set_exception_handler(function (Throwable $e): void {
    error_log('[MOBILE API] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    api_fail('Server error. Please try again.', 500, 'server_error');
});
