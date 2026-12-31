<?php
/**
 * End-to-end test suite for Expense Tracker.
 * Run: php tests/e2e_test.php
 * Requires: Apache on port 8080, MySQL running, app at /ExpenseTracker.
 * Database settings come from ET_DB_HOST, ET_DB_USER, ET_DB_PASS, ET_DB_NAME.
 */

declare(strict_types=1);

const BASE = 'http://localhost:8080/ExpenseTracker';
const OTP_LOG = __DIR__ . '/../otp_test_capture.txt';

$pass = 0;
$fail = 0;
$failures = [];
$section = '';

function section(string $name): void
{
    global $section;
    $section = $name;
    echo PHP_EOL . "== $name ==" . PHP_EOL;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($ok) {
        $pass++;
        echo "  PASS  $name" . PHP_EOL;
    } else {
        $fail++;
        $failures[] = "[$section] $name" . ($detail !== '' ? " — $detail" : '');
        echo "  FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . PHP_EOL;
    }
}

function makeJar(): string
{
    $f = tempnam(sys_get_temp_dir(), 'etjar');
    return $f;
}

/**
 * HTTP request helper: returns status/headers/body/location.
 */
function req(string $url, ?array $post = null, ?string $jar = null, bool $follow = true): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($post !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => 0, 'headers' => '', 'body' => '', 'location' => '', 'error' => $err];
    }
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $location = '';
    if (preg_match('/^Location:\s*(.+?)\r?$/mi', $headers, $m)) {
        $location = trim($m[1]);
    }
    return ['status' => (int) $code, 'headers' => $headers, 'body' => $body, 'location' => $location, 'error' => ''];
}

function csrfOf(string $html): ?string
{
    return preg_match('/name="_csrf"\s+value="([a-f0-9]{64})"/', $html, $m) ? $m[1] : null;
}

function lastOtpFor(string $email): ?string
{
    if (!file_exists(OTP_LOG)) return null;
    $lines = array_filter(explode(PHP_EOL, file_get_contents(OTP_LOG)));
    $otp = null;
    foreach ($lines as $line) {
        [$mail, $code] = array_pad(explode('|', $line, 2), 2, '');
        if (trim($mail) === $email) $otp = trim($code);
    }
    return $otp;
}

// ── DB helpers ─────────────────────────────────────────────────────
$DB_HOST = getenv('ET_DB_HOST') ?: 'localhost';
$DB_USER = getenv('ET_DB_USER') ?: 'root';
$DB_PASS = getenv('ET_DB_PASS') ?: '';
$DB_NAME = getenv('ET_DB_NAME') ?: 'expense_tracker';
$conn = @new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
if ($conn->connect_error) {
    fwrite(STDERR, "DB connection failed: " . $conn->connect_error . PHP_EOL);
    exit(2);
}
$conn->set_charset('utf8mb4');

function dbOne(mysqli $c, string $sql): ?array
{
    $r = $c->query($sql);
    if (!$r) return null;
    $row = $r->fetch_assoc();
    return $row ?: null;
}

function dbVal(mysqli $c, string $sql)
{
    $row = dbOne($c, $sql);
    return $row ? array_values($row)[0] : null;
}

$ALICE = 'et_test_alice@example.com';
$BOB = 'et_test_bob@example.com';
$PROBE = 'ratelimit_probe@example.com';
$today = date('Y-m-d');

// Clean any leftovers from prior runs
function cleanup(mysqli $c): void
{
    $c->query("DELETE e FROM expenses e JOIN users u ON e.user_id=u.id WHERE u.email LIKE 'et\\_%'");
    $c->query("DELETE s FROM user_settings s JOIN users u ON s.user_id=u.id WHERE u.email LIKE 'et\\_%'");
    $c->query("DELETE FROM otp_verification WHERE email LIKE 'et\\_%' OR email LIKE '%probe%'");
    $c->query("DELETE FROM sms_transactions WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'et\\_%')");
    $c->query("DELETE FROM sms_api_tokens WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'et\\_%')");
    $c->query("DELETE FROM users WHERE email LIKE 'et\\_%'");
    $c->query("DELETE FROM rate_limits WHERE identifier LIKE '%et\\_%' OR identifier LIKE '%ratelimit_probe%' OR identifier LIKE '%nobody%' OR identifier LIKE '%not-an-email%'");
}
cleanup($conn);
@unlink(OTP_LOG);
// Enable OTP capture seam (mail_config.php) for this run; removed at exit.
$flagFile = dirname(__DIR__) . '/.otp_capture_enabled';
file_put_contents($flagFile, '');

// ════════════════════════════════════════════════════════════════
section('1. Public pages & routing');
// ════════════════════════════════════════════════════════════════

$r = req(BASE . '/index.php', null, null, false);
check('index.php redirects', $r['status'] >= 300 && $r['status'] < 400, "status={$r['status']} loc={$r['location']}");
check('index.php -> login.php (no session)', str_contains($r['location'], 'login.php'), $r['location']);

$r = req(BASE . '/index.php', null, null, true);
check('index.php follows to login page', $r['status'] === 200 && strpos($r['body'], 'SEND OTP') !== false, "status={$r['status']}");

$r = req(BASE . '/login.php');
check('login.php loads (200)', $r['status'] === 200, "status={$r['status']}");
check('login.php has CSRF field', csrfOf($r['body']) !== null);
check('login.php sends X-Frame-Options: DENY', stripos($r['headers'], 'X-Frame-Options: DENY') !== false);
check('login.php sends CSP header', stripos($r['headers'], 'Content-Security-Policy:') !== false);
check('login.php sends nosniff', stripos($r['headers'], 'X-Content-Type-Options: nosniff') !== false);

$r = req(BASE . '/register.php');
check('register.php loads (200)', $r['status'] === 200 && strpos($r['body'], 'CREATE ACCOUNT') !== false, "status={$r['status']}");

// ════════════════════════════════════════════════════════════════
section('2. Auth guards (unauthenticated)');
// ════════════════════════════════════════════════════════════════

foreach (['dashboard.php', 'add_expense.php', 'view_expense.php', 'edit_profile.php', 'sms_pending.php', 'sms_transactions.php'] as $page) {
    $r = req(BASE . "/$page", null, null, false);
    $ok = $r['status'] >= 300 && $r['status'] < 400 && str_contains($r['location'], 'login.php');
    check("$page redirects to login when logged out", $ok, "status={$r['status']} loc={$r['location']}");
}

$r = req(BASE . '/verify_otp.php', null, null, false);
check('verify_otp.php redirects without pending session', $r['status'] >= 300 && $r['status'] < 400 && str_contains($r['location'], 'login.php'), "status={$r['status']} loc={$r['location']}");

// ════════════════════════════════════════════════════════════════
section('3. CSRF protection');
// ════════════════════════════════════════════════════════════════

$jarNoCsrf = makeJar();
req(BASE . '/login.php', null, $jarNoCsrf);
$r = req(BASE . '/login.php', ['email' => $ALICE, 'send_otp' => '1'], $jarNoCsrf, false);
check('send_otp without CSRF token -> 403', $r['status'] === 403, "status={$r['status']}");

$r = req(BASE . '/login.php', ['email' => $ALICE, 'send_otp' => '1', '_csrf' => str_repeat('a', 64)], $jarNoCsrf, false);
check('send_otp with forged CSRF token -> 403', $r['status'] === 403, "status={$r['status']}");

// ════════════════════════════════════════════════════════════════
section('4. Registration');
// ════════════════════════════════════════════════════════════════

$jarReg = makeJar();
$r = req(BASE . '/register.php', null, $jarReg);
$csrf = csrfOf($r['body']);
check('register form exposes CSRF', $csrf !== null);

$r = req(BASE . '/register.php', [
    'name' => 'Alice Tester', 'email' => $ALICE, 'mobile_number' => '+911234567890',
    'password' => 'weak', 'register' => '1', '_csrf' => $csrf,
], $jarReg);
check('weak password rejected', strpos($r['body'], 'uppercase') !== false || strpos($r['body'], 'at least 8') !== false, 'no password error found');
check('weak password not persisted', (int) dbVal($conn, "SELECT COUNT(*) FROM users WHERE email='$ALICE'") === 0);

$r = req(BASE . '/register.php', [
    'name' => 'Alice Tester', 'email' => 'not-an-email', 'mobile_number' => '',
    'password' => 'Passw0rdAlice', 'register' => '1', '_csrf' => $csrf,
], $jarReg);
check('invalid email rejected', strpos($r['body'], 'valid email') !== false, 'no email error found');

$r = req(BASE . '/register.php', [
    'name' => 'Alice Tester', 'email' => $ALICE, 'mobile_number' => '+911234567890',
    'password' => 'Passw0rdAlice', 'register' => '1', '_csrf' => $csrf,
], $jarReg);
check('valid registration succeeds', strpos($r['body'], 'Registration Successful') !== false, 'success alert missing');
check('user row created', (int) dbVal($conn, "SELECT COUNT(*) FROM users WHERE email='$ALICE'") === 1);
check('password stored hashed (not plaintext)', $h = dbVal($conn, "SELECT password FROM users WHERE email='$ALICE'")
    ? password_verify('Passw0rdAlice', (string) dbVal($conn, "SELECT password FROM users WHERE email='$ALICE'"))
    : false);
check('mobile number saved', dbVal($conn, "SELECT mobile_number FROM users WHERE email='$ALICE'") === '+911234567890');

$r = req(BASE . '/register.php', [
    'name' => 'Alice Tester', 'email' => $ALICE, 'mobile_number' => '',
    'password' => 'Passw0rdAlice', 'register' => '1', '_csrf' => $csrf,
], $jarReg);
check('duplicate email rejected', strpos($r['body'], 'Email already exists') !== false, 'duplicate error missing');
check('still only one Alice row', (int) dbVal($conn, "SELECT COUNT(*) FROM users WHERE email='$ALICE'") === 1);

$jarBob = makeJar();
$r = req(BASE . '/register.php', null, $jarBob);
$csrfBob = csrfOf($r['body']);
$r = req(BASE . '/register.php', [
    'name' => 'Bob Tester', 'email' => $BOB, 'mobile_number' => '',
    'password' => 'Passw0rdBob1', 'register' => '1', '_csrf' => $csrfBob,
], $jarBob);
check('second user (Bob) registered', strpos($r['body'], 'Registration Successful') !== false);

// ════════════════════════════════════════════════════════════════
section('5. Login with OTP');
// ════════════════════════════════════════════════════════════════

$jarA = makeJar();
$r = req(BASE . '/login.php', null, $jarA);
$csrf = csrfOf($r['body']);
check('login form exposes CSRF', $csrf !== null);

$r = req(BASE . '/login.php', ['email' => 'et_test_nobody@example.com', 'send_otp' => '1', '_csrf' => $csrf], $jarA);
check('unknown email -> "Email not found"', strpos($r['body'], 'Email not found') !== false, 'message missing');

$r = req(BASE . '/login.php', ['email' => $ALICE, 'send_otp' => '1', '_csrf' => $csrf], $jarA, false);
check('send_otp redirects to verify_otp.php', $r['status'] === 302 && str_contains($r['location'], 'verify_otp.php'), "status={$r['status']} loc={$r['location']}");
check('OTP row stored in DB', (int) dbVal($conn, "SELECT COUNT(*) FROM otp_verification WHERE email='$ALICE'") === 1);
check('stored OTP is a hash, not plaintext 6-digit', preg_match('/^\$(argon2|2y)/', (string) dbVal($conn, "SELECT otp FROM otp_verification WHERE email='$ALICE'")) === 1);

$otp = lastOtpFor($ALICE);
check('OTP captured from sendOTP (email dispatched)', $otp !== null && preg_match('/^\d{6}$/', $otp) === 1, var_export($otp, true));

// verify_otp page (session from send step)
$r = req(BASE . '/verify_otp.php', null, $jarA);
check('verify_otp.php loads after send_otp', $r['status'] === 200 && strpos($r['body'], 'VERIFY OTP') !== false, "status={$r['status']}");
check('verify page shows target email', strpos($r['body'], $ALICE) !== false);
$csrfVerify = csrfOf($r['body']);
check('verify form exposes CSRF', $csrfVerify !== null);

// wrong OTP
$wrong = $otp === '111111' ? '222222' : '111111';
$r = req(BASE . '/verify_otp.php', ['otp' => $wrong, 'verify' => '1', '_csrf' => $csrfVerify], $jarA);
check('wrong OTP rejected with attempt count', strpos($r['body'], 'Incorrect OTP') !== false && strpos($r['body'], '2 attempts left') !== false, 'message mismatch');
check('wrong OTP keeps user unauthenticated', (int) dbVal($conn, "SELECT attempts FROM otp_verification WHERE email='$ALICE'") === 1);

// resend rotates OTP
$r = req(BASE . '/verify_otp.php', ['resend' => '1', '_csrf' => $csrfVerify], $jarA);
check('resend OTP succeeds', strpos($r['body'], 'New OTP sent successfully') !== false, 'resend message missing');
$otp2 = lastOtpFor($ALICE);
check('resend produced a different OTP', $otp2 !== null && $otp2 !== $otp, "old=$otp new=" . var_export($otp2, true));

// old OTP must no longer work after resend
$r = req(BASE . '/verify_otp.php', ['otp' => $otp, 'verify' => '1', '_csrf' => $csrfVerify], $jarA);
check('stale OTP (pre-resend) rejected', strpos($r['body'], 'Incorrect OTP') !== false, 'stale OTP accepted?');

// correct OTP
$r = req(BASE . '/verify_otp.php', ['otp' => $otp2, 'verify' => '1', '_csrf' => $csrfVerify], $jarA, false);
check('correct OTP -> redirect to dashboard', $r['status'] === 302 && str_contains($r['location'], 'dashboard.php'), "status={$r['status']} loc={$r['location']}");
check('OTP row deleted after success (single-use)', (int) dbVal($conn, "SELECT COUNT(*) FROM otp_verification WHERE email='$ALICE'") === 0);

$r = req(BASE . '/dashboard.php', null, $jarA);
check('dashboard loads after login', $r['status'] === 200 && strpos($r['body'], 'Welcome,') !== false && strpos($r['body'], '>Alice Tester<') !== false, "status={$r['status']}");

// ════════════════════════════════════════════════════════════════
section('6. Dashboard: budget & filters');
// ════════════════════════════════════════════════════════════════

$csrf = csrfOf($r['body']) ?? '';
$r = req(BASE . '/dashboard.php', ['budget' => '5000', 'set_budget' => '1', '_csrf' => $csrf], $jarA, false);
check('set_budget redirects back', $r['status'] === 302, "status={$r['status']}");
$uid = (int) dbVal($conn, "SELECT id FROM users WHERE email='$ALICE'");
check('budget saved in user_settings', (float) dbVal($conn, "SELECT monthly_budget FROM user_settings WHERE user_id=$uid") === 5000.0);

$r = req(BASE . '/dashboard.php', null, $jarA);
check('dashboard shows budget', strpos($r['body'], 'of ₹5,000.00 budget') !== false, 'budget text missing');

$r = req(BASE . '/dashboard.php?from=2000-01-01&to=2100-01-01&category=Food', null, $jarA);
check('filter by category renders', $r['status'] === 200 && strpos($r['body'], 'results | ₹') !== false, "status={$r['status']}");

$r = req(BASE . '/dashboard.php?from=not-a-date', null, $jarA);
check('invalid filter date ignored (no crash)', $r['status'] === 200, "status={$r['status']}");

// ════════════════════════════════════════════════════════════════
section('7. Expense CRUD');
// ════════════════════════════════════════════════════════════════

$r = req(BASE . '/add_expense.php', null, $jarA);
check('add_expense page loads', $r['status'] === 200 && strpos($r['body'], 'ADD EXPENSE') !== false);
$csrf = csrfOf($r['body']);
check('add form exposes CSRF', $csrf !== null);

$r = req(BASE . '/add_expense.php', [
    'title' => 'Coffee', 'amount' => '150.50', 'category' => 'Food',
    'expense_date' => $today, 'description' => 'Morning coffee', 'save' => '1', '_csrf' => $csrf,
], $jarA);
check('add expense succeeds', strpos($r['body'], 'Expense Added Successfully') !== false, 'success alert missing');
$expenseId = (int) dbVal($conn, "SELECT id FROM expenses WHERE user_id=$uid AND title='Coffee'");
check('expense row created for Alice', $expenseId > 0);
check('amount stored as 150.50', (float) dbVal($conn, "SELECT amount FROM expenses WHERE id=$expenseId") === 150.5);

$r = req(BASE . '/add_expense.php', [
    'title' => 'Bad Amount', 'amount' => '-5', 'category' => 'Food',
    'expense_date' => $today, 'description' => '', 'save' => '1', '_csrf' => $csrf,
], $jarA);
check('negative amount rejected', strpos($r['body'], 'valid amount') !== false, 'amount error missing');

$r = req(BASE . '/add_expense.php', [
    'title' => 'Bad Category', 'amount' => '10', 'category' => 'Hacking',
    'expense_date' => $today, 'description' => '', 'save' => '1', '_csrf' => $csrf,
], $jarA);
check('unknown category rejected', strpos($r['body'], 'valid category') !== false, 'category error missing');

$r = req(BASE . '/add_expense.php', [
    'title' => 'Bad Date', 'amount' => '10', 'category' => 'Food',
    'expense_date' => '2099-13-45', 'description' => '', 'save' => '1', '_csrf' => $csrf,
], $jarA);
check('malformed date rejected', strpos($r['body'], 'valid date') !== false, 'date error missing');

// XSS probe
$r = req(BASE . '/add_expense.php', [
    'title' => '<script>alert(1)</script>', 'amount' => '10', 'category' => 'Others',
    'expense_date' => $today, 'description' => '"><img src=x onerror=alert(2)>', 'save' => '1', '_csrf' => $csrf,
], $jarA);
check('XSS-titled expense stored', strpos($r['body'], 'Expense Added Successfully') !== false);

$r = req(BASE . '/view_expense.php', null, $jarA);
check('view_expense lists Coffee', $r['status'] === 200 && strpos($r['body'], 'Coffee') !== false, "status={$r['status']}");
check('view_expense shows amount', strpos($r['body'], '₹150.50') !== false);
check('raw <script> not rendered (XSS escaped)', strpos($r['body'], '<script>alert(1)') === false, 'raw script tag found!');
check('raw onerror payload not rendered', stripos($r['body'], '<img src=x onerror') === false, 'raw img payload found!');

// Edit
$r = req(BASE . "/edit_expense.php?id=$expenseId", null, $jarA);
check('edit page loads for owner', $r['status'] === 200 && strpos($r['body'], 'EDIT EXPENSE') !== false, "status={$r['status']}");
check('edit form prefills title', strpos($r['body'], 'value="Coffee"') !== false);
$csrfEdit = csrfOf($r['body']);

$r = req(BASE . "/edit_expense.php?id=$expenseId", [
    'title' => 'Coffee Deluxe', 'amount' => '200', 'category' => 'Food',
    'expense_date' => $today, 'description' => 'Updated', 'update' => '1', '_csrf' => $csrfEdit,
], $jarA);
check('update succeeds', strpos($r['body'], 'Expense Updated Successfully') !== false, 'update alert missing');
check('update reflected in DB', dbVal($conn, "SELECT title FROM expenses WHERE id=$expenseId") === 'Coffee Deluxe'
    && (float) dbVal($conn, "SELECT amount FROM expenses WHERE id=$expenseId") === 200.0);

// Non-existent expense id
$r = req(BASE . '/edit_expense.php?id=99999999', null, $jarA, false);
check('nonexistent id redirects to view_expense', $r['status'] === 302 && str_contains($r['location'], 'view_expense.php'), "status={$r['status']} loc={$r['location']}");

// Negative id
$r = req(BASE . '/edit_expense.php?id=-1', null, $jarA, false);
check('negative id rejected/redirected', $r['status'] === 302 && str_contains($r['location'], 'view_expense.php'), "status={$r['status']}");

// delete
$r = req(BASE . "/edit_expense.php?id=$expenseId", ['delete' => '1', '_csrf' => $csrfEdit], $jarA, false);
check('delete redirects to view_expense', $r['status'] === 302 && str_contains($r['location'], 'view_expense.php'), "status={$r['status']} loc={$r['location']}");
check('expense deleted from DB', (int) dbVal($conn, "SELECT COUNT(*) FROM expenses WHERE id=$expenseId") === 0);

// ════════════════════════════════════════════════════════════════
section('8. Second user login (Bob) & ownership isolation');
// ════════════════════════════════════════════════════════════════

// Alice creates an expense to protect
$r = req(BASE . '/add_expense.php', null, $jarA);
$csrf = csrfOf($r['body']);
req(BASE . '/add_expense.php', [
    'title' => 'Alice Secret', 'amount' => '999', 'category' => 'Bills',
    'expense_date' => $today, 'description' => 'private', 'save' => '1', '_csrf' => $csrf,
], $jarA);
$aliceSecret = (int) dbVal($conn, "SELECT id FROM expenses WHERE user_id=$uid AND title='Alice Secret'");
check('Alice secret expense created', $aliceSecret > 0);

$jarB = makeJar();
$r = req(BASE . '/login.php', null, $jarB);
$csrf = csrfOf($r['body']);
$r = req(BASE . '/login.php', ['email' => $BOB, 'send_otp' => '1', '_csrf' => $csrf], $jarB, false);
check('Bob send_otp ok', $r['status'] === 302 && str_contains($r['location'], 'verify_otp.php'), "status={$r['status']}");
$bobOtp = lastOtpFor($BOB);
check('Bob OTP captured', $bobOtp !== null && preg_match('/^\d{6}$/', $bobOtp) === 1);

$r = req(BASE . '/verify_otp.php', null, $jarB);
$csrf = csrfOf($r['body']);
$r = req(BASE . '/verify_otp.php', ['otp' => $bobOtp, 'verify' => '1', '_csrf' => $csrf], $jarB, false);
check('Bob verified -> dashboard', $r['status'] === 302 && str_contains($r['location'], 'dashboard.php'), "status={$r['status']}");

$r = req(BASE . '/dashboard.php', null, $jarB);
check('Bob dashboard shows Bob', strpos($r['body'], '>Bob Tester<') !== false);
check("Bob dashboard hides Alice's expense", strpos($r['body'], 'Alice Secret') === false, 'Alice data leaked!');

$r = req(BASE . '/view_expense.php', null, $jarB);
check("Bob view_expense hides Alice's expense", strpos($r['body'], 'Alice Secret') === false, 'Alice data leaked!');

$r = req(BASE . "/edit_expense.php?id=$aliceSecret", null, $jarB, false);
check("Bob cannot open Alice's expense (redirect)", $r['status'] === 302 && str_contains($r['location'], 'view_expense.php'), "status={$r['status']} loc={$r['location']}");

$r = req(BASE . "/edit_expense.php?id=$aliceSecret", ['delete' => '1', '_csrf' => 'x'], $jarB, false);
check("Bob's delete on Alice's expense is blocked", (int) dbVal($conn, "SELECT COUNT(*) FROM expenses WHERE id=$aliceSecret") === 1);

// CSRF on authenticated POST
$r = req(BASE . '/add_expense.php', null, $jarB);
$r2 = req(BASE . '/add_expense.php', [
    'title' => 'NoCsrf', 'amount' => '10', 'category' => 'Food',
    'expense_date' => $today, 'description' => '', 'save' => '1',
], $jarB, false);
check('authenticated POST without CSRF -> 403', $r2['status'] === 403, "status={$r2['status']}");

// ════════════════════════════════════════════════════════════════
section('9. Authed pages load');
// ════════════════════════════════════════════════════════════════

foreach (['dashboard.php', 'add_expense.php', 'view_expense.php', 'edit_profile.php', 'sms_pending.php', 'sms_transactions.php', 'sms_api_setup.php'] as $page) {
    $r = req(BASE . "/$page", null, $jarA);
    check("$page loads when authenticated", $r['status'] === 200, "status={$r['status']}");
}

// ════════════════════════════════════════════════════════════════
section('10. SMS API');
// ════════════════════════════════════════════════════════════════

$r = req(BASE . '/api/sms_api.php?action=get_stats');
$j = json_decode($r['body'], true);
check('get_stats unauthenticated -> 401', $r['status'] === 401 && isset($j['error']), "status={$r['status']} body=" . substr($r['body'], 0, 80));

$r = req(BASE . '/api/sms_api.php?action=receive_sms');
$j = json_decode($r['body'], true);
check('receive_sms without token -> 401', $r['status'] === 401 && strpos($j['error'] ?? '', 'Unauthorized') !== false, "status={$r['status']}");

$r = req(BASE . '/api/sms_api.php?action=unknown');
$j = json_decode($r['body'], true);
check('unknown action -> 400', $r['status'] === 400 && ($j['error'] ?? '') === 'Unknown action', "status={$r['status']}");

$r = req(BASE . '/api/sms_api.php?action=generate_token');
check('generate_token GET -> 405', $r['status'] === 405, "status={$r['status']}");

$r = req(BASE . '/api/sms_api.php?action=get_stats', null, $jarA);
$j = json_decode($r['body'], true);
check('get_stats authenticated -> 200 JSON', $r['status'] === 200 && is_array($j), "status={$r['status']} body=" . substr($r['body'], 0, 120));

$r = req(BASE . '/api/sms_api.php?action=get_pending', null, $jarA);
check('get_pending authenticated -> 200', $r['status'] === 200, "status={$r['status']}");

// ════════════════════════════════════════════════════════════════
section('11. Rate limiting');
// ════════════════════════════════════════════════════════════════

$jarRL = makeJar();
$r = req(BASE . '/login.php', null, $jarRL);
$csrf = csrfOf($r['body']);
$blocked = false;
$allowedCount = 0;
for ($i = 0; $i < 6; $i++) {
    $r = req(BASE . '/login.php', ['email' => 'no_user_probe_' . $PROBE, 'send_otp' => '1', '_csrf' => $csrf], $jarRL);
    if (strpos($r['body'], 'Rate limit exceeded') !== false) {
        $blocked = true;
        break;
    }
    $allowedCount++;
}
check('6th login attempt blocked by rate limiter', $blocked, "allowed=$allowedCount without block");
check('retry-after header sent on block', stripos($r['headers'], 'Retry-After:') !== false, 'no Retry-After header');

// ════════════════════════════════════════════════════════════════
section('12. Logout');
// ════════════════════════════════════════════════════════════════

$r = req(BASE . '/logout.php', null, $jarA, false);
check('logout redirects to login', $r['status'] >= 300 && $r['status'] < 400 && str_contains($r['location'], 'login.php'), "status={$r['status']} loc={$r['location']}");

$r = req(BASE . '/dashboard.php', null, $jarA, false);
check('dashboard after logout -> login redirect', $r['status'] >= 300 && $r['status'] < 400 && str_contains($r['location'], 'login.php'), "status={$r['status']} loc={$r['location']}");

// Bob session should still be alive (independent sessions)
$r = req(BASE . '/dashboard.php', null, $jarB);
check("Bob's session unaffected by Alice logout", $r['status'] === 200 && strpos($r['body'], '>Bob Tester<') !== false, "status={$r['status']}");

// ════════════════════════════════════════════════════════════════
section('13. Output escaping on dashboard');
// ════════════════════════════════════════════════════════════════

// Bob logs in again? Bob still logged in; give Bob an XSS name check via existing expense title escaping (done in section 7).
// Sanity: dashboard renders XSS expense (Alice secret list) without raw tags
$r = req(BASE . '/dashboard.php', null, $jarB);
check('dashboard has no raw script injection', strpos($r['body'], '<script>alert(1)') === false);

// ── Summary ───────────────────────────────────────────────────────
echo PHP_EOL . str_repeat('=', 60) . PHP_EOL;
echo "RESULT: $pass passed, $fail failed, " . ($pass + $fail) . " total" . PHP_EOL;
if ($fail > 0) {
    echo "Failures:" . PHP_EOL;
    foreach ($failures as $f) echo "  - $f" . PHP_EOL;
}

cleanup($conn);
$conn->close();
@unlink($flagFile);
foreach (glob(sys_get_temp_dir() . '/etjar*') ?: [] as $f) @unlink($f);
@unlink(OTP_LOG);

exit($fail > 0 ? 1 : 0);
