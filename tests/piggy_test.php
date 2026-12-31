<?php
/**
 * Piggy Bank end-to-end checks.
 *
 * Run: php tests/piggy_test.php
 * Needs Apache on http://localhost:8080/ExpenseTracker and the test mail seam
 * (.otp_capture_enabled), exactly like tests/e2e_test.php.
 * Database settings come from ET_DB_HOST, ET_DB_USER, ET_DB_PASS, ET_DB_NAME.
 */
$BASE = 'http://localhost:8080/ExpenseTracker';
$ROOT = dirname(__DIR__);
$DB_HOST = getenv('ET_DB_HOST') ?: 'localhost';
$DB_USER = getenv('ET_DB_USER') ?: 'root';
$DB_PASS = getenv('ET_DB_PASS') ?: '';
$DB_NAME = getenv('ET_DB_NAME') ?: 'expense_tracker';
$conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
$conn->set_charset('utf8mb4');

$FLAG = $ROOT . '/.otp_capture_enabled';
$OTPL = $ROOT . '/otp_test_capture.txt';
$JARA = sys_get_temp_dir() . '/piggy_jar_a.txt';
$JARB = sys_get_temp_dir() . '/piggy_jar_b.txt';

$pass = 0; $fail = 0; $fails = [];
function check($name, $cond, $extra = '') {
    global $pass, $fail, $fails;
    if ($cond) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; $fails[] = "$name  $extra"; echo "  FAIL  $name  $extra\n"; }
}
function section($t) { echo "\n== $t ==\n"; }

function req($url, $post = null, $jar = null) {
    $ch = curl_init($url);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true];
    if ($jar) { $o[CURLOPT_COOKIEJAR] = $jar; $o[CURLOPT_COOKIEFILE] = $jar; }
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = substr($raw, 0, $hs);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) $location = trim($m[1]);
    return ['status' => $status, 'body' => substr($raw, $hs), 'headers' => $headers, 'location' => $location];
}
function csrf_of($html) {
    return preg_match('/name="_csrf"\s+value="([a-f0-9]{64})"/', $html, $m) ? $m[1] : null;
}
function request_id_of($html) {
    return preg_match('/name="request_id"\s+value="([a-f0-9\-]{36})"/', $html, $m) ? $m[1] : null;
}
function php_errors($body) {
    foreach (['Fatal error', 'Warning:', 'Notice:', 'Uncaught', 'Deprecated:'] as $needle) {
        if (stripos($body, $needle) !== false) return $needle;
    }
    return '';
}
function dbVal($conn, $sql) {
    $r = $conn->query($sql);
    if (!$r) return null;
    $row = $r->fetch_row();
    return $row ? $row[0] : null;
}
function signup_login($conn, $BASE, $email, $name, $jar, $FLAG, $OTPL) {
    @unlink($jar);
    $r = req("$BASE/register.php", null, $jar);
    req("$BASE/register.php", [
        'name' => $name, 'email' => $email,
        'mobile_number' => '91' . substr((string) random_int(10000000, 99999999), 0, 8),
        'password' => 'Passw0rdPig1', 'confirm_password' => 'Passw0rdPig1',
        'register' => '1', '_csrf' => csrf_of($r['body']),
    ], $jar);

    $r = req("$BASE/login.php", null, $jar);
    req("$BASE/login.php", ['identifier' => $email, 'send_otp' => '1', '_csrf' => csrf_of($r['body'])], $jar);

    $otp = '';
    foreach (array_filter(explode(PHP_EOL, (string) @file_get_contents($OTPL))) as $line) {
        [$m, $code] = array_pad(explode('|', $line, 2), 2, '');
        if (trim($m) === $email) $otp = trim($code);
    }
    $r = req("$BASE/verify_otp.php", null, $jar);
    $r = req("$BASE/verify_otp.php", ['otp' => $otp, 'verify' => '1', '_csrf' => csrf_of($r['body'])], $jar);
    return (int) dbVal($conn, "SELECT id FROM users WHERE email='" . $conn->real_escape_string($email) . "'");
}

@unlink($OTPL);
touch($FLAG);
$conn->query("DELETE FROM rate_limits");

$suffix = substr((string) time(), -6);
$EMAIL_A = "piggy_a_$suffix@example.com";
$EMAIL_B = "piggy_b_$suffix@example.com";

$uidA = signup_login($conn, $BASE, $EMAIL_A, 'Piggy Alice', $JARA, $FLAG, $OTPL);
$uidB = signup_login($conn, $BASE, $EMAIL_B, 'Piggy Bob', $JARB, $FLAG, $OTPL);
check('two accounts created', $uidA > 0 && $uidB > 0);

// ── Income so there is something to save ──────────────────────────
$r = req("$BASE/add_income.php", null, $JARA);
req("$BASE/add_income.php", [
    'title' => 'Salary', 'amount' => '30000', 'category' => 'Salary',
    'income_date' => date('Y-m-d'), 'save' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
check('income added for user A', (float) dbVal($conn, "SELECT SUM(amount) FROM incomes WHERE user_id=$uidA") === 30000.0);

// ── 1. Create a goal ──────────────────────────────────────────────
section('1. Create savings goal');
$r = req("$BASE/create_goal.php", null, $JARA);
check('create_goal page loads', $r['status'] === 200 && strpos($r['body'], 'Create a savings goal') !== false && php_errors($r['body']) === '');
$csrf = csrf_of($r['body']);
$r = req("$BASE/create_goal.php", [
    'goal_name' => 'New phone', 'target_amount' => '25000', 'target_date' => date('Y-m-d', strtotime('+60 days')),
    'description' => 'Flagship phone', 'category' => 'Gadget', 'icon' => 'phone',
    'create_goal' => '1', '_csrf' => $csrf,
], $JARA);
$goalA = (int) dbVal($conn, "SELECT id FROM savings_goals WHERE user_id=$uidA AND goal_name='New phone'");
check('goal created (redirect to details)', $r['status'] === 302 && str_contains($r['location'], "goal_details.php?id=$goalA"), "status={$r['status']} loc={$r['location']}");
check('goal row: 25000 target, 0 saved, active', $goalA > 0
    && (float) dbVal($conn, "SELECT target_amount FROM savings_goals WHERE id=$goalA") === 25000.0
    && (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalA") === 0.0
    && dbVal($conn, "SELECT status FROM savings_goals WHERE id=$goalA") === 'active');
check('goal description + icon stored', dbVal($conn, "SELECT description FROM savings_goals WHERE id=$goalA") === 'Flagship phone'
    && dbVal($conn, "SELECT icon FROM savings_goals WHERE id=$goalA") === 'phone');
check('invalid target rejected', (function () use ($BASE, $JARA, $conn, $uidA) {
    $r = req("$BASE/create_goal.php", null, $JARA);
    $r = req("$BASE/create_goal.php", [
        'goal_name' => 'Broken', 'target_amount' => '0', 'target_date' => date('Y-m-d'),
        'category' => 'Gadget', 'icon' => 'piggy', 'create_goal' => '1', '_csrf' => csrf_of($r['body']),
    ], $JARA);
    return strpos($r['body'], 'at least') !== false
        && (int) dbVal($conn, "SELECT COUNT(*) FROM savings_goals WHERE user_id=$uidA AND goal_name='Broken'") === 0;
})());

// ── 2/3. Deposit 500 → balance drops by 500 ──────────────────────
section('2-3. Deposit ₹500 reduces available balance');
$r = req("$BASE/add_savings.php?id=$goalA", null, $JARA);
check('add money page loads', $r['status'] === 200 && strpos($r['body'], 'Add money') !== false && php_errors($r['body']) === '');
$reqId = request_id_of($r['body']);
check('deposit form has idempotency key', $reqId !== null);
$csrf = csrf_of($r['body']);
$r = req("$BASE/add_savings.php?id=$goalA", [
    'goal_id' => $goalA, 'amount' => '500', 'request_id' => $reqId,
    'deposit' => '1', '_csrf' => $csrf,
], $JARA);
check('deposit accepted (redirect)', $r['status'] === 302, "status={$r['status']}");
check('saved_amount is 500', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalA") === 500.0);
check('one deposit transaction recorded', (int) dbVal($conn, "SELECT COUNT(*) FROM savings_transactions WHERE goal_id=$goalA AND transaction_type='deposit'") === 1);

$availableA = (float) dbVal($conn, "SELECT (SELECT COALESCE(SUM(amount),0) FROM incomes WHERE user_id=$uidA) - (SELECT COALESCE(SUM(amount),0) FROM expenses WHERE user_id=$uidA) - (SELECT COALESCE(SUM(saved_amount),0) FROM savings_goals WHERE user_id=$uidA)");
check('available balance is 29500 (30000 - 500)', abs($availableA - 29500.0) < 0.01, "got $availableA");
check('savings deposit is NOT an expense', (int) dbVal($conn, "SELECT COUNT(*) FROM expenses WHERE user_id=$uidA") === 0);

// ── 5. Locked withdrawal ─────────────────────────────────────────
section('4-5. Withdrawal blocked before 100%');
$r = req("$BASE/withdraw_savings.php?id=$goalA", null, $JARA);
check('locked page shows lock state', $r['status'] === 200
    && strpos($r['body'], 'Withdrawals are locked') !== false
    && strpos($r['body'], 'Locked') !== false
    && substr_count($r['body'], 'disabled') >= 1);
check('locked page shows remaining amount', strpos($r['body'], '24,500.00') !== false);

// The locked page deliberately has no form; take a token from another page in
// the same session and forge the request to prove the server refuses it.
$r2 = req("$BASE/piggy_bank.php", null, $JARA);
$r = req("$BASE/withdraw_savings.php?id=$goalA", [
    'goal_id' => $goalA, 'amount' => '100', 'request_id' => 'aaaaaaaa-1111-4222-8333-444444444444',
    'withdraw' => '1', '_csrf' => csrf_of($r2['body']),
], $JARA);
check('forced POST cannot withdraw while locked', strpos($r['body'], 'still locked') !== false, 'no lock message');
check('no withdrawal row created', (int) dbVal($conn, "SELECT COUNT(*) FROM savings_transactions WHERE goal_id=$goalA AND transaction_type='withdrawal'") === 0);
check('saved_amount unchanged after blocked attempt', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalA") === 500.0);

// ── Over-remaining deposit rejected ──────────────────────────────
$r = req("$BASE/add_savings.php?id=$goalA", null, $JARA);
$r = req("$BASE/add_savings.php?id=$goalA", [
    'goal_id' => $goalA, 'amount' => '25000', 'request_id' => request_id_of($r['body']),
    'deposit' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
check('deposit above remaining target rejected', strpos($r['body'], 'at most') !== false);
check('saved_amount still 500', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalA") === 500.0);

// ── 6/7. Complete the goal ────────────────────────────────────────
section('6-7. Completing the goal unlocks it');
$r = req("$BASE/add_savings.php?id=$goalA", null, $JARA);
$r = req("$BASE/add_savings.php?id=$goalA", [
    'goal_id' => $goalA, 'amount' => '24500', 'request_id' => request_id_of($r['body']),
    'deposit' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
check('final deposit redirects with completion flag', $r['status'] === 302 && str_contains($r['location'], 'completed=1'), $r['location']);
check('status auto-changed to completed', dbVal($conn, "SELECT status FROM savings_goals WHERE id=$goalA") === 'completed');
check('completed_at set', dbVal($conn, "SELECT completed_at FROM savings_goals WHERE id=$goalA") !== null);
$r = req("$BASE/goal_details.php?id=$goalA", null, $JARA);
check('details show congratulations', strpos($r['body'], 'Congratulations') !== false);
$r = req("$BASE/withdraw_savings.php?id=$goalA", null, $JARA);
check('withdraw page unlocked', $r['status'] === 200 && strpos($r['body'], 'available to withdraw') !== false
    && strpos($r['body'], 'Withdrawals are locked') === false);

// ── 8/9/10. Partial withdrawal ₹1,000 ────────────────────────────
section('8-10. Withdraw ₹1,000 from a completed goal');
$reqId = request_id_of($r['body']);
$r = req("$BASE/withdraw_savings.php?id=$goalA", [
    'goal_id' => $goalA, 'amount' => '1000', 'request_id' => $reqId,
    'withdraw' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
check('withdrawal accepted', $r['status'] === 302 && str_contains($r['location'], 'withdrawn=1'), "status={$r['status']} loc={$r['location']}");
check('saved_amount reduced to 24000', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalA") === 24000.0);
check('goal stays completed', dbVal($conn, "SELECT status FROM savings_goals WHERE id=$goalA") === 'completed');
$availableA = (float) dbVal($conn, "SELECT (SELECT COALESCE(SUM(amount),0) FROM incomes WHERE user_id=$uidA) - (SELECT COALESCE(SUM(amount),0) FROM expenses WHERE user_id=$uidA) - (SELECT COALESCE(SUM(saved_amount),0) FROM savings_goals WHERE user_id=$uidA)");
check('available balance back up to 6000', abs($availableA - 6000.0) < 0.01, "got $availableA");
check('withdrawal ledger row has balance_after 24000', (float) dbVal($conn, "SELECT balance_after FROM savings_transactions WHERE goal_id=$goalA AND transaction_type='withdrawal' ORDER BY id DESC LIMIT 1") === 24000.0);

// Withdraw more than saved is rejected.
$r = req("$BASE/withdraw_savings.php?id=$goalA", null, $JARA);
$r = req("$BASE/withdraw_savings.php?id=$goalA", [
    'goal_id' => $goalA, 'amount' => '999999', 'request_id' => request_id_of($r['body']),
    'withdraw' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
check('withdrawal above saved balance rejected', strpos($r['body'], 'at most') !== false);
check('saved_amount still 24000', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalA") === 24000.0);

// ── 11. History ──────────────────────────────────────────────────
section('11. Savings history');
$r = req("$BASE/savings_history.php", null, $JARA);
check('history page renders', $r['status'] === 200 && php_errors($r['body']) === '');
check('history lists deposits and withdrawal', strpos($r['body'], 'DEPOSIT') !== false && strpos($r['body'], 'WITHDRAWAL') !== false);
check('history shows 3 transactions', (int) dbVal($conn, "SELECT COUNT(*) FROM savings_transactions WHERE user_id=$uidA") === 3);
$r = req("$BASE/savings_history.php?type=withdrawal", null, $JARA);
check('history filters by type', strpos($r['body'], 'WITHDRAWAL') !== false && strpos($r['body'], 'DEPOSIT') === false);
$r = req("$BASE/savings_history.php?goal_id=$goalA&from=" . date('Y-m-d') . "&to=" . date('Y-m-d'), null, $JARA);
check('history filters by goal + date', $r['status'] === 200 && strpos($r['body'], 'New phone') !== false);

// ── 12. Multiple goals ───────────────────────────────────────────
section('12. Multiple goals are independent');
$r = req("$BASE/create_goal.php", null, $JARA);
req("$BASE/create_goal.php", [
    'goal_name' => 'Laptop', 'target_amount' => '5000', 'target_date' => date('Y-m-d', strtotime('+90 days')),
    'description' => '', 'category' => 'Gadget', 'icon' => 'laptop', 'create_goal' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
$goalB = (int) dbVal($conn, "SELECT id FROM savings_goals WHERE user_id=$uidA AND goal_name='Laptop'");
$r = req("$BASE/add_savings.php?id=$goalB", null, $JARA);
req("$BASE/add_savings.php?id=$goalB", [
    'goal_id' => $goalB, 'amount' => '1000', 'request_id' => request_id_of($r['body']),
    'deposit' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
check('second goal saved 1000', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalB") === 1000.0);
check('first goal untouched (24000)', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalA") === 24000.0);
$r = req("$BASE/piggy_bank.php", null, $JARA);
check('dashboard lists both goals', strpos($r['body'], 'New phone') !== false && strpos($r['body'], 'Laptop') !== false);
check('dashboard totals 25000 saved', strpos($r['body'], '25,000.00') !== false);
check('dashboard shows locked badge for active goal', strpos($r['body'], '🔒 Locked') !== false);
check('dashboard search filters goals', (function () use ($BASE, $JARA) {
    $r = req("$BASE/piggy_bank.php?q=Laptop", null, $JARA);
    return strpos($r['body'], 'Laptop') !== false && strpos($r['body'], 'New phone') === false;
})());
$r = req("$BASE/piggy_bank.php?status=completed", null, $JARA);
check('dashboard status filter works', strpos($r['body'], 'New phone') !== false && strpos($r['body'], 'Laptop') === false);
$r = req("$BASE/piggy_bank.php?sort=progress", null, $JARA);
check('dashboard sorting renders', $r['status'] === 200 && php_errors($r['body']) === '');

// ── 13. Privacy between users ────────────────────────────────────
section('13. Another user cannot touch this goal');
$r = req("$BASE/goal_details.php?id=$goalA", null, $JARB);
check('user B cannot open A goal', $r['status'] === 302 && str_contains($r['location'], 'piggy_bank.php'), "status={$r['status']}");
$r = req("$BASE/add_savings.php?id=$goalA", null, $JARB);
check('user B cannot open deposit form for A goal', $r['status'] === 302 && str_contains($r['location'], 'piggy_bank.php'));
$r = req("$BASE/piggy_bank.php", null, $JARB);
check('user B sees no goals', strpos($r['body'], 'Your piggy bank is empty') !== false);
check('user B has no savings rows', (int) dbVal($conn, "SELECT COUNT(*) FROM savings_transactions WHERE user_id=$uidB") === 0);

// ── 14. Insufficient balance ─────────────────────────────────────
section('14. Insufficient balance');
$r = req("$BASE/create_goal.php", null, $JARB);
req("$BASE/create_goal.php", [
    'goal_name' => 'B Goal', 'target_amount' => '1000', 'target_date' => date('Y-m-d', strtotime('+30 days')),
    'category' => 'Other', 'icon' => 'piggy', 'create_goal' => '1', '_csrf' => csrf_of($r['body']),
], $JARB);
$goalC = (int) dbVal($conn, "SELECT id FROM savings_goals WHERE user_id=$uidB AND goal_name='B Goal'");
$r = req("$BASE/add_savings.php?id=$goalC", null, $JARB);
$r = req("$BASE/add_savings.php?id=$goalC", [
    'goal_id' => $goalC, 'amount' => '50', 'request_id' => request_id_of($r['body']),
    'deposit' => '1', '_csrf' => csrf_of($r['body']),
], $JARB);
check('deposit with zero balance rejected', strpos($r['body'], 'Insufficient available balance') !== false);
check('no money saved for broke user', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalC") === 0.0);

// ── 15. Duplicate submission ─────────────────────────────────────
section('15. Duplicate submission protection');
$r = req("$BASE/add_income.php", null, $JARB);
req("$BASE/add_income.php", ['title' => 'Pocket money', 'amount' => '100', 'category' => 'Gifts',
    'income_date' => date('Y-m-d'), 'save' => '1', '_csrf' => csrf_of($r['body'])], $JARB);

$r = req("$BASE/add_savings.php?id=$goalC", null, $JARB);
$dupId = request_id_of($r['body']);
$dupCsrf = csrf_of($r['body']);
$payload = ['goal_id' => $goalC, 'amount' => '50', 'request_id' => $dupId, 'deposit' => '1', '_csrf' => $dupCsrf];
$first = req("$BASE/add_savings.php?id=$goalC", $payload, $JARB);
$second = req("$BASE/add_savings.php?id=$goalC", $payload, $JARB);
check('first submission accepted', $first['status'] === 302);
check('replayed submission refused', $second['status'] === 200 && strpos($second['body'], 'already been used') !== false, 'replay was accepted');
check('exactly one deposit row for the duplicate', (int) dbVal($conn, "SELECT COUNT(*) FROM savings_transactions WHERE goal_id=$goalC AND transaction_type='deposit'") === 1);
check('saved_amount is 50 (not 100)', (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$goalC") === 50.0);

// ── Auto-save settings ───────────────────────────────────────────
section('Auto-save configuration');
$r = req("$BASE/piggy_bank.php", null, $JARA);
$r = req("$BASE/piggy_bank.php", [
    'auto_save_enabled' => '1', 'auto_save_amount' => '500', 'auto_save_frequency' => 'weekly',
    'save_autosave' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
check('auto-save saved', $r['status'] === 302);
check('auto-save row reflects weekly 500', (int) dbVal($conn, "SELECT auto_save_enabled FROM savings_settings WHERE user_id=$uidA") === 1
    && (float) dbVal($conn, "SELECT auto_save_amount FROM savings_settings WHERE user_id=$uidA") === 500.0
    && dbVal($conn, "SELECT auto_save_frequency FROM savings_settings WHERE user_id=$uidA") === 'weekly');
$r = req("$BASE/piggy_bank.php", null, $JARA);
check('auto-save shows Enabled', strpos($r['body'], 'Enabled') !== false);

// ── Concurrency: two deposits racing for the same money ──────────
section('Concurrency');
$r = req("$BASE/create_goal.php", null, $JARA);
req("$BASE/create_goal.php", [
    'goal_name' => 'Race goal', 'target_amount' => '9000', 'target_date' => date('Y-m-d', strtotime('+30 days')),
    'category' => 'Other', 'icon' => 'piggy', 'create_goal' => '1', '_csrf' => csrf_of($r['body']),
], $JARA);
$raceGoal = (int) dbVal($conn, "SELECT id FROM savings_goals WHERE user_id=$uidA AND goal_name='Race goal'");

$availableNow = (float) dbVal($conn, "SELECT (SELECT COALESCE(SUM(amount),0) FROM incomes WHERE user_id=$uidA) - (SELECT COALESCE(SUM(amount),0) FROM expenses WHERE user_id=$uidA) - (SELECT COALESCE(SUM(saved_amount),0) FROM savings_goals WHERE user_id=$uidA)");
check('race setup has spendable balance', $availableNow > 0, "available=$availableNow");

$worker = $ROOT . '/tests/__piggy_worker.php';
file_put_contents($worker, <<<'PHP'
<?php
$root = $argv[1];
require $root . '/config/database.php';
require $root . '/config/savings.php';
$res = Savings::deposit($conn, (int) $argv[2], (int) $argv[3], (float) $argv[4], $argv[5]);
echo json_encode($res);
PHP
);

$amount = $availableNow; // both try to spend the entire balance
$procs = [];
for ($i = 0; $i < 2; $i++) {
    $rid = sprintf('race-%d-%s-%s', $i, $suffix, bin2hex(random_bytes(4)));
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker) . ' ' . escapeshellarg($ROOT)
         . " $uidA $raceGoal $amount $rid";
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesArr);
    $allPipes[] = $pipesArr;
}
$results = [];
foreach ($procs as $idx => $proc) {
    $out = stream_get_contents($allPipes[$idx][1]);
    fclose($allPipes[$idx][1]);
    fclose($allPipes[$idx][2]);
    proc_close($proc);
    $decoded = json_decode(trim($out), true);
    $results[] = is_array($decoded) ? $decoded : ['raw' => $out];
}
$successes = 0;
foreach ($results as $res) { if (!empty($res['ok']) && empty($res['duplicate'])) $successes++; }
check('only one concurrent deposit succeeded', $successes === 1, json_encode($results));

$raceSaved = (float) dbVal($conn, "SELECT saved_amount FROM savings_goals WHERE id=$raceGoal");
check('race goal saved exactly the available balance', abs($raceSaved - $amount) < 0.01, "saved=$raceSaved expected=$amount");
$availableAfter = (float) dbVal($conn, "SELECT (SELECT COALESCE(SUM(amount),0) FROM incomes WHERE user_id=$uidA) - (SELECT COALESCE(SUM(amount),0) FROM expenses WHERE user_id=$uidA) - (SELECT COALESCE(SUM(saved_amount),0) FROM savings_goals WHERE user_id=$uidA)");
check('available balance never went negative', $availableAfter >= -0.01, "available=$availableAfter");
check('ledger matches goal balance', (float) dbVal($conn, "SELECT COALESCE(SUM(CASE WHEN transaction_type='deposit' THEN amount ELSE -amount END),0) FROM savings_transactions WHERE goal_id=$raceGoal") === $raceSaved);
@unlink($worker);

// ── Pages still render with savings present ──────────────────────
section('Dashboard + settings integration');
$r = req("$BASE/dashboard.php", null, $JARA);
check('dashboard shows Piggy Bank strip', $r['status'] === 200 && strpos($r['body'], 'Piggy Bank ·') !== false && php_errors($r['body']) === '');
check('dashboard shows available balance after savings', strpos($r['body'], 'Available balance') !== false);
$r = req("$BASE/settings.php", null, $JARA);
check('settings links Piggy Bank', strpos($r['body'], 'Piggy Bank') !== false);
$r = req("$BASE/goal_details.php?id=$goalB", null, $JARA);
check('goal details renders active goal', $r['status'] === 200 && strpos($r['body'], 'Add money') !== false && php_errors($r['body']) === '');
$r = req("$BASE/goal_details.php?id=$raceGoal", null, $JARA);
check('goal details renders the raced goal', $r['status'] === 200 && strpos($r['body'], 'Race goal') !== false && php_errors($r['body']) === '');

// ── Cleanup ──────────────────────────────────────────────────────
$conn->query("DELETE FROM users WHERE id IN ($uidA, $uidB)");
$conn->query("DELETE FROM rate_limits");
$conn->query("DELETE FROM otp_verification WHERE email IN ('" . $conn->real_escape_string($EMAIL_A) . "','" . $conn->real_escape_string($EMAIL_B) . "')");
$conn->close();
@unlink($FLAG); @unlink($OTPL); @unlink($JARA); @unlink($JARB);

echo "\nRESULT: $pass passed, $fail failed, " . ($pass + $fail) . " total\n";
foreach ($fails as $f) echo "  - $f\n";
exit($fail > 0 ? 1 : 0);
