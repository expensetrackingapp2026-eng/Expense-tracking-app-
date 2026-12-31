<?php
/**
 * End-to-end test for the native mobile REST API (api/v1).
 *
 * Run:  php tests/mobile_api_test.php
 * Optional base URL argument:
 *       php tests/mobile_api_test.php http://127.0.0.1:8080/ExpenseTracker/api/v1/index.php
 * Database settings come from ET_DB_HOST, ET_DB_USER, ET_DB_PASS, ET_DB_NAME.
 *
 * What it covers
 *   health/meta, password login, onboarding (profile + bank + skip guard), OTP
 *   verification with a seeded hashed code, bank CRUD/default/toggle/detail,
 *   expense + income CRUD with bank ledger sync, budget, Piggy Bank goals /
 *   deposits / withdrawals / idempotency / auto-save, reports, profile update,
 *   password change + token revocation, logout, ownership isolation (user B
 *   cannot read or change user A's records), and clean-up of all test rows.
 *
 * It creates two temporary verified users and one temporary unverified user,
 * all with @example.test email addresses, then deletes them (cascade removes
 * their data). The user's real accounts are never touched.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$baseUrl = $argv[1] ?? 'http://127.0.0.1:8080/ExpenseTracker/api/v1/index.php';
$pass = 0;
$fail = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "FAIL  $name" . ($detail !== '' ? " — $detail" : '') . PHP_EOL;
    }
}

function req(string $method, string $route, $body = null, ?string $token = null, array $query = []): array
{
    global $baseUrl;
    $url = $baseUrl . '?route=' . rawurlencode($route);
    foreach ($query as $k => $v) $url .= '&' . rawurlencode($k) . '=' . rawurlencode((string) $v);
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'json' => is_array($json) ? $json : [], 'raw' => (string) $raw, 'error' => $err];
}

function ok(array $r): bool
{
    return ($r['status'] >= 200 && $r['status'] < 300) && !empty($r['json']['success']);
}

function data(array $r): array
{
    return is_array($r['json']['data'] ?? null) ? $r['json']['data'] : [];
}

function errCode(array $r): string
{
    return (string) ($r['json']['code'] ?? '');
}

// ── Test database and fixtures ───────────────────────────────────────
require_once $root . '/config/security.php';
mysqli_report(MYSQLI_REPORT_OFF);
$DB_HOST = getenv('ET_DB_HOST') ?: 'localhost';
$DB_USER = getenv('ET_DB_USER') ?: 'root';
$DB_PASS = getenv('ET_DB_PASS') ?: '';
$DB_NAME = getenv('ET_DB_NAME') ?: 'expense_tracker';
$db = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
if ($db->connect_error) {
    fwrite(STDERR, 'DB connection failed: ' . $db->connect_error . PHP_EOL);
    exit(2);
}
$db->set_charset('utf8mb4');

$stamp = (string) time();
$emailA = "api.test.$stamp.a@example.test";
$emailB = "api.test.$stamp.b@example.test";
$emailC = "api.test.$stamp.c@example.test";
$mobileBase = '98' . substr($stamp, -8);
$mobileA = $mobileBase . '1';
$mobileB = $mobileBase . '2';
$mobileC = $mobileBase . '3';
$pwA = 'ApiTest!Pass9';
$pwNew = 'ApiTest!NewPass9';
$createdIds = [];

function makeUser(mysqli $db, string $name, string $email, string $password, string $mobile, int $verified, int $onboarded): int
{
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $step = $onboarded ? 'done' : 'profile';
    $doneAt = $onboarded ? date('Y-m-d H:i:s') : null;
    $stmt = $db->prepare("INSERT INTO users(name, email, password, mobile_number, email_verified, onboarding_completed, onboarding_step, onboarding_completed_at)
                          VALUES(?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param('ssssiiss', $name, $email, $hash, $mobile, $verified, $onboarded, $step, $doneAt);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    return $id;
}

// Start from a clean slate, then create fixtures.
cleanup();
$uidA = makeUser($db, 'API Test A', $emailA, $pwA, $mobileA, 1, 0);
$uidB = makeUser($db, 'API Test B', $emailB, $pwA, $mobileB, 1, 1);
$uidC = makeUser($db, 'API Test C', $emailC, $pwA, $mobileC, 0, 0);
$createdIds = [$uidA, $uidB, $uidC];

function cleanup(): void
{
    global $db;
    // Every API test account uses @example.test, so removing the whole prefix is
    // safe and also clears rows left over if an earlier test run was interrupted.
    // expenses.user_id is an older FK without ON DELETE CASCADE, so remove those
    // rows first; everything else cascades from users or bank_accounts.
    $db->query("DELETE e FROM expenses e JOIN users u ON u.id = e.user_id WHERE u.email LIKE 'api.test.%@example.test'");
    $db->query("DELETE FROM users WHERE email LIKE 'api.test.%@example.test'");
    $db->query("DELETE FROM rate_limits WHERE identifier LIKE '%api.test.%' OR identifier LIKE '%api_register_%' OR identifier LIKE '%127.0.0.1:api_%' OR identifier LIKE '%127.0.0.1:login_pw_98%' OR identifier LIKE '%127.0.0.1:otp_%'");
}
register_shutdown_function('cleanup');

function testUuid(): string
{
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

// ════════════════════════════════════════════════════════════════════
echo "== Public endpoints and auth guards ==\n";
// ════════════════════════════════════════════════════════════════════
$r = req('GET', 'health');
check('health 200', ok($r) && (data($r)['status'] ?? '') === 'ok', $r['raw']);
check('health database connected', (data($r)['database'] ?? '') === 'connected');
$r = req('GET', 'meta');
check('meta returns options', ok($r) && count(data($r)['expense_categories'] ?? []) === 5 && count(data($r)['banks'] ?? []) >= 10);
check('meta has no user data', !isset(data($r)['users']));
$r = req('GET', 'dashboard');
check('dashboard without token → 401', $r['status'] === 401 && errCode($r) === 'unauthorized', $r['raw']);
$r = req('GET', 'dashboard', null, 'not-a-token');
check('dashboard with bad token → 401', $r['status'] === 401);
$r = req('GET', 'nope');
check('unknown route → 404', $r['status'] === 404);
$r = req('GET', 'auth/login');
check('wrong method → 404/405', in_array($r['status'], [404, 405], true));

// ════════════════════════════════════════════════════════════════════
echo "== Registration validation + password login ==\n";
// ════════════════════════════════════════════════════════════════════
$r = req('POST', 'auth/register', ['name' => 'X', 'email' => $emailA, 'password' => $pwA]);
check('register rejects short name', $r['status'] === 422 && errCode($r) === 'invalid_name');
$r = req('POST', 'auth/register', ['name' => 'Valid Name', 'email' => 'bad-email', 'password' => $pwA]);
check('register rejects invalid email', $r['status'] === 422 && errCode($r) === 'invalid_email');
$r = req('POST', 'auth/register', ['name' => 'Valid Name', 'email' => $emailA, 'password' => 'weak']);
check('register rejects weak password', $r['status'] === 422 && errCode($r) === 'weak_password');
$r = req('POST', 'auth/register', ['name' => 'Valid Name', 'email' => $emailA, 'mobile_number' => $mobileA, 'password' => $pwA]);
check('register rejects existing verified email', $r['status'] === 409 && errCode($r) === 'email_exists', $r['raw']);
$r = req('POST', 'auth/register', ['name' => 'Other Person', 'email' => "api.test.$stamp.new@example.test", 'mobile_number' => $mobileB, 'password' => $pwA]);
check('register rejects duplicate mobile', $r['status'] === 409 && errCode($r) === 'mobile_exists', $r['raw']);

$r = req('POST', 'auth/login', ['identifier' => $emailA, 'password' => 'WrongPass1']);
check('login wrong password → 401', $r['status'] === 401);
$r = req('POST', 'auth/login', ['identifier' => $emailA, 'password' => $pwA, 'device_name' => 'API test device']);
check('login user A → token', ok($r) && strlen((string) (data($r)['token'] ?? '')) === 128, $r['raw']);
$tokenA = (string) (data($r)['token'] ?? '');
check('login user A not onboarded', (data($r)['user']['onboarding_completed'] ?? null) === false);
$r = req('POST', 'auth/login', ['identifier' => $mobileA, 'password' => $pwA]);
check('login with mobile number works', ok($r) && strlen((string) (data($r)['token'] ?? '')) === 128);
$tokenA2 = (string) (data($r)['token'] ?? '');

$r = req('GET', 'me', null, $tokenA);
check('me returns user A', ok($r) && (data($r)['user']['email'] ?? '') === $emailA);
$r = req('GET', 'dashboard', null, $tokenA);
check('dashboard before onboarding → 403', $r['status'] === 403 && errCode($r) === 'onboarding_required', $r['raw']);

// ════════════════════════════════════════════════════════════════════
echo "== Onboarding (profile → optional bank step) ==\n";
// ════════════════════════════════════════════════════════════════════
$r = req('POST', 'onboarding/profile', ['name' => 'API Test A', 'mobile_number' => $mobileA, 'monthly_budget' => '-5'], $tokenA);
check('onboarding rejects negative budget', $r['status'] === 422 && errCode($r) === 'invalid_budget');
$r = req('POST', 'onboarding/profile', ['name' => 'API Test A', 'mobile_number' => $mobileA, 'monthly_budget' => '20000'], $tokenA);
check('onboarding profile saved, next step bank', ok($r) && (data($r)['next_step'] ?? '') === 'bank' && (data($r)['user']['onboarding_step'] ?? '') === 'bank', $r['raw']);

$r = req('POST', 'onboarding/bank', [
    'bank_name' => 'State Bank of India', 'account_holder_name' => 'API Test A', 'account_number' => '123456789012',
    'ifsc_code' => 'BADIFSC', 'account_type' => 'Savings', 'branch_name' => 'Test Branch', 'opening_balance' => '10000',
], $tokenA);
check('onboarding bank rejects bad IFSC', $r['status'] === 422 && errCode($r) === 'validation_failed');
$r = req('POST', 'onboarding/bank', [
    'bank_name' => 'State Bank of India', 'account_holder_name' => 'API Test A', 'account_number' => '123456789012',
    'ifsc_code' => 'SBIN0001234', 'account_type' => 'Savings', 'branch_name' => 'Test Branch', 'opening_balance' => '10000', 'nickname' => 'Primary',
], $tokenA);
check('onboarding bank created + onboarding complete', ok($r) && (data($r)['user']['onboarding_completed'] ?? false) === true && (data($r)['account']['current_balance'] ?? null) === 10000.0, $r['raw']);
check('onboarding bank response masks account number', !str_contains($r['raw'], '123456789012') && str_contains($r['raw'], '**** **** 9012'));
$bankA = (int) (data($r)['account']['id'] ?? 0);
$r = req('POST', 'onboarding/skip', [], $tokenA);
check('onboarding cannot be skipped twice', $r['status'] === 409);
$r = req('POST', 'onboarding/bank', ['bank_name' => 'HDFC Bank'], $tokenA);
check('onboarding bank after completion → 409', $r['status'] === 409);

$r = req('GET', 'dashboard', null, $tokenA);
check('dashboard after onboarding works (spendable 0; opening bank balance is not income)', ok($r) && (data($r)['available_balance'] ?? null) === 0.0 && (data($r)['total_income'] ?? null) === 0.0, $r['raw']);
check('dashboard shows onboarding account balance separately', (data($r)['bank']['total_balance'] ?? null) === 10000.0 && (data($r)['bank']['count'] ?? 0) === 1);

// ════════════════════════════════════════════════════════════════════
echo "== Bank accounts: create, duplicates, edit, detail, ownership ==\n";
// ════════════════════════════════════════════════════════════════════
$r = req('POST', 'banks/accounts', [
    'bank_name' => 'HDFC Bank', 'account_holder_name' => 'API Test A', 'account_number' => '987654321098',
    'confirm_account_number' => '987654321099', 'ifsc_code' => 'HDFC0001234', 'account_type' => 'Salary',
    'branch_name' => 'MG Road', 'opening_balance' => '5000', 'nickname' => 'Salary',
], $tokenA);
check('bank create rejects mismatched confirm number', $r['status'] === 422 && errCode($r) === 'account_mismatch');
$r = req('POST', 'banks/accounts', [
    'bank_name' => 'HDFC Bank', 'account_holder_name' => 'API Test A', 'account_number' => '987654321098',
    'confirm_account_number' => '987654321098', 'ifsc_code' => 'HDFC0001234', 'account_type' => 'Salary',
    'branch_name' => 'MG Road', 'opening_balance' => '5000', 'nickname' => 'Salary',
], $tokenA);
check('bank create second account', ok($r) && (data($r)['account']['bank_code'] ?? '') === 'HDFC' && (data($r)['account']['is_default'] ?? true) === false, $r['raw']);
$bankB = (int) (data($r)['account']['id'] ?? 0);
check('bank create response has no full account number', !str_contains($r['raw'], '987654321098') && str_contains($r['raw'], '**** **** 1098'));
$r = req('POST', 'banks/accounts', [
    'bank_name' => 'HDFC Bank', 'account_holder_name' => 'API Test A', 'account_number' => '987654321098',
    'confirm_account_number' => '987654321098', 'ifsc_code' => 'HDFC0001234', 'account_type' => 'Salary',
    'branch_name' => 'MG Road', 'opening_balance' => '5000',
], $tokenA);
check('duplicate bank account blocked', $r['status'] === 409, $r['raw']);
$r = req('GET', 'banks/accounts', null, $tokenA);
check('bank list returns 2 masked accounts', ok($r) && count(data($r)['accounts'] ?? []) === 2 && !str_contains($r['raw'], '123456789012') && !str_contains($r['raw'], '987654321098'));
check('bank list total balance = 15000', (data($r)['total_balance'] ?? null) === 15000.0);
$r = req('POST', 'banks/accounts/update', [
    'id' => $bankB, 'bank_name' => 'HDFC Bank', 'account_holder_name' => 'API Test A', 'account_number' => '',
    'confirm_account_number' => '', 'ifsc_code' => 'HDFC0001234', 'account_type' => 'Current',
    'branch_name' => 'MG Road', 'opening_balance' => '5000', 'nickname' => 'Salary 2', 'is_default' => true, 'is_active' => true,
], $tokenA);
check('bank update with blank number keeps existing number', ok($r) && (data($r)['account']['account_type'] ?? '') === 'Current' && (data($r)['account']['is_default'] ?? false) === true && !str_contains($r['raw'], '987654321098'), $r['raw']);
$r = req('POST', 'banks/accounts/update', [
    'id' => $bankB, 'bank_name' => 'HDFC Bank', 'account_holder_name' => 'API Test A', 'account_number' => '111122223333',
    'confirm_account_number' => '111122223333', 'ifsc_code' => 'HDFC0001234', 'account_type' => 'Current',
    'branch_name' => 'MG Road', 'opening_balance' => '5000', 'nickname' => 'Salary 2', 'is_default' => true, 'is_active' => true,
], $tokenA);
check('bank update changes account number', ok($r) && (data($r)['account']['account_number_masked'] ?? '') === '**** **** 3333' && !str_contains($r['raw'], '111122223333'), $r['raw']);
$r = req('POST', 'banks/accounts/toggle', ['id' => $bankB], $tokenA);
check('bank toggle deactivates', ok($r) && (data($r)['is_active'] ?? true) === false);
$r = req('POST', 'banks/accounts/default', ['id' => $bankB], $tokenA);
check('inactive account cannot be made default', $r['status'] === 422);
$r = req('POST', 'banks/accounts/toggle', ['id' => $bankB], $tokenA);
check('bank toggle reactivates', ok($r) && (data($r)['is_active'] ?? false) === true);
$r = req('GET', 'banks/accounts/detail', null, $tokenA, ['id' => $bankA]);
check('bank detail returns account + opening ledger', ok($r) && count(data($r)['transactions'] ?? []) === 1 && !str_contains($r['raw'], '123456789012'), $r['raw']);

// Login user B for ownership tests.
$r = req('POST', 'auth/login', ['identifier' => $emailB, 'password' => $pwA]);
check('login user B', ok($r));
$tokenB = (string) (data($r)['token'] ?? '');
$r = req('GET', 'banks/accounts/detail', null, $tokenB, ['id' => $bankA]);
check('user B cannot view user A bank detail', $r['status'] === 404);
$r = req('POST', 'banks/accounts/update', [
    'id' => $bankA, 'bank_name' => 'Hacked Bank', 'account_holder_name' => 'B', 'account_number' => '', 'confirm_account_number' => '',
    'ifsc_code' => 'HDFC0001234', 'account_type' => 'Savings', 'branch_name' => 'X', 'opening_balance' => '1',
], $tokenB);
check('user B cannot edit user A bank', $r['status'] === 404);
$r = req('POST', 'banks/accounts/delete', ['id' => $bankA], $tokenB);
check('user B cannot delete user A bank', $r['status'] === 404);
$r = req('POST', 'banks/accounts', [
    'bank_name' => 'ICICI Bank', 'account_holder_name' => 'API Test B', 'account_number' => '555566667777',
    'confirm_account_number' => '555566667777', 'ifsc_code' => 'ICIC0001234', 'account_type' => 'Savings',
    'branch_name' => 'B Branch', 'opening_balance' => '100',
], $tokenB);
check('user B creates own bank', ok($r));
$bankUserB = (int) (data($r)['account']['id'] ?? 0);

// ════════════════════════════════════════════════════════════════════
echo "== Expenses / incomes + bank ledger sync ==\n";
// ════════════════════════════════════════════════════════════════════
$today = date('Y-m-d');
$r = req('POST', 'expenses', ['title' => 'Lunch', 'amount' => '-10', 'category' => 'Food', 'expense_date' => $today, 'bank_account_id' => $bankA], $tokenA);
check('expense rejects negative amount', $r['status'] === 422 && errCode($r) === 'invalid_amount');
$r = req('POST', 'expenses', ['title' => 'Lunch', 'amount' => '100', 'category' => 'NotACategory', 'expense_date' => $today], $tokenA);
check('expense rejects invalid category', $r['status'] === 422 && errCode($r) === 'invalid_category');
$r = req('POST', 'expenses', ['title' => 'Lunch', 'amount' => '100', 'category' => 'Food', 'expense_date' => $today, 'bank_account_id' => $bankUserB], $tokenA);
check('user A cannot link user B bank account', $r['status'] === 422 && errCode($r) === 'invalid_bank_account');
$r = req('POST', 'expenses', ['title' => 'Lunch', 'amount' => '1500', 'category' => 'Food', 'expense_date' => $today, 'description' => 'Team lunch', 'bank_account_id' => $bankA], $tokenA);
check('create expense linked to bank A', ok($r) && (data($r)['item']['amount'] ?? null) === 1500.0 && (data($r)['item']['bank_account_id'] ?? 0) === $bankA, $r['raw']);
$expenseId = (int) (data($r)['item']['id'] ?? 0);
$r = req('GET', 'banks/accounts/detail', null, $tokenA, ['id' => $bankA]);
check('expense debits bank A: 10000 → 8500', ok($r) && (data($r)['account']['current_balance'] ?? null) === 8500.0 && count(data($r)['transactions'] ?? []) === 2, $r['raw']);

$r = req('POST', 'incomes', ['title' => 'Salary', 'amount' => '2500', 'category' => 'Salary', 'income_date' => $today, 'bank_account_id' => $bankA], $tokenA);
check('create income linked to bank A', ok($r) && (data($r)['item']['amount'] ?? null) === 2500.0, $r['raw']);
$incomeId = (int) (data($r)['item']['id'] ?? 0);
$r = req('GET', 'banks/accounts/detail', null, $tokenA, ['id' => $bankA]);
check('income credits bank A: 8500 → 11000', ok($r) && (data($r)['account']['current_balance'] ?? null) === 11000.0);

$r = req('POST', 'expenses/update', ['id' => $expenseId, 'title' => 'Team lunch', 'amount' => '2000', 'category' => 'Shopping', 'expense_date' => $today, 'description' => 'Updated', 'bank_account_id' => $bankA], $tokenA);
check('update expense works', ok($r) && (data($r)['item']['amount'] ?? null) === 2000.0 && (data($r)['item']['category'] ?? '') === 'Shopping', $r['raw']);
$r = req('GET', 'banks/accounts/detail', null, $tokenA, ['id' => $bankA]);
check('edited expense re-syncs bank A to 10500 (no double debit)', ok($r) && (data($r)['account']['current_balance'] ?? null) === 10500.0, $r['raw']);

$r = req('POST', 'expenses/update', ['id' => $expenseId, 'title' => 'Hacked', 'amount' => '1', 'category' => 'Food', 'expense_date' => $today], $tokenB);
check('user B cannot edit user A expense', $r['status'] === 404);
$r = req('POST', 'expenses/delete', ['id' => $expenseId], $tokenB);
check('user B cannot delete user A expense', $r['status'] === 404);
$r = req('GET', 'expenses', null, $tokenB);
check('user B expense list is empty (isolated)', ok($r) && (data($r)['count'] ?? -1) === 0);

$r = req('POST', 'incomes/delete', ['id' => $incomeId], $tokenA);
check('delete income restores bank A to 8000', ok($r));
$r = req('GET', 'banks/accounts/detail', null, $tokenA, ['id' => $bankA]);
check('bank A after income delete', (data($r)['account']['current_balance'] ?? null) === 8000.0, $r['raw']);
$r = req('POST', 'expenses/delete', ['id' => $expenseId], $tokenA);
check('delete expense restores bank A to 10000', ok($r));
$r = req('GET', 'banks/accounts/detail', null, $tokenA, ['id' => $bankA]);
check('bank A after expense delete', (data($r)['account']['current_balance'] ?? null) === 10000.0, $r['raw']);

$r = req('POST', 'expenses', ['title' => 'Groceries', 'amount' => '1200', 'category' => 'Food', 'expense_date' => $today, 'bank_account_id' => ''], $tokenA);
check('create unlinked expense', ok($r));
$expenseKeep = (int) (data($r)['item']['id'] ?? 0);
$r = req('POST', 'incomes', ['title' => 'Freelance project', 'amount' => '5000', 'category' => 'Freelance', 'income_date' => $today], $tokenA);
check('create unlinked income', ok($r));
$incomeKeep = (int) (data($r)['item']['id'] ?? 0);

$r = req('GET', 'expenses', null, $tokenA, ['month' => date('Y-m'), 'category' => 'Food', 'q' => 'Groc']);
check('expense list filters by month/category/search', ok($r) && (data($r)['count'] ?? 0) === 1 && (data($r)['total'] ?? null) === 1200.0, $r['raw']);
$r = req('GET', 'expenses', null, $tokenA, ['month' => 'bad']);
check('expense list rejects invalid month', $r['status'] === 422);
$r = req('GET', 'incomes', null, $tokenA);
check('income list returns 1 income', ok($r) && (data($r)['count'] ?? 0) === 1 && (data($r)['total'] ?? null) === 5000.0);
// Link one expense, verify deletion is blocked, then remove it and verify the
// bank balance is restored before continuing.
$r = req('POST', 'expenses', ['title' => 'Bank fee', 'amount' => '50', 'category' => 'Bills', 'expense_date' => $today, 'bank_account_id' => $bankA], $tokenA);
check('create linked expense for delete-lock check', ok($r));
$lockedExpenseId = (int) (data($r)['item']['id'] ?? 0);
$r = req('POST', 'banks/accounts/delete', ['id' => $bankA], $tokenA);
check('bank account with linked ledger cannot be deleted', $r['status'] === 422, $r['raw']);
$r = req('POST', 'expenses/delete', ['id' => $lockedExpenseId], $tokenA);
check('delete-lock expense removed', ok($r));
$r = req('GET', 'banks/accounts/detail', null, $tokenA, ['id' => $bankA]);
check('bank A restored to 10000 after delete-lock expense', ok($r) && (data($r)['account']['current_balance'] ?? null) === 10000.0, $r['raw']);

// ════════════════════════════════════════════════════════════════════
echo "== Budget ==\n";
// ════════════════════════════════════════════════════════════════════
$r = req('POST', 'budget', ['monthly_budget' => '-5'], $tokenA);
check('budget rejects negative value', $r['status'] === 422);
$r = req('POST', 'budget', ['monthly_budget' => '20000'], $tokenA);
check('budget save 20000', ok($r) && (data($r)['monthly_budget'] ?? null) === 20000.0, $r['raw']);
check('budget summary spent 1200, remaining 18800', (data($r)['spent'] ?? null) === 1200.0 && (data($r)['remaining'] ?? null) === 18800.0 && (data($r)['percent'] ?? null) === 6.0);
check('budget daily series has full month', count(data($r)['daily'] ?? []) === (int) date('t'));
$r = req('GET', 'budget', null, $tokenA, ['month' => date('Y-m')]);
check('budget GET matches saved limit', ok($r) && (data($r)['monthly_budget'] ?? null) === 20000.0 && count(data($r)['categories'] ?? []) === 1, $r['raw']);

// ════════════════════════════════════════════════════════════════════
echo "== Piggy Bank / savings goals ==\n";
// ════════════════════════════════════════════════════════════════════
$future = date('Y-m-d', strtotime('+90 days'));
$r = req('POST', 'savings/goals', ['goal_name' => 'X', 'target_amount' => '1000', 'target_date' => $future, 'category' => 'Gadget', 'icon' => 'laptop'], $tokenA);
check('goal rejects short name', $r['status'] === 422);
$r = req('POST', 'savings/goals', ['goal_name' => 'New Laptop', 'target_amount' => '1000', 'target_date' => date('Y-m-d', strtotime('-1 day')), 'category' => 'Gadget', 'icon' => 'laptop'], $tokenA);
check('goal rejects past target date', $r['status'] === 422);
$r = req('POST', 'savings/goals', ['goal_name' => 'New Laptop', 'target_amount' => '1000', 'target_date' => $future, 'category' => 'Gadget', 'icon' => 'laptop', 'description' => 'For work'], $tokenA);
check('create savings goal', ok($r) && (data($r)['goal']['saved_amount'] ?? null) === 0.0 && (data($r)['available_balance'] ?? null) === 3800.0, $r['raw']);
$goal1 = (int) (data($r)['goal']['id'] ?? 0);

$r = req('POST', 'savings/withdraw', ['goal_id' => $goal1, 'amount' => '100'], $tokenA);
check('cannot withdraw from locked goal', $r['status'] === 422 && errCode($r) === 'withdraw_failed', $r['raw']);
$r = req('POST', 'savings/goals/delete', ['id' => $goal1], $tokenA);
check('zero-saved goal can be deleted? (allowed only after withdraw test)', ok($r) || $r['status'] === 200);

// The previous delete removes goal1 before deposits; recreate the main flow.
$r = req('POST', 'savings/goals', ['goal_name' => 'New Laptop', 'target_amount' => '1000', 'target_date' => $future, 'category' => 'Gadget', 'icon' => 'laptop'], $tokenA);
$goal1 = (int) (data($r)['goal']['id'] ?? 0);
check('recreate goal for deposit flow', ok($r));
$rid1 = testUuid();
$rid2 = testUuid();
$r = req('POST', 'savings/deposit', ['goal_id' => $goal1, 'amount' => '400', 'request_id' => $rid1, 'description' => 'First'], $tokenA);
check('deposit 400 (locked, available 3400)', ok($r) && (data($r)['goal']['saved_amount'] ?? null) === 400.0 && (data($r)['goal']['status'] ?? '') === 'active' && (data($r)['available_balance'] ?? null) === 3400.0, $r['raw']);
$r = req('POST', 'savings/deposit', ['goal_id' => $goal1, 'amount' => '400', 'request_id' => $rid1], $tokenA);
check('deposit idempotency: same request id not added twice', ok($r) && (data($r)['duplicate'] ?? false) === true && (data($r)['goal']['saved_amount'] ?? null) === 400.0, $r['raw']);
$r = req('POST', 'savings/deposit', ['goal_id' => $goal1, 'amount' => '99999'], $tokenA);
check('deposit above target rejected', $r['status'] === 422, $r['raw']);
$r = req('POST', 'savings/deposit', ['goal_id' => $goal1, 'amount' => '600', 'request_id' => $rid2], $tokenA);
check('deposit 600 completes goal', ok($r) && (data($r)['goal']['saved_amount'] ?? null) === 1000.0 && (data($r)['goal']['status'] ?? '') === 'completed' && (data($r)['completed'] ?? false) === true, $r['raw']);
$r = req('POST', 'savings/withdraw', ['goal_id' => $goal1, 'amount' => '300', 'request_id' => testUuid()], $tokenA);
check('withdraw 300 from completed goal (available 3100)', ok($r) && (data($r)['goal']['saved_amount'] ?? null) === 700.0 && (data($r)['available_balance'] ?? null) === 3100.0, $r['raw']);
$r = req('POST', 'savings/goals/update', ['id' => $goal1, 'goal_name' => 'Laptop Pro', 'target_amount' => '5000', 'target_date' => $future, 'category' => 'Gadget', 'icon' => 'laptop', 'description' => 'Upgraded'], $tokenA);
check('update goal keeps saved amount and active again (target > saved)', ok($r) && (data($r)['goal']['goal_name'] ?? '') === 'Laptop Pro' && (data($r)['goal']['target_amount'] ?? null) === 5000.0 && (data($r)['goal']['status'] ?? '') === 'active', $r['raw']);
$r = req('POST', 'savings/goals/update', ['id' => $goal1, 'goal_name' => 'Laptop Pro', 'target_amount' => '100', 'target_date' => $future, 'category' => 'Gadget', 'icon' => 'laptop'], $tokenA);
check('goal target cannot go below saved amount', $r['status'] === 422 && errCode($r) === 'target_below_saved');
$r = req('GET', 'savings/goal', null, $tokenA, ['id' => $goal1]);
check('goal detail returns goal + ledger', ok($r) && count(data($r)['transactions'] ?? []) === 3 && (data($r)['available_balance'] ?? null) === 3100.0, $r['raw']);
$r = req('POST', 'savings/goals/delete', ['id' => $goal1], $tokenA);
check('goal with saved money cannot be deleted', $r['status'] === 422 && errCode($r) === 'goal_has_savings');
// With a 5000 target the remaining 700 is locked again (same rule as the website).
$r = req('POST', 'savings/withdraw', ['goal_id' => $goal1, 'amount' => '700'], $tokenA);
check('goal re-locked after target increase', $r['status'] === 422 && errCode($r) === 'withdraw_failed', $r['raw']);
$r = req('POST', 'savings/goals/update', ['id' => $goal1, 'goal_name' => 'Laptop Pro', 'target_amount' => '700', 'target_date' => $future, 'category' => 'Gadget', 'icon' => 'laptop', 'description' => 'Upgraded'], $tokenA);
check('lowering target to saved amount completes goal again', ok($r) && (data($r)['goal']['status'] ?? '') === 'completed' && (data($r)['goal']['saved_amount'] ?? null) === 700.0, $r['raw']);
$r = req('POST', 'savings/withdraw', ['goal_id' => $goal1, 'amount' => '700', 'request_id' => testUuid()], $tokenA);
check('withdraw remaining 700 (available 3800)', ok($r) && (data($r)['goal']['saved_amount'] ?? null) === 0.0 && (data($r)['available_balance'] ?? null) === 3800.0, $r['raw']);
$r = req('POST', 'savings/goals/delete', ['id' => $goal1], $tokenA);
check('empty goal deleted', ok($r) && (data($r)['deleted'] ?? false) === true);

$r = req('GET', 'savings', null, $tokenA);
check('savings list empty after delete', ok($r) && count(data($r)['goals'] ?? []) === 0 && (data($r)['summary']['goals'] ?? -1) === 0, $r['raw']);
$r = req('POST', 'savings/settings', ['auto_save_enabled' => true, 'auto_save_amount' => '250', 'auto_save_frequency' => 'weekly'], $tokenA);
check('save auto-save settings', ok($r) && (data($r)['settings']['auto_save_enabled'] ?? false) === true && (data($r)['settings']['auto_save_amount'] ?? null) === 250.0 && (data($r)['settings']['auto_save_frequency'] ?? '') === 'weekly', $r['raw']);
$r = req('POST', 'savings/settings', ['auto_save_enabled' => true, 'auto_save_amount' => '0', 'auto_save_frequency' => 'weekly'], $tokenA);
check('auto-save rejects zero amount when enabled', $r['status'] === 422);
$r = req('POST', 'savings/settings', ['auto_save_enabled' => true, 'auto_save_amount' => '100', 'auto_save_frequency' => 'hourly'], $tokenA);
check('auto-save rejects unknown frequency', $r['status'] === 422);
$r = req('GET', 'savings', null, $tokenA);
check('savings GET carries saved settings', ok($r) && (data($r)['settings']['auto_save_amount'] ?? null) === 250.0 && count(data($r)['meta']['categories'] ?? []) >= 8);

// ════════════════════════════════════════════════════════════════════
echo "== Dashboard + reports ==\n";
// ════════════════════════════════════════════════════════════════════
$r = req('GET', 'dashboard', null, $tokenA);
$d = data($r);
check('dashboard totals: income 5000, expense 1200, balance 3800', ok($r) && ($d['total_income'] ?? null) === 5000.0 && ($d['total_expenses'] ?? null) === 1200.0 && ($d['balance'] ?? null) === 3800.0 && ($d['available_balance'] ?? null) === 3800.0, $r['raw']);
check('dashboard budget: 20000 limit, 1200 spent, 6% used', ($d['budget']['monthly_budget'] ?? null) === 20000.0 && ($d['budget']['spent'] ?? null) === 1200.0 && ($d['budget']['percent'] ?? null) === 6.0);
check('dashboard trend arrays are 7 days / 6 months', count($d['week']['labels'] ?? []) === 7 && count($d['months']['labels'] ?? []) === 6);
check('dashboard categories + recent include Food/Groceries', count($d['categories'] ?? []) === 1 && count($d['recent'] ?? []) === 2, json_encode($d['recent'] ?? []));

$r = req('GET', 'reports', null, $tokenA, ['month' => date('Y-m')]);
$rep = data($r);
check('report summary: income 5000, expense 1200, net 3800', ok($r) && ($rep['summary']['income'] ?? null) === 5000.0 && ($rep['summary']['expense'] ?? null) === 1200.0 && ($rep['summary']['net'] ?? null) === 3800.0, $r['raw']);
check('report has 12 months and top expenses', count($rep['months'] ?? []) === 12 && count($rep['top_expenses'] ?? []) === 1 && ($rep['categories'][0]['category'] ?? '') === 'Food');
$r = req('GET', 'reports', null, $tokenA, ['month' => 'bad-month']);
check('report invalid month falls back to current month', ok($r) && (data($r)['month'] ?? '') === date('Y-m'));
$r = req('GET', 'dashboard', null, $tokenB);
check('user B dashboard is isolated (zero totals)', ok($r) && (data($r)['total_income'] ?? null) === 0.0 && (data($r)['total_expenses'] ?? null) === 0.0, $r['raw']);

// ════════════════════════════════════════════════════════════════════
echo "== Profile update, password change, token revocation, logout ==\n";
// ════════════════════════════════════════════════════════════════════
$r = req('POST', 'me/update', ['name' => 'API Test A', 'email' => 'not-an-email', 'mobile_number' => $mobileA], $tokenA);
check('profile update rejects bad email', $r['status'] === 422);
$r = req('POST', 'me/update', ['name' => 'API Test A', 'email' => $emailB, 'mobile_number' => $mobileA], $tokenA);
check('profile update rejects email of another user', $r['status'] === 409 && errCode($r) === 'email_exists');
$r = req('POST', 'me/update', ['name' => 'API Test A Renamed', 'email' => $emailA, 'mobile_number' => $mobileA, 'monthly_budget' => '25000'], $tokenA);
check('profile update works + budget changes', ok($r) && (data($r)['user']['name'] ?? '') === 'API Test A Renamed' && (data($r)['user']['monthly_budget'] ?? null) === 25000.0, $r['raw']);

// Password confirmation used by the Android Piggy Bank fallback (no new token issued).
$r = req('POST', 'me/verify-password', ['password' => $pwA]);
check('verify-password requires authentication', $r['status'] === 401, $r['raw']);
$r = req('POST', 'me/verify-password', [], $tokenA);
check('verify-password rejects missing password', $r['status'] === 422 && errCode($r) === 'missing_password');
$r = req('POST', 'me/verify-password', ['password' => 'WrongPass1'], $tokenA);
check('verify-password rejects wrong password', $r['status'] === 422 && errCode($r) === 'invalid_password', $r['raw']);
$r = req('POST', 'me/verify-password', ['password' => $pwA], $tokenA);
check('verify-password accepts correct password without changing token', ok($r) && (data($r)['verified'] ?? false) === true && !array_key_exists('token', data($r) ?: []), $r['raw']);

$r = req('POST', 'me/password', ['current_password' => 'WrongPass1', 'new_password' => $pwNew, 'confirm_password' => $pwNew], $tokenA);
check('password change rejects wrong current password', $r['status'] === 422);
$r = req('POST', 'me/password', ['current_password' => $pwA, 'new_password' => 'weak', 'confirm_password' => 'weak'], $tokenA);
check('password change rejects weak password', $r['status'] === 422);
$r = req('POST', 'me/password', ['current_password' => $pwA, 'new_password' => $pwNew, 'confirm_password' => 'different'], $tokenA);
check('password change rejects mismatch', $r['status'] === 422);
$r = req('POST', 'me/password', ['current_password' => $pwA, 'new_password' => $pwNew, 'confirm_password' => $pwNew], $tokenA);
check('password change succeeds and asks re-login', ok($r) && (data($r)['reauth_required'] ?? false) === true, $r['raw']);
$r = req('GET', 'me', null, $tokenA);
check('old token revoked after password change', $r['status'] === 401, $r['raw']);
$r = req('GET', 'me', null, $tokenA2);
check('second old token also revoked', $r['status'] === 401);
$r = req('POST', 'auth/login', ['identifier' => $emailA, 'password' => $pwA]);
check('old password no longer works', $r['status'] === 401);
$r = req('POST', 'auth/login', ['identifier' => $emailA, 'password' => $pwNew]);
check('new password login works', ok($r) && strlen((string) (data($r)['token'] ?? '')) === 128);
$tokenAnew = (string) (data($r)['token'] ?? '');
$r = req('POST', 'auth/logout', [], $tokenAnew);
check('logout succeeds', ok($r) && (data($r)['logged_out'] ?? false) === true);
$r = req('GET', 'me', null, $tokenAnew);
check('logged-out token is rejected', $r['status'] === 401);

// ════════════════════════════════════════════════════════════════════
echo "== Email OTP activation flow (hashed OTP seeded; no email sent) ==\n";
// ════════════════════════════════════════════════════════════════════
$otp = '654321';
$hash = password_hash($otp, PASSWORD_BCRYPT);
$expires = date('Y-m-d H:i:s', time() + 300);
$stmt = $db->prepare("INSERT INTO otp_verification(email, otp, expires_at, attempts, created_at) VALUES(?, ?, ?, 0, NOW())");
$stmt->bind_param('sss', $emailC, $hash, $expires);
$stmt->execute();
$stmt->close();

$r = req('POST', 'auth/otp/verify', ['email' => $emailC, 'otp' => '000000']);
check('wrong OTP rejected', $r['status'] === 400 && errCode($r) === 'invalid_otp', $r['raw']);
$r = req('POST', 'auth/otp/verify', ['email' => $emailC, 'otp' => '12345']);
check('invalid OTP format rejected', $r['status'] === 422);
$r = req('POST', 'auth/otp/verify', ['email' => $emailC, 'otp' => $otp, 'device_name' => 'OTP test']);
check('correct OTP activates account + returns token', ok($r) && (data($r)['activated'] ?? false) === true && (data($r)['user']['email_verified'] ?? false) === true && strlen((string) (data($r)['token'] ?? '')) === 128, $r['raw']);
$tokenC = (string) (data($r)['token'] ?? '');
$r = req('GET', 'me', null, $tokenC);
check('OTP user can call /me', ok($r) && (data($r)['user']['onboarding_completed'] ?? true) === false);
$r = req('POST', 'auth/otp/verify', ['email' => $emailC, 'otp' => $otp]);
check('OTP is single-use', $r['status'] === 400, $r['raw']);

// Registration duplicate-check for the now-verified OTP user (no email is sent).
$r = req('POST', 'auth/register', ['name' => 'Valid Name', 'email' => $emailC, 'password' => $pwA]);
check('verified OTP user now blocks re-registration', $r['status'] === 409 && errCode($r) === 'email_exists');
$r = req('POST', 'auth/otp/request', ['identifier' => 'nobody.' . $stamp . '@example.test']);
check('OTP request for unknown email → 404', $r['status'] === 404 && errCode($r) === 'user_not_found', $r['raw']);
$r = req('POST', 'auth/otp/request', ['identifier' => 'bad-identifier']);
check('OTP request rejects invalid identifier', $r['status'] === 422);

// ════════════════════════════════════════════════════════════════════
echo "== Bank delete without linked transactions ==\n";
// ════════════════════════════════════════════════════════════════════
$r = req('POST', 'banks/accounts/delete', ['id' => $bankUserB], $tokenB);
check('user B deletes own bank with no linked transactions', ok($r) && (data($r)['deleted'] ?? false) === true, $r['raw']);
$r = req('POST', 'banks/accounts/delete', ['id' => $bankA], $tokenA . '');
// Token A was revoked earlier, so this must be unauthorized.
check('revoked token cannot delete bank account', $r['status'] === 401);

echo PHP_EOL . "API test result: $pass passed, $fail failed" . PHP_EOL;
if ($fail > 0) {
    echo "Failures:" . PHP_EOL;
    foreach ($failures as $f) echo " - $f" . PHP_EOL;
    exit(1);
}
exit(0);
